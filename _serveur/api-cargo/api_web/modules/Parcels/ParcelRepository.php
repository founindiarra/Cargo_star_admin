<?php
/**
 * COLIS — ACCÈS AUX DONNÉES
 *
 * Ce fichier ne contient que du SQL. Les règles métier sont dans le service,
 * les points d'entrée HTTP dans le contrôleur. C'est la même séparation que
 * pour les comptes, et pour la même raison : une requête qu'on peut lire
 * sans dérouler trois écrans de conditions se corrige en une minute.
 *
 * La table est partagée par les deux Dashboards. Aucune requête ici ne sait
 * — ni n'a besoin de savoir — laquelle des deux interfaces l'appelle.
 */

declare(strict_types=1);

namespace Modules\Parcels;

use Config\Database;
use Domain\Lifecycle;
use Domain\Phone;
use PDO;

final class ParcelRepository
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::pdo();
    }

    /* ═══════════════════════ Lecture ═══════════════════════════════════ */

    /**
     * Liste filtrée et paginée.
     *
     * @param array $f  search, statut, mode, agence, paiement, expedition, sort, page, per_page
     * @param array|null $scope  agences auxquelles la session est limitée, ou null
     */
    public function paginate(array $f, ?array $scope): array
    {
        [$where, $params] = $this->filters($f, $scope);
        $sql = implode(' AND ', $where);

        $compte = $this->db->prepare("SELECT COUNT(*) FROM cargo_parcels WHERE {$sql}");
        $compte->execute($params);
        $total = (int) $compte->fetchColumn();

        $perPage = min(500, max(1, (int) ($f['per_page'] ?? 50)));
        $page    = max(1, (int) ($f['page'] ?? 1));
        $offset  = ($page - 1) * $perPage;
        $order   = $this->orderClause((string) ($f['sort'] ?? 'recent'));

        $stmt = $this->db->prepare("
            SELECT * FROM cargo_parcels
            WHERE {$sql}
            ORDER BY {$order}
            LIMIT {$perPage} OFFSET {$offset}
        ");
        $stmt->execute($params);
        $lignes = $stmt->fetchAll();

        // Les étapes et les règlements sont chargés en deux requêtes pour
        // toute la page, pas une par colis : à cinquante lignes, la
        // différence se voit.
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $lignes);

        return [
            'rows'     => $lignes,
            'events'   => $this->eventsFor($ids),
            'payments' => $this->paymentsFor($ids),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * Tris acceptés. Toute autre valeur retombe sur « le plus récent
     * d'abord » — c'est là que regarde celui qui vient d'enregistrer.
     */
    private function orderClause(string $sort): string
    {
        return match ($sort) {
            'reference' => 'reference ASC',
            'ancien'    => 'created_at ASC, id ASC',
            'montant'   => 'total DESC, id DESC',
            'solde'     => 'balance DESC, id DESC',
            // « awaiting » ouvre la liste : ce sont les colis annoncés qu'on
            // attend encore, et donc ceux sur lesquels il y a quelque chose à
            // faire. Sans lui dans FIELD(), ils tomberaient en tête par
            // accident — un rang nul — plutôt que par décision.
            'statut'    => "FIELD(status, 'awaiting', 'preparation', 'received', 'departed', 'arrived', 'collected'), created_at DESC",
            default     => 'created_at DESC, id DESC',
        };
    }

    /**
     * Construit le WHERE commun à la liste et aux compteurs.
     *
     * Le cloisonnement par agence est appliqué ici, une seule fois : un agent
     * ne voit que les colis qui touchent son agence, au départ comme à
     * l'arrivée. L'oublier dans les statistiques ferait fuir par les
     * compteurs ce que la liste protège.
     */
    private function filters(array $f, ?array $scope): array
    {
        /*
         * Les colis supprimés sortent de TOUT : liste, recherche et
         * compteurs passent par ce filtre unique. Le poser ici plutôt que
         * dans chaque requête est ce qui garantit qu'aucune n'oublie —
         * un colis supprimé qui reste dans les statistiques est un colis
         * supprimé qui n'en a que le nom.
         */
        $where  = ['deleted_at IS NULL'];
        $params = [];

        if (!empty($f['search'])) {
            $where[] = '(reference LIKE ? OR tracking_code LIKE ? OR recipient_name LIKE ?'
                . ' OR recipient_phone LIKE ? OR sender_name LIKE ? OR product_name LIKE ?)';
            $like = '%' . trim((string) $f['search']) . '%';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }

        /*
         * Colis pas encore rattachés à un conteneur.
         *
         * C'est la file de travail de l'empotage : au moment de charger, on
         * veut voir ce qui reste à affecter, et rien d'autre. Sans ce filtre,
         * l'agent relit toute la liste pour repérer les lignes vides.
         */
        if (isset($f['sans_conteneur']) && $f['sans_conteneur'] !== '') {
            $where[] = filter_var($f['sans_conteneur'], FILTER_VALIDATE_BOOL)
                ? "(container_number IS NULL OR container_number = '')"
                : "(container_number IS NOT NULL AND container_number <> '')";
        }

        $statut = Lifecycle::normalizeStatus($f['statut'] ?? null);
        if ($statut !== null) {
            $where[]  = 'status = ?';
            $params[] = $statut;
        }

        $mode = Lifecycle::normalizeMode($f['mode'] ?? null);
        if ($mode !== null) {
            $where[]  = 'mode = ?';
            $params[] = $mode;
        }

        if (!empty($f['agence'])) {
            $where[]  = '(origin_agency_id = ? OR destination_agency_id = ?)';
            $params[] = $f['agence'];
            $params[] = $f['agence'];
        }

        if (!empty($f['paiement']) && in_array($f['paiement'], Lifecycle::PAYMENT_STATUSES, true)) {
            $where[]  = 'payment_status = ?';
            $params[] = $f['paiement'];
        }

        if (!empty($f['expedition'])) {
            $where[]  = 'shipment_id = ?';
            $params[] = $f['expedition'];
        }

        // Cloisonnement de la session, non négociable côté client.
        if ($scope !== null) {
            if ($scope === []) {
                $where[] = '1 = 0';
            } else {
                $marques = implode(',', array_fill(0, count($scope), '?'));
                $where[] = "(origin_agency_id IN ({$marques}) OR destination_agency_id IN ({$marques}))";
                foreach ([$scope, $scope] as $liste) {
                    foreach ($liste as $agence) {
                        $params[] = $agence;
                    }
                }
            }
        }

        return [$where, $params];
    }

    public function find(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM cargo_parcels WHERE id = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /** Retrouve un colis par sa référence ou son code de suivi — c'est ce que rend un scan. */
    public function findByReference(string $reference): ?array
    {
        $stmt = $this->db->prepare('
            SELECT * FROM cargo_parcels
            WHERE (reference = ? OR tracking_code = ?) AND deleted_at IS NULL
            LIMIT 1
        ');
        $stmt->execute([$reference, $reference]);

        return $stmt->fetch() ?: null;
    }

    public function referenceExists(string $reference): bool
    {
        $stmt = $this->db->prepare('SELECT id FROM cargo_parcels WHERE reference = ? LIMIT 1');
        $stmt->execute([$reference]);

        return (bool) $stmt->fetch();
    }

    /** Étapes de plusieurs colis, groupées par colis. */
    public function eventsFor(array $parcelIds): array
    {
        if ($parcelIds === []) {
            return [];
        }

        $marques = implode(',', array_fill(0, count($parcelIds), '?'));
        $stmt = $this->db->prepare("
            SELECT * FROM cargo_parcel_events
            WHERE parcel_id IN ({$marques})
            ORDER BY date ASC, id ASC
        ");
        $stmt->execute($parcelIds);

        $groupes = [];
        foreach ($stmt->fetchAll() as $row) {
            $groupes[(int) $row['parcel_id']][] = $row;
        }

        return $groupes;
    }

    public function paymentsFor(array $parcelIds): array
    {
        if ($parcelIds === []) {
            return [];
        }

        $marques = implode(',', array_fill(0, count($parcelIds), '?'));
        $stmt = $this->db->prepare("
            SELECT * FROM cargo_payments
            WHERE parcel_id IN ({$marques})
            ORDER BY date ASC, id ASC
        ");
        $stmt->execute($parcelIds);

        $groupes = [];
        foreach ($stmt->fetchAll() as $row) {
            $groupes[(int) $row['parcel_id']][] = $row;
        }

        return $groupes;
    }

    /* ═══════════════════════ Écriture ══════════════════════════════════ */

    /**
     * Les deux clés qui rattacheront ce colis à un compte, un jour.
     *
     * Elles se déduisent du destinataire — jamais saisies à part. Les poser
     * ici, au seul endroit par lequel passent toutes les écritures, est ce
     * qui garantit qu'aucun appelant ne puisse les oublier : un colis
     * enregistré sans elles serait invisible à son destinataire le jour où
     * il installe l'application, et rien ne le signalerait.
     *
     * @return array{0: string, 1: ?string} le numéro comparable, l'adresse
     */
    private function recipientKeys(array $c): array
    {
        $destinataire = json_decode((string) ($c['recipient'] ?? ''), true);
        $destinataire = is_array($destinataire) ? $destinataire : [];

        $telephone = (string) ($c['recipient_phone'] ?? '');
        if (trim($telephone) === '') {
            $telephone = (string) ($destinataire['phone'] ?? '');
        }

        return [
            Phone::local($telephone),
            Phone::email($destinataire['email'] ?? null),
        ];
    }

    public function insert(array $c): int
    {
        [$telephoneLocal, $email] = $this->recipientKeys($c);

        $stmt = $this->db->prepare('
            INSERT INTO cargo_parcels
              (uuid, reference, tracking_code, product_name, description, quantity,
               declared_cost, photos, sender_name, recipient, recipient_kind,
               recipient_account_id, recipient_name, recipient_phone,
               recipient_phone_local, recipient_email,
               origin_agency_id, destination_agency_id,
               destination_city, transfer_fee, transfer_note,
               carrier, container_number, etd,
               mode, cbm, weight_kg,
               status, preparation_skipped, pricing, total, currency,
               paid_amount, balance, payment_status, shipment_id, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');

        $stmt->execute([
            Database::uuid4(),
            $c['reference'], $c['tracking_code'], $c['product_name'], $c['description'],
            $c['quantity'], $c['declared_cost'], $c['photos'], $c['sender_name'],
            $c['recipient'], $c['recipient_kind'], $c['recipient_account_id'],
            $c['recipient_name'], $c['recipient_phone'],
            $telephoneLocal, $email,
            $c['origin_agency_id'], $c['destination_agency_id'],
            $c['destination_city'] ?? null,
            $c['transfer_fee'] ?? 0,
            $c['transfer_note'] ?? null,
            $c['carrier'] ?? null,
            $c['container_number'] ?? null,
            $c['etd'] ?? null,
            $c['mode'], $c['cbm'], $c['weight_kg'],
            $c['status'], $c['preparation_skipped'],
            $c['pricing'], $c['total'], $c['currency'],
            0, $c['total'], 'unpaid',
            $c['shipment_id'], $c['created_by'],
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** Mise à jour partielle : seules les colonnes fournies sont écrites. */
    public function update(int $id, array $champs): void
    {
        if ($champs === []) {
            return;
        }

        /*
         * Le destinataire change — donc les clés de rapprochement aussi.
         *
         * Un agent qui corrige un chiffre du numéro corrige, du même geste,
         * le compte auquel le colis se rattachera. Recalculer ici plutôt
         * qu'à l'appel évite le cas qui se voit mal : un numéro corrigé,
         * une clé restée sur l'ancienne valeur, et un colis qui apparaît
         * chez le mauvais client.
         */
        if (isset($champs['recipient']) || isset($champs['recipient_phone'])) {
            $actuel = $this->find($id) ?? [];

            [$telephoneLocal, $email] = $this->recipientKeys([
                'recipient'       => $champs['recipient'] ?? ($actuel['recipient'] ?? ''),
                'recipient_phone' => $champs['recipient_phone'] ?? ($actuel['recipient_phone'] ?? ''),
            ]);

            $champs['recipient_phone_local'] = $telephoneLocal;
            $champs['recipient_email']       = $email;
        }

        $sets   = [];
        $params = [];
        foreach ($champs as $colonne => $valeur) {
            $sets[]   = "{$colonne} = ?";
            $params[] = $valeur;
        }
        $params[] = $id;

        $this->db->prepare('UPDATE cargo_parcels SET ' . implode(', ', $sets) . ' WHERE id = ?')
            ->execute($params);
    }

    /**
     * Marque un colis comme supprimé.
     *
     * Rien n'est effacé : ni le colis, ni ses étapes, ni ses règlements. Un
     * DELETE réel emporterait la réponse à « qui l'a supprimé, quand, et
     * pourquoi » — précisément la question qu'on pose quand un colis manque
     * à l'appel, et qu'un encaissement figure en caisse sans contrepartie.
     *
     * Pour l'agent, l'effet est celui d'une suppression : le colis quitte
     * les listes, la recherche et les compteurs. Pour l'administrateur, il
     * reste explicable.
     */
    public function softDelete(int $id, string $par, string $motif): void
    {
        $this->db->prepare('
            UPDATE cargo_parcels
            SET deleted_at = NOW(), deleted_by = ?, deleted_reason = ?
            WHERE id = ? AND deleted_at IS NULL
        ')->execute([$par, $motif, $id]);
    }

    /**
     * Effacement définitif.
     *
     * Conservé pour les reprises de base et les tests ; aucun point d'entrée
     * HTTP n'y mène. La suppression du produit passe par `softDelete()`.
     */
    public function delete(int $id): void
    {
        // Les étapes et les règlements n'ont plus d'objet sans leur colis.
        $this->db->prepare('DELETE FROM cargo_parcel_events WHERE parcel_id = ?')->execute([$id]);
        $this->db->prepare('DELETE FROM cargo_payments WHERE parcel_id = ?')->execute([$id]);
        $this->db->prepare('DELETE FROM cargo_parcels WHERE id = ?')->execute([$id]);
    }

    public function addEvent(int $parcelId, array $e): void
    {
        $stmt = $this->db->prepare('
            INSERT INTO cargo_parcel_events
              (uuid, parcel_id, status, date, agency_id, agent_id, agent_name,
               note, scheduled_departure, via_batch, via_scan, source)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');

        $stmt->execute([
            Database::uuid4(), $parcelId, $e['status'], $e['date'],
            $e['agency_id'], $e['agent_id'], $e['agent_name'],
            $e['note'], $e['scheduled_departure'],
            $e['via_batch'] ? 1 : 0, $e['via_scan'] ? 1 : 0, $e['source'],
        ]);
    }

    public function addPayment(int $parcelId, array $p): void
    {
        $stmt = $this->db->prepare('
            INSERT INTO cargo_payments
              (uuid, parcel_id, amount, date, method, agent_id, agent_name, reference, source)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');

        $stmt->execute([
            Database::uuid4(), $parcelId, $p['amount'], $p['date'], $p['method'],
            $p['agent_id'], $p['agent_name'], $p['reference'], $p['source'],
        ]);
    }

    /**
     * Recalcule l'encaissé et le solde depuis la table des règlements.
     *
     * Les trois colonnes du colis sont un cache : elles évitent d'agréger
     * `cargo_payments` à chaque affichage de liste. Ce recalcul est le seul
     * endroit qui les écrit, pour qu'elles ne puissent pas dériver.
     */
    public function refreshPayment(int $parcelId): array
    {
        $stmt = $this->db->prepare('SELECT COALESCE(SUM(amount), 0) FROM cargo_payments WHERE parcel_id = ?');
        $stmt->execute([$parcelId]);
        $encaisse = round((float) $stmt->fetchColumn(), 2);

        $colis = $this->find($parcelId);
        $total = (float) ($colis['total'] ?? 0);

        $solde  = round(max(0, $total - $encaisse), 2);
        $statut = Lifecycle::paymentStatus($total, $encaisse);

        $this->update($parcelId, [
            'paid_amount'    => $encaisse,
            'balance'        => $solde,
            'payment_status' => $statut,
        ]);

        return ['paid_amount' => $encaisse, 'balance' => $solde, 'payment_status' => $statut];
    }

    /* ═══════════════════════ Compteurs ═════════════════════════════════ */

    /**
     * Compteurs de l'en-tête des deux Dashboards.
     *
     * Ils portent sur tout le périmètre visible par la session — pas sur la
     * page affichée. Un tableau de bord qui compte ce qu'il montre ne compte
     * rien d'utile.
     */
    public function stats(?array $scope): array
    {
        [$where, $params] = $this->filters([], $scope);
        $sql = implode(' AND ', $where);

        // Le GROUP BY se place après le WHERE : le passer dans la même
        // chaîne que le SELECT produirait du SQL invalide.
        $ligne = static function (string $select, string $groupBy = '') use ($sql, $params) {
            $stmt = Database::pdo()->prepare(
                "SELECT {$select} FROM cargo_parcels WHERE {$sql} {$groupBy}"
            );
            $stmt->execute($params);
            return $stmt;
        };

        $total = (int) $ligne('COUNT(*)')->fetchColumn();

        // `allStatuses()` et non `STATUSES` : « À recevoir » doit avoir sa
        // case, même à zéro. Un compteur absent se lit comme « pas de
        // colis à recevoir » aussi bien qu'un compteur à zéro — sauf que
        // l'interface, elle, n'affiche rien du tout.
        $parStatut = array_fill_keys(Lifecycle::allStatuses(), 0);
        foreach ($ligne('status, COUNT(*) AS n', 'GROUP BY status')->fetchAll() as $row) {
            $parStatut[$row['status']] = (int) $row['n'];
        }

        $parMode = array_fill_keys(Lifecycle::MODES, 0);
        foreach ($ligne('mode, COUNT(*) AS n', 'GROUP BY mode')->fetchAll() as $row) {
            $parMode[$row['mode']] = (int) $row['n'];
        }

        $parPaiement = array_fill_keys(Lifecycle::PAYMENT_STATUSES, 0);
        foreach ($ligne('payment_status, COUNT(*) AS n', 'GROUP BY payment_status')->fetchAll() as $row) {
            $parPaiement[$row['payment_status']] = (int) $row['n'];
        }

        $montants = $ligne(
            'COALESCE(SUM(total),0) AS du, COALESCE(SUM(paid_amount),0) AS encaisse, COALESCE(SUM(balance),0) AS solde'
        )->fetch();

        return [
            'total'          => $total,
            'par_statut'     => $parStatut,
            'par_mode'       => $parMode,
            'par_paiement'   => $parPaiement,
            'montant_du'     => round((float) $montants['du'], 2),
            'montant_encaisse' => round((float) $montants['encaisse'], 2),
            'montant_solde'  => round((float) $montants['solde'], 2),
            'non_payes'      => $parPaiement['unpaid'] + $parPaiement['partial'],
            'devise'         => 'USD',
        ];
    }
}
