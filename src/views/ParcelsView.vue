<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ModeBadge from '@/components/ui/ModeBadge.vue'
import PagerBar from '@/components/ui/PagerBar.vue'
import ParcelLabel from '@/components/ui/ParcelLabel.vue'
import PaymentBadge from '@/components/ui/PaymentBadge.vue'
import ScanButton from '@/components/ui/ScanButton.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { AGENCIES, agencyById } from '@/data/agencies'
import { downloadCsv, stampedName } from '@/lib/export'
import { formatDate, formatMoney, formatNumber } from '@/lib/format'
import { LABEL_CSS, LABEL_FORMATS, labelSizeOf, readLabelFormat, writeLabelFormat } from '@/lib/label'
import { labelPage, printFragment } from '@/lib/print'
import { PAYMENT_STATUSES, isUnpriced } from '@/lib/parcels'
import { ALL_STATUSES, MODES } from '@/lib/status'
import { useAuthStore } from '@/stores/auth'
import { useCarriersStore } from '@/stores/carriers'
import { useParcelsStore } from '@/stores/parcels'
import { useUiStore } from '@/stores/ui'

/**
 * Liste des colis.
 *
 * Distincte de la liste des expéditions : une expédition est un conteneur,
 * un colis est ce que le client attend. Les deux écrans coexistent parce
 * que les deux questions se posent — « où en est le conteneur ? » et
 * « où en est mon carton ? ».
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const store = useParcelsStore()
const ui = useUiStore()
const carriers = useCarriersStore()

// Les armateurs alimentent le menu de l'empotage : Maersk et MSC en tête.
onMounted(() => carriers.ensureLoaded())

/* ---------------------------------------------------------------- */
/*  Filtres                                                          */
/* ---------------------------------------------------------------- */

const filters = reactive({
  query: '',
  status: route.query.status ?? '',
  mode: '',
  agencyId: '',
  payment: route.query.payment ?? '',
  pending: route.query.pending ?? '',
  // '' tous · 'sans' pas encore empotés · 'avec' déjà rattachés
  container: '',
})

const page = ref(1)
const perPage = ref(15)

/**
 * Les colis, filtrés — dont la file de l'empotage.
 *
 * « Sans conteneur » est le filtre du jour de chargement : on veut voir ce
 * qui reste à affecter, et rien d'autre. Sans lui, l'agent relit toute la
 * liste pour repérer les lignes vides, et en oublie.
 */
const results = computed(() => {
  const base = store.search(filters)
  if (!filters.container) return base

  const empote = filters.container === 'avec'
  return base.filter((parcel) => Boolean(parcel.shipping?.containerNumber) === empote)
})

const containerOptions = computed(() => [
  { value: 'sans', label: t('parcels.filterNoContainer') },
  { value: 'avec', label: t('parcels.filterWithContainer') },
])

const paginated = computed(() =>
  results.value.slice((page.value - 1) * perPage.value, page.value * perPage.value),
)

watch(filters, () => {
  page.value = 1
})
watch(perPage, () => {
  page.value = 1
})

/* ---------------------------------------------------------------- */
/*  Sélection et empotage                                            */
/* ---------------------------------------------------------------- */

/**
 * Colis cochés, par identifiant.
 *
 * Le geste réel de l'empotage : on charge un conteneur, et les quarante
 * colis qui viennent d'y entrer reçoivent tous le même numéro, le même
 * armateur et la même date de départ. Les saisir un par un, c'est quarante
 * allers-retours dans la fiche — et, en pratique, une partie du lot qui
 * reste sans conteneur.
 */
const selected = ref(new Set())

/** La sélection ne survit pas à un changement de filtre : les colis cochés
 *  ne seraient plus à l'écran, et on attribuerait un conteneur à l'aveugle. */
watch(
  () => [filters.query, filters.status, filters.mode, filters.agencyId, filters.payment, filters.container],
  () => selected.value.clear(),
)

function toggle(id) {
  const copie = new Set(selected.value)
  copie.has(id) ? copie.delete(id) : copie.add(id)
  selected.value = copie
}

/**
 * Tout cocher porte sur la PAGE affichée, pas sur les mille résultats.
 *
 * Cocher ce qu'on ne voit pas est le meilleur moyen d'attribuer un
 * conteneur à des colis qu'on n'avait pas l'intention d'empoter.
 */
