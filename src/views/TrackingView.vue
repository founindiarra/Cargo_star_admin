<script setup>
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ModeBadge from '@/components/ui/ModeBadge.vue'
import ParcelTimeline from '@/components/ui/ParcelTimeline.vue'
import PaymentBadge from '@/components/ui/PaymentBadge.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { agencyById } from '@/data/agencies'
import { formatDate, formatMoney, formatNumber } from '@/lib/format'
import { statusColorVar, statusProgress } from '@/lib/status'
import { useParcelsStore } from '@/stores/parcels'

/**
 * Suivi d'un colis par sa référence.
 *
 * C'est l'écran qu'on ouvre quand un client appelle : une seule saisie, et
 * tout ce qu'il faut pour lui répondre — où en est le colis, ce qu'il
 * reste à payer, quand il pourra le retirer.
 */
const { t, locale } = useI18n()
const store = useParcelsStore()

const query = ref('')
const searched = ref(false)
const parcel = ref(null)

function submit() {
  const value = query.value.trim()
  if (!value) return

  parcel.value = store.trackReference(value)
  searched.value = true
}

function pickRecent(reference) {
  query.value = reference
  submit()
}

const progress = computed(() =>
  parcel.value ? statusProgress(parcel.value.status, parcel.value.preparationSkipped) : 0,
)
</script>

<template>
  <div class="space-y-4">
    <!-- Saisie -->
    <section class="card p-4">
      <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('tracking.title') }}</h2>
      <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('tracking.subtitle') }}</p>

      <form class="mt-3 flex flex-wrap gap-2" @submit.prevent="submit">
        <input
          v-model="query"
          type="search"
          placeholder="CS-2026-8F3K2Q"
          class="h-11 min-w-0 flex-1 rounded-lg border bg-[var(--surface-1)] px-3 font-mono text-base uppercase text-[var(--text-primary)] placeholder:font-sans placeholder:normal-case placeholder:text-[var(--text-muted)]"
          :style="{ borderColor: 'var(--border-strong)' }" />
        <BaseButton variant="accent" size="lg" type="submit">{{ t('tracking.track') }}</BaseButton>
      </form>

      <!-- Recherches récentes, partagées avec le scanner -->
      <div v-if="store.recentSearches.length" class="mt-3 flex flex-wrap items-center gap-1.5">
        <span class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
          {{ t('scan.recent') }}
        </span>
        <button
          v-for="entry in store.recentSearches.slice(0, 6)"
          :key="entry.query"
          type="button"
          class="rounded-full border px-2.5 py-1 font-mono text-[11px] font-semibold transition-colors hover:bg-[var(--surface-3)]"
          :style="{
            borderColor: 'var(--border-subtle)',
            color: entry.found ? 'var(--text-primary)' : 'var(--text-muted)',
          }"
          @click="pickRecent(entry.query)">
          {{ entry.query }}
        </button>
      </div>
    </section>

    <EmptyState
      v-if="searched && !parcel"
      :title="t('tracking.notFound')"
      :hint="t('tracking.notFoundHint')"
      icon="M9 9a5.5 5.5 0 1 1 0 11 5.5 5.5 0 0 1 0-11Zm4 9 5 5M4 4l16 16" />

    <!-- Résultat -->
    <template v-else-if="parcel">
      <section class="card p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
          <div class="min-w-0">
            <RouterLink
              :to="{ name: 'parcel-detail', params: { id: parcel.id } }"
              class="font-mono text-xl font-extrabold tracking-tight text-[var(--text-primary)] hover:underline">
              {{ parcel.reference }}
            </RouterLink>

            <p class="mt-0.5 text-sm text-[var(--text-secondary)]">
              {{ parcel.productName || parcel.description }}
            </p>

            <div class="mt-2 flex flex-wrap items-center gap-2">
              <StatusBadge :status="parcel.status" size="sm" />
              <ModeBadge :mode="parcel.mode" />
              <PaymentBadge :status="parcel.payment.status" size="sm" />
            </div>
          </div>

          <div class="text-right">
            <p class="text-xl font-extrabold tabular-nums text-[var(--text-primary)]">
              {{ formatMoney(parcel.pricing.total, locale) }}
            </p>
            <p
              v-if="parcel.payment.balance > 0"
              class="text-xs font-semibold tabular-nums"
              :style="{ color: 'var(--state-critical)' }">
              {{ t('parcels.balance') }} {{ formatMoney(parcel.payment.balance, locale) }}
            </p>
          </div>
        </div>

        <div class="mt-4">
          <div class="mb-1 flex items-baseline justify-between text-[11px] text-[var(--text-muted)]">
            <span>{{ t('status.progress') }}</span>
            <span class="tabular-nums">{{ Math.round(progress * 100) }} %</span>
          </div>
          <div class="h-1.5 overflow-hidden rounded-full" :style="{ background: 'var(--surface-3)' }">
            <div
              class="h-full rounded-full transition-[width] duration-300"
              :style="{ width: `${progress * 100}%`, background: statusColorVar(parcel.status) }" />
          </div>
        </div>

        <dl class="mt-4 grid gap-x-6 gap-y-3 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
              {{ t('parcels.recipient') }}
            </dt>
            <dd class="text-sm font-medium text-[var(--text-primary)]">{{ parcel.recipient.name }}</dd>
          </div>
          <div>
            <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
              {{ t('agency.label') }}
            </dt>
            <dd class="text-sm text-[var(--text-primary)]">
              {{ agencyById(parcel.originAgencyId)?.city }} →
              {{ agencyById(parcel.destinationAgencyId)?.city }}
            </dd>
          </div>
          <div>
            <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
              {{ t('parcels.measure') }}
            </dt>
            <dd class="text-sm tabular-nums text-[var(--text-primary)]">
              {{ formatNumber(parcel.pricing.measure, locale, 2) }}
              {{ parcel.pricing.unit === 'kg' ? 'kg' : 'CBM' }}
            </dd>
          </div>
          <div>
            <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
              {{ t('parcels.createdAt') }}
            </dt>
            <dd class="text-sm text-[var(--text-primary)]">{{ formatDate(parcel.createdAt, locale) }}</dd>
          </div>
        </dl>
      </section>

      <section class="card p-4">
        <h2 class="mb-3 text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.history') }}</h2>
        <ParcelTimeline :parcel="parcel" />
      </section>
    </template>

    <EmptyState
      v-else
      :title="t('tracking.empty')"
      :hint="t('tracking.emptyHint')"
      icon="M12 21s7-6.2 7-11a7 7 0 1 0-14 0c0 4.8 7 11 7 11Zm0-8.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z" />
  </div>
</template>
