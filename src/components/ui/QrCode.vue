<script setup>
import { computed } from 'vue'

import { qrMatrix, qrPath } from '@/lib/parcels'

/**
 * QR Code de l'étiquette, rendu en SVG.
 *
 * Le SVG plutôt qu'un canvas : il s'imprime net à n'importe quelle taille,
 * et une étiquette floue au quai de chargement ne se scanne pas.
 *
 * La zone de silence (quiet zone) de 4 modules autour du code fait partie
 * de la norme : sans elle, beaucoup de lecteurs échouent.
 */
const props = defineProps({
  value: { type: String, required: true },
  size: { type: Number, default: 160 },
})

const matrix = computed(() => qrMatrix(props.value))
const modules = computed(() => matrix.value.length)
const path = computed(() => qrPath(matrix.value))
const box = computed(() => modules.value + 8)
</script>

<template>
  <svg
    :width="size"
    :height="size"
    :viewBox="`0 0 ${box} ${box}`"
    shape-rendering="crispEdges"
    role="img"
    :aria-label="value">
    <rect :width="box" :height="box" fill="#ffffff" />
    <g transform="translate(4 4)">
      <path :d="path" fill="#000000" />
    </g>
  </svg>
</template>
