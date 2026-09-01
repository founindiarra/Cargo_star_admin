<?php
/**
 * COLIS — RÈGLES ET MISE EN FORME
 *
 * Entre le dépôt, qui ne sait que lire et écrire, et le contrôleur, qui ne
 * sait que répondre en HTTP. C'est ici que vivent la validation, les
 * garde-fous et la traduction d'une ligne SQL vers l'objet que les deux
 * Dashboards attendent.
 *
 * Cet objet est celui que les deux interfaces manipulaient déjà chacune de
 * son côté — `types/parcel.ts` côté mobile, le même en JavaScript côté web.
 * Le rendre à l'identique est ce qui permet de brancher les deux fronts sans
 * réécrire leurs écrans.
 */

declare(strict_types=1);

namespace Modules\Parcels;

use Core\Validator;
use Domain\Agencies;
use Domain\Carriers;
use Domain\Lifecycle;

final class ParcelService
{
    public function __construct(private ParcelRepository $repo)
    {
    }

    /* ═══════════════════════ Mise en forme ═════════════════════════════ */

    /**
     * Ligne SQL → colis, tel que l'attendent les deux Dashboards.
     *
     * Les noms sont ceux du métier (`originAgencyId`, `preparationSkipped`)
     * et non ceux des colonnes : la base parle SQL, les interfaces parlent
     * colis, et la traduction vit ici plutôt que dupliquée dans deux fronts.
     */
    public function present(array $row, array $events = [], array $payments = []): array
    {
        $pricing = $this->decode($row['pricing']);
        $total   = (float) $row['total'];

        return [
            'id'        => (string) $row['id'],
            'uuid'      => $row['uuid'],
            'reference' => $row['reference'],
            'trackingCode' => $row['tracking_code'],

            'productName'  => $row['product_name'],
            'description'  => $row['description'],
            'quantity'     => (int) $row['quantity'],
            'declaredCost' => (float) $row['declared_cost'],
            'photos'       => $this->decode($row['photos']) ?: [],

            'senderName' => $row['sender_name'],
            'recipient'  => $this->decode($row['recipient']) ?: [
                'kind'  => $row['recipient_kind'],
                'name'  => $row['recipient_name'],
                'phone' => $row['recipient_phone'],
            ],

            'originAgencyId'      => $row['origin_agency_id'],
            'destinationAgencyId' => $row['destination_agency_id'],
            // Ville réellement desservie : Abidjan pour la plupart, Bouaké
            // pour ceux qui repartent par la route. À défaut, la ville du
            // destinataire, puis celle de l'agence — dans cet ordre, pour
            // qu'une étiquette ne sorte jamais sans destination.
            'destinationCity'     => $row['destination_city']
                ?: (Agencies::find($row['destination_agency_id'])['ville'] ?? null),
            'transfer' => [
                'fee'  => (float) ($row['transfer_fee'] ?? 0),
                'note' => $row['transfer_note'] ?? null,
            ],
            // Libellés joints pour que les deux interfaces n'aient pas à
            // tenir la liste des agences en dur pour afficher une ligne.
            'originAgency'        => Agencies::find($row['origin_agency_id'])['ville'] ?? null,
            'destinationAgency'   => Agencies::find($row['destination_agency_id'])['ville'] ?? null,

            'mode'     => $row['mode'],
            'cbm'      => $row['cbm'] === null ? null : (float) $row['cbm'],
            'weightKg' => $row['weight_kg'] === null ? null : (float) $row['weight_kg'],

            'status'             => $row['status'],
            'preparationSkipped' => (bool) $row['preparation_skipped'],
            // Vrai pour un colis annoncé depuis l'application : c'est ce qui
            // ajoute l'étape « À recevoir » devant la frise, et rien que pour
            // ces colis-là.
            'declaredByClient'   => (bool) ($row['declared_by_client'] ?? 0),
            'cycle'              => Lifecycle::cycleFor(
                (bool) $row['preparation_skipped'],
                (bool) ($row['declared_by_client'] ?? 0),
            ),
            'events'             => array_map([$this, 'presentEvent'], $events),

            /*
             * Transport maritime — armateur, conteneur et les deux dates.
             *
             * `eta` est ce que l'armateur annonce et qui bouge au gré des
             * retards ; `arrivedAt` est ce qui s'est réellement passé. C'est
             * l'écart entre les deux qui informe le client, donc on ne les
             * confond jamais.
             */
            'shipping' => [
                'carrier'        => $row['carrier'] ?? null,
                'carrierName'    => Carriers::find($row['carrier'] ?? null)['nom'] ?? null,
                'containerNumber' => $row['container_number'] ?? null,
                // Départ prévu et arrivée prévue vivent côte à côte : un
                // client demande d'abord « c'est parti ? », puis « ça
                // arrive quand ? ». Une seule date répondrait mal aux deux.
                'etd'            => $row['etd'] ?? null,
                'eta'            => $row['eta'] ?? null,
                'etaSource'      => $row['eta_source'] ?? null,
                'arrivedAt'      => $row['arrived_at'] ?? null,
                // Page de suivi publique de l'armateur, prête à ouvrir.
                'trackingUrl'    => Carriers::trackingUrl($row['carrier'] ?? null, $row['container_number'] ?? null),
            ],

            'pricing' => $pricing ?: null,
            'payment' => [
                'total'      => $total,
                'paidAmount' => (float) $row['paid_amount'],
                'balance'    => (float) $row['balance'],
                'status'     => $row['payment_status'],
                'entries'    => array_map([$this, 'presentPayment'], $payments),
            ],

            /*
             * Le retrait, tel qu'il s'est passé au guichet.
             *
             * `by` est la personne qui a EMPORTÉ le colis, pas l'agent qui a
             * posé l'étape — celui-là figure dans l'événement. La liste
             * affiche cette colonne pour répondre à « qui est venu le
             * chercher, et quand », question qui se pose quand un client
             * affirme n'avoir rien reçu.
             */
            'collection' => [
                'at' => $row['collected_at'] ?? null,
                'by' => $row['collected_by'] ?? null,
            ],

            'shipmentId' => $row['shipment_id'],
            'createdAt'  => $row['created_at'],
            'createdBy'  => $row['created_by'],
            'updatedAt'  => $row['updated_at'],
        ];
    }

