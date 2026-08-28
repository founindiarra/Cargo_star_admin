<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'

import EmptyState from '@/components/ui/EmptyState.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { formatDateTime, formatNumber } from '@/lib/format'
import { useShipmentsStore } from '@/stores/shipments'

const { t, locale } = useI18n()
const store = useShipmentsStore()

/**
 * Journal des alertes poussées vers l'application mobile.
 * Chaque changement de statut en produit une : c'est la trace de ce que
 * les clients ont réellement reçu.
 */
const rows = computed(() =>
  [...store.notifications].sort((a, b) => new Date(b.sentAt) - new Date(a.sentAt)),
)
</script>

<template>
  <div class="card overflow-hidden">
    <EmptyState v-if="!rows.length" :title="t('notifications.empty')" />

    <div v-else class="overflow-x-auto">
      <table class="w-full min-w-[46rem] text-sm">
        <thead>
          <tr class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
            <th class="px-4 py-2.5 font-bold">{{ t('shipments.blNumber') }}</th>
            <th class="px-3 py-2.5 font-bold">{{ t('status.label') }}</th>
            <th class="px-3 py-2.5 font-bold">{{ t('notifications.sentAt') }}</th>
            <th class="px-3 py-2.5 font-bold">{{ t('notifications.channel') }}</th>
            <th class="px-3 py-2.5 text-right font-bold">{{ t('notifications.recipients') }}</th>
            <th class="px-4 py-2.5 font-bold">{{ t('common.details') }}</th>
          </tr>
        </thead>

        <tbody>
          <tr
            v-for="alert in rows"
            :key="alert.id"
            class="border-t transition-colors hover:bg-[var(--surface-2)]"
            :style="{ borderColor: 'var(--border-subtle)' }">
            <td class="px-4 py-2.5">
              <RouterLink
                :to="{ name: 'shipment-detail', params: { id: alert.shipmentId } }"
                class="font-mono text-xs font-bold text-[var(--text-primary)] hover:underline">
                {{ alert.blNumber }}
              </RouterLink>
            </td>

            <td class="px-3 py-2.5"><StatusBadge :status="alert.status" size="sm" /></td>

            <td class="px-3 py-2.5 whitespace-nowrap text-xs text-[var(--text-secondary)]">
              {{ formatDateTime(alert.sentAt, locale) }}
            </td>

            <td class="px-3 py-2.5">
              <span
                class="rounded px-1.5 py-0.5 font-mono text-[10px] font-bold uppercase"
                :style="{ background: 'var(--surface-3)', color: 'var(--text-secondary)' }">
                {{ alert.channel }}
              </span>
            </td>

            <td class="px-3 py-2.5 text-right text-xs tabular-nums">
              {{ formatNumber(alert.recipients, locale) }}
            </td>

            <!-- L'échec de remise n'est pas signalé par la seule couleur :
                 il porte son mot et son icône. -->
            <td class="px-4 py-2.5">
              <span class="inline-flex items-center gap-1.5 text-xs font-semibold">
                <svg
                  class="size-3.5"
                  viewBox="0 0 20 20"
                  fill="none"
                  :style="{ color: alert.delivered ? 'var(--state-good)' : 'var(--state-critical)' }"
                  aria-hidden="true">
                  <path
                    :d="alert.delivered ? 'M4 10.5 8 14.5 16 6' : 'M6 6l8 8M14 6l-8 8'"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round" />
                </svg>
                {{ alert.delivered ? t('notifications.delivered') : t('notifications.failed') }}
              </span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
