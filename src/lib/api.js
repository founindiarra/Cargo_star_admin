/**
 * Client HTTP de l'API du Dashboard Web.
 *
 * Une seule porte de sortie vers le réseau : tout ce qui parle au serveur
 * passe par ici. Les vues et les stores n'appellent jamais `fetch`
 * directement — c'est ce qui permet de changer l'adresse de l'API, la
 * gestion du jeton ou la forme des erreurs en un seul endroit.
 *
 * L'API vit dans `api-cargo/api_web/`, sur le serveur. Le Dashboard ne
 * contient aucun code serveur : il ne fait qu'appeler celui-là.
 *
 *   Dashboard Web (Vue 3)  →  api-cargo/api_web  →  MySQL
 *
 * Adresse réglée dans `.env` :
 *   VITE_API_URL=https://api-cargo.aeemci-ce.ci/api_web
 */

const BASE = String(
  import.meta.env.VITE_API_URL ?? 'https://api-cargo.aeemci-ce.ci/api_web',
).replace(/\/+$/, '')

/**
 * Certains hébergements mutualisés bloquent PUT, PATCH et DELETE. Mettre
 * `VITE_API_METHOD_OVERRIDE=1` dans `.env` fait alors passer ces verbes en
 * POST accompagné de `_method` — l'API les accepte des deux façons.
 */
const OVERRIDE_METHODS = String(import.meta.env.VITE_API_METHOD_OVERRIDE ?? '') === '1'

const ACCESS_KEY = 'cargostar.access_token'
const REFRESH_KEY = 'cargostar.refresh_token'

/* ------------------------------------------------------------------ */
/*  Jetons                                                             */
/* ------------------------------------------------------------------ */

function read(key) {
  try {
    return localStorage.getItem(key) ?? ''
  } catch {
    // Navigation privée, stockage bloqué : la session dure l'onglet.
    return ''
  }
}

function write(key, value) {
  try {
    if (value) localStorage.setItem(key, value)
    else localStorage.removeItem(key)
  } catch {
    /* sans stockage, on continue en mémoire */
  }
}

let accessToken = read(ACCESS_KEY)
let refreshToken = read(REFRESH_KEY)

export function setTokens(tokens) {
  accessToken = tokens?.access_token ?? ''
  refreshToken = tokens?.refresh_token ?? ''
  write(ACCESS_KEY, accessToken)
  write(REFRESH_KEY, refreshToken)
}

export function clearTokens() {
  setTokens(null)
}

export function hasToken() {
  return Boolean(accessToken)
}

/* ------------------------------------------------------------------ */
/*  Erreurs                                                            */
/* ------------------------------------------------------------------ */

/**
 * Erreur d'API normalisée.
 *
 * `code` est celui renvoyé par le serveur — `validation`, `forbidden`,
 * `self`, `lastAdmin`, `notFound`, `non_authentifie` — ou l'un des codes
 * locaux ci-dessous. `errors` porte les messages champ par champ d'un 422.
 */
export class ApiError extends Error {
  constructor({ code, message, errors = null, status = 0 }) {
    super(message)
    this.name = 'ApiError'
    this.code = code
    this.errors = errors
    this.status = status
  }
}

/** Vrai si l'API n'a pas répondu du tout — réseau coupé, serveur éteint. */
export function isOffline(error) {
  return error instanceof ApiError && error.code === 'offline'
}

/* ------------------------------------------------------------------ */
/*  Requêtes                                                           */
/* ------------------------------------------------------------------ */

/**
 * Construit l'URL.
 *
 * La route voyage dans `?route=` plutôt que dans le chemin : cette forme
 * fonctionne partout, y compris sur un hébergement où la réécriture d'URL
 * n'est pas active. L'API accepte les deux, mais celle-ci ne dépend de rien.
 */
function url(path, query) {
  const target = new URL(`${BASE}/index.php`)
  target.searchParams.set('route', String(path).replace(/^\/+/, ''))

  for (const [key, value] of Object.entries(query ?? {})) {
    if (value !== undefined && value !== null && value !== '') {
      target.searchParams.set(key, String(value))
    }
  }

  return target.toString()
}

