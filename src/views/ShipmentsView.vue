<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRouter } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ModeBadge from '@/components/ui/ModeBadge.vue'
import PagerBar from '@/components/ui/PagerBar.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { AGENCIES, DESTINATION_AGENCIES, ORIGIN_AGENCIES, agencyById } from '@/data/agencies'
import { downloadCsv, stampedName } from '@/lib/export'
import { formatCbm, formatDate, formatMoney, formatNumber } from '@/lib/format'
import { MODES, STATUSES, isLate } from '@/lib/status'
import { useAuthStore } from '@/stores/auth'
import { useCarriersStore } from '@/stores/carriers'
import { useShipmentsStore } from '@/stores/shipments'
import { useUiStore } from '@/stores/ui'

const { t, locale } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const store = useShipmentsStore()
const ui = useUiStore()

/* ---------------------------------------------------------------- */
/*  Filtres                                                          */
/* ---------------------------------------------------------------- */

const filters = reactive({ query: '', status: '', mode: '', agencyId: '' })
const page = ref(1)
const perPage = ref(15)

const results = computed(() => store.search(filters))

const paginated = computed(() =>
  results.value.slice((page.value - 1) * perPage.value, page.value * perPage.value),
)

// Un changement de filtre remet en page 1 : rester en page 7 d'une liste
// qui n'en compte plus que 2 donne un écran vide inexplicable.
watch(filters, () => {
  page.value = 1
})
watch(perPage, () => {
  page.value = 1
})

const hasFilters = computed(
  () => filters.query || filters.status || filters.mode || filters.agencyId,
)

function resetFilters() {
  filters.query = ''
  filters.status = ''
  filters.mode = ''
  filters.agencyId = ''
}

const statusOptions = computed(() =>
  STATUSES.map((status) => ({ value: status, label: t(`status.${status}`) })),
)
const modeOptions = computed(() =>
  MODES.map((mode) => ({ value: mode, label: t(`mode.${mode}`) })),
)
const agencyOptions = computed(() =>
  AGENCIES.map((agency) => ({ value: agency.id, label: `${agency.city} · ${agency.country}` })),
)

/* ---------------------------------------------------------------- */
/*  Création et modification                                         */
/* ---------------------------------------------------------------- */

const modalOpen = ref(false)
const carriers = useCarriersStore()

/*
 * Armateurs et expéditions viennent de la base à l'ouverture de l'écran.
 * Maersk et MSC remontent en tête : ce sont ceux qu'on rattache le plus
 * souvent, et dérouler toute la liste pour les atteindre est le genre de
 * frottement qui fait qu'on ne renseigne plus le conteneur.
 */
onMounted(() => {
  carriers.ensureLoaded()
  store.load()
})

const carrierOptions = computed(() =>
  carriers.visible.map((carrier) => ({ value: carrier.id, label: carrier.name })),
)

const editingId = ref(null)
const errors = reactive({})

const blank = () => ({
  blNumber: '',
  containerNumber: '',
  sealNumber: '',
  mode: 'mer',
  originAgencyId: ORIGIN_AGENCIES[0].id,
  destAgencyId: DESTINATION_AGENCIES[0].id,
  carrier: '',
  vessel: '',
  etd: '',
  eta: '',
  notes: '',
})

const form = reactive(blank())

function openCreate() {
  editingId.value = null
  Object.assign(form, blank())
  Object.keys(errors).forEach((key) => delete errors[key])
  modalOpen.value = true
}

function openEdit(shipment) {
  editingId.value = shipment.id
  Object.assign(form, {
    blNumber: shipment.blNumber,
    containerNumber: shipment.containerNumber,
    sealNumber: shipment.sealNumber,
    mode: shipment.mode,
    originAgencyId: shipment.originAgencyId,
    destAgencyId: shipment.destAgencyId,
    carrier: shipment.carrier,
    vessel: shipment.vessel,
    etd: shipment.etd?.slice(0, 10) ?? '',
    eta: shipment.eta?.slice(0, 10) ?? '',
    notes: shipment.notes ?? '',
  })
  Object.keys(errors).forEach((key) => delete errors[key])
  modalOpen.value = true
}

