<?php
/**
 * CONSULTATION SANS COMPTE — « OÙ EST MON COLIS ? »
 *
 * Beaucoup de destinataires ne créeront jamais de compte. Ils ont commandé
 * une fois, ils attendent un carton, et on leur demanderait un mot de passe
 * pour savoir si le navire est arrivé. Ils appellent l'agence à la place, et
 * quelqu'un décroche pour lire un écran à voix haute.
 *
 * Ce point d'entrée remplace cet appel : le numéro de téléphone donné à
 * l'agent au moment de l'enregistrement suffit à retrouver ses colis.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  CE QUE CELA COÛTE, ET CE QU'ON FAIT POUR LE LIMITER
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Un numéro de téléphone n'est pas un secret. Un voisin le connaît, un
 * commerçant l'a dans son carnet, et une machine peut les essayer en série.
 * Il faut donc l'admettre franchement : **cette porte est ouverte à qui
 * connaît le numéro**. C'est le prix du service, et il se paie en réduisant
 * ce qu'on met derrière la porte, pas en prétendant qu'elle est fermée.
 *
 * Trois garde-fous, dans cet ordre d'importance :
 *
 *   1. **La réponse est volontairement pauvre.** Référence, étape, ville,
 *      dates, conteneur. Pas de montant, pas de photo, pas d'expéditeur,
 *      pas de solde à payer, pas d'adresse. Le nom du destinataire est
 *      masqué : « Kouassi J. » — assez pour reconnaître son propre colis,
 *      pas assez pour constituer un fichier.
 *
 *   2. **Le numéro doit être complet.** Huit chiffres au moins. Un préfixe
 *      renverrait les colis de toute une tranche d'abonnés.
 *
 *   3. **Le débit est limité**, par origine et par numéro. Cela n'arrête pas
 *      quelqu'un de patient ; cela arrête l'aspiration en masse, qui est la
 *      menace réelle.
 *
 * Le jour où cela ne suffira plus — un client mécontent, un concurrent
 * curieux — la suite est un code à quatre chiffres envoyé par SMS avant
 * d'afficher la liste. Elle demande un fournisseur SMS et un budget ; elle
 * n'est pas écrite ici pour cette raison, et pour aucune autre.
 */

declare(strict_types=1);

namespace Modules\Parcels;

use Config\Database;
use Core\Request;
use Core\Response;
use Domain\Carriers;
use Domain\Lifecycle;
use Domain\Phone;
use PDO;
use Throwable;

final class GuestController
{
    /** Consultations tolérées depuis une même origine en dix minutes. */
    private const BURST_IP = 10;

    /** Consultations tolérées depuis une même origine dans la journée. */
    private const DAILY_IP = 60;

