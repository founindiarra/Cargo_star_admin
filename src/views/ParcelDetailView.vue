<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRouter } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ModeBadge from '@/components/ui/ModeBadge.vue'
import ParcelTimeline from '@/components/ui/ParcelTimeline.vue'
import PaymentBadge from '@/components/ui/PaymentBadge.vue'
import PhotoField from '@/components/ui/PhotoField.vue'
import PricingBreakdown from '@/components/ui/PricingBreakdown.vue'
import QrCode from '@/components/ui/QrCode.vue'
import ShippingCard from '@/components/ui/ShippingCard.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { agencyById } from '@/data/agencies'
import { formatDate, formatMoney, formatNumber } from '@/lib/format'
import { PAYMENT_METHODS, qrPayload } from '@/lib/parcels'
import { STATUS_ICON, lifecycleFor, nextStatus, statusColorVar, statusProgress } from '@/lib/status'
import { canApplyStatus } from '@/lib/roles'
import { useAuthStore } from '@/stores/auth'
import { useParcelsStore } from '@/stores/parcels'
import { useShipmentsStore } from '@/stores/shipments'
import { useUiStore } from '@/stores/ui'

/**
 * Fiche d'un colis : tout ce qu'un agent peut avoir à faire dessus, sur un
 * seul écran. L'ordre suit celui du travail réel — d'abord faire avancer
 * le colis, ensuite encaisser, et seulement après consulter la fiche.
 */
const props = defineProps({ id: { type: String, required: true } })

const { t, locale } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const store = useParcelsStore()
const shipments = useShipmentsStore()
const ui = useUiStore()

const parcel = computed(() => store.byId(props.id))

const shipment = computed(() =>
  parcel.value?.shipmentId ? shipments.byId(parcel.value.shipmentId) : null,
)

/* ---------------------------------------------------------------- */
/*  Étapes du cycle                                                  */
/* ---------------------------------------------------------------- */

const steps = computed(() => {
  if (!parcel.value) return []

  return lifecycleFor(parcel.value.preparationSkipped).map((status) => ({
    status,
    done: parcel.value.events.some((event) => event.status === status),
    allowed: canApplyStatus(auth.role, status),
  }))
})

const upcoming = computed(() => {
  if (!parcel.value) return null
  const next = nextStatus(parcel.value.status)
  if (!next) return null
  return steps.value.find((step) => step.status === next && !step.done) ?? null
})

const progress = computed(() =>
  parcel.value ? statusProgress(parcel.value.status, parcel.value.preparationSkipped) : 0,
)

const pendingStep = ref(null)
const stepForm = reactive({ date: '', note: '' })

function openStep(step) {
  if (step.done || !step.allowed) return
  pendingStep.value = step.status
  stepForm.date = new Date().toISOString().slice(0, 10)
  stepForm.note = ''
}

function confirmStep() {
  const result = store.updateStatus(props.id, {
    status: pendingStep.value,
    date: stepForm.date,
    note: stepForm.note,
  })

  pendingStep.value = null

  if (result.ok) ui.notify(t('parcels.statusUpdated'))
  else ui.notify(t(`parcels.err.${result.reason}`), 'error')
}

/* ---------------------------------------------------------------- */
/*  Paiement                                                         */
/* ---------------------------------------------------------------- */

const paymentOpen = ref(false)
const paymentForm = reactive({ amount: '', method: 'cash', reference: '' })
const paymentError = ref('')

const methodOptions = computed(() =>
  PAYMENT_METHODS.map((method) => ({ value: method, label: t(`paymentMethod.${method}`) })),
)

function openPayment() {
  // Pré-remplir au solde couvre le cas courant — le client règle tout —
  // sans empêcher de saisir un acompte.
  paymentForm.amount = String(parcel.value.payment.balance)
  paymentForm.method = 'cash'
  paymentForm.reference = ''
  paymentError.value = ''
  paymentOpen.value = true
}

function submitPayment() {
  const amount = Number(paymentForm.amount)

  if (!Number.isFinite(amount) || amount <= 0) {
    paymentError.value = t('parcels.err.amount')
    return
  }

  const result = store.recordPayment(props.id, amount, paymentForm.method, paymentForm.reference)

  if (!result.ok) {
    paymentError.value = t(`parcels.err.${result.reason}`)
    return
  }

  paymentOpen.value = false
  ui.notify(t('parcels.paymentRecorded'))
}

