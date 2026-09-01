<script setup>
import { onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'

import { uploadApi } from '@/lib/api'

/**
 * Photos du produit.
 *
 * Chaque image part sur le serveur dès qu'elle est choisie, et ce qui est
 * conservé dans la fiche du colis est son ADRESSE, pas l'image.
 *
 * Elles étaient auparavant encodées en `data:` URL dans le colis lui-même.
 * Le procédé tient tant qu'on regarde un colis à la fois, puis s'effondre :
 * base64 gonfle un fichier d'un tiers, trois photos de 2 Mo font 8 Mo de
 * texte dans la ligne du colis, et cette ligne est relue à CHAQUE affichage
 * de la liste — y compris quand personne ne regarde les photos. Une URL, elle,
 * se met en cache par le navigateur et ne voyage qu'une fois.
 *
 * L'envoi peut échouer : réseau coupé, fichier refusé, dossier plein. La
 * vignette montre alors l'échec au lieu de disparaître en silence — un agent
 * qui croit avoir joint une photo ne la rejoindra jamais.
 */
const props = defineProps({
  modelValue: { type: Array, default: () => [] },
  max: { type: Number, default: 6 },
  readonly: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue'])

const { t } = useI18n()

const MAX_BYTES = 8 * 1024 * 1024
const input = ref(null)
const error = ref('')

/**
 * Vignettes en cours d'envoi.
 *
 * Elles s'affichent depuis un aperçu local pendant que le fichier monte :
 * sans elles, choisir une photo ne produirait rien de visible jusqu'à la fin
 * de l'envoi, et l'agent la choisirait une seconde fois.
 */
const pending = ref([])

onBeforeUnmount(() => {
  for (const item of pending.value) URL.revokeObjectURL(item.preview)
})

/** Une photo enregistrée est un objet `{ url }` ; on tolère l'URL nue. */
function srcOf(photo) {
  return typeof photo === 'string' ? photo : (photo?.url ?? '')
}

async function onPick(event) {
  error.value = ''
  const files = Array.from(event.target.files ?? [])
  event.target.value = ''

  const place = props.max - props.modelValue.length - pending.value.length

  if (place <= 0) {
    error.value = t('parcels.photoMax', { n: props.max })
    return
  }

  const retenus = []
  for (const file of files.slice(0, place)) {
    if (!file.type.startsWith('image/')) continue

    if (file.size > MAX_BYTES) {
      error.value = t('parcels.photoTooBig')
      continue
    }

    retenus.push(file)
  }

  if (!retenus.length) return

  const lot = retenus.map((file) => ({
    id: `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
    preview: URL.createObjectURL(file),
    failed: false,
  }))
  pending.value = [...pending.value, ...lot]

  try {
    const envoyees = await uploadApi.photos(retenus)
    emit('update:modelValue', [...props.modelValue, ...envoyees])
    release(lot)
  } catch (cause) {
    error.value = cause?.message || t('parcels.photoFailed')
    // Les vignettes restent, marquées en échec : elles disent quelles photos
    // n'ont PAS été jointes, ce qu'un retrait silencieux cacherait.
    for (const item of lot) item.failed = true
  }
}

/** Retire des vignettes provisoires et libère leur aperçu. */
function release(lot) {
  const ids = new Set(lot.map((item) => item.id))
  for (const item of lot) URL.revokeObjectURL(item.preview)
  pending.value = pending.value.filter((item) => !ids.has(item.id))
}

function dismiss(id) {
  release(pending.value.filter((item) => item.id === id))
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
        :key="srcOf(photo) || index"
        class="relative size-20 overflow-hidden rounded-lg border"
        :style="{ borderColor: 'var(--border-subtle)' }">
        <img :src="srcOf(photo)" alt="" class="size-full object-cover" />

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

      <!-- Envois en cours, et envois manqués -->
      <figure
        v-for="item in pending"
        :key="item.id"
        class="relative size-20 overflow-hidden rounded-lg border"
        :style="{ borderColor: item.failed ? 'var(--state-critical)' : 'var(--border-subtle)' }">
        <img :src="item.preview" alt="" class="size-full object-cover opacity-40" />

        <span
          v-if="!item.failed"
          class="absolute inset-0 grid place-items-center text-[10px] font-bold uppercase tracking-wide text-[var(--text-secondary)]">
          {{ t('parcels.photoSending') }}
        </span>

        <button
          v-else
          type="button"
          class="absolute inset-0 grid place-items-center text-[10px] font-bold uppercase tracking-wide text-brand-red-600"
          :style="{ background: 'rgb(255 255 255 / 0.75)' }"
          :title="t('common.delete')"
          @click="dismiss(item.id)">
          {{ t('parcels.photoFailedShort') }}
        </button>
      </figure>

      <button
        v-if="!readonly && modelValue.length + pending.length < max"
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
