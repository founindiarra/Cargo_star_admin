<?php
/**
 * NUMÉROS DE TÉLÉPHONE — FORME COMPARABLE
 *
 * Un numéro est dicté à voix haute, tapé au comptoir, recopié d'un carnet.
 * Le même abonné arrive donc en base sous quatre écritures différentes :
 *
 *     +225 07 01 03 40     00225 0701-0340     07010340     225 07010340
 *
 * Aucune n'est fausse, et aucune n'est comparable aux trois autres. Cette
 * classe réduit les quatre à une seule chaîne — `07010340` — qui devient la
 * clé de rapprochement dans tout le système :
 *
 *   • l'annuaire du comptoir (`cargo_clients.telephone_local`) ;
 *   • les colis (`cargo_parcels.recipient_phone_local`) ;
 *   • le rattachement d'un compte à ses colis, à l'inscription ;
 *   • la consultation par un client sans compte.
 *
 * Le code vivait dans `DirectoryController`. Il en sort parce qu'il n'est
 * plus l'affaire de l'annuaire seul : deux normalisations divergentes dans
 * deux fichiers, et un client cesse de voir ses colis sans que personne ne
 * comprenne pourquoi.
 */

declare(strict_types=1);

namespace Domain;

final class Phone
{
    /**
     * Indicatifs à retirer avant comparaison.
     *
     * La Côte d'Ivoire d'abord, puisque c'est le seul pays desservi ; les
     * autres sont là pour les clients qui laissent un numéro étranger et
     * qu'on ne veut pas voir disparaître de la recherche. La Chine (86) y
     * figure : c'est le pays de départ, et des expéditeurs y répondent.
     */
    private const CALLING_CODES = ['225', '223', '221', '226', '228', '229', '86', '90', '33'];

    /**
     * Longueur en deçà de laquelle un numéro ne désigne plus personne.
     *
     * Huit chiffres, c'est la longueur d'un mobile ivoirien. En dessous, on
     * a affaire à une saisie en cours, pas à un abonné : la recherche
     * invitée la refuse plutôt que de renvoyer les colis d'un inconnu.
     */
    public const MIN_LENGTH = 8;

    /** Le numéro réduit à ses chiffres. */
    public static function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    /**
     * Le numéro sans son indicatif international.
     *
     * Le retrait est prudent : on n'enlève l'indicatif que s'il reste
     * ensuite un numéro plausible. Sans cette garde, « 2250 » — début d'un
     * numéro tapé à moitié — se retrouverait réduit à « 0 » et ramènerait
     * la moitié de l'annuaire.
     */
    public static function local(?string $value): string
    {
        $chiffres = self::digits((string) $value);

        if (str_starts_with($chiffres, '00')) {
            $chiffres = substr($chiffres, 2);
        }

        foreach (self::CALLING_CODES as $indicatif) {
            if (!str_starts_with($chiffres, $indicatif)) {
                continue;
            }

            $reste = substr($chiffres, strlen($indicatif));

            if (strlen($reste) >= 6) {
                return $reste;
            }
        }

        return $chiffres;
    }

    /**
     * Vrai quand le numéro est assez complet pour désigner un abonné.
     *
     * Sert aux points d'entrée publics, où un numéro trop court ouvrirait
     * une porte : « 07 » renverrait tous les mobiles Orange du fichier.
     */
    public static function complete(?string $value): bool
    {
        return strlen(self::local($value)) >= self::MIN_LENGTH;
    }

    /**
     * L'adresse électronique en forme comparable, ou `null`.
     *
     * Minuscules et espaces retirés : `Jean.Kouassi@Gmail.com ` et
     * `jean.kouassi@gmail.com` sont le même client. Une chaîne qui n'est
     * pas une adresse ne donne rien plutôt qu'une valeur qu'on comparerait
     * quand même.
     */
    public static function email(?string $value): ?string
    {
        $propre = strtolower(trim((string) $value));

        if ($propre === '' || !filter_var($propre, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return $propre;
    }
}