    private function presentEvent(array $e): array
    {
        return [
            'id'         => (string) $e['id'],
            'status'     => $e['status'],
            'date'       => $e['date'],
            'recordedAt' => $e['recorded_at'],
            'agencyId'   => $e['agency_id'],
            'agentId'    => $e['agent_id'] === null ? null : (string) $e['agent_id'],
            'agentName'  => $e['agent_name'],
            'note'       => $e['note'],
            'scheduledDeparture' => $e['scheduled_departure'],
            'viaBatch'   => (bool) $e['via_batch'],
            'viaScan'    => (bool) $e['via_scan'],
            // D'où vient l'étape : c'est ce qui permet de voir, depuis le
            // web, qu'un agent l'a posée depuis son téléphone.
            'source'     => $e['source'],
        ];
    }

    private function presentPayment(array $p): array
    {
        return [
            'id'        => (string) $p['id'],
            'amount'    => (float) $p['amount'],
            'date'      => $p['date'],
            'method'    => $p['method'],
            'agentId'   => $p['agent_id'] === null ? null : (string) $p['agent_id'],
            'agentName' => $p['agent_name'],
            'reference' => $p['reference'],
            'source'    => $p['source'],
        ];
    }

    private function decode(mixed $json): mixed
    {
        if (!is_string($json) || $json === '') {
            return null;
        }

        return json_decode($json, true);
    }

    /* ═══════════════════════ Validation ════════════════════════════════ */

