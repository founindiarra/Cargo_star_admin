import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

import { NOTIFICATIONS, PARCELS, SHIPMENTS } from '@/data/shipments'
import { isLate, isRegression, nextStatus, statusRank } from '@/lib/status'
import { normalize, sumBy } from '@/lib/format'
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

  const stats = computed(() => {
    const list = visible.value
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
  })

  /** Nombre d'expéditions par statut, dans l'ordre du cycle de vie. */
  const byStatus = computed(() => {
    const counts = {}
    for (const shipment of visible.value) {
      counts[shipment.status] = (counts[shipment.status] ?? 0) + 1
    }
    return counts
  })

  /** Volume cumulé par mode de transport. */
  const volumeByMode = computed(() => {
    const totals = {}
    for (const shipment of visible.value) {
      totals[shipment.mode] = (totals[shipment.mode] ?? 0) + shipment.totalCbm
    }
    return totals
  })

  /** Expéditions ouvertes par agence de départ. */
  const openByOrigin = computed(() => {
    const totals = {}
    for (const shipment of visible.value) {
      if (shipment.status === 'collected') continue
      totals[shipment.originAgencyId] = (totals[shipment.originAgencyId] ?? 0) + 1
    }
    return totals
  })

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

  function createShipment(input) {
    const shipment = {
      id: nextId('exp'),
      blNumber: input.blNumber,
      containerNumber: input.containerNumber ?? '',
      sealNumber: input.sealNumber ?? '',
      mode: input.mode ?? 'mer',
      originAgencyId: input.originAgencyId,
      destAgencyId: input.destAgencyId,
      status: 'preparation',
      etd: input.etd,
      eta: input.eta,
      carrier: input.carrier ?? '',
      vessel: input.vessel ?? '',
      createdAt: new Date().toISOString(),
      createdBy: auth.user?.name ?? 'Système',
      notes: input.notes ?? '',
      parcelCount: 0,
      totalCbm: 0,
      totalAmount: 0,
      clientCount: 0,
      events: [
        {
          status: 'preparation',
          date: new Date().toISOString(),
          agent: auth.user?.name ?? 'Système',
          note: null,
        },
      ],
    }

    shipments.value.unshift(shipment)
    return shipment
  }

  function updateShipment(id, patch) {
    const shipment = byId(id)
    if (!shipment) return null

    Object.assign(shipment, patch)
    return shipment
  }

  function deleteShipment(id) {
    shipments.value = shipments.value.filter((s) => s.id !== id)
    parcels.value = parcels.value.filter((line) => line.shipmentId !== id)
    notifications.value = notifications.value.filter((n) => n.shipmentId !== id)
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
  function setStatus(shipmentId, status, { force = false } = {}) {
    const shipment = byId(shipmentId)
    if (!shipment) return { ok: false, reason: 'notFound' }
    if (shipment.status === status) return { ok: false, reason: 'unchanged' }
    if (!force && isRegression(shipment.status, status)) {
      return { ok: false, reason: 'regression' }
    }

    shipment.status = status
    shipment.events = [
      ...shipment.events,
      {
        status,
        date: new Date().toISOString(),
        agent: auth.user?.name ?? 'Système',
        note: null,
      },
    ].sort((a, b) => statusRank(a.status) - statusRank(b.status))

    const alert = {
      id: nextId('ntf'),
      shipmentId,
      blNumber: shipment.blNumber,
      status,
      sentAt: new Date().toISOString(),
      channel: 'push',
      recipients: shipment.clientCount,
      delivered: true,
    }
    notifications.value.unshift(alert)

    return { ok: true, alert, recipients: shipment.clientCount }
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
    linesOf,
    search,
    stats,
    byStatus,
    volumeByMode,
    openByOrigin,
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
