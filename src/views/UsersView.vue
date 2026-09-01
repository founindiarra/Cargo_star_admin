<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'

import StatTile from '@/components/charts/StatTile.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import PagerBar from '@/components/ui/PagerBar.vue'
import RoleBadge from '@/components/ui/RoleBadge.vue'
import UserStatusPill from '@/components/ui/UserStatusPill.vue'
import { AGENCIES, agencyById } from '@/data/agencies'
import { downloadCsv, stampedName } from '@/lib/export'
import { formatDate, formatDateTime, formatNumber } from '@/lib/format'
import {
  PERMISSION_GROUPS,
  ROLES,
  USER_STATUSES,
  assignableRoles,
  fullName,
  initialsOf,
  isActiveUser,
  permissionsOf,
  roleById,
  suggestUsername,
} from '@/lib/roles'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'
import { useUsersStore } from '@/stores/users'

/**
 * Page Utilisateurs.
 *
 * Un seul écran pour tous les comptes : dans CARGO STAR, un agent
 * d'entrepôt et un administrateur réseau sont la même personne dans le
 * même tableau — seul le rôle change, et le rôle ne fait que décider des
 * permissions. Aucun écran séparé « agents » n'a lieu d'être.
 */

const { t, locale } = useI18n()
const auth = useAuthStore()
const store = useUsersStore()
const ui = useUiStore()

/** Seuls les rôles qui portent `user.manage` peuvent modifier quoi que ce soit. */
const canManage = computed(() => auth.allowed('user.manage'))

/**
 * Peut-on agir sur cette ligne, et sinon pourquoi ?
 *
 * Proposer un bouton qui échouera au clic fait perdre du temps : on le
 * désactive et on met la raison en infobulle. Le store refait la
 * vérification de son côté — l'interface guide, elle ne protège pas.
 */
function guardOf(user) {
  const result = store.canManage(user)
  if (result.ok) {
    // Dernier administrateur actif : on peut le modifier, pas l'éteindre.
    return { ok: true, canDisable: !store.isLastActiveAdmin(user), reason: 'lastAdmin' }
  }
  return { ok: false, canDisable: false, reason: result.reason }
}

const GUARD_MESSAGE = {
  self: 'users.errSelf',
  higherRole: 'users.errHigherRole',
  lastAdmin: 'users.errLastAdmin',
  forbidden: 'users.errForbidden',
}

/* ------------------------------------------------------------------ */
/*  Recherche, filtres, pagination                                     */
/* ------------------------------------------------------------------ */

/**
 * Le rôle peut arriver par l'URL — c'est ce qui fait de l'entrée « Agents »
 * de la barre latérale un simple filtre de cette page, et non un second
 * écran parallèle. Agent et administrateur restent le même compte, dans la
 * même table, avec la même fiche.
 */
const route = useRoute()

const filters = reactive({ query: '', role: route.query.role ?? '', agencyId: '', status: '' })
const page = ref(1)
const perPage = ref(15)

watch(
  () => route.query.role,
  (role) => {
    filters.role = role ?? ''
  },
)

const results = computed(() => store.search(filters))

const paginated = computed(() =>
  results.value.slice((page.value - 1) * perPage.value, page.value * perPage.value),
)

// Un filtre qui change remet en première page : rester en page 4 d'une
// liste qui n'en compte plus qu'une donne un écran vide inexplicable.
watch(filters, () => {
  page.value = 1
  askServer()
})

/**
 * Recharge la liste depuis l'API en tenant compte des filtres.
 *
 * La saisie est temporisée : c'est le serveur qui possède les données, mais
 * envoyer une requête à chaque touche du clavier n'aide personne. Entre deux
 * allers-retours, `store.search()` refiltre localement ce qui est déjà là,
 * de sorte que la liste réagit immédiatement.
 */
let askTimer = null

function askServer() {
  clearTimeout(askTimer)
  askTimer = setTimeout(() => {
    store.load({
      query: filters.query,
      role: filters.role,
      status: filters.status,
      agencyId: filters.agencyId,
    })
  }, 300)
}

onBeforeUnmount(() => clearTimeout(askTimer))

/** Relance manuelle, proposée par le bandeau d'erreur. */
function retry() {
  store.load({
    query: filters.query,
    role: filters.role,
    status: filters.status,
    agencyId: filters.agencyId,
  })
}
watch(perPage, () => {
  page.value = 1
})

const hasFilters = computed(
  () => filters.query || filters.role || filters.agencyId || filters.status,
)

function resetFilters() {
  filters.query = ''
  filters.role = ''
  filters.agencyId = ''
  filters.status = ''
}

const roleOptions = computed(() =>
  ROLES.map((role) => ({ value: role.id, label: t(`role.${role.id}`) })),
)

const agencyOptions = computed(() =>
  AGENCIES.map((agency) => ({ value: agency.id, label: `${agency.city} · ${agency.country}` })),
)

const statusOptions = computed(() =>
  USER_STATUSES.map((status) => ({
    value: status,
    label: t(`users.status${status.charAt(0).toUpperCase()}${status.slice(1)}`),
  })),
)

/* ------------------------------------------------------------------ */
/*  Fiche détaillée                                                    */
/* ------------------------------------------------------------------ */