    /**
     * Contrôle la saisie d'un colis.
     *
     * @return array{0: array, 1: array} [erreurs par champ, valeurs propres]
     */
    public function validate(array $entree, bool $creation): array
    {
        $erreurs = [];
        $propre  = [];

        /* — Marchandise — */
        if ($creation || array_key_exists('description', $entree)) {
            $description = Validator::text($entree['description'] ?? '');
            if ($description === '') {
                $erreurs['description'] = 'La description de la marchandise est obligatoire.';
            }
            $propre['description'] = $description;
        }

        if (array_key_exists('productName', $entree)) {
            $propre['product_name'] = Validator::text($entree['productName']) ?: null;
        }

        if ($creation || array_key_exists('quantity', $entree)) {
            $quantite = (int) ($entree['quantity'] ?? 1);
            if ($quantite < 1) {
                $erreurs['quantity'] = 'La quantité doit être d’au moins 1.';
            }
            $propre['quantity'] = max(1, $quantite);
        }

        if (array_key_exists('declaredCost', $entree)) {
            $valeur = (float) $entree['declaredCost'];
            if ($valeur < 0) {
                $erreurs['declaredCost'] = 'La valeur déclarée ne peut pas être négative.';
            }
            $propre['declared_cost'] = max(0, $valeur);
        }

        if (array_key_exists('photos', $entree)) {
            $photos = is_array($entree['photos']) ? array_values(array_filter($entree['photos'], 'is_string')) : [];
            $propre['photos'] = json_encode($photos, JSON_UNESCAPED_UNICODE);
        }

        /* — Trajet — */
        foreach ([['originAgencyId', 'origin_agency_id'], ['destinationAgencyId', 'destination_agency_id']] as [$champ, $colonne]) {
            if (!$creation && !array_key_exists($champ, $entree)) {
                continue;
            }

            $agence = Validator::text($entree[$champ] ?? '');
            if ($agence === '') {
                if ($creation) {
                    $erreurs[$champ] = 'L’agence est obligatoire.';
                }
                continue;
            }

            if (!Agencies::exists($agence)) {
                $erreurs[$champ] = 'Cette agence n’existe pas dans le réseau.';
                continue;
            }

            $propre[$colonne] = $agence;
        }

        if (array_key_exists('senderName', $entree)) {
            $propre['sender_name'] = Validator::text($entree['senderName']) ?: null;
        }

        /*
         * Ville de livraison et supplément de transfert.
         *
         * `destinationAgencyId` désigne l'agence où le conteneur est
         * dédouané — Abidjan. La ville de livraison est autre chose : un
         * colis pour Bouaké est dédouané à Abidjan puis repart par la
         * route. Les confondre ferait croire à une agence de Bouaké qui
         * n'existe pas.
         */
        if (array_key_exists('destinationCity', $entree)) {
            $propre['destination_city'] = Validator::text($entree['destinationCity']) ?: null;
        }

        if (array_key_exists('transferFee', $entree)) {
            $frais = (float) $entree['transferFee'];

            if ($frais < 0) {
                $erreurs['transferFee'] = 'Le supplément de transfert ne peut pas être négatif.';
            }

            $propre['transfer_fee'] = max(0.0, $frais);
        }

        if (array_key_exists('transferNote', $entree)) {
            // Tronqué à la largeur de la colonne : sans cela, une note
            // trop longue ferait échouer l'écriture entière du colis.
            $propre['transfer_note'] = mb_substr(Validator::text($entree['transferNote']), 0, 200) ?: null;
        }

        /* — Destinataire — */
        if ($creation || array_key_exists('recipient', $entree)) {
            $recipient = is_array($entree['recipient'] ?? null) ? $entree['recipient'] : [];
            $nom   = Validator::text($recipient['name'] ?? '');
            $tel   = Validator::phone($recipient['phone'] ?? '');
            $genre = ($recipient['kind'] ?? 'guest') === 'account' ? 'account' : 'guest';

            if ($nom === '') {
                $erreurs['recipient'] = 'Le nom du destinataire est obligatoire.';
            }

            $propre['recipient'] = json_encode([
                'kind'      => $genre,
                'accountId' => Validator::text($recipient['accountId'] ?? '') ?: null,
                'name'      => $nom,
                'phone'     => $tel,
                'email'     => Validator::email($recipient['email'] ?? '') ?: null,
                'city'      => Validator::text($recipient['city'] ?? ''),
                'country'   => Validator::text($recipient['country'] ?? ''),
            ], JSON_UNESCAPED_UNICODE);

            $propre['recipient_kind']       = $genre;
            $propre['recipient_account_id'] = Validator::text($recipient['accountId'] ?? '') ?: null;
            $propre['recipient_name']       = $nom;
            $propre['recipient_phone']      = $tel ?: null;
        }

        /* — Transport et mesure — */
        if ($creation || array_key_exists('mode', $entree)) {
            $mode = Lifecycle::normalizeMode($entree['mode'] ?? 'sea');
            if ($mode === null) {
                $erreurs['mode'] = 'Mode de transport inconnu : maritime, aérien ou groupage.';
                $mode = 'sea';
            }
            $propre['mode'] = $mode;
        }

        if (array_key_exists('cbm', $entree)) {
            $propre['cbm'] = $entree['cbm'] === null ? null : max(0, (float) $entree['cbm']);
        }
        if (array_key_exists('weightKg', $entree)) {
            $propre['weight_kg'] = $entree['weightKg'] === null ? null : max(0, (float) $entree['weightKg']);
        }

        if (array_key_exists('preparationSkipped', $entree)) {
            $propre['preparation_skipped'] = !empty($entree['preparationSkipped']) ? 1 : 0;
        }

        if (array_key_exists('shipmentId', $entree)) {
            $propre['shipment_id'] = Validator::text($entree['shipmentId']) ?: null;
        }

        /* — Transport maritime —
         *
         * Armateur, conteneur et date de départ prévue sont acceptés dès la
         * création. L'agent qui enregistre un colis en Chine sait déjà, le
         * plus souvent, dans quel conteneur il part : le lui faire ressaisir
         * dans un second écran, colis par colis, c'est la garantie qu'une
         * partie du lot restera sans conteneur.
         *
         * Les trois champs restent facultatifs — un colis peut entrer à
         * l'entrepôt avant d'être affecté à un navire.
         */
        if (array_key_exists('carrier', $entree)) {
            $armateur = Validator::text($entree['carrier']);

            if ($armateur === '') {
                $propre['carrier'] = null;
            } elseif (!Carriers::exists($armateur)) {
                $erreurs['carrier'] = 'Armateur inconnu.';
            } else {
                $propre['carrier'] = $armateur;
            }
        }

        if (array_key_exists('containerNumber', $entree)) {
            $conteneur = Validator::text($entree['containerNumber']);

            if ($conteneur === '') {
                $propre['container_number'] = null;
            } else {
                /*
                 * Le numéro est vérifié selon la norme ISO 6346 : quatre
                 * lettres, sept chiffres, dont le dernier est une clé de
                 * contrôle. Un chiffre qui saute à la saisie enverrait le
                 * client suivre un conteneur qui n'existe pas — et le lien
                 * de suivi mènerait à une page vide sans rien expliquer.
                 */
                $souci = Carriers::containerIssue($conteneur);

                if ($souci !== null) {
                    $erreurs['containerNumber'] = $souci;
                } else {
                    $propre['container_number'] = Carriers::normalizeContainer($conteneur);
                }
            }
        }

        /*
         * Tarif négocié, saisi dès l'enregistrement.
         *
         * C'est le chiffre qu'on annonce au comptoir à un client régulier :
         * « pour vous, 40 000 le mètre cube ». Le porter ici plutôt que par
         * une remise en pourcentage évite d'avoir à convertir de tête, et
         * c'est ce prix-là que le client vérifiera sur sa facture.
         *
         * Zéro est refusé : un transport gratuit se décide par un prix
         * imposé et un motif, pas par un tarif nul qu'on aurait pu taper
         * par accident.
         */
        if (array_key_exists('unitRate', $entree)) {
            $negocie = $entree['unitRate'];

            if ($negocie === null || $negocie === '') {
                $propre['unit_rate_override'] = null;
            } else {
                $valeur = (float) $negocie;

                if ($valeur <= 0) {
                    $erreurs['unitRate'] = 'Le tarif négocié doit être supérieur à zéro.';
                } else {
                    $propre['unit_rate_override'] = $valeur;
                }
            }
        }

        if (array_key_exists('etd', $entree)) {
            $depart = Validator::text($entree['etd']);

            if ($depart === '') {
                $propre['etd'] = null;
            } else {
                $horodatage = strtotime($depart);

                if ($horodatage === false) {
                    $erreurs['etd'] = 'Date de départ prévue illisible.';
                } else {
                    $propre['etd'] = date('Y-m-d H:i:s', $horodatage);
                }
            }
        }

        return [$erreurs, $propre];
    }

    /**
     * La mesure servant au calcul, selon le mode.
     *
     * Un colis aérien sans poids, ou maritime sans volume, ne peut pas être
     * tarifé : mieux vaut le refuser à la saisie qu'afficher un montant nul
     * que personne ne comprendra.
     */
    public function measureFor(string $mode, ?float $cbm, ?float $weightKg): ?float
    {
        $mesure = Lifecycle::unitFor($mode) === 'kg' ? $weightKg : $cbm;

        return $mesure !== null && $mesure > 0 ? $mesure : null;
    }

    /** Référence unique — on retente si le tirage tombe sur une existante. */
    public function newReference(): string
    {
        for ($essai = 0; $essai < 12; $essai++) {
            $reference = Lifecycle::makeReference();
            if (!$this->repo->referenceExists($reference)) {
                return $reference;
            }
        }

        // Douze collisions d'affilée n'arrivent pas ; on ne laisse pas pour
        // autant la création échouer sans issue.
        return 'CS-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
    }
}
