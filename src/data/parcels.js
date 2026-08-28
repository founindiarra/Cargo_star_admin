/**
 * Jeu de démonstration : colis suivis individuellement.
 *
 * À ne pas confondre avec `PARCELS` de `data/shipments.js`, qui contient
 * les lignes du tableau de colisage d'un conteneur. Ici, chaque entrée est
 * un colis avec sa référence, son QR Code, son destinataire, sa
 * tarification et son solde — le même objet que dans l'application mobile.
 *
 * Comme pour les expéditions, tout sort d'un générateur à graine fixe :
 * deux rechargements donnent le même jeu, ce qui rend les captures et les
 * tests reproductibles.
 */

import { AGENCIES } from './agencies'
import { buildPayment, computePricing } from '@/lib/parcels'
import { STATUSES } from '@/lib/status'

/* ------------------------------------------------------------------ */
/*  Barème par défaut                                                  */
/* ------------------------------------------------------------------ */

/**
 * Tarifs d'origine, modifiables depuis l'écran « Barème » sans toucher au
 * code. `revision` s'incrémente à chaque enregistrement et se retrouve
 * dans la tarification de chaque colis : c'est ce qui permet, six mois
 * plus tard, d'expliquer un montant sans deviner quel tarif s'appliquait.
 */
export const DEFAULT_TARIFFS = {
  seaPerCbm: 285,
  groupagePerCbm: 320,
  airPerKg: 12.5,
  handlingFee: 15,
  globalDiscountPercent: 0,
  currency: 'USD',
  revision: 3,
  updatedAt: '2026-07-14T08:30:00.000Z',
  updatedBy: 'Foune Diarra',
}

/* ------------------------------------------------------------------ */
/*  Générateur déterministe                                            */
/* ------------------------------------------------------------------ */

function makeRandom(seed) {
  let state = seed >>> 0
  return function random() {
    state ^= state << 13
    state ^= state >>> 17
    state ^= state << 5
    return ((state >>> 0) % 100000) / 100000
  }
}

const random = makeRandom(20260824)

const pick = (list) => list[Math.floor(random() * list.length) % list.length]

function between(min, max, decimals = 0) {
  return Number((min + random() * (max - min)).toFixed(decimals))
}

function addDays(date, days) {
  const copy = new Date(date)
  copy.setDate(copy.getDate() + days)
  return copy.toISOString()
}

/* ------------------------------------------------------------------ */
/*  Vocabulaire                                                        */
/* ------------------------------------------------------------------ */

const TODAY = new Date('2026-08-22T09:00:00Z')

const PRODUCTS = [
  { fr: 'Cartons de prêt-à-porter', zh: '成衣纸箱' },
  { fr: 'Baskets — lot assorti', zh: '运动鞋 — 混装' },
  { fr: 'Pièces détachées moteur', zh: '发动机配件' },
  { fr: 'Réfrigérateurs 180 L', zh: '180 升冰箱' },
  { fr: 'Téléphones et accessoires', zh: '手机及配件' },
  { fr: 'Visserie et quincaillerie', zh: '螺丝五金' },
  { fr: 'Chaises pliantes', zh: '折叠椅' },
  { fr: 'Produits capillaires', zh: '护发产品' },
  { fr: 'Marmites en aluminium', zh: '铝锅' },
  { fr: 'Jouets en plastique', zh: '塑料玩具' },
  { fr: 'Tensiomètres', zh: '血压计' },
  { fr: 'Panneaux solaires 300 W', zh: '300 瓦太阳能板' },
  { fr: 'Groupe électrogène 2 kVA', zh: '2 千伏安发电机' },
  { fr: 'Tissus wax — pièces de 6 yards', zh: '蜡染布 — 6 码' },
]

/** Destinataires avec compte CARGO STAR : le colis rejoint leur espace. */
const ACCOUNTS = [
  { accountId: 'CS-CLI-0007', name: 'Kouassi Distribution', phone: '+225 07 08 44 21', email: 'contact@kouassi-distrib.ci', city: 'Abidjan', country: "Côte d'Ivoire" },
  { accountId: 'CS-CLI-0012', name: 'Traoré & Fils', phone: '+223 76 55 12 08', email: 'traore.fils@mail.ml', city: 'Bamako', country: 'Mali' },
  { accountId: 'CS-CLI-0019', name: 'Diallo Import', phone: '+221 77 412 60 33', email: 'diallo.import@orange.sn', city: 'Dakar', country: 'Sénégal' },
  { accountId: 'CS-CLI-0024', name: 'Moussa Tech Sarl', phone: '+223 66 21 47 90', email: 'moussa.tech@mail.ml', city: 'Bamako', country: 'Mali' },
  { accountId: 'CS-CLI-0031', name: 'Adjoua Cosmétiques', phone: '+225 05 44 12 76', email: 'adjoua.cosmetiques@gmail.com', city: 'Abidjan', country: "Côte d'Ivoire" },
  { accountId: 'CS-CLI-0038', name: 'Sow Électronique', phone: '+221 78 220 45 10', email: 'sow.elec@gmail.com', city: 'Dakar', country: 'Sénégal' },
  { accountId: 'CS-CLI-0045', name: 'Bamba Motors', phone: '+225 01 02 33 44', email: 'bamba.motors@yahoo.fr', city: 'Abidjan', country: "Côte d'Ivoire" },
]

