<?php
/**
 * EXPÉDITIONS — POINTS D'ENTRÉE HTTP
 *
 * Une expédition, c'est un conteneur : un connaissement, un armateur, un
 * numéro, une date de départ, et les colis qui sont dedans.
 *
 * ── Pourquoi elle commande les colis ────────────────────────────────────
 *
 * Un conteneur part, arrive, est dédouané d'un bloc. Les quarante colis
 * qu'il transporte franchissent donc les mêmes étapes au même instant :
 * les faire avancer un par un, c'est quarante gestes pour un seul
 * événement réel — et, en pratique, une partie du conteneur qui reste
 * marquée « en préparation » alors que le navire est à quai.
 *
 * Poser une étape sur l'expédition la pose donc sur tous ses colis.
 *
 * ── L'exception : le retrait ────────────────────────────────────────────
 *
 * « Retiré » ne se propage JAMAIS. Un conteneur arrivé n'est pas un
 * conteneur vidé : les clients viennent chercher leur carton l'un après
 * l'autre, sur des jours, chacun avec sa date et la personne qui l'emporte.
 * Propager cette étape marquerait comme remis des colis encore en entrepôt,
 * et effacerait la seule trace qui dit qui est venu les chercher.
 */

declare(strict_types=1);

namespace Modules\Shipments;

use Config\Database;
use Core\Auth;
use Core\Request;
use Core\Response;
use Core\Validator;
use Domain\Agencies;
use Domain\Carriers;
use Domain\Lifecycle;
use Domain\Roles;
use Modules\Shared\ActivityLog;
use PDO;
use Throwable;

final class ShipmentController
{
    /**
     * Étapes qui se propagent aux colis du conteneur.
     *
     * « Retiré » n'y figure pas, et c'est tout l'objet de cette liste : voir
     * plus haut.
     */
    private const CASCADING = ['preparation', 'received', 'departed', 'arrived'];

