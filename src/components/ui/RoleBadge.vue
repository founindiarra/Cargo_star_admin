<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

import { roleById } from '@/lib/roles'

/**
 * Pastille de rôle.
 *
 * Le rôle n'est jamais porté par la couleur seule : la pastille porte
 * toujours son libellé. La teinte vient du registre des rôles, donc un
 * rôle ajouté demain arrive avec la sienne sans toucher à ce composant.
 */
const props = defineProps({
  role: { type: String, required: true },
  showScope: { type: Boolean, default: false },
})

const { t } = useI18n()

const definition = computed(() => roleById(props.role))
const accent = computed(() => definition.value?.accent ?? 'var(--text-muted)')
</script>

<template>
  <span class="inline-flex flex-col gap-0.5">
    <span
      class="inline-flex w-fit items-center gap-1.5 rounded-full border px-2 py-0.5 text-[11px] font-bold whitespace-nowrap"
      :style="{
        borderColor: 'var(--border-subtle)',
        background: 'var(--surface-2)',
        color: 'var(--text-primary)',
      }">
      <span class="size-2 shrink-0 rounded-full" :style="{ background: accent }" aria-hidden="true" />
      {{ t(`role.${role}`) }}
    </span>

    <span v-if="showScope && definition" class="text-[10px] text-[var(--text-muted)]">
      {{ definition.scope === 'network' ? t('role.scopeNetwork') : t('role.scopeAgency') }}
    </span>
  </span>
</template>