async function send(path, { method = 'GET', query, body, form, auth = true } = {}) {
  let httpMethod = method
  const params = { ...(query ?? {}) }

  if (OVERRIDE_METHODS && ['PUT', 'PATCH', 'DELETE'].includes(method)) {
    params._method = method
    httpMethod = 'POST'
  }

  const headers = {
    Accept: 'application/json',
    // L'API journalise l'origine de chaque écriture : c'est ce qui permet
    // de voir, depuis l'application Mobile, qu'un geste vient d'ici.
    'X-Cargo-Source': 'web',
  }
  // Un corps `FormData` ne prend PAS d'en-tête de type : le navigateur écrit
  // lui-même `multipart/form-data; boundary=…`, et le lui imposer produirait
  // un corps que le serveur ne saurait pas redécouper.
  if (body !== undefined) headers['Content-Type'] = 'application/json'
  if (auth && accessToken) headers.Authorization = `Bearer ${accessToken}`

  let response
  try {
    response = await fetch(url(path, params), {
      method: httpMethod,
      headers,
      body: form ?? (body === undefined ? undefined : JSON.stringify(body)),
    })
  } catch {
    // Une panne réseau et une erreur applicative n'appellent pas la même
    // réaction : la première se réessaie, la seconde se corrige.
    throw new ApiError({
      code: 'offline',
      message: "L'API est injoignable. Vérifiez votre connexion ou l'adresse du serveur.",
    })
  }

  const text = await response.text()
  let payload = null
  try {
    payload = text ? JSON.parse(text) : null
  } catch {
    // Le serveur a répondu autre chose que du JSON — une page d'erreur de
    // l'hébergeur, le plus souvent. Le début de la réponse en dit plus long
    // qu'un « erreur inattendue ».
    throw new ApiError({
      code: 'reponse_illisible',
      message:
        `L'API n'a pas renvoyé de JSON (HTTP ${response.status}). ` +
        `Vérifiez l'adresse : ${BASE}/index.php`,
      status: response.status,
    })
  }

  if (!response.ok || payload?.success === false) {
    throw new ApiError({
      code: payload?.code ?? (response.ok ? 'error' : `http_${response.status}`),
      message: payload?.message ?? `Erreur ${response.status}.`,
      errors: payload?.errors ?? null,
      status: response.status,
    })
  }

  return payload ?? { success: true, data: null, meta: null }
}

/**
 * Requête authentifiée avec renouvellement automatique.
 *
 * Un jeton d'accès expire au bout de vingt-quatre heures. Plutôt que de
 * renvoyer l'utilisateur à l'écran de connexion au milieu d'une saisie, on
 * tente une fois le renouvellement avec le jeton long, puis on rejoue la
 * requête. Un seul essai : si le renouvellement échoue, la session est
 * réellement finie.
 */
let renewal = null

async function withRenewal(path, options) {
  try {
    return await send(path, options)
  } catch (error) {
    const expired =
      error instanceof ApiError && (error.status === 401 || error.code === 'non_authentifie')
    if (!expired || !refreshToken || options?.auth === false) throw error

    // Plusieurs requêtes peuvent expirer en même temps : elles partagent le
    // même renouvellement, sinon la première invaliderait le jeton des autres.
    renewal ??= send('auth/refresh', {
      method: 'POST',
      body: { refresh_token: refreshToken },
      auth: false,
    })
      .then((payload) => {
        setTokens(payload.data?.tokens)
        return payload
      })
      .catch((cause) => {
        clearTokens()
        throw cause
      })
      .finally(() => {
        renewal = null
      })

    await renewal
    return send(path, options)
  }
}

