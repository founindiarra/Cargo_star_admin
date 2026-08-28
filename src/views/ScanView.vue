<script setup>
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRouter } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import PaymentBadge from '@/components/ui/PaymentBadge.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { formatDateTime } from '@/lib/format'
import { useParcelsStore } from '@/stores/parcels'
import { useUiStore } from '@/stores/ui'

/**
 * Scanner d'étiquettes.
 *
 * La caméra passe par `BarcodeDetector`, disponible nativement sur les
 * navigateurs à moteur Chromium. Ailleurs — Firefox, Safari — la saisie
 * manuelle prend le relais : c'est le même geste qu'au téléphone quand
 * l'étiquette est abîmée, et cet écran s'ouvre souvent sur un poste fixe
 * relié à une douchette, qui écrit dans le champ comme un clavier.
 */
const { t, locale } = useI18n()
const router = useRouter()
const store = useParcelsStore()
const ui = useUiStore()

const manual = ref('')
const notFound = ref('')

const supported = computed(() => typeof window !== 'undefined' && 'BarcodeDetector' in window)

/* ---------------------------------------------------------------- */
/*  Caméra                                                           */
/* ---------------------------------------------------------------- */

const video = ref(null)
const scanning = ref(false)
const cameraError = ref('')

let stream = null
let loop = null
let locked = false

async function startCamera() {
  cameraError.value = ''
  notFound.value = ''

  try {
    stream = await navigator.mediaDevices.getUserMedia({
      video: { facingMode: 'environment' },
    })
  } catch {
    // Refus, absence de caméra, contexte non sécurisé : dans les trois
    // cas l'utilisateur a besoin du même repli.
    cameraError.value = t('scan.cameraDenied')
    return
  }

  scanning.value = true
  await new Promise((ready) => requestAnimationFrame(ready))

  if (video.value) {
    video.value.srcObject = stream
    await video.value.play().catch(() => {})
  }

  const detector = new window.BarcodeDetector({ formats: ['qr_code'] })

  loop = window.setInterval(async () => {
    if (!video.value || locked) return

    try {
      const codes = await detector.detect(video.value)
      if (!codes.length) return

      // Verrou anti double-lecture : sans lui, la même étiquette est
      // détectée dix fois par seconde et la navigation part en boucle.
      locked = true
      openScanned(codes[0].rawValue)
    } catch {
      // Une image illisible n'est pas une erreur : on réessaie au tour
      // suivant plutôt que de couper le flux.
    }
  }, 220)
}

function stopCamera() {
  if (loop) window.clearInterval(loop)
  loop = null
  locked = false
  scanning.value = false

  stream?.getTracks().forEach((track) => track.stop())
  stream = null
}

onBeforeUnmount(stopCamera)

/* ---------------------------------------------------------------- */
/*  Résolution                                                       */
/* ---------------------------------------------------------------- */

function openScanned(raw) {
  const parcel = store.resolveScan(raw) ?? store.byReference(raw)

  if (!parcel) {
    notFound.value = raw
    locked = false
    ui.notify(t('scan.notFound'), 'error')
    return
  }

  stopCamera()
  router.push({ name: 'parcel-detail', params: { id: parcel.id }, query: { scanned: '1' } })
}

function submitManual() {
  const value = manual.value.trim()
  if (!value) return

  const parcel = store.trackReference(value)

  if (!parcel) {
    notFound.value = value
    ui.notify(t('scan.notFound'), 'error')
    return
  }

  router.push({ name: 'parcel-detail', params: { id: parcel.id } })
}

const history = computed(() => store.recentSearches)
</script>

