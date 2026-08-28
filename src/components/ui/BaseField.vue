<script setup>
/**
 * Enveloppe commune aux champs de formulaire : libellé, mention
 * « obligatoire », message d'erreur. Les champs eux-mêmes restent des
 * `input` et `select` natifs — accessibles gratuitement, et le clavier
 * mobile s'adapte tout seul.
 */
defineProps({
  label: { type: String, required: true },
  hint: { type: String, default: '' },
  error: { type: String, default: '' },
  required: { type: Boolean, default: false },
  id: { type: String, default: '' },
})
</script>

<template>
  <label class="block" :for="id || undefined">
    <span class="mb-1.5 flex items-baseline gap-2">
      <span class="text-xs font-semibold text-[var(--text-secondary)]">{{ label }}</span>
      <span v-if="required" class="text-[11px] text-brand-red-600">*</span>
      <span v-if="hint" class="text-[11px] text-[var(--text-muted)]">{{ hint }}</span>
    </span>

    <slot />

    <span v-if="error" class="mt-1 block text-[11px] font-medium text-brand-red-600">
      {{ error }}
    </span>
  </label>
</template>
