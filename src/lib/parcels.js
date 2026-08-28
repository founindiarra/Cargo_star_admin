/**
 * Domaine « colis » — tarification, paiement et références.
 *
 * Portage fidèle des modules de l'application mobile (`lib/pricing.ts`,
 * `lib/references.ts`, `types/parcel.ts`). Les formules sont recopiées à
 * l'identique : un montant calculé sur le téléphone d'un agent et le même
 * montant relu dans le back-office doivent tomber au centime près, sinon
 * c'est la caisse de l'agence qui tranche.
 *
 * Attention à la distinction avec `stores/shipments.js` : ce que ce store
 * appelle `parcels` est le tableau de colisage — les lignes de manifeste
 * d'un conteneur. Ici, un colis est l'objet suivi individuellement, avec
 * sa référence, son QR Code, son destinataire et son solde.
 */

import qrcode from 'qrcode-generator'

import { normalizeMode, unitForMode } from './status'

const round2 = (value) => Number(Number(value).toFixed(2))

/* ------------------------------------------------------------------ */
/*  Tarification                                                       */
/* ------------------------------------------------------------------ */

/** Tarif unitaire applicable selon le mode de transport. */
export function rateFor(mode, tariffs) {
  const normalized = normalizeMode(mode)
  if (normalized === 'air') return tariffs.airPerKg
  if (normalized === 'groupage') return tariffs.groupagePerCbm
  return tariffs.seaPerCbm
}

/**
 * Calcule la tarification d'un colis.
 * Maritime et groupage : volume en CBM × tarif au CBM.
 * Aérien : poids en kg × tarif au kilogramme.
 *
 * La décomposition complète est conservée, pas seulement le total : quand
 * un client conteste un montant, il faut pouvoir lui montrer la ligne qui
 * pose problème, et la révision de barème appliquée ce jour-là.
 */
export function computePricing({
  mode,
  cbm,
  weightKg,
  tariffs,
  discountPercent,
  discountReason,
  computedBy,
  now,
}) {
  const unit = unitForMode(mode)
  const measure = round2(Math.max(0, (unit === 'kg' ? weightKg : cbm) ?? 0))
  const unitRate = rateFor(mode, tariffs)
  const baseAmount = round2(measure * unitRate)
  const handlingFee = tariffs.handlingFee

  const percent = discountPercent !== undefined ? discountPercent : tariffs.globalDiscountPercent
  const discountAmount = round2(((baseAmount + handlingFee) * percent) / 100)
  const computedTotal = round2(Math.max(0, baseAmount + handlingFee - discountAmount))

  return {
    mode: normalizeMode(mode),
    unit,
    measure,
    unitRate,
    baseAmount,
    handlingFee,
    discountPercent: percent,
    discountAmount,
    discountReason: discountReason ?? null,
    computedTotal,
    manualTotal: null,
    manualReason: null,
    manualBy: null,
    total: computedTotal,
    currency: 'USD',
    tariffRevision: tariffs.revision,
    computedAt: now ?? new Date().toISOString(),
    computedBy: computedBy ?? null,
  }
}

/** Applique une remise en conservant la trace du calcul d'origine. */
export function applyDiscount(pricing, discountPercent, reason, by, now = new Date().toISOString()) {
  const discountAmount = round2(
    ((pricing.baseAmount + pricing.handlingFee) * discountPercent) / 100,
  )
  const computedTotal = round2(
    Math.max(0, pricing.baseAmount + pricing.handlingFee - discountAmount),
  )

  return {
    ...pricing,
    discountPercent,
    discountAmount,
    discountReason: reason,
    computedTotal,
    // Une remise annule un éventuel prix forcé antérieur : les deux
    // décisions se contredisent, la plus récente l'emporte.
    manualTotal: null,
    manualReason: null,
    manualBy: null,
    total: computedTotal,
    computedAt: now,
    computedBy: by,
  }
}

/** Force le prix final ; le calcul d'origine reste consultable. */
export function overrideTotal(pricing, manualTotal, reason, by, now = new Date().toISOString()) {
  const value = round2(Math.max(0, manualTotal))
  return {
    ...pricing,
    manualTotal: value,
    manualReason: reason,
    manualBy: by,
    total: value,
    computedAt: now,
  }
}

/** Retire le prix forcé et revient au montant calculé. */
export function clearOverride(pricing) {
  return {
    ...pricing,
    manualTotal: null,
    manualReason: null,
    manualBy: null,
    total: pricing.computedTotal,
  }
}