/** Destinataires sans compte : ils reçoivent une référence de suivi. */
const GUESTS = [
  { name: 'Aminata Cissé', phone: '+225 07 55 90 12', city: 'Bouaké', country: "Côte d'Ivoire" },
  { name: 'Ibrahim Konaté', phone: '+223 70 44 18 62', city: 'Sikasso', country: 'Mali' },
  { name: 'Mame Fatou Ba', phone: '+221 70 611 34 08', city: 'Thiès', country: 'Sénégal' },
  { name: 'Yao Kouamé', phone: '+225 05 12 76 34', city: 'Yamoussoukro', country: "Côte d'Ivoire" },
  { name: 'Salif Coulibaly', phone: '+223 65 90 33 21', city: 'Ségou', country: 'Mali' },
]

const SENDERS = [
  'Guangzhou Yuanhe Trading',
  'Foshan Leyou Furniture',
  'Shunde Hardware Co.',
  'Istanbul Merter Tekstil',
  'Baiyun Electronics Ltd',
  'Nanhai Solar Industry',
]

const AGENTS = [
  'Li Wei',
  'Emre Yılmaz',
  "Kouassi N'Guessan",
  'Fatou Ndiaye',
  'Amadou Traoré',
  'Chen Hao',
]

const ORIGINS = AGENCIES.filter((a) => a.role === 'origine').map((a) => a.id)
const DESTINATIONS = AGENCIES.filter((a) => a.role === 'destination').map((a) => a.id)

/** Alphabet des références — sans I, O, 0 ni 1, comme sur le mobile. */
const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'

function reference(index) {
  let block = ''
  for (let i = 0; i < 6; i += 1) block += ALPHABET[Math.floor(random() * ALPHABET.length)]
  // L'index en suffixe garantit l'unicité même si le générateur repasse
  // deux fois par la même combinaison.
  return `CS-2026-${block.slice(0, 4)}${ALPHABET[index % ALPHABET.length]}${ALPHABET[(index * 7) % ALPHABET.length]}`
}

/* ------------------------------------------------------------------ */
/*  Construction                                                       */
/* ------------------------------------------------------------------ */

/** Décalage, en jours par rapport à la création, de chaque étape franchie. */
function buildEvents(status, createdAt, preparationSkipped, originAgencyId, destAgencyId, transit) {
  const cycle = preparationSkipped ? STATUSES.slice(1) : STATUSES
  const reached = cycle.slice(0, cycle.indexOf(status) + 1)

  const offsets = {
    preparation: 0,
    received: preparationSkipped ? 0 : 2,
    departed: 4,
    arrived: 4 + transit,
    collected: 4 + transit + Math.round(between(1, 9)),
  }

  return reached.map((step, index) => ({
    id: `evt-${step}-${index}`,
    status: step,
    date: addDays(createdAt, offsets[step]),
    recordedAt: addDays(createdAt, offsets[step]),
    // Les deux premières étapes se passent au départ, les suivantes à
    // l'arrivée : c'est l'agence qui constate qui signe l'événement.
    agencyId: step === 'departed' || step === 'preparation' || step === 'received' ? originAgencyId : destAgencyId,
    agentName: pick(AGENTS),
    note: step === 'arrived' ? 'Dédouanement effectué' : null,
    viaBatch: step === 'departed' && index % 3 === 0,
    viaScan: step === 'collected',
  }))
}

