<script setup>
defineProps({
  title: { type: String, required: true },
  hint: { type: String, default: '' },
  icon: { type: String, default: 'M4 8h16v12H4V8Zm0 0 2-4h12l2 4' },
})
</script>

<template>
  <div class="flex flex-col items-center justify-center gap-3 px-6 py-14 text-center">
    <svg
      class="size-9 text-[var(--text-muted)] opacity-60"
      viewBox="0 0 24 24"
      fill="none"
      aria-hidden="true">
      <path
        :d="icon"
        stroke="currentColor"
        stroke-width="1.5"
        stroke-linecap="round"
        stroke-linejoin="round" />
    </svg>

    <p class="text-sm font-semibold text-[var(--text-primary)]">{{ title }}</p>
    <p v-if="hint" class="max-w-sm text-xs text-[var(--text-muted)]">{{ hint }}</p>

    <slot />
  </div>
</template>
