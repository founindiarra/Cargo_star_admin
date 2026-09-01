<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

import StatTile from '@/components/charts/StatTile.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import { downloadCsv, stampedName } from '@/lib/export'
import { USER_STATUSES } from '@/lib/roles'
import { formatDate, formatDateTime, formatMoney, formatNumber } from '@/lib/format'
import { clientAccountsApi } from '@/lib/api'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'
import { useUsersStore } from '@/stores/users'

/**
 * Page Clients.
 *
 * Elle ne double pas « Utilisateurs ». Celle-là administre le PERSONNEL :
 * créer un agent, lui donner une agence et des permissions. Celle-ci répond
 * à une question commerciale, et ce n'est pas la même journée de travail :
 *
 *   Combien de clients ont installé l'application ? Lesquels s'en servent
 *   vraiment ? Lesquels expédient beaucoup ? Lesquels doivent de l'argent ?
 *
 * D'où le tableau : identité, dernière connexion, colis, solde. Et d'où la
 * colonne qui compte le plus, celle qui est vide — un compte créé et jamais
 * rouvert est un client qu'on a perdu en route, et on ne le voit nulle part
 * ailleurs.
 */
const { t, locale } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const ui = useUiStore()
const users = useUsersStore()

const rows = ref([])
const summary = ref({})
const loading = ref(false)
const failed = ref(false)

const filters = reactive({ query: '', status: '', sort: 'recent', neverLoggedIn: false })

/** Seul un rôle qui administre les comptes peut suspendre ou réinitialiser. */
const canManage = computed(() => auth.allowed('user.manage'))

async function load() {
  loading.value = true
  failed.value = false

  try {
    const { rows: liste, summary: entete } = await clientAccountsApi.list(filters)
    rows.value = liste
    summary.value = entete
  } catch (error) {
    // On ne vide pas la liste déjà affichée : une coupure réseau ne doit pas
    // effacer de l'écran ce que l'agent était en train de lire.
    failed.value = true
    ui.notify(error?.message ?? t('clientAccounts.loadFailed'), 'error')
  } finally {
    loading.value = false
  }
}

onMounted(load)

/**
 * La recherche est envoyée au serveur, pas filtrée ici.
 *
 * Filtrer localement voudrait dire charger tous les comptes d'abord — ce qui
 * marche à cent clients et s'écroule à dix mille. Le serveur plafonne déjà
 * à cinq cents lignes ; la recherche est ce qui permet d'aller au-delà.
 */
let debounce = null
function onSearch() {
  clearTimeout(debounce)
  debounce = setTimeout(load, 280)
}

function applyFilter() {
  load()
}

/* ------------------------------------------------------------------ */
/*  Lecture                                                            */
/* ------------------------------------------------------------------ */

/*
 * Les libellés d'état viennent du dictionnaire `users`, où ils vivent déjà :
 * un compte suspendu se dit pareil qu'on regarde un agent ou un client, et
 * en recopier une seconde traduction les ferait diverger le jour où l'un des
 * deux est reformulé.
 */
const statusOptions = computed(() => [
  { value: '', label: t('clientAccounts.allStatuses') },
  ...USER_STATUSES.map((id) => ({
    value: id,
    label: t(`users.status${id.charAt(0).toUpperCase()}${id.slice(1)}`),
  })),
])

const sortOptions = computed(() => [
  { value: 'recent', label: t('clientAccounts.sortRecent') },
  { value: 'connexion', label: t('clientAccounts.sortLogin') },
  { value: 'colis', label: t('clientAccounts.sortParcels') },
  { value: 'solde', label: t('clientAccounts.sortBalance') },
  { value: 'nom', label: t('clientAccounts.sortName') },
])

/**
 * « Il y a trois jours », plutôt qu'une date.
 *
 * La question posée à cette colonne n'est pas « quand exactement » mais
 * « est-ce récent ». Une date brute oblige à faire le calcul de tête, pour
 * chaque ligne. La date exacte reste en infobulle.
 */
