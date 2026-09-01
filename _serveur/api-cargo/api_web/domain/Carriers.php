<?php
/**
 * ARMATEURS — DOMAINE PARTAGÉ
 *
 * La liste des compagnies maritimes parmi lesquelles l'agent choisit au
 * moment de rattacher un colis à un conteneur, et que le client retrouve
 * pour consulter la position du navire.
 *
 * ── D'où vient la liste ─────────────────────────────────────────────────
 *
 * De la table `cargo_carriers`, que l'administrateur et l'agent alimentent
 * depuis l'application. `BUILTIN` ci-dessous n'est plus la liste : c'est la
 * semence, posée une seule fois, au premier appel sur une base vierge. Sans
 * elle, une installation neuve offrirait un menu vide et personne ne
 * pourrait rattacher un conteneur avant d'avoir saisi sept armateurs.
 *
 * Tout passe toujours par ici — `find()`, `trackingUrl()`, la validation du
 * conteneur — donc les appelants n'ont pas bougé d'une ligne.
 *
 * ── Actif et inactif ────────────────────────────────────────────────────
 *
 * `all()` ne rend que les armateurs actifs : c'est le menu de sélection.
 * `find()` cherche parmi TOUS, actifs ou non. Un colis parti chez un
 * armateur qu'on a cessé d'utiliser depuis doit garder son nom et son lien
 * de suivi ; le désactiver retire du menu, cela n'efface pas le passé.
 *
 * ── `tracking_url` ──────────────────────────────────────────────────────
 *
 * Chaque armateur publie une page de suivi publique, sans clé d'API : on y
 * dépose le numéro de conteneur et elle rend la position et la date
 * d'arrivée estimée. C'est ce que l'application ouvre tant que les API
 * commerciales (Maersk, MSC…) ne sont pas souscrites — le lien est réel, la
 * donnée aussi, et rien n'est inventé côté application.
 *
 * `{conteneur}` est remplacé par le numéro au moment de construire l'URL.
 */

declare(strict_types=1);

namespace Domain;

use Config\Database;
use Throwable;

final class Carriers
{
    /**
     * La semence : les armateurs que CARGO STAR utilise déjà.
     *
     * Recopiée en base au premier appel, puis plus jamais consultée tant que
     * la table contient quelque chose. La modifier ici ne change donc RIEN
     * sur une installation en service — c'est l'application qui tient la
     * liste désormais.
     */
    public const BUILTIN = [
            [
                'id'   => 'maersk',
                'nom'  => 'Maersk',
                // Souvent abrégé « MAEU » sur les documents, « Maes » à l'oral.
                'code' => 'MAEU',
                'tracking_url' => 'https://www.maersk.com/tracking/{conteneur}',
                'prioritaire'  => true,
            ],
            [
                'id'   => 'msc',
                'nom'  => 'MSC',
                'code' => 'MSCU',
                'tracking_url' => 'https://www.msc.com/en/track-a-shipment?agencyPath=msc&trackingNumber={conteneur}',
                'prioritaire'  => true,
            ],
            [
                'id'   => 'cma-cgm',
                'nom'  => 'CMA CGM',
                'code' => 'CMAU',
                'tracking_url' => 'https://www.cma-cgm.com/ebusiness/tracking/search?SearchBy=Container&Reference={conteneur}',
                'prioritaire'  => false,
            ],
            [
                'id'   => 'hapag-lloyd',
                'nom'  => 'Hapag-Lloyd',
                'code' => 'HLCU',
                'tracking_url' => 'https://www.hapag-lloyd.com/en/online-business/track/track-by-container-solution.html?container={conteneur}',
                'prioritaire'  => false,
            ],
            [
                'id'   => 'evergreen',
                'nom'  => 'Evergreen',
                'code' => 'EGLV',
                'tracking_url' => 'https://ct.shipmentlink.com/servlet/TDB1_CargoTracking.do?BL={conteneur}',
                'prioritaire'  => false,
            ],
            [
                'id'   => 'cosco',
                'nom'  => 'COSCO',
                'code' => 'COSU',
                'tracking_url' => 'https://elines.coscoshipping.com/ebusiness/cargoTracking?trackingType=CONTAINER&number={conteneur}',
                'prioritaire'  => false,
            ],
            [
                'id'   => 'one',
                'nom'  => 'ONE (Ocean Network Express)',
                'code' => 'ONEY',
                'tracking_url' => 'https://ecomm.one-line.com/one-ecom/manage-shipment/cargo-tracking?trackingType=CONTAINER&number={conteneur}',
                'prioritaire'  => false,
            ],
    ];

    /** Cache de requête : la liste est relue une fois, pas à chaque appel. */
    private static ?array $tous = null;

    /**
     * Les armateurs proposés à la sélection — actifs uniquement.
     *
     * Les prioritaires en tête : ce sont ceux qu'on suit le plus souvent, et
     * les faire remonter évite de dérouler toute la liste vingt fois par jour.
     */
    public static function all(): array
    {
        return array_values(array_filter(self::registry(), static fn (array $a): bool => $a['actif']));
    }