const allOnPage = computed(
  () => paginated.value.length > 0 && paginated.value.every((parcel) => selected.value.has(parcel.id)),
)

function toggleAll() {
  const copie = new Set(selected.value)

  if (allOnPage.value) for (const parcel of paginated.value) copie.delete(parcel.id)
  else for (const parcel of paginated.value) copie.add(parcel.id)

  selected.value = copie
}

const containerOpen = ref(false)
const containerSaving = ref(false)
const containerErrors = reactive({})
const containerForm = reactive({ carrier: '', containerNumber: '', etd: '' })

const carrierOptions = computed(() =>
  carriers.visible.map((carrier) => ({ value: carrier.id, label: carrier.name })),
)

function openContainer() {
  Object.keys(containerErrors).forEach((key) => delete containerErrors[key])
  containerForm.carrier = ''
  containerForm.containerNumber = ''
  containerForm.etd = ''
  containerOpen.value = true
}

async function submitContainer() {
  Object.keys(containerErrors).forEach((key) => delete containerErrors[key])

  if (!containerForm.carrier) containerErrors.carrier = t('parcels.err.carrierRequired')
  if (!containerForm.containerNumber.trim()) {
    containerErrors.containerNumber = t('common.required')
  }

  if (Object.keys(containerErrors).length) return

  containerSaving.value = true

  const result = await store.assignContainer([...selected.value], {
    carrier: containerForm.carrier,
    containerNumber: containerForm.containerNumber.trim().toUpperCase(),
    etd: containerForm.etd,
  })

  containerSaving.value = false

  if (!result.ok) {
    // Le numéro est vérifié par le serveur selon la norme ISO 6346 : son
    // message dit lequel des sept chiffres ne colle pas, ce qu'un libellé
    // générique ferait perdre.
    containerErrors.containerNumber =
      result.error?.errors?.conteneur || result.error?.message || t('parcels.err.api')
    return
  }

  containerOpen.value = false
  selected.value = new Set()
  ui.notify(result.message)
}

/* ---------------------------------------------------------------- */
/*  Étiquette                                                        */
/* ---------------------------------------------------------------- */

/**
 * L'étiquette s'imprime depuis la ligne, sans ouvrir la fiche.
 *
 * Après un empotage, on imprime quarante étiquettes d'affilée : passer par
 * la fiche à chaque fois ajoute deux clics et un aller-retour par colis.
 */
const labelParcel = ref(null)
const labelFormat = ref(readLabelFormat())
watch(labelFormat, writeLabelFormat)

const labelFormatOptions = computed(() =>
  LABEL_FORMATS.map((format) => ({
    value: format.id,
    label: t(`parcels.labelFormat.${format.id}`),
  })),
)

function printLabel() {
  const { w, h } = labelSizeOf(labelFormat.value)

  printFragment({
    elementId: 'cs-label-liste',
    title: labelParcel.value.reference,
    // La page prend EXACTEMENT la taille de l'étiquette : sans cela, le
    // navigateur retombe sur le papier par défaut de l'imprimante — A4 le
    // plus souvent — et pose la vignette au milieu de la feuille.
    page: labelPage(w, h),
    css: 'body{margin:0;background:#fff}' + LABEL_CSS,
  })
}

/* ---------------------------------------------------------------- */
/*  Suppression                                                      */
/* ---------------------------------------------------------------- */

/**
 * Supprimer un colis se confirme, et se justifie.
 *
 * Une suppression sans confirmation, sur une ligne de tableau au milieu de
 * cinquante autres, se fait par erreur au moins une fois par semaine. Et
 * une suppression sans motif ne s'explique plus : six mois après, personne
 * ne sait si le colis était un doublon ou s'il a disparu de l'entrepôt.
 *
 * Côté serveur, le colis est marqué supprimé et non effacé : il quitte les
 * listes et les compteurs, mais qui, quand et pourquoi restent lisibles
 * dans l'historique.
 */
const canDelete = computed(() => auth.allowed('parcel.delete'))

const pendingDelete = ref(null)
const deleteReason = ref('')
const deleteError = ref('')
const deleting = ref(false)

