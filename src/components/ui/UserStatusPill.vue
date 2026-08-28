<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

import { STATUS_TONE } from '@/lib/roles'

/**
 * Statut d'un compte : actif, inactif ou suspendu.
 *
 * « Suspendu » n'est pas un synonyme de « inactif » : le premier fait
 * suite à un incident, le second à une décision d'organisation. Les
 * distinguer garde la raison lisible des mois plus tard.
 */
const props = defineProps({
  status: { type: String, required: true },
})

const { t } = useI18n()

const tone = computed(() => STATUS_TONE[props.status] ?? 'var(--text-muted)')

const labelKey = computed(
  () =>
    ({
      actif: 'users.statusActif',
      inactif: 'users.statusInactif',
      suspendu: 'users.statusSuspendu',
    })[props.status] ?? 'users.statusInactif',
)
</script>

<template>
  <span class="inline-flex items-center gap-1.5 text-xs font-semibold whitespace-nowrap">
    <span class="size-2 shrink-0 rounded-full" :style="{ background: tone }" aria-hidden="true" />
    <span :style="{ color: status === 'suspendu' ? tone : 'var(--text-primary)' }">
      {{ t(labelKey) }}
    </span>
  </span>
</template>
