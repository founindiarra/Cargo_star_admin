import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

import { PARCEL_NOTIFICATIONS, PARCEL_SEED, DEFAULT_TARIFFS } from '@/data/parcels'
import {
  applyDiscount,
  buildPayment,
  clearOverride,
  computePricing,
  generateReference,
  normalizeQuery,
  isUnpriced,
  overrideTotal,
  parcelFromApi,
  parseScanned,
} from '@/lib/parcels'
import { normalize } from '@/lib/format'
import { parcelsApi } from '@/lib/api'
import { ALL_STATUSES, STATUSES, isRegression, lifecycleFor, nextStatus, statusRank } from '@/lib/status'
import { canApplyStatus } from '@/lib/roles'
import { useAuthStore } from './auth'

/** Copie profonde — évite de muter le jeu d'origine au premier changement. */
function clone(value) {
  return JSON.parse(JSON.stringify(value))
}

let sequence = 5000
const nextId = (prefix) => `${prefix}-${(sequence += 1)}`

/**
 * Colis suivis individuellement.
 *
 * C'est le pendant back-office du store de l'application mobile : mêmes
 * étapes, mêmes formules de tarification, mêmes règles de refus. Un agent
 * qui bascule du téléphone au navigateur doit retrouver exactement les
 * mêmes possibilités, ni plus ni moins.
 *
 * À ne pas confondre avec `useShipmentsStore`, qui gère les conteneurs et
 * leur tableau de colisage. Un colis peut être rattaché à une expédition
 * (`shipmentId`) mais vit indépendamment d'elle.
 */
