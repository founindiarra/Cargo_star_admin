/**
 * Jeu de démonstration : expéditions et lignes de colisage.
 *
 * Les données sont produites par un générateur à graine fixe. Deux
 * rechargements donnent exactement le même jeu, ce qui rend les captures
 * d'écran et les tests reproductibles — un `Math.random()` nu rendrait
 * chaque session différente.
 */

import { AGENCIES } from './agencies'
import { STATUSES } from '@/lib/status'

/* ------------------------------------------------------------------ */
/*  Générateur déterministe                                            */
/* ------------------------------------------------------------------ */

function makeRandom(seed) {
  let state = seed >>> 0
  return function random() {
    // xorshift32 — court, sans dépendance, suffisant pour du jeu d'essai
    state ^= state << 13
    state ^= state >>> 17
    state ^= state << 5
    return ((state >>> 0) % 100000) / 100000
  }
}

const random = makeRandom(20260822)

function pick(list) {
  return list[Math.floor(random() * list.length) % list.length]
}

function between(min, max, decimals = 0) {
  const value = min + random() * (max - min)
  return Number(value.toFixed(decimals))
}

function addDays(date, days) {
  const copy = new Date(date)
  copy.setDate(copy.getDate() + days)
  return copy.toISOString()
}

/* ------------------------------------------------------------------ */
/*  Vocabulaire métier                                                 */
/* ------------------------------------------------------------------ */

/** Nature de la marchandise, bilingue — le manifeste est lu des deux côtés. */
const GOODS = [
  { fr: 'Textile — prêt-à-porter', zh: '纺织品 — 成衣' },
  { fr: 'Chaussures', zh: '鞋类' },
  { fr: 'Pièces détachées auto', zh: '汽车配件' },
  { fr: 'Électroménager', zh: '家用电器' },
  { fr: 'Téléphonie et accessoires', zh: '手机及配件' },
  { fr: 'Quincaillerie', zh: '五金件' },
  { fr: 'Mobilier démonté', zh: '拆装家具' },
  { fr: 'Cosmétiques', zh: '化妆品' },
  { fr: 'Ustensiles de cuisine', zh: '厨房用具' },
  { fr: 'Jouets', zh: '玩具' },
  { fr: 'Matériel médical', zh: '医疗器械' },
  { fr: 'Panneaux solaires', zh: '太阳能板' },
]

const CARRIERS = ['Maersk', 'CMA CGM', 'MSC', 'COSCO', 'Turkish Cargo', 'Ethiopian Cargo']
const VESSELS = ['MV Nala', 'MV Sahel Star', 'MV Atlantic Dawn', 'MV Bosphorus', 'MV Guangdong']
const UNITS = ['CTN', 'PCS', 'PKG', 'BOX']

const CLIENTS = [
  { name: 'Kouassi Distribution', phone: '+225 07 08 44 21' },
  { name: 'Traoré & Fils', phone: '+223 76 55 12 08' },
  { name: 'Diallo Import', phone: '+221 77 412 60 33' },
  { name: 'Moussa Tech Sarl', phone: '+223 66 21 47 90' },
  { name: 'Adjoua Cosmétiques', phone: '+225 05 44 12 76' },
  { name: 'Sow Électronique', phone: '+221 78 220 45 10' },
  { name: 'Bamba Motors', phone: '+225 01 02 33 44' },
  { name: 'Ndiaye Textiles', phone: '+221 76 908 11 23' },
]

const ORIGINS = AGENCIES.filter((a) => a.role === 'origine').map((a) => a.id)
const DESTINATIONS = AGENCIES.filter((a) => a.role === 'destination').map((a) => a.id)

/* ------------------------------------------------------------------ */
/*  Construction                                                       */
/* ------------------------------------------------------------------ */

const TODAY = new Date('2026-08-22T09:00:00Z')

/** Durée de transit indicative, en jours, selon le mode. */
const TRANSIT_DAYS = { mer: 42, groupage: 55, air: 6 }

function buildEvents(status, etd, mode) {
  // On reconstitue l'historique : chaque étape franchie a laissé une trace.
  const reached = STATUSES.slice(0, STATUSES.indexOf(status) + 1)
  const total = TRANSIT_DAYS[mode]
  const offsets = {
    preparation: -8,
    received: -2,
    departed: 0,
    arrived: total - 2,
    collected: total + 4,
  }

  return reached.map((step) => ({
    status: step,
    date: addDays(etd, offsets[step]),
    agent: pick(['Li Wei', 'Emre Yılmaz', "Kouassi N'Guessan", 'Fatou Ndiaye', 'Amadou Traoré']),
    note: step === 'arrived' ? 'Déclaration en douane validée' : null,
  }))
}

