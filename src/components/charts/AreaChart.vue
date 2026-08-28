<script setup>
import { computed, ref } from 'vue'

// Identifiant stable par instance : deux graphiques sur la même page ne
// doivent pas partager la même définition de dégradé.
let counter = 0

/**
 * Courbe d'aire, une seule série.
 *
 * Une seule série : pas de légende, le titre de la carte la nomme déjà.
 * Le survol pose un repère vertical et une infobulle — sans quoi le
 * graphique ne donnerait qu'une silhouette, jamais un chiffre.
 *
 * @typedef {{ label: string, value: number }} Point
 */
const props = defineProps({
  /** @type {Point[]} */
  points: { type: Array, required: true },
  color: { type: String, default: 'var(--series-1)' },
  format: { type: Function, default: (value) => String(value) },
  height: { type: Number, default: 180 },
})

const W = 640
const PAD = { top: 12, right: 12, bottom: 26, left: 40 }

const uid = `area-${(counter += 1)}`

const hovered = ref(null)
const svg = ref(null)

const inner = computed(() => ({
  w: W - PAD.left - PAD.right,
  h: props.height - PAD.top - PAD.bottom,
}))

const max = computed(() => {
  const highest = Math.max(1, ...props.points.map((p) => p.value))
  // On arrondit vers le haut pour que la graduation tombe juste.
  const magnitude = 10 ** Math.floor(Math.log10(highest))
  return Math.ceil(highest / magnitude) * magnitude
})

function x(index) {
  if (props.points.length <= 1) return PAD.left + inner.value.w / 2
  return PAD.left + (index / (props.points.length - 1)) * inner.value.w
}

function y(value) {
  return PAD.top + inner.value.h - (value / max.value) * inner.value.h
}

const linePath = computed(() =>
  props.points.map((point, index) => `${index === 0 ? 'M' : 'L'}${x(index)} ${y(point.value)}`).join(' '),
)

const areaPath = computed(() => {
  if (!props.points.length) return ''
  const base = PAD.top + inner.value.h
  return `${linePath.value} L${x(props.points.length - 1)} ${base} L${x(0)} ${base} Z`
})

/** Trois graduations suffisent : la grille reste discrète. */
const ticks = computed(() => [0, max.value / 2, max.value])

function onMove(event) {
  if (!svg.value || props.points.length === 0) return

  const rect = svg.value.getBoundingClientRect()
  const ratio = (event.clientX - rect.left) / rect.width
  const position = ratio * W

  let closest = 0
  let distance = Infinity
  props.points.forEach((_, index) => {
    const gap = Math.abs(x(index) - position)
    if (gap < distance) {
      distance = gap
      closest = index
    }
  })

  hovered.value = closest
}

const tooltipSide = computed(() => (hovered.value > props.points.length / 2 ? 'right' : 'left'))
</script>

<template>
  <div class="relative w-full">
    <svg
      ref="svg"
      :viewBox="`0 0 ${W} ${height}`"
      class="w-full"
      :style="{ height: `${height}px` }"
      role="img"
      preserveAspectRatio="none"
      @mousemove="onMove"
      @mouseleave="hovered = null">
      <defs>
        <linearGradient :id="uid" x1="0" y1="0" x2="0" y2="1">
          <stop offset="0%" :stop-color="color" stop-opacity="0.26" />
          <stop offset="100%" :stop-color="color" stop-opacity="0.02" />
        </linearGradient>
      </defs>

      <!-- Grille : elle situe, elle ne s'exhibe pas -->
      <g>
        <line
          v-for="tick in ticks"
          :key="tick"
          :x1="PAD.left"
          :x2="W - PAD.right"
          :y1="y(tick)"
          :y2="y(tick)"
          stroke="var(--grid-line)"
          stroke-width="1" />
      </g>

      <path :d="areaPath" :fill="`url(#${uid})`" />
      <path :d="linePath" fill="none" :stroke="color" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" />

      <!-- Repère de survol -->
      <g v-if="hovered !== null">
        <line
          :x1="x(hovered)"
          :x2="x(hovered)"
          :y1="PAD.top"
          :y2="PAD.top + inner.h"
          stroke="var(--border-strong)"
          stroke-width="1"
          stroke-dasharray="3 3" />
        <!-- Anneau de la couleur de surface : le point reste lisible même
             posé sur l'aire. -->
        <circle
          :cx="x(hovered)"
          :cy="y(points[hovered].value)"
          r="5"
          :fill="color"
          stroke="var(--surface-1)"
          stroke-width="2" />
      </g>
    </svg>

    <!-- Graduations verticales -->
    <div
      class="pointer-events-none absolute inset-y-0 left-0 flex flex-col justify-between py-[10px] text-[10px] tabular-nums text-[var(--axis-text)]"
      :style="{ height: `${height - PAD.bottom}px` }">
      <span>{{ format(max) }}</span>
      <span>{{ format(max / 2) }}</span>
      <span>0</span>
    </div>

    <!-- Libellés de l'axe du temps : un sur deux, pour ne pas les empiler -->
    <div class="mt-1 flex justify-between px-[40px] text-[10px] text-[var(--axis-text)]">
      <span v-for="(point, index) in points" :key="point.label" class="flex-1 text-center">
        <template v-if="index % 2 === 0 || points.length <= 6">{{ point.label }}</template>
      </span>
    </div>

    <!-- Infobulle -->
    <div
      v-if="hovered !== null"
      class="pointer-events-none absolute top-2 rounded-lg border px-2.5 py-1.5 text-xs shadow-lg"
      :class="tooltipSide === 'right' ? 'right-2' : 'left-11'"
      :style="{ background: 'var(--surface-1)', borderColor: 'var(--border-strong)' }">
      <p class="font-semibold text-[var(--text-primary)]">{{ points[hovered].label }}</p>
      <p class="tabular-nums text-[var(--text-secondary)]">{{ format(points[hovered].value) }}</p>
    </div>
  </div>
</template>

