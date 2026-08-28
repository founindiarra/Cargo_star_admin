<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

import { PAYMENT_TONE } from '@/lib/parcels'

/**
 * État de paiement d'un colis.
 *
 * Les trois états sont des états réservés, pas une série : le rouge de
 * l'impayé et le vert du soldé ne servent jamais à distinguer un mode de
 * transport d'un autre. Le mot accompagne toujours la couleur.
 */
const props = defineProps({
  status: { type: String, required: true }, // unpaid | partial | paid
  size: { type: String, default: 'md' },
})

const { t } = useI18n()

const tone = computed(() => PAYMENT_TONE[props.status] ?? 'var(--text-muted)')
</script>

<template>
  <span
    class="inline-flex items-center rounded-full border font-semibold whitespace-nowrap"
    :class="size === 'sm' ? 'gap-1.5 px-2 py-0.5 text-[11px]' : 'gap-2 px-2.5 py-1 text-xs'"
    :style="{
      borderColor: 'var(--border-subtle)',
      background: 'var(--surface-2)',
      color: 'var(--text-primary)',
    }">
    <span
      class="rounded-full"
      :class="size === 'sm' ? 'size-2' : 'size-2.5'"
      :style="{ background: tone }"
      aria-hidden="true" />
    {{ t(`payment.${status}`) }}
  </span>
</template>