function askDelete(parcel) {
  pendingDelete.value = parcel
  deleteReason.value = ''
  deleteError.value = ''
}

async function confirmDelete() {
  if (deleteReason.value.trim().length < 3) {
    deleteError.value = t('parcels.err.reason')
    return
  }

  deleting.value = true
  const reference = pendingDelete.value.reference
  const result = await store.removeParcel(pendingDelete.value.id, deleteReason.value.trim())
  deleting.value = false

  if (!result.ok) {
    // Le serveur refuse un colis déjà réglé, et le dit. Écraser ce message
    // par un libellé générique priverait l'agent de la seule information
    // qui lui dit quoi faire ensuite.
    deleteError.value = result.error?.message || t(`parcels.err.${result.reason}`)
    return
  }

  pendingDelete.value = null
  ui.notify(t('parcels.deleted', { reference }))
}


// Le tableau de bord envoie ici avec un filtre dans l'URL. Le suivre sur
// changement de route évite qu'un second clic sur une autre file laisse
// l'écran sur l'ancien filtre.
watch(
  () => route.query,
  (query) => {
    filters.status = query.status ?? ''
    filters.payment = query.payment ?? ''
    filters.pending = query.pending ?? ''
  },
)

const hasFilters = computed(
  () =>
    filters.container ||
    filters.query ||
    filters.status ||
    filters.mode ||
    filters.agencyId ||
    filters.payment ||
    filters.pending,
)

function resetFilters() {
  Object.assign(filters, { query: '', status: '', mode: '', agencyId: '', payment: '', pending: '' })
  if (Object.keys(route.query).length) router.replace({ name: 'parcels' })
}

const statusOptions = computed(() =>
  // `ALL_STATUSES` : sans « À recevoir », les colis annoncés par les
  // clients seraient introuvables autrement qu'en faisant défiler le reste.
  ALL_STATUSES.map((status) => ({ value: status, label: t(`status.${status}`) })),
)
const modeOptions = computed(() =>
  MODES.map((mode) => ({ value: mode, label: t(`mode.${mode}`) })),
)
const agencyOptions = computed(() =>
  AGENCIES.map((agency) => ({ value: agency.id, label: `${agency.city} · ${agency.country}` })),
)
const paymentOptions = computed(() =>
  PAYMENT_STATUSES.map((status) => ({ value: status, label: t(`payment.${status}`) })),
)

/* ---------------------------------------------------------------- */
/*  Totaux de la sélection courante                                  */
/* ---------------------------------------------------------------- */

const totals = computed(() => {
  const due = results.value.reduce((sum, parcel) => sum + parcel.pricing.total, 0)
  const balance = results.value.reduce((sum, parcel) => sum + parcel.payment.balance, 0)

  return {
    count: results.value.length,
    due,
    balance,
    unpaid: results.value.filter((parcel) => parcel.payment.status !== 'paid').length,
  }
})

/* ---------------------------------------------------------------- */
/*  Export                                                           */
/* ---------------------------------------------------------------- */

function exportCsv() {
  downloadCsv(
    stampedName('cargo-star-colis'),
    [
      { key: 'reference', label: t('parcels.reference') },
      { key: 'productName', label: t('parcels.product') },
      { key: 'recipient', label: t('parcels.recipient'), format: (row) => row.recipient.name },
      { key: 'phone', label: t('parcels.phone'), format: (row) => row.recipient.phone },
      { key: 'account', label: t('parcels.account'), format: (row) => row.recipient.accountId ?? '' },
      { key: 'mode', label: t('mode.label'), format: (row) => t(`mode.${row.mode}`) },
      { key: 'status', label: t('status.label'), format: (row) => t(`status.${row.status}`) },
      {
        key: 'origin',
        label: t('agency.origin'),
        format: (row) => agencyById(row.originAgencyId)?.city ?? '',
      },
      {
        key: 'destination',
        label: t('agency.destination'),
        format: (row) => agencyById(row.destinationAgencyId)?.city ?? '',
      },
      { key: 'measure', label: t('parcels.measure'), format: (row) => row.pricing.measure },
      { key: 'unit', label: t('parcels.unit'), format: (row) => (row.pricing.unit === 'kg' ? 'kg' : 'CBM') },
      { key: 'total', label: t('parcels.total'), format: (row) => row.pricing.total },
      { key: 'paid', label: t('parcels.paid'), format: (row) => row.payment.paidAmount },
      { key: 'balance', label: t('parcels.balance'), format: (row) => row.payment.balance },
      { key: 'createdAt', label: t('parcels.createdAt'), format: (row) => row.createdAt.slice(0, 10) },
    ],
    results.value,
  )
}
</script>