function buildParcels(shipment, count) {
  const lines = []

  for (let i = 0; i < count; i += 1) {
    const goods = pick(GOODS)
    const client = pick(CLIENTS)
    const unit = pick(UNITS)
    const quantity = between(4, 180)
    const cbm = between(0.4, 6.5, 2)

    lines.push({
      id: `${shipment.id}-L${String(i + 1).padStart(3, '0')}`,
      shipmentId: shipment.id,
      baleNumber: `B${String(i + 1).padStart(3, '0')}`,
      blNumber: shipment.blNumber,
      natureFr: goods.fr,
      natureZh: goods.zh,
      quantity,
      unit,
      cbm,
      // Le groupage se facture au volume, l'aérien au poids : les montants
      // suivent donc des ordres de grandeur différents.
      amount: Number((cbm * (shipment.mode === 'air' ? 210 : 128) + quantity * 0.6).toFixed(0)),
      clientName: client.name,
      clientPhone: client.phone,
    })
  }

  return lines
}

function buildShipments() {
  const shipments = []
  const parcels = []

  for (let i = 0; i < 48; i += 1) {
    const mode = i % 7 === 0 ? 'air' : i % 3 === 0 ? 'groupage' : 'mer'
    const originAgencyId = pick(ORIGINS)
    const destAgencyId = pick(DESTINATIONS)

    // Les départs s'étalent sur neuf mois, avec une progression au carré :
    // beaucoup d'expéditions récentes, quelques anciennes déjà livrées.
    // Une répartition linéaire donnerait autant de conteneurs il y a huit
    // mois qu'aujourd'hui, ce qu'aucune agence ne connaît.
    const progress = i / 47
    const departedDaysAgo = Math.round(-25 + 265 * progress * progress)
    const etd = addDays(TODAY, -departedDaysAgo)
    const transit = TRANSIT_DAYS[mode]
    const eta = addDays(etd, transit)

    let status
    if (departedDaysAgo < -4) status = 'preparation'
    else if (departedDaysAgo < 0) status = 'received'
    else if (departedDaysAgo < transit) status = 'departed'
    else if (departedDaysAgo < transit + 9) status = 'arrived'
    else status = 'collected'

    // Quelques conteneurs en retard : sans eux, l'écran « expéditions à
    // surveiller » et l'état d'alerte rouge ne se voient jamais, alors
    // qu'ils sont au cœur du travail des équipes.
    const delayed = i % 11 === 4 && (status === 'departed' || status === 'arrived')
    const arrival = delayed ? addDays(TODAY, -Math.round(between(2, 14))) : eta

    const reference = String(i + 1).padStart(4, '0')

    const shipment = {
      id: `exp-${reference}`,
      blNumber: `BL-CS-2026-${reference}`,
      containerNumber:
        mode === 'air'
          ? `AWB-${between(100, 999)}-${between(10000000, 99999999)}`
          : `CSLU${between(1000000, 9999999)}`,
      sealNumber: `SL-${between(100000, 999999)}`,
      mode,
      originAgencyId,
      destAgencyId,
      status,
      etd,
      eta: arrival,
      carrier: mode === 'air' ? pick(['Turkish Cargo', 'Ethiopian Cargo']) : pick(CARRIERS),
      vessel: mode === 'air' ? `Vol ${pick(['TK', 'ET'])}${between(100, 899)}` : pick(VESSELS),
      createdAt: addDays(etd, -12),
      createdBy: pick(['Li Wei', 'Emre Yılmaz']),
      notes: '',
    }

    const lineCount = mode === 'air' ? Math.round(between(3, 9)) : Math.round(between(8, 26))
    const lines = buildParcels(shipment, lineCount)

    shipment.parcelCount = lines.length
    shipment.totalCbm = Number(lines.reduce((sum, line) => sum + line.cbm, 0).toFixed(2))
    shipment.totalAmount = lines.reduce((sum, line) => sum + line.amount, 0)
    shipment.clientCount = new Set(lines.map((line) => line.clientName)).size
    shipment.events = buildEvents(status, etd, mode)

    shipments.push(shipment)
    parcels.push(...lines)
  }

  return { shipments, parcels }
}

const built = buildShipments()

export const SHIPMENTS = built.shipments
export const PARCELS = built.parcels

/**
 * Journal des alertes déjà parties vers l'application mobile.
 * Chaque changement de statut en produit une : c'est l'exigence
 * « déclenchement automatique des alertes » du cahier des charges.
 */
export const NOTIFICATIONS = SHIPMENTS.slice(0, 14).map((shipment, index) => ({
  id: `ntf-${String(index + 1).padStart(3, '0')}`,
  shipmentId: shipment.id,
  blNumber: shipment.blNumber,
  status: shipment.status,
  sentAt: shipment.events[shipment.events.length - 1].date,
  channel: index % 4 === 0 ? 'push+sms' : 'push',
  recipients: shipment.clientCount,
  delivered: index % 9 !== 0,
}))
