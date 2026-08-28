<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ModeBadge from '@/components/ui/ModeBadge.vue'
import PagerBar from '@/components/ui/PagerBar.vue'
import PaymentBadge from '@/components/ui/PaymentBadge.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { AGENCIES, agencyById } from '@/data/agencies'
import { downloadCsv, stampedName } from '@/lib/export'
import { formatDate, formatMoney, formatNumber } from '@/lib/format'
import { PAYMENT_STATUSES, isUnpriced } from '@/lib/parcels'
import { ALL_STATUSES, MODES } from '@/lib/status'
import { useAuthStore } from '@/stores/auth'
import { useParcelsStore } from '@/stores/parcels'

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
})

const page = ref(1)
const perPage = ref(15)

const results = computed(() => store.search(filters))

const paginated = computed(() =>
  results.value.slice((page.value - 1) * perPage.value, page.value * perPage.value),
)

watch(filters, () => {
  page.value = 1
})
watch(perPage, () => {
  page.value = 1
})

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
            class="h-10 w-full rounded-lg border bg-[var(--surface-1)] pl-9 pr-3 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)]"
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
                <th class="px-4 py-2.5 font-bold">{{ t('parcels.reference') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('parcels.recipient') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('mode.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('agency.label') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('status.label') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('parcels.measure') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('parcels.total') }}</th>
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
                </td>

                <td class="px-3 py-2.5"><StatusBadge :status="parcel.status" size="sm" /></td>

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
  </div>
</template>
