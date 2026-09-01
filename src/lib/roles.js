/**
 * Registre des rôles et des permissions — source de vérité unique.
 *
 * Dans CARGO STAR, un agent et un administrateur ne sont pas deux systèmes :
 * c'est la même personne, le même compte, la même table. Seul le rôle change,
 * et le rôle ne fait qu'une chose : décider des permissions.
 *
 * Deux rôles, et deux seulement :
 *   • administrateur — le sommet, toutes les permissions, tout le réseau ;
 *   • agent          — l'opérationnel, son agence.
 *
 * Ajouter un rôle plus tard, c'est ajouter une entrée dans ROLES ci-dessous,
 * plus sa traduction. Rien d'autre à toucher : les menus, les gardes de route,
 * le formulaire de création et les filtres se construisent tous à partir d'ici.
 * Il en va de même d'une permission : une entrée dans PERMISSION_GROUPS, sa
 * traduction, et elle apparaît partout.
 */

/* ------------------------------------------------------------------ */
/*  Permissions                                                        */
/* ------------------------------------------------------------------ */

/**
 * Les permissions sont regroupées par domaine — c'est ce regroupement qui
 * est affiché dans la fiche d'un utilisateur, une liste à plat de dix
 * lignes ne se lit pas.
 */
export const PERMISSION_GROUPS = [
  {
    id: 'shipments',
    permissions: ['shipment.create', 'shipment.edit', 'shipment.delete'],
  },
  {
    id: 'parcels',
    // `parcel.delete` manquait ici alors que le serveur l'exige déjà : le
    // bouton de suppression restait donc invisible pour tout le monde, y
    // compris pour un administrateur. Les deux listes doivent rester
    // identiques — c'est celle du serveur qui fait foi.
    permissions: ['parcel.create', 'parcel.edit', 'parcel.delete'],
  },
  {
    /**
     * Une permission par étape du cycle de vie, reprise telle quelle de
     * l'application mobile (`types/agent.ts`). Le découpage est utile :
     * un opérationnel d'Abidjan constate ce qui arrive et ce qui sort,
     * mais ne décide pas d'un départ de Foshan.
     *
     * La liste est écrite en toutes lettres plutôt que dérivée de
     * lib/status.js : ce fichier réexporte déjà le registre des rôles,
     * et un import croisé rendrait l'ordre d'évaluation fragile.
     */
    id: 'lifecycle',
    permissions: [
      'status.preparation',
      'status.received',
      'status.departed',
      'status.arrived',
      'status.collected',
    ],
  },
  {
    id: 'operations',
    permissions: ['batch.apply', 'import.run'],
  },
  {
    /**
     * Armateurs — les compagnies maritimes proposées au moment de
     * rattacher un colis à un conteneur, et que le client retrouve pour
     * suivre son bateau.
     *
     * Accordée à l'agent comme à l'administrateur : c'est l'agent qui
     * découvre une compagnie au moment de charger un conteneur, et lui
     * refuser l'enregistrement ferait attendre le colis que le siège
     * réponde. Miroir de `Domain\Roles::GROUPS['carriers']` côté serveur
     * et de `AgentPermission` côté mobile.
     */
    id: 'carriers',
    permissions: ['carrier.manage'],
  },
  {
    id: 'finance',
    permissions: ['pricing.edit', 'payment.record', 'tariffs.edit'],
  },
  {
    /**
     * Réclamations. Lire la file et y répondre sont deux droits distincts :
     * un agent de comptoir doit voir ce qui concerne son agence pour ne pas
     * être pris de court quand le client se présente, sans forcément engager
     * la maison par une réponse écrite.
     */
    id: 'claims',
    permissions: ['claim.view', 'claim.reply'],
  },
  {
    id: 'network',
    permissions: ['agency.manage', 'user.view', 'user.manage'],
  },
  {
    id: 'scope',
    permissions: ['scope.all'],
  },
]

export const PERMISSIONS = PERMISSION_GROUPS.flatMap((group) => group.permissions)

/** Les cinq droits d'étape, dans l'ordre du cycle. */
export const STATUS_PERMISSIONS = PERMISSION_GROUPS.find((g) => g.id === 'lifecycle').permissions

/* ------------------------------------------------------------------ */
/*  Rôles                                                              */
/* ------------------------------------------------------------------ */

/**
 * `level` ordonne les rôles : il sert au garde-fou d'attribution — on
 * n'accorde jamais un rôle plus puissant que le sien — et à décider qui
 * peut agir sur le compte de qui.
 *
 * `scope` dit ce que le rôle voit : tout le réseau, ou sa seule agence.
 * `system` marque les rôles qu'on ne retire pas du produit.
 */
