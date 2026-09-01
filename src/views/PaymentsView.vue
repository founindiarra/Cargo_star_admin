<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import DateRangePicker from '@/components/ui/DateRangePicker.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import PagerBar from '@/components/ui/PagerBar.vue'
import PaymentBadge from '@/components/ui/PaymentBadge.vue'
import StatTile from '@/components/charts/StatTile.vue'
import { AGENCIES, agencyById } from '@/data/agencies'
import { downloadCsv, stampedName } from '@/lib/export'
import { formatDate, formatMoney, formatNumber } from '@/lib/format'
import { PAYMENT_METHODS, PAYMENT_STATUSES } from '@/lib/parcels'
import { describePeriod, isWithin } from '@/lib/period'
import { useParcelsStore } from '@/stores/parcels'

/**
 * Journal des encaissements.
 *
 * L'écran est en lecture : on encaisse depuis la fiche du colis, là où le
 * solde et le destinataire sont sous les yeux. Ici, on regarde ce qui
 * reste à recouvrer — le tri par solde décroissant met en tête les colis
 * qui coûtent le plus cher à laisser traîner.
 */
const { t, locale } = useI18n()
const store = useParcelsStore()

const filters = reactive({ query: '', payment: 'unpaid', agencyId: '' })
const page = ref(1)
const perPage = ref(15)

/**
 * Plage de dates.
 *
 * Deux dates cohabitent sur cet écran et il ne faut pas les confondre :
 * la liste se borne sur la **date du colis**, la répartition par moyen de
 * paiement sur la **date de l'encaissement**. C'est ce que demande chaque
 * question : « que reste-t-il à recouvrer sur les colis de mars ? » d'un
 * côté, « qu'a-t-on encaissé cette semaine ? » de l'autre. Chaque bloc le
 * dit sous son titre.
 */
const range = ref({ from: null, to: null })

function onPeriod(event) {
  range.value = event.range
  page.value = 1
}

const periodLabel = computed(() => describePeriod(range.value, locale.value))

const results = computed(() =>
  [...store.search(filters)]
    .filter((parcel) => isWithin(parcel.createdAt, range.value))
    .sort((a, b) => b.payment.balance - a.payment.balance),
)

const paginated = computed(() =>
  results.value.slice((page.value - 1) * perPage.value, page.value * perPage.value),
)

watch(filters, () => {
  page.value = 1
})

const totals = computed(() => {
  const due = results.value.reduce((sum, parcel) => sum + parcel.pricing.total, 0)
  const paid = results.value.reduce((sum, parcel) => sum + parcel.payment.paidAmount, 0)
  return { due, paid, balance: Math.max(0, due - paid) }
})

const paymentOptions = computed(() =>
  PAYMENT_STATUSES.map((status) => ({ value: status, label: t(`payment.${status}`) })),
)
const agencyOptions = computed(() =>
  AGENCIES.map((agency) => ({ value: agency.id, label: `${agency.city} · ${agency.country}` })),
)

/**
 * Répartition des encaissements par moyen de paiement, tous colis
 * visibles confondus — utile pour rapprocher la caisse en fin de journée.
 */
const byMethod = computed(() => {
  const totals = Object.fromEntries(PAYMENT_METHODS.map((method) => [method, 0]))

  for (const parcel of store.visible) {
    for (const entry of parcel.payment.entries) {
      // Ici la date qui compte est celle de l'encaissement, pas celle du
      // colis : la caisse du jour ne contient pas ce qui a été payé hier
      // sur un colis enregistré aujourd'hui.
      if (!isWithin(entry.date, range.value)) continue
      totals[entry.method] = (totals[entry.method] ?? 0) + entry.amount
    }
  }

  return PAYMENT_METHODS.map((method) => ({ method, amount: totals[method] })).filter(
    (row) => row.amount > 0,
  )
})

/** Total encaissé sur la période, tous moyens confondus. */
const collectedInPeriod = computed(() =>
  byMethod.value.reduce((sum, row) => sum + row.amount, 0),
)

function exportCsv() {
  downloadCsv(
    stampedName('cargo-star-paiements'),
    [
      { key: 'reference', label: t('parcels.reference') },
      { key: 'recipient', label: t('parcels.recipient'), format: (row) => row.recipient.name },
      { key: 'phone', label: t('parcels.phone'), format: (row) => row.recipient.phone },
      {
        key: 'agency',
        label: t('agency.destination'),
        format: (row) => agencyById(row.destinationAgencyId)?.city ?? '',
      },
      { key: 'total', label: t('parcels.due'), format: (row) => row.pricing.total },
      { key: 'paid', label: t('parcels.paid'), format: (row) => row.payment.paidAmount },
      { key: 'balance', label: t('parcels.balance'), format: (row) => row.payment.balance },
      { key: 'status', label: t('payment.label'), format: (row) => t(`payment.${row.payment.status}`) },
      { key: 'createdAt', label: t('parcels.createdAt'), format: (row) => row.createdAt.slice(0, 10) },
    ],
    results.value,
  )
}
</script>