/**
 * Lignes d'explication du montant final, prêtes à être affichées.
 * `key` renvoie vers `parcels.breakdown.*` dans les catalogues.
 */
export function pricingBreakdown(pricing) {
  const lines = [{ key: 'base', amount: pricing.baseAmount }]

  if (pricing.handlingFee > 0) lines.push({ key: 'handling', amount: pricing.handlingFee })
  if (pricing.discountAmount > 0) {
    lines.push({ key: 'discount', amount: -pricing.discountAmount, emphasis: 'discount' })
  }

  if (pricing.manualTotal !== null && pricing.manualTotal !== undefined) {
    lines.push({ key: 'computed', amount: pricing.computedTotal })
    lines.push({ key: 'manual', amount: pricing.manualTotal, emphasis: 'total' })
  } else {
    lines.push({ key: 'total', amount: pricing.total, emphasis: 'total' })
  }

  return lines
}

/* ------------------------------------------------------------------ */
/*  Paiement                                                           */
/* ------------------------------------------------------------------ */

export const PAYMENT_STATUSES = ['unpaid', 'partial', 'paid']

export const PAYMENT_METHODS = ['cash', 'mobile_money', 'transfer', 'card']

export const PAYMENT_TONE = {
  paid: 'var(--state-good)',
  partial: 'var(--state-warning)',
  unpaid: 'var(--state-critical)',
}

/**
 * La tolérance d'un millième absorbe les arrondis successifs : sans elle,
 * un solde de 0,004 $ laisserait un colis « partiellement payé » à vie.
 */
export function paymentStatusOf(total, paidAmount) {
  if (paidAmount <= 0) return 'unpaid'
  if (paidAmount + 0.001 >= total) return 'paid'
  return 'partial'
}

export function buildPayment(total, entries) {
  const paidAmount = round2(entries.reduce((sum, entry) => sum + entry.amount, 0))
  const balance = round2(Math.max(0, total - paidAmount))
  return { total, paidAmount, balance, status: paymentStatusOf(total, paidAmount), entries }
}

/* ------------------------------------------------------------------ */
/*  Références et QR Code                                              */
/* ------------------------------------------------------------------ */

/**
 * L'alphabet exclut I, O, 0 et 1 : une référence se lit sur une étiquette
 * imprimée et se dicte au téléphone, deux situations où ces quatre
 * caractères se confondent.
 */
const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'

function randomBlock(length, random = Math.random) {
  let out = ''
  for (let i = 0; i < length; i += 1) out += ALPHABET[Math.floor(random() * ALPHABET.length)]
  return out
}

/** Référence unique d'un colis — ex. `CS-2026-8F3K2Q`. */
export function generateReference(taken = [], year = new Date().getFullYear(), random = Math.random) {
  const used = new Set(taken)

  for (let attempt = 0; attempt < 200; attempt += 1) {
    const reference = `CS-${year}-${randomBlock(6, random)}`
    if (!used.has(reference)) return reference
  }

  return `CS-${year}-${randomBlock(6, random)}${Date.now().toString(36).slice(-3).toUpperCase()}`
}

/** Identifiant de compte client — ex. `CS-CLI-0042`. */
export function generateAccountId(taken = []) {
  const used = new Set(taken)
  let n = used.size + 1
  let id = `CS-CLI-${String(n).padStart(4, '0')}`

  while (used.has(id)) {
    n += 1
    id = `CS-CLI-${String(n).padStart(4, '0')}`
  }

  return id
}

/** Identifiant d'une opération groupée. */
export function generateBatchId(random = Math.random) {
  return `LOT-${randomBlock(5, random)}`
}

/** Contenu encodé dans le QR Code de l'étiquette. */
export function qrPayload(reference) {
  return `CARGOSTAR:${reference}`
}

/**
 * Extrait la référence d'un contenu scanné.
 * Accepte le préfixe `CARGOSTAR:`, une URL de suivi, ou la référence brute.
 */