/* ---------------------------------------------------------------- */
/*  Tarification                                                     */
/* ---------------------------------------------------------------- */

const pricingOpen = ref(false)
const pricingForm = reactive({ reason: '', discount: '', manual: '' })
const pricingError = ref('')

function openPricing() {
  pricingForm.reason = ''
  pricingForm.discount = String(parcel.value.pricing.discountPercent)
  pricingForm.manual = String(parcel.value.pricing.total)
  pricingError.value = ''
  pricingOpen.value = true
}

/** Le motif est obligatoire : un prix modifié sans raison est ingérable. */
function requireReason() {
  if (pricingForm.reason.trim().length < 3) {
    pricingError.value = t('parcels.err.reason')
    return false
  }
  return true
}

function submitDiscount() {
  if (!requireReason()) return

  const percent = Number(pricingForm.discount)
  if (!Number.isFinite(percent) || percent < 0 || percent > 100) {
    pricingError.value = t('parcels.err.discount')
    return
  }

  const result = store.setDiscount(props.id, percent, pricingForm.reason.trim())
  if (!result.ok) {
    pricingError.value = t(`parcels.err.${result.reason}`)
    return
  }

  pricingOpen.value = false
  ui.notify(t('parcels.pricingUpdated'))
}

function submitManual() {
  if (!requireReason()) return

  const total = Number(pricingForm.manual)
  if (!Number.isFinite(total) || total < 0) {
    pricingError.value = t('parcels.err.amount')
    return
  }

  const result = store.setManualTotal(props.id, total, pricingForm.reason.trim())
  if (!result.ok) {
    pricingError.value = t(`parcels.err.${result.reason}`)
    return
  }

  pricingOpen.value = false
  ui.notify(t('parcels.pricingUpdated'))
}

function restoreComputed() {
  const result = store.clearManualTotal(props.id)
  if (result.ok) {
    pricingOpen.value = false
    ui.notify(t('parcels.pricingUpdated'))
  }
}

/* ---------------------------------------------------------------- */
/*  Photos                                                           */
/* ---------------------------------------------------------------- */

const photos = ref([])

watch(
  parcel,
  (value) => {
    photos.value = value ? [...value.photos] : []
  },
  { immediate: true },
)

function savePhotos(list) {
  const added = list.slice(parcel.value.photos.length)
  photos.value = list

  if (added.length) {
    store.addPhotos(props.id, added)
    ui.notify(t('parcels.photosAdded', added.length))
    return
  }

  // Moins d'images qu'avant : c'est une suppression.
  const removedIndex = parcel.value.photos.findIndex((photo, index) => list[index] !== photo)
  if (removedIndex >= 0) store.removePhoto(props.id, removedIndex)
}

/* ---------------------------------------------------------------- */
/*  Étiquette                                                        */
/* ---------------------------------------------------------------- */

const labelOpen = ref(false)

/*
 * Volet maritime, remonté par `ShippingCard` au moment où il le charge.
 *
 * Un seul appel pour les deux usages : la carte l'affiche, la frise en
 * tire les deux dates d'arrivée. Le charger deux fois donnerait deux
 * requêtes et, le temps d'un instant, deux vérités.
 */
const shipping = ref(null)

/**
 * L'étiquette part à l'imprimante dans une fenêtre dédiée : imprimer la
 * page entière sortirait la barre latérale et les filtres avec le colis.
 */
