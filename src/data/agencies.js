/**
 * Réseau CARGO STAR — les agences du cahier des charges.
 *
 * Les agences « origine » chargent les conteneurs (Chine, Turquie),
 * les agences « destination » les reçoivent et les dédouanent
 * (Afrique de l'Ouest). C'est cette distinction qui pilote les
 * autorisations : un agent d'Abidjan ne prépare pas un départ de Foshan.
 */

export const AGENCIES = [
  {
    id: 'foshan',
    name: 'CARGO STAR Foshan',
    country: 'Chine',
    countryCode: 'CN',
    city: 'Foshan',
    role: 'origine',
    address: 'Lecong International Logistics Park, Shunde, Guangdong 528315',
    phone: '+86 757 8888 1204',
    email: 'foshan@cargostar.com',
    manager: 'Li Wei',
    timezone: 'UTC+8',
    active: true,
  },
  {
    id: 'guangzhou',
    name: 'CARGO STAR Guangzhou',
    country: 'Chine',
    countryCode: 'CN',
    city: 'Guangzhou',
    role: 'origine',
    address: 'Baiyun District, Guangzhou, Guangdong 510440',
    phone: '+86 20 8630 5511',
    email: 'guangzhou@cargostar.com',
    manager: 'Chen Hao',
    timezone: 'UTC+8',
    active: true,
  },
  {
    id: 'istanbul',
    name: 'CARGO STAR Istanbul',
    country: 'Turquie',
    countryCode: 'TR',
    city: 'Istanbul',
    role: 'origine',
    address: 'Merter, Güngören, 34173 Istanbul',
    phone: '+90 212 637 20 84',
    email: 'istanbul@cargostar.com',
    manager: 'Emre Yılmaz',
    timezone: 'UTC+3',
    active: true,
  },
  {
    id: 'abidjan',
    name: 'CARGO STAR Abidjan',
    country: "Côte d'Ivoire",
    countryCode: 'CI',
    city: 'Abidjan',
    role: 'destination',
    address: 'Zone portuaire, Treichville, Abidjan',
    phone: '+225 07 08 44 21',
    email: 'abidjan@cargostar.com',
    manager: "Kouassi N'Guessan",
    timezone: 'UTC+0',
    active: true,
  },
  {
    id: 'bamako',
    name: 'CARGO STAR Bamako',
    country: 'Mali',
    countryCode: 'ML',
    city: 'Bamako',
    role: 'destination',
    address: 'Quartier du Fleuve, Bamako',
    phone: '+223 76 55 12 08',
    email: 'bamako@cargostar.com',
    manager: 'Amadou Traoré',
    timezone: 'UTC+0',
    active: true,
  },
  {
    id: 'dakar',
    name: 'CARGO STAR Dakar',
    country: 'Sénégal',
    countryCode: 'SN',
    city: 'Dakar',
    role: 'destination',
    address: 'Port autonome de Dakar, Môle 8',
    phone: '+221 77 412 60 33',
    email: 'dakar@cargostar.com',
    manager: 'Fatou Ndiaye',
    timezone: 'UTC+0',
    active: true,
  },
]

export function agencyById(id) {
  return AGENCIES.find((agency) => agency.id === id)
}

export function agencyLabel(id) {
  const agency = agencyById(id)
  return agency ? `${agency.city} · ${agency.country}` : '—'
}

/**
 * Listes par rôle, utilisées par les sélecteurs de départ et d'arrivée.
 *
 * Ce sont des tableaux, pas des fonctions : une bonne dizaine d'écrans les
 * importent déjà sous cette forme. `syncRoleLists()` les remplit sur place
 * (`splice`) plutôt que de les réaffecter — remplacer le tableau laisserait
 * les modules importateurs sur l'ancienne référence, et l'agence créée à
 * l'instant n'apparaîtrait nulle part.
 *
 * Une agence désactivée sort des sélecteurs : on n'ouvre plus de départ
 * depuis un site fermé. Elle reste dans `AGENCIES`, donc les colis et les
 * expéditions déjà passés par elle continuent d'afficher son nom.
 */
export const ORIGIN_AGENCIES = []
export const DESTINATION_AGENCIES = []

export function syncRoleLists() {
  ORIGIN_AGENCIES.splice(
    0,
    ORIGIN_AGENCIES.length,
    ...AGENCIES.filter((agency) => agency.role === 'origine' && agency.active !== false),
  )
  DESTINATION_AGENCIES.splice(
    0,
    DESTINATION_AGENCIES.length,
    ...AGENCIES.filter((agency) => agency.role === 'destination' && agency.active !== false),
  )
}

syncRoleLists()

/** Copie figée du jeu de départ, pour la réinitialisation des données. */
export const AGENCY_SEED = JSON.parse(JSON.stringify(AGENCIES))
