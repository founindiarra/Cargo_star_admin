<script setup>
import { computed } from 'vue'

/**
 * Bouton unique de l'application.
 *
 * `primary` porte le bleu marine de structure, `accent` le rouge d'action
 * de la charte. Le rouge est rare par construction : c'est ce qui lui
 * garde sa force sur les actions qui comptent.
 */
const props = defineProps({
  variant: { type: String, default: 'primary' }, // primary | accent | outline | ghost | danger
  size: { type: String, default: 'md' }, // sm | md | lg
  type: { type: String, default: 'button' },
  disabled: { type: Boolean, default: false },
  loading: { type: Boolean, default: false },
  block: { type: Boolean, default: false },
})

const sizeClass = computed(
  () =>
    ({
      sm: 'h-9 px-3.5 text-xs gap-1.5',
      md: 'h-11 px-4.5 text-sm gap-2',
      lg: 'h-12 px-6 text-[15px] gap-2',
    })[props.size],
)

const variantClass = computed(
  () =>
    ({
      primary: 'bg-navy-800 text-white hover:bg-navy-900 focus-visible:outline-navy-800',
      accent: 'bg-brand-red-600 text-white hover:bg-brand-red-700',
      danger: 'bg-brand-red-600 text-white hover:bg-brand-red-700',
      outline: 'border bg-transparent hover:bg-[var(--surface-3)]',
      ghost: 'bg-transparent hover:bg-[var(--surface-3)]',
    })[props.variant],
)
</script>

<template>
  <button
    :type="type"
    :disabled="disabled || loading"
    :class="[
      'inline-flex items-center justify-center rounded-xl font-semibold transition-colors',
      'disabled:cursor-not-allowed disabled:opacity-50',
      sizeClass,
      variantClass,
      block ? 'w-full' : '',
      variant === 'outline' || variant === 'ghost' ? 'text-[var(--text-primary)]' : '',
    ]"
    :style="variant === 'outline' ? { borderColor: 'var(--border-strong)' } : null">
    <svg
      v-if="loading"
      class="size-4 animate-spin"
      viewBox="0 0 24 24"
      fill="none"
      aria-hidden="true">
      <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2.5" opacity="0.25" />
      <path
        d="M21 12a9 9 0 0 0-9-9"
        stroke="currentColor"
        stroke-width="2.5"
        stroke-linecap="round" />
    </svg>
    <slot />
  </button>
</template>
