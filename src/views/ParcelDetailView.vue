<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRouter } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BrandMono from '@/components/ui/BrandMono.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ModeBadge from '@/components/ui/ModeBadge.vue'
import ParcelTimeline from '@/components/ui/ParcelTimeline.vue'
import PaymentBadge from '@/components/ui/PaymentBadge.vue'
import ParcelLabel from '@/components/ui/ParcelLabel.vue'
import PhotoField from '@/components/ui/PhotoField.vue'
import PricingBreakdown from '@/components/ui/PricingBreakdown.vue'
import QrCode from '@/components/ui/QrCode.vue'
import ShippingCard from '@/components/ui/ShippingCard.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { agencyById } from '@/data/agencies'
import { DESTINATION_CITIES, DESTINATION_COUNTRY, cityByName, needsTransfer } from '@/data/destinations'
import { formatDate, formatMoney, formatNumber, formatRate } from '@/lib/format'
import { PAYMENT_METHODS, qrPayload } from '@/lib/parcels'
import {
  LABEL_CSS,
  LABEL_FORMATS,
  labelSizeOf,
  readLabelFormat,
  writeLabelFormat,
} from '@/lib/label'
import { INVOICE_PAGE, labelPage, printFragment } from '@/lib/print'
import {
  MODES,
  STATUS_ICON,
  lifecycleFor,
  nextStatus,
  statusColorVar,
  statusProgress,
  unitForMode,
} from '@/lib/status'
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
const stepForm = reactive({ date: '', note: '', collectedBy: '' })

function openStep(step) {
  if (step.done || !step.allowed) return
  pendingStep.value = step.status
  stepForm.date = new Date().toISOString().slice(0, 10)
  stepForm.note = ''
  // Pré-rempli au destinataire : c'est lui qui vient dans la grande
  // majorité des cas, et l'agent corrige quand c'est un mandataire.
  stepForm.collectedBy = step.status === 'collected' ? (parcel.value?.recipient?.name ?? '') : ''
}

/**
 * Vrai quand l'étape en attente est le retrait.
 *
 * C'est la seule où l'on demande QUI emporte le colis : à ce moment-là,
 * quelqu'un est en face du guichet, et c'est le seul instant où la question
 * se pose utilement.
 */
const stepIsCollection = computed(() => pendingStep.value === 'collected')

const stepping = ref(false)

