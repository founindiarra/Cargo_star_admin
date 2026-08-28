import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

import { agencyById } from '@/data/agencies'
import { ApiError, api, clearTokens, hasToken, setTokens, toUser } from '@/lib/api'
import { can, seesWholeNetwork as roleSeesNetwork } from '@/lib/roles'

const USER_KEY = 'cargostar.user'

/**
 * Session du Dashboard, adossée à `api-cargo/api_web`.
 *
 * `auth/login` vérifie les identifiants et rend un couple de jetons ;
 * `auth/me` revalide la session au démarrage. Le compte est aussi conservé
 * en local, non pas comme source de vérité mais pour que le premier rendu ne
 * clignote pas : la garde de route s'exécute avant que l'API ait répondu, et
 * sans lui elle renverrait toujours vers l'écran de connexion.
 */
export const useAuthStore = defineStore('auth', () => {
  const user = ref(restore())
  const error = ref(null)
  const pending = ref(false)
  /** Message de panne réseau, distinct d'un refus d'identifiants. */
  const offline = ref(false)

  const isAuthenticated = computed(() => user.value !== null)
  const role = computed(() => user.value?.role ?? null)
  const agency = computed(() => (user.value ? agencyById(user.value.agencyId) : null))

  const seesWholeNetwork = computed(() => roleSeesNetwork(role.value))

  /**
   * Agences que la session est autorisée à consulter.
   * `null` signifie « aucune restriction » — plus honnête qu'une liste
   * complète, car l'appelant sait alors qu'il n'a rien à filtrer.
   */
  const scopedAgencies = computed(() => {
    if (!user.value) return []
    if (seesWholeNetwork.value) return null
    return [user.value.agencyId]
  })

  function restore() {
    if (!hasToken()) return null
    try {
      const raw = localStorage.getItem(USER_KEY)
      return raw ? JSON.parse(raw) : null
    } catch {
      return null
    }
  }

  function persist() {
    try {
      if (user.value) localStorage.setItem(USER_KEY, JSON.stringify(user.value))
      else localStorage.removeItem(USER_KEY)
    } catch {
      /* sans stockage, la session dure le temps de l'onglet */
    }
  }

  /**
   * @returns {Promise<{ok: true} | {ok: false, reason: string, message?: string}>}
   */
  async function signIn(identifiant, password) {
    error.value = null
    offline.value = false
    pending.value = true

    try {
      const payload = await api.anon('auth/login', { identifiant, password })

      setTokens(payload.data?.tokens)
      user.value = toUser(payload.data?.user)
      persist()

      return { ok: true }
    } catch (cause) {
      const apiError = cause instanceof ApiError ? cause : null

      if (apiError?.code === 'offline') {
        offline.value = true
        error.value = 'offline'
        return { ok: false, reason: 'offline', message: apiError.message }
      }

      // Un compte inactif et un mot de passe faux se distinguent : le
      // premier appelle un administrateur, le second une nouvelle tentative.
      const inactive =
        apiError?.code === 'compte_inactif' ||
        apiError?.status === 403 ||
        /inactif|suspendu|bloqu/i.test(apiError?.message ?? '')
      error.value = inactive ? 'inactive' : 'credentials'

      return {
        ok: false,
        reason: inactive ? 'inactive' : 'credentials',
        message: apiError?.message,
      }
    } finally {
      pending.value = false
    }
  }

  async function signOut() {
    // La déconnexion serveur invalide les jetons ; si elle échoue, on ferme
    // quand même la session locale — rester connecté malgré soi est pire.
    try {
      if (hasToken()) await api.post('auth/logout')
    } catch {
      /* ignoré volontairement */
    }

    user.value = null
    error.value = null
    offline.value = false
    clearTokens()
    persist()
  }

  /**
   * Revalide la session auprès de l'API.
   * Appelée au démarrage : un compte désactivé entre-temps ne doit pas
   * ressusciter par la seule grâce du stockage local.
   */
  async function refresh() {
    if (!hasToken()) {
      user.value = null
      persist()
      return false
    }

    try {
      const payload = await api.get('auth/me')
      user.value = toUser(payload.data)
      persist()
      return true
    } catch (cause) {
      // Réseau coupé : on garde la session locale plutôt que d'éjecter
      // quelqu'un dont le jeton est peut-être parfaitement valide.
      if (cause instanceof ApiError && cause.code === 'offline') {
        offline.value = true
        return Boolean(user.value)
      }

      user.value = null
      clearTokens()
      persist()
      return false
    }
  }

  /**
   * Raccourci de lecture des droits, utilisé partout dans les vues.
   *
   * On interroge d'abord les permissions effectives calculées par le
   * serveur : elles incluent les droits accordés individuellement, que le
   * registre local du rôle ignore par construction.
   */
  function allowed(permission) {
    const granted = user.value?.permissions
    if (Array.isArray(granted) && granted.length) {
      if (permission === 'status.update') {
        return granted.some((entry) => entry.startsWith('status.'))
      }
      return granted.includes(permission)
    }

    return can(role.value, permission)
  }

  return {
    user,
    error,
    pending,
    offline,
    isAuthenticated,
    role,
    agency,
    seesWholeNetwork,
    scopedAgencies,
    signIn,
    signOut,
    refresh,
    allowed,
  }
})
