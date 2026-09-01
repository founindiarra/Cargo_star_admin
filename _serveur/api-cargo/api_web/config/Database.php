<?php
/**
 * CONNEXION MYSQL ET MIGRATION — API DASHBOARD WEB
 *
 *   Database::pdo()      instance PDO unique, créée au premier appel
 *   Database::migrate()  crée ou complète la table des utilisateurs
 *
 * Les identifiants viennent de config/env.php. Aucune requête n'est écrite
 * ici : c'est le rôle des dépôts, dans modules/.
 */

declare(strict_types=1);

namespace Config;

use Core\Response;
use PDO;
use PDOException;
use Throwable;

final class Database
{
    private static ?PDO $pdo = null;
    private static array $config = [];
    private static bool $migrated = false;

    public static function configure(array $config): void
    {
        self::$config = $config;
    }

    /** Nom de la table des utilisateurs, tel que défini dans la configuration. */
    public static function usersTable(): string
    {
        $table = (string) (self::$config['table_users'] ?? 'cargo_users');

        // Le nom vient de la configuration, jamais d'une requête ; on le
        // vérifie tout de même, car il est interpolé dans du SQL.
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            Response::fail('config', 'Nom de table invalide dans config/env.php.', 500);
        }

        return $table;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $db = self::$config['db'] ?? [];

