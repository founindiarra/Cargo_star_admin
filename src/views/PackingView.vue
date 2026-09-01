<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ModeBadge from '@/components/ui/ModeBadge.vue'
import PaymentBadge from '@/components/ui/PaymentBadge.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { agencyById } from '@/data/agencies'
import { downloadCsv, stampedName } from '@/lib/export'
import { formatCbm, formatMoney, formatNumber } from '@/lib/format'
import { STATUSES } from '@/lib/status'
import { useParcelsStore } from '@/stores/parcels'
import { useShipmentsStore } from '@/stores/shipments'

/**
 * Tableau de colisage — deux lectures du même chargement.
 *
 * « Par colis » sert au comptoir : une ligne par carton, avec sa mesure,
 * son montant et son état de paiement. « Par expédition » sert au quai :
 * le manifeste d'un conteneur, avec ses totaux, tel qu'il part chez le
 * transitaire.
 */
const { t, locale } = useI18n()
const parcelsStore = useParcelsStore()
const shipmentsStore = useShipmentsStore()

const tab = ref('parcels') // parcels | shipment

/* ---------------------------------------------------------------- */
/*  Par colis                                                        */
/* ---------------------------------------------------------------- */

const filters = reactive({ query: '', status: '' })

const rows = computed(() => parcelsStore.search(filters))

const totals = computed(() => ({
  count: rows.value.length,
  measure: rows.value.reduce(
    (sum, parcel) => sum + (parcel.pricing.unit === 'cbm' ? parcel.pricing.measure : 0),
    0,
  ),
  weight: rows.value.reduce(
    (sum, parcel) => sum + (parcel.pricing.unit === 'kg' ? parcel.pricing.measure : 0),
    0,
  ),
  quantity: rows.value.reduce((sum, parcel) => sum + parcel.quantity, 0),
  amount: rows.value.reduce((sum, parcel) => sum + parcel.pricing.total, 0),
  unpaid: rows.value.filter((parcel) => parcel.payment.status !== 'paid').length,
}))

const statusOptions = computed(() =>
  STATUSES.map((status) => ({ value: status, label: t(`status.${status}`) })),
)

/* ---------------------------------------------------------------- */
/*  Par expédition                                                   */
/* ---------------------------------------------------------------- */

const selectedShipmentId = ref('')

const shipmentOptions = computed(() =>
  shipmentsStore.visible.map((shipment) => ({
    value: shipment.id,
    label: `${shipment.blNumber} · ${shipment.containerNumber}`,
  })),
)

// Sans sélection, on ouvre sur la première expédition visible plutôt que
// sur un écran vide qui donne l'impression qu'il n'y a rien à voir.
watch(
  shipmentOptions,
  (options) => {
    if (!selectedShipmentId.value && options.length) selectedShipmentId.value = options[0].value
  },
  { immediate: true },
)

const shipment = computed(() =>
  selectedShipmentId.value ? shipmentsStore.byId(selectedShipmentId.value) : null,
)

/** Lignes du manifeste : le colisage détaillé du conteneur. */
const packing = computed(() =>
  shipment.value ? shipmentsStore.linesOf(shipment.value.id) : [],
)

const packingTotals = computed(() => ({
  quantity: packing.value.reduce((sum, line) => sum + line.quantity, 0),
  cbm: packing.value.reduce((sum, line) => sum + line.cbm, 0),
  amount: packing.value.reduce((sum, line) => sum + line.amount, 0),
}))

/** Colis individuels rattachés à cette expédition. */
const attached = computed(() =>
  shipment.value
    ? parcelsStore.visible.filter((parcel) => parcel.shipmentId === shipment.value.id)
    : [],
)

/* ---------------------------------------------------------------- */
/*  Export                                                           */
/* ---------------------------------------------------------------- */

function exportParcels() {
  downloadCsv(
    stampedName('cargo-star-colisage'),
    [
      { key: 'reference', label: t('parcels.reference') },
      { key: 'product', label: t('parcels.product'), format: (row) => row.productName || row.description },
      { key: 'recipient', label: t('parcels.recipient'), format: (row) => row.recipient.name },
      { key: 'quantity', label: t('parcels.quantity') },
      { key: 'measure', label: t('parcels.measure'), format: (row) => row.pricing.measure },
      { key: 'unit', label: t('parcels.unit'), format: (row) => (row.pricing.unit === 'kg' ? 'kg' : 'CBM') },
      { key: 'mode', label: t('mode.label'), format: (row) => t(`mode.${row.mode}`) },
      {
        key: 'route',
        label: t('agency.label'),
        format: (row) =>
          `${agencyById(row.originAgencyId)?.city} → ${agencyById(row.destinationAgencyId)?.city}`,
      },
      { key: 'status', label: t('status.label'), format: (row) => t(`status.${row.status}`) },
      { key: 'total', label: t('parcels.total'), format: (row) => row.pricing.total },
      { key: 'balance', label: t('parcels.balance'), format: (row) => row.payment.balance },
    ],
    rows.value,
  )
}

