<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

import { MODE_COLOR_VAR } from '@/lib/status'

/** Mode de transport : maritime, aérien ou groupage. */
const props = defineProps({
  mode: { type: String, required: true },
})

const { t } = useI18n()

const color = computed(() => MODE_COLOR_VAR[props.mode] ?? 'var(--text-muted)')

const path = computed(
  () =>
    ({
      // Navire
      mer: 'M3 17h18l-2 4H5l-2-4Zm2-2V9h14v6M9 9V6h6v3M12 3v3',
      // Avion
      air: 'M4 14l16-6-4 12-3-5-5-1Z',
      // Cartons empilés
      groupage: 'M4 8h7v7H4V8Zm9 0h7v7h-7V8ZM8 15h8v6H8v-6Z',
    })[props.mode],
)
</script>

<template>
  <span class="inline-flex items-center gap-1.5 whitespace-nowrap text-xs font-medium">
    <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" aria-hidden="true">
      <path
        :d="path"
        :stroke="color"
        stroke-width="1.7"
        stroke-linecap="round"
        stroke-linejoin="round" />
    </svg>
    {{ t(`mode.${mode}`) }}
  </span>
</template>