<template>
  <div class="space-y-4">
    <!-- Trois chiffres qui résument la caisse -->
    <div class="grid gap-3 sm:grid-cols-3">
      <StatTile
        :label="t('parcels.due')"
        :value="formatMoney(totals.due, locale)"
        :hint="t('payments.dueHint')"
        icon="M4 6h16v12H4V6Zm0 4h16M8 14h3" />
      <StatTile
        :label="t('parcels.paid')"
        :value="formatMoney(totals.paid, locale)"
        :hint="t('payments.paidHint')"
        tone="good"
        icon="M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18Zm-4-9 3 3 5-5" />
      <StatTile
        :label="t('parcels.balance')"
        :value="formatMoney(totals.balance, locale)"
        :hint="t('payments.balanceHint')"
        :tone="totals.balance > 0 ? 'critical' : 'good'"
        icon="M12 3v18m4.5-14H10a3 3 0 0 0 0 6h4a3 3 0 0 1 0 6H7" />
    </div>

    <!-- Filtres -->
    <div class="card p-3">
      <div class="mb-2 border-b pb-2" :style="{ borderColor: 'var(--border-subtle)' }">
        <DateRangePicker storage-key="payments" fallback="30d" @change="onPeriod" />
      </div>

      <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
        <div class="relative lg:col-span-2">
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

        <BaseSelect v-model="filters.payment" :options="paymentOptions" :placeholder="t('common.all')" />
        <BaseSelect v-model="filters.agencyId" :options="agencyOptions" :placeholder="t('agency.label')" />
      </div>

      <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
        <button
          type="button"
          class="text-xs font-semibold text-[var(--color-navy-800)] hover:underline"
          @click="Object.assign(filters, { query: '', payment: '', agencyId: '' })">
          {{ t('common.reset') }}
        </button>

        <BaseButton variant="outline" size="sm" @click="exportCsv">{{ t('common.export') }}</BaseButton>
      </div>
    </div>

    <!-- Encaissements par moyen de paiement -->
    <section v-if="byMethod.length" class="card p-4">
      <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('payments.byMethod') }}</h2>
        <p class="text-sm font-bold tabular-nums text-[var(--text-primary)]">
          {{ formatMoney(collectedInPeriod, locale) }}
        </p>
      </div>
      <p class="mt-0.5 text-xs text-[var(--text-muted)]">
        {{ t('payments.byMethodHint') }}
        <!-- La date qui borne ce bloc n'est pas celle de la liste : le dire
             évite qu'on additionne mentalement deux périmètres différents. -->
        <span v-if="periodLabel"> · {{ t('payments.byMethodPeriod') }} {{ periodLabel }}</span>
      </p>

      <ul class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
        <li
          v-for="row in byMethod"
          :key="row.method"
          class="rounded-lg border px-3 py-2"
          :style="{ borderColor: 'var(--border-subtle)' }">
          <p class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
            {{ t(`paymentMethod.${row.method}`) }}
          </p>
          <p class="text-base font-bold tabular-nums text-[var(--text-primary)]">
            {{ formatMoney(row.amount, locale) }}
          </p>
        </li>
      </ul>
    </section>

    <!-- Liste -->
    <div class="card overflow-hidden">
      <EmptyState
        v-if="!results.length"
        :title="periodLabel ? t('period.empty') : t('common.noResults')"
        :hint="periodLabel ? t('period.emptyHint') : t('payments.emptyHint')" />

      <template v-else>
        <div class="overflow-x-auto">
          <table class="w-full min-w-[56rem] text-sm">
            <thead>
              <tr class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                <th class="px-4 py-2.5 font-bold">{{ t('parcels.reference') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('parcels.recipient') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('agency.destination') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('parcels.due') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('parcels.paid') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('parcels.balance') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('payment.label') }}</th>
                <th class="px-4 py-2.5 font-bold">{{ t('parcels.createdAt') }}</th>
              </tr>
            </thead>

            <tbody>
              <tr
                v-for="parcel in paginated"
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
                <td class="px-3 py-2.5 text-xs">
                  <p class="font-medium text-[var(--text-primary)]">{{ parcel.recipient.name }}</p>
                  <p class="font-mono text-[11px] text-[var(--text-muted)]">
                    {{ parcel.recipient.phone }}
                  </p>
                </td>
                <td class="px-3 py-2.5 text-xs text-[var(--text-secondary)]">
                  {{ agencyById(parcel.destinationAgencyId)?.city }}
                </td>
                <td class="px-3 py-2.5 text-right text-xs tabular-nums">
                  {{ formatMoney(parcel.pricing.total, locale) }}
                </td>
                <td class="px-3 py-2.5 text-right text-xs tabular-nums" :style="{ color: 'var(--state-good)' }">
                  {{ formatMoney(parcel.payment.paidAmount, locale) }}
                </td>
                <td
                  class="px-3 py-2.5 text-right text-xs font-bold tabular-nums"
                  :style="{
                    color: parcel.payment.balance > 0 ? 'var(--state-critical)' : 'var(--state-good)',
                  }">
                  {{ formatMoney(parcel.payment.balance, locale) }}
                </td>
                <td class="px-3 py-2.5"><PaymentBadge :status="parcel.payment.status" size="sm" /></td>
                <td class="px-4 py-2.5 text-xs whitespace-nowrap text-[var(--text-secondary)]">
                  {{ formatDate(parcel.createdAt, locale) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <PagerBar v-model:page="page" v-model:per-page="perPage" :total="results.length" />
      </template>
    </div>

    <p class="text-xs text-[var(--text-muted)]">
      {{ t('payments.recordHint') }} — {{ formatNumber(results.length, locale) }}
      {{ t('common.results', results.length) }}
    </p>
  </div>
</template>