const detailUser = ref(null)

const detailPermissions = computed(() => {
  if (!detailUser.value) return []
  const granted = new Set(permissionsOf(detailUser.value.role))

  return PERMISSION_GROUPS.map((group) => ({
    id: group.id,
    permissions: group.permissions.filter((permission) => granted.has(permission)),
  })).filter((group) => group.permissions.length > 0)
})

/* ------------------------------------------------------------------ */
/*  Création et modification                                           */
/* ------------------------------------------------------------------ */

const formOpen = ref(false)
const editingId = ref(null)
const errors = reactive({})
/** Vrai dès que l'identifiant a été saisi à la main : on cesse de le proposer. */
const usernameTouched = ref(false)

const blank = () => ({
  firstName: '',
  lastName: '',
  username: '',
  email: '',
  phone: '',
  password: '',
  passwordConfirm: '',
  role: 'agent',
  agencyId: auth.seesWholeNetwork ? AGENCIES[0].id : auth.user.agencyId,
  status: 'actif',
  accessCode: '',
  notes: '',
  /** Droits accordés à cette personne EN PLUS de ceux de son rôle. */
  extraPermissions: [],
})

const form = reactive(blank())

/** Rôles que la session a le droit d'attribuer — jamais le sien ni au-dessus. */
const assignable = computed(() =>
  assignableRoles(auth.role).map((role) => ({ value: role.id, label: t(`role.${role.id}`) })),
)

/** Permissions du rôle en cours de sélection, montrées pendant la saisie. */
/**
 * Permissions du formulaire, par domaine.
 *
 * Deux natures se côtoient : celles que le rôle accorde — elles se lisent,
 * elles ne se décochent pas — et celles qu'on peut ajouter à cette personne
 * en particulier. C'est ce second jeu qui rend le système évolutif sans
 * inventer de rôle intermédiaire dont plus personne ne saura, dans six mois,
 * à quoi il sert.
 */
const formPermissions = computed(() => {
  const fromRole = new Set(permissionsOf(form.role))

  return PERMISSION_GROUPS.map((group) => ({
    id: group.id,
    permissions: group.permissions.map((permission) => ({
      id: permission,
      fromRole: fromRole.has(permission),
    })),
  })).filter((group) => group.permissions.length > 0)
})

/** Bascule un droit accordé individuellement. */
function toggleExtraPermission(permission) {
  const index = form.extraPermissions.indexOf(permission)
  if (index === -1) form.extraPermissions.push(permission)
  else form.extraPermissions.splice(index, 1)
}

// Changer de rôle rebat les cartes : un droit désormais donné par le rôle
// n'a plus à figurer dans la liste des ajouts, sinon il compterait deux fois.
watch(
  () => form.role,
  (role) => {
    const fromRole = new Set(permissionsOf(role))
    form.extraPermissions = form.extraPermissions.filter((entry) => !fromRole.has(entry))
  },
)

// Tant que l'identifiant n'a pas été touché, il suit le nom saisi.
watch(
  () => [form.firstName, form.lastName],
  ([first, last]) => {
    if (!usernameTouched.value && !editingId.value) {
      form.username = suggestUsername(first, last)
    }
  },
)

function clearErrors() {
  Object.keys(errors).forEach((key) => delete errors[key])
}

function openCreate() {
  editingId.value = null
  usernameTouched.value = false
  Object.assign(form, blank())
  clearErrors()
  formOpen.value = true
}

function openEdit(user) {
  editingId.value = user.id
  usernameTouched.value = true
  Object.assign(form, {
    firstName: user.firstName,
    lastName: user.lastName,
    username: user.username,
    email: user.email,
    phone: user.phone,
    password: '',
    passwordConfirm: '',
    role: user.role,
    agencyId: user.agencyId,
    status: user.status,
    accessCode: user.accessCode ?? '',
    notes: user.notes ?? '',
    extraPermissions: [...(user.extraPermissions ?? [])],
  })
  clearErrors()
  detailUser.value = null
  formOpen.value = true
}

/** Règle de mot de passe, alignée sur le reste du produit. */
function passwordOk(value) {
  return value.length >= 8 && /[A-Za-z]/.test(value) && /\d/.test(value)
}

function validate() {
  clearErrors()

  if (!form.firstName.trim()) errors.firstName = t('common.required')
  if (!form.lastName.trim()) errors.lastName = t('common.required')
  if (!form.username.trim()) errors.username = t('common.required')

  if (!form.email.trim()) errors.email = t('common.required')
  else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email.trim())) errors.email = t('users.errEmail')

  // À la création le mot de passe est obligatoire ; à la modification,
  // le laisser vide signifie « ne pas y toucher ».
  const wantsPassword = !editingId.value || form.password.length > 0
  if (wantsPassword) {
    if (!passwordOk(form.password)) errors.password = t('users.errPasswordShort')
    else if (form.password !== form.passwordConfirm) {
      errors.passwordConfirm = t('users.errPasswordMatch')
    }
  }

  const code = form.accessCode.trim()
  if (code && !/^\d{6}$/.test(code)) errors.accessCode = t('users.errAccessCode')

  return Object.keys(errors).length === 0
}