function sinceLabel(iso) {
  if (!iso) return null

  const days = Math.floor((Date.now() - new Date(iso).getTime()) / 86_400_000)

  if (Number.isNaN(days)) return null
  if (days <= 0) return t('clientAccounts.today')
  if (days === 1) return t('clientAccounts.yesterday')
  if (days < 30) return t('clientAccounts.daysAgo', { days })
  if (days < 365) return t('clientAccounts.monthsAgo', { months: Math.floor(days / 30) })

  return t('clientAccounts.yearsAgo', { years: Math.floor(days / 365) })
}

/** Vert récent, gris tiède, rouge pour l'absence — lue d'un coup d'œil. */
function loginTone(iso) {
  if (!iso) return 'var(--color-red-600)'

  const days = Math.floor((Date.now() - new Date(iso).getTime()) / 86_400_000)
  if (days <= 30) return 'var(--color-green-600)'

  return 'var(--text-muted)'
}

function initialsOf(row) {
  const parts = (row.name ?? '').trim().split(/\s+/).filter(Boolean)
  if (parts.length === 0) return '?'

  return (parts[0][0] + (parts[1]?.[0] ?? '')).toUpperCase()
}

/* ------------------------------------------------------------------ */
/*  Actions sur le compte                                              */
/* ------------------------------------------------------------------ */

const detail = ref(null)
const busy = ref('')

/**
 * Suspendre, ou réactiver.
 *
 * Un compte suspendu perd ses sessions immédiatement : le serveur
 * incrémente la version du jeton. C'est ce qu'on veut d'une suspension —
 * un client qui reste connecté sur son téléphone n'est pas suspendu.
 */
async function toggleStatus(row) {
  const next = row.status === 'actif' ? 'suspendu' : 'actif'
  busy.value = row.id

  // Le store rend `{ ok, reason }` plutôt que de lever : un refus du
  // serveur — dernier administrateur, rôle supérieur — est une réponse
  // prévue, pas un incident.
  const result = await users.setStatus(row.id, next)
  busy.value = ''

  if (!result.ok) {
    ui.notify(result.message ?? t('common.error'), 'error')
    return
  }

  row.status = next
  row.active = next === 'actif'

  ui.notify(next === 'actif' ? t('clientAccounts.reactivated') : t('clientAccounts.suspended'))
}

/**
 * Réinitialisation du mot de passe.
 *
 * Le serveur en tire un nouveau et le renvoie une seule fois : il n'est
 * stocké nulle part en clair, et il n'y a pas de seconde chance de le lire.
 * C'est pourquoi il s'affiche dans une fenêtre qu'on ferme sciemment,
 * plutôt que dans un message qui disparaît tout seul.
 */
const freshPassword = ref(null)

async function resetPassword(row) {
  busy.value = row.id

  const result = await users.resetPassword(row.id)
  busy.value = ''

  if (!result.ok || !result.password) {
    ui.notify(result.message ?? t('common.error'), 'error')
    return
  }

  freshPassword.value = { name: row.name, phone: row.phone, password: result.password }
}

/** Ses colis, dans la liste habituelle — filtrée sur son numéro. */
function openParcels(row) {
  router.push({ name: 'parcels', query: { q: row.phoneLocal || row.phone || row.name } })
}

function exportCsv() {
  downloadCsv(
    stampedName('clients'),
    [
      t('clientAccounts.colClient'),
      t('common.phone'),
      t('common.email'),
      t('clientAccounts.colCity'),
      t('clientAccounts.colRegistered'),
      t('clientAccounts.colLastLogin'),
      t('clientAccounts.colParcels'),
      t('clientAccounts.colVolume'),
      t('clientAccounts.colPaid'),
      t('clientAccounts.colBalance'),
      t('users.colStatus'),
    ],
    rows.value.map((row) => [
      row.name,
      row.phone ?? '',
      row.email ?? '',
      row.city ?? '',
      row.registeredAt ? formatDate(row.registeredAt, locale.value) : '',
      // La chaîne vide dit « jamais » sans ambiguïté dans un tableur, là où
      // un tiret se lirait comme une donnée.
      row.lastLogin ? formatDateTime(row.lastLogin, locale.value) : '',
      row.parcels.count,
      row.parcels.cbm,
      row.parcels.paid,
      row.parcels.balance,
      row.status,
    ]),
  )
}
</script>

