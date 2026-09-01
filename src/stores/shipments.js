import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

import { NOTIFICATIONS, PARCELS, SHIPMENTS } from '@/data/shipments'
import { isLate, isRegression, nextStatus, statusRank } from '@/lib/status'
import { normalize, sumBy } from '@/lib/format'
import { filterByPeriod } from '@/lib/period'
import { shipmentsApi } from '@/lib/api'
import { useAuthStore } from './auth'

/** Copie profonde d'un jeu de données — évite de muter les données d'origine. */
function clone(value) {
  return JSON.parse(JSON.stringify(value))
}

let sequence = 1000
const nextId = (prefix) => `${prefix}-${(sequence += 1)}`

/**
 * Expéditions, colisage et alertes.
 *
 * C'est le cœur métier du back-office : conteneurs et lots, lignes de
 * manifeste, changements de statut et alertes qui en découlent.
 * Tout est en mémoire — aucune requête réseau dans cette version.
 */
export const useShipmentsStore = defineStore('shipments', () => {
  const shipments = ref(clone(SHIPMENTS))
  const parcels = ref(clone(PARCELS))
  const notifications = ref(clone(NOTIFICATIONS))

  const auth = useAuthStore()

  /* ---------------------------------------------------------------- */
  /*  Lecture                                                          */
  /* ---------------------------------------------------------------- */

  /**
   * Expéditions que la session a le droit de voir.
   *
   * Un agent de Dakar voit les conteneurs qui partent vers Dakar comme ceux
   * qui en partent : c'est le cloisonnement par agence demandé au cahier
   * des charges, appliqué au départ comme à l'arrivée.
   */
  const visible = computed(() => {
    const scope = auth.scopedAgencies
    if (scope === null) return shipments.value

    return shipments.value.filter(
      (s) => scope.includes(s.originAgencyId) || scope.includes(s.destAgencyId),
    )
  })

  /* ---------------------------------------------------------------- */
  /*  Chargement depuis la base                                        */
  /* ---------------------------------------------------------------- */

  const loading = ref(false)
  const loadError = ref(null)
  const loadedAt = ref(null)

  /**
   * Expédition de l'API → expédition du Dashboard.
   *
   * Les deux vocabulaires diffèrent — `destinationAgencyId` d'un côté,
   * `destAgencyId` de l'autre — et c'est assumé : l'API parle le langage de
   * la base, l'interface celui de ses écrans. La traduction vit ici plutôt
   * que dispersée dans les vues.
   */
  function fromApi(row) {
    return {
      id: row.id,
      blNumber: row.blNumber,
      containerNumber: row.containerNumber ?? '',
      sealNumber: '',
      mode: row.mode,
      originAgencyId: row.originAgencyId,
      destAgencyId: row.destinationAgencyId,
      status: row.status,
      etd: row.etd,
      eta: row.eta,
      loadingDate: row.loadingDate,
      carrier: row.carrier ?? '',
      carrierName: row.carrierName ?? '',
      vessel: row.vessel ?? '',
      trackingUrl: row.trackingUrl ?? null,
      // Vrai tant que le conteneur peut encore recevoir des colis.
      open: Boolean(row.open),
      createdAt: row.createdAt,
      createdBy: row.createdBy ?? '',
      notes: '',
      parcelCount: row.parcelCount ?? 0,
      totalCbm: row.totalCbm ?? 0,
      totalAmount: row.totalAmount ?? 0,
      clientCount: row.parcelCount ?? 0,
      parcels: row.parcels ?? [],
      events: [],
    }
  }

  /**
   * Rapatrie les expéditions.
   *
   * Elles vivent en base, pas dans l'onglet : un conteneur créé sur un poste
   * doit être proposé au poste d'à côté au moment d'y rattacher un colis.
   */
  async function load({ force = false } = {}) {
    if (loading.value) return
    if (!force && loadedAt.value && Date.now() - loadedAt.value < 15000) return

    loading.value = true
    loadError.value = null

    try {
      shipments.value = (await shipmentsApi.list()).map(fromApi)
      loadedAt.value = Date.now()
    } catch (error) {
      loadError.value = error
    } finally {
      loading.value = false
    }
  }

  /**
   * Les conteneurs encore chargeables — ceux qui ne sont pas partis.
   *
   * C'est la liste que propose le formulaire d'enregistrement d'un colis.
   * Y déverser l'historique complet ferait dérouler des centaines de
   * conteneurs arrivés depuis des mois pour atteindre celui d'aujourd'hui.
   */
  const openShipments = computed(() =>
    shipments.value.filter((shipment) => shipment.open ?? ['preparation', 'received'].includes(shipment.status)),
  )

  function byId(id) {
    return shipments.value.find((s) => s.id === id) ?? null
  }

  function linesOf(shipmentId) {
    return parcels.value.filter((line) => line.shipmentId === shipmentId)
  }

  /**
   * Recherche et filtres combinés.
   * La recherche porte sur le connaissement, le conteneur et les clients :
   * ce sont les trois entrées que les équipes utilisent réellement.
   */
  function search({ query = '', status = '', mode = '', agencyId = '' } = {}) {
    const needle = normalize(query)

    return visible.value.filter((shipment) => {
      if (status && shipment.status !== status) return false
      if (mode && shipment.mode !== mode) return false
      if (agencyId && shipment.originAgencyId !== agencyId && shipment.destAgencyId !== agencyId) {
        return false
      }
      if (!needle) return true

      if (normalize(shipment.blNumber).includes(needle)) return true
      if (normalize(shipment.containerNumber).includes(needle)) return true
      if (normalize(shipment.vessel).includes(needle)) return true
      if (normalize(shipment.carrier).includes(needle)) return true

      // Recherche par client : elle passe par les lignes de colisage.
      return linesOf(shipment.id).some((line) => normalize(line.clientName).includes(needle))
    })
  }

  /* ---------------------------------------------------------------- */
  /*  Statistiques du tableau de bord                                  */
  /* ---------------------------------------------------------------- */

  /**
   * Expéditions visibles tombant dans une plage de dates.
   *
   * La date retenue est celle de création, la même règle que pour les
   * colis : un conteneur en préparation dont le chargement est prévu le
   * mois prochain doit compter dans le mois où on l'a ouvert, sinon il
   * n'apparaît nulle part tant qu'il n'est pas parti.
   *
   * Une plage vide rend la liste entière — les écrans sans sélecteur de
   * période ne changent pas de comportement.
   */
  function inPeriod(range) {
    return filterByPeriod(visible.value, range, (shipment) => shipment.createdAt)
  }

  /**
   * Calculées sur une liste et non sur `visible`, pour que le tableau de
   * bord puisse les redemander sur une période sans que la formule existe
   * en deux exemplaires.
   */
  function statsOf(list) {
    const active = list.filter((s) => s.status !== 'collected')
    const lines = parcels.value.filter((line) => list.some((s) => s.id === line.shipmentId))

    return {
      total: list.length,
      active: active.length,
      late: list.filter((s) => isLate(s)).length,
      volume: Number(sumBy(list, 'totalCbm').toFixed(1)),
      amount: sumBy(list, 'totalAmount'),
      parcelLines: lines.length,
      clients: new Set(lines.map((line) => line.clientName)).size,
    }
  }

  const stats = computed(() => statsOf(visible.value))

  /** Les mêmes chiffres, bornés à une période. */
  function statsFor(range) {
    return statsOf(inPeriod(range))
  }

  function byStatusOf(list) {
    const counts = {}
    for (const shipment of list) {
      counts[shipment.status] = (counts[shipment.status] ?? 0) + 1
    }
    return counts
  }

  /** Nombre d'expéditions par statut, dans l'ordre du cycle de vie. */
  const byStatus = computed(() => byStatusOf(visible.value))

  function byStatusFor(range) {
    return byStatusOf(inPeriod(range))
  }

  function volumeByModeOf(list) {
    const totals = {}
    for (const shipment of list) {
      totals[shipment.mode] = (totals[shipment.mode] ?? 0) + shipment.totalCbm
    }
    return totals
  }

  /** Volume cumulé par mode de transport. */
  const volumeByMode = computed(() => volumeByModeOf(visible.value))

  function volumeByModeFor(range) {
    return volumeByModeOf(inPeriod(range))
  }

  function openByOriginOf(list) {
    const totals = {}
    for (const shipment of list) {
      if (shipment.status === 'collected') continue
      totals[shipment.originAgencyId] = (totals[shipment.originAgencyId] ?? 0) + 1
    }
    return totals
  }

  /** Expéditions ouvertes par agence de départ. */
  const openByOrigin = computed(() => openByOriginOf(visible.value))

  function openByOriginFor(range) {
    return openByOriginOf(inPeriod(range))
  }

  /**
   * Volume expédié mois par mois, sur les huit derniers mois.
   * Le mois de référence est la date de chargement : c'est elle qui marque
   * le départ effectif de la marchandise.
   */
  const volumeByMonth = computed(() => {
    const months = []
    const now = new Date()

    for (let offset = 7; offset >= 0; offset -= 1) {
      const date = new Date(now.getFullYear(), now.getMonth() - offset, 1)
      months.push({ key: `${date.getFullYear()}-${date.getMonth()}`, date, value: 0 })
    }

    for (const shipment of visible.value) {
      const etd = new Date(shipment.etd)
      const key = `${etd.getFullYear()}-${etd.getMonth()}`
      const bucket = months.find((month) => month.key === key)
      if (bucket) bucket.value += shipment.totalCbm
    }

    return months.map((month) => ({ ...month, value: Number(month.value.toFixed(1)) }))
  })

  /** Expéditions en retard, la plus urgente en tête. */
  const lateShipments = computed(() =>
    visible.value
      .filter((s) => isLate(s))
      .sort((a, b) => new Date(a.eta) - new Date(b.eta)),
  )

  const recentShipments = computed(() =>
    [...visible.value].sort((a, b) => new Date(b.createdAt) - new Date(a.createdAt)).slice(0, 6),
  )

  /* ---------------------------------------------------------------- */
  /*  Écriture                                                         */
  /* ---------------------------------------------------------------- */

  /**
   * Crée une expédition.
   *
   * Elle naît en base, jamais dans le navigateur seul : un conteneur connu
   * du seul poste qui l'a saisi ne pourrait pas recevoir les colis
   * enregistrés ailleurs, ce qui est précisément à quoi il sert.
   */
  async function createShipment(input) {
    if (!auth.allowed('shipment.create')) return { ok: false, reason: 'forbidden' }

    try {
      const shipment = fromApi(await shipmentsApi.create(input))
      shipments.value.unshift(shipment)
      return { ok: true, shipment }
    } catch (error) {
      return { ok: false, reason: 'api', error }
    }
  }



  /**
   * Modifie une expédition.
   *
   * Le serveur redescend le conteneur et l'armateur sur les colis déjà
   * chargés : corriger un numéro mal saisi sans cela laisserait quarante
   * colis pointer vers un conteneur qui n'existe pas.
   */
  async function updateShipment(id, patch) {
    if (!auth.allowed('shipment.edit')) return { ok: false, reason: 'forbidden' }

    const shipment = byId(id)
    if (!shipment) return { ok: false, reason: 'notFound' }

    try {
      Object.assign(shipment, fromApi(await shipmentsApi.update(id, patch)))
      return { ok: true, shipment }
    } catch (error) {
      return { ok: false, reason: 'api', error }
    }
  }



  /**
   * Supprime une expédition.
   *
   * Le serveur refuse tant qu'un colis y est rattaché, et son message dit
   * combien il faut en détacher. C'est plus utile qu'un bouton grisé, qui
   * laisserait deviner pourquoi.
   */
  async function deleteShipment(id) {
    if (!auth.allowed('shipment.delete')) return { ok: false, reason: 'forbidden' }

    try {
      await shipmentsApi.remove(id)
      shipments.value = shipments.value.filter((shipment) => shipment.id !== id)
      return { ok: true }
    } catch (error) {
      return { ok: false, reason: 'api', error }
    }
  }



  /** Recalcule les totaux d'une expédition depuis ses lignes. */
  function recompute(shipmentId) {
    const shipment = byId(shipmentId)
    if (!shipment) return

    const lines = linesOf(shipmentId)
    shipment.parcelCount = lines.length
    shipment.totalCbm = Number(sumBy(lines, 'cbm').toFixed(2))
    shipment.totalAmount = sumBy(lines, 'amount')
    shipment.clientCount = new Set(lines.map((line) => line.clientName)).size
  }

  function addLines(shipmentId, lines) {
    const shipment = byId(shipmentId)
    if (!shipment) return 0

    const existing = linesOf(shipmentId).length

    const prepared = lines.map((line, index) => ({
      id: nextId('lig'),
      shipmentId,
      baleNumber: line.baleNumber || `B${String(existing + index + 1).padStart(3, '0')}`,
      blNumber: shipment.blNumber,
      natureFr: line.natureFr ?? '',
      natureZh: line.natureZh ?? '',
      quantity: Number(line.quantity) || 0,
      unit: line.unit || 'CTN',
      cbm: Number(line.cbm) || 0,
      amount: Number(line.amount) || 0,
      clientName: line.clientName ?? '',
      clientPhone: line.clientPhone ?? '',
    }))

    parcels.value.push(...prepared)
    recompute(shipmentId)

    return prepared.length
  }

  function updateLine(lineId, patch) {
    const line = parcels.value.find((l) => l.id === lineId)
    if (!line) return

    Object.assign(line, patch)
    recompute(line.shipmentId)
  }

  function removeLine(lineId) {
    const line = parcels.value.find((l) => l.id === lineId)
    if (!line) return

    const shipmentId = line.shipmentId
    parcels.value = parcels.value.filter((l) => l.id !== lineId)
    recompute(shipmentId)
  }

  /* ---------------------------------------------------------------- */
  /*  Statuts et alertes                                               */
  /* ---------------------------------------------------------------- */

  /**
   * Change le statut d'une expédition et déclenche l'alerte mobile.
   *
   * Un retour en arrière est refusé : c'est presque toujours une erreur de
   * manipulation, et l'alerte partie chez le client ne se rattrape pas.
   */
  /**
   * Pose une étape sur l'expédition — et sur tous ses colis.
   *
   * Un conteneur part, arrive et se dédouane d'un bloc : ses quarante colis
   * franchissent la même étape au même instant. C'est le SERVEUR qui les
   * fait avancer, en une requête : quarante allers-retours prendraient une
   * minute et laisseraient le conteneur à moitié avancé si la connexion
   * lâche en chemin.
   *
   * « Retiré » ne descend jamais. Un conteneur arrivé n'est pas un conteneur
   * vidé : les clients viennent chercher leur carton l'un après l'autre, sur
   * des jours, chacun avec sa date et la personne qui l'emporte.
   */
  async function setStatus(shipmentId, status, { force = false } = {}) {
    const shipment = byId(shipmentId)
    if (!shipment) return { ok: false, reason: 'notFound' }
    if (shipment.status === status) return { ok: false, reason: 'unchanged' }
    if (!force && isRegression(shipment.status, status)) {
      return { ok: false, reason: 'regression' }
    }

    let resultat
    try {
      resultat = await shipmentsApi.setStatus(shipmentId, { status })
    } catch (error) {
      return { ok: false, reason: 'api', error }
    }

    if (resultat.shipment) Object.assign(shipment, fromApi(resultat.shipment))

    const alert = {
      id: nextId('ntf'),
      shipmentId,
      blNumber: shipment.blNumber,
      status,
      sentAt: new Date().toISOString(),
      channel: 'push',
      recipients: resultat.applied.length,
      delivered: true,
    }
    notifications.value.unshift(alert)

    return {
      ok: true,
      alert,
      recipients: resultat.applied.length,
      applied: resultat.applied,
      refused: resultat.refused,
      message: resultat.message,
    }
  }



  /**
   * Mise à jour groupée.
   *
   * `target` vaut soit un statut explicite, soit 'next' pour faire avancer
   * chaque expédition d'une étape — un lot mélange souvent des expéditions
   * qui ne sont pas au même point.
   */
  function applyBatch(ids, target) {
    const applied = []
    const skipped = []
    let alerts = 0
    let recipients = 0

    for (const id of ids) {
      const shipment = byId(id)
      if (!shipment) continue

      const status = target === 'next' ? nextStatus(shipment.status) : target
      if (!status) {
        skipped.push({ id, blNumber: shipment.blNumber, reason: 'delivered' })
        continue
      }

      const result = setStatus(id, status)
      if (result.ok) {
        applied.push({ id, blNumber: shipment.blNumber, status })
        alerts += 1
        recipients += result.recipients
      } else {
        skipped.push({ id, blNumber: shipment.blNumber, reason: result.reason })
      }
    }

    return { applied, skipped, alerts, recipients }
  }

  /** Prévisualise un lot sans rien modifier — utilisé avant confirmation. */
  function previewBatch(ids, target) {
    const willApply = []
    const willSkip = []
    let recipients = 0

    for (const id of ids) {
      const shipment = byId(id)
      if (!shipment) continue

      const status = target === 'next' ? nextStatus(shipment.status) : target

      if (!status || status === shipment.status || isRegression(shipment.status, status)) {
        willSkip.push(shipment)
        continue
      }

      willApply.push({ shipment, status })
      recipients += shipment.clientCount
    }

    return { willApply, willSkip, recipients }
  }

  function resetData() {
    shipments.value = clone(SHIPMENTS)
    parcels.value = clone(PARCELS)
    notifications.value = clone(NOTIFICATIONS)
  }

  return {
    shipments,
    parcels,
    notifications,
    visible,
    byId,
    load,
    loading,
    loadError,
    openShipments,
    linesOf,
    search,
    stats,
    statsFor,
    byStatus,
    byStatusFor,
    volumeByMode,
    volumeByModeFor,
    openByOrigin,
    openByOriginFor,
    inPeriod,
    volumeByMonth,
    lateShipments,
    recentShipments,
    createShipment,
    updateShipment,
    deleteShipment,
    addLines,
    updateLine,
    removeLine,
    setStatus,
    applyBatch,
    previewBatch,
    resetData,
  }
})