function printLabel() {
  const node = document.getElementById('cs-label')
  if (!node) return

  const frame = document.createElement('iframe')
  frame.setAttribute('aria-hidden', 'true')
  frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0'
  document.body.appendChild(frame)

  const doc = frame.contentDocument
  doc.open()
  doc.write(
    `<!doctype html><html><head><meta charset="utf-8"><title>${parcel.value.reference}</title>` +
      '<style>' +
      '@page{size:100mm 70mm;margin:4mm}' +
      'body{margin:0;font:12px/1.4 system-ui,sans-serif;color:#000}' +
      '.wrap{display:flex;gap:10px;align-items:flex-start}' +
      '.ref{font:700 15px/1.2 ui-monospace,monospace;letter-spacing:.5px}' +
      '.row{margin-top:4px}.lbl{font-size:9px;text-transform:uppercase;letter-spacing:.06em;color:#555}' +
      '</style></head><body>' +
      node.innerHTML +
      '</body></html>',
  )
  doc.close()

  frame.contentWindow.focus()
  frame.contentWindow.print()

  // Retirer le cadre tout de suite couperait l'impression sur certains
  // navigateurs : on laisse passer un tour.
  setTimeout(() => frame.remove(), 1500)
}

/* ---------------------------------------------------------------- */
/*  Facture                                                          */
/* ---------------------------------------------------------------- */

const invoiceOpen = ref(false)

/**
 * La facture — le même document que celui de l'application Mobile.
 *
 * Elle sort par le mécanisme d'impression du navigateur, comme
 * l'étiquette : « Imprimer en PDF » dans le dialogue donne le fichier. Le
 * Dashboard n'embarque aucune bibliothèque PDF, et en ajouter une pour un
 * document que le navigateur sait déjà produire alourdirait le paquet sans
 * rien apporter.
 *
 * Format A4 ici, contre 100×70 mm pour l'étiquette : ce sont deux
 * documents différents, l'un se colle sur un carton, l'autre se remet au
 * client.
 */
function printInvoice() {
  const node = document.getElementById('cs-invoice')
  if (!node) return

  const frame = document.createElement('iframe')
  frame.setAttribute('aria-hidden', 'true')
  frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0'
  document.body.appendChild(frame)

  const doc = frame.contentDocument
  doc.open()
  doc.write(
    `<!doctype html><html><head><meta charset="utf-8"><title>${parcel.value.reference}</title>` +
      '<style>' +
      '@page{size:A4;margin:16mm}' +
      'body{margin:0;font:12px/1.5 system-ui,sans-serif;color:#111}' +
      'h1{font-size:18px;margin:0 0 2px}' +
      '.muted{color:#666;font-size:11px}' +
      'table{width:100%;border-collapse:collapse;margin-top:14px}' +
      'th,td{text-align:left;padding:6px 4px;border-bottom:1px solid #ddd;font-size:11px}' +
      'td.num,th.num{text-align:right;font-variant-numeric:tabular-nums}' +
      '.total{font-weight:700;font-size:14px}' +
      '</style></head><body>' +
      node.innerHTML +
      '</body></html>',
  )
  doc.close()

  frame.contentWindow.focus()
  frame.contentWindow.print()
  setTimeout(() => frame.remove(), 1500)
}
</script>

