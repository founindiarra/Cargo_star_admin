<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import DateRangePicker from '@/components/ui/DateRangePicker.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import PagerBar from '@/components/ui/PagerBar.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { AGENCIES, agencyById } from '@/data/agencies'
import { downloadCsv, stampedName } from '@/lib/export'
import { formatDateTime, normalize } from '@/lib/format'
import { describePeriod, isWithin } from '@/lib/period'
import { STATUSES } from '@/lib/status'
import { useParcelsStore } from '@/stores/parcels'
import { useShipmentsStore } from '@/stores/shipments'

/**
 * Journal d'activité.
 *
 * Rien n'est enregistré spécialement pour cet écran : c'est une relecture
 * chronologique des événements que chaque colis et chaque expédition
 * portent déjà. Un même fait n'y apparaît donc jamais deux fois sous deux
 * formes différentes.
 */
const { t, locale } = useI18n()
const parcelsStore = useParcelsStore()
const shipmentsStore = useShipmentsStore()

const filters = reactive({ query: '', kind: '', status: '', agencyId: '' })
const page = ref(1)
const perPage = ref(25)

/**
 * Plage de dates.
 *
 * Le journal remonte à l'ouverture de l'agence : sans borne, la première
 * page répond à « qu'est-ce qui vient de se passer ? », mais aucune ne
 * répond à « qu'est-ce qui s'est passé la semaine du 12 ? ».
 */
const range = ref({ from: null, to: null })

function onPeriod(event) {
  range.value = event.range
  page.value = 1
}

/** Événements d'expédition, ramenés au même format que ceux des colis. */
const shipmentEvents = computed(() => {
  const entries = []

  for (const shipment of shipmentsStore.visible) {
    for (const event of shipment.events) {
      entries.push({
        id: `${shipment.id}-${event.status}`,
        kind: 'shipment',
        targetId: shipment.id,
        reference: shipment.blNumber,
        subject: shipment.containerNumber,
        status: event.status,
        date: event.date,
        agencyId: shipment.originAgencyId,
        agentName: event.agent,
        note: event.note,
        viaBatch: false,
        viaScan: false,
      })
    }
  }

  return entries
})

const parcelEvents = computed(() =>
  parcelsStore.activity.map((entry) => ({
    id: entry.id,
    kind: 'parcel',
    targetId: entry.parcelId,
    reference: entry.reference,
    subject: entry.recipient,
    status: entry.status,
    date: entry.date,
    agencyId: entry.agencyId,
    agentName: entry.agentName,
    note: entry.note,
    viaBatch: entry.viaBatch,
    viaScan: entry.viaScan,
  })),
)

const results = computed(() => {
  const needle = normalize(filters.query)

  const all =
    filters.kind === 'parcel'
      ? parcelEvents.value
      : filters.kind === 'shipment'
        ? shipmentEvents.value
        : [...parcelEvents.value, ...shipmentEvents.value]

  return all
    .filter((entry) => {
      if (!isWithin(entry.date, range.value)) return false
      if (filters.status && entry.status !== filters.status) return false
      if (filters.agencyId && entry.agencyId !== filters.agencyId) return false
      if (!needle) return true

      return (
        normalize(entry.reference).includes(needle) ||
        normalize(entry.subject).includes(needle) ||
        normalize(entry.agentName).includes(needle)
      )
    })
    .sort((a, b) => new Date(b.date) - new Date(a.date))
})

const paginated = computed(() =>
  results.value.slice((page.value - 1) * perPage.value, page.value * perPage.value),
)

watch(filters, () => {
  page.value = 1
})

const kindOptions = computed(() => [
  { value: 'parcel', label: t('history.kindParcel') },
  { value: 'shipment', label: t('history.kindShipment') },
])
const statusOptions = computed(() =>
  STATUSES.map((status) => ({ value: status, label: t(`status.${status}`) })),
)
const agencyOptions = computed(() =>
  AGENCIES.map((agency) => ({ value: agency.id, label: `${agency.city} · ${agency.country}` })),
)

/** Regroupement par jour : un journal se lit par journée de travail. */
const grouped = computed(() => {
  const days = []

  for (const entry of paginated.value) {
    const key = entry.date.slice(0, 10)
    const last = days[days.length - 1]
    if (last && last.key === key) last.entries.push(entry)
    else days.push({ key, date: entry.date, entries: [entry] })
  }

  return days
})

/** Bornes affichées — sert au libellé d'état vide et au nom de l'export. */
const periodLabel = computed(() => describePeriod(range.value, locale.value))

