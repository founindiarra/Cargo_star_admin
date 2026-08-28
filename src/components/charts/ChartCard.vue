<script setup>
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * Cadre commun à tous les graphiques.
 *
 * Il porte le titre, la légende, et surtout la bascule « voir les données ».
 * Un graphique qui n'offre pas son tableau exclut les lecteurs d'écran et
 * ceux qui distinguent mal les couleurs : la bascule n'est pas une option.
 */
defineProps({
  title: { type: String, required: true },
  hint: { type: String, default: '' },
  /** Colonnes du tableau de repli : [{ key, label }] */
  columns: { type: Array, default: () => [] },
  /** Lignes du tableau de repli */
  rows: { type: Array, default: () => [] },
})

const { t } = useI18n()
const showTable = ref(false)
</script>

<template>
  <section class="card flex flex-col">
    <header class="flex items-start justify-between gap-3 px-4 pt-4">
      <div class="min-w-0">
        <h3 class="text-sm font-bold text-[var(--text-primary)]">{{ title }}</h3>
        <p v-if="hint" class="mt-0.5 text-xs text-[var(--text-muted)]">{{ hint }}</p>
      </div>

      <button
        v-if="columns.length"
        type="button"
        class="shrink-0 rounded-lg border px-2 py-1 text-[11px] font-semibold text-[var(--text-secondary)] transition-colors hover:bg-[var(--surface-3)]"
        :style="{ borderColor: 'var(--border-strong)' }"
        :aria-pressed="showTable"
        @click="showTable = !showTable">
        {{ showTable ? t('common.showChart') : t('common.showTable') }}
      </button>
    </header>

    <div class="flex-1 px-4 pb-4 pt-3">
      <div v-if="!showTable">
        <slot />
      </div>

      <div v-else class="max-h-72 overflow-auto">
        <table class="w-full text-xs">
          <thead>
            <tr class="text-left text-[var(--text-muted)]">
              <th
                v-for="column in columns"
                :key="column.key"
                class="sticky top-0 bg-[var(--surface-1)] py-2 pr-3 font-semibold">
                {{ column.label }}
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, index) in rows" :key="index" class="border-t">
              <td
                v-for="column in columns"
                :key="column.key"
                class="py-1.5 pr-3 text-[var(--text-primary)]">
                {{ row[column.key] }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <footer v-if="$slots.legend && !showTable" class="px-4 pb-4">
      <slot name="legend" />
    </footer>
  </section>
</template>
