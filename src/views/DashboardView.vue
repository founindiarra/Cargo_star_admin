<script setup>
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'

import AreaChart from '@/components/charts/AreaChart.vue'
import BarChart from '@/components/charts/BarChart.vue'
import ChartCard from '@/components/charts/ChartCard.vue'
import StatTile from '@/components/charts/StatTile.vue'
import StatusPipeline from '@/components/charts/StatusPipeline.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import DateRangePicker from '@/components/ui/DateRangePicker.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ModeBadge from '@/components/ui/ModeBadge.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import PaymentBadge from '@/components/ui/PaymentBadge.vue'
import { AGENCIES, agencyById } from '@/data/agencies'
import { formatCbm, formatDate, formatMoney, formatNumber } from '@/lib/format'
import { describePeriod } from '@/lib/period'
import { MODE_COLOR_VAR, STATUS_ICON, isLate, statusColorVar } from '@/lib/status'
import { useAuthStore } from '@/stores/auth'
import { useParcelsStore } from '@/stores/parcels'
import { useShipmentsStore } from '@/stores/shipments'
import { useUsersStore } from '@/stores/users'

const { t, locale } = useI18n()
const auth = useAuthStore()
const store = useShipmentsStore()
const parcels = useParcelsStore()
const users = useUsersStore()

const MONTHS = {
  fr: ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'],
  en: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
  zh: ['1月', '2月', '3月', '4月', '5月', '6月', '7月', '8月', '9月', '10月', '11月', '12月'],
}

/* ------------------------------------------------------------------ */
/*  Période                                                            */
/* ------------------------------------------------------------------ */

/**
 * La plage borne ce qui se **compte** : chiffres clés, répartitions,
 * volumes.
 *
 * Elle ne borne pas ce qui **attend une action** — files de travail,
 * retards. Un colis enregistré il y a deux mois attend toujours son départ
 * aujourd'hui ; le masquer parce qu'on regarde la semaine en cours ferait
 * disparaître du travail réel de l'écran censé le montrer. Les deux blocs
 * le disent sous leur titre.
 */
const range = ref({ from: null, to: null })

function onPeriod(event) {
  range.value = event.range
}

const periodLabel = computed(() => describePeriod(range.value, locale.value))

/* --- Chiffres clés --- */
const stats = computed(() => store.statsFor(range.value))

/* --- Volume par mode : trois catégories, couleurs assignées dans un ordre
       fixe pour qu'un filtre ne repeigne jamais les survivants. --- */
const modeItems = computed(() =>
  Object.entries(store.volumeByModeFor(range.value))
    .map(([mode, volume]) => ({
      label: t(`mode.${mode}`),
      value: Number(volume.toFixed(1)),
      color: MODE_COLOR_VAR[mode],
    }))
    .sort((a, b) => b.value - a.value),
)

/* --- Expéditions ouvertes par agence de départ --- */
const agencyItems = computed(() =>
  Object.entries(store.openByOriginFor(range.value))
    .map(([id, count]) => ({
      label: agencyById(id)?.city ?? id,
      value: count,
    }))
    .sort((a, b) => b.value - a.value),
)

/* --- Volume mensuel --- */
const trendPoints = computed(() =>
  store.volumeByMonth.map((month) => ({
    label: MONTHS[locale.value]?.[month.date.getMonth()] ?? '',
    value: month.value,
  })),
)

/* --- Tableaux de repli, pour que chaque graphique reste lisible sans
       la couleur --- */
const modeRows = computed(() =>
  modeItems.value.map((item) => ({ label: item.label, value: formatCbm(item.value, locale.value) })),
)
const agencyRows = computed(() =>
  agencyItems.value.map((item) => ({ label: item.label, value: item.value })),
)
const trendRows = computed(() =>
  trendPoints.value.map((point) => ({
    label: point.label,
    value: formatCbm(point.value, locale.value),
  })),
)
const statusRows = computed(() =>
  Object.entries(store.byStatusFor(range.value)).map(([status, count]) => ({
    label: t(`status.${status}`),
    value: count,
  })),
)

/* ------------------------------------------------------------------ */
/*  Colis                                                              */
/* ------------------------------------------------------------------ */

/**
 * Les colis passent avant les conteneurs : c'est ce que le client suit, et
 * ce sur quoi l'agence travaille au quotidien. Les conteneurs restent en
 * dessous, avec leurs graphiques.
 */
const parcelStats = computed(() => parcels.statsFor(range.value))

/** Répartition des colis par étape — chaque cellule ouvre la liste filtrée. */
const parcelStatusCells = computed(() =>
  Object.entries(parcels.byStatusFor(range.value)).map(([status, count]) => ({ status, count })),
)

