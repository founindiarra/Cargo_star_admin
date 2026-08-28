<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

const props = defineProps({
  page: { type: Number, required: true },
  perPage: { type: Number, required: true },
  total: { type: Number, required: true },
})

const emit = defineEmits(['update:page', 'update:perPage'])

const { t } = useI18n()

const lastPage = computed(() => Math.max(1, Math.ceil(props.total / props.perPage)))
const from = computed(() => (props.total === 0 ? 0 : (props.page - 1) * props.perPage + 1))
const to = computed(() => Math.min(props.page * props.perPage, props.total))
</script>

<template>
  <div
    class="flex flex-wrap items-center justify-between gap-3 border-t px-4 py-3 text-xs"
    :style="{ borderColor: 'var(--border-subtle)' }">
    <p class="text-[var(--text-muted)]">
      {{ from }}–{{ to }} / {{ total }} {{ t('common.results', total) }}
    </p>

    <div class="flex items-center gap-3">
      <label class="flex items-center gap-2 text-[var(--text-muted)]">
        {{ t('common.rowsPerPage') }}
        <select
          :value="perPage"
          class="h-8 rounded-lg border bg-[var(--surface-1)] px-2 text-xs text-[var(--text-primary)]"
          :style="{ borderColor: 'var(--border-strong)' }"
          @change="emit('update:perPage', Number($event.target.value))">
          <option :value="15">15</option>
          <option :value="25">25</option>
          <option :value="50">50</option>
        </select>
      </label>

      <div class="flex items-center gap-1">
        <button
          type="button"
          class="grid size-8 place-items-center rounded-lg border transition-colors disabled:opacity-40"
          :style="{ borderColor: 'var(--border-strong)' }"
          :disabled="page <= 1"
          @click="emit('update:page', page - 1)">
          <span class="sr-only">{{ t('common.previous') }}</span>
          <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path d="M12 5 7 10l5 5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" />
          </svg>
        </button>

        <span class="px-2 font-semibold text-[var(--text-secondary)]">
          {{ page }} / {{ lastPage }}
        </span>

        <button
          type="button"
          class="grid size-8 place-items-center rounded-lg border transition-colors disabled:opacity-40"
          :style="{ borderColor: 'var(--border-strong)' }"
          :disabled="page >= lastPage"
          @click="emit('update:page', page + 1)">
          <span class="sr-only">{{ t('common.next') }}</span>
          <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path d="m8 5 5 5-5 5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" />
          </svg>
        </button>
      </div>
    </div>
  </div>
</template>