/**
 * Traduit un refus en message, sur le champ concerné si possible.
 *
 * Deux origines se mêlent ici : les garde-fous locaux, qui rendent un code
 * connu d'avance, et l'API, qui rend en plus un message rédigé et parfois
 * une erreur par champ. Le message du serveur l'emporte quand il existe :
 * il est plus précis que le nôtre — « ce code d'accès est déjà attribué »
 * vaut mieux que « données invalides ».
 */
function reportFailure(result) {
  // Erreurs de validation renvoyées champ par champ par l'API.
  if (result.fields) {
    let place = false
    for (const [field, message] of Object.entries(result.fields)) {
      if (field in errors || FORM_FIELDS.includes(field)) {
        errors[field] = message
        place = true
      }
    }
    if (place) return
  }

  const known = {
    forbidden: t('users.errForbidden'),
    self: t('users.errSelf'),
    higherRole: t('users.errHigherRole'),
    lastAdmin: t('users.errLastAdmin'),
    emailTaken: t('users.errEmailTaken'),
    usernameTaken: t('users.errUsernameTaken'),
    accessCodeTaken: t('users.errAccessCodeTaken'),
    notFound: t('users.errNotFound'),
    offline: t('users.errOffline'),
  }[result.reason]

  const message = known ?? result.message ?? t('common.unauthorized')

  if (result.field && result.fields?.[result.field]) errors[result.field] = message
  else ui.notify(message, 'error')
}

/** Champs du formulaire — sert à savoir où poser une erreur de l'API. */
const FORM_FIELDS = [
  'firstName',
  'lastName',
  'username',
  'email',
  'phone',
  'role',
  'agencyId',
  'status',
  'accessCode',
  'password',
]

async function submit() {
  if (!validate()) return

  const payload = {
    firstName: form.firstName,
    lastName: form.lastName,
    username: form.username,
    email: form.email,
    phone: form.phone,
    role: form.role,
    agencyId: form.agencyId,
    status: form.status,
    accessCode: form.accessCode,
    notes: form.notes,
    extraPermissions: [...form.extraPermissions],
  }

  const result = editingId.value
    ? await store.update(editingId.value, {
        ...payload,
        ...(form.password ? { password: form.password } : {}),
      })
    : await store.create({ ...payload, password: form.password })

  if (!result.ok) {
    reportFailure(result)
    return
  }

  const wasEditing = Boolean(editingId.value)
  formOpen.value = false

  // Le compte est enregistré ; reste à s'assurer qu'on le voit. La liste
  // revient du serveur triée du plus récent au plus ancien, donc le nouveau
  // compte est en tête — encore faut-il être sur la première page.
  page.value = 1

  // Un filtre posé avant la création peut exclure le compte qui vient de
  // naître : un agent d'Abidjan créé alors que la liste est filtrée sur
  // Dakar n'apparaîtra pas. Sans explication, cela ressemble à une
  // création qui a échoué. On lève donc les filtres et on dit pourquoi.
  if (!wasEditing && result.user && store.isHiddenByFilters(result.user, filters)) {
    resetFilters()
    ui.notify(t('users.createdOutsideFilters', { name: fullName(result.user) }), 'info', 7000)
    return
  }

  ui.notify(wasEditing ? t('users.updated') : t('users.created'))
}

/* ------------------------------------------------------------------ */
/*  Actions de ligne                                                   */
/* ------------------------------------------------------------------ */

/**
 * Désactiver un compte coupe ses sessions en cours : c'est une action
 * sensible, elle se confirme. La réactivation, elle, ne casse rien.
 */
const toDisable = ref(null)

function askToggle(user) {
  if (isActiveUser(user)) toDisable.value = user
  else toggleActive(user)
}

async function confirmDisable() {
  const cible = toDisable.value
  toDisable.value = null
  if (cible) await toggleActive(cible)
}

async function toggleActive(user) {
  const wasActive = isActiveUser(user)
  const result = await store.toggleActive(user.id)

  if (!result.ok) {
    reportFailure(result)
    return
  }

  ui.notify(wasActive ? t('users.deactivated') : t('users.activated'))
}

async function resetPassword(user) {
  const result = await store.resetPassword(user.id)

  if (!result.ok) {
    reportFailure(result)
    return
  }

  // Le mot de passe n'apparaît qu'une fois : le message reste jusqu'à
  // ce qu'on le ferme, pour laisser le temps de le noter.
  ui.notify(
    t('users.passwordReset', { name: fullName(user), password: result.password }),
    'info',
    0,
  )
}

const toDelete = ref(null)

async function confirmDelete() {
  const cible = toDelete.value
  toDelete.value = null
  const result = await store.remove(cible.id)

  if (!result.ok) {
    reportFailure(result)
    return
  }

  ui.notify(t('users.deleted'))
}

/* ------------------------------------------------------------------ */
/*  Export                                                             */
/* ------------------------------------------------------------------ */

