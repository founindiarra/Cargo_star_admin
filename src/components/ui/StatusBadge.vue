<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

import { statusColorVar } from '@/lib/status'

/**
 * Pastille de statut.
 *
 * Le statut n'est jamais porté par la couleur seule : la pastille
 * s'accompagne toujours de son libellé traduit. La couleur vient d'une
 * rampe ordinale — même teinte, clarté croissante avec l'avancement —
 * parce qu'un statut est une progression, pas une identité.
 */
const props = defineProps({
  status: { type: String, required: true },
  late: { type: Boolean, default: false },
  size: { type: String, default: 'md' }, // sm | md
})

const { t } = useI18n()

const label = computed(() => t(`status.${props.status}`))
const color = computed(() => statusColorVar(props.status))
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
      :style="{ background: color }"
      aria-hidden="true" />
    {{ label }}

    <!-- Le retard est un état réservé : rouge de la charte, jamais une
         couleur de série, et toujours accompagné de son mot. -->
    <span
      v-if="late"
      class="ml-0.5 rounded px-1.5 py-px text-[10px] font-bold uppercase tracking-wide"
      :style="{ background: 'var(--state-critical)', color: '#fff' }">
      {{ t('status.late') }}
    </span>
  </span>
</template>
