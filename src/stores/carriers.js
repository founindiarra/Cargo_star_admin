import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

import { ApiError, carriersApi } from '@/lib/api'

/**
 * Armateurs — données réelles, servies par `api-cargo/api_web`.
 *
 * Ce sont les MÊMES lignes que celles de l'application Mobile : un armateur
 * enregistré ici apparaît dans le sélecteur de l'agent sur son téléphone et
 * dans la liste que le client déroule pour suivre son bateau. Il n'y a pas
 * de copie à synchroniser — c'est la même table.
 *
 * **Le serveur fait foi.** Après chaque écriture, la liste est relue plutôt
 * que rafistolée en mémoire : il ne rend que les armateurs actifs, et
 * deviner ce que la liste est devenue après un retrait reviendrait à
 * réimplémenter sa règle de tri ici.
 *
 * ── Retirer, jamais supprimer ───────────────────────────────────────────
 *
 * Un armateur qu'on cesse d'utiliser sort du menu (`actif = 0`) mais reste
 * en base. Les colis déjà partis chez lui gardent son nom et leur lien de
 * suivi ; supprimer la ligne les laisserait avec un conteneur orphelin.
 */
export const useCarriersStore = defineStore('carriers', () => {
  const carriers = ref([])

  const loading = ref(false)
  /** Vrai tant que la première liste n'est pas revenue. */
  const loaded = ref(false)
  /** Dernière erreur de chargement, ou null. Portée par l'écran. */
  const error = ref(null)
  /** Écriture en cours : désactive les boutons pendant l'aller-retour. */
  const saving = ref(false)

  /**
   * Les prioritaires en tête — Maersk, MSC. Ce sont ceux qu'on rattache le
   * plus souvent, et les faire remonter évite de dérouler toute la liste
   * vingt fois par jour. Le serveur les trie déjà ainsi ; on le refait ici
   * pour que l'ordre tienne même si la liste est modifiée localement.
   */
  const visible = computed(() =>
    [...carriers.value].sort(
      (a, b) => Number(b.priority) - Number(a.priority) || a.name.localeCompare(b.name),
    ),
  )

  const byId = computed(() => {
    const index = new Map()
    for (const carrier of carriers.value) index.set(carrier.id, carrier)
    return index
  })

  /* ---------------------------------------------------------------- */
  /*  Chargement                                                       */
  /* ---------------------------------------------------------------- */

  async function load() {
    loading.value = true
    error.value = null

    try {
      carriers.value = await carriersApi.list()
      loaded.value = true
    } catch (cause) {
      error.value = cause instanceof ApiError ? cause : new ApiError({ code: 'error', message: String(cause) })
      carriers.value = []
    } finally {
      loading.value = false
    }
  }

  /** Charge une seule fois — pour les écrans qui ont juste besoin du menu. */
  async function ensureLoaded() {
    if (loaded.value || loading.value) return
    await load()
  }

  /* ---------------------------------------------------------------- */
  /*  Écritures                                                        */
  /* ---------------------------------------------------------------- */

  /**
   * Enregistre un armateur.
   *
   * Rend `{ ok, carrier }` ou `{ ok: false, message, errors }` : l'écran
   * affiche les erreurs champ par champ sans avoir à connaître la forme
   * des réponses de l'API.
   */
  async function create(input) {
    saving.value = true

    try {
      const carrier = await carriersApi.create(input)
      await load()
      return { ok: true, carrier }
    } catch (cause) {
      return {
        ok: false,
        message: cause instanceof ApiError ? cause.message : String(cause),
        errors: cause instanceof ApiError ? (cause.errors ?? {}) : {},
      }
    } finally {
      saving.value = false
    }
  }

  async function update(id, input) {
    saving.value = true

    try {
      const carrier = await carriersApi.update(id, input)
      await load()
      return { ok: true, carrier }
    } catch (cause) {
      return {
        ok: false,
        message: cause instanceof ApiError ? cause.message : String(cause),
        errors: cause instanceof ApiError ? (cause.errors ?? {}) : {},
      }
    } finally {
      saving.value = false
    }
  }

  /** Retire l'armateur du menu, sans effacer son nom des colis passés. */
  function retire(id) {
    return update(id, { active: false })
  }

  return {
    carriers,
    visible,
    byId,
    loading,
    loaded,
    error,
    saving,
    load,
    ensureLoaded,
    create,
    update,
    retire,
  }
})
