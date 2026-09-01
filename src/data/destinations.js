/**
 * DESTINATIONS DESSERVIES
 *
 * CARGO STAR n'exploite aujourd'hui qu'une ligne : la Chine vers la Côte
 * d'Ivoire. Cette liste dit ce que l'agent peut choisir à l'arrivée, et
 * elle est courte exprès.
 *
 * Le fichier `agencies.js` liste six agences — Bamako, Dakar, Istanbul —
 * parce qu'il décrit le réseau tel qu'il pourrait s'étendre. Le formulaire
 * d'enregistrement, lui, ne doit proposer que ce qui part réellement : un
 * menu à six destinations quand un seul conteneur part de Chine, ce sont
 * cinq occasions de se tromper par jour, et un colis parti avec la mauvaise
 * origine ne se rattrape qu'au débarquement.
 *
 * Le jour où une deuxième ligne ouvre, c'est ce fichier qui change — pas
 * les écrans.
 */

/** Le seul pays d'arrivée, tel qu'il s'imprime sur l'étiquette. */
export const DESTINATION_COUNTRY = "Côte d'Ivoire"

/**
 * Les villes livrées.
 *
 * Toutes les deux passent par Abidjan : c'est là que le conteneur est
 * dédouané. Bouaké se distingue par ce qui vient APRÈS — un acheminement
 * routier, facturé en plus et à part.
 */
export const DESTINATION_CITIES = [
  {
    id: 'abidjan',
    name: 'Abidjan',
    // L'agence où le colis est physiquement remis. Pour Abidjan, c'est
    // aussi la ville de livraison ; pour Bouaké, c'est l'étape d'avant.
    agencyId: 'abidjan',
    transfer: false,
  },
  {
    id: 'bouake',
    name: 'Bouaké',
    agencyId: 'abidjan',
    /*
     * Un supplément est dû, mais il n'y a PAS de barème.
     *
     * Le trajet Abidjan-Bouaké est confié au transporteur routier
     * disponible ce jour-là, à un prix qui se négocie. Inventer un tarif
     * fixe ici ferait annoncer au comptoir un montant que la caisse
     * démentirait à l'arrivée. Le champ reste donc libre, et peut être
     * laissé vide à l'enregistrement pour être fixé plus tard.
     */
    transfer: true,
  },
]

/** Vrai quand la ville choisie appelle un acheminement routier facturé. */
export function needsTransfer(cityId) {
  return DESTINATION_CITIES.find((city) => city.id === cityId)?.transfer === true
}

/** La ville par son identifiant ; Abidjan à défaut, jamais rien. */
export function cityById(cityId) {
  return DESTINATION_CITIES.find((city) => city.id === cityId) ?? DESTINATION_CITIES[0]
}

/** L'identifiant de ville correspondant à un nom déjà enregistré. */
export function cityByName(name) {
  const cherche = String(name ?? '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .trim()
    .toLowerCase()

  return (
    DESTINATION_CITIES.find(
      (city) =>
        city.name
          .normalize('NFD')
          .replace(/[\u0300-\u036f]/g, '')
          .toLowerCase() === cherche,
    ) ?? null
  )
}