function exportPacking() {
  if (!shipment.value) return

  downloadCsv(
    stampedName(`cargo-star-manifeste-${shipment.value.blNumber}`),
    [
      { key: 'baleNumber', label: t('detail.bale') },
      { key: 'natureFr', label: t('detail.nature') },
      { key: 'natureZh', label: t('detail.natureZh') },
      { key: 'quantity', label: t('detail.quantity') },
      { key: 'unit', label: t('detail.unit') },
      { key: 'cbm', label: t('detail.cbm') },
      { key: 'amount', label: t('detail.lineAmount') },
      { key: 'clientName', label: t('detail.client') },
      { key: 'clientPhone', label: t('detail.phone') },
    ],
    packing.value,
  )
}
</script>

<template>
  <div class="space-y-4">
    <!-- Bascule des deux lectures -->
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div
        class="inline-flex rounded-lg border p-0.5"
        :style="{ borderColor: 'var(--border-strong)', background: 'var(--surface-1)' }"
        role="tablist">
        <button
          v-for="option in ['parcels', 'shipment']"
          :key="option"
          type="button"
          role="tab"
          :aria-selected="tab === option"
          class="rounded-md px-3 py-1.5 text-xs font-semibold transition-colors"
          :style="{
            background: tab === option ? 'var(--color-navy-800)' : 'transparent',
            color: tab === option ? '#fff' : 'var(--text-secondary)',
          }"
          @click="tab = option">
          {{ t(`packing.by${option === 'parcels' ? 'Parcel' : 'Shipment'}`) }}
        </button>
      </div>

      <BaseButton
        variant="outline"
        size="sm"
        @click="tab === 'parcels' ? exportParcels() : exportPacking()">
        {{ t('common.export') }}
      </BaseButton>
    </div>

    <!-- ============================ Par colis ============================ -->
    <template v-if="tab === 'parcels'">
      <div class="card p-3">
        <div class="grid gap-2 sm:grid-cols-3">
          <div class="relative sm:col-span-2">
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
        </div>
      </div>

      <!-- Totaux de la sélection -->
      <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
        <div v-for="tile in [
          { key: 'count', value: formatNumber(totals.count, locale) },
          { key: 'quantity', value: formatNumber(totals.quantity, locale) },
          { key: 'volume', value: formatCbm(totals.measure, locale) },
          { key: 'weight', value: `${formatNumber(totals.weight, locale, 1)} kg` },
          { key: 'amount', value: formatMoney(totals.amount, locale) },
        ]" :key="tile.key" class="card px-3 py-2.5">
          <p class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
            {{ t(`packing.total${tile.key.charAt(0).toUpperCase() + tile.key.slice(1)}`) }}
          </p>
          <p class="text-base font-bold tabular-nums text-[var(--text-primary)]">{{ tile.value }}</p>
        </div>
      </div>

      <div class="card overflow-hidden">
        <EmptyState v-if="!rows.length" :title="t('common.noResults')" :hint="t('parcels.emptyHint')" />

        <div v-else class="overflow-x-auto">
          <table class="w-full min-w-[72rem] text-sm">
            <thead>
              <tr class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                <th class="px-4 py-2.5 font-bold">{{ t('parcels.reference') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('parcels.product') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('parcels.recipient') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('parcels.quantity') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('parcels.measure') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('mode.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('agency.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('status.label') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('parcels.total') }}</th>
                <th class="px-4 py-2.5 font-bold">{{ t('payment.label') }}</th>
              </tr>
            </thead>

            <tbody>
              <tr
                v-for="parcel in rows.slice(0, 120)"
                :key="parcel.id"
                class="border-t transition-colors hover:bg-[var(--surface-2)]"
                :style="{ borderColor: 'var(--border-subtle)' }">
                <td class="px-4 py-2.5">
                  <RouterLink
                    :to="{ name: 'parcel-detail', params: { id: parcel.id } }"
                    class="font-mono text-xs font-bold hover:underline">
                    {{ parcel.reference }}
                  </RouterLink>
                </td>
                <td class="max-w-[16rem] truncate px-3 py-2.5 text-xs text-[var(--text-secondary)]">
                  {{ parcel.productName || parcel.description }}
                </td>
                <td class="px-3 py-2.5 text-xs text-[var(--text-secondary)]">
                  {{ parcel.recipient.name }}
                </td>
                <td class="px-3 py-2.5 text-right text-xs tabular-nums">
                  {{ formatNumber(parcel.quantity, locale) }}
                </td>
                <td class="px-3 py-2.5 text-right text-xs whitespace-nowrap tabular-nums">
                  {{ formatNumber(parcel.pricing.measure, locale, 2) }}
                  <span class="text-[var(--text-muted)]">
                    {{ parcel.pricing.unit === 'kg' ? 'kg' : 'm³' }}
                  </span>
                </td>
                <td class="px-3 py-2.5"><ModeBadge :mode="parcel.mode" /></td>
                <td class="px-3 py-2.5 text-xs whitespace-nowrap text-[var(--text-secondary)]">
                  {{ agencyById(parcel.originAgencyId)?.city }}
                  <span class="text-[var(--text-muted)]">→</span>
                  {{ agencyById(parcel.destinationAgencyId)?.city }}
                </td>
                <td class="px-3 py-2.5"><StatusBadge :status="parcel.status" size="sm" /></td>
                <td class="px-3 py-2.5 text-right text-xs font-semibold tabular-nums">
                  {{ formatMoney(parcel.pricing.total, locale) }}
                </td>
                <td class="px-4 py-2.5"><PaymentBadge :status="parcel.payment.status" size="sm" /></td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Le tableau de colisage se lit, il ne se pagine pas : on affiche
             les 120 premières lignes et on dit ce qui reste. -->
        <p
          v-if="rows.length > 120"
          class="border-t px-4 py-3 text-xs text-[var(--text-muted)]"
          :style="{ borderColor: 'var(--border-subtle)' }">
          {{ t('packing.truncated', { shown: 120, total: rows.length }) }}
        </p>
      </div>
    </template>

    <!-- ========================= Par expédition ========================= -->
    <template v-else>
      <div class="card p-3">
        <BaseSelect
          v-model="selectedShipmentId"
          :options="shipmentOptions"
          :placeholder="t('packing.pickShipment')" />
      </div>

      <EmptyState
        v-if="!shipment"
        :title="t('packing.pickShipment')"
        :hint="t('packing.pickShipmentHint')" />

      <template v-else>
        <!-- Carte d'identité de l'expédition -->
        <section class="card p-4">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
              <RouterLink
                :to="{ name: 'shipment-detail', params: { id: shipment.id } }"
                class="font-mono text-lg font-extrabold text-[var(--text-primary)] hover:underline">
                {{ shipment.blNumber }}
              </RouterLink>
              <div class="mt-1.5 flex flex-wrap items-center gap-2">
                <StatusBadge :status="shipment.status" size="sm" />
                <ModeBadge :mode="shipment.mode" />
              </div>
            </div>
          </div>

          <dl class="mt-4 grid gap-x-6 gap-y-3 sm:grid-cols-2 lg:grid-cols-4">
            <div>
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('shipments.container') }}
              </dt>
              <dd class="font-mono text-sm text-[var(--text-primary)]">{{ shipment.containerNumber }}</dd>
            </div>
            <div>
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('shipments.carrier') }}
              </dt>
              <dd class="text-sm text-[var(--text-primary)]">{{ shipment.carrier || '—' }}</dd>
            </div>
            <div>
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('shipments.parcels') }}
              </dt>
              <dd class="text-sm tabular-nums text-[var(--text-primary)]">
                {{ formatNumber(shipment.parcelCount, locale) }}
              </dd>
            </div>
            <div>
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('shipments.amount') }}
              </dt>
              <dd class="text-sm font-semibold tabular-nums text-[var(--text-primary)]">
                {{ formatMoney(shipment.totalAmount, locale) }}
              </dd>
            </div>
          </dl>
        </section>

        <!-- Manifeste -->
        <section class="card overflow-hidden">
          <h2 class="px-4 pt-4 text-sm font-bold text-[var(--text-primary)]">
            {{ t('detail.manifest') }}
            <span class="font-normal text-[var(--text-muted)]">
              — {{ t('detail.manifestHint', { count: packing.length }) }}
            </span>
          </h2>

          <EmptyState v-if="!packing.length" :title="t('detail.noLines')" :hint="t('detail.noLinesHint')" />

          <div v-else class="mt-3 overflow-x-auto">
            <table class="w-full min-w-[58rem] text-sm">
              <thead>
                <tr class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                  <th class="px-4 py-2.5 font-bold">{{ t('detail.bale') }}</th>
                  <th class="px-3 py-2.5 font-bold">{{ t('detail.nature') }}</th>
                  <th class="px-3 py-2.5 text-right font-bold">{{ t('detail.quantity') }}</th>
                  <th class="px-3 py-2.5 font-bold">{{ t('detail.unit') }}</th>
                  <th class="px-3 py-2.5 text-right font-bold">{{ t('detail.cbm') }}</th>
                  <th class="px-3 py-2.5 text-right font-bold">{{ t('detail.lineAmount') }}</th>
                  <th class="px-4 py-2.5 font-bold">{{ t('detail.client') }}</th>
                </tr>
              </thead>

              <tbody>
                <tr
                  v-for="line in packing"
                  :key="line.id"
                  class="border-t"
                  :style="{ borderColor: 'var(--border-subtle)' }">
                  <td class="px-4 py-2 font-mono text-xs">{{ line.baleNumber }}</td>
                  <td class="px-3 py-2 text-xs">
                    {{ line.natureFr }}
                    <span class="text-[var(--text-muted)]">{{ line.natureZh }}</span>
                  </td>
                  <td class="px-3 py-2 text-right text-xs tabular-nums">
                    {{ formatNumber(line.quantity, locale) }}
                  </td>
                  <td class="px-3 py-2 text-xs">{{ line.unit }}</td>
                  <td class="px-3 py-2 text-right text-xs tabular-nums">
                    {{ formatNumber(line.cbm, locale, 2) }}
                  </td>
                  <td class="px-3 py-2 text-right text-xs font-semibold tabular-nums">
                    {{ formatMoney(line.amount, locale) }}
                  </td>
                  <td class="px-4 py-2 text-xs text-[var(--text-secondary)]">{{ line.clientName }}</td>
                </tr>
              </tbody>

              <tfoot>
                <tr
                  class="border-t-2 font-bold"
                  :style="{ borderColor: 'var(--border-strong)', background: 'var(--surface-2)' }">
                  <td class="px-4 py-2.5 text-xs uppercase tracking-wide" colspan="2">
                    {{ t('common.total') }}
                  </td>
                  <td class="px-3 py-2.5 text-right text-xs tabular-nums">
                    {{ formatNumber(packingTotals.quantity, locale) }}
                  </td>
                  <td />
                  <td class="px-3 py-2.5 text-right text-xs tabular-nums">
                    {{ formatNumber(packingTotals.cbm, locale, 2) }}
                  </td>
                  <td class="px-3 py-2.5 text-right text-xs tabular-nums">
                    {{ formatMoney(packingTotals.amount, locale) }}
                  </td>
                  <td />
                </tr>
              </tfoot>
            </table>
          </div>
        </section>

        <!-- Colis rattachés -->
        <section class="card overflow-hidden">
          <h2 class="px-4 pt-4 text-sm font-bold text-[var(--text-primary)]">
            {{ t('packing.attached', { count: attached.length }) }}
          </h2>

          <EmptyState
            v-if="!attached.length"
            :title="t('packing.noAttached')"
            :hint="t('packing.noAttachedHint')" />

          <ul v-else class="mt-2">
            <li
              v-for="parcel in attached"
              :key="parcel.id"
              class="border-t"
              :style="{ borderColor: 'var(--border-subtle)' }">
              <RouterLink
                :to="{ name: 'parcel-detail', params: { id: parcel.id } }"
                class="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5 transition-colors hover:bg-[var(--surface-2)]">
                <div class="min-w-0">
                  <p class="font-mono text-xs font-bold text-[var(--text-primary)]">
                    {{ parcel.reference }}
                  </p>
                  <p class="truncate text-[11px] text-[var(--text-muted)]">
                    {{ parcel.recipient.name }}
                  </p>
                </div>

                <div class="flex items-center gap-2">
                  <StatusBadge :status="parcel.status" size="sm" />
                  <PaymentBadge :status="parcel.payment.status" size="sm" />
                  <span class="text-xs font-semibold tabular-nums">
                    {{ formatMoney(parcel.pricing.total, locale) }}
                  </span>
                </div>
              </RouterLink>
            </li>
          </ul>
        </section>
      </template>
    </template>
  </div>
</template>