export const api = {
  get: (path, query) => withRenewal(path, { method: 'GET', query }),
  post: (path, body, query) => withRenewal(path, { method: 'POST', body, query }),
  put: (path, body, query) => withRenewal(path, { method: 'PUT', body, query }),
  patch: (path, body, query) => withRenewal(path, { method: 'PATCH', body, query }),
  del: (path, query) => withRenewal(path, { method: 'DELETE', query }),
  /** Envoi de fichiers — le corps est un `FormData`, pas du JSON. */
  upload: (path, formData) => withRenewal(path, { method: 'POST', form: formData }),
  /** Appel sans jeton — connexion. */
  anon: (path, body) => send(path, { method: 'POST', body, auth: false }),
  /** Adresse effective, utile pour un message de diagnostic. */
  baseUrl: () => BASE,
}

/* ------------------------------------------------------------------ */
/*  Traduction des comptes                                             */
/* ------------------------------------------------------------------ */

/**
 * Compte de l'API → compte du Dashboard.
 *
 * Les deux vocabulaires diffèrent (`nom`/`lastName`, `agence`/`agencyId`) et
 * c'est assumé : l'API parle le langage de la base, l'interface celui de ses
 * écrans. La traduction vit ici, dans les deux sens, plutôt que dispersée
 * dans les vues.
 */
export function toUser(row) {
  if (!row) return null

  return {
    // L'identifiant est ramené en chaîne : la base compte en entiers, le
    // Dashboard compare des chaînes, et « 12 » ≠ 12 aurait fait échouer
    // toutes les comparaisons silencieusement.
    id: String(row.id),
    firstName: row.prenom ?? '',
    lastName: row.nom ?? '',
    name: row.nom_complet || `${row.prenom ?? ''} ${row.nom ?? ''}`.trim(),
    username: row.username ?? '',
    email: row.email ?? '',
    phone: row.telephone ?? '',
    role: row.role,
    agencyId: row.agence ?? '',
    status: row.statut,
    // Droits effectifs calculés par le serveur : le rôle plus ce qui a été
    // accordé individuellement.
    permissions: Array.isArray(row.permissions) ? row.permissions : [],
    extraPermissions: Array.isArray(row.permissions_sup) ? row.permissions_sup : [],
    // Le code d'accès entrepôt ne sort jamais de la base : on sait
    // seulement s'il existe.
    hasAccessCode: Boolean(row.a_code_acces),
    accessCode: '',
    notes: row.notes ?? '',
    country: row.pays ?? '',
    city: row.ville ?? '',
    language: row.langue ?? 'fr',
    createdAt: row.created_at ?? null,
    updatedAt: row.updated_at ?? null,
    lastLogin: row.derniere_connexion ?? null,
  }
}

/** Compte du Dashboard → charge utile de l'API. */
export function toPayload(input) {
  const payload = {}
  const map = {
    lastName: 'nom',
    firstName: 'prenom',
    username: 'username',
    email: 'email',
    phone: 'telephone',
    role: 'role',
    agencyId: 'agence',
    status: 'statut',
    accessCode: 'code_acces',
    notes: 'notes',
    password: 'password',
    country: 'pays',
    city: 'ville',
    language: 'langue',
  }

  for (const [source, target] of Object.entries(map)) {
    if (input[source] !== undefined) payload[target] = input[source]
  }

  if (input.extraPermissions !== undefined) payload.permissions = input.extraPermissions

  return payload
}

/**
 * Erreurs de validation de l'API → erreurs par champ du formulaire.
 * Le serveur nomme les colonnes, le formulaire nomme ses champs.
 */
const FIELD_BY_COLUMN = {
  nom: 'lastName',
  prenom: 'firstName',
  username: 'username',
  email: 'email',
  telephone: 'phone',
  role: 'role',
  agence: 'agencyId',
  statut: 'status',
  code_acces: 'accessCode',
  password: 'password',
}

export function toFieldErrors(errors) {
  const mapped = {}
  for (const [column, message] of Object.entries(errors ?? {})) {
    if (message) mapped[FIELD_BY_COLUMN[column] ?? column] = message
  }
  return mapped
}

