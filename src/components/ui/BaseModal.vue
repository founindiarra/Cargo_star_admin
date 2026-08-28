<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'

/**
 * Boîte de dialogue.
 *
 * Échap ferme, le fond aussi, et le focus part sur le premier champ à
 * l'ouverture. Le défilement de la page est bloqué tant qu'elle est
 * ouverte — sinon la liste défile derrière la modale, ce qui désoriente.
 */
const props = defineProps({
  open: { type: Boolean, default: false },
  title: { type: String, required: true },
  subtitle: { type: String, default: '' },
  size: { type: String, default: 'md' }, // sm | md | lg
})

const emit = defineEmits(['close'])

const panel = ref(null)

function onKeydown(event) {
  if (event.key === 'Escape' && props.open) emit('close')
}

watch(
  () => props.open,
  (isOpen) => {
    document.body.style.overflow = isOpen ? 'hidden' : ''
    if (isOpen) {
      // Le focus doit attendre que le panneau existe dans le DOM.
      requestAnimationFrame(() => {
        panel.value?.querySelector('input, select, textarea, button')?.focus()
      })
    }
  },
)

onMounted(() => document.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => {
  document.removeEventListener('keydown', onKeydown)
  document.body.style.overflow = ''
})
</script>

<template>
  <Teleport to="body">
    <div
      v-if="open"
      class="fixed inset-0 z-50 flex items-end justify-center p-0 sm:items-center sm:p-6"
      role="dialog"
      aria-modal="true">
      <div
        class="absolute inset-0 bg-navy-950/55 backdrop-blur-[2px]"
        @click="emit('close')"
        aria-hidden="true" />

      <div
        ref="panel"
        class="animate-in relative flex max-h-[92vh] w-full flex-col overflow-hidden rounded-t-2xl sm:rounded-2xl"
        :class="{ 'sm:max-w-md': size === 'sm', 'sm:max-w-2xl': size === 'md', 'sm:max-w-5xl': size === 'lg' }"
        :style="{ background: 'var(--surface-1)', boxShadow: '0 24px 60px rgb(13 22 56 / 0.28)' }">
        <header
          class="flex items-start justify-between gap-4 border-b px-5 py-4"
          :style="{ borderColor: 'var(--border-subtle)' }">
          <div>
            <h2 class="text-base font-bold text-[var(--text-primary)]">{{ title }}</h2>
            <p v-if="subtitle" class="mt-0.5 text-xs text-[var(--text-muted)]">{{ subtitle }}</p>
          </div>

          <button
            type="button"
            class="-mr-1 rounded-lg p-1.5 text-[var(--text-muted)] transition-colors hover:bg-[var(--surface-3)]"
            @click="emit('close')">
            <span class="sr-only">Fermer</span>
            <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
              <path
                d="m5 5 10 10M15 5 5 15"
                stroke="currentColor"
                stroke-width="1.8"
                stroke-linecap="round" />
            </svg>
          </button>
        </header>

        <div class="flex-1 overflow-y-auto px-5 py-4">
          <slot />
        </div>

        <footer
          v-if="$slots.footer"
          class="flex flex-wrap items-center justify-end gap-2 border-t px-5 py-3.5"
          :style="{ borderColor: 'var(--border-subtle)', background: 'var(--surface-2)' }">
          <slot name="footer" />
        </footer>
      </div>
    </div>
  </Teleport>
</template>