async function confirmStep() {
  // Au retrait, le nom de celui qui emporte le colis est exigé : sans lui,
  // la colonne « Retrait » de la liste ne répondrait pas à la question pour
  // laquelle elle existe.
  if (stepIsCollection.value && stepForm.collectedBy.trim().length < 2) {
    ui.notify(t('parcels.err.collectedBy'), 'error')
    return
  }

  stepping.value = true

  const result = await store.updateStatus(props.id, {
    status: pendingStep.value,
    date: stepForm.date,
    note: stepForm.note,
    collectedBy: stepIsCollection.value ? stepForm.collectedBy.trim() : '',
  })

  stepping.value = false

  if (!result.ok) {
    ui.notify(result.error?.message || t(`parcels.err.${result.reason}`), 'error')
    return
  }

  pendingStep.value = null
  ui.notify(t('parcels.statusUpdated'))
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

async function submitPayment() {
  const amount = Number(paymentForm.amount)

  if (!Number.isFinite(amount) || amount <= 0) {
    paymentError.value = t('parcels.err.amount')
    return
  }

  const result = await store.recordPayment(props.id, amount, paymentForm.method, paymentForm.reference)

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
const pricingForm = reactive({ reason: '', discount: '', manual: '', unitRate: '' })
const pricingError = ref('')

function openPricing() {
  pricingForm.reason = ''
  pricingForm.discount = String(parcel.value.pricing.discountPercent)
  pricingForm.manual = String(parcel.value.pricing.total)
  // Le tarif déjà négocié, s'il y en a un ; sinon vide, et le champ montre
  // le tarif du barème en repère.
  pricingForm.unitRate = parcel.value.pricing.unitRateOverride
    ? String(parcel.value.pricing.unitRateOverride)
    : ''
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

async function submitDiscount() {
  if (!requireReason()) return

  const percent = Number(pricingForm.discount)
  if (!Number.isFinite(percent) || percent < 0 || percent > 100) {
    pricingError.value = t('parcels.err.discount')
    return
  }

  const result = await store.setDiscount(props.id, percent, pricingForm.reason.trim())
  if (!result.ok) {
    pricingError.value = t(`parcels.err.${result.reason}`)
    return
  }

  pricingOpen.value = false
  ui.notify(t('parcels.pricingUpdated'))
}

/**
 * Fixe le prix au mètre cube — ou au kilo — pour ce colis.
 *
 * Distinct de la remise : il change le prix de l'UNITÉ, donc le montant
 * suit le volume. C'est ce qu'on annonce au comptoir à un client régulier —
 * « pour vous, 40 000 le cube » — et c'est le premier chiffre qu'il
 * vérifiera sur sa facture.
 *
 * Le champ vidé revient au barème : c'est la seule façon de retirer un
 * accord sans avoir à deviner le tarif d'origine.
 */
async function submitUnitRate() {
  if (!requireReason()) return

  const saisi = pricingForm.unitRate.trim()

  if (saisi !== '' && !(Number(saisi) > 0)) {
    pricingError.value = t('parcels.err.unitRate')
    return
  }

  const result = await store.setUnitRate(props.id, saisi === '' ? null : Number(saisi), pricingForm.reason.trim())

  if (!result.ok) {
    pricingError.value = result.error?.message || t(`parcels.err.${result.reason}`)
    return
  }

  pricingOpen.value = false
  ui.notify(t('parcels.pricingUpdated'))
}

async function submitManual() {
  if (!requireReason()) return

  const total = Number(pricingForm.manual)
  if (!Number.isFinite(total) || total < 0) {
    pricingError.value = t('parcels.err.amount')
    return
  }

  const result = await store.setManualTotal(props.id, total, pricingForm.reason.trim())
  if (!result.ok) {
    pricingError.value = t(`parcels.err.${result.reason}`)
    return
  }

  pricingOpen.value = false
  ui.notify(t('parcels.pricingUpdated'))
}

async function restoreComputed() {
  const result = await store.clearManualTotal(props.id)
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

/*
 * Volet maritime, remonté par `ShippingCard` au moment où il le charge.
 *
 * Un seul appel pour trois usages : la carte l'affiche, la frise en tire
 * les dates d'arrivée, l'étiquette et la facture y prennent le conteneur.
 * Le charger trois fois donnerait trois requêtes et, le temps d'un instant,
 * trois vérités.
 */
const shipping = ref(null)

const labelOpen = ref(false)

/**
 * Format d'étiquette, partagé avec la liste des colis.
 *
 * Le choix est gardé d'une session à l'autre : une agence a UNE imprimante,
 * et la resélectionner à chaque impression serait une corvée quotidienne
 * doublée d'une occasion de se tromper.
 */
const labelFormat = ref(readLabelFormat())
watch(labelFormat, writeLabelFormat)

const labelFormatOptions = computed(() =>
  LABEL_FORMATS.map((format) => ({
    value: format.id,
    label: t(`parcels.labelFormat.${format.id}`),
  })),
)

/* ---------------------------------------------------------------- */
/*  Modification de la fiche                                         */
/* ---------------------------------------------------------------- */

/**
 * Correction d'un colis déjà enregistré.
 *
 * Ce n'est pas un confort : une mesure se reprend à l'entrepôt quand le
 * carton est enfin sur la balance, un numéro de téléphone est mal noté au
 * comptoir, et le supplément pour Bouaké se fixe le plus souvent à
 * l'arrivée, quand le camion est connu. Sans cet écran, la seule issue
 * serait de créer un second colis — donc deux références pour un carton,
 * deux étiquettes et deux factures.
 *
 * Le formulaire n'envoie que ce qu'il porte, et l'API n'écrit que ce
 * qu'elle reçoit : rouvrir la fiche sans rien changer ne réécrit rien.
 */
const editOpen = ref(false)
const editing = ref(false)
const editErrors = reactive({})

const edit = reactive({
  productName: '',
  description: '',
  quantity: '1',
  declaredCost: '0',
  senderName: '',
  recipientName: '',
  recipientPhone: '',
  recipientEmail: '',
  mode: 'mer',
  measure: '',
  destinationCityId: DESTINATION_CITIES[0].id,
  transferFee: '',
  transferNote: '',
})

const editUnit = computed(() => unitForMode(edit.mode))
const editTransferable = computed(() => needsTransfer(edit.destinationCityId))
const modeOptions = computed(() => MODES.map((mode) => ({ value: mode, label: t(`mode.${mode}`) })))
const editCityOptions = computed(() =>
  DESTINATION_CITIES.map((city) => ({ value: city.id, label: city.name })),
)

function openEdit() {
  const colis = parcel.value
  Object.keys(editErrors).forEach((key) => delete editErrors[key])

  Object.assign(edit, {
    productName: colis.productName ?? '',
    description: colis.description ?? '',
    quantity: String(colis.quantity ?? 1),
    declaredCost: String(colis.declaredCost ?? 0),
    senderName: colis.senderName ?? '',
    recipientName: colis.recipient?.name ?? '',
    recipientPhone: colis.recipient?.phone ?? '',
    recipientEmail: colis.recipient?.email ?? '',
    mode: colis.mode,
    measure: String(colis.pricing?.measure ?? ''),
    // La ville enregistrée est un nom ; on retrouve son identifiant pour
    // repositionner le menu. Une ville inconnue — un colis d'avant cette
    // version — retombe sur Abidjan plutôt que sur une case vide.
    destinationCityId: cityByName(colis.destinationCity)?.id ?? DESTINATION_CITIES[0].id,
    transferFee: colis.transfer?.fee ? String(colis.transfer.fee) : '',
    transferNote: colis.transfer?.note ?? '',
  })

  editOpen.value = true
}

async function submitEdit() {
  Object.keys(editErrors).forEach((key) => delete editErrors[key])

  if (edit.description.trim().length < 3) editErrors.description = t('parcels.err.description')
  if (!(Number(edit.quantity) > 0)) editErrors.quantity = t('parcels.err.quantity')
  if (!(Number(edit.measure) > 0)) editErrors.measure = t('parcels.err.measure')
  if (edit.recipientName.trim().length < 2) editErrors.recipientName = t('common.required')

  if (Object.keys(editErrors).length) {
    ui.notify(t('parcels.err.incomplete'), 'error')
    return
  }

  editing.value = true

  const mesure = Number(edit.measure)
  const ville = DESTINATION_CITIES.find((city) => city.id === edit.destinationCityId)

  const result = await store.updateParcel(parcel.value.id, {
    productName: edit.productName.trim(),
    description: edit.description.trim(),
    quantity: Number(edit.quantity),
    declaredCost: Number(edit.declaredCost) || 0,
    senderName: edit.senderName.trim(),
    recipient: {
      ...parcel.value.recipient,
      name: edit.recipientName.trim(),
      phone: edit.recipientPhone.trim(),
      email: edit.recipientEmail.trim() || null,
      city: ville?.name ?? '',
      country: DESTINATION_COUNTRY,
    },
    mode: edit.mode,
    cbm: editUnit.value === 'cbm' ? mesure : null,
    weightKg: editUnit.value === 'kg' ? mesure : null,
    destinationCity: ville?.name ?? '',
    transferFee: editTransferable.value ? Number(edit.transferFee) || 0 : 0,
    transferNote: editTransferable.value ? edit.transferNote.trim() : '',
  })

  editing.value = false

  if (!result.ok) {
    ui.notify(result.error?.message || t(`parcels.err.${result.reason}`), 'error')
    return
  }

  editOpen.value = false
  ui.notify(t('parcels.updated'))
}

/**
 * L'étiquette part à l'imprimante dans un cadre dédié : imprimer la page
 * entière sortirait la barre latérale et les filtres avec le colis.
 */
function printLabel() {
  const { w, h } = labelSizeOf(labelFormat.value)

  printFragment({
    elementId: 'cs-label',
    title: parcel.value.reference,
    // La page prend EXACTEMENT la taille de l'étiquette. Sans cela, le
    // navigateur retombe sur le papier par défaut de l'imprimante — A4 le
    // plus souvent — et pose la vignette au milieu de la feuille.
    page: labelPage(w, h),
    css: 'body{margin:0;background:#fff}' + LABEL_CSS,
  })
}

/* ---------------------------------------------------------------- */
/*  Facture                                                          */
/* ---------------------------------------------------------------- */

const invoiceOpen = ref(false)

/**
 * Feuille de style de la facture.
 *
 * Écrite UNE fois et servie DEUX fois : à l'aperçu dans la fenêtre modale,
 * et à l'impression, où elle est réinjectée telle quelle dans le cadre
 * isolé. Deux copies auraient divergé au premier ajustement, et l'agent
 * aurait remis au client autre chose que ce qu'il avait validé.
 *
 * En points typographiques, et non en millimètres comme l'étiquette : c'est
 * un document qui se lit à bout de bras, pas de l'autre bout d'un quai, et
 * le point est l'unité dans laquelle les tailles de texte se pensent.
 */
const INVOICE_CSS = `
  .cs-inv { color: #111; font-family: Arial, Helvetica, sans-serif; font-size: 10pt; }
  .cs-inv-head {
    display: flex; align-items: flex-start; justify-content: space-between;
    gap: 16pt; padding-bottom: 10pt; border-bottom: 1.5pt solid #111;
  }
  /* pre-line respecte le retour à la ligne de la mention d'en-tête : sans
     lui, les deux lignes se colleraient en une seule. */
  .cs-inv-issuer {
    margin: 6pt 0 0; font-size: 8.5pt; color: #444;
    max-width: 62mm; white-space: pre-line; line-height: 1.35;
  }
  .cs-inv-meta { text-align: right; }
  .cs-inv-parties { display: flex; gap: 24pt; margin-top: 14pt; }
  .cs-inv-parties > div { flex: 1; }
  .cs-inv-paid { margin-top: 14pt; }
  .cs-inv-foot { margin-top: 20pt; padding-top: 10pt; border-top: 0.5pt solid #ccc; }

  /*
   * Les paragraphes ORDINAIRES des quatre blocs.
   *
   * \`:not([class])\` n'est pas une coquetterie : sans lui, un sélecteur
   * descendant comme \`.cs-inv-meta p\` (spécificité 0,1,1) l'emporte sur
   * \`.cs-inv-title\` (0,1,0) et écrase la taille du titre, quel que soit
   * l'ordre des règles. C'est ce qui rapetissait « FACTURE » à la taille
   * d'une ligne de coordonnées.
   *
   * Chaque paragraphe qui porte une classe garde donc la sienne, et
   * personne n'a besoin de \`!important\` pour se défendre.
   */
  .cs-inv-meta p:not([class]) { margin: 0; font-size: 9pt; color: #444; }
  .cs-inv-parties p:not([class]) { margin: 0 0 2pt; font-size: 9.5pt; }
  .cs-inv-paid p:not([class]) { margin: 0 0 2pt; font-size: 9pt; }
  .cs-inv-foot p:not([class]) { margin: 0 0 4pt; font-size: 8.5pt; color: #555; line-height: 1.4; }

  .cs-inv-title {
    margin: 0; font-size: 17pt; font-weight: 900; letter-spacing: 2pt;
    text-transform: uppercase; line-height: 1.1;
  }
  .cs-inv-no {
    margin: 2pt 0; font-family: "Courier New", monospace;
    font-size: 12pt; font-weight: 700;
  }
  .cs-inv-lbl {
    margin: 0 0 4pt; font-size: 7.5pt; font-weight: 700; letter-spacing: 0.8pt;
    text-transform: uppercase; color: #666;
  }
  .cs-inv-strong { margin: 0 0 2pt; font-size: 11pt; font-weight: 700; }

  .cs-inv-table { width: 100%; border-collapse: collapse; margin-top: 16pt; }
  .cs-inv-table th {
    font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.6pt;
    color: #444; text-align: left; padding: 5pt 4pt;
    border-bottom: 1pt solid #111;
  }
  .cs-inv-table td { padding: 7pt 4pt; border-bottom: 0.5pt solid #ddd; font-size: 9.5pt; }
  .cs-inv-table .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
  .cs-inv-desc { display: block; color: #666; font-size: 8.5pt; margin-top: 2pt; }
  .cs-inv-table tfoot td { border-bottom: none; padding: 5pt 4pt; font-size: 10pt; }
  .cs-inv-table tfoot tr:first-child td { border-top: 1.5pt solid #111; }
  /* Qualifié par \`tfoot\` pour passer devant la règle ci-dessus, qui est
     plus spécifique que \`.cs-inv-total td\` seul. */
  .cs-inv-table tfoot tr.cs-inv-total td { font-weight: 700; font-size: 12pt; }

  .cs-inv-status {
    margin: 0 0 4pt; font-size: 10pt; font-weight: 700; color: #111;
    text-transform: uppercase; letter-spacing: 0.6pt;
  }
  .cs-inv-fine { margin: 0; color: #888; font-size: 7.5pt; }
`


/*
 * La feuille, posée dans la page pour l'aperçu.
 *
 * Celle de l'étiquette vit dans `ParcelLabel`, qui la pose lui-même : ce
 * composant sert aussi depuis la liste des colis, et il doit être autonome.
 */
onMounted(() => {
  if (document.getElementById('cs-invoice-style')) return

  const style = document.createElement('style')
  style.id = 'cs-invoice-style'
  style.textContent = INVOICE_CSS
  document.head.append(style)
})

/**
 * La facture — ce que le client emporte.
 *
 * Elle sort par le mécanisme d'impression du navigateur, comme l'étiquette :
 * « Imprimer en PDF » dans le dialogue donne le fichier. Le Dashboard
 * n'embarque aucune bibliothèque PDF, et en ajouter une pour un document que
 * le navigateur sait déjà produire alourdirait le paquet sans rien apporter.
 *
 * A4 ici, demi-A5 pour l'étiquette : ce sont deux documents différents,
 * l'un se colle sur un carton, l'autre se remet au client.
 */
function printInvoice() {
  printFragment({
    elementId: 'cs-invoice',
    title: parcel.value.reference,
    page: INVOICE_PAGE,
    css: 'body{margin:0;background:#fff}' + INVOICE_CSS,
  })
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

        <!--
          Correction de la fiche.

          Placée après les documents, et non au-dessus : on vient sur cette
          page pour lire un colis et l'imprimer bien plus souvent que pour le
          corriger. Le bouton reste à portée, mais ne s'interpose pas devant
          ce qu'on cherche.
        -->
        <section v-if="auth.allowed('parcel.edit')" class="card p-4">
          <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.edit') }}</h2>
          <p class="mt-1 text-xs text-[var(--text-muted)]">{{ t('parcels.editHint') }}</p>

          <BaseButton class="mt-3" variant="outline" size="sm" block @click="openEdit">
            {{ t('parcels.editOpen') }}
          </BaseButton>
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

        <!--
          Au retrait, on note QUI emporte le colis.

          Pré-rempli au destinataire, parce que c'est lui qui vient dans la
          grande majorité des cas — mais modifiable, parce qu'un mandataire
          se présente aussi, et que c'est précisément ce cas-là qu'on aura
          besoin de retrouver.
        -->
        <BaseField
          v-if="stepIsCollection"
          :label="t('parcels.collectedBy')"
          :hint="t('parcels.collectedByHint')"
          required>
          <BaseInput v-model="stepForm.collectedBy" />
        </BaseField>

        <BaseField :label="t('parcels.stepNote')" :hint="t('common.optional')">
          <BaseInput v-model="stepForm.note" />
        </BaseField>
      </div>

      <template #footer>
        <BaseButton variant="ghost" @click="pendingStep = null">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="accent" :loading="stepping" @click="confirmStep">
          {{ t('common.confirm') }}
        </BaseButton>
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

        <!--
          Le tarif négocié en premier : c'est le levier le plus courant et
          le plus lisible pour le client. La remise et le prix imposé
          viennent après, pour les cas particuliers.
        -->
        <div class="rounded-lg border p-3" :style="{ borderColor: 'var(--border-subtle)' }">
          <BaseField
            :label="
              parcel.pricing.unit === 'kg' ? t('parcels.unitRateKg') : t('parcels.unitRateCbm')
            "
            :hint="
              t('parcels.unitRateHint', {
                rate: formatRate(
                  parcel.pricing.baseRate ?? parcel.pricing.unitRate,
                  locale,
                  parcel.pricing.currency,
                ),
              })
            ">
            <BaseInput
              v-model="pricingForm.unitRate"
              type="number"
              step="100"
              min="0"
              :placeholder="t('parcels.unitRatePlaceholder')" />
          </BaseField>
          <BaseButton class="mt-2" variant="outline" size="sm" block @click="submitUnitRate">
            {{ t('parcels.applyUnitRate') }}
          </BaseButton>
        </div>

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

    <!-- Correction de la fiche -->
    <BaseModal
      :open="editOpen"
      :title="t('parcels.edit')"
      :subtitle="parcel.reference"
      size="lg"
      @close="editOpen = false">
      <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="submitEdit">
        <BaseField :label="t('parcels.product')" :hint="t('common.optional')">
          <BaseInput v-model="edit.productName" />
        </BaseField>

        <BaseField :label="t('parcels.sender')" :hint="t('common.optional')">
          <BaseInput v-model="edit.senderName" />
        </BaseField>

        <BaseField
          :label="t('parcels.description')"
          required
          :error="editErrors.description"
          class="sm:col-span-2">
          <textarea
            v-model="edit.description"
            rows="2"
            class="w-full rounded-xl border bg-[var(--surface-1)] p-3 text-sm text-[var(--text-primary)]"
            :style="{
              borderColor: editErrors.description ? 'var(--state-critical)' : 'var(--border-strong)',
            }" />
        </BaseField>

        <BaseField :label="t('parcels.quantity')" required :error="editErrors.quantity">
          <BaseInput
            v-model="edit.quantity"
            type="number"
            min="1"
            :invalid="Boolean(editErrors.quantity)" />
        </BaseField>

        <BaseField :label="t('parcels.declaredCost')">
          <BaseInput v-model="edit.declaredCost" type="number" min="0" step="100" />
        </BaseField>

        <BaseField :label="t('mode.label')" required>
          <BaseSelect v-model="edit.mode" :options="modeOptions" />
        </BaseField>

        <!-- Reprendre la mesure retarife le colis : c'est le but, et c'est
             dit sous le champ pour que ce ne soit pas une surprise. -->
        <BaseField
          :label="editUnit === 'kg' ? t('parcels.weight') : t('parcels.volume')"
          :hint="t('parcels.repriceHint')"
          required
          :error="editErrors.measure">
          <BaseInput
            v-model="edit.measure"
            type="number"
            min="0"
            step="0.001"
            :invalid="Boolean(editErrors.measure)" />
        </BaseField>

        <BaseField :label="t('parcels.recipientName')" required :error="editErrors.recipientName">
          <BaseInput v-model="edit.recipientName" :invalid="Boolean(editErrors.recipientName)" />
        </BaseField>

        <BaseField :label="t('parcels.phone')">
          <BaseInput v-model="edit.recipientPhone" type="tel" />
        </BaseField>

        <BaseField :label="t('parcels.email')" :hint="t('common.optional')">
          <BaseInput v-model="edit.recipientEmail" type="email" />
        </BaseField>

        <BaseField :label="t('parcels.city')">
          <BaseSelect v-model="edit.destinationCityId" :options="editCityOptions" />
        </BaseField>

        <template v-if="editTransferable">
          <BaseField :label="t('parcels.transferFee')" :hint="t('parcels.transferLater')">
            <BaseInput v-model="edit.transferFee" type="number" min="0" step="500" />
          </BaseField>

          <BaseField :label="t('parcels.transferNote')" :hint="t('common.optional')">
            <BaseInput v-model="edit.transferNote" />
          </BaseField>
        </template>
      </form>

      <template #footer>
        <BaseButton variant="ghost" @click="editOpen = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="accent" :loading="editing" @click="submitEdit">
          {{ t('common.save') }}
        </BaseButton>
      </template>
    </BaseModal>

    <!-- Étiquette à imprimer -->
    <BaseModal
      :open="labelOpen"
      :title="t('parcels.printLabel')"
      :subtitle="t('parcels.labelHint')"
      size="lg"
      @close="labelOpen = false">
      <!-- L'étiquette elle-même vit dans son composant : elle sert aussi
           depuis la liste des colis, après un empotage. -->
      <ParcelLabel :parcel="parcel" :format="labelFormat" :shipping="shipping" class="mt-3" />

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
      <!--
        Facture.

        Elle est remise au client et peut lui servir de justificatif : elle
        porte donc ce qu'un justificatif doit porter — un émetteur
        identifiable, un numéro, une date, le détail du calcul, et ce qui
        reste dû. Le reste — statut du cycle, photos, journal — appartient à
        la fiche, pas au document qu'on emporte.
      -->
      <div id="cs-invoice">
        <div class="cs-inv">
          <header class="cs-inv-head">
            <div>
              <BrandMono width="46mm" />
              <p class="cs-inv-issuer">{{ t('invoice.issuerLine') }}</p>
            </div>

            <div class="cs-inv-meta">
              <p class="cs-inv-title">{{ t('invoice.title') }}</p>
              <p class="cs-inv-no">{{ parcel.reference }}</p>
              <p>{{ formatDate(parcel.createdAt, locale) }}</p>
            </div>
          </header>

          <section class="cs-inv-parties">
            <div>
              <p class="cs-inv-lbl">{{ t('invoice.billedTo') }}</p>
              <p class="cs-inv-strong">{{ parcel.recipient.name }}</p>
              <p v-if="parcel.recipient.phone">{{ parcel.recipient.phone }}</p>
              <p v-if="parcel.recipient.email">{{ parcel.recipient.email }}</p>
              <p>
                {{ parcel.destinationCity || parcel.recipient.city
                }}<span v-if="parcel.recipient.country">, {{ parcel.recipient.country }}</span>
              </p>
            </div>

            <div>
              <p class="cs-inv-lbl">{{ t('invoice.shipment') }}</p>
              <p>
                {{ agencyById(parcel.originAgencyId)?.city }} →
                {{ parcel.destinationCity || agencyById(parcel.destinationAgencyId)?.city }}
              </p>
              <p>{{ t(`mode.${parcel.mode}`) }}</p>
              <p v-if="shipping?.containerNumber">
                {{ t('shipping.container') }} {{ shipping.containerNumber }}
              </p>
              <p v-if="parcel.senderName">{{ t('parcels.sender') }} : {{ parcel.senderName }}</p>
            </div>
          </section>

          <table class="cs-inv-table">
            <thead>
              <tr>
                <th>{{ t('invoice.designation') }}</th>
                <th class="num">{{ t('invoice.qty') }}</th>
                <th class="num">{{ t('invoice.unitPrice') }}</th>
                <th class="num">{{ t('invoice.amount') }}</th>
              </tr>
            </thead>

            <tbody>
              <tr>
                <td>
                  <b>{{ parcel.productName || t('parcels.goods') }}</b>
                  <span class="cs-inv-desc">{{ parcel.description }}</span>
                </td>
                <td class="num">
                  {{ formatNumber(parcel.pricing.measure, locale, 3) }}
                  {{ parcel.pricing.unit === 'kg' ? 'kg' : 'm³' }}
                </td>
                <td class="num">
                  {{ formatRate(parcel.pricing.unitRate, locale, parcel.pricing.currency) }}
                </td>
                <td class="num">
                  {{ formatMoney(parcel.pricing.baseAmount, locale, parcel.pricing.currency) }}
                </td>
              </tr>

              <tr v-if="parcel.pricing.handlingFee">
                <td colspan="3">{{ t('parcels.breakdown.handling') }}</td>
                <td class="num">
                  {{ formatMoney(parcel.pricing.handlingFee, locale, parcel.pricing.currency) }}
                </td>
              </tr>

              <tr v-if="parcel.pricing.discountAmount">
                <td colspan="3">
                  {{ t('parcels.breakdown.discount') }} ({{ parcel.pricing.discountPercent }} %)
                  <span v-if="parcel.pricing.discountReason" class="cs-inv-desc">
                    {{ parcel.pricing.discountReason }}
                  </span>
                </td>
                <td class="num">
                  − {{ formatMoney(parcel.pricing.discountAmount, locale, parcel.pricing.currency) }}
                </td>
              </tr>

              <!-- Le transfert routier a sa propre ligne : le client doit
                   voir ce qu'il paie pour Bouaké, séparément du maritime. -->
              <tr v-if="parcel.pricing.transferFee">
                <td colspan="3">
                  {{ t('parcels.breakdown.transfer', { city: parcel.destinationCity || '—' }) }}
                  <span v-if="parcel.transfer?.note" class="cs-inv-desc">
                    {{ parcel.transfer.note }}
                  </span>
                </td>
                <td class="num">
                  {{ formatMoney(parcel.pricing.transferFee, locale, parcel.pricing.currency) }}
                </td>
              </tr>
            </tbody>

            <tfoot>
              <tr class="cs-inv-total">
                <td colspan="3">{{ t('parcels.breakdown.total') }}</td>
                <td class="num">
                  {{ formatMoney(parcel.pricing.total, locale, parcel.pricing.currency) }}
                </td>
              </tr>
              <tr>
                <td colspan="3">{{ t('parcels.paid') }}</td>
                <td class="num">
                  {{ formatMoney(parcel.payment.paidAmount, locale, parcel.pricing.currency) }}
                </td>
              </tr>
              <tr class="cs-inv-total">
                <td colspan="3">{{ t('parcels.balance') }}</td>
                <td class="num">
                  {{ formatMoney(parcel.payment.balance, locale, parcel.pricing.currency) }}
                </td>
              </tr>
            </tfoot>
          </table>

          <!-- Les règlements déjà encaissés : c'est ce qui évite qu'un
               client règle deux fois la même avance. -->
          <section v-if="parcel.payment.entries.length" class="cs-inv-paid">
            <p class="cs-inv-lbl">{{ t('invoice.payments') }}</p>
            <p v-for="entry in parcel.payment.entries" :key="entry.id">
              {{ formatDate(entry.date, locale) }} ·
              {{ t(`paymentMethod.${entry.method}`) }} ·
              {{ formatMoney(entry.amount, locale, parcel.pricing.currency) }}
              <span v-if="entry.reference">· {{ entry.reference }}</span>
            </p>
          </section>

          <footer class="cs-inv-foot">
            <p class="cs-inv-status">{{ t(`payment.${parcel.payment.status}`) }}</p>
            <p>{{ t('invoice.terms') }}</p>
            <p class="cs-inv-fine">
              {{ t('invoice.reference', { n: parcel.pricing.tariffRevision }) }}
            </p>
          </footer>
        </div>
      </div>

      <template #footer>
        <BaseButton variant="ghost" @click="invoiceOpen = false">{{ t('common.close') }}</BaseButton>
        <BaseButton variant="accent" @click="printInvoice">{{ t('parcels.print') }}</BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
