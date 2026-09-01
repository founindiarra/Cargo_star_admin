<?php
/**
 * JOURNAL DES OPÉRATIONS
 *
 * Une ligne par opération sensible, quelle que soit l'interface qui l'a
 * déclenchée. C'est ce que les deux Dashboards appellent « Historique ».
 *
 * `source` dit d'où vient le geste — 'web' ou 'mobile'. C'est la colonne qui
 * donne tout son sens au journal partagé : voir, depuis le navigateur, qu'un
 * agent a fait partir un colis depuis son téléphone il y a dix minutes.
 *
 * Le journal ne doit jamais faire échouer l'opération qu'il consigne : une
 * écriture ratée ici est avalée, pas propagée.
 */

declare(strict_types=1);

namespace Modules\Shared;

use Config\Database;
use Core\Request;
use Throwable;

final class ActivityLog
{
    /**
     * Consigne une opération.
     *
     * @param string      $entity   'parcel', 'shipment', 'user', 'tariffs', 'agency'
     * @param string      $action   'create', 'update', 'delete', 'status', 'payment', 'pricing'
     * @param array|null  $user     l'auteur, tel que rendu par Auth::user()
     * @param array|null  $detail   contexte libre, conservé en JSON
     */
    public static function write(
        string $entity,
        string $action,
        ?string $entityId,
        ?string $reference,
        string $summary,
        ?array $user = null,
        ?array $detail = null,
    ): void {
        try {
            $stmt = Database::pdo()->prepare("
                INSERT INTO cargo_activity
                  (uuid, entity, entity_id, reference, action, summary, detail,
                   user_id, user_name, user_role, agency_id, source, ip)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                Database::uuid4(),
                $entity,
                $entityId,
                $reference,
                $action,
                mb_substr($summary, 0, 500),
                $detail === null ? null : json_encode($detail, JSON_UNESCAPED_UNICODE),
                isset($user['id']) ? (int) $user['id'] : null,
                $user === null ? null : trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? '')),
                $user['role'] ?? null,
                $user['agence'] ?? null,
                self::source(),
                Request::ip(),
            ]);
        } catch (Throwable) {
            // Un journal muet vaut mieux qu'une opération refusée.
        }
    }

    /**
     * D'où vient la requête.
     *
     * Le client l'annonce par l'en-tête `X-Cargo-Source`. On ne lui fait pas
     * une confiance aveugle — c'est une information de confort, pas un
     * contrôle d'accès — mais on n'accepte que les deux valeurs connues.
     */
    public static function source(): string
    {
        $entete = strtolower(trim((string) ($_SERVER['HTTP_X_CARGO_SOURCE'] ?? '')));

        if (in_array($entete, ['web', 'mobile'], true)) {
            return $entete;
        }

        // À défaut, on devine : l'application Mobile n'envoie pas d'origine
        // de navigateur, le Dashboard Web toujours.
        return empty($_SERVER['HTTP_ORIGIN']) ? 'mobile' : 'web';
    }

    /**
     * Lecture du journal, du plus récent au plus ancien.
     *
     * @return array{data: array, total: int}
     */
    public static function read(array $filtres = []): array
    {
        $where  = ['1 = 1'];
        $params = [];

        if (!empty($filtres['entity'])) {
            $where[]  = 'entity = ?';
            $params[] = $filtres['entity'];
        }

        if (!empty($filtres['entity_id'])) {
            $where[]  = 'entity_id = ?';
            $params[] = (string) $filtres['entity_id'];
        }

        if (!empty($filtres['action'])) {
            $where[]  = 'action = ?';
            $params[] = $filtres['action'];
        }

        if (!empty($filtres['source'])) {
            $where[]  = 'source = ?';
            $params[] = $filtres['source'];
        }

        if (!empty($filtres['agence'])) {
            $where[]  = 'agency_id = ?';
            $params[] = $filtres['agence'];
        }

        if (!empty($filtres['search'])) {
            $where[]  = '(reference LIKE ? OR summary LIKE ? OR user_name LIKE ?)';
            $like     = '%' . $filtres['search'] . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $sql   = implode(' AND ', $where);
        $limit = min(500, max(1, (int) ($filtres['per_page'] ?? 100)));
        $page  = max(1, (int) ($filtres['page'] ?? 1));

        $compte = Database::pdo()->prepare("SELECT COUNT(*) FROM cargo_activity WHERE {$sql}");
        $compte->execute($params);
        $total = (int) $compte->fetchColumn();

        $stmt = Database::pdo()->prepare("
            SELECT * FROM cargo_activity
            WHERE {$sql}
            ORDER BY created_at DESC, id DESC
            LIMIT {$limit} OFFSET " . (($page - 1) * $limit)
        );
        $stmt->execute($params);

        $lignes = array_map(static fn (array $row): array => [
            'id'         => (int) $row['id'],
            'uuid'       => $row['uuid'],
            'entite'     => $row['entity'],
            'entite_id'  => $row['entity_id'],
            'reference'  => $row['reference'],
            'action'     => $row['action'],
            'resume'     => $row['summary'],
            'detail'     => $row['detail'] === null ? null : json_decode($row['detail'], true),
            'auteur'     => $row['user_name'],
            'auteur_id'  => $row['user_id'] === null ? null : (int) $row['user_id'],
            'role'       => $row['user_role'],
            'agence'     => $row['agency_id'],
            // La plateforme d'origine : c'est elle qui rend le journal
            // lisible quand deux interfaces écrivent dans la même table.
            'source'     => $row['source'],
            'created_at' => $row['created_at'],
        ], $stmt->fetchAll());

        return ['data' => $lignes, 'total' => $total];
    }
}
