<script setup>
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'

import { PERIOD_PRESETS, describePeriod, loadPeriod, resolvePeriod, savePeriod } from '@/lib/period'

/**
 * Choix d'une plage de dates.
 *
 * Les raccourcis couvrent ce qu'on demande vingt fois par jour ; la plage
 * personnalisée existe pour la clôture, où les bornes sont imposées de
 * l'extérieur. Elle ne s'ouvre que si on la choisit : deux champs de date
 * visibles en permanence encombrent une barre de filtres pour un usage rare.
 *
 * Le composant émet la **plage résolue** en plus de la période brute :
 * l'écran appelant n'a pas à connaître la règle du « ce trimestre », et il
 * n'y a qu'un seul endroit où elle puisse être fausse.
 */
const props = defineProps({
  /** Clé de mémorisation — un écran, une période retenue. */
  storageKey: { type: String, required: true },
  /** Raccourci retenu à la première visite. */
  fallback: { type: String, default: '30d' },
  /** Raccourcis à masquer sur cet écran, s'il y en a. */
  exclude: { type: Array, default: () => [] },
})

const emit = defineEmits(['change'])

const { t, locale } = useI18n()

const period = ref(loadPeriod(props.storageKey, props.fallback))
const customOpen = ref(period.value.preset === 'custom')

const presets = computed(() => PERIOD_PRESETS.filter((key) => !props.exclude.includes(key)))

const range = computed(() => resolvePeriod(period.value))

const label = computed(() => describePeriod(range.value, locale.value))

/** Vrai quand « personnalisé » est choisi sans qu'aucune borne ne soit posée. */
const incomplete = computed(
  () => period.value.preset === 'custom' && !period.value.from && !period.value.to,
)

function choose(preset) {
  period.value = { ...period.value, preset }
  customOpen.value = preset === 'custom'
}

// Une seule source d'émission : le parent reçoit toujours la plage qui
// correspond exactement à ce qui est affiché, y compris au premier rendu.
watch(
  period,
  (value) => {
    savePeriod(props.storageKey, value)
    emit('change', { period: value, range: resolvePeriod(value) })
  },
  { immediate: true, deep: true },
)
</script>

<template>
  <div class="flex flex-wrap items-center gap-2">
    <div
      class="flex flex-wrap gap-0.5 rounded-lg border p-0.5"
      role="group"
      :aria-label="t('period.label')"
      :style="{ borderColor: 'var(--border-strong)' }">
      <button
        v-for="preset in presets"
        :key="preset"
        type="button"
        class="rounded-md px-2.5 py-1 text-xs font-semibold transition-colors"
        :aria-pressed="period.preset === preset"
        :style="{
          background: period.preset === preset ? 'var(--color-navy-800)' : 'transparent',
          color: period.preset === preset ? '#fff' : 'var(--text-secondary)',
        }"
        @click="choose(preset)">
        {{ t(`period.${preset}`) }}
      </button>
    </div>

    <div v-if="customOpen" class="flex flex-wrap items-center gap-1.5">
      <label class="sr-only" :for="`${storageKey}-from`">{{ t('period.from') }}</label>
      <input
        :id="`${storageKey}-from`"
        v-model="period.from"
        type="date"
        class="h-9 rounded-lg border bg-[var(--surface-1)] px-2 text-xs text-[var(--text-primary)]"
        :style="{ borderColor: 'var(--border-strong)' }" />

      <span class="text-xs text-[var(--text-muted)]" aria-hidden="true">→</span>

      <label class="sr-only" :for="`${storageKey}-to`">{{ t('period.to') }}</label>
      <input
        :id="`${storageKey}-to`"
        v-model="period.to"
        type="date"
        class="h-9 rounded-lg border bg-[var(--surface-1)] px-2 text-xs text-[var(--text-primary)]"
        :style="{ borderColor: 'var(--border-strong)' }" />
    </div>

    <!-- Ce qui est réellement compté : sans cette mention, « ce trimestre »
         reste une promesse que rien ne confirme à l'écran. -->
    <p v-if="label" class="text-xs text-[var(--text-muted)]">{{ label }}</p>
    <p v-else-if="incomplete" class="text-xs text-[var(--text-muted)]">
      {{ t('period.pickDates') }}
    </p>
    <p v-else class="text-xs text-[var(--text-muted)]">{{ t('period.allHint') }}</p>
  </div>
</template>
