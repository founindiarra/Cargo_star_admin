<script setup>
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * Photos du produit.
 *
 * Les images sont converties en `data:` URL et gardées en mémoire : cette
 * version du back-office ne dépose rien sur un serveur, et une URL locale
 * (`blob:`) ne survivrait pas au rechargement de la page.
 *
 * Le poids est plafonné parce qu'une photo de téléphone dépasse
 * facilement 4 Mo, et qu'une dizaine d'entre elles en mémoire suffisent à
 * faire ramer l'onglet.
 */
const props = defineProps({
  modelValue: { type: Array, default: () => [] },
  max: { type: Number, default: 6 },
  readonly: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue'])

const { t } = useI18n()

const MAX_BYTES = 4 * 1024 * 1024
const input = ref(null)
const error = ref('')

function readAsDataUrl(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(reader.result)
    reader.onerror = () => reject(reader.error)
    reader.readAsDataURL(file)
  })
}

async function onPick(event) {
  error.value = ''
  const files = Array.from(event.target.files ?? [])
  const room = props.max - props.modelValue.length

  if (room <= 0) {
    error.value = t('parcels.photoMax', { n: props.max })
    event.target.value = ''
    return
  }

  const added = []
  for (const file of files.slice(0, room)) {
    if (!file.type.startsWith('image/')) continue
    if (file.size > MAX_BYTES) {
      error.value = t('parcels.photoTooBig')
      continue
    }
    added.push(await readAsDataUrl(file))
  }

  if (added.length) emit('update:modelValue', [...props.modelValue, ...added])
  event.target.value = ''
}

function remove(index) {
  emit(
    'update:modelValue',
    props.modelValue.filter((_, position) => position !== index),
  )
}
</script>

<template>
  <div class="space-y-2">
    <div class="flex flex-wrap gap-2">
      <figure
        v-for="(photo, index) in modelValue"
        :key="index"
        class="relative size-20 overflow-hidden rounded-lg border"
        :style="{ borderColor: 'var(--border-subtle)' }">
        <img :src="photo" alt="" class="size-full object-cover" />

        <button
          v-if="!readonly"
          type="button"
          class="absolute right-1 top-1 grid size-5 place-items-center rounded-full text-white"
          :style="{ background: 'rgb(13 22 56 / 0.7)' }"
          :title="t('common.delete')"
          @click="remove(index)">
          <span class="sr-only">{{ t('common.delete') }}</span>
          <svg class="size-3" viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path d="m5 5 10 10M15 5 5 15" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" />
          </svg>
        </button>
      </figure>

      <button
        v-if="!readonly && modelValue.length < max"
        type="button"
        class="grid size-20 place-items-center rounded-lg border border-dashed text-[var(--text-muted)] transition-colors hover:bg-[var(--surface-3)]"
        :style="{ borderColor: 'var(--border-strong)' }"
        @click="input?.click()">
        <span class="sr-only">{{ t('parcels.addPhoto') }}</span>
        <svg class="size-6" viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <path
            d="M4 8h3l1.5-2h7L17 8h3v11H4V8Zm8 8.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Z"
            stroke="currentColor"
            stroke-width="1.5"
            stroke-linejoin="round" />
        </svg>
      </button>
    </div>

    <input
      ref="input"
      type="file"
      accept="image/*"
      multiple
      class="sr-only"
      @change="onPick" />

    <p v-if="error" class="text-[11px] font-medium text-brand-red-600">{{ error }}</p>
    <p v-else-if="!readonly" class="text-[11px] text-[var(--text-muted)]">
      {{ t('parcels.photoHint', { n: max }) }}
    </p>
    <p v-else-if="!modelValue.length" class="text-xs text-[var(--text-muted)]">
      {{ t('parcels.noPhoto') }}
    </p>
  </div>
</template>
