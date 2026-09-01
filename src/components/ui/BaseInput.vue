<script setup>
defineProps({
  modelValue: { type: [String, Number], default: '' },
  type: { type: String, default: 'text' },
  placeholder: { type: String, default: '' },
  disabled: { type: Boolean, default: false },
  invalid: { type: Boolean, default: false },
  step: { type: String, default: null },
  min: { type: [String, Number], default: null },
})

defineEmits(['update:modelValue'])
</script>

<template>
  <input
    :type="type"
    :value="modelValue"
    :placeholder="placeholder"
    :disabled="disabled"
    :step="step"
    :min="min"
    :aria-invalid="invalid || undefined"
    class="h-11 w-full rounded-xl border bg-[var(--surface-1)] px-3.5 text-sm text-[var(--text-primary)] transition-colors placeholder:text-[var(--text-muted)] disabled:opacity-60"
    :style="{ borderColor: invalid ? 'var(--state-critical)' : 'var(--border-strong)' }"
    @input="$emit('update:modelValue', $event.target.value)" />
</template>