    /**
     * Consultations tolérées pour un même numéro, toutes origines
     * confondues, en dix minutes.
     *
     * Un abonné qui recharge sa page trois fois reste sous la barre ; une
     * machine qui martèle le même numéro depuis dix adresses est arrêtée.
     */
    private const BURST_PHONE = 15;

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::pdo();
    }

    /**
     * Les colis rattachés à un numéro, en lecture seule et sans compte.
     *
     * `POST` et non `GET` : le numéro est une donnée personnelle, et un
     * `GET` le déposerait dans les journaux du serveur, dans l'historique du
     * navigateur et dans l'en-tête `Referer` de la page suivante.
     */
    public function lookup(): never
    {
        $saisi = (string) Request::input('telephone', Request::input('phone', ''));
        $local = Phone::local($saisi);

        if (!Phone::complete($saisi)) {
            Response::invalid(
                ['telephone' => 'Entrez le numéro complet, tel qu’il a été donné à l’agence.'],
                'Numéro incomplet.',
            );
        }

        $ip = Request::ip();

        if (!$this->allowed($ip, $local)) {
            Response::fail(
                'trop_de_recherches',
                'Trop de recherches en peu de temps. Réessayez dans quelques minutes.',
                429,
            );
        }

        $colis = $this->parcelsOf($local);
        $this->record($ip, $local, count($colis));

        /*
         * Une liste vide n'est pas une erreur, et le message ne dit pas
         * « ce numéro est inconnu » : ce serait confirmer à un curieux
         * qu'un numéro figure ou non au fichier. Il dit ce qu'il faut
         * faire ensuite, ce qui est utile au client et muet pour l'autre.
         */
        Response::ok(
            $colis,
            $colis === []
                ? 'Aucun colis trouvé pour ce numéro. Vérifiez le numéro donné à l’agence lors de l’envoi.'
                : '',
            ['total' => count($colis), 'telephone' => $this->maskPhone($local)],
        );
    }

    /* ═══════════════════════ Lecture ═══════════════════════════════════ */

    /**
     * Les colis du numéro, réduits à ce qui se dit sans risque.
     *
     * La sélection est nominative — colonne par colonne — et non `SELECT *`
     * suivi d'un tri. La différence compte : avec `SELECT *`, une colonne
     * ajoutée demain (une adresse de livraison, une remise négociée) se
     * retrouverait publiée sans que personne ne l'ait décidé.
     */
    private function parcelsOf(string $local): array
    {
        $stmt = $this->db->prepare('
            SELECT reference, tracking_code, product_name, quantity,
                   status, mode, destination_city, recipient_name,
                   carrier, container_number, etd, eta, arrived_at,
                   collected_at, created_at
            FROM cargo_parcels
            WHERE recipient_phone_local = ? AND deleted_at IS NULL
            ORDER BY created_at DESC, id DESC
            LIMIT 50
        ');
        $stmt->execute([$local]);

        return array_map(fn (array $r): array => $this->present($r), $stmt->fetchAll());
    }

    /** Un colis tel qu'un invité a le droit de le voir. */
    private function present(array $r): array
    {
        $armateur = Carriers::find($r['carrier'] ?? null);

        return [
            'reference'    => $r['reference'],
            'trackingCode' => $r['tracking_code'],
            'productName'  => $r['product_name'],
            'quantity'     => (int) $r['quantity'],
            'status'       => $r['status'],
            'statusLabel'  => Lifecycle::label((string) $r['status']),
            'mode'         => $r['mode'],
            'destinationCity' => $r['destination_city'],
            // Masqué : reconnaître son colis, oui ; lire l'annuaire, non.
            'recipientName'   => $this->maskName((string) ($r['recipient_name'] ?? '')),
            'carrierName'     => $armateur['nom'] ?? null,
            'containerNumber' => $r['container_number'],
            'trackingUrl'     => Carriers::trackingUrl($r['carrier'] ?? null, $r['container_number'] ?? null),
            'etd'         => $r['etd'],
            'eta'         => $r['eta'],
            'arrivedAt'   => $r['arrived_at'],
            'collectedAt' => $r['collected_at'],
            'createdAt'   => $r['created_at'],

            /*
             * Ce qui n'est PAS ici, et pourquoi : le montant et le solde
             * (une somme due est une information sur la solvabilité de
             * quelqu'un), les photos (elles montrent la marchandise),
             * l'expéditeur, et le numéro de téléphone lui-même — le
             * renvoyer permettrait de confirmer un numéro deviné.
             */
        ];
    }

    /**
     * « Kouassi Jean-Baptiste » → « Kouassi J. ».
     *
     * Le premier mot en entier, l'initiale des suivants. Le destinataire
     * reconnaît son nom du premier coup d'œil ; un tiers qui essaie des
     * numéros n'en tire pas un annuaire.
     */
    private function maskName(string $nom): string
    {
        $mots = preg_split('/\s+/u', trim($nom), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($mots === []) {
            return '';
        }

        $masque = [array_shift($mots)];

        foreach ($mots as $mot) {
            $masque[] = mb_substr($mot, 0, 1) . '.';
        }

        return implode(' ', $masque);
    }

    /** « 07010340 » → « 07•••340 » : de quoi vérifier sa propre saisie. */
    private function maskPhone(string $local): string
    {
        $taille = strlen($local);

        if ($taille <= 5) {
            return $local;
        }

        return substr($local, 0, 2) . str_repeat('•', $taille - 5) . substr($local, -3);
    }

    /* ═══════════════════════ Limitation de débit ═══════════════════════ */

    /**
     * Vrai quand la consultation reste dans les bornes.
     *
     * En cas de panne du compteur, on laisse passer : un journal
     * indisponible ne doit pas empêcher un client de suivre son colis. Le
     * compteur est une digue, pas une serrure — la protection réelle est la
     * pauvreté de la réponse.
     */
    private function allowed(string $ip, string $local): bool
    {
        try {
            $compter = function (string $where, array $params): int {
                $stmt = $this->db->prepare("SELECT COUNT(*) AS total FROM cargo_lookups WHERE {$where}");
                $stmt->execute($params);

                return (int) ($stmt->fetch()['total'] ?? 0);
            };

            if ($compter('ip = ? AND created_at > (NOW() - INTERVAL 10 MINUTE)', [$ip]) >= self::BURST_IP) {
                return false;
            }

            if ($compter('ip = ? AND created_at > (NOW() - INTERVAL 1 DAY)', [$ip]) >= self::DAILY_IP) {
                return false;
            }

            if ($compter('telephone = ? AND created_at > (NOW() - INTERVAL 10 MINUTE)', [$local]) >= self::BURST_PHONE) {
                return false;
            }
        } catch (Throwable) {
            return true;
        }

        return true;
    }

    /** Inscrit la consultation au compteur. */
    private function record(string $ip, string $local, int $trouves): void
    {
        try {
            $this->db
                ->prepare('INSERT INTO cargo_lookups (ip, telephone, trouves) VALUES (?, ?, ?)')
                ->execute([$ip, $local, min($trouves, 65535)]);
        } catch (Throwable) {
            // Un compteur qui n'écrit pas ne doit pas casser la réponse.
        }
    }
}
