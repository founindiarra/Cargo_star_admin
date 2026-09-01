<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ModeBadge from '@/components/ui/ModeBadge.vue'
import PaymentBadge from '@/components/ui/PaymentBadge.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { AGENCIES, agencyById } from '@/data/agencies'
import { formatDate, formatMoney } from '@/lib/format'
import { MODES, STATUSES, isLate } from '@/lib/status'
import { canApplyStatus } from '@/lib/roles'
import { useAuthStore } from '@/stores/auth'
import { useParcelsStore } from '@/stores/parcels'
import { useShipmentsStore } from '@/stores/shipments'
import { useUiStore } from '@/stores/ui'

/**
 * Traitement par lot, sur deux périmètres distincts.
 *
 * Un conteneur et un colis n'avancent pas ensemble : le conteneur part,
 * les colis qu'il transporte partent aussi, mais un colis peut être resté
 * à quai. Les deux listes restent donc séparées, avec leurs propres
 * sélections — mêler les deux ferait avancer des colis qu'on n'a pas vus.
 */
const { t, locale } = useI18n()
const auth = useAuthStore()
const store = useShipmentsStore()
const parcelsStore = useParcelsStore()
const ui = useUiStore()

const scope = ref('parcels') // parcels | shipments

/* ================================================================== */
/*  Expéditions — comportement d'origine, inchangé                     */
/* ================================================================== */

const filters = reactive({ query: '', status: '', mode: '', agencyId: '' })
const selected = ref(new Set())
/** 'next' fait avancer chaque expédition d'une étape, chacune depuis la sienne. */
const target = ref('next')

const results = computed(() => store.search(filters).filter((s) => s.status !== 'collected'))

const selectedIds = computed(() => [...selected.value])

const preview = computed(() => store.previewBatch(selectedIds.value, target.value))

const allVisibleSelected = computed(
  () => results.value.length > 0 && results.value.every((s) => selected.value.has(s.id)),
)

// Un filtre qui change ne doit pas garder sélectionnées des lignes devenues
// invisibles : on ne veut jamais faire avancer ce qu'on ne voit plus.
watch(results, (list) => {
  const ids = new Set(list.map((s) => s.id))
  selected.value = new Set([...selected.value].filter((id) => ids.has(id)))
})

