<script setup>
/**
 * Chiffre clé.
 *
 * Pas de graphique ici : un nombre unique se lit mieux écrit en grand
 * qu'encodé dans une longueur. L'icône donne le contexte, la mention
 * secondaire précise ce que le nombre recouvre.
 */
defineProps({
  label: { type: String, required: true },
  value: { type: [String, Number], required: true },
  hint: { type: String, default: '' },
  icon: { type: String, default: '' },
  /**
   * 'neutral' | 'good' | 'critical' — le rouge est réservé à ce qui appelle
   * une action, le vert à ce qui est soldé. Ni l'un ni l'autre ne sert de
   * couleur de série.
   */
  tone: { type: String, default: 'neutral' },
})
</script>

<template>
  <div class="card flex items-start gap-3 p-4">
    <span
      class="grid size-10 shrink-0 place-items-center rounded-lg"
      :style="{
        background: tone === 'critical' ? 'var(--state-critical-soft)' : 'var(--surface-3)',
        color:
          tone === 'critical'
            ? 'var(--state-critical)'
            : tone === 'good'
              ? 'var(--state-good)'
              : 'var(--icon-accent)',
      }"
      aria-hidden="true">
      <svg v-if="icon" class="size-5" viewBox="0 0 24 24" fill="none">
        <path
          :d="icon"
          stroke="currentColor"
          stroke-width="1.7"
          stroke-linecap="round"
          stroke-linejoin="round" />
      </svg>
    </span>

    <div class="min-w-0 flex-1">
      <p class="truncate text-xs font-medium text-[var(--text-secondary)]">{{ label }}</p>
      <p
        class="mt-0.5 text-2xl font-extrabold tabular-nums leading-tight"
        :style="{
          color:
            tone === 'critical'
              ? 'var(--state-critical)'
              : tone === 'good'
                ? 'var(--state-good)'
                : 'var(--text-primary)',
        }">
        {{ value }}
      </p>
      <p v-if="hint" class="mt-0.5 truncate text-[11px] text-[var(--text-muted)]">{{ hint }}</p>
    </div>
  </div>
</template>