<template>
  <div v-if="!parcel">
    <EmptyState :title="t('parcels.notFound')" :hint="t('parcels.notFoundHint')">
      <BaseButton variant="outline" size="sm" @click="router.push({ name: 'parcels' })">
        {{ t('common.back') }}
      </BaseButton>
    </EmptyState>
  </div>

  <div v-else class="space-y-4">
    <!-- En-tête -->
    <div class="card p-4">
      <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
          <RouterLink
            :to="{ name: 'parcels' }"
            class="text-xs font-semibold text-[var(--text-muted)] hover:underline">
            ← {{ t('nav.parcels') }}
          </RouterLink>

          <h1 class="mt-1 font-mono text-xl font-extrabold tracking-tight text-[var(--text-primary)]">
            {{ parcel.reference }}
          </h1>

          <p class="mt-0.5 text-sm text-[var(--text-secondary)]">
            {{ parcel.recipient.name }}
            <span class="text-[var(--text-muted)]"> · {{ parcel.productName || parcel.description }}</span>
          </p>

          <div class="mt-2 flex flex-wrap items-center gap-2">
            <StatusBadge :status="parcel.status" size="sm" />
            <ModeBadge :mode="parcel.mode" />
            <PaymentBadge :status="parcel.payment.status" size="sm" />
            <RouterLink
              v-if="shipment"
              :to="{ name: 'shipment-detail', params: { id: shipment.id } }"
              class="font-mono text-[11px] font-semibold text-[var(--color-navy-800)] hover:underline">
              {{ shipment.blNumber }}
            </RouterLink>
          </div>
        </div>

        <div class="text-right">
          <p class="text-2xl font-extrabold tabular-nums text-[var(--text-primary)]">
            {{ formatMoney(parcel.pricing.total, locale) }}
          </p>
          <p
            v-if="parcel.payment.balance > 0"
            class="text-xs font-semibold tabular-nums"
            :style="{ color: 'var(--state-critical)' }">
            {{ t('parcels.balance') }} {{ formatMoney(parcel.payment.balance, locale) }}
          </p>
          <p v-else class="text-xs font-semibold" :style="{ color: 'var(--state-good)' }">
            {{ t('payment.paid') }}
          </p>
        </div>
      </div>

      <!-- Avancement -->
      <div class="mt-4">
        <div class="mb-1 flex items-baseline justify-between text-[11px] text-[var(--text-muted)]">
          <span>{{ t('status.progress') }}</span>
          <span class="tabular-nums">{{ Math.round(progress * 100) }} %</span>
        </div>
        <div class="h-1.5 overflow-hidden rounded-full" :style="{ background: 'var(--surface-3)' }">
          <div
            class="h-full rounded-full transition-[width] duration-300"
            :style="{ width: `${progress * 100}%`, background: statusColorVar(parcel.status) }" />
        </div>
      </div>
    </div>

    <div class="grid gap-4 xl:grid-cols-3">
      <div class="space-y-4 xl:col-span-2">
        <!-- Mise à jour du statut -->
        <section class="card p-4">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.updateStatus') }}</h2>

            <BaseButton
              v-if="upcoming"
              variant="accent"
              size="sm"
              :disabled="!upcoming.allowed"
              :title="upcoming.allowed ? '' : t('common.unauthorized')"
              @click="openStep(upcoming)">
              {{ t(`statusAction.${upcoming.status}`) }}
            </BaseButton>
          </div>

          <p v-if="!upcoming" class="mt-2 text-xs text-[var(--text-muted)]">
            {{ t('statusHint.collected') }}
          </p>

          <div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
            <button
              v-for="step in steps"
              :key="step.status"
              type="button"
              class="flex flex-col items-start gap-1.5 rounded-lg border p-2.5 text-left transition-colors disabled:cursor-not-allowed disabled:opacity-55"
              :style="{
                borderColor: step.done ? statusColorVar(step.status) : 'var(--border-subtle)',
                background: step.done ? 'var(--surface-2)' : 'transparent',
              }"
              :disabled="step.done || !step.allowed"
              :title="step.done ? t('parcels.err.alreadyDone') : step.allowed ? '' : t('common.unauthorized')"
              @click="openStep(step)">
              <span class="flex w-full items-center justify-between">
                <svg
                  class="size-4"
                  viewBox="0 0 24 24"
                  fill="none"
                  aria-hidden="true"
                  :style="{ color: step.done ? statusColorVar(step.status) : 'var(--text-muted)' }">
                  <path
                    :d="STATUS_ICON[step.status]"
                    stroke="currentColor"
                    stroke-width="1.7"
                    stroke-linecap="round"
                    stroke-linejoin="round" />
                </svg>

                <svg
                  v-if="step.done"
                  class="size-3.5"
                  viewBox="0 0 20 20"
                  fill="none"
                  aria-hidden="true"
                  :style="{ color: 'var(--state-good)' }">
                  <path d="m4 10 4 4 8-8" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" />
                </svg>
                <svg
                  v-else-if="!step.allowed"
                  class="size-3.5 text-[var(--text-muted)]"
                  viewBox="0 0 20 20"
                  fill="none"
                  aria-hidden="true">
                  <path
                    d="M6 9V6.5a4 4 0 1 1 8 0V9M5 9h10v7H5V9Z"
                    stroke="currentColor"
                    stroke-width="1.6"
                    stroke-linejoin="round" />
                </svg>
              </span>

              <span class="text-xs font-semibold text-[var(--text-primary)]">
                {{ t(`status.${step.status}`) }}
              </span>
            </button>
          </div>
        </section>

        <!-- Informations générales -->
        <section class="card p-4">
          <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.general') }}</h2>

          <dl class="mt-3 grid gap-x-6 gap-y-3 sm:grid-cols-2 lg:grid-cols-3">
            <div>
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('parcels.recipient') }}
              </dt>
              <dd class="text-sm font-medium text-[var(--text-primary)]">{{ parcel.recipient.name }}</dd>
            </div>
            <div>
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('parcels.phone') }}
              </dt>
              <dd class="font-mono text-sm text-[var(--text-primary)]">{{ parcel.recipient.phone }}</dd>
            </div>
            <div>
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('parcels.account') }}
              </dt>
              <dd class="font-mono text-sm text-[var(--text-primary)]">
                {{ parcel.recipient.accountId ?? t('parcels.noAccount') }}
              </dd>
            </div>
            <div>
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('parcels.sender') }}
              </dt>
              <dd class="text-sm text-[var(--text-primary)]">{{ parcel.senderName || '—' }}</dd>
            </div>
            <div>
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('parcels.quantity') }}
              </dt>
              <dd class="text-sm tabular-nums text-[var(--text-primary)]">
                {{ formatNumber(parcel.quantity, locale) }}
              </dd>
            </div>
            <div>
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('parcels.declaredCost') }}
              </dt>
              <dd class="text-sm tabular-nums text-[var(--text-primary)]">
                {{ formatMoney(parcel.declaredCost, locale) }}
              </dd>
            </div>
            <div>
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('agency.origin') }}
              </dt>
              <dd class="text-sm text-[var(--text-primary)]">
                {{ agencyById(parcel.originAgencyId)?.city }}
              </dd>
            </div>
            <div>
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('agency.destination') }}
              </dt>
              <dd class="text-sm text-[var(--text-primary)]">
                {{ agencyById(parcel.destinationAgencyId)?.city }}
              </dd>
            </div>
            <div>
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('parcels.createdAt') }}
              </dt>
              <dd class="text-sm text-[var(--text-primary)]">
                {{ formatDate(parcel.createdAt, locale) }}
                <span class="text-[var(--text-muted)]"> · {{ parcel.createdBy }}</span>
              </dd>
            </div>
            <div class="sm:col-span-2 lg:col-span-3">
              <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('parcels.description') }}
              </dt>
              <dd class="text-sm text-[var(--text-primary)]">{{ parcel.description }}</dd>
            </div>
          </dl>
        </section>

        <!-- Photos -->
        <section class="card p-4">
          <h2 class="mb-3 text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.photos') }}</h2>
          <PhotoField
            :model-value="photos"
            :readonly="!auth.allowed('parcel.edit')"
            @update:model-value="savePhotos" />
        </section>

        <!--
          Transport maritime : armateur, conteneur, les deux dates
          d'arrivée, et l'accès au suivi du navire. Il précède l'historique
          parce que c'est ce qu'on vient chercher quand un client appelle
          pour savoir où en est son bateau.
        -->
        <ShippingCard :parcel="parcel" @loaded="shipping = $event" />

        <!-- Historique -->
        <section class="card p-4">
          <h2 class="mb-3 text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.history') }}</h2>
          <ParcelTimeline :parcel="parcel" :shipping="shipping" />
        </section>
      </div>

      <!-- Colonne latérale -->
      <div class="space-y-4">
        <!-- Paiement -->
        <section class="card p-4">
          <div class="flex items-center justify-between gap-3">
            <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('payment.label') }}</h2>
            <PaymentBadge :status="parcel.payment.status" size="sm" />
          </div>

          <dl class="mt-3 space-y-1.5 text-sm">
            <div class="flex justify-between gap-4">
              <dt class="text-[var(--text-secondary)]">{{ t('parcels.due') }}</dt>
              <dd class="font-medium tabular-nums">{{ formatMoney(parcel.payment.total, locale) }}</dd>
            </div>
            <div class="flex justify-between gap-4">
              <dt class="text-[var(--text-secondary)]">{{ t('parcels.paid') }}</dt>
              <dd class="font-medium tabular-nums" :style="{ color: 'var(--state-good)' }">
                {{ formatMoney(parcel.payment.paidAmount, locale) }}
              </dd>
            </div>
            <div class="flex justify-between gap-4 border-t pt-1.5" :style="{ borderColor: 'var(--border-subtle)' }">
              <dt class="font-bold text-[var(--text-primary)]">{{ t('parcels.balance') }}</dt>
              <dd
                class="font-bold tabular-nums"
                :style="{ color: parcel.payment.balance > 0 ? 'var(--state-critical)' : 'var(--state-good)' }">
                {{ formatMoney(parcel.payment.balance, locale) }}
              </dd>
            </div>
          </dl>

          <BaseButton
            v-if="auth.allowed('payment.record')"
            class="mt-3"
            variant="primary"
            size="sm"
            block
            :disabled="parcel.payment.balance <= 0"
            :title="parcel.payment.balance <= 0 ? t('parcels.err.settled') : ''"
            @click="openPayment">
            {{ t('parcels.recordPayment') }}
          </BaseButton>

          <ul
            v-if="parcel.payment.entries.length"
            class="mt-3 space-y-2 border-t pt-3"
            :style="{ borderColor: 'var(--border-subtle)' }">
            <li
              v-for="entry in parcel.payment.entries"
              :key="entry.id"
              class="flex items-baseline justify-between gap-3 text-xs">
              <div class="min-w-0">
                <p class="font-medium text-[var(--text-primary)]">
                  {{ t(`paymentMethod.${entry.method}`) }}
                </p>
                <p class="text-[11px] text-[var(--text-muted)]">
                  {{ formatDate(entry.date, locale) }}
                  <span v-if="entry.agentName"> · {{ entry.agentName }}</span>
                </p>
              </div>
              <span class="shrink-0 font-semibold tabular-nums">
                {{ formatMoney(entry.amount, locale) }}
              </span>
            </li>
          </ul>
        </section>

        <!-- Détail du montant -->
        <section class="card p-4">
          <div class="mb-3 flex items-center justify-between gap-3">
            <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.pricing') }}</h2>

            <button
              v-if="auth.allowed('pricing.edit')"
              type="button"
              class="text-xs font-semibold text-[var(--color-navy-800)] hover:underline"
              @click="openPricing">
              {{ t('parcels.adjustPricing') }}
            </button>
          </div>

          <PricingBreakdown :pricing="parcel.pricing" />
        </section>

        <!-- Étiquette -->
        <section class="card p-4">
          <h2 class="mb-3 text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.label') }}</h2>

          <div class="flex flex-col items-center gap-3">
            <QrCode :value="qrPayload(parcel.reference)" :size="150" />
            <p class="text-center text-[11px] text-[var(--text-muted)]">{{ t('parcels.labelHint') }}</p>

            <BaseButton variant="outline" size="sm" block @click="labelOpen = true">
              {{ t('parcels.printLabel') }}
            </BaseButton>

            <!--
              La facture : ce que le client emporte. L'étiquette se colle
              sur le carton, la facture porte les montants.
            -->
            <BaseButton variant="outline" size="sm" block @click="invoiceOpen = true">
              {{ t('parcels.printInvoice') }}
            </BaseButton>
          </div>
        </section>
      </div>
    </div>

    <!-- Confirmation d'étape -->
    <BaseModal
      :open="Boolean(pendingStep)"
      :title="pendingStep ? t(`statusAction.${pendingStep}`) : ''"
      :subtitle="pendingStep ? t(`statusHint.${pendingStep}`) : ''"
      size="sm"
      @close="pendingStep = null">
      <div class="space-y-3">
        <BaseField :label="t('parcels.stepDate')" required>
          <BaseInput v-model="stepForm.date" type="date" />
        </BaseField>

        <BaseField :label="t('parcels.stepNote')" :hint="t('common.optional')">
          <BaseInput v-model="stepForm.note" />
        </BaseField>
      </div>

      <template #footer>
        <BaseButton variant="ghost" @click="pendingStep = null">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="accent" @click="confirmStep">{{ t('common.confirm') }}</BaseButton>
      </template>
    </BaseModal>

    <!-- Encaissement -->
    <BaseModal
      :open="paymentOpen"
      :title="t('parcels.recordPayment')"
      :subtitle="t('parcels.balanceIs', { amount: formatMoney(parcel.payment.balance, locale) })"
      size="sm"
      @close="paymentOpen = false">
      <div class="space-y-3">
        <BaseField :label="t('parcels.amountReceived')" required :error="paymentError">
          <BaseInput v-model="paymentForm.amount" type="number" step="0.01" min="0" :invalid="Boolean(paymentError)" />
        </BaseField>

        <BaseField :label="t('paymentMethod.label')" required>
          <BaseSelect v-model="paymentForm.method" :options="methodOptions" />
        </BaseField>

        <BaseField :label="t('parcels.paymentReference')" :hint="t('common.optional')">
          <BaseInput v-model="paymentForm.reference" placeholder="RC-1042" />
        </BaseField>
      </div>

      <template #footer>
        <BaseButton variant="ghost" @click="paymentOpen = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="accent" @click="submitPayment">{{ t('common.save') }}</BaseButton>
      </template>
    </BaseModal>

    <!-- Ajustement du prix -->
    <BaseModal
      :open="pricingOpen"
      :title="t('parcels.adjustPricing')"
      :subtitle="t('parcels.adjustHint')"
      size="sm"
      @close="pricingOpen = false">
      <div class="space-y-3">
        <BaseField :label="t('parcels.reason')" required :error="pricingError">
          <BaseInput v-model="pricingForm.reason" :placeholder="t('parcels.reasonPlaceholder')" />
        </BaseField>

        <div class="rounded-lg border p-3" :style="{ borderColor: 'var(--border-subtle)' }">
          <BaseField :label="t('parcels.discountPercent')">
            <BaseInput v-model="pricingForm.discount" type="number" step="0.5" min="0" />
          </BaseField>
          <BaseButton class="mt-2" variant="outline" size="sm" block @click="submitDiscount">
            {{ t('parcels.applyDiscount') }}
          </BaseButton>
        </div>

        <div class="rounded-lg border p-3" :style="{ borderColor: 'var(--border-subtle)' }">
          <BaseField :label="t('parcels.manualTotal')">
            <BaseInput v-model="pricingForm.manual" type="number" step="0.01" min="0" />
          </BaseField>
          <BaseButton class="mt-2" variant="outline" size="sm" block @click="submitManual">
            {{ t('parcels.applyManual') }}
          </BaseButton>
        </div>

        <BaseButton
          v-if="parcel.pricing.manualTotal !== null"
          variant="ghost"
          size="sm"
          block
          @click="restoreComputed">
          {{ t('parcels.clearManual') }}
        </BaseButton>
      </div>

      <template #footer>
        <BaseButton variant="ghost" @click="pricingOpen = false">{{ t('common.close') }}</BaseButton>
      </template>
    </BaseModal>

    <!-- Étiquette à imprimer -->
    <BaseModal
      :open="labelOpen"
      :title="t('parcels.printLabel')"
      :subtitle="t('parcels.labelHint')"
      size="sm"
      @close="labelOpen = false">
      <div
        id="cs-label"
        class="rounded-lg border bg-white p-4 text-black"
        :style="{ borderColor: 'var(--border-strong)' }">
        <div class="wrap flex items-start gap-3">
          <QrCode :value="qrPayload(parcel.reference)" :size="110" />

          <div class="min-w-0 flex-1">
            <p class="ref font-mono text-[15px] font-bold tracking-wide">{{ parcel.reference }}</p>

            <div class="row mt-1">
              <p class="lbl text-[9px] uppercase tracking-wide text-neutral-600">
                {{ t('parcels.recipient') }}
              </p>
              <p class="text-xs font-semibold">{{ parcel.recipient.name }}</p>
              <p class="font-mono text-[11px]">{{ parcel.recipient.phone }}</p>
            </div>

            <div class="row mt-1">
              <p class="lbl text-[9px] uppercase tracking-wide text-neutral-600">
                {{ t('agency.destination') }}
              </p>
              <p class="text-xs font-semibold">
                {{ agencyById(parcel.destinationAgencyId)?.city }} ·
                {{ parcel.recipient.city }}
              </p>
            </div>

            <div class="row mt-1">
              <p class="text-[11px]">
                {{ t(`mode.${parcel.mode}`) }} ·
                {{ formatNumber(parcel.pricing.measure, locale, 2) }}
                {{ parcel.pricing.unit === 'kg' ? 'kg' : 'CBM' }} ·
                {{ formatNumber(parcel.quantity, locale) }} × CTN
              </p>
            </div>
          </div>
        </div>
      </div>

      <template #footer>
        <BaseButton variant="ghost" @click="labelOpen = false">{{ t('common.close') }}</BaseButton>
        <BaseButton variant="accent" @click="printLabel">{{ t('parcels.print') }}</BaseButton>
      </template>
    </BaseModal>

    <!-- Facture à imprimer -->
    <BaseModal
      :open="invoiceOpen"
      :title="t('parcels.printInvoice')"
      :subtitle="t('parcels.invoiceHint')"
      size="lg"
      @close="invoiceOpen = false">
      <div id="cs-invoice" class="text-[var(--text-primary)]">
        <h1>CARGO STAR</h1>
        <p class="muted">{{ t('parcels.printInvoice') }} · {{ parcel.reference }}</p>
        <p class="muted">{{ formatDate(parcel.createdAt, locale) }}</p>

        <table>
          <tbody>
            <tr>
              <th>{{ t('parcels.recipient') }}</th>
              <td>{{ parcel.recipient.name }}<span v-if="parcel.recipient.phone"> · {{ parcel.recipient.phone }}</span></td>
            </tr>
            <tr>
              <th>{{ t('agency.origin') }} → {{ t('agency.destination') }}</th>
              <td>
                {{ agencyById(parcel.originAgencyId)?.city }} →
                {{ agencyById(parcel.destinationAgencyId)?.city }}
              </td>
            </tr>
            <tr>
              <th>{{ t('parcels.product') }}</th>
              <td>{{ parcel.productName || parcel.description }}</td>
            </tr>
            <tr>
              <th>{{ t('parcels.quantity') }}</th>
              <td class="num">{{ parcel.quantity }}</td>
            </tr>
            <tr v-if="shipping?.containerNumber">
              <th>{{ t('shipping.container') }}</th>
              <td>{{ shipping.containerNumber }}<span v-if="shipping.carrier"> · {{ shipping.carrier.name }}</span></td>
            </tr>
          </tbody>
        </table>

        <table>
          <thead>
            <tr>
              <th>{{ t('parcels.breakdown.base') }}</th>
              <th class="num">{{ t('parcels.total') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td>
                {{ formatNumber(parcel.pricing.measure, locale) }}
                {{ parcel.pricing.unit === 'kg' ? 'kg' : 'CBM' }}
                × {{ formatMoney(parcel.pricing.unitRate, locale) }}
              </td>
              <td class="num">{{ formatMoney(parcel.pricing.baseAmount, locale) }}</td>
            </tr>
            <tr v-if="parcel.pricing.handlingFee">
              <td>{{ t('parcels.breakdown.handling') }}</td>
              <td class="num">{{ formatMoney(parcel.pricing.handlingFee, locale) }}</td>
            </tr>
            <tr v-if="parcel.pricing.discountAmount">
              <td>{{ t('parcels.breakdown.discount') }} ({{ parcel.pricing.discountPercent }} %)</td>
              <td class="num">− {{ formatMoney(parcel.pricing.discountAmount, locale) }}</td>
            </tr>
            <tr>
              <td class="total">{{ t('parcels.breakdown.total') }}</td>
              <td class="num total">{{ formatMoney(parcel.pricing.total, locale) }}</td>
            </tr>
            <tr>
              <td>{{ t('parcels.paid') }}</td>
              <td class="num">{{ formatMoney(parcel.payment.paidAmount, locale) }}</td>
            </tr>
            <tr>
              <td class="total">{{ t('parcels.balance') }}</td>
              <td class="num total">{{ formatMoney(parcel.payment.balance, locale) }}</td>
            </tr>
          </tbody>
        </table>

        <p class="muted" style="margin-top: 14px">
          {{ t(`payment.${parcel.payment.status}`) }}
        </p>
      </div>

      <template #footer>
        <BaseButton variant="ghost" @click="invoiceOpen = false">{{ t('common.close') }}</BaseButton>
        <BaseButton variant="accent" @click="printInvoice">{{ t('parcels.print') }}</BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