/* ------------------------------------------------------------------ */
/*  Armateurs et volet maritime                                        */
/* ------------------------------------------------------------------ */

/**
 * Ces points d'entrée sont ceux que l'application Mobile appelle déjà : ce
 * sont les MÊMES lignes de la MÊME base. Un conteneur saisi ici apparaît
 * sur le téléphone de l'agent et dans l'espace du client, et
 * réciproquement — il n'y a pas de copie à synchroniser.
 *
 * L'en-tête `X-Cargo-Source` inscrit l'origine de chaque écriture dans le
 * journal : c'est ce qui permet de voir, depuis le téléphone, qu'un geste
 * vient du Dashboard Web.
 */

/** Armateur de l'API → armateur du Dashboard. */
export function toCarrier(row) {
  if (!row) return null

  return {
    id: String(row.id),
    name: row.nom ?? '',
    code: row.code ?? '',
    // Contient `{conteneur}` : c'est le gabarit, pas une adresse finie.
    trackingUrl: row.tracking_url ?? '',
    priority: Boolean(row.prioritaire),
    active: row.actif === undefined ? true : Boolean(row.actif),
  }
}

/** Volet maritime d'un colis, tel que le rend l'API commune. */
export function toShipping(row) {
  if (!row) return null

  return {
    carrier: row.carrier ?? null,
    carrierName: row.carrierName ?? null,
    containerNumber: row.containerNumber ?? null,
    /** Arrivée ANNONCÉE par l'armateur */
    eta: row.eta ?? null,
    etaSource: row.etaSource ?? null,
    /** Arrivée RÉELLE constatée à quai */
    arrivedAt: row.arrivedAt ?? null,
    trackingUrl: row.trackingUrl ?? null,
  }
}

/**
 * L'adresse de suivi d'un conteneur chez un armateur donné.
 *
 * Le gabarit vient du serveur ; on n'y insère que le numéro. La composer
 * ici permet de proposer un autre armateur que celui enregistré sans un
 * aller-retour au serveur.
 */
export function carrierTrackingUrl(carrier, container) {
  if (!carrier?.trackingUrl || !container) return null
  return carrier.trackingUrl.replace('{conteneur}', encodeURIComponent(String(container).trim()))
}

export const carriersApi = {
  /** Les armateurs actifs — le menu proposé à l'agent comme au client. */
  async list() {
    const payload = await api.get('armateurs')
    return (payload.data ?? []).map(toCarrier)
  },

  /**
   * Enregistre un armateur.
   *
   * `tracking_url` doit contenir `{conteneur}` — le serveur le refuse
   * sinon, et il a raison : sans le repère, le bouton du client ouvrirait
   * la page d'accueil de l'armateur au lieu de la fiche de SON conteneur.
   */
  async create(input) {
    const payload = await api.post('armateurs', {
      nom: input.name,
      code: input.code || undefined,
      tracking_url: input.trackingUrl,
      prioritaire: Boolean(input.priority),
    })
    return toCarrier(payload.data)
  },

  /**
   * Corrige un armateur, ou le retire du menu (`active: false`).
   *
   * Retrait et non suppression : les colis déjà partis chez lui gardent
   * son nom et son lien de suivi.
   */
  async update(id, input) {
    const body = {}
    if (input.name !== undefined) body.nom = input.name
    if (input.code !== undefined) body.code = input.code
    if (input.trackingUrl !== undefined) body.tracking_url = input.trackingUrl
    if (input.priority !== undefined) body.prioritaire = input.priority
    if (input.active !== undefined) body.actif = input.active

    const payload = await api.patch(`armateurs/${id}`, body)
    return toCarrier(payload.data)
  },
}