<template>
  <div class="grid gap-4 lg:grid-cols-2">
    <!-- Caméra -->
    <section class="card p-4">
      <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('scan.title') }}</h2>
      <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('scan.subtitle') }}</p>

      <!-- Flux vidéo avec le cadre de visée -->
      <div
        v-if="scanning"
        class="relative mt-3 aspect-square w-full overflow-hidden rounded-xl"
        :style="{ background: 'var(--nav-bg-deep)' }">
        <video ref="video" class="size-full object-cover" playsinline muted />

        <div class="pointer-events-none absolute inset-0 grid place-items-center">
          <div class="relative size-2/3">
            <span
              v-for="corner in ['top-0 left-0 border-l-2 border-t-2', 'top-0 right-0 border-r-2 border-t-2', 'bottom-0 left-0 border-l-2 border-b-2', 'bottom-0 right-0 border-r-2 border-b-2']"
              :key="corner"
              class="absolute size-8 rounded-sm"
              :class="corner"
              style="border-color: #dc2626"
              aria-hidden="true" />
          </div>
        </div>
      </div>

      <div
        v-else
        class="mt-3 grid aspect-square w-full place-items-center rounded-xl border border-dashed p-6 text-center"
        :style="{ borderColor: 'var(--border-strong)', background: 'var(--surface-2)' }">
        <div class="space-y-2">
          <svg
            class="mx-auto size-10 text-[var(--text-muted)] opacity-60"
            viewBox="0 0 24 24"
            fill="none"
            aria-hidden="true">
            <path
              d="M4 9V6a2 2 0 0 1 2-2h3M15 4h3a2 2 0 0 1 2 2v3M20 15v3a2 2 0 0 1-2 2h-3M9 20H6a2 2 0 0 1-2-2v-3M7 12h10"
              stroke="currentColor"
              stroke-width="1.6"
              stroke-linecap="round"
              stroke-linejoin="round" />
          </svg>

          <p class="text-sm font-semibold text-[var(--text-primary)]">
            {{ supported ? t('scan.ready') : t('scan.unsupported') }}
          </p>
          <p class="mx-auto max-w-xs text-xs text-[var(--text-muted)]">
            {{ supported ? t('scan.readyHint') : t('scan.unsupportedHint') }}
          </p>
        </div>
      </div>

      <p v-if="cameraError" class="mt-2 text-xs font-medium" :style="{ color: 'var(--state-critical)' }">
        {{ cameraError }}
      </p>

      <div class="mt-3 flex gap-2">
        <BaseButton v-if="supported && !scanning" variant="accent" size="sm" block @click="startCamera">
          {{ t('scan.start') }}
        </BaseButton>
        <BaseButton v-if="scanning" variant="outline" size="sm" block @click="stopCamera">
          {{ t('scan.stop') }}
        </BaseButton>
      </div>
    </section>

    <!-- Saisie manuelle et historique -->
    <div class="space-y-4">
      <section class="card p-4">
        <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('scan.manual') }}</h2>
        <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('scan.manualHint') }}</p>

        <form class="mt-3 flex gap-2" @submit.prevent="submitManual">
          <input
            v-model="manual"
            type="search"
            placeholder="CS-2026-8F3K2Q"
            class="h-10 w-full rounded-lg border bg-[var(--surface-1)] px-3 font-mono text-sm uppercase text-[var(--text-primary)] placeholder:font-sans placeholder:normal-case placeholder:text-[var(--text-muted)]"
            :style="{ borderColor: 'var(--border-strong)' }" />
          <BaseButton variant="primary" size="md" type="submit">{{ t('common.search') }}</BaseButton>
        </form>

        <p
          v-if="notFound"
          class="mt-2 rounded-lg px-3 py-2 text-xs font-medium"
          :style="{ background: 'var(--state-critical-soft)', color: 'var(--state-critical)' }">
          {{ t('scan.notFoundFor', { reference: notFound }) }}
        </p>
      </section>

      <!-- Recherches récentes -->
      <section v-if="history.length" class="card overflow-hidden">
        <h2 class="px-4 pt-4 text-sm font-bold text-[var(--text-primary)]">{{ t('scan.recent') }}</h2>

        <ul class="mt-2">
          <li
            v-for="entry in history"
            :key="entry.query + entry.date"
            class="flex items-center justify-between gap-3 border-t px-4 py-2.5"
            :style="{ borderColor: 'var(--border-subtle)' }">
            <div class="min-w-0">
              <p class="font-mono text-xs font-bold text-[var(--text-primary)]">{{ entry.query }}</p>
              <p class="text-[11px] text-[var(--text-muted)]">
                {{ formatDateTime(entry.date, locale) }}
              </p>
            </div>

            <span
              class="shrink-0 rounded-full px-2 py-0.5 text-[11px] font-semibold"
              :style="{
                background: 'var(--surface-2)',
                color: entry.found ? 'var(--state-good)' : 'var(--state-critical)',
              }">
              {{ entry.found ? t('scan.found') : t('scan.missing') }}
            </span>
          </li>
        </ul>
      </section>

      <!-- Derniers colis, pour retrouver sans référence sous la main -->
      <section class="card overflow-hidden">
        <h2 class="px-4 pt-4 text-sm font-bold text-[var(--text-primary)]">{{ t('scan.lastParcels') }}</h2>

        <ul class="mt-2">
          <li
            v-for="parcel in store.recent"
            :key="parcel.id"
            class="border-t"
            :style="{ borderColor: 'var(--border-subtle)' }">
            <RouterLink
              :to="{ name: 'parcel-detail', params: { id: parcel.id } }"
              class="flex items-center justify-between gap-3 px-4 py-2.5 transition-colors hover:bg-[var(--surface-2)]">
              <div class="min-w-0">
                <p class="font-mono text-xs font-bold text-[var(--text-primary)]">
                  {{ parcel.reference }}
                </p>
                <p class="truncate text-[11px] text-[var(--text-muted)]">{{ parcel.recipient.name }}</p>
              </div>

              <div class="flex shrink-0 items-center gap-2">
                <StatusBadge :status="parcel.status" size="sm" />
                <PaymentBadge :status="parcel.payment.status" size="sm" />
              </div>
            </RouterLink>
          </li>
        </ul>
      </section>
    </div>
  </div>
</template>
