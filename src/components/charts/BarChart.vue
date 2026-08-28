<script setup>
import { computed, ref } from 'vue'

/**
 * Barres horizontales.
 *
 * Horizontales et non verticales : les libellés d'agences sont longs, et
 * couchés ils se lisent sans rotation. Les valeurs sont écrites au bout de
 * chaque barre — comparer des longueurs suffit pour l'ordre de grandeur,
 * pas pour le chiffre exact.
 *
 * @typedef {{ label: string, value: number, color?: string }} Bar
 */
const props = defineProps({
  /** @type {Bar[]} */
  items: { type: Array, required: true },
  /** Couleur unique lorsque les barres ne portent pas d'identité propre */
  color: { type: String, default: 'var(--series-1)' },
  /** Formateur d'affichage de la valeur */
  format: { type: Function, default: (value) => String(value) },
  barHeight: { type: Number, default: 12 },
  gap: { type: Number, default: 22 },
})

const hovered = ref(null)

const max = computed(() => Math.max(1, ...props.items.map((item) => item.value)))
const height = computed(() => props.items.length * (props.barHeight + props.gap))

function width(value) {
  // 100 % de l'échelle, en pourcentage de la piste
  return `${Math.max(0, (value / max.value) * 100)}%`
}
</script>

<template>
  <div v-if="items.length" class="w-full" :style="{ minHeight: `${height}px` }">
    <div
      v-for="(item, index) in items"
      :key="item.label"
      class="group relative"
      :style="{ marginBottom: index === items.length - 1 ? 0 : `${gap - barHeight}px` }"
      @mouseenter="hovered = index"
      @mouseleave="hovered = null"
      @focusin="hovered = index"
      @focusout="hovered = null">
      <div class="mb-1 flex items-baseline justify-between gap-3">
        <span class="truncate text-xs text-[var(--text-secondary)]">{{ item.label }}</span>
        <span class="shrink-0 text-xs font-bold tabular-nums text-[var(--text-primary)]">
          {{ format(item.value) }}
        </span>
      </div>

      <!-- Piste : la barre est fine et posée sur une ligne de base commune,
           ce qui rend les longueurs comparables d'un coup d'œil. -->
      <div
        class="w-full overflow-hidden rounded"
        :style="{ height: `${barHeight}px`, background: 'var(--surface-3)' }"
        role="img"
        :aria-label="`${item.label} : ${format(item.value)}`"
        tabindex="0">
        <div
          class="h-full rounded-r transition-[width,opacity] duration-500 ease-out"
          :style="{
            width: width(item.value),
            background: item.color ?? color,
            opacity: hovered === null || hovered === index ? 1 : 0.45,
          }" />
      </div>
    </div>
  </div>
</template>
