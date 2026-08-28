<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

import { pricingBreakdown } from '@/lib/parcels'
import { formatMoney, formatNumber, formatRate } from '@/lib/format'

/**
 * Détail du montant d'un colis.
 *
 * On affiche la décomposition, pas seulement le total : quand un client
 * conteste un montant, il faut pouvoir lui montrer la ligne qui pose
 * problème. La révision du barème est rappelée en pied — c'est elle qui
 * explique pourquoi deux colis identiques n'ont pas le même prix.
 */
const props = defineProps({
  pricing: { type: Object, required: true },
})

const { t, locale } = useI18n()

const lines = computed(() => pricingBreakdown(props.pricing))

const rule = computed(() => {
  const measure = formatNumber(props.pricing.measure, locale.value, 2)
  const unit = props.pricing.unit === 'kg' ? 'kg' : 'CBM'
  return `${measure} ${unit} × ${formatRate(props.pricing.unitRate, locale.value)}`
})
</script>

<template>
  <div class="space-y-2">
    <p class="text-xs text-[var(--text-muted)]">{{ rule }}</p>

    <dl class="space-y-1.5">
      <div
        v-for="line in lines"
        :key="line.key"
        class="flex items-baseline justify-between gap-4 text-sm"
        :class="line.emphasis === 'total' ? 'border-t pt-2' : ''"
        :style="line.emphasis === 'total' ? { borderColor: 'var(--border-subtle)' } : null">
        <dt
          :class="line.emphasis === 'total' ? 'font-bold text-[var(--text-primary)]' : 'text-[var(--text-secondary)]'">
          {{ t(`parcels.breakdown.${line.key}`) }}
        </dt>
        <dd
          class="tabular-nums"
          :class="line.emphasis === 'total' ? 'text-base font-bold' : 'font-medium'"
          :style="line.emphasis === 'discount' ? { color: 'var(--state-good)' } : { color: 'var(--text-primary)' }">
          {{ formatMoney(line.amount, locale) }}
        </dd>
      </div>
    </dl>

    <p v-if="pricing.discountReason" class="text-xs italic text-[var(--text-muted)]">
      {{ t('parcels.discountReason') }} : {{ pricing.discountReason }}
    </p>
    <p v-if="pricing.manualReason" class="text-xs italic text-[var(--text-muted)]">
      {{ t('parcels.manualReason') }} : {{ pricing.manualReason }}
      <span v-if="pricing.manualBy">— {{ pricing.manualBy }}</span>
    </p>

    <p class="text-[11px] text-[var(--text-muted)]">
      {{ t('tariffs.revision', { n: pricing.tariffRevision }) }}
    </p>
  </div>
</template>
