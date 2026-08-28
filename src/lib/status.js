/**
 * Cycle de vie CARGO STAR — cinq étapes, partagées par les colis et les
 * expéditions.
 *
 * Ce cycle est celui de l'application mobile (`types/parcel.ts`), où une
 * expédition suit exactement le même parcours qu'un colis. Le back-office
 * s'aligne dessus : un colis scanné à Foshan et le même colis consulté
 * depuis le téléphone d'un client doivent afficher le même mot.
 *
 *  1. preparation — facultative : sautée lorsque l'agence ne prépare pas.
 *  2. received    — pris en charge à l'entrepôt, envoi programmable.
 *  3. departed    — départ confirmé depuis la Chine / la Turquie.
 *  4. arrived     — arrivé dans la ville de destination.
 *  5. collected   — remis au destinataire.
 *
 * L'ordre compte : il définit la progression, sert au tri, et interdit les
 * retours en arrière involontaires lors d'une mise à jour par lot.
 */

export const STATUSES = ['preparation', 'received', 'departed', 'arrived', 'collected']

/** Alias de lecture — le mobile nomme cette constante LIFECYCLE. */
export const LIFECYCLE = STATUSES

/**
 * Étape zéro : « À recevoir ».
 *
 * Elle n'appartient qu'aux colis annoncés par un client depuis son espace :
 * il dit ce qu'il a commandé, le colis existe dans son suivi, mais rien
 * n'est encore entre nos mains. L'agent le fait passer en « Réception »
 * quand il le constate à l'entrepôt.
 *
 * Elle est tenue HORS de `STATUSES` volontairement : cette constante-là est
 * la frise, celle qui s'affiche sur chaque fiche, et y ajouter « À
 * recevoir » afficherait une sixième pastille grise sur TOUS les colis, y
 * compris ceux déposés en agence qui n'ont jamais été à recevoir. Les
 * expéditions, qui partagent le même cycle, en hériteraient aussi.
 *
 * `ALL_STATUSES` sert là où il faut ÉNUMÉRER les états possibles : les
 * filtres et les compteurs. Miroir de `Lifecycle::allStatuses()` côté
 * serveur et de `ALL_STATUSES` côté mobile.
 */
export const AWAITING_STATUS = 'awaiting'

export const ALL_STATUSES = [AWAITING_STATUS, ...STATUSES]

/** Première étape obligatoire, lorsque la préparation est sautée. */
export const FIRST_MANDATORY_STATUS = 'received'

/** Dernière étape : le colis est sorti du circuit. */
export const FINAL_STATUS = 'collected'

/**
 * Cycle effectif d'un colis. Sauter la préparation ne masque pas une
 * étape : elle disparaît réellement du parcours, et la progression se
 * calcule alors sur quatre étapes.
 */
export function lifecycleFor(preparationSkipped = false, declaredByClient = false) {
  const cycle = preparationSkipped ? STATUSES.slice(1) : STATUSES

  // L'étape zéro ne s'insère que pour les colis annoncés par un client.
  return declaredByClient ? [AWAITING_STATUS, ...cycle] : cycle
}

/**
 * Équivalences avec l'ancien vocabulaire du back-office
 * (préparation / en mer / port / dédouané / livré).
 *
 * Elles servent à relire sans perte un jeu de données, un export ou une
 * URL enregistrés avant l'alignement sur le mobile. `port` et `dedouane`
 * tombent tous deux sur `arrived` : ce sont deux moments de l'arrivée à
 * destination, que le cycle mobile ne distingue pas.
 */
export const LEGACY_STATUS = {
  en_mer: 'departed',
  port: 'arrived',
  dedouane: 'arrived',
  livre: 'collected',
}

/** Ramène un statut, ancien ou nouveau, dans le vocabulaire courant. */
export function normalizeStatus(status) {
  if (STATUSES.includes(status) || status === AWAITING_STATUS) return status
  return LEGACY_STATUS[status] ?? null
}

/** Rang d'un statut dans le cycle — sert au tri et aux comparaisons. */
export function statusRank(status) {
  // « À recevoir » précède tout le reste : c'est l'étape zéro. Sans ce cas,
  // `indexOf` rendrait -1 et le statut tomberait avec les inconnus, en fin
  // de tri, alors qu'il ouvre le parcours.
  if (normalizeStatus(status) === AWAITING_STATUS) return -1

  const index = STATUSES.indexOf(normalizeStatus(status))
  return index === -1 ? 99 : index
}

/**
 * Étape suivante du cycle, ou null si le colis est retiré.
 * C'est ce que propose par défaut la mise à jour par lot.
 */
export function nextStatus(status) {
  /*
   * Un colis « À recevoir » a une suite, même s'il ne figure pas dans
   * `STATUSES` : il attend précisément d'être constaté à l'entrepôt. Sans
   * ce cas, aucune action ne serait proposée et le colis annoncé resterait
   * bloqué là pour toujours.
   *
   * C'est bien « Réception » et non « Préparation » : la préparation est
   * facultative, et un colis qui arrive de Chine est d'abord reçu.
   */
  if (normalizeStatus(status) === AWAITING_STATUS) return FIRST_MANDATORY_STATUS

  const index = STATUSES.indexOf(normalizeStatus(status))
  if (index === -1 || index >= STATUSES.length - 1) return null
  return STATUSES[index + 1]
}