export const useParcelsStore = defineStore('parcels', () => {
  const parcels = ref(clone(PARCEL_SEED))
  const notifications = ref(clone(PARCEL_NOTIFICATIONS))
  const tariffs = ref(clone(DEFAULT_TARIFFS))
  const recentSearches = ref([])

  const auth = useAuthStore()

  /* ---------------------------------------------------------------- */
  /*  Colis « À recevoir », rapatriés de l'API commune                 */
  /* ---------------------------------------------------------------- */

  /**
   * Les colis annoncés par les clients depuis leur espace.
   *
   * Ceux-là sont RÉELS : ils vivent dans `cargo_parcels`, la même table que
   * celle de l'application Mobile. Sans ce rapatriement, l'agent qui doit
   * les réceptionner ne les verrait nulle part — ni dans sa liste, ni dans
   * ses compteurs — et le statut « À recevoir » n'aurait aucun effet utile
   * de son côté.
   *
   * On ne rapatrie QUE cette étape. Le reste du Dashboard continue de lire
   * ce qu'il lisait : l'objet est de faire apparaître une catégorie
   * nouvelle, pas de rebrancher ce qui fonctionne déjà.
   */
  async function loadAwaiting() {
    try {
      const rows = await parcelsApi.awaiting()
      const announced = rows.map(parcelFromApi)

      // Fusion par identifiant : un colis déjà connu est remplacé par sa
      // version en base, jamais ajouté deux fois.
      const known = new Map(parcels.value.map((parcel) => [String(parcel.id), parcel]))
      for (const parcel of announced) known.set(String(parcel.id), parcel)

      parcels.value = Array.from(known.values())
    } catch {
      // Serveur injoignable : le Dashboard garde ce qu'il a. Une liste
      // amputée vaut mieux qu'un écran en erreur.
    }
  }

  /* ---------------------------------------------------------------- */
  /*  Lecture                                                          */
  /* ---------------------------------------------------------------- */

  /**
   * Colis que la session a le droit de voir.
   *
   * Un agent de Dakar voit ce qui part vers Dakar comme ce qui en part :
   * le cloisonnement porte sur les deux extrémités du trajet, sinon la
   * moitié de son travail lui serait invisible.
   */
  const visible = computed(() => {
    const scope = auth.scopedAgencies
    if (scope === null) return parcels.value

    return parcels.value.filter(
      (parcel) =>
        scope.includes(parcel.originAgencyId) ||
        scope.includes(parcel.destinationAgencyId) ||
        // Un colis annoncé par un client n'a encore aucune agence : il
        // n'est entré dans aucun entrepôt. Le cloisonner le rendrait
        // invisible à TOUT LE MONDE, et personne ne viendrait le
        // réceptionner. Il reste donc visible jusqu'à sa prise en charge,
        // qui lui donnera son agence.
        (!parcel.originAgencyId && !parcel.destinationAgencyId),
    )
  })

  function byId(id) {
    return parcels.value.find((parcel) => parcel.id === id) ?? null
  }

  /** Recherche par référence ou code de suivi, insensible à la casse. */
  function byReference(value) {
    const needle = normalizeQuery(value)
    if (!needle) return null

    return (
      parcels.value.find(
        (parcel) =>
          parcel.reference.toUpperCase() === needle ||
          String(parcel.trackingCode).toUpperCase() === needle,
      ) ?? null
    )
  }

  /**
   * Recherche et filtres combinés.
   *
   * Le champ libre porte sur tout ce qu'une équipe a sous la main quand
   * elle cherche un colis : la référence lue sur l'étiquette, le nom ou
   * le téléphone du destinataire, l'identifiant de compte, le produit.
   */
  function search({
    query = '',
    status = '',
    mode = '',
    agencyId = '',
    payment = '',
    shipmentId = '',
    pending = '',
  } = {}) {
    const needle = normalize(query)

    return visible.value.filter((parcel) => {
      if (status && parcel.status !== status) return false
      if (mode && parcel.mode !== mode) return false
      if (payment && parcel.payment.status !== payment) return false
      if (shipmentId && parcel.shipmentId !== shipmentId) return false
      // « pending » interroge la file de travail : quels colis attendent
      // précisément cette étape comme prochaine action ?
      if (pending && nextStatus(parcel.status) !== pending) return false
      if (
        agencyId &&
        parcel.originAgencyId !== agencyId &&
        parcel.destinationAgencyId !== agencyId
      ) {
        return false
      }
      if (!needle) return true

      return (
        normalize(parcel.reference).includes(needle) ||
        normalize(parcel.trackingCode).includes(needle) ||
        normalize(parcel.recipient.name).includes(needle) ||
        normalize(parcel.recipient.phone).includes(needle) ||
        normalize(parcel.recipient.accountId).includes(needle) ||
        normalize(parcel.senderName).includes(needle) ||
        normalize(parcel.productName).includes(needle) ||
        normalize(parcel.description).includes(needle)
      )
    })
  }

  /* ---------------------------------------------------------------- */
  /*  Statistiques                                                     */
  /* ---------------------------------------------------------------- */

  const stats = computed(() => {
    const list = visible.value
    const due = list.reduce((sum, parcel) => sum + parcel.pricing.total, 0)
    const paid = list.reduce((sum, parcel) => sum + parcel.payment.paidAmount, 0)

    return {
      total: list.length,
      active: list.filter((parcel) => parcel.status !== 'collected').length,
      // Un colis pas encore tarifé ne doit rien : ses mesures seront prises
      // à l'entrepôt. Le compter parmi les impayés gonflerait l'alerte avec
      // des colis dont personne n'attend le règlement.
      unpaid: list.filter((parcel) => parcel.payment.status !== 'paid' && !isUnpriced(parcel)).length,
      due: Number(due.toFixed(2)),
      paid: Number(paid.toFixed(2)),
      outstanding: Number(Math.max(0, due - paid).toFixed(2)),
      accounts: new Set(
        list.map((parcel) => parcel.recipient.accountId).filter(Boolean),
      ).size,
      guests: list.filter((parcel) => parcel.recipient.kind === 'guest').length,
    }
  })

  /** Nombre de colis par statut, dans l'ordre du cycle. */
  const byStatus = computed(() => {
    const counts = {}
    // `ALL_STATUSES` et non `STATUSES` : « À recevoir » doit avoir sa case
    // même à zéro, sinon le compteur serait `undefined` et la tuile
    // afficherait un vide là où on attend un chiffre.
    for (const status of ALL_STATUSES) counts[status] = 0
    for (const parcel of visible.value) {
      if (counts[parcel.status] !== undefined) counts[parcel.status] += 1
    }
    return counts
  })

  /**
   * Files de travail : combien de colis attendent chaque étape, et le rôle
   * courant a-t-il le droit de l'appliquer. La préparation n'y figure pas :
   * elle ne s'attend pas, elle se décide à l'enregistrement.
   */
  const workQueues = computed(() =>
    STATUSES.slice(1).map((status) => ({
      status,
      count: visible.value.filter((parcel) => nextStatus(parcel.status) === status).length,
      allowed: canApplyStatus(auth.role, status),
    })),
  )

  /** Volume ou poids cumulé par mode — la mesure suit l'unité du mode. */
  const measureByMode = computed(() => {
    const totals = {}
    for (const parcel of visible.value) {
      totals[parcel.mode] = (totals[parcel.mode] ?? 0) + parcel.pricing.measure
    }
    return totals
  })

  /** Chiffre d'affaires facturé par agence de départ. */
  const amountByOrigin = computed(() => {
    const totals = {}
    for (const parcel of visible.value) {
      totals[parcel.originAgencyId] = (totals[parcel.originAgencyId] ?? 0) + parcel.pricing.total
    }
    return totals
  })

  /** Colis enregistrés mois par mois, sur les huit derniers mois. */
  const volumeByMonth = computed(() => {
    const months = []
    const now = new Date()

    for (let offset = 7; offset >= 0; offset -= 1) {
      const date = new Date(now.getFullYear(), now.getMonth() - offset, 1)
      months.push({ key: `${date.getFullYear()}-${date.getMonth()}`, date, value: 0 })
    }

    for (const parcel of visible.value) {
      const created = new Date(parcel.createdAt)
      const bucket = months.find(
        (month) => month.key === `${created.getFullYear()}-${created.getMonth()}`,
      )
      if (bucket) bucket.value += 1
    }

    return months
  })

  const recent = computed(() =>
    [...visible.value]
      .sort((a, b) => new Date(b.createdAt) - new Date(a.createdAt))
      .slice(0, 6),
  )

  /**
   * Journal d'activité : tous les événements de colis, les plus récents en
   * tête. Rien n'est inventé ici — c'est une relecture chronologique de ce
   * que chaque colis porte déjà dans son historique.
   */
  const activity = computed(() => {
    const entries = []

    for (const parcel of visible.value) {
      for (const event of parcel.events) {
        entries.push({
          id: `${parcel.id}-${event.id}`,
          parcelId: parcel.id,
          reference: parcel.reference,
          recipient: parcel.recipient.name,
          status: event.status,
          date: event.recordedAt ?? event.date,
          agencyId: event.agencyId,
          agentName: event.agentName,
          note: event.note,
          viaBatch: Boolean(event.viaBatch),
          viaScan: Boolean(event.viaScan),
        })
      }
    }

    return entries.sort((a, b) => new Date(b.date) - new Date(a.date))
  })

  /* ---------------------------------------------------------------- */
  /*  Écriture — enregistrement                                        */
  /* ---------------------------------------------------------------- */

  const agentName = () => auth.user?.name ?? 'Système'

  /**
   * Enregistre un colis et calcule sa tarification depuis le barème en
   * vigueur. Un destinataire sans compte reçoit une référence de suivi :
   * c'est le seul lien qu'il aura avec son colis.
   */
  function createParcel(input) {
    if (!auth.allowed('parcel.create')) return { ok: false, reason: 'forbidden' }

    const reference = generateReference(parcels.value.map((parcel) => parcel.reference))
    const now = new Date().toISOString()
    const preparationSkipped = Boolean(input.preparationSkipped)
    const status = preparationSkipped ? 'received' : 'preparation'

    const pricing = computePricing({
      mode: input.mode,
      cbm: input.cbm,
      weightKg: input.weightKg,
      tariffs: tariffs.value,
      computedBy: agentName(),
      now,
    })

    const parcel = {
      id: nextId('col'),
      reference,
      trackingCode: reference,
      productName: input.productName ?? '',
      productNameZh: '',
      description: input.description,
      quantity: Number(input.quantity) || 1,
      declaredCost: Number(input.declaredCost) || 0,
      photos: input.photos ?? [],
      recipient: input.recipient,
      senderName: input.senderName ?? '',
      originAgencyId: input.originAgencyId,
      destinationAgencyId: input.destinationAgencyId,
      mode: input.mode,
      cbm: input.cbm ?? null,
      weightKg: input.weightKg ?? null,
      status,
      preparationSkipped,
      events: [
        {
          id: nextId('evt'),
          status,
          date: now,
          recordedAt: now,
          agencyId: input.originAgencyId,
          agentName: agentName(),
          note: null,
          viaBatch: false,
          viaScan: false,
        },
      ],
      pricing,
      payment: buildPayment(pricing.total, []),
      shipmentId: input.shipmentId ?? null,
      createdAt: now,
      createdBy: agentName(),
    }

    parcels.value.unshift(parcel)
    return { ok: true, parcel }
  }

  function updateParcel(id, patch) {
    if (!auth.allowed('parcel.edit')) return { ok: false, reason: 'forbidden' }

    const parcel = byId(id)
    if (!parcel) return { ok: false, reason: 'notFound' }

    Object.assign(parcel, patch)

    // Toucher au mode ou à la mesure change le montant dû : la
    // tarification se recalcule, sinon le colis afficherait un prix
    // maritime pour un envoi passé en aérien.
    if ('mode' in patch || 'cbm' in patch || 'weightKg' in patch) {
      parcel.pricing = computePricing({
        mode: parcel.mode,
        cbm: parcel.cbm,
        weightKg: parcel.weightKg,
        tariffs: tariffs.value,
        discountPercent: parcel.pricing.discountPercent,
        discountReason: parcel.pricing.discountReason ?? undefined,
        computedBy: agentName(),
      })
      parcel.payment = buildPayment(parcel.pricing.total, parcel.payment.entries)
    }

    return { ok: true, parcel }
  }

  function addPhotos(id, images) {
    const parcel = byId(id)
    if (!parcel) return { ok: false, reason: 'notFound' }

    parcel.photos = [...parcel.photos, ...images]
    return { ok: true, parcel }
  }

  function removePhoto(id, index) {
    const parcel = byId(id)
    if (!parcel) return { ok: false, reason: 'notFound' }

    parcel.photos = parcel.photos.filter((_, position) => position !== index)
    return { ok: true, parcel }
  }

  /* ---------------------------------------------------------------- */
  /*  Écriture — cycle de vie                                          */
  /* ---------------------------------------------------------------- */

  /**
   * Applique une étape du cycle.
   *
   * Trois refus, tous volontaires : l'étape hors du cycle effectif du
   * colis, l'étape déjà enregistrée — l'alerte partie chez le client ne se
   * rattrape pas — et le rôle qui n'a pas le droit de la poser.
   */
  function updateStatus(id, { status, date, note, viaScan = false, viaBatch = false } = {}) {
    const parcel = byId(id)
    if (!parcel) return { ok: false, reason: 'notFound' }

    if (!lifecycleFor(parcel.preparationSkipped).includes(status)) {
      return { ok: false, reason: 'outOfCycle' }
    }
    if (parcel.events.some((event) => event.status === status)) {
      return { ok: false, reason: 'alreadyDone' }
    }
    if (!canApplyStatus(auth.role, status)) return { ok: false, reason: 'forbidden' }

    const now = new Date().toISOString()

    parcel.events = [
      ...parcel.events,
      {
        id: nextId('evt'),
        status,
        date: date ? new Date(date).toISOString() : now,
        recordedAt: now,
        agencyId:
          statusRank(status) >= statusRank('arrived')
            ? parcel.destinationAgencyId
            : parcel.originAgencyId,
        agentName: agentName(),
        note: note || null,
        viaBatch,
        viaScan,
      },
    ].sort((a, b) => statusRank(a.status) - statusRank(b.status))

    // Le statut affiché est l'étape la plus avancée atteinte : reposer une
    // étape ancienne oubliée ne doit pas faire reculer le colis.
    parcel.status = parcel.events.reduce(
      (best, event) => (statusRank(event.status) > statusRank(best) ? event.status : best),
      parcel.events[0].status,
    )

    const alert = {
      id: nextId('pntf'),
      parcelId: parcel.id,
      reference: parcel.reference,
      status,
      sentAt: now,
      channel: 'push',
      recipient: parcel.recipient.name,
      delivered: true,
    }
    notifications.value.unshift(alert)

    return { ok: true, parcel, alert }
  }

  /**
   * Prévisualise une opération groupée sans rien modifier.
   * `target` vaut un statut explicite, ou 'next' pour faire avancer chaque
   * colis d'une étape — un lot mélange souvent des colis qui ne sont pas
   * au même point.
   */
  function previewBatch(ids, target) {
    const willApply = []
    const willSkip = []

    for (const id of ids) {
      const parcel = byId(id)
      if (!parcel) continue

      const status = target === 'next' ? nextStatus(parcel.status) : target

      if (!status) {
        willSkip.push({ parcel, reason: 'collected' })
      } else if (!lifecycleFor(parcel.preparationSkipped).includes(status)) {
        willSkip.push({ parcel, reason: 'outOfCycle' })
      } else if (parcel.events.some((event) => event.status === status)) {
        willSkip.push({ parcel, reason: 'alreadyDone' })
      } else if (isRegression(parcel.status, status)) {
        willSkip.push({ parcel, reason: 'regression' })
      } else if (!canApplyStatus(auth.role, status)) {
        willSkip.push({ parcel, reason: 'forbidden' })
      } else {
        willApply.push({ parcel, status })
      }
    }

    return { willApply, willSkip }
  }

  function applyBatch(ids, { status: target, date, note } = {}) {
    if (!auth.allowed('batch.apply')) return { ok: false, reason: 'forbidden' }

    const applied = []
    const skipped = []

    for (const id of ids) {
      const parcel = byId(id)
      if (!parcel) continue

      const status = target === 'next' ? nextStatus(parcel.status) : target
      if (!status) {
        skipped.push({ parcel, reason: 'collected' })
        continue
      }

      const result = updateStatus(id, { status, date, note, viaBatch: true })
      if (result.ok) applied.push({ parcel, status })
      else skipped.push({ parcel, reason: result.reason })
    }

    return { ok: true, applied, skipped, alerts: applied.length }
  }

  /* ---------------------------------------------------------------- */
  /*  Écriture — tarification et paiement                              */
  /* ---------------------------------------------------------------- */

  function setDiscount(id, percent, reason) {
    if (!auth.allowed('pricing.edit')) return { ok: false, reason: 'forbidden' }

    const parcel = byId(id)
    if (!parcel) return { ok: false, reason: 'notFound' }

    parcel.pricing = applyDiscount(parcel.pricing, Number(percent), reason, agentName())
    parcel.payment = buildPayment(parcel.pricing.total, parcel.payment.entries)
    return { ok: true, parcel }
  }

  function setManualTotal(id, total, reason) {
    if (!auth.allowed('pricing.edit')) return { ok: false, reason: 'forbidden' }

    const parcel = byId(id)
    if (!parcel) return { ok: false, reason: 'notFound' }

    parcel.pricing = overrideTotal(parcel.pricing, Number(total), reason, agentName())
    parcel.payment = buildPayment(parcel.pricing.total, parcel.payment.entries)
    return { ok: true, parcel }
  }

  function clearManualTotal(id) {
    if (!auth.allowed('pricing.edit')) return { ok: false, reason: 'forbidden' }

    const parcel = byId(id)
    if (!parcel) return { ok: false, reason: 'notFound' }

    parcel.pricing = clearOverride(parcel.pricing)
    parcel.payment = buildPayment(parcel.pricing.total, parcel.payment.entries)
    return { ok: true, parcel }
  }

  /**
   * Enregistre un encaissement.
   *
   * Le montant est plafonné au solde : un versement supérieur produirait
   * un solde négatif, qu'aucun écran ne sait présenter et qu'aucune caisse
   * ne reconnaîtrait.
   */
  function recordPayment(id, amount, method, reference = '') {
    if (!auth.allowed('payment.record')) return { ok: false, reason: 'forbidden' }

    const parcel = byId(id)
    if (!parcel) return { ok: false, reason: 'notFound' }

    const value = Number(amount)
    if (!Number.isFinite(value) || value <= 0) return { ok: false, reason: 'amount' }
    if (parcel.payment.balance <= 0) return { ok: false, reason: 'settled' }

    const entry = {
      id: nextId('pay'),
      amount: Number(Math.min(value, parcel.payment.balance).toFixed(2)),
      date: new Date().toISOString(),
      method,
      agentName: agentName(),
      reference: reference || null,
    }

    parcel.payment = buildPayment(parcel.pricing.total, [...parcel.payment.entries, entry])
    return { ok: true, parcel, entry }
  }

  /* ---------------------------------------------------------------- */
  /*  Barème                                                           */
  /* ---------------------------------------------------------------- */

  /**
   * Modifie le barème par défaut.
   *
   * Les colis déjà enregistrés gardent leur tarification : leur montant a
   * été annoncé au client, et `tariffRevision` dit sur quel barème il
   * reposait. Seuls les colis suivants utilisent les nouveaux tarifs.
   */
  function updateTariffs(patch) {
    if (!auth.allowed('tariffs.edit')) return { ok: false, reason: 'forbidden' }

    tariffs.value = {
      ...tariffs.value,
      ...patch,
      globalDiscountPercent: Math.min(100, Math.max(0, Number(patch.globalDiscountPercent ?? 0))),
      revision: tariffs.value.revision + 1,
      updatedAt: new Date().toISOString(),
      updatedBy: agentName(),
    }

    return { ok: true, tariffs: tariffs.value }
  }

  /* ---------------------------------------------------------------- */
  /*  Scan et suivi                                                    */
  /* ---------------------------------------------------------------- */

  /** Résout un contenu scanné (`CARGOSTAR:…`, URL ou référence brute). */
  function resolveScan(raw) {
    const reference = parseScanned(raw)
    if (!reference) return null
    return byReference(reference)
  }

  /**
   * Suivi par référence. La recherche est conservée dans l'historique,
   * trouvée ou non : une référence cherchée en vain trois fois de suite
   * signale une étiquette illisible, pas un client distrait.
   */
  function trackReference(value) {
    const query = normalizeQuery(value)
    if (!query) return null

    const parcel = byReference(query) ?? resolveScan(query)

    recentSearches.value = [
      { query, date: new Date().toISOString(), found: Boolean(parcel) },
      ...recentSearches.value.filter((entry) => entry.query !== query),
    ].slice(0, 8)

    return parcel
  }

  /** Retrouve un destinataire existant par compte, e-mail ou téléphone. */
  function lookupRecipient(value) {
    const needle = normalize(value)
    if (!needle) return null

    const match = parcels.value.find((parcel) => {
      const recipient = parcel.recipient
      if (recipient.kind !== 'account') return false
      return (
        normalize(recipient.accountId) === needle ||
        normalize(recipient.email) === needle ||
        normalize(recipient.phone) === needle
      )
    })

    return match ? { ...match.recipient } : null
  }

  function resetData() {
    parcels.value = clone(PARCEL_SEED)
    notifications.value = clone(PARCEL_NOTIFICATIONS)
    tariffs.value = clone(DEFAULT_TARIFFS)
    recentSearches.value = []
  }

  return {
    parcels,
    notifications,
    tariffs,
    recentSearches,
    visible,
    byId,
    byReference,
    search,
    stats,
    byStatus,
    workQueues,
    measureByMode,
    amountByOrigin,
    volumeByMonth,
    recent,
    activity,
    createParcel,
    updateParcel,
    addPhotos,
    removePhoto,
    updateStatus,
    previewBatch,
    applyBatch,
    setDiscount,
    setManualTotal,
    clearManualTotal,
    recordPayment,
    updateTariffs,
    resolveScan,
    trackReference,
    lookupRecipient,
    loadAwaiting,
    resetData,
  }
})
