import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

import { ApiError, api, toFieldErrors, toPayload, toUser } from '@/lib/api'
import { normalize } from '@/lib/format'
import { ROLE_IDS, USER_STATUSES, isActiveUser, roleLevel, seesWholeNetwork } from '@/lib/roles'
import { useAuthStore } from './auth'

/**
 * Comptes du Dashboard — données réelles, servies par `api-cargo/api_web`.
 *
 * Une seule collection pour tous les rôles : un agent d'entrepôt et un
 * administrateur réseau sont la même ligne dans la même table, seul le rôle
 * change.
 *
 * **Le serveur fait foi.** Après chaque écriture, la liste est relue depuis
 * l'API plutôt que rafistolée en mémoire. C'est ce qui garantit que l'écran
 * montre exactement ce que contient MySQL — un compte créé apparaît, un
 * compte désactivé change d'état, et rien ne peut diverger en silence.
 *
 * Les garde-fous existent des deux côtés. Ici ils servent à désactiver un
 * bouton avant le clic ; l'API les refait de son côté, parce qu'un écran se
 * contourne et qu'une requête non.
 */
export const useUsersStore = defineStore('users', () => {
  const users = ref([])
  const remoteStats = ref(null)
  const pagination = ref(null)

  const loading = ref(false)
  /** Vrai tant que la première liste n'est pas revenue. */
  const loaded = ref(false)
  /** Dernière erreur de chargement, ou null. Portée par l'écran. */
  const error = ref(null)
  /** Écriture en cours : sert à désactiver les boutons pendant l'aller-retour. */
  const saving = ref(false)

  /** Derniers filtres envoyés au serveur, rejoués après chaque écriture. */
  let lastQuery = {}

  /**
   * Numéro de la dernière requête émise.
   *
   * Deux chargements peuvent se croiser — une frappe au clavier, puis une
   * écriture. Sans ce compteur, la réponse la plus lente écraserait la plus
   * récente, et un compte tout juste créé disparaîtrait de l'écran alors
   * qu'il est bien en base.
   */
  let sequence = 0

  const auth = useAuthStore()

  /* ---------------------------------------------------------------- */
  /*  Chargement                                                       */
  /* ---------------------------------------------------------------- */

  /**
   * Récupère les comptes depuis l'API.
   *
   * Les filtres sont transmis au serveur : c'est lui qui possède les
   * données, c'est à lui de chercher. La liste reçue est ensuite refiltrée
   * localement par `search()` pour que la saisie reste instantanée entre
   * deux allers-retours.
   */
  async function load(params) {
    if (params !== undefined) lastQuery = { ...params }

    const ticket = ++sequence
    loading.value = true
    error.value = null

    try {
      const payload = await api.get('users', {
        search: lastQuery.query ?? '',
        role: lastQuery.role ?? '',
        statut: lastQuery.status ?? '',
        agence: lastQuery.agencyId ?? '',
        // Le plus récent d'abord : un compte créé à l'instant doit être en
        // tête, là où regarde celui qui vient de le créer.
        sort: 'recent',
        per_page: 200,
      })

      // Une réponse périmée n'a plus rien à dire : on la laisse tomber.
      if (ticket !== sequence) return { ok: true, stale: true }

      users.value = (payload.data ?? []).map(toUser)
      remoteStats.value = payload.meta?.stats ?? null
      pagination.value = payload.meta?.pagination ?? null
      loaded.value = true

      return { ok: true }
    } catch (cause) {
      if (ticket !== sequence) return { ok: false, stale: true }

      error.value = describe(cause)
      return { ok: false, ...error.value }
    } finally {
      if (ticket === sequence) loading.value = false
    }
  }

  /** Recharge avec les derniers filtres — après une écriture, ou à la demande. */
  function reload() {
    return load()
  }

  /** Détail complet d'un compte, relu depuis l'API. */
  async function fetchOne(id) {
    try {
      const payload = await api.get(`users/${id}`)
      const user = toUser(payload.data)
      merge(user)
      return { ok: true, user }
    } catch (cause) {
      return { ok: false, ...describe(cause) }
    }
  }

  /** Remplace un compte dans la liste, ou l'ajoute en tête s'il est nouveau. */
  function merge(user) {
    if (!user) return
    const index = users.value.findIndex((entry) => entry.id === user.id)
    if (index === -1) users.value = [user, ...users.value]
    else users.value[index] = user
  }

  /** Normalise une erreur d'API en un objet exploitable par la vue. */
  function describe(cause) {
    if (cause instanceof ApiError) {
      return {
        reason: cause.code === 'validation' ? 'validation' : cause.code,
        message: cause.message,
        fields: cause.errors ? toFieldErrors(cause.errors) : null,
      }
    }
    return { reason: 'error', message: String(cause?.message ?? cause), fields: null }
  }

  /* ---------------------------------------------------------------- */
  /*  Lecture                                                          */
  /* ---------------------------------------------------------------- */

  /**
   * Comptes que la session a le droit de voir.
   * L'API applique déjà ce cloisonnement ; on le rejoue ici pour que
   * l'affichage reste juste même entre deux chargements.
   */
  const visible = computed(() => {
    const scope = auth.scopedAgencies
    if (scope === null) return users.value
    return users.value.filter((user) => scope.includes(user.agencyId))
  })

  function byId(id) {
    return users.value.find((user) => user.id === String(id)) ?? null
  }

  function byAgency(agencyId) {
    return users.value.filter((user) => user.agencyId === agencyId)
  }

  /**
   * Recherche et filtres, appliqués sur la liste déjà reçue.
   *
   * Elle ignore accents, casse et espaces, pour que « traore » retrouve
   * « Traoré » et « +225 07 08 » retrouve « +2250708… ».
   */
  function search({ query = '', role = '', agencyId = '', status = '' } = {}) {
    const needle = normalize(query)

    return visible.value.filter((user) => {
      if (role && user.role !== role) return false
      if (agencyId && user.agencyId !== agencyId) return false
      if (status && user.status !== status) return false
      if (!needle) return true

      return [user.firstName, user.lastName, user.email, user.phone, user.username].some(
        (field) => normalize(field).includes(needle),
      )
    })
  }

  /** Vrai si ce compte serait masqué par les filtres actuellement posés. */
  function isHiddenByFilters(user, filters) {
    if (!user) return false
    return !search(filters).some((entry) => entry.id === user.id)
  }

  /**
   * Compteurs de l'en-tête.
   *
   * Ceux du serveur portent sur l'ensemble du réseau, pas seulement sur la
   * page reçue : c'est ce qu'on veut afficher. On retombe sur un calcul local
   * tant que la première réponse n'est pas arrivée.
   */
  const stats = computed(() => {
    if (remoteStats.value) {
      const s = remoteStats.value
      return {
        total: s.total ?? 0,
        byRole: s.par_role ?? {},
        byStatus: s.par_statut ?? {},
        actifs: s.actifs ?? 0,
        inactifs: s.inactifs ?? 0,
        administrateurs: s.administrateurs ?? 0,
        agents: s.agents ?? 0,
      }
    }

    const list = visible.value
    const byRole = Object.fromEntries(
      ROLE_IDS.map((id) => [id, list.filter((user) => user.role === id).length]),
    )
    const byStatus = Object.fromEntries(
      USER_STATUSES.map((id) => [id, list.filter((user) => user.status === id).length]),
    )

    return {
      total: list.length,
      byRole,
      byStatus,
      actifs: byStatus.actif ?? 0,
      // Un compte suspendu ne se connecte pas davantage qu'un compte
      // désactivé : les deux comptent comme « hors service ».
      inactifs: (byStatus.inactif ?? 0) + (byStatus.suspendu ?? 0),
      administrateurs: byRole.admin ?? 0,
      agents: byRole.agent ?? 0,
    }
  })

  /* ---------------------------------------------------------------- */
  /*  Garde-fous d'interface                                           */
  /* ---------------------------------------------------------------- */

  /**
   * Peut-on agir sur ce compte ?
   *
   * Deux refus : son propre compte pour les actions qui pourraient
   * s'enfermer dehors, et un compte d'un rôle plus puissant que le sien.
   */
  function canManage(user) {
    if (!user) return { ok: false, reason: 'notFound' }
    if (!auth.allowed('user.manage')) return { ok: false, reason: 'forbidden' }
    if (user.id === String(auth.user?.id)) return { ok: false, reason: 'self' }
    if (roleLevel(user.role) > roleLevel(auth.role)) return { ok: false, reason: 'higherRole' }

    return { ok: true }
  }

  /**
   * Nombre d'administrateurs encore actifs.
   *
   * Le chiffre vient du serveur, qui le calcule sur tout le réseau. Le
   * compter sur la liste affichée serait faux : une recherche qui ne ramène
   * qu'un administrateur le ferait passer pour le dernier, et le bouton
   * « Désactiver » se griserait sans raison.
   */
  const activeAdmins = computed(() => {
    const remote = remoteStats.value?.administrateurs_actifs
    if (typeof remote === 'number') return remote
    return users.value.filter((user) => isActiveUser(user) && user.role === 'admin').length
  })

  /** Retirer le dernier administrateur actif fermerait la porte à clé. */
  function isLastActiveAdmin(user) {
    return user.role === 'admin' && isActiveUser(user) && activeAdmins.value <= 1
  }

  /* ---------------------------------------------------------------- */
  /*  Écriture                                                         */
  /* ---------------------------------------------------------------- */

  /**
   * Enveloppe commune à toutes les écritures.
   *
   * Elle fait trois choses, et la troisième est celle qui compte : elle
   * relit la liste depuis le serveur. Sans elle, l'écran afficherait ce que
   * le navigateur croit savoir plutôt que ce que la base contient — et un
   * compte créé pourrait rester invisible alors qu'il est bien enregistré.
   */
  async function write(request) {
    saving.value = true

    try {
      const payload = await request()
      const user = payload.data?.id !== undefined ? toUser(payload.data) : null

      if (user) merge(user)

      // Le serveur fait foi : on relit, avec les filtres en cours.
      await load()

      return { ok: true, user, payload }
    } catch (cause) {
      const described = describe(cause)
      return {
        ok: false,
        ...described,
        field: described.fields ? Object.keys(described.fields)[0] : undefined,
      }
    } finally {
      saving.value = false
    }
  }

  function create(input) {
    return write(() => api.post('users', toPayload(input)))
  }

  function update(id, patch) {
    return write(() => api.put(`users/${id}`, toPayload(patch)))
  }

  /** Bascule actif ↔ inactif. Un compte suspendu se réactive de la même façon. */
  function toggleActive(id) {
    const user = byId(id)
    if (!user) return Promise.resolve({ ok: false, reason: 'notFound' })

    const action = isActiveUser(user) ? 'desactiver' : 'activer'
    return write(() => api.post(`users/${id}/${action}`))
  }

  function setStatus(id, status) {
    if (!USER_STATUSES.includes(status)) {
      return Promise.resolve({ ok: false, reason: 'invalidStatus' })
    }
    return write(() => api.patch(`users/${id}/statut`, { statut: status }))
  }

  function setRole(id, role) {
    return write(() => api.patch(`users/${id}/role`, { role }))
  }

  function setAgency(id, agencyId) {
    return write(() => api.patch(`users/${id}/agence`, { agence: agencyId }))
  }

  /** Droits accordés en plus de ceux du rôle. */
  function setPermissions(id, permissions) {
    return write(() => api.patch(`users/${id}/permissions`, { permissions }))
  }

  async function remove(id) {
    saving.value = true

    try {
      await api.del(`users/${id}`)
      users.value = users.value.filter((entry) => entry.id !== String(id))
      await load()

      return { ok: true }
    } catch (cause) {
      return { ok: false, ...describe(cause) }
    } finally {
      saving.value = false
    }
  }

  /** Nouveau mot de passe généré par le serveur — montré une fois, jamais stocké. */
  async function resetPassword(id) {
    const result = await write(() => api.post(`users/${id}/password`))
    if (!result.ok) return result

    return { ok: true, password: result.payload.data?.password }
  }

  return {
    users,
    visible,
    stats,
    pagination,
    loading,
    loaded,
    saving,
    error,
    load,
    reload,
    fetchOne,
    byId,
    byAgency,
    search,
    isHiddenByFilters,
    canManage,
    isLastActiveAdmin,
    seesWholeNetwork,
    create,
    update,
    toggleActive,
    setStatus,
    setRole,
    setAgency,
    setPermissions,
    remove,
    resetPassword,
  }
})