export const shippingApi = {
  /** Volet maritime d'un colis : armateur, conteneur, les deux dates. */
  async tracking(parcelId) {
    const payload = await api.get(`colis/${parcelId}/suivi`)
    const data = payload.data ?? {}

    return {
      reference: data.reference ?? '',
      status: data.statut ?? null,
      carrier: data.armateur ? toCarrier({ ...data.armateur, tracking_url: '' }) : null,
      containerNumber: data.conteneur ?? null,
      eta: data.eta ?? null,
      etaSource: data.eta_source ?? null,
      arrivedAt: data.arrivee_reelle ?? null,
      trackingUrl: data.tracking_url ?? null,
      /** Nulle tant qu'aucune API armateur n'est souscrite */
      position: data.position ?? null,
      positionUnavailable: data.position_indisponible ?? null,
    }
  },

  /**
   * Rattache un colis à un conteneur — armateur, numéro, et les DEUX dates
   * d'arrivée.
   *
   * Les deux dates ne se confondent jamais : celle que l'armateur annonce
   * bouge au gré des retards, celle qu'on constate ne bouge plus. C'est
   * leur écart qui renseigne le client.
   */
  async setTransport(parcelId, input) {
    const payload = await api.patch(`colis/${parcelId}/transport`, {
      armateur: input.carrier ?? '',
      conteneur: input.containerNumber ?? '',
      eta: input.eta ?? '',
      arrivee_reelle: input.arrivedAt ?? '',
    })
    return payload.data ?? null
  },
}

/* ------------------------------------------------------------------ */
/*  Colis                                                              */
/* ------------------------------------------------------------------ */

/**
 * Les colis vivent en base, pas dans le navigateur.
 *
 * C'est ce qui fait que deux agents au même comptoir voient la même liste,
 * qu'un colis enregistré sur le téléphone apparaît ici, et qu'une saisie ne
 * disparaît pas avec l'onglet qui l'a créée.
 */