function exportCsv() {
  downloadCsv(
    stampedName('cargo-star-utilisateurs'),
    [
      { key: 'lastName', label: t('users.lastName') },
      { key: 'firstName', label: t('users.firstName') },
      { key: 'username', label: t('users.username') },
      { key: 'email', label: t('users.email') },
      { key: 'phone', label: t('users.phone') },
      { key: 'role', label: t('role.label'), format: (row) => t(`role.${row.role}`) },
      {
        key: 'agency',
        label: t('agency.label'),
        format: (row) => agencyById(row.agencyId)?.city ?? '',
      },
      {
        key: 'status',
        label: t('status.label'),
        // Un statut ou une date manquants ne doivent pas faire échouer
        // TOUT l'export : c'est une colonne vide contre un bouton qui ne
        // répond plus, sans rien dire de pourquoi.
        format: (row) =>
          row.status
            ? t(`users.status${row.status.charAt(0).toUpperCase()}${row.status.slice(1)}`)
            : '',
      },
      {
        key: 'createdAt',
        label: t('users.createdAt'),
        format: (row) => (row.createdAt ?? '').slice(0, 10),
      },
    ],
    results.value,
  )
}
</script>

<template>
  <div class="space-y-5">
    <!-- En-tête -->
    <header class="flex flex-wrap items-start justify-between gap-4">
      <div class="max-w-2xl">
        <h2 class="text-lg font-extrabold text-[var(--text-primary)]">{{ t('users.title') }}</h2>
        <p class="mt-1 text-sm leading-relaxed text-[var(--text-muted)]">
          {{ t('users.subtitle') }}
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <BaseButton variant="outline" size="sm" @click="exportCsv">
          <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path
              d="M10 3v9m0 0 3.5-3.5M10 12 6.5 8.5M3 14v2a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-2"
              stroke="currentColor"
              stroke-width="1.6"
              stroke-linecap="round"
              stroke-linejoin="round" />
          </svg>
          {{ t('common.export') }}
        </BaseButton>

        <BaseButton v-if="canManage" variant="accent" @click="openCreate">
          <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path d="M10 4v12M4 10h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
          </svg>
          {{ t('users.create') }}
        </BaseButton>
      </div>
    </header>

    <!-- Statistiques rapides -->
    <section class="grid gap-4 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-5">
      <StatTile
        :label="t('users.statTotal')"
        :value="formatNumber(store.stats.total, locale)"
        icon="M16 19v-1.5a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4V19M9.5 9.5a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM21 19v-1.5a4 4 0 0 0-3-3.87M16 4.13a4 4 0 0 1 0 7.75" />
      <StatTile
        :label="t('users.statActive')"
        :value="formatNumber(store.stats.actifs, locale)"
        icon="M5 13l4 4L19 7" />
      <StatTile
        :label="t('users.statInactive')"
        :value="formatNumber(store.stats.inactifs, locale)"
        :tone="store.stats.inactifs > 0 ? 'critical' : 'neutral'"
        icon="M12 9v4m0 4h.01M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18Z" />
      <StatTile
        :label="t('users.statAdmins')"
        :value="formatNumber(store.stats.administrateurs, locale)"
        icon="M12 3 4 6.5v5c0 4.6 3.4 8.4 8 9.5 4.6-1.1 8-4.9 8-9.5v-5L12 3Z" />
      <StatTile
        :label="t('users.statAgents')"
        :value="formatNumber(store.stats.agents, locale)"
        icon="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-8 8a8 8 0 0 1 16 0" />
    </section>

    <!-- Recherche et filtres -->
    <div class="card p-3">
      <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-5">
        <div class="relative xl:col-span-2">
          <svg
            class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-[var(--text-muted)]"
            viewBox="0 0 20 20"
            fill="none"
            aria-hidden="true">
            <circle cx="9" cy="9" r="5.5" stroke="currentColor" stroke-width="1.7" />
            <path d="m13.5 13.5 3 3" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" />
          </svg>
          <input
            v-model="filters.query"
            type="search"
            :placeholder="t('users.searchPlaceholder')"
            :aria-label="t('common.search')"
            class="h-11 w-full rounded-xl border bg-[var(--surface-1)] pl-9 pr-3 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)]"
            :style="{ borderColor: 'var(--border-strong)' }" />
        </div>

        <BaseSelect v-model="filters.role" :options="roleOptions" :placeholder="t('users.filterRole')" />
        <BaseSelect
          v-model="filters.agencyId"
          :options="agencyOptions"
          :placeholder="t('users.filterAgency')" />
        <BaseSelect
          v-model="filters.status"
          :options="statusOptions"
          :placeholder="t('users.filterStatus')" />
      </div>

      <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
        <p class="text-xs text-[var(--text-muted)]">
          {{ formatNumber(results.length, locale) }} {{ t('common.results', results.length) }}
        </p>
        <button
          v-if="hasFilters"
          type="button"
          class="text-xs font-semibold text-[var(--color-navy-800)] hover:underline"
          @click="resetFilters">
          {{ t('common.reset') }}
        </button>
      </div>
    </div>

    <!-- Panne d'API : l'écran le dit et propose de réessayer, plutôt que
         d'afficher une liste vide qui ferait croire à un réseau sans comptes. -->
    <div
      v-if="store.error"
      class="card flex flex-wrap items-center justify-between gap-3 px-4 py-3"
      :style="{ borderColor: 'var(--state-critical)' }"
      role="alert">
      <div class="flex items-start gap-2">
        <svg
          class="mt-0.5 size-4 shrink-0"
          :style="{ color: 'var(--state-critical)' }"
          viewBox="0 0 20 20"
          fill="none"
          aria-hidden="true">
          <path
            d="M10 6.5v4m0 3h.01M10 2.5 18 17H2L10 2.5Z"
            stroke="currentColor"
            stroke-width="1.7"
            stroke-linecap="round"
            stroke-linejoin="round" />
        </svg>
        <p class="text-xs text-[var(--text-primary)]">{{ store.error.message }}</p>
      </div>

      <BaseButton variant="outline" size="sm" :loading="store.loading" @click="retry">
        {{ t('users.retry') }}
      </BaseButton>
    </div>

    <!-- Tableau -->
    <div class="card overflow-hidden">
      <!-- Premier chargement : on ne montre pas « aucun utilisateur » tant
           que la réponse n'est pas revenue, ce serait un mensonge. -->
      <div
        v-if="store.loading && !store.loaded"
        class="flex flex-col items-center justify-center gap-3 px-6 py-14 text-center">
        <svg
          class="size-7 animate-spin text-[var(--text-muted)]"
          viewBox="0 0 24 24"
          fill="none"
          aria-hidden="true">
          <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2.5" opacity="0.25" />
          <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" />
        </svg>
        <p class="text-sm text-[var(--text-muted)]">{{ t('common.loading') }}</p>
      </div>

      <EmptyState
        v-else-if="!results.length"
        :title="store.error ? t('users.errorTitle') : t('users.emptyTitle')"
        :hint="store.error ? store.error.message : t('users.emptyHint')"
        icon="M16 19v-1.5a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4V19M9.5 9.5a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z" />

      <template v-else>
        <div class="overflow-x-auto">
          <table class="w-full min-w-[62rem] text-sm">
            <thead>
              <tr
                class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                <th class="px-4 py-2.5 font-bold">{{ t('users.colUser') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('users.colContact') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('users.colRole') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('users.colAgency') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('users.colStatus') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('users.colCreated') }}</th>
                <th class="px-4 py-2.5 text-right font-bold">{{ t('common.actions') }}</th>
              </tr>
            </thead>

            <tbody>
              <tr
                v-for="user in paginated"
                :key="user.id"
                class="border-t transition-colors hover:bg-[var(--surface-2)]"
                :style="{ borderColor: 'var(--border-subtle)' }">
                <!-- Identité -->
                <td class="px-4 py-2.5">
                  <div class="flex items-center gap-2.5">
                    <span
                      class="grid size-9 shrink-0 place-items-center rounded-lg text-[11px] font-bold text-white"
                      :style="{
                        background: roleById(user.role)?.accent ?? 'var(--color-navy-800)',
                        opacity: isActiveUser(user) ? 1 : 0.45,
                      }"
                      aria-hidden="true">
                      {{ initialsOf(user) }}
                    </span>

                    <div class="min-w-0">
                      <p class="flex items-center gap-1.5 truncate text-xs font-bold text-[var(--text-primary)]">
                        {{ fullName(user) }}
                        <span
                          v-if="user.id === auth.user?.id"
                          class="rounded px-1 py-px text-[9px] font-bold uppercase"
                          :style="{ background: 'var(--surface-3)', color: 'var(--text-secondary)' }">
                          {{ t('users.you') }}
                        </span>
                      </p>
                      <p class="truncate font-mono text-[11px] text-[var(--text-muted)]">
                        {{ user.username }}
                      </p>
                    </div>
                  </div>
                </td>

                <!-- Contact -->
                <td class="px-3 py-2.5">
                  <p class="truncate text-xs text-[var(--text-secondary)]">{{ user.email }}</p>
                  <p class="truncate text-[11px] text-[var(--text-muted)]">{{ user.phone || '—' }}</p>
                </td>

                <td class="px-3 py-2.5"><RoleBadge :role="user.role" show-scope /></td>

                <td class="px-3 py-2.5 text-xs text-[var(--text-secondary)]">
                  <p class="truncate">{{ agencyById(user.agencyId)?.city }}</p>
                  <p class="truncate text-[11px] text-[var(--text-muted)]">
                    {{ agencyById(user.agencyId)?.country }}
                  </p>
                </td>

                <td class="px-3 py-2.5"><UserStatusPill :status="user.status" /></td>

                <td class="px-3 py-2.5 whitespace-nowrap text-xs text-[var(--text-secondary)]">
                  {{ formatDate(user.createdAt, locale) }}
                </td>

                <!-- Actions -->
                <td class="px-4 py-2.5">
                  <div class="flex items-center justify-end gap-0.5">
                    <button
                      type="button"
                      class="rounded-lg p-1.5 text-[var(--text-muted)] transition-colors hover:bg-[var(--surface-3)] hover:text-[var(--text-primary)]"
                      :title="t('users.viewDetail')"
                      @click="detailUser = user">
                      <span class="sr-only">{{ t('users.viewDetail') }}</span>
                      <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                        <path
                          d="M2 10s3-5.5 8-5.5S18 10 18 10s-3 5.5-8 5.5S2 10 2 10Z"
                          stroke="currentColor"
                          stroke-width="1.5" />
                        <circle cx="10" cy="10" r="2.2" stroke="currentColor" stroke-width="1.5" />
                      </svg>
                    </button>

                    <template v-if="canManage">
                      <button
                        type="button"
                        class="rounded-lg p-1.5 text-[var(--text-muted)] transition-colors hover:bg-[var(--surface-3)] hover:text-[var(--text-primary)] disabled:cursor-not-allowed disabled:opacity-30 disabled:hover:bg-transparent"
                        :disabled="!guardOf(user).ok && guardOf(user).reason !== 'self'"
                        :title="guardOf(user).ok || guardOf(user).reason === 'self'
                          ? t('common.edit')
                          : t(GUARD_MESSAGE[guardOf(user).reason])"
                        @click="openEdit(user)">
                        <span class="sr-only">{{ t('common.edit') }}</span>
                        <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                          <path
                            d="M4 16h3l8-8-3-3-8 8v3Zm9-11 2-2 3 3-2 2"
                            stroke="currentColor"
                            stroke-width="1.6"
                            stroke-linejoin="round" />
                        </svg>
                      </button>

                      <button
                        type="button"
                        class="rounded-lg px-2 py-1 text-[11px] font-semibold text-[var(--text-secondary)] transition-colors hover:bg-[var(--surface-3)] disabled:cursor-not-allowed disabled:opacity-30 disabled:hover:bg-transparent"
                        :disabled="!guardOf(user).ok || (isActiveUser(user) && !guardOf(user).canDisable)"
                        :title="guardOf(user).ok && (!isActiveUser(user) || guardOf(user).canDisable)
                          ? ''
                          : t(GUARD_MESSAGE[guardOf(user).reason])"
                        @click="askToggle(user)">
                        {{ isActiveUser(user) ? t('users.deactivate') : t('users.activate') }}
                      </button>

                      <button
                        type="button"
                        class="rounded-lg p-1.5 transition-colors hover:bg-[var(--state-critical-soft)] disabled:cursor-not-allowed disabled:opacity-30 disabled:hover:bg-transparent"
                        :style="{ color: 'var(--state-critical)' }"
                        :disabled="!guardOf(user).ok"
                        :title="guardOf(user).ok ? t('common.delete') : t(GUARD_MESSAGE[guardOf(user).reason])"
                        @click="toDelete = user">
                        <span class="sr-only">{{ t('common.delete') }}</span>
                        <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                          <path
                            d="M4 6h12M8 6V4h4v2m1 0v10H7V6"
                            stroke="currentColor"
                            stroke-width="1.6"
                            stroke-linecap="round"
                            stroke-linejoin="round" />
                        </svg>
                      </button>
                    </template>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <PagerBar v-model:page="page" v-model:per-page="perPage" :total="results.length" />
      </template>
    </div>

    <!-- ============================================================ -->
    <!--  Fiche utilisateur                                            -->
    <!-- ============================================================ -->
    <BaseModal
      :open="Boolean(detailUser)"
      :title="t('users.detail')"
      :subtitle="detailUser ? fullName(detailUser) : ''"
      @close="detailUser = null">
      <div v-if="detailUser" class="space-y-5">
        <div class="flex flex-wrap items-center gap-4">
          <span
            class="grid size-14 shrink-0 place-items-center rounded-xl text-base font-bold text-white"
            :style="{ background: roleById(detailUser.role)?.accent ?? 'var(--color-navy-800)' }"
            aria-hidden="true">
            {{ initialsOf(detailUser) }}
          </span>

          <div class="min-w-0 flex-1">
            <p class="text-base font-extrabold text-[var(--text-primary)]">
              {{ fullName(detailUser) }}
            </p>
            <p class="font-mono text-xs text-[var(--text-muted)]">{{ detailUser.username }}</p>
            <div class="mt-2 flex flex-wrap items-center gap-2">
              <RoleBadge :role="detailUser.role" />
              <UserStatusPill :status="detailUser.status" />
            </div>
          </div>
        </div>

        <dl class="grid gap-x-6 gap-y-3 border-t pt-4 sm:grid-cols-2"
            :style="{ borderColor: 'var(--border-subtle)' }">
          <div v-for="item in [
            { label: t('users.email'), value: detailUser.email },
            { label: t('users.phone'), value: detailUser.phone || '—' },
            {
              label: t('agency.label'),
              value: `${agencyById(detailUser.agencyId)?.city} · ${agencyById(detailUser.agencyId)?.country}`,
            },
            {
              label: t('users.accessCode'),
              value: detailUser.accessCode || '—',
              mono: true,
            },
            { label: t('users.createdAt'), value: formatDate(detailUser.createdAt, locale) },
            {
              label: t('users.lastLogin'),
              value: detailUser.lastLogin ? formatDateTime(detailUser.lastLogin, locale) : t('users.never'),
            },
          ]" :key="item.label">
            <dt class="text-[11px] text-[var(--text-muted)]">{{ item.label }}</dt>
            <dd
              class="mt-0.5 text-sm font-semibold text-[var(--text-primary)]"
              :class="item.mono ? 'font-mono' : ''">
              {{ item.value }}
            </dd>
          </div>
        </dl>

        <div v-if="detailUser.notes" class="rounded-lg p-3 text-xs" :style="{ background: 'var(--surface-2)' }">
          <p class="mb-1 font-semibold text-[var(--text-secondary)]">{{ t('users.notes') }}</p>
          <p class="text-[var(--text-primary)]">{{ detailUser.notes }}</p>
        </div>

        <!-- Permissions : elles découlent du rôle, elles ne se cochent pas -->
        <div class="border-t pt-4" :style="{ borderColor: 'var(--border-subtle)' }">
          <p class="text-xs font-bold text-[var(--text-primary)]">{{ t('users.permissions') }}</p>
          <p class="mt-0.5 text-[11px] text-[var(--text-muted)]">{{ t('users.permissionsHint') }}</p>

          <div class="mt-3 space-y-3">
            <div v-for="group in detailPermissions" :key="group.id">
              <p class="mb-1.5 text-[10px] font-bold uppercase tracking-wide text-[var(--text-muted)]">
                {{ t(`permissionGroup.${group.id}`) }}
              </p>
              <ul class="flex flex-wrap gap-1.5">
                <li
                  v-for="permission in group.permissions"
                  :key="permission"
                  class="rounded-full border px-2 py-0.5 text-[11px]"
                  :style="{
                    borderColor: 'var(--border-subtle)',
                    background: 'var(--surface-2)',
                    color: 'var(--text-secondary)',
                  }">
                  {{ t(`permission.${permission}`) }}
                </li>
              </ul>
            </div>
          </div>
        </div>
      </div>

      <template #footer>
        <BaseButton variant="ghost" @click="detailUser = null">{{ t('common.close') }}</BaseButton>
        <BaseButton v-if="canManage && detailUser" variant="outline" @click="resetPassword(detailUser)">
          {{ t('users.resetPassword') }}
        </BaseButton>
        <BaseButton v-if="canManage && detailUser" variant="primary" @click="openEdit(detailUser)">
          {{ t('common.edit') }}
        </BaseButton>
      </template>
    </BaseModal>

    <!-- ============================================================ -->
    <!--  Création / modification                                      -->
    <!-- ============================================================ -->
    <BaseModal
      :open="formOpen"
      :title="editingId ? t('users.edit') : t('users.create')"
      size="lg"
      @close="formOpen = false">
      <form class="space-y-6" @submit.prevent="submit">
        <!-- Identité -->
        <fieldset>
          <legend class="mb-3 text-xs font-bold uppercase tracking-wide text-[var(--text-muted)]">
            {{ t('users.sectionIdentity') }}
          </legend>

          <div class="grid gap-4 sm:grid-cols-2">
            <BaseField :label="t('users.lastName')" required :error="errors.lastName">
              <BaseInput v-model="form.lastName" placeholder="Kouassi" :invalid="Boolean(errors.lastName)" />
            </BaseField>

            <BaseField :label="t('users.firstName')" required :error="errors.firstName">
              <BaseInput v-model="form.firstName" placeholder="Jean" :invalid="Boolean(errors.firstName)" />
            </BaseField>

            <BaseField :label="t('users.email')" required :error="errors.email">
              <BaseInput
                v-model="form.email"
                type="email"
                placeholder="jean.kouassi@cargostar.com"
                :invalid="Boolean(errors.email)" />
            </BaseField>

            <BaseField :label="t('users.phone')">
              <BaseInput v-model="form.phone" placeholder="+225 07 00 00 00 00" />
            </BaseField>
          </div>
        </fieldset>

        <!-- Accès -->
        <fieldset class="border-t pt-5" :style="{ borderColor: 'var(--border-subtle)' }">
          <legend class="mb-3 text-xs font-bold uppercase tracking-wide text-[var(--text-muted)]">
            {{ t('users.sectionAccess') }}
          </legend>

          <div class="grid gap-4 sm:grid-cols-2">
            <BaseField
              :label="t('users.username')"
              required
              :hint="editingId ? '' : t('users.usernameHint')"
              :error="errors.username">
              <BaseInput
                v-model="form.username"
                placeholder="j.kouassi"
                :invalid="Boolean(errors.username)"
                @update:model-value="usernameTouched = true" />
            </BaseField>

            <BaseField
              :label="t('users.accessCode')"
              :hint="t('users.accessCodeHint')"
              :error="errors.accessCode">
              <BaseInput
                v-model="form.accessCode"
                placeholder="482913"
                :invalid="Boolean(errors.accessCode)" />
            </BaseField>

            <BaseField
              :label="t('users.password')"
              :required="!editingId"
              :hint="editingId ? t('users.passwordKeep') : ''"
              :error="errors.password">
              <BaseInput
                v-model="form.password"
                type="password"
                placeholder="••••••••"
                :invalid="Boolean(errors.password)" />
            </BaseField>

            <BaseField
              :label="t('users.passwordConfirm')"
              :required="!editingId"
              :error="errors.passwordConfirm">
              <BaseInput
                v-model="form.passwordConfirm"
                type="password"
                placeholder="••••••••"
                :invalid="Boolean(errors.passwordConfirm)" />
            </BaseField>
          </div>
        </fieldset>

        <!-- Rôle et rattachement -->
        <fieldset class="border-t pt-5" :style="{ borderColor: 'var(--border-subtle)' }">
          <legend class="mb-3 text-xs font-bold uppercase tracking-wide text-[var(--text-muted)]">
            {{ t('users.sectionRole') }}
          </legend>

          <div class="grid gap-4 sm:grid-cols-3">
            <BaseField :label="t('role.label')" required :error="errors.role">
              <BaseSelect v-model="form.role" :options="assignable" />
            </BaseField>

            <BaseField :label="t('agency.label')" required>
              <BaseSelect v-model="form.agencyId" :options="agencyOptions" />
            </BaseField>

            <BaseField :label="t('status.label')" required :error="errors.status">
              <BaseSelect v-model="form.status" :options="statusOptions" />
            </BaseField>
          </div>

          <div class="mt-4 rounded-lg p-3" :style="{ background: 'var(--surface-2)' }">
            <p class="text-[11px] font-bold text-[var(--text-primary)]">{{ t('users.permissions') }}</p>
            <p class="mt-0.5 text-[11px] text-[var(--text-muted)]">{{ t('users.permissionsHint') }}</p>

            <div class="mt-2.5 space-y-2">
              <div v-for="group in formPermissions" :key="group.id">
                <p class="mb-1 text-[10px] font-bold uppercase tracking-wide text-[var(--text-muted)]">
                  {{ t(`permissionGroup.${group.id}`) }}
                </p>

                <ul class="flex flex-wrap gap-1.5">
                  <li v-for="permission in group.permissions" :key="permission.id">
                    <!-- Un droit donné par le rôle se lit ; il ne se décoche
                         pas. Pour le retirer, on change de rôle. -->
                    <span
                      v-if="permission.fromRole"
                      class="inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-[11px]"
                      :style="{
                        borderColor: 'var(--border-subtle)',
                        background: 'var(--surface-1)',
                        color: 'var(--text-secondary)',
                      }">
                      <svg class="size-3" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                        <path d="m4 10 4 4 8-8" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" />
                      </svg>
                      {{ t(`permission.${permission.id}`) }}
                    </span>

                    <!-- Les autres s'accordent à la personne, pas au rôle. -->
                    <label
                      v-else
                      class="inline-flex cursor-pointer items-center gap-1.5 rounded-full border px-2 py-0.5 text-[11px] transition-colors"
                      :style="{
                        borderColor: form.extraPermissions.includes(permission.id)
                          ? 'var(--color-navy-800)'
                          : 'var(--border-subtle)',
                        background: form.extraPermissions.includes(permission.id)
                          ? 'var(--surface-1)'
                          : 'transparent',
                        color: form.extraPermissions.includes(permission.id)
                          ? 'var(--text-primary)'
                          : 'var(--text-muted)',
                      }">
                      <input
                        type="checkbox"
                        class="size-3 accent-[var(--color-navy-800)]"
                        :checked="form.extraPermissions.includes(permission.id)"
                        @change="toggleExtraPermission(permission.id)" />
                      {{ t(`permission.${permission.id}`) }}
                    </label>
                  </li>
                </ul>
              </div>
            </div>
          </div>

          <BaseField :label="t('users.notes')" :hint="t('common.optional')" class="mt-4">
            <textarea
              v-model="form.notes"
              rows="2"
              class="w-full rounded-lg border bg-[var(--surface-1)] p-3 text-sm text-[var(--text-primary)]"
              :style="{ borderColor: 'var(--border-strong)' }" />
          </BaseField>
        </fieldset>
      </form>

      <template #footer>
        <BaseButton variant="ghost" @click="formOpen = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="accent" :loading="store.saving" @click="submit">
          {{ t('common.save') }}
        </BaseButton>
      </template>
    </BaseModal>

    <!-- Confirmation de désactivation -->
    <BaseModal
      :open="Boolean(toDisable)"
      :title="t('users.deactivate')"
      size="sm"
      @close="toDisable = null">
      <p class="text-sm text-[var(--text-primary)]">
        {{ t('users.deactivateConfirm', { name: toDisable ? fullName(toDisable) : '' }) }}
      </p>
      <p class="mt-2 text-xs text-[var(--text-muted)]">{{ t('users.deactivateWarning') }}</p>

      <template #footer>
        <BaseButton variant="ghost" @click="toDisable = null">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="danger" :loading="store.saving" @click="confirmDisable">
          {{ t('users.deactivate') }}
        </BaseButton>
      </template>
    </BaseModal>

    <!-- Confirmation de suppression -->
    <BaseModal
      :open="Boolean(toDelete)"
      :title="t('common.delete')"
      size="sm"
      @close="toDelete = null">
      <p class="text-sm text-[var(--text-primary)]">
        {{ t('users.deleteConfirm', { name: toDelete ? fullName(toDelete) : '' }) }}
      </p>
      <p class="mt-2 text-xs" :style="{ color: 'var(--state-critical)' }">
        {{ t('users.deleteWarning') }}
      </p>

      <template #footer>
        <BaseButton variant="ghost" @click="toDelete = null">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="danger" @click="confirmDelete">{{ t('common.delete') }}</BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
