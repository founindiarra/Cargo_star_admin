<script setup>
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'

import { ALL_STATUSES, statusColorVar } from '@/lib/status'

/**
 * Répartition des expéditions le long du cycle de vie.
 *
 * Une barre empilée plutôt qu'un anneau : les cinq statuts sont ordonnés,
 * et la barre montre d'un regard où se concentre le parc — ce qu'un
 * camembert oblige à reconstituer mentalement.
 *
 * Les segments sont séparés par 2 px de la couleur de fond : sans cet
 * intervalle, deux étapes voisines de la rampe se touchent et se lisent
 * comme une seule.
 */
const props = defineProps({
  /** { preparation: 4, received: 12, … } */
  counts: { type: Object, required: true },
})

const { t } = useI18n()

const hovered = ref(null)

const total = computed(() =>
  ALL_STATUSES.reduce((sum, status) => sum + (props.counts[status] ?? 0), 0),
)

const segments = computed(() =>
  ALL_STATUSES.map((status) => {
    const value = props.counts[status] ?? 0
    return {
      status,
      value,
      label: t(`status.${status}`),
      color: statusColorVar(status),
      share: total.value ? (value / total.value) * 100 : 0,
    }
  }),
)
</script>

<template>
  <div>
    <div
      class="flex h-9 w-full gap-[2px] overflow-hidden rounded-lg"
      :style="{ background: 'var(--surface-3)' }"
      role="img"
      :aria-label="
        segments.map((segment) => `${segment.label} : ${segment.value}`).join(', ')
      ">
      <div
        v-for="(segment, index) in segments"
        :key="segment.status"
        class="h-full transition-[flex-grow,opacity] duration-500 ease-out first:rounded-l-lg last:rounded-r-lg"
        :style="{
          flexGrow: segment.value,
          flexBasis: 0,
          background: segment.color,
          opacity: hovered === null || hovered === index ? 1 : 0.4,
          display: segment.value === 0 ? 'none' : 'block',
        }"
        @mouseenter="hovered = index"
        @mouseleave="hovered = null" />
    </div>

    <!-- Légende : cinq entrées, chacune avec son chiffre. L'identité ne
         repose jamais sur la seule couleur. -->
    <ul class="mt-4 grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-3">
      <li
        v-for="(segment, index) in segments"
        :key="segment.status"
        class="flex items-center gap-2 text-xs transition-opacity"
        :style="{ opacity: hovered === null || hovered === index ? 1 : 0.5 }"
        @mouseenter="hovered = index"
        @mouseleave="hovered = null">
        <span
          class="size-2.5 shrink-0 rounded-sm"
          :style="{ background: segment.color }"
          aria-hidden="true" />
        <span class="truncate text-[var(--text-secondary)]">{{ segment.label }}</span>
        <span class="ml-auto font-bold tabular-nums text-[var(--text-primary)]">
          {{ segment.value }}
        </span>
      </li>
    </ul>
  </div>
</template>