<template>
  <div class="space-y-4">
    <!-- Barre d'actions -->
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1 text-sm">
        <p class="text-[var(--text-muted)]">
          {{ formatNumber(totals.count, locale) }} {{ t('common.results', totals.count) }}
        </p>
        <p class="font-semibold text-[var(--text-primary)] tabular-nums">
          {{ formatMoney(totals.due, locale) }}
        </p>
        <p v-if="totals.balance > 0" class="text-xs font-semibold tabular-nums" :style="{ color: 'var(--state-critical)' }">
          {{ t('parcels.outstanding') }} {{ formatMoney(totals.balance, locale) }}
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <!-- Scanner remplace la page « Scanner » : le geste appartient à la
             liste des colis, puisqu'on scanne POUR en ouvrir un. -->
        <ScanButton />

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

        <BaseButton
          v-if="auth.allowed('parcel.create')"
          variant="accent"
          size="sm"
          @click="router.push({ name: 'parcel-new' })">
          <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path d="M10 4v12M4 10h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
          </svg>
          {{ t('parcels.create') }}
        </BaseButton>
      </div>
    </div>

    <!-- Bandeau de file de travail, quand on arrive depuis le tableau de bord -->
    <div
      v-if="filters.pending"
      class="card flex flex-wrap items-center justify-between gap-3 px-4 py-3"
      :style="{ borderColor: 'var(--border-strong)' }">
      <p class="text-sm">
        <span class="font-semibold text-[var(--text-primary)]">
          {{ t(`statusAction.${filters.pending}`) }}
        </span>
        <span class="text-[var(--text-muted)]"> · {{ t('parcels.pendingCount', totals.count) }}</span>
      </p>

      <button
        type="button"
        class="text-xs font-semibold text-[var(--color-navy-800)] hover:underline"
        @click="resetFilters">
        {{ t('common.reset') }}
      </button>
    </div>

    <!-- Filtres -->
    <div class="card p-3">
      <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-6">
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
            :placeholder="t('parcels.searchPlaceholder')"
            class="h-11 w-full rounded-xl border bg-[var(--surface-1)] pl-9 pr-3 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)]"
            :style="{ borderColor: 'var(--border-strong)' }" />
        </div>

        <BaseSelect v-model="filters.status" :options="statusOptions" :placeholder="t('status.label')" />
        <BaseSelect v-model="filters.mode" :options="modeOptions" :placeholder="t('mode.label')" />
        <BaseSelect v-model="filters.agencyId" :options="agencyOptions" :placeholder="t('agency.label')" />
        <BaseSelect v-model="filters.payment" :options="paymentOptions" :placeholder="t('payment.label')" />
      </div>

      <button
        v-if="hasFilters"
        type="button"
        class="mt-2 text-xs font-semibold text-[var(--color-navy-800)] hover:underline"
        @click="resetFilters">
        {{ t('common.reset') }}
      </button>
    </div>

    <!-- Tableau -->
    <!--
      Barre d'empotage.

      Elle n'apparaît qu'une fois des colis cochés : une barre d'actions
      toujours visible mais inactive occupe la place et n'apprend rien.
    -->
    <div
      v-if="selected.size"
      class="flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3"
      :style="{ borderColor: 'var(--border-strong)', background: 'var(--surface-2)' }">
      <p class="text-sm font-semibold text-[var(--text-primary)]">
        {{ t('parcels.selectedCount', { n: selected.size }) }}
      </p>

      <div class="flex flex-wrap items-center gap-2">
        <BaseButton variant="ghost" size="sm" @click="selected = new Set()">
          {{ t('parcels.clearSelection') }}
        </BaseButton>
        <BaseButton variant="accent" size="sm" @click="openContainer">
          {{ t('parcels.assignContainer') }}
        </BaseButton>
      </div>
    </div>

    <div class="card overflow-hidden">
      <EmptyState
        v-if="!results.length"
        :title="t('common.noResults')"
        :hint="t('parcels.emptyHint')" />

      <template v-else>
        <div class="overflow-x-auto">
          <table class="w-full min-w-[68rem] text-sm">
            <thead>
              <tr class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                <!-- Tout cocher porte sur la PAGE affichée, pas sur les
                     mille résultats : cocher ce qu'on ne voit pas est le
                     meilleur moyen d'empoter des colis par surprise. -->
                <th class="w-10 px-3 py-2.5">
                  <input
                    type="checkbox"
                    class="size-4 rounded"
                    :checked="allOnPage"
                    :title="t('parcels.selectPage')"
                    @change="toggleAll" />
                </th>
                <th class="px-4 py-2.5 font-bold">{{ t('parcels.reference') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('parcels.recipient') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('mode.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('agency.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('status.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('shipping.container') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('parcels.measure') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('parcels.total') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('payment.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('parcels.collection') }}</th>
                <th class="px-4 py-2.5 font-bold">{{ t('parcels.createdAt') }}</th>
                <th class="px-3 py-2.5">
                  <span class="sr-only">{{ t('parcels.printLabel') }}</span>
                </th>
                <th v-if="canDelete" class="px-3 py-2.5">
                  <span class="sr-only">{{ t('common.actions') }}</span>
                </th>
              </tr>
            </thead>

            <tbody>
              <tr
                v-for="parcel in paginated"
                :key="parcel.id"
                class="border-t transition-colors hover:bg-[var(--surface-2)]"
                :style="{ borderColor: 'var(--border-subtle)' }">
                <td class="px-3 py-2.5">
                  <input
                    type="checkbox"
                    class="size-4 rounded"
                    :checked="selected.has(parcel.id)"
                    @change="toggle(parcel.id)" />
                </td>

                <td class="px-4 py-2.5">
                  <RouterLink
                    :to="{ name: 'parcel-detail', params: { id: parcel.id } }"
                    class="font-mono text-xs font-bold text-[var(--text-primary)] hover:underline">
                    {{ parcel.reference }}
                  </RouterLink>
                  <p class="mt-0.5 max-w-[16rem] truncate text-[11px] text-[var(--text-muted)]">
                    {{ parcel.productName || parcel.description }}
                  </p>
                </td>

                <td class="px-3 py-2.5">
                  <p class="text-xs font-medium text-[var(--text-primary)]">
                    {{ parcel.recipient.name }}
                  </p>
                  <p class="font-mono text-[11px] text-[var(--text-muted)]">
                    {{ parcel.recipient.accountId ?? t('parcels.noAccount') }}
                  </p>
                </td>

                <td class="px-3 py-2.5"><ModeBadge :mode="parcel.mode" /></td>

                <td class="px-3 py-2.5 text-xs whitespace-nowrap text-[var(--text-secondary)]">
                  {{ agencyById(parcel.originAgencyId)?.city }}
                  <span class="text-[var(--text-muted)]">→</span>
                  {{ agencyById(parcel.destinationAgencyId)?.city }}

                  <!-- Qui a enregistré le colis dans cette agence. C'est la
                       personne qu'on appelle quand une mesure ou un
                       destinataire ne colle pas. -->
                  <p class="text-[11px] text-[var(--text-muted)]">
                    {{ parcel.createdBy || '—' }}
                  </p>
                </td>

                <td class="px-3 py-2.5"><StatusBadge :status="parcel.status" size="sm" /></td>

                <!--
                  Le conteneur, cliquable vers la page de suivi de l'armateur.

                  C'est le geste le plus fréquent quand un client appelle :
                  il demande où est son colis, et la réponse est sur le site
                  de la compagnie. Le lien s'ouvre dans un onglet à part —
                  revenir en arrière ferait perdre les filtres de la liste.

                  `noopener` n'est pas décoratif : sans lui, la page ouverte
                  garde une prise sur celle-ci par `window.opener`.
                -->
                <td class="px-3 py-2.5 whitespace-nowrap">
                  <a
                    v-if="parcel.shipping?.containerNumber && parcel.shipping?.trackingUrl"
                    :href="parcel.shipping.trackingUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    :title="t('parcels.openTracking')"
                    class="inline-flex items-center gap-1 font-mono text-[11px] font-bold text-[var(--text-primary)] hover:underline">
                    {{ parcel.shipping.containerNumber }}
                    <svg class="size-3 shrink-0 opacity-60" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                      <path
                        d="M6 3h7v7M13 3 6.5 9.5M11 10.5V13H3V5h2.5"
                        stroke="currentColor"
                        stroke-width="1.4"
                        stroke-linecap="round"
                        stroke-linejoin="round" />
                    </svg>
                  </a>

                  <span
                    v-else-if="parcel.shipping?.containerNumber"
                    class="font-mono text-[11px] font-bold text-[var(--text-primary)]">
                    {{ parcel.shipping.containerNumber }}
                  </span>

                  <span v-else class="text-[11px] text-[var(--text-muted)]">
                    {{ t('parcels.noContainer') }}
                  </span>

                  <p
                    v-if="parcel.shipping?.carrierName"
                    class="text-[11px] text-[var(--text-muted)]">
                    {{ parcel.shipping.carrierName }}
                  </p>
                </td>

                <td class="px-3 py-2.5 text-right text-xs whitespace-nowrap tabular-nums">
                  {{ formatNumber(parcel.pricing.measure, locale, 2) }}
                  <span class="text-[var(--text-muted)]">
                    {{ parcel.pricing.unit === 'kg' ? 'kg' : 'm³' }}
                  </span>
                </td>

                <td class="px-3 py-2.5 text-right text-xs font-semibold tabular-nums">
                  <!--
                    Un colis annoncé par le client n'est pas encore tarifé :
                    ses mesures se constatent à l'entrepôt. « 0 » se lirait
                    « gratuit », un tiret dit qu'on ne sait pas encore.
                  -->
                  {{ isUnpriced(parcel) ? '—' : formatMoney(parcel.pricing.total, locale) }}
                  <p
                    v-if="parcel.payment.balance > 0"
                    class="text-[11px] font-medium"
                    :style="{ color: 'var(--state-critical)' }">
                    {{ formatMoney(parcel.payment.balance, locale) }}
                  </p>
                </td>

                <td class="px-3 py-2.5">
                  <PaymentBadge v-if="!isUnpriced(parcel)" :status="parcel.payment.status" size="sm" />
                </td>

                <!--
                  Le retrait : quand, et à qui.

                  « Par » est la personne qui a EMPORTÉ le colis, pas l'agent
                  qui a posé l'étape — celui-là figure dans l'historique.
                  C'est cette colonne qu'on lit quand un client affirme
                  n'avoir rien reçu.
                -->
                <td class="px-3 py-2.5 text-xs whitespace-nowrap">
                  <template v-if="parcel.collection?.at">
                    <p class="text-[var(--text-secondary)]">
                      {{ formatDate(parcel.collection.at, locale) }}
                    </p>
                    <p class="text-[11px] text-[var(--text-muted)]">
                      {{ parcel.collection.by || t('parcels.collectedByUnknown') }}
                    </p>
                  </template>
                  <span v-else class="text-[11px] text-[var(--text-muted)]">—</span>
                </td>

                <td class="px-4 py-2.5 text-xs whitespace-nowrap text-[var(--text-secondary)]">
                  {{ formatDate(parcel.createdAt, locale) }}
                </td>

                <td class="px-3 py-2.5 text-right">
                  <button
                    type="button"
                    class="rounded-lg p-1.5 text-[var(--text-muted)] transition-colors hover:bg-[var(--surface-3)] hover:text-[var(--text-primary)]"
                    :title="t('parcels.printLabel')"
                    @click="labelParcel = parcel">
                    <span class="sr-only">{{ t('parcels.printLabel') }}</span>
                    <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                      <path
                        d="M6 7V3.5h8V7M5 7h10v6H5V7Zm2 6v3.5h6V13"
                        stroke="currentColor"
                        stroke-width="1.5"
                        stroke-linejoin="round" />
                    </svg>
                  </button>
                </td>

                <td v-if="canDelete" class="px-3 py-2.5 text-right">
                  <button
                    type="button"
                    class="rounded-lg p-1.5 text-[var(--text-muted)] transition-colors hover:bg-[var(--surface-3)] hover:text-brand-red-600"
                    :title="t('parcels.delete')"
                    @click="askDelete(parcel)">
                    <span class="sr-only">{{ t('parcels.delete') }}</span>
                    <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                      <path
                        d="M4 6h12M8 6V4.5h4V6M6 6l.7 9.5h6.6L14 6M8.6 9v4M11.4 9v4"
                        stroke="currentColor"
                        stroke-width="1.5"
                        stroke-linecap="round"
                        stroke-linejoin="round" />
                    </svg>
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <PagerBar v-model:page="page" v-model:per-page="perPage" :total="results.length" />
      </template>
    </div>

    <!-- Empotage : un conteneur pour toute la sélection -->
    <BaseModal
      :open="containerOpen"
      :title="t('parcels.assignContainer')"
      :subtitle="t('parcels.selectedCount', { n: selected.size })"
      size="md"
      @close="containerOpen = false">
      <div class="grid gap-3 sm:grid-cols-2">
        <BaseField :label="t('shipping.carrier')" required :error="containerErrors.carrier">
          <BaseSelect
            v-model="containerForm.carrier"
            :options="carrierOptions"
            :placeholder="t('shipping.noCarrier')" />
        </BaseField>

        <BaseField
          :label="t('shipping.container')"
          :hint="t('parcels.containerHint')"
          required
          :error="containerErrors.containerNumber">
          <BaseInput
            v-model="containerForm.containerNumber"
            placeholder="MSKU1234567"
            :invalid="Boolean(containerErrors.containerNumber)" />
        </BaseField>

        <BaseField :label="t('parcels.etd')" :hint="t('common.optional')" class="sm:col-span-2">
          <BaseInput v-model="containerForm.etd" type="date" />
        </BaseField>

        <p class="text-xs text-[var(--text-muted)] sm:col-span-2">
          {{ t('parcels.assignContainerHint') }}
        </p>
      </div>

      <template #footer>
        <BaseButton variant="ghost" @click="containerOpen = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="accent" :loading="containerSaving" @click="submitContainer">
          {{ t('common.save') }}
        </BaseButton>
      </template>
    </BaseModal>

    <!-- Étiquette, imprimée depuis la ligne -->
    <BaseModal
      :open="Boolean(labelParcel)"
      :title="t('parcels.printLabel')"
      :subtitle="labelParcel?.reference ?? ''"
      size="lg"
      @close="labelParcel = null">
      <BaseField :label="t('parcels.labelFormatLabel')" :hint="t('parcels.labelFormatHint')">
        <BaseSelect v-model="labelFormat" :options="labelFormatOptions" />
      </BaseField>

      <ParcelLabel
        v-if="labelParcel"
        :parcel="labelParcel"
        :format="labelFormat"
        dom-id="cs-label-liste"
        class="mt-3" />

      <template #footer>
        <BaseButton variant="ghost" @click="labelParcel = null">{{ t('common.close') }}</BaseButton>
        <BaseButton variant="accent" @click="printLabel">{{ t('parcels.print') }}</BaseButton>
      </template>
    </BaseModal>

    <!-- Confirmation de suppression -->
    <BaseModal
      :open="Boolean(pendingDelete)"
      :title="t('parcels.delete')"
      :subtitle="pendingDelete ? t('parcels.deleteConfirm', { reference: pendingDelete.reference }) : ''"
      size="sm"
      @close="pendingDelete = null">
      <div class="space-y-3">
        <p class="text-sm text-[var(--text-secondary)]">{{ t('parcels.deleteHint') }}</p>

        <!-- Le motif est obligatoire : c'est lui qu'on lira six mois plus
             tard, et sans lui la trace ne dit rien d'utile. -->
        <BaseField :label="t('parcels.deleteReason')" required :error="deleteError">
          <BaseInput
            v-model="deleteReason"
            :placeholder="t('parcels.deleteReasonPlaceholder')"
            :invalid="Boolean(deleteError)" />
        </BaseField>
      </div>

      <template #footer>
        <BaseButton variant="ghost" @click="pendingDelete = null">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="danger" :loading="deleting" @click="confirmDelete">
          {{ t('parcels.delete') }}
        </BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