/**
 * Files de travail : ce qui attend une action, et si le rôle a le droit de
 * la poser. Une file verrouillée reste visible — savoir qu'il y a
 * trente colis à faire partir vaut mieux que ne rien voir du tout.
 */
const queues = computed(() => parcels.workQueues)

/** Comptes et agences du réseau, pour le bandeau de synthèse. */
const network = computed(() => ({
  users: users.stats.total,
  agents: users.stats.agents,
  admins: users.stats.administrateurs,
  agencies: auth.seesWholeNetwork ? AGENCIES.length : 1,
}))

/**
 * Rien du tout, nulle part — pas seulement sur la période choisie.
 * On interroge donc les listes complètes, sinon le message apparaîtrait
 * pour une semaine creuse alors que la base est pleine.
 */
const vide = computed(() => parcels.parcels.length === 0 && store.shipments.length === 0)

const chartColumns = computed(() => [
  { key: 'label', label: t('common.details') },
  { key: 'value', label: t('common.total') },
])
</script>

<template>
  <div class="space-y-5">
    <!-- Période : elle borne les compteurs, pas les files de travail -->
    <div class="card flex flex-wrap items-center justify-between gap-3 p-3">
      <DateRangePicker storage-key="dashboard" fallback="30d" @change="onPeriod" />

      <p v-if="periodLabel" class="text-xs text-[var(--text-muted)]">
        {{ t('dashboard.periodScope') }}
      </p>
    </div>

    <!--
      Premier démarrage : une grille de zéros ne dit pas si le Dashboard
      fonctionne ou s'il est cassé. Tant que rien n'a été enregistré, on
      l'écrit, et on donne les deux portes d'entrée.
    -->
    <section v-if="vide" class="card overflow-hidden">
      <div class="flex flex-wrap items-center gap-5 p-5 sm:p-6">
        <span
          class="grid size-12 shrink-0 place-items-center rounded-2xl"
          :style="{ background: 'var(--surface-3)', color: 'var(--icon-accent)' }"
          aria-hidden="true">
          <svg class="size-6" viewBox="0 0 24 24" fill="none">
            <path
              d="M4 8h16v12H4V8Zm0 0 2-4h12l2 4M9 12h6"
              stroke="currentColor"
              stroke-width="1.7"
              stroke-linecap="round"
              stroke-linejoin="round" />
          </svg>
        </span>

        <div class="min-w-0 flex-1">
          <h2 class="text-base font-bold text-[var(--text-primary)]">{{ t('dashboard.emptyTitle') }}</h2>
          <p class="mt-1 max-w-2xl text-sm text-[var(--text-muted)]">{{ t('dashboard.emptyHint') }}</p>
        </div>

        <div class="flex flex-wrap gap-2">
          <RouterLink v-if="auth.allowed('parcel.create')" :to="{ name: 'parcel-new' }">
            <BaseButton variant="accent" size="sm">{{ t('parcels.createTitle') }}</BaseButton>
          </RouterLink>
          <RouterLink v-if="auth.allowed('import.run')" :to="{ name: 'import' }">
            <BaseButton variant="outline" size="sm">{{ t('nav.import') }}</BaseButton>
          </RouterLink>
        </div>
      </div>
    </section>

    <!-- ======================= Colis ======================= -->
    <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <StatTile
        :label="t('dashboard.kpiParcels')"
        :value="formatNumber(parcelStats.total, locale)"
        :hint="t('dashboard.kpiParcelsHint')"
        icon="M4 8h16v12H4V8Zm0 0 2-4h12l2 4M9 12h6" />

      <StatTile
        :label="t('dashboard.kpiParcelsActive')"
        :value="formatNumber(parcelStats.active, locale)"
        :hint="t('dashboard.kpiParcelsActiveHint')"
        icon="M12 21s7-6.2 7-11a7 7 0 1 0-14 0c0 4.8 7 11 7 11Zm0-8.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z" />

      <StatTile
        :label="t('dashboard.kpiUnpaid')"
        :value="formatNumber(parcelStats.unpaid, locale)"
        :hint="t('dashboard.kpiUnpaidHint')"
        :tone="parcelStats.unpaid > 0 ? 'critical' : 'good'"
        icon="M3 7h18v10H3V7Zm0 4h18M7 15h3" />

      <StatTile
        :label="t('dashboard.kpiOutstanding')"
        :value="formatMoney(parcelStats.outstanding, locale)"
        :hint="t('dashboard.kpiOutstandingHint')"
        :tone="parcelStats.outstanding > 0 ? 'critical' : 'good'"
        icon="M12 3v18m4.5-14H10a3 3 0 0 0 0 6h4a3 3 0 0 1 0 6H7" />
    </section>

    <!-- Files de travail : ce qui attend une action -->
    <section class="card p-4">
      <header class="flex flex-wrap items-baseline justify-between gap-3">
        <div>
          <h3 class="text-sm font-bold text-[var(--text-primary)]">{{ t('dashboard.queues') }}</h3>
          <p class="mt-0.5 text-xs text-[var(--text-muted)]">
            {{ t('dashboard.queuesHint') }}
            <!-- Sans cette mention, on croirait que la file suit la période
                 et on manquerait tout ce qui traîne depuis plus longtemps. -->
            <span v-if="periodLabel"> · {{ t('dashboard.queuesAllPeriods') }}</span>
          </p>
        </div>

        <RouterLink
          :to="{ name: 'parcels' }"
          class="text-xs font-bold text-[var(--color-navy-800)] hover:underline">
          {{ t('dashboard.seeAll') }}
        </RouterLink>
      </header>

      <ul class="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
        <li v-for="queue in queues" :key="queue.status">
          <RouterLink
            :to="{ name: 'parcels', query: { pending: queue.status } }"
            class="flex items-center gap-3 rounded-lg border p-3 transition-colors"
            :class="queue.allowed ? 'hover:bg-[var(--surface-2)]' : 'pointer-events-none opacity-55'"
            :style="{ borderColor: 'var(--border-subtle)' }"
            :title="queue.allowed ? '' : t('common.unauthorized')">
            <span
              class="grid size-9 shrink-0 place-items-center rounded-lg"
              :style="{ background: 'var(--surface-3)', color: statusColorVar(queue.status) }"
              aria-hidden="true">
              <svg v-if="queue.allowed" class="size-5" viewBox="0 0 24 24" fill="none">
                <path
                  :d="STATUS_ICON[queue.status]"
                  stroke="currentColor"
                  stroke-width="1.7"
                  stroke-linecap="round"
                  stroke-linejoin="round" />
              </svg>
              <svg v-else class="size-4 text-[var(--text-muted)]" viewBox="0 0 20 20" fill="none">
                <path
                  d="M6 9V6.5a4 4 0 1 1 8 0V9M5 9h10v7H5V9Z"
                  stroke="currentColor"
                  stroke-width="1.6"
                  stroke-linejoin="round" />
              </svg>
            </span>

            <div class="min-w-0">
              <p class="truncate text-xs font-semibold text-[var(--text-primary)]">
                {{ t(`statusAction.${queue.status}`) }}
              </p>
              <p class="text-lg font-extrabold tabular-nums leading-tight text-[var(--text-primary)]">
                {{ formatNumber(queue.count, locale) }}
              </p>
            </div>
          </RouterLink>
        </li>
      </ul>
    </section>

    <!-- Répartition des colis par étape -->
    <section class="card p-4">
      <h3 class="text-sm font-bold text-[var(--text-primary)]">{{ t('dashboard.parcelStatus') }}</h3>
      <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('dashboard.parcelStatusHint') }}</p>

      <ul class="mt-3 grid gap-2 sm:grid-cols-3 lg:grid-cols-5">
        <li v-for="cell in parcelStatusCells" :key="cell.status">
          <RouterLink
            :to="{ name: 'parcels', query: { status: cell.status } }"
            class="block rounded-lg border p-3 transition-colors hover:bg-[var(--surface-2)]"
            :style="{ borderColor: 'var(--border-subtle)' }">
            <span
              class="mb-1.5 block h-1 w-8 rounded-full"
              :style="{ background: statusColorVar(cell.status) }"
              aria-hidden="true" />
            <p class="text-xs font-semibold text-[var(--text-primary)]">
              {{ t(`status.${cell.status}`) }}
            </p>
            <p class="text-lg font-extrabold tabular-nums leading-tight text-[var(--text-primary)]">
              {{ formatNumber(cell.count, locale) }}
            </p>
          </RouterLink>
        </li>
      </ul>
    </section>

    <!-- ===================== Expéditions ===================== -->
    <h2 class="pt-1 text-xs font-bold uppercase tracking-[0.12em] text-[var(--text-muted)]">
      {{ t('nav.shipments') }}
    </h2>

    <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <StatTile
        :label="t('dashboard.kpiActive')"
        :value="formatNumber(stats.active, locale)"
        :hint="t('dashboard.kpiActiveHint')"
        icon="M3 8h13v9H3V8Zm13 3h3.5l1.5 3v3h-5v-6ZM6.5 20a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Zm11 0a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z" />

      <StatTile
        :label="t('dashboard.kpiVolume')"
        :value="formatCbm(stats.volume, locale)"
        :hint="t('dashboard.kpiVolumeHint')"
        icon="M12 3 3 7.5v9L12 21l9-4.5v-9L12 3Zm0 0v18M3 7.5l9 4.5 9-4.5" />

      <StatTile
        :label="t('dashboard.kpiLate')"
        :value="formatNumber(stats.late, locale)"
        :hint="t('dashboard.kpiLateHint')"
        :tone="stats.late > 0 ? 'critical' : 'neutral'"
        icon="M12 8v5l3 2m6-2a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />

      <StatTile
        :label="t('dashboard.kpiRevenue')"
        :value="formatMoney(stats.amount, locale)"
        :hint="t('dashboard.kpiRevenueHint')"
        icon="M12 3v18m4.5-14H10a3 3 0 0 0 0 6h4a3 3 0 0 1 0 6H7" />
    </section>

    <!-- Graphiques -->
    <section class="grid gap-4 lg:grid-cols-2">
      <ChartCard
        :title="t('dashboard.chartStatus')"
        :hint="t('dashboard.chartStatusHint')"
        :columns="chartColumns"
        :rows="statusRows">
        <StatusPipeline :counts="store.byStatus" />
      </ChartCard>

      <ChartCard
        :title="t('dashboard.chartMode')"
        :hint="t('dashboard.chartModeHint')"
        :columns="chartColumns"
        :rows="modeRows">
        <BarChart :items="modeItems" :format="(value) => formatCbm(value, locale)" />
      </ChartCard>

      <ChartCard
        :title="t('dashboard.chartTrend')"
        :hint="t('dashboard.chartTrendHint')"
        :columns="chartColumns"
        :rows="trendRows">
        <AreaChart :points="trendPoints" :format="(value) => `${formatNumber(value, locale, 0)} m³`" />
      </ChartCard>

      <ChartCard
        :title="t('dashboard.chartAgency')"
        :hint="t('dashboard.chartAgencyHint')"
        :columns="chartColumns"
        :rows="agencyRows">
        <BarChart :items="agencyItems" :format="(value) => formatNumber(value, locale)" />
      </ChartCard>
    </section>

    <!-- Listes -->
    <section class="grid gap-4 lg:grid-cols-2">
      <!-- Retards : la seule liste où le rouge de la charte apparaît, parce
           qu'elle appelle une action. -->
      <div class="card overflow-hidden">
        <header class="flex items-baseline justify-between gap-3 px-4 pt-4">
          <div>
            <h3 class="text-sm font-bold text-[var(--text-primary)]">{{ t('dashboard.lateList') }}</h3>
            <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('dashboard.lateListHint') }}</p>
          </div>
          <span
            v-if="store.lateShipments.length"
            class="rounded-full px-2 py-0.5 text-xs font-bold text-white"
            :style="{ background: 'var(--state-critical)' }">
            {{ store.lateShipments.length }}
          </span>
        </header>

        <EmptyState
          v-if="!store.lateShipments.length"
          :title="t('dashboard.noLate')"
          icon="M5 13l4 4L19 7" />

        <ul v-else class="mt-3 divide-y" :style="{ borderColor: 'var(--border-subtle)' }">
          <li v-for="shipment in store.lateShipments.slice(0, 5)" :key="shipment.id">
            <RouterLink
              :to="{ name: 'shipment-detail', params: { id: shipment.id } }"
              class="flex items-center gap-3 px-4 py-2.5 transition-colors hover:bg-[var(--surface-2)]">
              <div class="min-w-0 flex-1">
                <p class="truncate font-mono text-xs font-bold text-[var(--text-primary)]">
                  {{ shipment.blNumber }}
                </p>
                <p class="truncate text-[11px] text-[var(--text-muted)]">
                  {{ agencyById(shipment.originAgencyId)?.city }} →
                  {{ agencyById(shipment.destAgencyId)?.city }}
                </p>
              </div>
              <StatusBadge :status="shipment.status" late size="sm" />
            </RouterLink>
          </li>
        </ul>
      </div>

      <!-- Dernières expéditions -->
      <div class="card overflow-hidden">
        <header class="flex items-baseline justify-between gap-3 px-4 pt-4">
          <div>
            <h3 class="text-sm font-bold text-[var(--text-primary)]">{{ t('dashboard.recent') }}</h3>
            <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('dashboard.recentHint') }}</p>
          </div>
          <RouterLink
            :to="{ name: 'shipments' }"
            class="shrink-0 text-xs font-bold text-[var(--color-navy-800)] hover:underline">
            {{ t('dashboard.seeAll') }}
          </RouterLink>
        </header>

        <ul class="mt-3 divide-y" :style="{ borderColor: 'var(--border-subtle)' }">
          <li v-for="shipment in store.recentShipments" :key="shipment.id">
            <RouterLink
              :to="{ name: 'shipment-detail', params: { id: shipment.id } }"
              class="flex items-center gap-3 px-4 py-2.5 transition-colors hover:bg-[var(--surface-2)]">
              <div class="min-w-0 flex-1">
                <p class="truncate font-mono text-xs font-bold text-[var(--text-primary)]">
                  {{ shipment.blNumber }}
                </p>
                <div class="mt-0.5 flex items-center gap-2">
                  <ModeBadge :mode="shipment.mode" />
                  <span class="truncate text-[11px] text-[var(--text-muted)]">
                    {{ formatDate(shipment.etd, locale) }}
                  </span>
                </div>
              </div>
              <StatusBadge :status="shipment.status" :late="isLate(shipment)" size="sm" />
            </RouterLink>
          </li>
        </ul>
      </div>
    </section>

    <!-- Derniers colis et synthèse du réseau -->
    <section class="grid gap-4 lg:grid-cols-3">
      <div class="card overflow-hidden lg:col-span-2">
        <header class="flex items-baseline justify-between gap-3 px-4 pt-4">
          <div>
            <h3 class="text-sm font-bold text-[var(--text-primary)]">
              {{ t('dashboard.recentParcels') }}
            </h3>
            <p class="mt-0.5 text-xs text-[var(--text-muted)]">
              {{ t('dashboard.recentParcelsHint') }}
            </p>
          </div>
          <RouterLink
            :to="{ name: 'parcels' }"
            class="shrink-0 text-xs font-bold text-[var(--color-navy-800)] hover:underline">
            {{ t('dashboard.seeAll') }}
          </RouterLink>
        </header>

        <EmptyState
          v-if="!parcels.recent.length"
          :title="t('common.noResults')"
          :hint="t('parcels.emptyHint')" />

        <ul v-else class="mt-3 divide-y" :style="{ borderColor: 'var(--border-subtle)' }">
          <li v-for="parcel in parcels.recent" :key="parcel.id">
            <RouterLink
              :to="{ name: 'parcel-detail', params: { id: parcel.id } }"
              class="flex flex-wrap items-center gap-3 px-4 py-2.5 transition-colors hover:bg-[var(--surface-2)]">
              <div class="min-w-0 flex-1">
                <p class="truncate font-mono text-xs font-bold text-[var(--text-primary)]">
                  {{ parcel.reference }}
                </p>
                <p class="truncate text-[11px] text-[var(--text-muted)]">
                  {{ parcel.recipient.name }} ·
                  {{ agencyById(parcel.originAgencyId)?.city }} →
                  {{ agencyById(parcel.destinationAgencyId)?.city }}
                </p>
              </div>

              <div class="flex shrink-0 items-center gap-2">
                <PaymentBadge :status="parcel.payment.status" size="sm" />
                <StatusBadge :status="parcel.status" size="sm" />
              </div>
            </RouterLink>
          </li>
        </ul>
      </div>

      <!-- Réseau : comptes et agences, une même table pour tous les rôles -->
      <div class="card p-4">
        <h3 class="text-sm font-bold text-[var(--text-primary)]">{{ t('dashboard.network') }}</h3>
        <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('dashboard.networkHint') }}</p>

        <dl class="mt-3 space-y-2.5">
          <div
            v-for="row in [
              { key: 'agencies', value: network.agencies, to: 'agencies' },
              { key: 'users', value: network.users, to: 'users' },
              { key: 'agents', value: network.agents, to: 'users' },
              { key: 'admins', value: network.admins, to: 'users' },
            ]"
            :key="row.key"
            class="flex items-baseline justify-between gap-3 border-b pb-2 last:border-0 last:pb-0"
            :style="{ borderColor: 'var(--border-subtle)' }">
            <dt class="text-xs text-[var(--text-secondary)]">{{ t(`dashboard.net${row.key}`) }}</dt>
            <dd class="text-base font-bold tabular-nums text-[var(--text-primary)]">
              {{ formatNumber(row.value, locale) }}
            </dd>
          </div>
        </dl>

        <RouterLink
          v-if="auth.allowed('user.view')"
          :to="{ name: 'users' }"
          class="mt-3 block text-xs font-bold text-[var(--color-navy-800)] hover:underline">
          {{ t('dashboard.manageUsers') }}
        </RouterLink>
      </div>
    </section>
  </div>
</template>