function buildParcels() {
  const parcels = []
  const TRANSIT = { mer: 42, groupage: 55, air: 6 }

  for (let i = 0; i < 96; i += 1) {
    const mode = i % 7 === 0 ? 'air' : i % 3 === 0 ? 'groupage' : 'mer'
    const transit = TRANSIT[mode]

    // Répartition au carré : beaucoup de colis récents, quelques anciens
    // déjà retirés. Une répartition linéaire donnerait autant de colis il
    // y a six mois qu'aujourd'hui, ce qu'aucune agence ne connaît.
    const progress = i / 95
    const ageDays = Math.round(-6 + 240 * progress * progress)
    const createdAt = addDays(TODAY, -ageDays)

    const preparationSkipped = i % 5 === 3

    let status
    if (ageDays < 0) status = preparationSkipped ? 'received' : 'preparation'
    else if (ageDays < 4) status = 'received'
    else if (ageDays < 4 + transit) status = 'departed'
    else if (ageDays < 4 + transit + 32) status = 'arrived'
    else status = 'collected'

    const product = pick(PRODUCTS)
    const hasAccount = i % 3 !== 1
    const account = pick(ACCOUNTS)
    const guest = pick(GUESTS)

    const recipient = hasAccount
      ? { kind: 'account', accountId: account.accountId, name: account.name, phone: account.phone, email: account.email, city: account.city, country: account.country }
      : { kind: 'guest', accountId: null, name: guest.name, phone: guest.phone, email: null, city: guest.city, country: guest.country }

    const originAgencyId = pick(ORIGINS)
    const destAgencyId = pick(DESTINATIONS)

    const cbm = mode === 'air' ? null : between(0.3, 7.5, 2)
    const weightKg = mode === 'air' ? between(4, 140, 1) : null

    // Une remise commerciale sur un colis sur onze : assez rare pour que
    // la ligne « remise » reste remarquable dans le détail du montant.
    const discounted = i % 11 === 5
    const pricing = computePricing({
      mode,
      cbm,
      weightKg,
      tariffs: DEFAULT_TARIFFS,
      discountPercent: discounted ? 10 : undefined,
      discountReason: discounted ? 'Client régulier — accord commercial' : undefined,
      computedBy: pick(AGENTS),
      now: createdAt,
    })

    /* — Encaissements : payé d'avance à l'expédition, soldé au retrait — */
    const entries = []
    const rank = STATUSES.indexOf(status)

    if (rank >= 2) {
      const first = Number((pricing.total * (i % 4 === 0 ? 1 : 0.5)).toFixed(2))
      entries.push({
        id: `pay-${i}-1`,
        amount: first,
        date: addDays(createdAt, 3),
        method: pick(['cash', 'mobile_money', 'transfer']),
        agentName: pick(AGENTS),
        reference: `RC-${String(1000 + i)}`,
      })
    }

    if (status === 'collected' && entries.length && entries[0].amount < pricing.total) {
      entries.push({
        id: `pay-${i}-2`,
        amount: Number((pricing.total - entries[0].amount).toFixed(2)),
        date: addDays(createdAt, 4 + transit + 3),
        method: pick(['cash', 'mobile_money']),
        agentName: pick(AGENTS),
        reference: `RC-${String(2000 + i)}`,
      })
    }

    const ref = reference(i)

    parcels.push({
      id: `col-${String(i + 1).padStart(4, '0')}`,
      reference: ref,
      // Sans compte, le destinataire n'a que ce code pour suivre son colis.
      trackingCode: ref,
      productName: product.fr,
      productNameZh: product.zh,
      description: `${product.fr} — ${pick(SENDERS)}`,
      quantity: Math.round(between(1, 42)),
      declaredCost: Math.round(between(80, 4200)),
      photos: [],
      recipient,
      senderName: pick(SENDERS),
      originAgencyId,
      destinationAgencyId: destAgencyId,
      mode,
      cbm,
      weightKg,
      status,
      preparationSkipped,
      events: buildEvents(status, createdAt, preparationSkipped, originAgencyId, destAgencyId, transit),
      pricing,
      payment: buildPayment(pricing.total, entries),
      // Le pas de 5 avec décalage balaie les 48 expéditions sans retomber
      // systématiquement sur les indices multiples de 4, qui sont ceux
      // laissés sans expédition.
      shipmentId: i % 4 === 0 ? null : `exp-${String(((i * 5 + 2) % 48) + 1).padStart(4, '0')}`,
      createdAt,
      createdBy: pick(AGENTS),
    })
  }

  return parcels
}

export const PARCEL_SEED = buildParcels()

/**
 * Alertes déjà parties vers l'application mobile pour les colis.
 * Chaque changement de statut en produit une : c'est l'exigence
 * « déclenchement automatique des alertes » du cahier des charges.
 */
export const PARCEL_NOTIFICATIONS = PARCEL_SEED.slice(0, 18).map((parcel, index) => ({
  id: `pntf-${String(index + 1).padStart(3, '0')}`,
  parcelId: parcel.id,
  reference: parcel.reference,
  status: parcel.status,
  sentAt: parcel.events[parcel.events.length - 1].date,
  channel: index % 4 === 0 ? 'push+sms' : 'push',
  recipient: parcel.recipient.name,
  delivered: index % 9 !== 0,
}))