export const parcelsApi = {
  /** Liste paginée. L'API joint ses compteurs à la page. */
  async list(params = {}) {
    const payload = await api.get('colis', {
      search: params.search,
      statut: params.status,
      mode: params.mode,
      agence: params.agencyId,
      paiement: params.payment,
      expedition: params.shipmentId,
      sort: params.sort,
      page: params.page ?? 1,
      per_page: params.perPage ?? 100,
    })

    return {
      parcels: payload.data ?? [],
      pagination: payload.meta?.pagination ?? null,
      stats: payload.meta?.stats ?? null,
    }
  },

  /** Les colis annoncés par les clients, que l'agent doit réceptionner. */
  async awaiting() {
    const payload = await api.get('colis', { statut: 'awaiting', per_page: 100 })
    return payload.data ?? []
  },

  async find(id) {
    const payload = await api.get(`colis/${id}`)
    return payload.data ?? null
  },

  async create(input) {
    const payload = await api.post('colis', toParcelPayload(input))
    return payload.data ?? null
  },

  /**
   * Modifie un colis.
   *
   * Seuls les champs présents dans `input` partent. L'API n'écrit que ce
   * qu'elle reçoit : un formulaire qui ne touche pas au volume ne risque
   * donc pas de le remettre à zéro en chemin, ni de faire repartir la
   * tarification sans raison.
   */
  async update(id, input) {
    const payload = await api.patch(`colis/${id}`, toParcelPayload(input))
    return payload.data ?? null
  },

  /**
   * Pose une étape sur le colis.
   *
   * `collectedBy` n'a de sens qu'au retrait : c'est la personne qui EMPORTE
   * le colis, pas l'agent qui enregistre le geste. Confondre les deux
   * rendrait la trace inutile le jour où l'on cherche à qui la marchandise
   * a été remise.
   */
  async setStatus(id, { status, date, note, collectedBy, viaScan, viaBatch } = {}) {
    const payload = await api.patch(`colis/${id}/statut`, {
      statut: status,
      date: date ?? '',
      note: note ?? '',
      retire_par: collectedBy ?? '',
      scan: Boolean(viaScan),
      lot: Boolean(viaBatch),
    })
    return payload.data ?? null
  },

  /** Encaissement. Le serveur recalcule solde et statut de règlement. */
  async addPayment(id, { amount, method, reference, note } = {}) {
    const payload = await api.post(`colis/${id}/paiement`, {
      montant: amount,
      moyen: method,
      reference: reference ?? '',
      note: note ?? '',
    })
    return payload.data ?? null
  },

  /**
   * Remise, prix imposé, tarif négocié.
   *
   * Les trois leviers passent par le même point d'entrée parce qu'ils
   * produisent une seule et même chose : une nouvelle tarification, motivée.
   * Un champ absent laisse la valeur en place — vider le tarif négocié
   * demande de l'envoyer explicitement vide.
   */
  async setPricing(id, { reason, discountPercent, manualTotal, unitRate } = {}) {
    const body = { motif: reason }

    if (discountPercent !== undefined) body.remise = discountPercent
    if (manualTotal !== undefined) body.prix_force = manualTotal
    if (unitRate !== undefined) body.tarif_unitaire = unitRate === null ? '' : unitRate

    const payload = await api.patch(`colis/${id}/tarification`, body)
    return payload.data ?? null
  },

  /** Traitement par lot : la même étape posée sur plusieurs colis. */
  async batch(ids, { status, note } = {}) {
    const payload = await api.post('colis/lot', {
      colis: ids,
      statut: status,
      note: note ?? '',
    })

    return {
      applied: payload.data?.appliques ?? [],
      refused: payload.data?.refuses ?? [],
      message: payload.message ?? '',
    }
  },

  /**
   * Attribue le même conteneur à plusieurs colis d'un coup.
   *
   * Un colis hors périmètre n'interrompt pas les autres : il revient dans
   * `refuses`. Un empotage à moitié fait est plus utile qu'un empotage
   * annulé pour une ligne fautive.
   */
  async assignContainer(ids, input) {
    const payload = await api.post('colis/conteneur', {
      colis: ids,
      armateur: input.carrier,
      conteneur: input.containerNumber,
      etd: input.etd ?? '',
    })

    return {
      applied: payload.data?.appliques ?? [],
      refused: payload.data?.refuses ?? [],
      container: payload.data?.conteneur ?? '',
      message: payload.message ?? '',
    }
  },

  /**
   * Retire un colis de l'exploitation.
   *
   * Le motif voyage en paramètre d'URL et non dans un corps : une requête
   * DELETE porteuse d'un corps est mal relayée par certains serveurs
   * mutualisés, et le motif se perdrait en route — or c'est précisément lui
   * qu'on relira six mois plus tard pour comprendre.
   */
  async remove(id, reason) {
    const payload = await api.del(`colis/${id}`, { motif: reason ?? '' })
    return payload.data ?? null
  },
}

/**
 * Colis du Dashboard → charge utile de l'API.
 *
 * Une propriété absente de l'objet reçu reste absente de l'envoi : c'est ce
 * qui distingue « ne touche pas à ce champ » de « vide ce champ », deux
 * intentions qu'un `undefined` transformé en `null` confondrait.
 */
function toParcelPayload(input) {
  const champs = [
    'productName',
    'description',
    'quantity',
    'declaredCost',
    'photos',
    'senderName',
    'recipient',
    'originAgencyId',
    'destinationAgencyId',
    'destinationCity',
    'transferFee',
    'transferNote',
    'carrier',
    'containerNumber',
    'etd',
    'mode',
    'cbm',
    'weightKg',
    'preparationSkipped',
    'shipmentId',
  ]

  const payload = {}
  for (const champ of champs) {
    if (input[champ] !== undefined) payload[champ] = input[champ]
  }

  // Les photos voyagent en adresses, jamais en images : le champ accepte
  // les deux formes ({ url } ou la chaîne nue) et n'envoie que l'adresse.
  if (Array.isArray(payload.photos)) {
    payload.photos = payload.photos
      .map((photo) => (typeof photo === 'string' ? photo : photo?.url))
      .filter(Boolean)
  }

  return payload
}

/* ------------------------------------------------------------------ */
/*  Expéditions                                                        */
/* ------------------------------------------------------------------ */

