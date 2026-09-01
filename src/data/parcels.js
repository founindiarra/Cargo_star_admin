/**
 * Colis — point de départ du store.
 *
 * **Il n'y a plus de jeu de démonstration.** Le Dashboard démarre vide et
 * ne montre que ce qui existe réellement : les colis annoncés par les
 * clients, rapatriés de `cargo_parcels` par `loadAwaiting()`, et ceux
 * enregistrés depuis l'interface.
 *
 * Un tableau de bord peuplé de faux colis donne l'illusion d'une activité
 * qui n'existe pas — et le jour de la mise en service, on ne sait plus
 * distinguer les vrais des faux. Mieux vaut un écran vide qui dit quoi
 * faire.
 */

import { DEFAULT_CURRENCY } from '@/lib/format'

/* ------------------------------------------------------------------ */
/*  Barème par défaut                                                  */
/* ------------------------------------------------------------------ */

/**
 * Barème d'attente, le temps que `cargo_tariffs` soit lue par le store.
 *
 * **Tout est à zéro, et c'est délibéré.** Les valeurs précédentes — 285 par
 * mètre cube, 12,50 au kilo — étaient des tarifs en dollars hérités de la
 * maquette. Les garder en francs CFA aurait annoncé au client 285 F le
 * mètre cube : un prix qui a l'air d'un prix, faux d'un facteur cent, et
 * que rien à l'écran ne signalait comme provisoire.
 *
 * À zéro, le formulaire d'enregistrement peut dire ce qu'il en est et
 * renvoyer vers l'écran qui remplit le barème. Un montant nul se remarque ;
 * un montant plausible mais faux se facture.
 *
 * `revision` s'incrémente à chaque enregistrement et se retrouve dans la
 * tarification de chaque colis : c'est ce qui permet, six mois plus tard,
 * d'expliquer un montant sans deviner quel tarif s'appliquait.
 */
export const DEFAULT_TARIFFS = {
  seaPerCbm: 0,
  groupagePerCbm: 0,
  airPerKg: 0,
  handlingFee: 0,
  globalDiscountPercent: 0,
  currency: DEFAULT_CURRENCY,
  revision: 1,
  updatedAt: null,
  updatedBy: null,
}

/**
 * Vrai tant qu'aucun tarif n'a été saisi.
 *
 * Sert aux écrans qui affichent un montant : sans cette garde, ils
 * annonceraient « 0 F CFA » au comptoir, ce qui se lit comme une gratuité
 * plutôt que comme un barème manquant.
 */
export function tariffsUnset(tariffs) {
  if (!tariffs) return true
  return (
    !(Number(tariffs.seaPerCbm) > 0) &&
    !(Number(tariffs.groupagePerCbm) > 0) &&
    !(Number(tariffs.airPerKg) > 0)
  )
}

/* ------------------------------------------------------------------ */
/*  Départ à vide                                                      */
/* ------------------------------------------------------------------ */

/** Aucun colis au démarrage : ils viennent de l'API ou de la saisie. */
export const PARCEL_SEED = []

/** Aucune alerte au démarrage : elles naissent d'un changement d'étape. */
export const PARCEL_NOTIFICATIONS = []
