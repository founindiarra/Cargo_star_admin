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

async function send(path, { method = 'GET', query, body, auth = true } = {}) {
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
  if (body !== undefined) headers['Content-Type'] = 'application/json'
  if (auth && accessToken) headers.Authorization = `Bearer ${accessToken}`

  let response
  try {
    response = await fetch(url(path, params), {
      method: httpMethod,
      headers,
      body: body === undefined ? undefined : JSON.stringify(body),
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

/**
 * Les colis annoncés par les clients depuis leur espace.
 *
 * Ils naissent au statut « À recevoir » et vivent en base, pas dans le jeu
 * local du Dashboard. Sans ce rapatriement, l'agent qui doit les
 * réceptionner ne les verrait nulle part.
 */
export const parcelsApi = {
  async awaiting() {
    const payload = await api.get('colis', { statut: 'awaiting', per_page: 100 })
    return payload.data ?? []
  },
}