function validate() {
  Object.keys(errors).forEach((key) => delete errors[key])

  if (!form.blNumber.trim()) errors.blNumber = t('common.required')
  if (!form.carrier) errors.carrier = t('parcels.err.carrierRequired')
  if (!form.etd) errors.etd = t('common.required')
  if (!form.eta) errors.eta = t('common.required')

  // Une arrivée avant le départ est presque toujours une inversion de
  // saisie : mieux vaut la refuser tout de suite.
  if (form.etd && form.eta && new Date(form.eta) < new Date(form.etd)) {
    errors.eta = t('common.required')
  }

  return Object.keys(errors).length === 0
}

const saving = ref(false)

async function submit() {
  if (!validate()) return

  const payload = {
    blNumber: form.blNumber.trim(),
    containerNumber: form.containerNumber.trim(),
    carrier: form.carrier,
    vessel: form.vessel.trim(),
    mode: form.mode,
    originAgencyId: form.originAgencyId,
    // L'API nomme l'agence d'arrivée `destinationAgencyId` ; l'écran l'appelle
    // `destAgencyId` depuis toujours. La traduction se fait ici, une fois.
    destinationAgencyId: form.destAgencyId,
    etd: form.etd ? new Date(form.etd).toISOString() : '',
    eta: form.eta ? new Date(form.eta).toISOString() : '',
  }

  saving.value = true
  const result = editingId.value
    ? await store.updateShipment(editingId.value, payload)
    : await store.createShipment(payload)
  saving.value = false

  if (!result.ok) {
    // Le serveur vérifie le numéro de conteneur selon la norme ISO 6346 et
    // refuse un connaissement déjà pris : ses messages disent lequel des
    // deux, ce qu'un libellé générique ferait perdre.
    const champs = result.error?.errors ?? {}
    errors.blNumber = champs.blNumber ?? ''
    errors.containerNumber = champs.containerNumber ?? ''
    errors.carrier = champs.carrier ?? ''

    if (!champs.blNumber && !champs.containerNumber && !champs.carrier) {
      ui.notify(result.error?.message || t('parcels.err.api'), 'error')
    }
    return
  }

  modalOpen.value = false

  if (editingId.value) {
    ui.notify(t('shipments.updated'))
    return
  }

  ui.notify(t('shipments.created'))
  router.push({ name: 'shipment-detail', params: { id: result.shipment.id } })
}

/* ---------------------------------------------------------------- */
/*  Suppression                                                      */
/* ---------------------------------------------------------------- */

const toDelete = ref(null)

const deleting = ref(false)

async function confirmDelete() {
  if (!toDelete.value) return

  deleting.value = true
  const result = await store.deleteShipment(toDelete.value.id)
  deleting.value = false

  if (!result.ok) {
    // « 12 colis sont rattachés à ce conteneur » en dit plus qu'un refus
    // muet : le message porte le nombre à détacher.
    ui.notify(result.error?.message || t('parcels.err.api'), 'error')
    return
  }

  toDelete.value = null
  ui.notify(t('shipments.deleted'))
}

/* ---------------------------------------------------------------- */
/*  Export                                                           */
/* ---------------------------------------------------------------- */

function exportCsv() {
  downloadCsv(
    stampedName('cargo-star-expeditions'),
    [
      { key: 'blNumber', label: t('shipments.blNumber') },
      { key: 'containerNumber', label: t('shipments.container') },
      { key: 'mode', label: t('mode.label'), format: (row) => t(`mode.${row.mode}`) },
      { key: 'status', label: t('status.label'), format: (row) => t(`status.${row.status}`) },
      {
        key: 'origin',
        label: t('agency.origin'),
        format: (row) => agencyById(row.originAgencyId)?.city ?? '',
      },
      {
        key: 'dest',
        label: t('agency.destination'),
        format: (row) => agencyById(row.destAgencyId)?.city ?? '',
      },
      { key: 'etd', label: t('shipments.etd'), format: (row) => row.etd.slice(0, 10) },
      { key: 'eta', label: t('shipments.eta'), format: (row) => row.eta.slice(0, 10) },
      { key: 'parcelCount', label: t('shipments.parcels') },
      { key: 'totalCbm', label: t('shipments.volume') },
      { key: 'totalAmount', label: t('shipments.amount') },
    ],
    results.value,
  )
}
</script>

