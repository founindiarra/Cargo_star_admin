<script setup>
import { onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import { parseScanned } from '@/lib/parcels'
import { useParcelsStore } from '@/stores/parcels'

/**
 * Scanner un colis et ouvrir sa fiche.
 *
 * Remplace la page « Scanner », qui était un écran à part alors que le geste
 * appartient à la liste des colis : on scanne POUR ouvrir un colis, et la
 * liste est l'endroit d'où l'on part.
 *
 * Deux chemins, dans cet ordre :
 *   • la caméra, via `BarcodeDetector` — natif sur Chrome et Edge Android,
 *     et sur Chrome de bureau. C'est le geste rapide au comptoir ;
 *   • la saisie de la référence, toujours disponible. Elle n'est pas un
 *     repli honteux : un carton dont l'étiquette est déchirée se retrouve
 *     encore par son numéro, lu à voix haute.
 *
 * Aucune bibliothèque n'est embarquée pour le décodage. Ajouter 200 Ko de
 * JavaScript pour un navigateur qui sait déjà lire un QR Code coûterait plus
 * cher que le champ de saisie qu'on garde de toute façon.
 */
const { t } = useI18n()
const router = useRouter()
const store = useParcelsStore()

const open = ref(false)
const manual = ref('')
const error = ref('')
const scanning = ref(false)
const video = ref(null)

const supported = typeof window !== 'undefined' && 'BarcodeDetector' in window

let stream = null
let boucle = null

onBeforeUnmount(stop)

async function start() {
  open.value = true
  manual.value = ''
  error.value = ''

  if (!supported) return

  try {
    // `facingMode: environment` vise la caméra arrière : sur un téléphone,
    // c'est celle qu'on pointe vers le carton.
    stream = await navigator.mediaDevices.getUserMedia({
      video: { facingMode: { ideal: 'environment' } },
      audio: false,
    })
  } catch {
    // Permission refusée, ou pas de caméra : la saisie manuelle reste.
    error.value = t('parcels.scanCameraDenied')
    return
  }

  scanning.value = true

  // Le `<video>` n'existe qu'une fois la modale rendue.
  requestAnimationFrame(async () => {
    if (!video.value || !stream) return

    video.value.srcObject = stream
    await video.value.play().catch(() => {})

    const detector = new window.BarcodeDetector({ formats: ['qr_code'] })

    boucle = setInterval(async () => {
      if (!video.value || video.value.readyState < 2) return

      try {
        const [code] = await detector.detect(video.value)
        if (code?.rawValue) resolve(code.rawValue)
      } catch {
        // Une image illisible n'est pas une erreur : on retente au tour
        // suivant plutôt que d'interrompre le scan.
      }
    }, 350)
  })
}

function stop() {
  clearInterval(boucle)
  boucle = null
  scanning.value = false

  // Sans cet arrêt explicite, la caméra reste allumée après la fermeture —
  // la diode du téléphone le montre, et la batterie le paie.
  for (const piste of stream?.getTracks() ?? []) piste.stop()
  stream = null
}

function close() {
  stop()
  open.value = false
}

/** Traduit ce qui a été lu — URL, ancien préfixe ou référence — en fiche. */
function resolve(raw) {
  const reference = parseScanned(raw)

  if (!reference) {
    error.value = t('parcels.scanUnreadable')
    return
  }

  const parcel = store.byReference(reference)

  if (!parcel) {
    // La référence est bien formée mais inconnue ici : on laisse la vue
    // dédiée relire depuis le serveur avant de conclure.
    close()
    router.push({ name: 'parcel-by-reference', params: { reference } })
    return
  }

  close()
  router.push({ name: 'parcel-detail', params: { id: parcel.id } })
}

function submitManual() {
  error.value = ''
  if (manual.value.trim()) resolve(manual.value)
}
</script>

<template>
  <BaseButton variant="outline" size="sm" @click="start">
    <svg class="mr-1.5 size-4" viewBox="0 0 24 24" fill="none" aria-hidden="true">
      <path
        d="M4 9V6a2 2 0 0 1 2-2h3M15 4h3a2 2 0 0 1 2 2v3M20 15v3a2 2 0 0 1-2 2h-3M9 20H6a2 2 0 0 1-2-2v-3M7 12h10"
        stroke="currentColor"
        stroke-width="1.7"
        stroke-linecap="round"
        stroke-linejoin="round" />
    </svg>
    {{ t('parcels.scan') }}
  </BaseButton>

  <BaseModal
    :open="open"
    :title="t('parcels.scan')"
    :subtitle="t('parcels.scanHint')"
    size="sm"
    @close="close">
    <div class="space-y-3">
      <!-- La caméra, quand le navigateur sait lire un QR Code -->
      <div
        v-if="supported"
        class="relative overflow-hidden rounded-xl border"
        :style="{ borderColor: 'var(--border-strong)', background: '#000' }">
        <video ref="video" class="block aspect-[4/3] w-full object-cover" muted playsinline />

        <!-- La mire : elle dit où viser, ce qu'un rectangle vide ne dit pas -->
        <div
          v-if="scanning"
          class="pointer-events-none absolute inset-0 grid place-items-center">
          <div class="size-40 rounded-xl border-2 border-white/80" />
        </div>
      </div>

      <p v-else class="text-xs text-[var(--text-muted)]">{{ t('parcels.scanNoCamera') }}</p>

      <p v-if="error" class="text-xs font-medium text-brand-red-600">{{ error }}</p>

      <!-- La saisie reste offerte : une étiquette déchirée se lit encore -->
      <form class="flex gap-2" @submit.prevent="submitManual">
        <BaseInput
          v-model="manual"
          class="flex-1"
          placeholder="CS-2026-8F3K2Q"
          autocomplete="off" />
        <BaseButton variant="accent" type="submit">{{ t('common.confirm') }}</BaseButton>
      </form>
    </div>

    <template #footer>
      <BaseButton variant="ghost" @click="close">{{ t('common.close') }}</BaseButton>
    </template>
  </BaseModal>
</template>