export const ROLES = [
  {
    /**
     * Administrateur — le rôle le plus élevé du système.
     * Il détient toutes les permissions, sans exception : il n'existe pas
     * de rôle au-dessus de lui à qui déléguer ce qu'il ne pourrait pas faire.
     */
    id: 'admin',
    level: 100,
    scope: 'network',
    system: true,
    accent: 'var(--color-navy-800)',
    permissions: [...PERMISSIONS],
  },
  {
    /**
     * Agent — l'opérationnel du réseau.
     *
     * Il tient une agence de bout en bout : il enregistre les colis, les
     * fait avancer sur les cinq étapes, encaisse, traite par lot, importe
     * un manifeste et consulte les comptes. Sa seule limite est la portée :
     * il voit son agence, pas le réseau entier, et il n'administre ni les
     * comptes, ni les agences, ni le barème.
     */
    id: 'agent',
    level: 50,
    scope: 'agency',
    system: true,
    accent: 'var(--series-2)',
    permissions: [
      'shipment.create',
      'shipment.edit',
      'parcel.create',
      'parcel.edit',
      'status.preparation',
      'status.received',
      'status.departed',
      'status.arrived',
      'status.collected',
      'payment.record',
      'batch.apply',
      'import.run',
      'user.view',
      'carrier.manage',
      // L'agent répond aux réclamations : c'est lui qui a le client au
      // téléphone. Faire remonter chaque carton ouvert au siège ferait
      // attendre une semaine ce qui se règle en deux phrases.
      'claim.view',
      'claim.reply',
    ],
  },
]

/** Identifiants des rôles, du plus puissant au plus restreint. */
export const ROLE_IDS = ROLES.map((role) => role.id)

export function roleById(id) {
  return ROLES.find((role) => role.id === id) ?? null
}

export function roleLevel(id) {
  return roleById(id)?.level ?? 0
}

/** Permissions accordées par un rôle. */
export function permissionsOf(id) {
  return roleById(id)?.permissions ?? []
}

/** Table { id: [permissions] } — forme attendue par le code existant. */
export const ROLE_PERMISSIONS = Object.fromEntries(
  ROLES.map((role) => [role.id, role.permissions]),
)

/**
 * `status.update` n'est pas une permission du registre : c'est la question
 * « ce rôle peut-il faire avancer quoi que ce soit ? ». Les écrans qui
 * pilotent une expédition entière la posent depuis toujours ; y répondre
 * ici évite de maintenir un second droit en parallèle des cinq étapes.
 */
export function can(roleId, permission) {
  const granted = permissionsOf(roleId)
  if (permission === 'status.update') {
    return STATUS_PERMISSIONS.some((entry) => granted.includes(entry))
  }
  return granted.includes(permission)
}

/** Étapes du cycle que ce rôle a le droit d'appliquer. */
export function allowedStatuses(roleId) {
  const granted = permissionsOf(roleId)
  return STATUS_PERMISSIONS.filter((entry) => granted.includes(entry)).map((entry) =>
    entry.slice('status.'.length),
  )
}

/** Vrai si le rôle peut appliquer cette étape précise. */
export function canApplyStatus(roleId, status) {
  return can(roleId, `status.${status}`)
}

/** Vrai si le rôle voit tout le réseau plutôt que sa seule agence. */
export function seesWholeNetwork(roleId) {
  return roleById(roleId)?.scope === 'network'
}

/**
 * Rôles qu'un utilisateur a le droit d'attribuer.
 *
 * On n'accorde jamais un rôle plus puissant que le sien. L'égalité, elle,
 * est permise : l'administrateur est le sommet du système, s'il ne pouvait
 * pas créer son pair, un réseau à un seul administrateur ne pourrait jamais
 * en désigner un second.
 */
export function assignableRoles(byRoleId) {
  const level = roleLevel(byRoleId)
  return ROLES.filter((role) => role.level <= level)
}

export function canAssign(byRoleId, targetRoleId) {
  return assignableRoles(byRoleId).some((role) => role.id === targetRoleId)
}

/* ------------------------------------------------------------------ */
/*  Statuts de compte                                                  */
/* ------------------------------------------------------------------ */

/**
 * Trois états, et un seul ouvre la session.
 *  - actif    : le compte fonctionne
 *  - inactif  : désactivé volontairement (départ, congé, compte de secours)
 *  - suspendu : bloqué à la suite d'un incident, distinct d'une simple
 *               désactivation pour que la raison reste lisible plus tard
 */
export const USER_STATUSES = ['actif', 'inactif', 'suspendu']

export const STATUS_TONE = {
  actif: 'var(--state-good)',
  inactif: 'var(--text-muted)',
  suspendu: 'var(--state-critical)',
}

/** Un compte n'ouvre une session que s'il est actif. */
export function isActiveUser(user) {
  return user?.status === 'actif'
}

/* ------------------------------------------------------------------ */
/*  Identité                                                           */
/* ------------------------------------------------------------------ */

/** Prénom + nom, dans l'ordre d'usage. */
export function fullName(user) {
  if (!user) return ''
  return `${user.firstName ?? ''} ${user.lastName ?? ''}`.trim() || user.username || user.email
}

/** Initiales pour la pastille d'avatar. */
export function initialsOf(user) {
  if (!user) return '?'
  const first = (user.firstName ?? '').trim().charAt(0)
  const last = (user.lastName ?? '').trim().charAt(0)
  const initials = `${first}${last}`.toUpperCase()
  return initials || (user.email ?? '?').charAt(0).toUpperCase()
}

/** Identifiant de connexion proposé automatiquement : p.nom */
export function suggestUsername(firstName, lastName) {
  const clean = (value) =>
    String(value ?? '')
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .toLowerCase()
      .replace(/[^a-z0-9]/g, '')

  const first = clean(firstName)
  const last = clean(lastName)

  if (!first && !last) return ''
  // Un seul des deux champs saisi : on ne fabrique pas « .dupont ».
  if (!last) return first
  if (!first) return last
  return `${first.charAt(0)}.${last}`
}
