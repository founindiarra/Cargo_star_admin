import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

import { PARCEL_NOTIFICATIONS, PARCEL_SEED, DEFAULT_TARIFFS } from '@/data/parcels'
import {
  buildPayment,
  computePricing,
  generateReference,
  normalizeQuery,
  isUnpriced,
  parcelFromApi,
  parseScanned,
} from '@/lib/parcels'
import { normalize } from '@/lib/format'
import { filterByPeriod } from '@/lib/period'
import { parcelsApi, tariffsApi } from '@/lib/api'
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
      merge((await parcelsApi.awaiting()).map(parcelFromApi))
    } catch {
      // Serveur injoignable : le Dashboard garde ce qu'il a. Une liste
      // amputée vaut mieux qu'un écran en erreur.
    }
  }

  /* ---------------------------------------------------------------- */
  /*  Chargement depuis la base                                        */
  /* ---------------------------------------------------------------- */

  const loading = ref(false)
  const loadError = ref(null)
  const loadedAt = ref(null)

  /**
   * Rapatrie TOUS les colis, et le barème avec eux.
   *
   * C'est ce qui fait que deux agents au même comptoir voient la même
   * liste, qu'un colis enregistré au téléphone apparaît ici, et qu'une
   * saisie ne disparaît pas avec l'onglet qui l'a créée. Le barème suit le
   * même chemin, et pour la même raison : un tarif au mètre cube saisi sur
   * un poste doit s'appliquer au colis enregistré sur le poste d'à côté.
   */
  async function load({ force = false } = {}) {
    // Sans cette garde, les écrans qui appellent `load()` à l'ouverture
    // lanceraient autant de requêtes identiques en parallèle.
    if (loading.value) return
    if (!force && loadedAt.value && Date.now() - loadedAt.value < 15000) return

    loading.value = true
    loadError.value = null

    try {
      const [page, bareme] = await Promise.all([
        parcelsApi.list({ perPage: 200 }),
        tariffsApi.current().catch(() => null),
      ])

      // Remplacement, et non fusion : un colis supprimé en base doit
      // disparaître d'ici aussi, ce qu'une fusion ne ferait jamais.
      parcels.value = page.parcels.map(parcelFromApi)
      if (bareme) tariffs.value = { ...tariffs.value, ...bareme }

      loadedAt.value = Date.now()
    } catch (error) {
      loadError.value = error
    } finally {
      loading.value = false
    }
  }

  /** Insère ou remplace des colis venus du serveur, sans doublon. */
  function merge(incoming) {
    const connus = new Map(parcels.value.map((parcel) => [String(parcel.id), parcel]))
    for (const parcel of incoming) connus.set(String(parcel.id), parcel)
    parcels.value = Array.from(connus.values())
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

  /**
   * Colis visibles tombant dans une plage de dates.
   *
   * La date qui fait foi est celle d'enregistrement : c'est la seule que
   * tout colis possède, quelle que soit son étape. Se caler sur la date de
   * départ ferait disparaître des compteurs tout ce qui n'est pas encore
   * parti — précisément ce qui demande du travail.
   *
   * Une plage vide rend la liste entière : les écrans qui n'ont pas de
   * sélecteur de période continuent de tout voir, sans rien changer.
   */
  function inPeriod(range) {
    return filterByPeriod(visible.value, range, (parcel) => parcel.createdAt)
  }

  /**
   * Les statistiques sont calculées sur une **liste** et non sur `visible` :
   * le tableau de bord peut ainsi les redemander sur une période sans que la
   * formule existe en deux exemplaires, l'un des deux finissant toujours par
   * dériver de l'autre.
   */
  function statsOf(list) {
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
  }

  const stats = computed(() => statsOf(visible.value))

  /** Les mêmes chiffres, bornés à une période. */
  function statsFor(range) {
    return statsOf(inPeriod(range))
  }

  function byStatusOf(list) {
    const counts = {}
    // `ALL_STATUSES` et non `STATUSES` : « À recevoir » doit avoir sa case
    // même à zéro, sinon le compteur serait `undefined` et la tuile
    // afficherait un vide là où on attend un chiffre.
    for (const status of ALL_STATUSES) counts[status] = 0
    for (const parcel of list) {
      if (counts[parcel.status] !== undefined) counts[parcel.status] += 1
    }
    return counts
  }

  /** Nombre de colis par statut, dans l'ordre du cycle. */
  const byStatus = computed(() => byStatusOf(visible.value))

  function byStatusFor(range) {
    return byStatusOf(inPeriod(range))
  }

  function workQueuesOf(list) {
    return STATUSES.slice(1).map((status) => ({
      status,
      count: list.filter((parcel) => nextStatus(parcel.status) === status).length,
      allowed: canApplyStatus(auth.role, status),
    }))
  }

  /**
   * Files de travail : combien de colis attendent chaque étape, et le rôle
   * courant a-t-il le droit de l'appliquer. La préparation n'y figure pas :
   * elle ne s'attend pas, elle se décide à l'enregistrement.
   */
  const workQueues = computed(() => workQueuesOf(visible.value))

  function workQueuesFor(range) {
    return workQueuesOf(inPeriod(range))
  }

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
  async function createParcel(input) {
    if (!auth.allowed('parcel.create')) return { ok: false, reason: 'forbidden' }

    /*
     * Le colis naît en base, jamais dans le navigateur seul.
     *
     * Un colis enregistré uniquement ici serait invisible du deuxième poste
     * du comptoir, du téléphone de l'agent et de l'espace du client — et
     * perdu à la fermeture de l'onglet. Mieux vaut refuser l'enregistrement
     * en disant pourquoi que faire croire à une saisie qui n'existe nulle
     * part.
     */
    try {
      const row = await parcelsApi.create({
        productName: input.productName ?? '',
        description: input.description,
        quantity: Number(input.quantity) || 1,
        declaredCost: Number(input.declaredCost) || 0,
        photos: input.photos ?? [],
        senderName: input.senderName ?? '',
        recipient: input.recipient,
        originAgencyId: input.originAgencyId,
        destinationAgencyId: input.destinationAgencyId,
        destinationCity: input.destinationCity ?? '',
        transferFee: Number(input.transferFee) || 0,
        transferNote: input.transferNote ?? '',
        mode: input.mode,
        cbm: input.cbm ?? null,
        weightKg: input.weightKg ?? null,
        preparationSkipped: Boolean(input.preparationSkipped),
        shipmentId: input.shipmentId || undefined,
      })

      const parcel = parcelFromApi(row)
      parcels.value.unshift(parcel)
      return { ok: true, parcel }
    } catch (error) {
      return { ok: false, reason: 'api', error }
    }
  }

  /**
   * Création purement locale.
   *
   * Ne sert plus au comptoir — elle reste le chemin qu'empruntent les
   * parcours de vérification, qui tournent sans serveur.
   */
  function createParcelLocally(input) {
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

  async function updateParcel(id, patch) {
    if (!auth.allowed('parcel.edit')) return { ok: false, reason: 'forbidden' }

    const parcel = byId(id)
    if (!parcel) return { ok: false, reason: 'notFound' }

    try {
      const frais = parcelFromApi(await parcelsApi.update(id, patch))

      // On remplace le CONTENU de l'objet, pas l'objet : les vues ouvertes
      // en tiennent déjà une référence, et la remplacer les laisserait sur
      // l'ancienne version.
      Object.assign(parcel, frais)
      return { ok: true, parcel }
    } catch (error) {
      return { ok: false, reason: 'api', error }
    }
  }

  /**
   * Attribue un conteneur à plusieurs colis.
   *
   * Les lignes touchées sont rechargées depuis la base plutôt que rafistolées
   * localement : le serveur a pu en refuser certaines — hors périmètre,
   * introuvables — et deviner lesquelles ici finirait par afficher un
   * conteneur sur un colis qui ne l'a pas reçu.
   */
  async function assignContainer(ids, input) {
    if (!auth.allowed('parcel.edit')) return { ok: false, reason: 'forbidden' }
    if (!ids.length) return { ok: false, reason: 'empty' }

    try {
      const resultat = await parcelsApi.assignContainer(ids, input)
      await load({ force: true })
      return { ok: true, ...resultat }
    } catch (error) {
      return { ok: false, reason: 'api', error }
    }
  }

  /**
   * Supprime un colis.
   *
   * Côté serveur, la ligne est MARQUÉE supprimée et non effacée : le colis
   * quitte les listes et les compteurs, mais qui l'a supprimé, quand et
   * pourquoi restent lisibles. Ici, on le retire de la liste locale sans
   * attendre un rechargement complet — l'agent vient de confirmer, il doit
   * le voir disparaître.
   */
  async function removeParcel(id, reason) {
    if (!auth.allowed('parcel.delete')) return { ok: false, reason: 'forbidden' }

    const parcel = byId(id)
    if (!parcel) return { ok: false, reason: 'notFound' }

    try {
      await parcelsApi.remove(id, reason)
      parcels.value = parcels.value.filter((item) => String(item.id) !== String(id))
      return { ok: true, reference: parcel.reference }
    } catch (error) {
      return { ok: false, reason: 'api', error }
    }
  }

  /** Modification locale — le chemin des parcours de vérification. */
  function updateParcelLocally(id, patch) {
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
  /**
   * Pose une étape sur le colis.
   *
   * Les contrôles locaux — étape hors cycle, déjà posée, rôle insuffisant —
   * restent en tête : ils répondent instantanément et évitent un
   * aller-retour pour un refus prévisible. Mais c'est le SERVEUR qui fait
   * foi : c'est lui qui écrit l'événement, recalcule le statut et
   * enregistre le retrait. Sans cet appel, marquer un colis « Retiré »
   * n'aurait duré que le temps de l'onglet.
   */
  async function updateStatus(
    id,
    { status, date, note, collectedBy, viaScan = false, viaBatch = false } = {},
  ) {
    const parcel = byId(id)
    if (!parcel) return { ok: false, reason: 'notFound' }

    if (!lifecycleFor(parcel.preparationSkipped).includes(status)) {
      return { ok: false, reason: 'outOfCycle' }
    }
    if (parcel.events.some((event) => event.status === status)) {
      return { ok: false, reason: 'alreadyDone' }
    }
    if (!canApplyStatus(auth.role, status)) return { ok: false, reason: 'forbidden' }

    let frais
    try {
      frais = parcelFromApi(await parcelsApi.setStatus(id, {
        status,
        date,
        note,
        collectedBy,
        viaScan,
        viaBatch,
      }))
    } catch (error) {
      return { ok: false, reason: 'api', error }
    }

    // Le contenu est remplacé, pas l'objet : les vues ouvertes en tiennent
    // déjà une référence, et la remplacer les laisserait sur l'ancienne.
    Object.assign(parcel, frais)

    const alert = {
      id: nextId('pntf'),
      parcelId: parcel.id,
      reference: parcel.reference,
      status,
      sentAt: new Date().toISOString(),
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

  /**
   * Pose la même étape sur plusieurs colis.
   *
   * Un seul appel au serveur pour tout le lot, et non un par colis : à
   * cinquante colis, cinquante allers-retours prendraient une minute et
   * laisseraient le lot à moitié traité si la connexion lâche en chemin.
   *
   * Les colis sont ensuite rechargés depuis la base plutôt que rafistolés
   * ici : le serveur a pu en refuser certains, et deviner lesquels
   * finirait par afficher une étape qu'aucun colis n'a reçue.
   */
  async function applyBatch(ids, { status: target, date, note } = {}) {
    if (!auth.allowed('batch.apply')) return { ok: false, reason: 'forbidden' }

    // « next » fait avancer chaque colis d'une étape : un lot mélange
    // souvent des colis qui ne sont pas au même point. On le résout ici,
    // colis par colis, puis on groupe par étape visée.
    const parEtape = new Map()
    const skipped = []

    for (const id of ids) {
      const parcel = byId(id)
      if (!parcel) continue

      const status = target === 'next' ? nextStatus(parcel.status) : target

      if (!status) {
        skipped.push({ parcel, reason: 'collected' })
        continue
      }

      if (!parEtape.has(status)) parEtape.set(status, [])
      parEtape.get(status).push(parcel)
    }

    const applied = []

    for (const [status, lot] of parEtape) {
      try {
        const resultat = await parcelsApi.batch(
          lot.map((parcel) => parcel.id),
          { status, note },
        )

        const refuses = new Set(resultat.refused.map((ligne) => String(ligne.id)))

        for (const parcel of lot) {
          if (refuses.has(String(parcel.id))) skipped.push({ parcel, reason: 'outOfCycle' })
          else applied.push({ parcel, status })
        }
      } catch (error) {
        for (const parcel of lot) skipped.push({ parcel, reason: 'api', error })
      }
    }

    if (applied.length) await load({ force: true })

    return { ok: true, applied, skipped, alerts: applied.length }
  }

  /* ---------------------------------------------------------------- */
  /*  Écriture — tarification et paiement                              */
  /* ---------------------------------------------------------------- */

  /**
   * Tarification : remise, prix imposé, tarif négocié.
   *
   * Les trois passent par le même point d'entrée du serveur parce qu'ils
   * produisent une seule et même chose : une nouvelle tarification, motivée
   * et datée. C'est lui qui recalcule, et lui qui garde la trace — sans
   * l'appel, un geste commercial ne durerait que le temps de l'onglet.
   */
  async function applyPricing(id, patch) {
    if (!auth.allowed('pricing.edit')) return { ok: false, reason: 'forbidden' }

    const parcel = byId(id)
    if (!parcel) return { ok: false, reason: 'notFound' }

    try {
      Object.assign(parcel, parcelFromApi(await parcelsApi.setPricing(id, patch)))
      return { ok: true, parcel }
    } catch (error) {
      return { ok: false, reason: 'api', error }
    }
  }

  /** Remise en pourcentage — un geste ponctuel sur le total. */
  function setDiscount(id, percent, reason) {
    return applyPricing(id, { reason, discountPercent: Number(percent) })
  }

  /** Prix imposé — le montant final, quel que soit le calcul. */
  function setManualTotal(id, total, reason) {
    return applyPricing(id, { reason, manualTotal: Number(total) })
  }

  /** Retour au montant calculé : le prix imposé est levé. */
  function clearManualTotal(id, reason = 'Retour au montant calculé') {
    return applyPricing(id, { reason, manualTotal: 0 })
  }

  /**
   * Tarif négocié — le prix au mètre cube, ou au kilo, consenti à ce client.
   *
   * Distinct de la remise : il change le prix de l'UNITÉ, donc le montant
   * suit le volume. C'est ce qu'on annonce au comptoir — « pour vous,
   * 40 000 le cube » — et c'est le premier chiffre que le client vérifiera
   * sur sa facture.
   */
  function setUnitRate(id, rate, reason) {
    return applyPricing(id, { reason, unitRate: rate === null || rate === '' ? null : Number(rate) })
  }

  /**
   * Enregistre un encaissement.
   *
   * Les contrôles locaux évitent un aller-retour pour un refus prévisible ;
   * c'est le serveur qui écrit le règlement et recalcule le solde. Le
   * montant est plafonné au solde de son côté : un versement supérieur
   * produirait un solde négatif, qu'aucune caisse ne reconnaîtrait.
   */
  async function recordPayment(id, amount, method, reference = '') {
    if (!auth.allowed('payment.record')) return { ok: false, reason: 'forbidden' }

    const parcel = byId(id)
    if (!parcel) return { ok: false, reason: 'notFound' }

    const value = Number(amount)
    if (!Number.isFinite(value) || value <= 0) return { ok: false, reason: 'amount' }
    if (parcel.payment.balance <= 0) return { ok: false, reason: 'settled' }

    try {
      Object.assign(
        parcel,
        parcelFromApi(await parcelsApi.addPayment(id, { amount: value, method, reference })),
      )
      return { ok: true, parcel }
    } catch (error) {
      return { ok: false, reason: 'api', error }
    }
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
  async function updateTariffs(patch) {
    if (!auth.allowed('tariffs.edit')) return { ok: false, reason: 'forbidden' }

    const propose = {
      ...tariffs.value,
      ...patch,
      globalDiscountPercent: Math.min(100, Math.max(0, Number(patch.globalDiscountPercent ?? 0))),
    }

    /*
     * Le barème vit en base, pas dans le navigateur.
     *
     * Un tarif enregistré ici seulement ne s'appliquerait qu'aux colis
     * saisis sur CE poste : deux agents annonceraient deux prix pour le même
     * mètre cube, et personne ne saurait lequel fait foi.
     */
    try {
      const enregistre = await tariffsApi.save(propose)
      tariffs.value = { ...tariffs.value, ...enregistre }
      return { ok: true, tariffs: tariffs.value }
    } catch (error) {
      return { ok: false, reason: 'api', error }
    }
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
    statsFor,
    byStatus,
    byStatusFor,
    workQueues,
    workQueuesFor,
    inPeriod,
    measureByMode,
    amountByOrigin,
    volumeByMonth,
    recent,
    activity,
    createParcel,
    createParcelLocally,
    updateParcel,
    updateParcelLocally,
    assignContainer,
    removeParcel,
    addPhotos,
    removePhoto,
    updateStatus,
    previewBatch,
    applyBatch,
    setDiscount,
    setUnitRate,
    setManualTotal,
    clearManualTotal,
    recordPayment,
    updateTariffs,
    resolveScan,
    trackReference,
    lookupRecipient,
    loadAwaiting,
    load,
    loading,
    loadError,
    resetData,
  }
})