<template>
  <div class="space-y-5">
    <header class="flex flex-wrap items-start justify-between gap-4">
      <div class="max-w-2xl">
        <h2 class="text-lg font-extrabold text-[var(--text-primary)]">{{ t('clientAccounts.title') }}</h2>
        <p class="mt-1 text-sm leading-relaxed text-[var(--text-muted)]">
          {{ t('clientAccounts.subtitle') }}
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <BaseButton variant="outline" size="sm" :disabled="rows.length === 0" @click="exportCsv">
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

        <BaseButton variant="ghost" size="sm" :disabled="loading" @click="load">
          {{ t('common.refresh') }}
        </BaseButton>
      </div>
    </header>

    <!-- Les compteurs portent sur tout le réseau, jamais sur la page filtrée -->
    <section class="grid gap-4 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-5">
      <StatTile
        :label="t('clientAccounts.statRegistered')"
        :value="formatNumber(summary.inscrits ?? 0, locale)"
        icon="M16 19v-1.5a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4V19M9.5 9.5a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z" />
      <StatTile
        :label="t('clientAccounts.statActive30')"
        :value="formatNumber(summary.actifs30j ?? 0, locale)"
        icon="M5 13l4 4L19 7" />
      <StatTile
        :label="t('clientAccounts.statNew30')"
        :value="formatNumber(summary.nouveaux30j ?? 0, locale)"
        icon="M12 5v14M5 12h14" />
      <StatTile
        :label="t('clientAccounts.statNever')"
        :value="formatNumber(summary.jamais ?? 0, locale)"
        :tone="(summary.jamais ?? 0) > 0 ? 'critical' : 'neutral'"
        icon="M12 9v4m0 4h.01M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18Z" />
      <StatTile
        :label="t('clientAccounts.statBlocked')"
        :value="formatNumber(summary.bloques ?? 0, locale)"
        :tone="(summary.bloques ?? 0) > 0 ? 'warning' : 'neutral'"
        icon="M6 10V7a6 6 0 1 1 12 0v3M5 10h14v10H5V10Z" />
    </section>

    <div class="card p-3">
      <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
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
            :placeholder="t('clientAccounts.searchPlaceholder')"
            :aria-label="t('common.search')"
            class="h-11 w-full rounded-xl border bg-[var(--surface-1)] pl-9 pr-3 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)]"
            :style="{ borderColor: 'var(--border-strong)' }"
            @input="onSearch" />
        </div>

        <BaseSelect v-model="filters.status" :options="statusOptions" @update:model-value="applyFilter" />
        <BaseSelect v-model="filters.sort" :options="sortOptions" @update:model-value="applyFilter" />
      </div>

      <label class="mt-2 flex w-fit cursor-pointer items-center gap-2 text-xs text-[var(--text-secondary)]">
        <input
          v-model="filters.neverLoggedIn"
          type="checkbox"
          class="size-4 rounded"
          @change="applyFilter" />
        {{ t('clientAccounts.onlyNever') }}
      </label>
    </div>

    <div class="card overflow-hidden">
      <p v-if="loading && rows.length === 0" class="p-8 text-center text-sm text-[var(--text-muted)]">
        {{ t('common.loading') }}
      </p>

      <EmptyState
        v-else-if="rows.length === 0"
        :title="failed ? t('clientAccounts.loadFailed') : t('clientAccounts.empty')"
        :hint="failed ? t('clientAccounts.loadFailedHint') : t('clientAccounts.emptyHint')"
        icon="M16 19v-1.5a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4V19M9.5 9.5a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z">
        <BaseButton variant="outline" size="sm" @click="load">{{ t('common.retry') }}</BaseButton>
      </EmptyState>

      <div v-else class="overflow-x-auto">
        <table class="w-full min-w-[64rem] text-sm">
          <thead>
            <tr class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
              <th class="px-4 py-2.5 font-bold">{{ t('clientAccounts.colClient') }}</th>
              <th class="px-3 py-2.5 font-bold">{{ t('clientAccounts.colContact') }}</th>
              <th class="px-3 py-2.5 font-bold">{{ t('clientAccounts.colRegistered') }}</th>
              <th class="px-3 py-2.5 font-bold">{{ t('clientAccounts.colLastLogin') }}</th>
              <th class="px-3 py-2.5 text-right font-bold">{{ t('clientAccounts.colParcels') }}</th>
              <th class="px-3 py-2.5 text-right font-bold">{{ t('clientAccounts.colBalance') }}</th>
              <th class="px-4 py-2.5 text-right font-bold">{{ t('common.actions') }}</th>
            </tr>
          </thead>

          <tbody>
            <tr
              v-for="row in rows"
              :key="row.id"
              class="border-t transition-colors hover:bg-[var(--surface-2)]"
              :style="{ borderColor: 'var(--border-subtle)' }">
              <td class="px-4 py-2.5">
                <div class="flex items-center gap-2.5">
                  <span
                    class="grid size-9 shrink-0 place-items-center rounded-lg text-[11px] font-bold text-white"
                    :style="{
                      background: 'var(--color-navy-800)',
                      opacity: row.active ? 1 : 0.45,
                    }"
                    aria-hidden="true">
                    {{ initialsOf(row) }}
                  </span>

                  <div class="min-w-0">
                    <p class="truncate text-xs font-bold text-[var(--text-primary)]">{{ row.name }}</p>
                    <p class="truncate text-[11px] text-[var(--text-muted)]">
                      {{ row.city || '—' }}
                      <span
                        v-if="row.claims.open > 0"
                        class="ml-1 rounded px-1 py-px text-[9px] font-bold uppercase"
                        :style="{ background: 'var(--color-red-100)', color: 'var(--color-red-700)' }">
                        {{ t('clientAccounts.openClaims', { count: row.claims.open }) }}
                      </span>
                    </p>
                  </div>
                </div>
              </td>

              <td class="px-3 py-2.5">
                <p class="truncate text-xs text-[var(--text-secondary)]">{{ row.phone || '—' }}</p>
                <p class="truncate text-[11px] text-[var(--text-muted)]">{{ row.email || '—' }}</p>
              </td>

              <td class="px-3 py-2.5 text-xs text-[var(--text-secondary)]">
                {{ row.registeredAt ? formatDate(row.registeredAt, locale) : '—' }}
              </td>

              <!-- L'absence est l'information : elle se dit, elle ne se tiret pas -->
              <td class="px-3 py-2.5">
                <p
                  class="text-xs font-semibold"
                  :style="{ color: loginTone(row.lastLogin) }"
                  :title="row.lastLogin ? formatDateTime(row.lastLogin, locale) : ''">
                  {{ row.lastLogin ? sinceLabel(row.lastLogin) : t('clientAccounts.never') }}
                </p>
              </td>

              <td class="px-3 py-2.5 text-right">
                <p class="text-xs font-bold text-[var(--text-primary)]">
                  {{ formatNumber(row.parcels.count, locale) }}
                </p>
                <p class="text-[11px] text-[var(--text-muted)]">
                  {{ formatNumber(row.parcels.cbm, locale, 2) }} m³
                </p>
              </td>

              <td class="px-3 py-2.5 text-right">
                <p
                  class="text-xs font-bold"
                  :style="{
                    color: row.parcels.balance > 0 ? 'var(--color-red-600)' : 'var(--text-secondary)',
                  }">
                  {{ formatMoney(row.parcels.balance, locale) }}
                </p>
                <p class="text-[11px] text-[var(--text-muted)]">
                  {{ t('clientAccounts.paidShort') }} {{ formatMoney(row.parcels.paid, locale) }}
                </p>
              </td>

              <td class="px-4 py-2.5">
                <div class="flex items-center justify-end gap-1.5">
                  <BaseButton
                    variant="ghost"
                    size="sm"
                    :disabled="row.parcels.count === 0"
                    @click="openParcels(row)">
                    {{ t('clientAccounts.seeParcels') }}
                  </BaseButton>

                  <BaseButton variant="outline" size="sm" @click="detail = row">
                    {{ t('common.details') }}
                  </BaseButton>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Fiche : le détail, et les gestes qui engagent -->
    <BaseModal
      :open="detail !== null"
      :title="detail?.name ?? ''"
      :subtitle="detail?.phone ?? ''"
      size="md"
      @close="detail = null">
      <div v-if="detail" class="space-y-4">
        <dl class="grid grid-cols-2 gap-3 text-sm">
          <div>
            <dt class="text-[11px] uppercase text-[var(--text-muted)]">{{ t('common.email') }}</dt>
            <dd class="text-[var(--text-primary)]">{{ detail.email || '—' }}</dd>
          </div>
          <div>
            <dt class="text-[11px] uppercase text-[var(--text-muted)]">{{ t('clientAccounts.colCity') }}</dt>
            <dd class="text-[var(--text-primary)]">{{ detail.city || '—' }}</dd>
          </div>
          <div>
            <dt class="text-[11px] uppercase text-[var(--text-muted)]">
              {{ t('clientAccounts.colRegistered') }}
            </dt>
            <dd class="text-[var(--text-primary)]">
              {{ detail.registeredAt ? formatDate(detail.registeredAt, locale) : '—' }}
            </dd>
          </div>
          <div>
            <dt class="text-[11px] uppercase text-[var(--text-muted)]">
              {{ t('clientAccounts.colLastLogin') }}
            </dt>
            <dd :style="{ color: loginTone(detail.lastLogin) }" class="font-semibold">
              {{ detail.lastLogin ? formatDateTime(detail.lastLogin, locale) : t('clientAccounts.never') }}
            </dd>
          </div>
          <div>
            <dt class="text-[11px] uppercase text-[var(--text-muted)]">{{ t('clientAccounts.colParcels') }}</dt>
            <dd class="text-[var(--text-primary)]">
              {{ formatNumber(detail.parcels.count, locale) }} ·
              {{ formatNumber(detail.parcels.cbm, locale, 2) }} m³
            </dd>
          </div>
          <div>
            <dt class="text-[11px] uppercase text-[var(--text-muted)]">{{ t('clientAccounts.colBalance') }}</dt>
            <dd class="font-bold text-[var(--text-primary)]">
              {{ formatMoney(detail.parcels.balance, locale) }}
            </dd>
          </div>
        </dl>

        <p v-if="!canManage" class="text-xs text-[var(--text-muted)]">
          {{ t('clientAccounts.needManage') }}
        </p>
      </div>

      <template #footer>
        <BaseButton variant="ghost" @click="detail = null">{{ t('common.close') }}</BaseButton>

        <template v-if="detail && canManage">
          <BaseButton
            variant="outline"
            :loading="busy === detail.id"
            @click="resetPassword(detail)">
            {{ t('clientAccounts.resetPassword') }}
          </BaseButton>

          <BaseButton
            :variant="detail.status === 'actif' ? 'danger' : 'accent'"
            :loading="busy === detail.id"
            @click="toggleStatus(detail)">
            {{ detail.status === 'actif' ? t('clientAccounts.suspend') : t('clientAccounts.reactivate') }}
          </BaseButton>
        </template>
      </template>
    </BaseModal>

    <!-- Le mot de passe ne s'affiche qu'une fois : on ferme sciemment -->
    <BaseModal
      :open="freshPassword !== null"
      :title="t('clientAccounts.newPassword')"
      :subtitle="freshPassword?.name ?? ''"
      size="sm"
      @close="freshPassword = null">
      <div v-if="freshPassword" class="space-y-3">
        <p class="text-sm text-[var(--text-secondary)]">{{ t('clientAccounts.newPasswordHint') }}</p>

        <p
          class="select-all rounded-xl px-4 py-3 text-center font-mono text-lg font-bold tracking-widest"
          :style="{ background: 'var(--surface-2)', color: 'var(--text-primary)' }">
          {{ freshPassword.password }}
        </p>

        <p class="text-xs text-[var(--text-muted)]">{{ t('clientAccounts.newPasswordOnce') }}</p>
      </div>

      <template #footer>
        <BaseButton variant="accent" @click="freshPassword = null">{{ t('common.done') }}</BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