    /** Statuts d'un conteneur encore chargeable : il n'est pas parti. */
    private const OPEN = ['preparation', 'received'];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::pdo();
    }

    /* ═══════════════════════ Lecture ═══════════════════════════════════ */

    /**
     * Liste des expéditions.
     *
     * `ouvertes=1` ne rend que les conteneurs pas encore partis. C'est ce
     * que consomme le formulaire d'enregistrement d'un colis : proposer
     * l'historique complet ferait dérouler des centaines de conteneurs
     * arrivés depuis longtemps pour atteindre celui qu'on charge aujourd'hui.
     */
    public function index(): never
    {
        Auth::require();

        $where  = ['1 = 1'];
        $params = [];

        if (filter_var(Request::query('ouvertes', false), FILTER_VALIDATE_BOOL)) {
            $where[] = 'status IN (' . implode(',', array_fill(0, count(self::OPEN), '?')) . ')';
            array_push($params, ...self::OPEN);
        }

        $statut = Lifecycle::normalizeStatus(Request::query('statut'));
        if ($statut !== null) {
            $where[]  = 'status = ?';
            $params[] = $statut;
        }

        $recherche = Validator::text(Request::query('search', ''));
        if ($recherche !== '') {
            $where[] = '(bill_of_lading LIKE ? OR container_number LIKE ? OR vessel LIKE ?)';
            $like = '%' . $recherche . '%';
            array_push($params, $like, $like, $like);
        }

        $sql  = implode(' AND ', $where);
        $stmt = $this->db->prepare("
            SELECT * FROM cargo_shipments
            WHERE {$sql}
            ORDER BY created_at DESC, id DESC
            LIMIT 300
        ");
        $stmt->execute($params);

        Response::ok(array_map([$this, 'present'], $stmt->fetchAll()));
    }

    public function show(string $id): never
    {
        Auth::require();

        $expedition = $this->find($id);
        if (!$expedition) {
            Response::notFound('Cette expédition n’existe pas.');
        }

        Response::ok($this->present($expedition, true));
    }

    /* ═══════════════════════ Écriture ══════════════════════════════════ */

    /**
     * Crée une expédition.
     *
     * Le connaissement est obligatoire et unique : c'est lui qui identifie
     * le conteneur auprès de l'armateur et de la douane, et deux expéditions
     * qui le partagent seraient deux fois le même conteneur.
     */
    public function store(): never
    {
        $user = Auth::requirePermission('shipment.create');

        [$erreurs, $propre] = $this->validate(Request::body(), true);

        if ($erreurs !== []) {
            Response::invalid($erreurs);
        }

        if ($this->blExists($propre['bill_of_lading'], null)) {
            Response::invalid(['blNumber' => 'Ce connaissement est déjà enregistré.']);
        }

        $id = Database::uuid4();

        $this->db->prepare('
            INSERT INTO cargo_shipments
              (id, bill_of_lading, container_number, mode, status, carrier, vessel,
               origin_agency_id, destination_agency_id, agency_id,
               loading_date, etd, eta, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $id,
            $propre['bill_of_lading'],
            $propre['container_number'] ?? null,
            $propre['mode'] ?? 'sea',
            'preparation',
            $propre['carrier'] ?? null,
            $propre['vessel'] ?? null,
            $propre['origin_agency_id'] ?? null,
            $propre['destination_agency_id'] ?? null,
            $propre['origin_agency_id'] ?? ($user['agence'] ?? null),
            $propre['loading_date'] ?? null,
            $propre['etd'] ?? null,
            $propre['eta'] ?? null,
            $this->nameOf($user),
        ]);

        ActivityLog::write('shipment', 'create', $id, $propre['bill_of_lading'],
            'Expédition ' . $propre['bill_of_lading'] . ' créée', $user,
            ['conteneur' => $propre['container_number'] ?? null]);

        Response::created($this->present($this->find($id)), 'Expédition créée.');
    }

    public function update(string $id): never
    {
        $user       = Auth::requirePermission('shipment.edit');
        $expedition = $this->find($id);

        if (!$expedition) {
            Response::notFound('Cette expédition n’existe pas.');
        }

        [$erreurs, $propre] = $this->validate(Request::body(), false);

        if ($erreurs !== []) {
            Response::invalid($erreurs);
        }

        if ($propre === []) {
            Response::invalid([], 'Aucune donnée à mettre à jour.');
        }

        if (
            isset($propre['bill_of_lading'])
            && $this->blExists($propre['bill_of_lading'], $id)
        ) {
            Response::invalid(['blNumber' => 'Ce connaissement est déjà enregistré.']);
        }

        $sets   = [];
        $params = [];
        foreach ($propre as $colonne => $valeur) {
            $sets[]   = "{$colonne} = ?";
            $params[] = $valeur;
        }
        $params[] = $id;

        $this->db->prepare('UPDATE cargo_shipments SET ' . implode(', ', $sets) . ' WHERE id = ?')
            ->execute($params);

        /*
         * Le conteneur et l'armateur descendent sur les colis déjà chargés.
         *
         * Sans cela, corriger un numéro de conteneur mal saisi laisserait
         * quarante colis pointer vers un conteneur qui n'existe pas — et
         * autant de liens de suivi menant à une page vide.
         */
        $suivi = array_intersect_key($propre, array_flip(['container_number', 'carrier', 'etd']));

        if ($suivi !== []) {
            $sets   = [];
            $params = [];
            foreach ($suivi as $colonne => $valeur) {
                $sets[]   = "{$colonne} = ?";
                $params[] = $valeur;
            }
            $params[] = $id;

            $this->db->prepare('
                UPDATE cargo_parcels SET ' . implode(', ', $sets) . '
                WHERE shipment_id = ? AND deleted_at IS NULL
            ')->execute($params);
        }

        ActivityLog::write('shipment', 'update', $id, $expedition['bill_of_lading'],
            'Expédition ' . $expedition['bill_of_lading'] . ' modifiée', $user,
            ['champs' => array_keys($propre)]);

        Response::ok($this->present($this->find($id)), 'Expédition mise à jour.');
    }

    /**
     * Supprime une expédition.
     *
     * Refusée dès qu'un colis y est rattaché, et ce n'est pas une prudence
     * excessive : effacer le conteneur laisserait ces colis pointer vers un
     * identifiant qui ne désigne plus rien — leur étiquette porterait un
     * numéro introuvable, et leur lien de suivi mènerait nulle part.
     *
     * Le geste correct est de détacher les colis d'abord. Le message le dit,
     * plutôt que de laisser l'agent deviner pourquoi le bouton refuse.
     */
    public function destroy(string $id): never
    {
        $user       = Auth::requirePermission('shipment.delete');
        $expedition = $this->find($id);

        if (!$expedition) {
            Response::notFound('Cette expédition n’existe pas.');
        }

        $stmt = $this->db->prepare('
            SELECT COUNT(*) FROM cargo_parcels WHERE shipment_id = ? AND deleted_at IS NULL
        ');
        $stmt->execute([$id]);
        $colis = (int) $stmt->fetchColumn();

        if ($colis > 0) {
            Response::fail(
                'expedition_chargee',
                $colis . ' colis sont rattachés à ce conteneur. Détachez-les avant de le supprimer.',
                409,
            );
        }

        $this->db->prepare('DELETE FROM cargo_shipments WHERE id = ?')->execute([$id]);

        ActivityLog::write('shipment', 'delete', $id, $expedition['bill_of_lading'],
            'Expédition ' . $expedition['bill_of_lading'] . ' supprimée', $user);

        Response::ok(['id' => $id], 'Expédition supprimée.');
    }

    /* ═══════════════════════ Cycle de vie ══════════════════════════════ */

    /**
     * Pose une étape sur l'expédition, et sur tous ses colis.
     *
     * Le conteneur part et arrive d'un bloc : ses colis suivent. Un colis
     * qui ne PEUT pas franchir l'étape — déjà retiré, cycle incompatible —
     * est laissé en place et revient dans `refuses` ; interrompre toute
     * l'opération pour une ligne fautive laisserait le conteneur à
     * moitié avancé, ce qui est pire que la ligne elle-même.
     *
     * « Retiré » ne se propage jamais : voir l'en-tête du fichier.
     */
    public function setStatus(string $id): never
    {
        $user       = Auth::require();
        $expedition = $this->find($id);

        if (!$expedition) {
            Response::notFound('Cette expédition n’existe pas.');
        }

        $vise = Lifecycle::normalizeStatus(Request::input('statut', Request::input('status')));

        if ($vise === null) {
            Response::invalid(['statut' => 'Étape inconnue.']);
        }

        if (!Roles::can($user, Lifecycle::permissionFor($vise))) {
            Response::forbidden('Votre rôle ne permet pas de poser l’étape « ' . Lifecycle::label($vise) . ' ».');
        }

        $date = Validator::text(Request::input('date', '')) ?: date('Y-m-d H:i:s');
        $date = date('Y-m-d H:i:s', strtotime($date) ?: time());

        $this->db->prepare('UPDATE cargo_shipments SET status = ? WHERE id = ?')
            ->execute([$vise, $id]);

        $appliques = [];
        $refuses   = [];

        if (in_array($vise, self::CASCADING, true)) {
            [$appliques, $refuses] = $this->cascade($id, $vise, $date, $user);
        }

        ActivityLog::write('shipment', 'status', $id, $expedition['bill_of_lading'],
            'Expédition ' . $expedition['bill_of_lading'] . ' → ' . Lifecycle::label($vise), $user,
            ['colis' => count($appliques), 'refuses' => count($refuses)]);

        Response::ok(
            [
                'shipment'  => $this->present($this->find($id)),
                'appliques' => $appliques,
                'refuses'   => $refuses,
            ],
            in_array($vise, self::CASCADING, true)
                ? count($appliques) . ' colis mis à jour.'
                    . ($refuses === [] ? '' : ' ' . count($refuses) . ' non concerné(s).')
                : 'Expédition mise à jour. Le retrait se pose colis par colis.',
        );
    }

    /** Pose l'étape sur chaque colis du conteneur. */
    private function cascade(string $id, string $vise, string $date, array $user): array
    {
        $stmt = $this->db->prepare('
            SELECT id, reference, status, preparation_skipped, arrived_at
            FROM cargo_parcels
            WHERE shipment_id = ? AND deleted_at IS NULL
            LIMIT 1000
        ');
        $stmt->execute([$id]);

        $appliques = [];
        $refuses   = [];

        foreach ($stmt->fetchAll() as $colis) {
            $refus = Lifecycle::canMove(
                $colis['status'],
                $vise,
                (bool) $colis['preparation_skipped'],
            );

            if ($refus !== null) {
                $refuses[] = ['id' => (string) $colis['id'], 'reference' => $colis['reference'], 'raison' => $refus];
                continue;
            }

            $this->db->prepare('
                INSERT INTO cargo_parcel_events
                  (uuid, parcel_id, status, date, agency_id, agent_id, agent_name,
                   note, scheduled_departure, via_batch, via_scan, source)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, 1, 0, ?)
            ')->execute([
                Database::uuid4(),
                (int) $colis['id'],
                $vise,
                $date,
                $user['agence'] ?? null,
                (int) $user['id'],
                $this->nameOf($user),
                'Étape posée depuis l’expédition',
                ActivityLog::source(),
            ]);

            $champs = ['status' => $vise];

            // Même règle qu'à l'unité : la date d'arrivée réelle est portée
            // par le colis, et ne s'écrase pas si elle a déjà été constatée.
            if ($vise === 'arrived' && empty($colis['arrived_at'])) {
                $champs['arrived_at'] = $date;
            }

            $sets   = [];
            $params = [];
            foreach ($champs as $colonne => $valeur) {
                $sets[]   = "{$colonne} = ?";
                $params[] = $valeur;
            }
            $params[] = (int) $colis['id'];

            $this->db->prepare('UPDATE cargo_parcels SET ' . implode(', ', $sets) . ' WHERE id = ?')
                ->execute($params);

            $appliques[] = ['id' => (string) $colis['id'], 'reference' => $colis['reference']];
        }

        return [$appliques, $refuses];
    }

    /* ═══════════════════════ Validation ════════════════════════════════ */

    private function validate(array $entree, bool $creation): array
    {
        $erreurs = [];
        $propre  = [];

        if ($creation || array_key_exists('blNumber', $entree)) {
            $bl = Validator::upper(Validator::text($entree['blNumber'] ?? ''));

            if ($bl === '') {
                $erreurs['blNumber'] = 'Le numéro de connaissement est obligatoire.';
            } else {
                $propre['bill_of_lading'] = $bl;
            }
        }

        if (array_key_exists('containerNumber', $entree)) {
            $conteneur = Validator::text($entree['containerNumber']);

            if ($conteneur === '') {
                $propre['container_number'] = null;
            } else {
                // Norme ISO 6346 : quatre lettres, sept chiffres dont le
                // dernier est une clé de contrôle. Un chiffre qui saute
                // enverrait tout le conteneur suivre un numéro inexistant.
                $souci = Carriers::containerIssue($conteneur);

                if ($souci !== null) {
                    $erreurs['containerNumber'] = $souci;
                } else {
                    $propre['container_number'] = Carriers::normalizeContainer($conteneur);
                }
            }
        }

        if ($creation || array_key_exists('carrier', $entree)) {
            $armateur = Validator::text($entree['carrier'] ?? '');

            if ($armateur === '') {
                if ($creation) {
                    $erreurs['carrier'] = 'Choisissez l’armateur du conteneur.';
                } else {
                    $propre['carrier'] = null;
                }
            } elseif (!Carriers::exists($armateur)) {
                $erreurs['carrier'] = 'Armateur inconnu.';
            } else {
                $propre['carrier'] = $armateur;
            }
        }

        if (array_key_exists('vessel', $entree)) {
            $propre['vessel'] = Validator::text($entree['vessel']) ?: null;
        }

        if ($creation || array_key_exists('mode', $entree)) {
            $mode = Lifecycle::normalizeMode($entree['mode'] ?? 'sea');

            if ($mode === null) {
                $erreurs['mode'] = 'Mode de transport inconnu.';
            } else {
                $propre['mode'] = $mode;
            }
        }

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

        // Trois dates, trois questions distinctes : quand on charge, quand le
        // navire part, quand il touche Abidjan.
        foreach ([['loadingDate', 'loading_date'], ['etd', 'etd'], ['eta', 'eta']] as [$champ, $colonne]) {
            if (!array_key_exists($champ, $entree)) {
                continue;
            }

            $valeur = Validator::text($entree[$champ]);

            if ($valeur === '') {
                $propre[$colonne] = null;
                continue;
            }

            $horodatage = strtotime($valeur);

            if ($horodatage === false) {
                $erreurs[$champ] = 'Date illisible.';
            } else {
                $propre[$colonne] = date('Y-m-d H:i:s', $horodatage);
            }
        }

        return [$erreurs, $propre];
    }

    /* ═══════════════════════ Outils ════════════════════════════════════ */

    private function find(string $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM cargo_shipments WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    private function blExists(string $bl, ?string $sauf): bool
    {
        $sql    = 'SELECT COUNT(*) FROM cargo_shipments WHERE bill_of_lading = ?';
        $params = [$bl];

        if ($sauf !== null) {
            $sql     .= ' AND id <> ?';
            $params[] = $sauf;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn() > 0;
    }

    private function nameOf(array $user): string
    {
        return trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? '')) ?: ($user['email'] ?? '—');
    }

    /**
     * Expédition de la base → vocabulaire du Dashboard.
     *
     * `parcelCount` est compté à la demande et non stocké : un compteur
     * dénormalisé finit toujours par diverger, et la question ne se pose
     * qu'à l'affichage d'une liste de trois cents lignes au plus.
     */
    private function present(?array $row, bool $detail = false): ?array
    {
        if (!$row) {
            return null;
        }

        $sortie = [
            'id'        => $row['id'],
            'blNumber'  => $row['bill_of_lading'],
            'containerNumber' => $row['container_number'],
            'mode'      => $row['mode'],
            'status'    => $row['status'],
            'carrier'   => $row['carrier'],
            'carrierName' => Carriers::find($row['carrier'])['nom'] ?? null,
            'vessel'    => $row['vessel'],
            'originAgencyId'      => $row['origin_agency_id'],
            'destinationAgencyId' => $row['destination_agency_id'],
            'loadingDate' => $row['loading_date'],
            'etd'         => $row['etd'] ?? null,
            'eta'         => $row['eta'],
            'trackingUrl' => Carriers::trackingUrl($row['carrier'], $row['container_number']),
            // Vrai tant que le conteneur peut encore recevoir des colis.
            'open'        => in_array($row['status'], self::OPEN, true),
            'createdAt'   => $row['created_at'],
            'createdBy'   => $row['created_by'] ?? null,
            'updatedAt'   => $row['updated_at'],
        ];

        $stmt = $this->db->prepare('
            SELECT COUNT(*) AS n, COALESCE(SUM(cbm), 0) AS cbm, COALESCE(SUM(total), 0) AS total
            FROM cargo_parcels WHERE shipment_id = ? AND deleted_at IS NULL
        ');
        $stmt->execute([$row['id']]);
        $totaux = $stmt->fetch() ?: ['n' => 0, 'cbm' => 0, 'total' => 0];

        $sortie['parcelCount'] = (int) $totaux['n'];
        $sortie['totalCbm']    = (float) $totaux['cbm'];
        $sortie['totalAmount'] = (float) $totaux['total'];

        if ($detail) {
            $stmt = $this->db->prepare('
                SELECT id, reference, recipient_name, status, cbm, weight_kg, total, currency
                FROM cargo_parcels
                WHERE shipment_id = ? AND deleted_at IS NULL
                ORDER BY created_at DESC
                LIMIT 1000
            ');
            $stmt->execute([$row['id']]);

            $sortie['parcels'] = array_map(static fn (array $c): array => [
                'id'        => (string) $c['id'],
                'reference' => $c['reference'],
                'recipient' => $c['recipient_name'],
                'status'    => $c['status'],
                'cbm'       => $c['cbm'] === null ? null : (float) $c['cbm'],
                'weightKg'  => $c['weight_kg'] === null ? null : (float) $c['weight_kg'],
                'total'     => (float) $c['total'],
                'currency'  => $c['currency'],
            ], $stmt->fetchAll());
        }

        return $sortie;
    }
}