/** Vrai si passer de `from` à `to` fait reculer l'expédition. */
export function isRegression(from, to) {
  return statusRank(to) < statusRank(from)
}

/**
 * Avancement de 0 à 1 dans le cycle effectif.
 * Sur un colis dont la préparation a été sautée, le cycle ne compte que
 * quatre étapes : la barre doit être pleine au retrait, pas à 80 %.
 */
export function statusProgress(status, preparationSkipped = false) {
  const cycle = lifecycleFor(preparationSkipped)
  const index = cycle.indexOf(normalizeStatus(status))
  return index < 0 ? 0 : (index + 1) / cycle.length
}

/**
 * Variable CSS portant la couleur du statut.
 * La rampe est ordinale — une seule teinte, clarté croissante avec
 * l'avancement — parce qu'un statut est une progression, pas une identité.
 */
export function statusColorVar(status) {
  return `var(--status-${normalizeStatus(status) ?? 'preparation'})`
}

/** Clé de traduction du libellé. */
export function statusLabelKey(status) {
  return `status.${normalizeStatus(status) ?? 'preparation'}`
}

/** Clé de traduction de l'action agent correspondant à l'étape. */
export function statusActionKey(status) {
  return `statusAction.${normalizeStatus(status) ?? 'preparation'}`
}

/** Icône (tracé SVG) associée au statut. */
export const STATUS_ICON = {
  // Un sablier : le colis est annoncé, on l'attend.
  awaiting: 'M8 3h8M8 21h8M8 3c0 4 8 5 8 9s-8 5-8 9M16 3c0 4-8 5-8 9s8 5 8 9',
  preparation: 'M4 8h16v12H4V8Zm0 0 2-4h12l2 4M9 12h6',
  received: 'M4 13h4l2 3h4l2-3h4M4 13l2-8h12l2 8v6H4v-6Z',
  departed: 'M3 17h18l-2 4H5l-2-4Zm2-2V9h14v6M9 9V6h6v3M12 3v3',
  arrived: 'M12 21s7-6.2 7-11a7 7 0 1 0-14 0c0 4.8 7 11 7 11Zm0-8.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z',
  collected: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18Zm-4-9 3 3 5-5',
}

/**
 * Un statut avec une date d'arrivée dépassée mérite d'être signalé.
 * Le rouge de la charte est réservé à ce genre d'alerte : il ne sert
 * jamais à distinguer une série d'une autre.
 */
export function isLate(shipment, now = new Date()) {
  if (normalizeStatus(shipment.status) === FINAL_STATUS) return false
  if (!shipment.eta) return false
  return new Date(shipment.eta) < now
}

/* ------------------------------------------------------------------ */
/*  Transport                                                          */
/* ------------------------------------------------------------------ */

/** Modes de transport (le cahier vise Air, Mer et Groupage). */
export const MODES = ['mer', 'air', 'groupage']

/**
 * Le mobile nomme le maritime `sea`. Les deux graphies désignent le même
 * mode : cette table permet de relire un colis venu du téléphone sans
 * renommer la moitié du back-office.
 */
export const MODE_ALIAS = { sea: 'mer', mer: 'mer', air: 'air', groupage: 'groupage' }

export function normalizeMode(mode) {
  return MODE_ALIAS[mode] ?? 'mer'
}

/**
 * Couleur catégorielle d'un mode. Trois emplacements de la palette
 * validée, assignés dans un ordre fixe : le mode « air » garde sa
 * couleur même si « mer » disparaît d'un filtre.
 */
export const MODE_COLOR_VAR = {
  mer: 'var(--series-1)',
  air: 'var(--series-2)',
  groupage: 'var(--series-3)',
}

/**
 * Unité de facturation : le maritime et le groupage se facturent au
 * mètre cube, l'aérien au kilogramme.
 */
export function unitForMode(mode) {
  return normalizeMode(mode) === 'air' ? 'kg' : 'cbm'
}

/** Unités de colisage acceptées par le manifeste. */
export const UNITS = ['CTN', 'PCS', 'PKG', 'BOX']

/* ------------------------------------------------------------------ */
/*  Rôles et permissions                                               */
/* ------------------------------------------------------------------ */

/**
 * Le registre vit désormais dans lib/roles.js — un agent et un
 * administrateur y sont le même type d'utilisateur, distingué par son seul
 * rôle. On réexporte ici la forme historique pour ne rien casser dans les
 * écrans qui importaient déjà `ROLES`, `ROLE_PERMISSIONS` et `can` depuis
 * ce fichier.
 */
export { ROLE_IDS as ROLES, ROLE_PERMISSIONS, can } from './roles'