        try {
            self::$pdo = new PDO(
                sprintf(
                    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                    $db['host'] ?? 'localhost',
                    (int) ($db['port'] ?? 3306),
                    $db['name'] ?? '',
                    $db['charset'] ?? 'utf8mb4',
                ),
                (string) ($db['user'] ?? ''),
                (string) ($db['password'] ?? ''),
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_TIMEOUT            => 10,
                ],
            );
        } catch (PDOException $e) {
            // Le message brut de PDO contient l'hôte et l'utilisateur : on ne
            // le renvoie pas tel quel. On donne en revanche la piste la plus
            // probable, sinon le diagnostic depuis le Dashboard est impossible.
            Response::fail(
                'db_indisponible',
                'Connexion à la base de données impossible. Vérifiez le nom de la base, '
                . "l'utilisateur et son rattachement dans le panneau d'hébergement.",
                500,
                [
                    'detail' => 'SQLSTATE ' . ($e->getCode() ?: '?')
                        . ' · base « ' . ($db['name'] ?? '?') . ' » sur ' . ($db['host'] ?? '?'),
                ],
            );
        }

        return self::$pdo;
    }

    /* ═════════════════════════ Migration ═══════════════════════════════ */

    /**
     * Crée la table si elle n'existe pas, la complète si elle est plus
     * ancienne. Appelée au démarrage de chaque requête : aucun script à
     * lancer à la main après un déploiement, et une installation neuve
     * fonctionne au premier appel.
     */
    public static function migrate(): void
    {
        if (self::$migrated) {
            return;
        }
        self::$migrated = true;

        $table = self::usersTable();

        self::pdo()->exec("
            CREATE TABLE IF NOT EXISTS {$table} (
              id INT UNSIGNED NOT NULL AUTO_INCREMENT,
              uuid CHAR(36) NOT NULL,

              -- Identité
              nom VARCHAR(120) NOT NULL,
              prenom VARCHAR(120) DEFAULT NULL,

              -- Authentification : trois entrées possibles, un seul mot de passe
              username VARCHAR(60) DEFAULT NULL,
              email VARCHAR(180) NOT NULL,
              telephone VARCHAR(30) DEFAULT NULL,
              password_hash VARCHAR(255) NOT NULL,

              -- Rattachement et droits
              role VARCHAR(30) NOT NULL DEFAULT 'agent',
              agence VARCHAR(40) DEFAULT NULL,
              statut VARCHAR(20) NOT NULL DEFAULT 'actif',
              actif TINYINT(1) NOT NULL DEFAULT 1,
              -- Droits accordés EN PLUS de ceux du rôle, en JSON. C'est ce qui
              -- permet d'ajouter une permission au produit sans migration.
              permissions TEXT DEFAULT NULL,

              -- Divers
              avatar VARCHAR(600) DEFAULT NULL,
              code_acces VARCHAR(10) DEFAULT NULL,
              pays CHAR(2) DEFAULT NULL,
              ville VARCHAR(120) DEFAULT NULL,
              langue CHAR(2) NOT NULL DEFAULT 'fr',
              notes TEXT DEFAULT NULL,

              -- Sécurité et traçabilité
              token_version INT UNSIGNED NOT NULL DEFAULT 0,
              tentatives TINYINT UNSIGNED NOT NULL DEFAULT 0,
              bloque_jusqu_a DATETIME DEFAULT NULL,
              derniere_connexion DATETIME DEFAULT NULL,
              derniere_ip VARCHAR(45) DEFAULT NULL,

              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

              PRIMARY KEY (id),
              UNIQUE KEY uq_users_uuid (uuid),
              UNIQUE KEY uq_users_email (email),
              UNIQUE KEY uq_users_username (username),
              UNIQUE KEY uq_users_telephone (telephone),
              UNIQUE KEY uq_users_code_acces (code_acces),
              KEY idx_users_role (role),
              KEY idx_users_statut (statut),
              KEY idx_users_agence (agence),
              KEY idx_users_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        /* — Colonnes ajoutées après coup, pour les installations antérieures — */
        $colonnes = [
            'username'    => 'VARCHAR(60) DEFAULT NULL',
            'agence'      => 'VARCHAR(40) DEFAULT NULL',
            'permissions' => 'TEXT DEFAULT NULL',
            'notes'       => 'TEXT DEFAULT NULL',
            'code_acces'  => 'VARCHAR(10) DEFAULT NULL',
            'avatar'      => 'VARCHAR(600) DEFAULT NULL',
            'token_version' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        ];

        foreach ($colonnes as $nom => $definition) {
            if (!self::hasColumn($table, $nom)) {
                try {
                    self::pdo()->exec("ALTER TABLE {$table} ADD {$nom} {$definition}");
                } catch (Throwable) {
                    // Une colonne qu'on n'arrive pas à ajouter ne doit pas
                    // empêcher l'API de répondre : le champ correspondant
                    // sera simplement absent des réponses.
                }
            }
        }

        self::ensureIndex($table, 'uq_users_username', "ALTER TABLE {$table} ADD UNIQUE KEY uq_users_username (username)");
        self::ensureIndex($table, 'idx_users_created', "ALTER TABLE {$table} ADD KEY idx_users_created (created_at)");
        // Le Dashboard filtre la liste par agence à chaque chargement d'une
        // session d'agent : sans cet index, MySQL parcourt toute la table.
        self::ensureIndex($table, 'idx_users_agence', "ALTER TABLE {$table} ADD KEY idx_users_agence (agence)");

        /* — Le Dashboard ne connaît que deux rôles : on migre les anciens — */
        try {
            self::pdo()->exec("UPDATE {$table} SET role = 'admin' WHERE role IN ('super_admin', 'superadmin')");
            self::pdo()->exec("UPDATE {$table} SET role = 'agent' WHERE role IN ('supervisor', 'superviseur')");
        } catch (Throwable) {
        }

        self::seedFirstAdmin($table);

        // Les tables partagées par les deux Dashboards Admin : colis,
        // étapes, règlements, agences, barème, expéditions, colisage et
        // journal. Elles vivent dans leur propre fichier — ce n'est pas la
        // même préoccupation que la table des comptes.
        SharedSchema::migrate(self::pdo());
    }

    private static function hasColumn(string $table, string $column): bool
    {
        $stmt = self::pdo()->prepare("
            SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
        ");
        $stmt->execute([$table, $column]);

        return (int) $stmt->fetchColumn() > 0;
    }

    private static function ensureIndex(string $table, string $index, string $sql): void
    {
        try {
            $stmt = self::pdo()->prepare("
                SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?
            ");
            $stmt->execute([$table, $index]);

            if ((int) $stmt->fetchColumn() === 0) {
                self::pdo()->exec($sql);
            }
        } catch (Throwable) {
            // Un doublon existant peut refuser l'index unique : mieux vaut
            // une API qui répond qu'un déploiement bloqué.
        }
    }

    /**
     * Sans aucun compte, personne ne peut se connecter pour en créer un.
     * On amorce donc un administrateur — à changer dès la première session.
     */
    private static function seedFirstAdmin(string $table): void
    {
        $total = (int) self::pdo()->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        if ($total > 0) {
            return;
        }

        $stmt = self::pdo()->prepare("
            INSERT INTO {$table}
              (uuid, nom, prenom, username, email, telephone, password_hash,
               role, agence, statut, actif, permissions, pays, ville)
            VALUES (?, ?, ?, 'admin', ?, ?, ?, 'admin', 'abidjan', 'actif', 1, '[]', 'CI', 'Abidjan')
        ");

        $stmt->execute([
            self::uuid4(),
            'ADMINISTRATEUR',
            'Cargo Star',
            'admin@cargo-star.com',
            '+2250700000000',
            password_hash('Admin@2026', PASSWORD_BCRYPT, ['cost' => 10]),
        ]);
    }

    public static function uuid4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