/**
 * Les conteneurs.
 *
 * Une expédition commande ses colis : la faire partir ou arriver fait
 * partir ou arriver les quarante cartons qu'elle transporte. Le serveur
 * s'en charge en une requête — voir `setStatus` — parce que quarante
 * allers-retours prendraient une minute et laisseraient le conteneur à
 * moitié avancé si la connexion lâche en chemin.
 */
export const shipmentsApi = {
  /**
   * Liste des expéditions.
   *
   * `open: true` ne rend que les conteneurs pas encore partis : c'est ce
   * que propose le formulaire d'enregistrement d'un colis. Dérouler
   * l'historique complet pour trouver celui qu'on charge aujourd'hui serait
   * une corvée qui grandit chaque mois.
   */
  async list({ open = false, status = '', search = '' } = {}) {
    const payload = await api.get('expeditions', {
      ouvertes: open ? 1 : undefined,
      statut: status || undefined,
      search: search || undefined,
    })
    return payload.data ?? []
  },

  async find(id) {
    const payload = await api.get(`expeditions/${id}`)
    return payload.data ?? null
  },

  async create(input) {
    const payload = await api.post('expeditions', toShipmentPayload(input))
    return payload.data ?? null
  },

  async update(id, input) {
    const payload = await api.patch(`expeditions/${id}`, toShipmentPayload(input))
    return payload.data ?? null
  },

  /**
   * Supprime une expédition.
   *
   * Le serveur refuse dès qu'un colis y est rattaché : effacer le conteneur
   * laisserait ces colis pointer vers un identifiant qui ne désigne plus
   * rien. Son message dit combien de colis détacher d'abord.
   */
  async remove(id) {
    const payload = await api.del(`expeditions/${id}`)
    return payload.data ?? null
  },

  /**
   * Pose une étape sur l'expédition, et sur tous ses colis.
   *
   * « Retiré » fait exception et ne descend pas : un conteneur arrivé n'est
   * pas un conteneur vidé, et les clients viennent chercher leur carton
   * l'un après l'autre.
   */
  async setStatus(id, { status, date } = {}) {
    const payload = await api.patch(`expeditions/${id}/statut`, {
      statut: status,
      date: date ?? '',
    })

    return {
      shipment: payload.data?.shipment ?? null,
      applied: payload.data?.appliques ?? [],
      refused: payload.data?.refuses ?? [],
      message: payload.message ?? '',
    }
  },
}

/** Expédition du Dashboard → charge utile de l'API. */
function toShipmentPayload(input) {
  const champs = [
    'blNumber',
    'containerNumber',
    'carrier',
    'vessel',
    'mode',
    'originAgencyId',
    'destinationAgencyId',
    'loadingDate',
    'etd',
    'eta',
  ]

  const payload = {}
  for (const champ of champs) {
    if (input[champ] !== undefined) payload[champ] = input[champ]
  }

  return payload
}

/* ------------------------------------------------------------------ */
/*  Annuaire des destinataires                                         */
/* ------------------------------------------------------------------ */

/**
 * Retrouve un destinataire par son numéro de téléphone.
 *
 * L'agent au comptoir a un numéro dicté à voix haute, pas un nom
 * orthographié. Le serveur compare les numéros réduits à leurs chiffres,
 * indicatif retiré, pour que « +225 07 01 03 40 » et « 07010340 » désignent
 * le même abonné.
 */
export const clientsApi = {
  async search(query) {
    const payload = await api.get('clients', { q: query ?? '' })
    return payload.data ?? []
  },

  async create(input) {
    const payload = await api.post('clients', {
      nom: input.lastName ?? '',
      prenom: input.firstName ?? '',
      telephone: input.phone ?? '',
      email: input.email ?? '',
      ville: input.city ?? '',
      pays: input.country ?? '',
    })
    return payload.data ?? null
  },
}

/* ------------------------------------------------------------------ */
/*  Comptes clients                                                    */
/* ------------------------------------------------------------------ */