    /** Tous les armateurs, actifs ou retirés du menu. */
    public static function registry(): array
    {
        if (self::$tous !== null) {
            return self::$tous;
        }

        try {
            $lignes = Database::pdo()->query('
                SELECT id, nom, code, tracking_url, prioritaire, actif
                FROM cargo_carriers
                ORDER BY prioritaire DESC, nom ASC
            ')->fetchAll();
        } catch (Throwable) {
            // La table n'existe pas encore (tout premier appel, avant la
            // migration) : on répond avec la semence plutôt que de faire
            // échouer un écran de sélection.
            return self::$tous = self::seeded();
        }

        if ($lignes === []) {
            return self::$tous = self::seeded();
        }

        return self::$tous = array_map(static fn (array $r): array => [
            'id'   => (string) $r['id'],
            'nom'  => (string) $r['nom'],
            'code' => (string) ($r['code'] ?? ''),
            'tracking_url' => (string) $r['tracking_url'],
            'prioritaire'  => (bool) $r['prioritaire'],
            'actif'        => (bool) $r['actif'],
        ], $lignes);
    }

    /** Le cache est vidé après une écriture, sinon la réponse ignorerait l'ajout. */
    public static function forget(): void
    {
        self::$tous = null;
    }

    /** La semence, à la forme rendue par la table. */
    private static function seeded(): array
    {
        return array_map(
            static fn (array $a): array => $a + ['actif' => true],
            self::BUILTIN,
        );
    }

    public static function ids(): array
    {
        return array_column(self::all(), 'id');
    }

    public static function exists(?string $id): bool
    {
        return $id !== null && in_array($id, self::ids(), true);
    }

    /**
     * Cherche parmi TOUS les armateurs, y compris ceux retirés du menu.
     *
     * Un colis déjà rattaché à un armateur désactivé doit continuer
     * d'afficher son nom et son lien de suivi : le client n'a pas à voir un
     * conteneur orphelin parce qu'on a changé de compagnie depuis.
     */
    public static function find(?string $id): ?array
    {
        foreach (self::registry() as $armateur) {
            if ($armateur['id'] === $id) {
                return $armateur;
            }
        }

        return null;
    }

    /** L'adresse de suivi publique pour ce conteneur, ou null. */
    public static function trackingUrl(?string $id, ?string $conteneur): ?string
    {
        $armateur = self::find($id);

        if ($armateur === null || $conteneur === null || trim($conteneur) === '') {
            return null;
        }

        return str_replace('{conteneur}', rawurlencode(trim($conteneur)), $armateur['tracking_url']);
    }

    /**
     * Contrôle du numéro de conteneur (norme ISO 6346).
     *
     * Quatre lettres — dont la quatrième est toujours U, J ou Z — puis sept
     * chiffres : MSKU1234567. Le dernier chiffre est une clé de contrôle,
     * calculée ci-dessous. La vérifier évite d'envoyer un client suivre un
     * conteneur qui n'existe pas parce qu'un chiffre a sauté à la saisie.
     *
     * @return string|null le message d'erreur, ou null si le numéro est bon
     */
    public static function containerIssue(string $numero): ?string
    {
        $valeur = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $numero));

        if ($valeur === '') {
            return 'Le numéro de conteneur est obligatoire.';
        }

        if (!preg_match('/^[A-Z]{3}[UJZ][0-9]{7}$/', $valeur)) {
            return 'Format attendu : quatre lettres puis sept chiffres, par exemple CSQU3054383.';
        }

        // Chaque lettre vaut un nombre, en sautant les multiples de 11 —
        // c'est la règle de la norme, elle n'a pas d'explication plus simple.
        $valeurs = [];
        $n = 10;
        foreach (range('A', 'Z') as $lettre) {
            if ($n % 11 === 0) {
                $n++;
            }
            $valeurs[$lettre] = $n++;
        }

        $somme = 0;
        for ($i = 0; $i < 10; $i++) {
            $c = $valeur[$i];
            $somme += ($valeurs[$c] ?? (int) $c) * (2 ** $i);
        }

        $cle = $somme % 11 % 10;

        if ($cle !== (int) $valeur[10]) {
            return 'Ce numéro de conteneur est invalide : la clé de contrôle ne correspond pas.';
        }

        return null;
    }

    /** Numéro normalisé : majuscules, sans espaces ni tirets. */
    public static function normalizeContainer(string $numero): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $numero));
    }

    /* ═══════════════════ Saisie d'un armateur ═══════════════════════════ */

    /**
     * L'identifiant déduit du nom : « CMA CGM » → « cma-cgm ».
     *
     * Il sert de clé primaire et se retrouve dans les colis déjà rattachés.
     * Le déduire du nom évite de demander à l'agent d'inventer un code
     * technique, et donne une clé lisible dans la base.
     */
    public static function slug(string $nom): string
    {
        $valeur = strtolower(trim($nom));

        // Les accents d'abord : « Générale » et « Generale » doivent donner
        // la même clé, sinon deux armateurs coexistent pour une compagnie.
        $translit = @iconv('UTF-8', 'ASCII//TRANSLIT', $valeur);
        if (is_string($translit) && $translit !== '') {
            $valeur = $translit;
        }

        $valeur = preg_replace('/[^a-z0-9]+/', '-', strtolower($valeur));

        return trim((string) $valeur, '-');
    }

    /**
     * Contrôle de l'adresse de suivi.
     *
     * `{conteneur}` est obligatoire : sans lui, le bouton du client ouvrirait
     * la page d'accueil de l'armateur au lieu de la fiche de SON conteneur,
     * et l'erreur ne se verrait qu'au premier client qui clique.
     *
     * @return string|null le message d'erreur, ou null si l'adresse est bonne
     */
    public static function trackingUrlIssue(string $url): ?string
    {
        $valeur = trim($url);

        if ($valeur === '') {
            return 'L’adresse de suivi est obligatoire.';
        }

        if (!preg_match('#^https?://#i', $valeur)) {
            return 'L’adresse doit commencer par https://';
        }

        if (!str_contains($valeur, '{conteneur}')) {
            return 'L’adresse doit contenir {conteneur} à l’endroit où le numéro s’insère, '
                . 'par exemple https://www.maersk.com/tracking/{conteneur}';
        }

        if (mb_strlen($valeur) > 255) {
            return 'L’adresse de suivi est trop longue (255 caractères au maximum).';
        }

        return null;
    }
}