<template>
  <div class="space-y-4">
    <!-- Barre d'actions -->
    <div class="flex flex-wrap items-center justify-between gap-3">
      <p class="text-sm text-[var(--text-muted)]">
        {{ formatNumber(results.length, locale) }} {{ t('common.results', results.length) }}
      </p>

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

        <BaseButton
          v-if="auth.allowed('shipment.create')"
          variant="accent"
          size="sm"
          @click="openCreate">
          <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path d="M10 4v12M4 10h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
          </svg>
          {{ t('shipments.create') }}
        </BaseButton>
      </div>
    </div>

    <!-- Filtres : une seule rangée, au-dessus du tableau -->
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
            :placeholder="t('common.searchPlaceholder')"
            class="h-11 w-full rounded-xl border bg-[var(--surface-1)] pl-9 pr-3 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)]"
            :style="{ borderColor: 'var(--border-strong)' }" />
        </div>

        <BaseSelect
          v-model="filters.status"
          :options="statusOptions"
          :placeholder="t('shipments.filterStatus')" />
        <BaseSelect
          v-model="filters.mode"
          :options="modeOptions"
          :placeholder="t('shipments.filterMode')" />
        <BaseSelect
          v-model="filters.agencyId"
          :options="agencyOptions"
          :placeholder="t('shipments.filterAgency')" />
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
    <div class="card overflow-hidden">
      <EmptyState
        v-if="!results.length"
        :title="t('common.noResults')"
        :hint="t('common.noResultsHint')" />

      <template v-else>
        <div class="overflow-x-auto">
          <table class="w-full min-w-[62rem] text-sm">
            <thead>
              <tr
                class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                <th class="px-4 py-2.5 font-bold">{{ t('shipments.blNumber') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('mode.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('agency.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('status.label') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('shipments.parcels') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('shipments.volume') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('shipments.amount') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('shipments.eta') }}</th>
                <th class="px-4 py-2.5 text-right font-bold">{{ t('common.actions') }}</th>
              </tr>
            </thead>

            <tbody>
              <tr
                v-for="shipment in paginated"
                :key="shipment.id"
                class="border-t transition-colors hover:bg-[var(--surface-2)]"
                :style="{ borderColor: 'var(--border-subtle)' }">
                <td class="px-4 py-2.5">
                  <RouterLink
                    :to="{ name: 'shipment-detail', params: { id: shipment.id } }"
                    class="font-mono text-xs font-bold text-[var(--text-primary)] hover:underline">
                    {{ shipment.blNumber }}
                  </RouterLink>
                  <p class="mt-0.5 font-mono text-[11px] text-[var(--text-muted)]">
                    {{ shipment.containerNumber }}
                  </p>
                </td>

                <td class="px-3 py-2.5"><ModeBadge :mode="shipment.mode" /></td>

                <td class="px-3 py-2.5 text-xs text-[var(--text-secondary)]">
                  {{ agencyById(shipment.originAgencyId)?.city }}
                  <span class="text-[var(--text-muted)]">→</span>
                  {{ agencyById(shipment.destAgencyId)?.city }}
                </td>

                <td class="px-3 py-2.5">
                  <StatusBadge :status="shipment.status" :late="isLate(shipment)" size="sm" />
                </td>

                <td class="px-3 py-2.5 text-right text-xs tabular-nums">
                  {{ formatNumber(shipment.parcelCount, locale) }}
                </td>
                <td class="px-3 py-2.5 text-right text-xs tabular-nums">
                  {{ formatCbm(shipment.totalCbm, locale) }}
                </td>
                <td class="px-3 py-2.5 text-right text-xs font-semibold tabular-nums">
                  {{ formatMoney(shipment.totalAmount, locale) }}
                </td>
                <td class="px-3 py-2.5 text-xs whitespace-nowrap text-[var(--text-secondary)]">
                  {{ formatDate(shipment.eta, locale) }}
                </td>

                <td class="px-4 py-2.5">
                  <div class="flex items-center justify-end gap-1">
                    <button
                      v-if="auth.allowed('shipment.edit')"
                      type="button"
                      class="rounded-lg p-1.5 text-[var(--text-muted)] transition-colors hover:bg-[var(--surface-3)] hover:text-[var(--text-primary)]"
                      :title="t('common.edit')"
                      @click="openEdit(shipment)">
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
                      v-if="auth.allowed('shipment.delete')"
                      type="button"
                      class="rounded-lg p-1.5 transition-colors hover:bg-[var(--state-critical-soft)]"
                      :style="{ color: 'var(--state-critical)' }"
                      :title="t('common.delete')"
                      @click="toDelete = shipment">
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
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <PagerBar
          v-model:page="page"
          v-model:per-page="perPage"
          :total="results.length" />
      </template>
    </div>

    <!-- Formulaire -->
    <BaseModal
      :open="modalOpen"
      :title="editingId ? t('shipments.edit') : t('shipments.create')"
      size="lg"
      @close="modalOpen = false">
      <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="submit">
        <BaseField :label="t('shipments.blNumber')" required :error="errors.blNumber">
          <BaseInput v-model="form.blNumber" placeholder="BL-CS-2026-0049" :invalid="Boolean(errors.blNumber)" />
        </BaseField>

        <BaseField :label="t('shipments.container')">
          <BaseInput v-model="form.containerNumber" placeholder="CSLU1234567" />
        </BaseField>

        <BaseField :label="t('mode.label')" required>
          <BaseSelect v-model="form.mode" :options="modeOptions" />
        </BaseField>

        <BaseField :label="t('shipments.seal')">
          <BaseInput v-model="form.sealNumber" placeholder="SL-482913" />
        </BaseField>

        <BaseField :label="t('agency.origin')" required>
          <BaseSelect
            v-model="form.originAgencyId"
            :options="ORIGIN_AGENCIES.map((a) => ({ value: a.id, label: `${a.city} · ${a.country}` }))" />
        </BaseField>

        <BaseField :label="t('agency.destination')" required>
          <BaseSelect
            v-model="form.destAgencyId"
            :options="DESTINATION_AGENCIES.map((a) => ({ value: a.id, label: `${a.city} · ${a.country}` }))" />
        </BaseField>

        <BaseField :label="t('shipments.etd')" required :error="errors.etd">
          <BaseInput v-model="form.etd" type="date" :invalid="Boolean(errors.etd)" />
        </BaseField>

        <BaseField :label="t('shipments.eta')" required :error="errors.eta">
          <BaseInput v-model="form.eta" type="date" :invalid="Boolean(errors.eta)" />
        </BaseField>

        <!-- L'armateur est CHOISI, pas tapé : c'est lui qui détermine la
             page de suivi du conteneur, et « CMA-CGM » tapé à la main n'y
             mènerait pas. -->
        <BaseField :label="t('shipments.carrier')" required :error="errors.carrier">
          <BaseSelect
            v-model="form.carrier"
            :options="carrierOptions"
            :placeholder="t('shipping.noCarrier')" />
        </BaseField>

        <BaseField :label="t('shipments.vessel')">
          <BaseInput v-model="form.vessel" placeholder="MV Sahel Star" />
        </BaseField>

        <BaseField :label="t('shipments.notes')" :hint="t('common.optional')" class="sm:col-span-2">
          <textarea
            v-model="form.notes"
            rows="2"
            class="w-full rounded-lg border bg-[var(--surface-1)] p-3 text-sm text-[var(--text-primary)]"
            :style="{ borderColor: 'var(--border-strong)' }" />
        </BaseField>
      </form>

      <template #footer>
        <BaseButton variant="ghost" @click="modalOpen = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="accent" @click="submit">{{ t('common.save') }}</BaseButton>
      </template>
    </BaseModal>

    <!-- Confirmation de suppression -->
    <BaseModal
      :open="Boolean(toDelete)"
      :title="t('common.delete')"
      size="sm"
      @close="toDelete = null">
      <p class="text-sm text-[var(--text-primary)]">
        {{ t('shipments.deleteConfirm', { bl: toDelete?.blNumber, count: toDelete?.parcelCount }) }}
      </p>
      <p class="mt-2 text-xs font-medium" :style="{ color: 'var(--state-critical)' }">
        {{ t('shipments.deleteWarning') }}
      </p>

      <template #footer>
        <BaseButton variant="ghost" @click="toDelete = null">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="danger" @click="confirmDelete">{{ t('common.delete') }}</BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
