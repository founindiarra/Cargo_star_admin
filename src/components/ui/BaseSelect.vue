<script setup>
defineProps({
  modelValue: { type: [String, Number], default: '' },
  options: { type: Array, required: true }, // [{ value, label }]
  placeholder: { type: String, default: '' },
  disabled: { type: Boolean, default: false },
  invalid: { type: Boolean, default: false },
})

defineEmits(['update:modelValue'])
</script>

<template>
  <div class="relative">
    <select
      :value="modelValue"
      :disabled="disabled"
      :aria-invalid="invalid || undefined"
      class="h-11 w-full appearance-none rounded-xl border bg-[var(--surface-1)] pl-3.5 pr-9 text-sm text-[var(--text-primary)] transition-colors disabled:opacity-60"
      :style="{ borderColor: invalid ? 'var(--state-critical)' : 'var(--border-strong)' }"
      @change="$emit('update:modelValue', $event.target.value)">
      <option v-if="placeholder" value="">{{ placeholder }}</option>
      <option v-for="option in options" :key="option.value" :value="option.value">
        {{ option.label }}
      </option>
    </select>

    <svg
      class="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-[var(--text-muted)]"
      viewBox="0 0 20 20"
      fill="none"
      aria-hidden="true">
      <path
        d="m6 8 4 4 4-4"
        stroke="currentColor"
        stroke-width="1.8"
        stroke-linecap="round"
        stroke-linejoin="round" />
    </svg>
  </div>
</template>