/**
 * Les clients qui se sont inscrits sur l'application.
 *
 * À ne pas confondre avec `clientsApi`, juste au-dessus : celui-là sert
 * l'ANNUAIRE du comptoir — « à quel nom correspond ce numéro », consulté
 * cent fois par jour au moment d'enregistrer un colis. Celui-ci répond à
 * une question commerciale — qui s'est inscrit, qui revient, qui doit de
 * l'argent — et il est consulté une fois le matin.
 *
 * Deux questions différentes, deux points d'entrée, deux formes de réponse.
 * Les fondre en un seul aurait fait un objet qui répond mal aux deux.
 */
export const clientAccountsApi = {
  async list(filters = {}) {
    const payload = await api.get('clients/comptes', {
      recherche: filters.query ?? '',
      statut: filters.status ?? '',
      tri: filters.sort ?? 'recent',
      // Le « jamais connecté » est un filtre à part : c'est la liste des
      // gens qu'on veut rappeler, pas un tri.
      jamais: filters.neverLoggedIn ? '1' : '',
    })

    return { rows: payload.data ?? [], summary: payload.meta ?? {} }
  },
}

/* ------------------------------------------------------------------ */
/*  Réclamations                                                       */
/* ------------------------------------------------------------------ */

/**
 * La file des réclamations et son traitement.
 *
 * Le dépôt se fait depuis l'application du client ; le Dashboard ne fait
 * que lire et répondre — d'où l'absence de `create` ici. Un agent qui
 * saisirait une réclamation à la place du client écrirait ses propres mots
 * dans la bouche de quelqu'un d'autre, et c'est exactement ce qu'une
 * réclamation écrite doit éviter.
 */
export const claimsApi = {
  async list(filters = {}) {
    const payload = await api.get('reclamations', {
      statut: filters.status ?? '',
      sujet: filters.subject ?? '',
      recherche: filters.query ?? '',
    })

    return { rows: payload.data ?? [], meta: payload.meta ?? {} }
  },

  async find(id) {
    const payload = await api.get(`reclamations/${id}`)
    return payload.data ?? null
  },

  /** Répondre, changer l'état, ou les deux — le serveur exige l'un des deux. */
  async update(id, input) {
    const payload = await api.patch(`reclamations/${id}`, {
      reponse: input.response ?? '',
      statut: input.status ?? '',
    })
    return payload.data ?? null
  },
}

/* ------------------------------------------------------------------ */
/*  Photos                                                             */
/* ------------------------------------------------------------------ */

/**
 * Dépose les photos sur le serveur et rend leurs adresses.
 *
 * Ce sont ces adresses que le colis stocke. Une `data:` URL — l'image
 * entière encodée dans la fiche — alourdissait chaque lecture de la liste du
 * poids de toutes les photos, y compris quand personne ne les regarde.
 */
export const uploadApi = {
  async photos(files) {
    const form = new FormData()
    for (const file of files) form.append('photos[]', file, file.name)

    const payload = await api.upload('fichiers', form)
    return payload.data?.photos ?? []
  },
}

/* ------------------------------------------------------------------ */
/*  Barème                                                             */
/* ------------------------------------------------------------------ */

/**
 * Le barème est en base, pas dans le navigateur.
 *
 * Un tarif au mètre cube saisi sur un poste doit s'appliquer au colis
 * enregistré sur le poste d'à côté, et sur le téléphone de l'agent. Le garder
 * en local aurait donné autant de barèmes que de navigateurs.
 */
export const tariffsApi = {
  async current() {
    const payload = await api.get('tarifs')
    return payload.data ?? null
  },

  async save(input) {
    const payload = await api.put('tarifs', {
      seaPerCbm: input.seaPerCbm,
      groupagePerCbm: input.groupagePerCbm,
      airPerKg: input.airPerKg,
      globalDiscountPercent: input.globalDiscountPercent,
      currency: input.currency,
    })
    return payload.data ?? null
  },
}
