/**
 * Expéditions et tableau de colisage — point de départ du store.
 *
 * **Plus de jeu de démonstration.** Les conteneurs se créent depuis
 * l'écran « Expéditions » ou s'importent depuis un fichier Excel ; les
 * lignes de colisage arrivent avec eux. Tant que rien n'a été saisi, la
 * liste est vide, et c'est la vérité.
 *
 * Les tables existent déjà côté serveur — `cargo_shipments`,
 * `cargo_packing` — et c'est de là qu'elles viendront lorsque le store
 * sera branché sur l'API. En attendant, un tableau vide vaut mieux que
 * quarante-huit conteneurs qui n'existent pas.
 */

/** Conteneurs / lots. */
export const SHIPMENTS = []

/**
 * Lignes du tableau de colisage.
 *
 * À ne pas confondre avec les colis de `data/parcels.js` : une ligne de
 * colisage décrit ce que déclare l'armateur, un colis est ce que l'agence
 * suit un par un.
 */
export const PARCELS = []

/** Journal des alertes parties vers l'application mobile. */
export const NOTIFICATIONS = []