function exportCsv() {
  // La période fait partie de l'identité du fichier : deux exports du même
  // journal sur deux semaines différentes ne doivent pas porter le même nom.
  const suffix = range.value.from ? `-${range.value.from.toISOString().slice(0, 10)}` : ''

  downloadCsv(
    stampedName(`cargo-star-historique${suffix}`),
    [
      { key: 'date', label: t('history.date'), format: (row) => row.date.slice(0, 19).replace('T', ' ') },
      { key: 'kind', label: t('history.kind'), format: (row) => t(`history.kind${row.kind === 'parcel' ? 'Parcel' : 'Shipment'}`) },
      { key: 'reference', label: t('parcels.reference') },
      { key: 'subject', label: t('history.subject') },
      { key: 'status', label: t('status.label'), format: (row) => t(`status.${row.status}`) },
      { key: 'agency', label: t('agency.label'), format: (row) => agencyById(row.agencyId)?.city ?? '' },
      { key: 'agentName', label: t('history.agent') },
      { key: 'note', label: t('history.note') },
    ],
    results.value,
  )
}
</script>

<template>
  <div class="space-y-4">
    <!-- Filtres -->
    <div class="card p-3">
      <div class="mb-2 border-b pb-2" :style="{ borderColor: 'var(--border-subtle)' }">
        <DateRangePicker storage-key="history" fallback="30d" @change="onPeriod" />
      </div>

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
            :placeholder="t('history.searchPlaceholder')"
            class="h-11 w-full rounded-xl border bg-[var(--surface-1)] pl-9 pr-3 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)]"
            :style="{ borderColor: 'var(--border-strong)' }" />
        </div>

        <BaseSelect v-model="filters.kind" :options="kindOptions" :placeholder="t('history.kind')" />
        <BaseSelect v-model="filters.status" :options="statusOptions" :placeholder="t('status.label')" />
        <BaseSelect v-model="filters.agencyId" :options="agencyOptions" :placeholder="t('agency.label')" />
      </div>

      <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
        <button
          type="button"
          class="text-xs font-semibold text-[var(--color-navy-800)] hover:underline"
          @click="Object.assign(filters, { query: '', kind: '', status: '', agencyId: '' })">
          {{ t('common.reset') }}
        </button>

        <BaseButton variant="outline" size="sm" @click="exportCsv">{{ t('common.export') }}</BaseButton>
      </div>
    </div>

    <!-- Journal -->
    <div class="card overflow-hidden">
      <!-- Une période trop étroite ne se distingue pas d'un filtre trop
           serré si l'écran dit la même chose dans les deux cas. -->
      <EmptyState
        v-if="!results.length"
        :title="periodLabel ? t('period.empty') : t('common.noResults')"
        :hint="periodLabel ? t('period.emptyHint') : t('history.emptyHint')" />

      <template v-else>
        <div v-for="day in grouped" :key="day.key">
          <p
            class="sticky-head border-t px-4 py-2 text-[11px] font-bold uppercase tracking-wide text-[var(--text-muted)]"
            :style="{ borderColor: 'var(--border-subtle)' }">
            {{ formatDateTime(day.date, locale).slice(0, 10) }}
          </p>

          <ul>
            <li
              v-for="entry in day.entries"
              :key="entry.id"
              class="flex flex-wrap items-start gap-3 border-t px-4 py-2.5"
              :style="{ borderColor: 'var(--border-subtle)' }">
              <span class="w-14 shrink-0 pt-0.5 font-mono text-[11px] text-[var(--text-muted)]">
                {{ formatDateTime(entry.date, locale).slice(-5) }}
              </span>

              <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-baseline gap-x-2">
                  <RouterLink
                    :to="
                      entry.kind === 'parcel'
                        ? { name: 'parcel-detail', params: { id: entry.targetId } }
                        : { name: 'shipment-detail', params: { id: entry.targetId } }
                    "
                    class="font-mono text-xs font-bold text-[var(--text-primary)] hover:underline">
                    {{ entry.reference }}
                  </RouterLink>

                  <span class="text-[10px] font-bold uppercase tracking-wide text-[var(--text-muted)]">
                    {{ t(`history.kind${entry.kind === 'parcel' ? 'Parcel' : 'Shipment'}`) }}
                  </span>

                  <span v-if="entry.viaScan" class="text-[10px] font-bold uppercase tracking-wide text-[var(--text-muted)]">
                    {{ t('parcels.viaScan') }}
                  </span>
                  <span v-else-if="entry.viaBatch" class="text-[10px] font-bold uppercase tracking-wide text-[var(--text-muted)]">
                    {{ t('parcels.viaBatch') }}
                  </span>
                </div>

                <p class="truncate text-xs text-[var(--text-secondary)]">
                  {{ entry.subject }}
                  <span v-if="entry.agencyId" class="text-[var(--text-muted)]">
                    · {{ agencyById(entry.agencyId)?.city }}
                  </span>
                  <span v-if="entry.agentName" class="text-[var(--text-muted)]"> · {{ entry.agentName }}</span>
                </p>

                <p v-if="entry.note" class="text-xs italic text-[var(--text-muted)]">{{ entry.note }}</p>
              </div>

              <StatusBadge :status="entry.status" size="sm" />
            </li>
          </ul>
        </div>

        <PagerBar v-model:page="page" v-model:per-page="perPage" :total="results.length" />
      </template>
    </div>
  </div>
</template>
