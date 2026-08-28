<script setup>
import { useUiStore } from '@/stores/ui'

/**
 * Messages éphémères, en bas à droite.
 * Chaque message porte une icône en plus de sa couleur : le rouge d'une
 * erreur ne doit pas être la seule chose qui la signale.
 */
const ui = useUiStore()

const ICON = {
  success: 'M4 10.5 8 14.5 16 6',
  error: 'M10 6v5m0 3h.01M10 2.5 18 17H2L10 2.5Z',
  info: 'M10 8.5v5m0-8h.01',
}

const COLOR = {
  success: 'var(--state-good)',
  error: 'var(--state-critical)',
  info: 'var(--series-1)',
}
</script>

<template>
  <div
    class="pointer-events-none fixed bottom-4 right-4 z-[60] flex w-[min(24rem,calc(100vw-2rem))] flex-col gap-2">
    <TransitionGroup name="toast">
      <div
        v-for="toast in ui.toasts"
        :key="toast.id"
        class="pointer-events-auto flex items-start gap-3 rounded-xl border px-4 py-3 text-sm"
        :style="{
          background: 'var(--surface-1)',
          borderColor: 'var(--border-subtle)',
          boxShadow: '0 12px 32px rgb(13 22 56 / 0.18)',
        }"
        role="status">
        <svg
          class="mt-0.5 size-4 shrink-0"
          viewBox="0 0 20 20"
          fill="none"
          :style="{ color: COLOR[toast.kind] }"
          aria-hidden="true">
          <path
            :d="ICON[toast.kind]"
            stroke="currentColor"
            stroke-width="1.9"
            stroke-linecap="round"
            stroke-linejoin="round" />
        </svg>

        <p class="flex-1 leading-snug text-[var(--text-primary)]">{{ toast.message }}</p>

        <button
          type="button"
          class="-mr-1 -mt-0.5 rounded p-1 text-[var(--text-muted)] transition-colors hover:bg-[var(--surface-3)]"
          @click="ui.dismiss(toast.id)">
          <span class="sr-only">Fermer</span>
          <svg class="size-3.5" viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path d="m5 5 10 10M15 5 5 15" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
          </svg>
        </button>
      </div>
    </TransitionGroup>
  </div>
</template>

<style scoped>
.toast-enter-active,
.toast-leave-active {
  transition:
    opacity 0.2s ease,
    transform 0.2s ease;
}
.toast-enter-from,
.toast-leave-to {
  opacity: 0;
  transform: translateX(12px);
}
</style>
