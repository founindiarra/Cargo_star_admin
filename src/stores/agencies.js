import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

import { AGENCIES, AGENCY_SEED, syncRoleLists } from '@/data/agencies'
import { normalize } from '@/lib/format'
import { useAuthStore } from './auth'

/**
 * Réseau d'agences.
 *
 * Le store enveloppe le tableau `AGENCIES` du module de données plutôt que
 * d'en tenir une copie : `agencyById()` est appelé depuis une quinzaine
 * d'écrans qui lisent ce tableau directement, et deux listes divergentes
 * feraient apparaître une agence ici et pas là.
 */
export const useAgenciesStore = defineStore('agencies', () => {
  const agencies = ref(AGENCIES)
  const auth = useAuthStore()

  /** Une agence désactivée reste visible : son historique existe toujours. */
  const visible = computed(() => {
    const scope = auth.scopedAgencies
    if (scope === null) return agencies.value
    return agencies.value.filter((agency) => scope.includes(agency.id))
  })

  const active = computed(() => agencies.value.filter((agency) => agency.active !== false))

  function byId(id) {
    return agencies.value.find((agency) => agency.id === id) ?? null
  }

  function search(query = '') {
    const needle = normalize(query)
    if (!needle) return visible.value

    return visible.value.filter(
      (agency) =>
        normalize(agency.name).includes(needle) ||
        normalize(agency.city).includes(needle) ||
        normalize(agency.country).includes(needle) ||
        normalize(agency.manager).includes(needle),
    )
  }

  /** Identifiant lisible dérivé de la ville — c'est lui qu'on lit dans les URL. */
  function slugFor(city) {
    const base = String(city ?? '')
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-|-$/g, '')

    if (!base) return `agence-${agencies.value.length + 1}`
    if (!byId(base)) return base

    let n = 2
    while (byId(`${base}-${n}`)) n += 1
    return `${base}-${n}`
  }

  function create(input) {
    if (!auth.allowed('agency.manage')) return { ok: false, reason: 'forbidden' }
    if (!input.city?.trim() || !input.country?.trim()) return { ok: false, reason: 'required' }

    const agency = {
      id: slugFor(input.city),
      name: input.name?.trim() || `CARGO STAR ${input.city.trim()}`,
      country: input.country.trim(),
      countryCode: input.countryCode?.trim().toUpperCase() ?? '',
      city: input.city.trim(),
      role: input.role === 'destination' ? 'destination' : 'origine',
      address: input.address?.trim() ?? '',
      phone: input.phone?.trim() ?? '',
      email: input.email?.trim() ?? '',
      manager: input.manager?.trim() ?? '',
      timezone: input.timezone?.trim() || 'UTC+0',
      active: true,
    }

    agencies.value.push(agency)
    syncRoleLists()

    return { ok: true, agency }
  }

  function update(id, patch) {
    if (!auth.allowed('agency.manage')) return { ok: false, reason: 'forbidden' }

    const agency = byId(id)
    if (!agency) return { ok: false, reason: 'notFound' }

    // L'identifiant ne bouge jamais : il est inscrit dans chaque colis et
    // chaque expédition déjà enregistrés.
    const { id: _ignored, ...rest } = patch
    void _ignored
    Object.assign(agency, rest)
    syncRoleLists()

    return { ok: true, agency }
  }

  /**
   * Active ou désactive une agence.
   *
   * Désactiver n'efface rien : l'agence sort des sélecteurs de départ et
   * d'arrivée, mais reste lisible dans l'historique. C'est ce qu'on veut
   * d'un site fermé pour la saison ou en cours de déménagement.
   */
  function toggleActive(id) {
    if (!auth.allowed('agency.manage')) return { ok: false, reason: 'forbidden' }

    const agency = byId(id)
    if (!agency) return { ok: false, reason: 'notFound' }

    agency.active = agency.active === false
    syncRoleLists()

    return { ok: true, agency }
  }

  /**
   * Supprime une agence.
   *
   * Refusé dès qu'un colis, une expédition ou un compte s'y rattache :
   * la suppression laisserait des références orphelines qu'aucun écran ne
   * sait afficher. Dans ce cas, c'est la désactivation qu'il faut.
   */
  function remove(id, { parcels = 0, shipments = 0, users = 0 } = {}) {
    if (!auth.allowed('agency.manage')) return { ok: false, reason: 'forbidden' }

    const index = agencies.value.findIndex((agency) => agency.id === id)
    if (index === -1) return { ok: false, reason: 'notFound' }
    if (parcels || shipments || users) return { ok: false, reason: 'inUse' }

    agencies.value.splice(index, 1)
    syncRoleLists()

    return { ok: true }
  }

  function resetData() {
    agencies.value.splice(0, agencies.value.length, ...JSON.parse(JSON.stringify(AGENCY_SEED)))
    syncRoleLists()
  }

  return {
    agencies,
    visible,
    active,
    byId,
    search,
    create,
    update,
    toggleActive,
    remove,
    resetData,
  }
})