export function parseScanned(raw) {
  const value = String(raw ?? '').trim().toUpperCase()
  if (!value) return null

  const withoutScheme = value
    .replace(/^CARGOSTAR:/, '')
    .replace(/^HTTPS?:\/\/[^/]+\/[A-Z]\//, '')

  const match = withoutScheme.match(/CS-\d{4}-[A-Z0-9]{6,}/)
  return match ? match[0] : null
}

/** Normalise une saisie utilisateur pour la recherche de référence. */
export function normalizeQuery(value) {
  return String(value ?? '').trim().toUpperCase().replace(/\s+/g, '')
}

/* ------------------------------------------------------------------ */
/*  Étiquette : QR Code                                                */
/* ------------------------------------------------------------------ */

/**
 * Matrice du QR Code de l'étiquette.
 *
 * L'encodage passe par `qrcode-generator` plutôt que par un encodeur
 * maison : un QR Code mal formé se voit à l'écran mais ne se lit pas au
 * quai de chargement, et l'erreur ne se découvre qu'en agence.
 *
 * Version automatique, correction de niveau M : elle tolère la perte
 * d'environ 15 % des modules, ce qu'une étiquette collée sur un carton
 * poussiéreux atteint sans mal.
 *
 * @returns {boolean[][]} matrice carrée, `true` = module noir
 */
export function qrMatrix(text) {
  const code = qrcode(0, 'M')
  code.addData(String(text ?? ''))
  code.make()

  const size = code.getModuleCount()
  return Array.from({ length: size }, (_, row) =>
    Array.from({ length: size }, (_, col) => code.isDark(row, col)),
  )
}

/** Tracé SVG compact de la matrice — un seul `path` pour tous les modules. */
export function qrPath(matrix) {
  let path = ''
  matrix.forEach((row, y) => {
    row.forEach((dark, x) => {
      if (dark) path += `M${x} ${y}h1v1h-1z`
    })
  })
  return path
}

/* ------------------------------------------------------------------ */
/*  Colis venus de l'API commune                                       */
/* ------------------------------------------------------------------ */

/**
 * Un colis de l'API commune → un colis du Dashboard.
 *
 * Le serveur rend déjà le colis à la forme du modèle métier — les deux
 * produits décrivaient le même objet avant même qu'il n'existe en base.
 * Deux choses seulement diffèrent, et elles comptent :
 *
 *   • **le mode.** Le mobile et la base disent `sea`, le back-office dit
 *     `mer`. `normalizeMode` connaît les deux ; il faut juste l'appeler.
 *
 *   • **la tarification.** Un colis annoncé par un client n'en a pas : ses
 *     mesures sont constatées à l'entrepôt, et le serveur renvoie
 *     `pricing: null` plutôt qu'un total calculé sur des dimensions
 *     inconnues. C'est le bon choix côté serveur, mais l'interface lit
 *     `parcel.pricing.total` à une dizaine d'endroits — une liste, un
 *     tableau de colisage, une ligne de paiement. Un `null` qui traverse
 *     jusque-là ne donne pas un tiret : il fait tomber l'écran.
 *
 * On pose donc ici une tarification à zéro, une fois, à l'entrée. Les
 * écrans qui affichent un montant restent libres de montrer un tiret
 * plutôt qu'un « 0 » — un colis à recevoir n'est pas un colis gratuit —
 * mais aucun ne peut plus tomber.
 */
export function parcelFromApi(row) {
  const mode = normalizeMode(row.mode)

  return {
    ...row,
    id: String(row.id),
    mode,
    photos: row.photos ?? [],
    events: row.events ?? [],
    pricing: row.pricing ?? unpricedPricing(mode),
    payment: row.payment ?? buildPayment(0, []),
  }
}

/** Tarification neutre d'un colis pas encore mesuré. */
function unpricedPricing(mode) {
  return {
    mode,
    unit: unitForMode(mode),
    measure: 0,
    unitRate: 0,
    baseAmount: 0,
    handlingFee: 0,
    discountPercent: 0,
    discountAmount: 0,
    discountReason: null,
    computedTotal: 0,
    manualTotal: null,
    manualReason: null,
    manualBy: null,
    total: 0,
    currency: 'USD',
    // Aucune révision de barème ne s'applique : le colis n'a jamais été
    // tarifé. Zéro le dit mieux que la révision courante, qui laisserait
    // croire qu'un calcul a eu lieu.
    tariffRevision: 0,
    computedAt: null,
    computedBy: null,
  }
}

/**
 * Vrai quand le colis n'a pas encore été tarifé.
 *
 * Sert aux écrans qui affichent un montant : ils montrent un tiret plutôt
 * qu'un zéro, qui se lirait « gratuit ».
 */
export function isUnpriced(parcel) {
  return parcel?.status === 'awaiting' || parcel?.pricing?.measure === 0
}