function toggle(id) {
  const next = new Set(selected.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  selected.value = next
}

function toggleAll() {
  selected.value = allVisibleSelected.value ? new Set() : new Set(results.value.map((s) => s.id))
}

const targetOptions = computed(() => [
  { value: 'next', label: t('batch.autoNext') },
  ...STATUSES.map((status) => ({ value: status, label: t(`status.${status}`) })),
])

const statusOptions = computed(() =>
  STATUSES.filter((status) => status !== 'collected').map((status) => ({
    value: status,
    label: t(`status.${status}`),
  })),
)
const modeOptions = computed(() => MODES.map((mode) => ({ value: mode, label: t(`mode.${mode}`) })))
const agencyOptions = computed(() =>
  AGENCIES.map((agency) => ({ value: agency.id, label: `${agency.city} · ${agency.country}` })),
)

async function apply() {
  if (!selectedIds.value.length) {
    ui.notify(t('batch.noneSelected'), 'error')
    return
  }

  const result = await store.applyBatch(selectedIds.value, target.value)

  ui.notify(
    t('batch.done', { count: result.applied.length, alerts: result.alerts }) +
      (result.skipped.length ? ` · ${t('batch.skipped', { count: result.skipped.length })}` : ''),
    result.applied.length ? 'success' : 'error',
  )

  selected.value = new Set()
}

/* ================================================================== */
/*  Colis                                                              */
/* ================================================================== */

const pFilters = reactive({ query: '', status: '', mode: '', agencyId: '', shipmentId: '' })
const pSelected = ref(new Set())
const pTarget = ref('departed')
const pForm = reactive({ date: new Date().toISOString().slice(0, 10), note: '' })

const pResults = computed(() =>
  parcelsStore.search(pFilters).filter((parcel) => parcel.status !== 'collected'),
)

const pSelectedIds = computed(() => [...pSelected.value])

const pPreview = computed(() => parcelsStore.previewBatch(pSelectedIds.value, pTarget.value))

const pAllSelected = computed(
  () => pResults.value.length > 0 && pResults.value.every((p) => pSelected.value.has(p.id)),
)

watch(pResults, (list) => {
  const ids = new Set(list.map((p) => p.id))
  pSelected.value = new Set([...pSelected.value].filter((id) => ids.has(id)))
})

// Changer d'étape vide la sélection : les colis éligibles ne sont pas les
// mêmes, et garder une sélection devenue inapplicable ne mène qu'à un lot
// entièrement ignoré.
watch(pTarget, () => {
  pSelected.value = new Set()
})

function pToggle(id) {
  const next = new Set(pSelected.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  pSelected.value = next
}

function pToggleAll() {
  pSelected.value = pAllSelected.value ? new Set() : new Set(pResults.value.map((p) => p.id))
}

/**
 * Étapes proposées, verrouillées selon le rôle. Une étape interdite reste
 * dans la liste, désactivée : savoir qu'elle existe évite de chercher.
 */
const pTargetOptions = computed(() => [
  { value: 'next', label: t('batch.autoNext') },
  ...STATUSES.map((status) => ({
    value: status,
    label: canApplyStatus(auth.role, status)
      ? t(`status.${status}`)
      : `${t(`status.${status}`)} — ${t('common.unauthorized')}`,
  })),
])

const pAllowed = computed(
  () => pTarget.value === 'next' || canApplyStatus(auth.role, pTarget.value),
)

/** Expéditions ouvertes : filtrer un lot par conteneur est le geste courant. */
const pShipmentOptions = computed(() =>
  store.visible
    .filter((shipment) => shipment.status !== 'collected')
    .slice(0, 40)
    .map((shipment) => ({ value: shipment.id, label: shipment.blNumber })),
)

async function pApply() {
  if (!pSelectedIds.value.length) {
    ui.notify(t('batch.noneSelected'), 'error')
    return
  }
  if (!pAllowed.value) {
    ui.notify(t('common.unauthorized'), 'error')
    return
  }

  const result = await parcelsStore.applyBatch(pSelectedIds.value, {
    status: pTarget.value,
    date: pForm.date,
    note: pForm.note,
  })

  if (!result.ok) {
    ui.notify(t(`parcels.err.${result.reason}`), 'error')
    return
  }

  ui.notify(
    t('batch.done', { count: result.applied.length, alerts: result.alerts }) +
      (result.skipped.length ? ` · ${t('batch.skipped', { count: result.skipped.length })}` : ''),
    result.applied.length ? 'success' : 'error',
  )

  pSelected.value = new Set()
  pForm.note = ''
}
</script>

<template>
  <div class="space-y-4">
    <!-- Périmètre : colis ou conteneurs -->
    <div
      class="inline-flex rounded-lg border p-0.5"
      :style="{ borderColor: 'var(--border-strong)', background: 'var(--surface-1)' }"
      role="tablist">
      <button
        v-for="option in ['parcels', 'shipments']"
        :key="option"
        type="button"
        role="tab"
        :aria-selected="scope === option"
        class="rounded-md px-3 py-1.5 text-xs font-semibold transition-colors"
        :style="{
          background: scope === option ? 'var(--color-navy-800)' : 'transparent',
          color: scope === option ? '#fff' : 'var(--text-secondary)',
        }"
        @click="scope = option">
        {{ t(option === 'parcels' ? 'nav.parcels' : 'nav.shipments') }}
      </button>
    </div>

    <!-- ============================ Colis ============================ -->
    <template v-if="scope === 'parcels'">
      <div class="card p-4">
        <div class="grid gap-4 lg:grid-cols-4">
          <div class="lg:col-span-2">
            <p class="mb-1.5 text-xs font-semibold text-[var(--text-secondary)]">
              {{ t('batch.newStatus') }}
            </p>
            <BaseSelect v-model="pTarget" :options="pTargetOptions" />
          </div>

          <BaseField :label="t('parcels.stepDate')" required>
            <BaseInput v-model="pForm.date" type="date" />
          </BaseField>

          <BaseField :label="t('parcels.stepNote')" :hint="t('common.optional')">
            <BaseInput v-model="pForm.note" />
          </BaseField>
        </div>

        <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
          <div
            v-if="pSelectedIds.length"
            class="flex flex-wrap items-center gap-x-5 gap-y-1 rounded-lg px-3 py-2 text-xs"
            :style="{ background: 'var(--surface-2)' }">
            <span class="font-bold text-[var(--text-primary)]">{{ t('batch.alertsPreview') }}</span>
            <span class="text-[var(--text-secondary)]">
              {{ t('batch.alertsPreviewHint', { clients: pPreview.willApply.length }) }}
            </span>
            <span
              v-if="pPreview.willSkip.length"
              class="font-semibold"
              :style="{ color: 'var(--state-warning)' }">
              {{ t('batch.skipped', { count: pPreview.willSkip.length }) }}
            </span>
          </div>
          <span v-else class="text-xs text-[var(--text-muted)]">{{ t('batch.pick') }}</span>

          <div class="ml-auto flex items-center gap-3">
            <div class="text-right">
              <p class="text-2xl font-extrabold tabular-nums text-[var(--text-primary)]">
                {{ pPreview.willApply.length }}
              </p>
              <p class="text-[11px] text-[var(--text-muted)]">
                {{ t('common.selected', pPreview.willApply.length) }}
              </p>
            </div>

            <BaseButton
              variant="accent"
              size="lg"
              :disabled="!pPreview.willApply.length || !pAllowed"
              :title="pAllowed ? '' : t('common.unauthorized')"
              @click="pApply">
              {{ t('batch.apply', { count: pPreview.willApply.length }) }}
            </BaseButton>
          </div>
        </div>
      </div>

      <!-- Filtres -->
      <div class="card p-3">
        <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-5">
          <input
            v-model="pFilters.query"
            type="search"
            :placeholder="t('parcels.searchPlaceholder')"
            class="h-11 w-full rounded-xl border bg-[var(--surface-1)] px-3 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)]"
            :style="{ borderColor: 'var(--border-strong)' }" />
          <BaseSelect v-model="pFilters.status" :options="statusOptions" :placeholder="t('status.label')" />
          <BaseSelect v-model="pFilters.mode" :options="modeOptions" :placeholder="t('mode.label')" />
          <BaseSelect v-model="pFilters.agencyId" :options="agencyOptions" :placeholder="t('agency.label')" />
          <BaseSelect
            v-model="pFilters.shipmentId"
            :options="pShipmentOptions"
            :placeholder="t('parcels.shipment')" />
        </div>
      </div>

      <!-- Sélection -->
      <div class="card overflow-hidden">
        <EmptyState
          v-if="!pResults.length"
          :title="t('common.noResults')"
          :hint="t('parcels.emptyHint')" />

        <div v-else class="overflow-x-auto">
          <table class="w-full min-w-[62rem] text-sm">
            <thead>
              <tr class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                <th class="w-10 px-4 py-2.5">
                  <input
                    type="checkbox"
                    class="size-4 accent-[var(--color-navy-800)]"
                    :checked="pAllSelected"
                    :aria-label="t('common.all')"
                    @change="pToggleAll" />
                </th>
                <th class="px-3 py-2.5 font-bold">{{ t('parcels.reference') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('parcels.recipient') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('mode.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('agency.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('status.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('payment.label') }}</th>
                <th class="px-4 py-2.5 text-right font-bold">{{ t('parcels.total') }}</th>
              </tr>
            </thead>

            <tbody>
              <tr
                v-for="parcel in pResults.slice(0, 200)"
                :key="parcel.id"
                class="cursor-pointer border-t transition-colors"
                :style="{
                  borderColor: 'var(--border-subtle)',
                  background: pSelected.has(parcel.id) ? 'var(--surface-2)' : 'transparent',
                }"
                @click="pToggle(parcel.id)">
                <td class="px-4 py-2.5">
                  <input
                    type="checkbox"
                    class="size-4 accent-[var(--color-navy-800)]"
                    :checked="pSelected.has(parcel.id)"
                    :aria-label="parcel.reference"
                    @click.stop
                    @change="pToggle(parcel.id)" />
                </td>
                <td class="px-3 py-2.5 font-mono text-xs font-bold">{{ parcel.reference }}</td>
                <td class="px-3 py-2.5 text-xs text-[var(--text-secondary)]">
                  {{ parcel.recipient.name }}
                </td>
                <td class="px-3 py-2.5"><ModeBadge :mode="parcel.mode" /></td>
                <td class="px-3 py-2.5 text-xs whitespace-nowrap text-[var(--text-secondary)]">
                  {{ agencyById(parcel.originAgencyId)?.city }} →
                  {{ agencyById(parcel.destinationAgencyId)?.city }}
                </td>
                <td class="px-3 py-2.5"><StatusBadge :status="parcel.status" size="sm" /></td>
                <td class="px-3 py-2.5"><PaymentBadge :status="parcel.payment.status" size="sm" /></td>
                <td class="px-4 py-2.5 text-right text-xs font-semibold tabular-nums">
                  {{ formatMoney(parcel.pricing.total, locale) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>

    <!-- ========================= Expéditions ========================= -->
    <template v-else>
      <!-- Barre de commande : ce que l'on applique, et à combien -->
      <div class="card p-4">
        <div class="flex flex-wrap items-end gap-4">
          <div class="min-w-[16rem] flex-1">
            <p class="mb-1.5 text-xs font-semibold text-[var(--text-secondary)]">
              {{ t('batch.newStatus') }}
            </p>
            <BaseSelect v-model="target" :options="targetOptions" />
          </div>

          <div class="flex items-center gap-3">
            <div class="text-right">
              <p class="text-2xl font-extrabold tabular-nums text-[var(--text-primary)]">
                {{ preview.willApply.length }}
              </p>
              <p class="text-[11px] text-[var(--text-muted)]">
                {{ t('common.selected', preview.willApply.length) }}
              </p>
            </div>

            <BaseButton
              variant="accent"
              size="lg"
              :disabled="!preview.willApply.length"
              @click="apply">
              {{ t('batch.apply', { count: preview.willApply.length }) }}
            </BaseButton>
          </div>
        </div>

        <!-- Ce qui va réellement partir : le nombre de clients notifiés est
             la conséquence la moins visible d'un traitement par lot, donc
             celle qu'il faut afficher avant de valider. -->
        <div
          v-if="selectedIds.length"
          class="mt-4 flex flex-wrap items-center gap-x-6 gap-y-2 rounded-lg px-3 py-2.5 text-xs"
          :style="{ background: 'var(--surface-2)' }">
          <span class="font-bold text-[var(--text-primary)]">{{ t('batch.alertsPreview') }}</span>
          <span class="text-[var(--text-secondary)]">
            {{ t('batch.alertsPreviewHint', { clients: preview.recipients }) }}
          </span>
          <span
            v-if="preview.willSkip.length"
            class="font-semibold"
            :style="{ color: 'var(--state-warning)' }">
            {{ t('batch.regression', { count: preview.willSkip.length }) }}
          </span>
        </div>
      </div>

      <!-- Filtres -->
      <div class="card p-3">
        <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
          <input
            v-model="filters.query"
            type="search"
            :placeholder="t('common.searchPlaceholder')"
            class="h-11 w-full rounded-xl border bg-[var(--surface-1)] px-3 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)]"
            :style="{ borderColor: 'var(--border-strong)' }" />
          <BaseSelect v-model="filters.status" :options="statusOptions" :placeholder="t('shipments.filterStatus')" />
          <BaseSelect v-model="filters.mode" :options="modeOptions" :placeholder="t('shipments.filterMode')" />
          <BaseSelect v-model="filters.agencyId" :options="agencyOptions" :placeholder="t('shipments.filterAgency')" />
        </div>
      </div>

      <!-- Sélection -->
      <div class="card overflow-hidden">
        <EmptyState v-if="!results.length" :title="t('common.noResults')" :hint="t('common.noResultsHint')" />

        <div v-else class="overflow-x-auto">
          <p class="px-4 pt-4 text-xs text-[var(--text-muted)]">{{ t('batch.pick') }}</p>

          <table class="mt-3 w-full min-w-[56rem] text-sm">
            <thead>
              <tr class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                <th class="w-10 px-4 py-2.5">
                  <input
                    type="checkbox"
                    class="size-4 accent-[var(--color-navy-800)]"
                    :checked="allVisibleSelected"
                    :aria-label="t('common.all')"
                    @change="toggleAll" />
                </th>
                <th class="px-3 py-2.5 font-bold">{{ t('shipments.blNumber') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('mode.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('agency.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('status.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('shipments.eta') }}</th>
                <th class="px-4 py-2.5 text-right font-bold">{{ t('shipments.clients') }}</th>
              </tr>
            </thead>

            <tbody>
              <tr
                v-for="shipment in results"
                :key="shipment.id"
                class="cursor-pointer border-t transition-colors"
                :style="{
                  borderColor: 'var(--border-subtle)',
                  background: selected.has(shipment.id) ? 'var(--surface-2)' : 'transparent',
                }"
                @click="toggle(shipment.id)">
                <td class="px-4 py-2.5">
                  <input
                    type="checkbox"
                    class="size-4 accent-[var(--color-navy-800)]"
                    :checked="selected.has(shipment.id)"
                    :aria-label="shipment.blNumber"
                    @click.stop
                    @change="toggle(shipment.id)" />
                </td>
                <td class="px-3 py-2.5 font-mono text-xs font-bold">{{ shipment.blNumber }}</td>
                <td class="px-3 py-2.5"><ModeBadge :mode="shipment.mode" /></td>
                <td class="px-3 py-2.5 text-xs text-[var(--text-secondary)]">
                  {{ agencyById(shipment.originAgencyId)?.city }} →
                  {{ agencyById(shipment.destAgencyId)?.city }}
                </td>
                <td class="px-3 py-2.5">
                  <StatusBadge :status="shipment.status" :late="isLate(shipment)" size="sm" />
                </td>
                <td class="px-3 py-2.5 whitespace-nowrap text-xs text-[var(--text-secondary)]">
                  {{ formatDate(shipment.eta, locale) }}
                </td>
                <td class="px-4 py-2.5 text-right text-xs tabular-nums">{{ shipment.clientCount }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>
  </div>
</template>
