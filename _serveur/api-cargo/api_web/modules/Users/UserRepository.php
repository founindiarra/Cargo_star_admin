<?php
/**
 * DÉPÔT UTILISATEURS — accès MySQL
 *
 * Toutes les requêtes, et rien d'autre : aucune règle métier ici, aucune
 * réponse HTTP. Le service décide, le dépôt exécute.
 *
 * Chaque valeur venue du client passe par un paramètre lié. Les seuls
 * fragments interpolés dans le SQL sont le nom de la table — validé une fois
 * pour toutes par la configuration — et les noms de colonnes, qui viennent de
 * listes écrites en dur dans ce fichier.
 */

declare(strict_types=1);

namespace Modules\Users;

use Config\Database;
use Domain\Roles;
use PDO;

final class UserRepository
{
    private function table(): string
    {
        return Database::usersTable();
    }

    private function pdo(): PDO
    {
        return Database::pdo();
    }

    /* ═════════════════════════ Lecture ═════════════════════════════════ */

    public function find(int $id): ?array
    {
        $stmt = $this->pdo()->prepare("SELECT * FROM {$this->table()} WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Retrouve un compte par e-mail, téléphone ou identifiant court.
     *
     * Les trois sont acceptés parce que les trois sont utilisés : le client
     * saisit son e-mail, l'agent son numéro, et le Dashboard propose un
     * identifiant court (« k.nguessan ») au moment de créer un compte.
     */
    public function findByIdentifier(string $identifier): ?array
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        if (str_contains($identifier, '@')) {
            $stmt = $this->pdo()->prepare("SELECT * FROM {$this->table()} WHERE email = ? LIMIT 1");
            $stmt->execute([strtolower($identifier)]);

            return $stmt->fetch() ?: null;
        }

        // Un numéro se reconnaît à ce qu'il reste des chiffres une fois
        // nettoyé. Sans ce test, « k.nguessan » deviendrait une chaîne vide et
        // la recherche par téléphone renverrait n'importe quel compte sans
        // numéro.
        $digits = preg_replace('/\D/', '', $identifier) ?? '';
        if (strlen($digits) >= 6) {
            $stmt = $this->pdo()->prepare("SELECT * FROM {$this->table()} WHERE telephone = ? LIMIT 1");
            $stmt->execute([(str_starts_with($identifier, '+') ? '+' : '') . $digits]);
            if ($found = $stmt->fetch()) {
                return $found;
            }
        }

        $stmt = $this->pdo()->prepare("SELECT * FROM {$this->table()} WHERE username = ? LIMIT 1");
        $stmt->execute([strtolower($identifier)]);

        return $stmt->fetch() ?: null;
    }

    /** Vrai si la valeur est déjà prise par un AUTRE compte. */
    public function isTaken(string $column, string $value, int $exceptId = 0): bool
    {
        // La colonne vient d'une liste écrite en dur par l'appelant, jamais
        // de la requête ; on la vérifie tout de même avant de l'interpoler.
        if (!in_array($column, ['email', 'username', 'telephone', 'code_acces'], true)) {
            return false;
        }
        if ($value === '') {
            return false;
        }

        $stmt = $this->pdo()->prepare(
            "SELECT id FROM {$this->table()} WHERE {$column} = ? AND id <> ? LIMIT 1",
        );
        $stmt->execute([$value, $exceptId]);

        return (bool) $stmt->fetch();
    }

    /**
     * Liste filtrée et paginée.
     *
     * L'ordre par défaut est `created_at DESC` : un compte créé à l'instant
     * doit apparaître en tête, là où regarde la personne qui vient de le
     * créer. Trier par nom le reléguerait au milieu de la liste — ou sur une
     * autre page — et donnerait l'impression qu'il n'a pas été enregistré.
     *
     * @return array{rows: array<int, array>, total: int, page: int, per_page: int}
     */
    public function search(array $filters, ?string $agencyScope = null): array
    {
        $roles  = Roles::ids();
        $where  = ['role IN (' . implode(',', array_fill(0, count($roles), '?')) . ')'];
        $params = $roles;

        // Cloisonnement : un agent ne voit que son agence. Il est appliqué
        // dans la requête, pas dans l'interface — un écran se contourne.
        if ($agencyScope !== null) {
            $where[]  = 'agence <=> ?';
            $params[] = $agencyScope === '' ? null : $agencyScope;
        }

        if (Roles::exists($filters['role'] ?? null)) {
            $where[]  = 'role = ?';
            $params[] = $filters['role'];
        }

        if (in_array($filters['statut'] ?? null, Roles::STATUSES, true)) {
            $where[]  = 'statut = ?';
            $params[] = $filters['statut'];
        }

        if (!empty($filters['agence'])) {
            $where[]  = 'agence = ?';
            $params[] = $filters['agence'];
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            // Les cinq entrées par lesquelles on cherche réellement
            // quelqu'un. L'insensibilité aux accents vient de la collation
            // utf8mb4_unicode_ci : « traore » retrouve « Traoré ».
            $where[] = '(nom LIKE ? OR prenom LIKE ? OR email LIKE ? OR telephone LIKE ? OR username LIKE ?)';
            $like    = '%' . $search . '%';
            array_push($params, $like, $like, $like, $like, $like);
        }

        $sql     = implode(' AND ', $where);
        $page    = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(500, max(1, (int) ($filters['per_page'] ?? 200)));
        $offset  = ($page - 1) * $perPage;

        $stmt = $this->pdo()->prepare("SELECT COUNT(*) FROM {$this->table()} WHERE {$sql}");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();

        $order = $this->orderClause((string) ($filters['sort'] ?? 'recent'));

        // LIMIT et OFFSET sont des entiers déjà bornés : ils ne peuvent pas
        // être liés en paramètre sur toutes les versions de MySQL.
        $stmt = $this->pdo()->prepare("
            SELECT * FROM {$this->table()}
            WHERE {$sql}
            ORDER BY {$order}
            LIMIT {$perPage} OFFSET {$offset}
        ");
        $stmt->execute($params);

        return [
            'rows'     => $stmt->fetchAll(),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /** Tris acceptés. Toute autre valeur retombe sur « le plus récent d'abord ». */
    private function orderClause(string $sort): string
    {
        return match ($sort) {
            'nom'    => 'nom ASC, prenom ASC, id DESC',
            'role'   => "FIELD(role, 'admin', 'agent'), nom ASC, id DESC",
            'ancien' => 'created_at ASC, id ASC',
            default  => 'created_at DESC, id DESC',
        };
    }

    /**
     * Compteurs de l'en-tête.
     *
     * Calculés sur tout le périmètre lisible, sans tenir compte des filtres
     * de recherche : les tuiles annoncent l'état du réseau, pas celui de la
     * page affichée. `administrateurs_actifs` sert au garde-fou du dernier
     * administrateur — une recherche qui ne ramènerait qu'un administrateur
     * le ferait passer à tort pour le dernier.
     */
    public function stats(?string $agencyScope = null): array
    {
        $roles  = Roles::ids();
        $where  = ['role IN (' . implode(',', array_fill(0, count($roles), '?')) . ')'];
        $params = $roles;

        if ($agencyScope !== null) {
            $where[]  = 'agence <=> ?';
            $params[] = $agencyScope === '' ? null : $agencyScope;
        }

        $sql  = implode(' AND ', $where);
        $stmt = $this->pdo()->prepare("
            SELECT role, statut, COUNT(*) AS total
            FROM {$this->table()} WHERE {$sql}
            GROUP BY role, statut
        ");
        $stmt->execute($params);

        $parRole   = array_fill_keys($roles, 0);
        $parStatut = array_fill_keys(Roles::STATUSES, 0);
        $total     = 0;

        foreach ($stmt->fetchAll() as $ligne) {
            $n = (int) $ligne['total'];
            $total += $n;
            if (isset($parRole[$ligne['role']])) {
                $parRole[$ligne['role']] += $n;
            }
            if (isset($parStatut[$ligne['statut']])) {
                $parStatut[$ligne['statut']] += $n;
            }
        }

        return [
            'total'           => $total,
            'par_role'        => $parRole,
            'par_statut'      => $parStatut,
            'actifs'          => $parStatut['actif'],
            // Un compte suspendu ne se connecte pas davantage qu'un compte
            // désactivé : les deux comptent comme hors service.
            'inactifs'        => $parStatut['inactif'] + $parStatut['suspendu'],
            'administrateurs' => $parRole['admin'],
            'agents'          => $parRole['agent'],
            'administrateurs_actifs' => $this->activeAdminCount(),
        ];
    }

    public function activeAdminCount(): int
    {
        return (int) $this->pdo()->query("
            SELECT COUNT(*) FROM {$this->table()}
            WHERE role = 'admin' AND statut = 'actif' AND actif = 1
        ")->fetchColumn();
    }

    /* ═════════════════════════ Écriture ════════════════════════════════ */

    /** @param array<string, mixed> $fields colonnes déjà validées */
    public function insert(array $fields): int
    {
        $fields['uuid'] ??= Database::uuid4();

        $columns = array_keys($fields);
        $stmt    = $this->pdo()->prepare(
            "INSERT INTO {$this->table()} (" . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ')',
        );
        $stmt->execute(array_values($fields));

        return (int) $this->pdo()->lastInsertId();
    }

    /** @param array<string, mixed> $fields colonnes déjà validées */
    public function update(int $id, array $fields): void
    {
        if ($fields === []) {
            return;
        }

        $sets   = [];
        $params = [];
        foreach ($fields as $column => $value) {
            $sets[]   = "{$column} = ?";
            $params[] = $value;
        }
        $params[] = $id;

        $this->pdo()
            ->prepare("UPDATE {$this->table()} SET " . implode(', ', $sets) . ' WHERE id = ?')
            ->execute($params);
    }

    public function delete(int $id): void
    {
        $this->pdo()->prepare("DELETE FROM {$this->table()} WHERE id = ?")->execute([$id]);
    }

    /* ═════════════════════════ Connexion ═══════════════════════════════ */

    public function registerFailedAttempt(array $user, int $max, int $lockoutSeconds): void
    {
        $tentatives = (int) ($user['tentatives'] ?? 0) + 1;
        $bloque     = $tentatives >= $max ? date('Y-m-d H:i:s', time() + $lockoutSeconds) : null;

        $this->update((int) $user['id'], [
            'tentatives'     => $tentatives,
            'bloque_jusqu_a' => $bloque,
        ]);
    }

    public function registerSuccessfulLogin(array $user, string $ip): void
    {
        $this->update((int) $user['id'], [
            'tentatives'         => 0,
            'bloque_jusqu_a'     => null,
            'derniere_connexion' => date('Y-m-d H:i:s'),
            'derniere_ip'        => $ip,
        ]);
    }
}
