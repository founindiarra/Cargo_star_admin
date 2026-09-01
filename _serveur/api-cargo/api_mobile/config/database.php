<?php
/**
 * CONNEXION À LA BASE DE DONNÉES — API CARGO STAR
 *
 *   require_once __DIR__ . '/../config/database.php';
 *   $stmt = db()->prepare("SELECT ...");
 *
 * db()          → instance PDO unique (créée au premier appel seulement)
 * ensureSchema()→ crée les tables si elles n'existent pas encore
 *
 * Les identifiants viennent de config/config.php.
 */

require_once __DIR__ . '/config.php';

/** Instance PDO partagée. */
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;

    try {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_TIMEOUT            => 10,
            ]
        );
    } catch (PDOException $e) {
        // Le message brut de PDO contient l'hôte et l'utilisateur : on ne le
        // renvoie pas tel quel. On donne en revanche la piste la plus probable,
        // sinon le diagnostic depuis l'application est impossible.
        $piste = DB_PASS === 'change_me'
            ? 'Les identifiants de config/config.php sont encore ceux d\'exemple : '
              . 'renseignez CARGO_DB_NAME, CARGO_DB_USER et CARGO_DB_PASS.'
            : 'Vérifiez le nom de la base, l\'utilisateur et son rattachement dans le panneau d\'hébergement.';

        respond([
            'success' => false,
            'code'    => 'db_indisponible',
            'message' => 'Connexion à la base de données impossible. ' . $piste,
            'detail'  => 'SQLSTATE ' . ($e->getCode() ?: '?') . ' · base « ' . DB_NAME . ' » sur ' . DB_HOST,
        ], 500);
    }

    return $pdo;
}

/** Vrai si la table existe dans la base courante. */
function tableExists(string $table): bool {
    $stmt = db()->prepare("
        SELECT COUNT(*) AS total FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
    ");
    $stmt->execute([$table]);
    return (int)($stmt->fetch()['total'] ?? 0) > 0;
}

/** Vrai si la colonne existe. */
function columnExists(string $table, string $column): bool {
    $stmt = db()->prepare("
        SELECT COUNT(*) AS total FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);
    return (int)($stmt->fetch()['total'] ?? 0) > 0;
}

/** Ajoute une colonne si elle manque (migration tolérante). */
function ensureColumn(string $table, string $column, string $definition): void {
    if (!columnExists($table, $column)) {
        try { db()->exec("ALTER TABLE {$table} ADD {$column} {$definition}"); } catch (Throwable $e) {}
    }
}

/**
 * Crée les tables au premier appel. Appelée en tête de chaque API :
 * aucun script de migration à lancer à la main après un déploiement.
 */
function ensureSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;

    // ── Utilisateurs ──────────────────────────────────────────────────────
    db()->exec("
        CREATE TABLE IF NOT EXISTS cargo_users (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT,
          uuid CHAR(36) NOT NULL,
          nom VARCHAR(120) NOT NULL,
          prenom VARCHAR(120) DEFAULT NULL,
          email VARCHAR(180) NOT NULL,
          telephone VARCHAR(30) DEFAULT NULL,
          password_hash VARCHAR(255) NOT NULL,
          role VARCHAR(30) NOT NULL DEFAULT 'client',
          statut VARCHAR(20) NOT NULL DEFAULT 'actif',
          avatar VARCHAR(600) DEFAULT NULL,
          agence VARCHAR(40) DEFAULT NULL,
          code_acces VARCHAR(10) DEFAULT NULL,
          pays CHAR(2) DEFAULT NULL,
          ville VARCHAR(120) DEFAULT NULL,
          langue CHAR(2) NOT NULL DEFAULT 'fr',
          token_version INT UNSIGNED NOT NULL DEFAULT 0,
          tentatives TINYINT UNSIGNED NOT NULL DEFAULT 0,
          bloque_jusqu_a DATETIME DEFAULT NULL,
          derniere_connexion DATETIME DEFAULT NULL,
          derniere_ip VARCHAR(45) DEFAULT NULL,
          actif TINYINT(1) NOT NULL DEFAULT 1,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (id),
          UNIQUE KEY uq_users_uuid (uuid),
          UNIQUE KEY uq_users_email (email),
          UNIQUE KEY uq_users_telephone (telephone),
          UNIQUE KEY uq_users_code_acces (code_acces),
          KEY idx_users_role (role),
          KEY idx_users_statut (statut)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Fichiers téléversés ───────────────────────────────────────────────
    db()->exec("
        CREATE TABLE IF NOT EXISTS cargo_fichiers (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT,
          uuid CHAR(36) NOT NULL,
          user_id INT UNSIGNED DEFAULT NULL,
          nom_original VARCHAR(255) NOT NULL,
          nom_stocke VARCHAR(160) NOT NULL,
          categorie VARCHAR(40) NOT NULL DEFAULT 'document',
          extension VARCHAR(10) NOT NULL,
          mime VARCHAR(120) DEFAULT NULL,
          taille INT UNSIGNED NOT NULL DEFAULT 0,
          url VARCHAR(600) DEFAULT NULL,
          reference VARCHAR(120) DEFAULT NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (id),
          UNIQUE KEY uq_fichiers_uuid (uuid),
          UNIQUE KEY uq_fichiers_nom (nom_stocke),
          KEY idx_fichiers_user (user_id),
          KEY idx_fichiers_categorie (categorie),
          KEY idx_fichiers_reference (reference)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Rôles disparus ────────────────────────────────────────────────────
    //
    // CARGO STAR n'a plus que deux rôles pour son personnel. Les comptes qui
    // portent encore un ancien rôle sont ramenés vers celui qui a hérité de
    // ses permissions — la même migration que celle de api_web, pour que les
    // deux API voient exactement les mêmes rôles quelle que soit celle qui
    // tourne en premier.
    try {
        db()->exec("UPDATE cargo_users SET role = 'admin' WHERE role IN ('super_admin', 'superadmin')");
        db()->exec("UPDATE cargo_users SET role = 'agent' WHERE role IN ('supervisor', 'superviseur')");
    } catch (Throwable $e) {
    }

    /*
     * ── Réclamations ──────────────────────────────────────────────────────
     *
     * Cette table appartient au domaine métier, donc à `api_web` : c'est
     * `SharedSchema::claims()` qui en tient la définition de référence, et
     * c'est le Dashboard qui la lit et y répond.
     *
     * Elle est recopiée ici — à l'identique, en `IF NOT EXISTS` — pour une
     * raison précise : les deux API partagent une base mais ont deux
     * fonctions de schéma distinctes. Sur une installation neuve, si un
     * client ouvre l'application avant que quiconque n'ait ouvert le
     * Dashboard, `api_mobile` est la première à toucher la base et la table
     * n'existe pas encore. La réclamation partirait en erreur 500, et le
     * client conclurait que l'application ne marche pas.
     *
     * Les deux définitions doivent rester identiques. Toute colonne ajoutée
     * dans `SharedSchema::claims()` doit l'être ici aussi — c'est le prix
     * de la duplication, et il est plus faible que celui d'un 500 au premier
     * usage.
     */
    db()->exec("
        CREATE TABLE IF NOT EXISTS cargo_claims (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT,
          uuid CHAR(36) NOT NULL,
          reference VARCHAR(40) NOT NULL,
          parcel_id INT UNSIGNED DEFAULT NULL,
          parcel_reference VARCHAR(40) DEFAULT NULL,
          user_id INT UNSIGNED DEFAULT NULL,
          user_uuid CHAR(36) DEFAULT NULL,
          user_name VARCHAR(160) DEFAULT NULL,
          user_phone VARCHAR(30) DEFAULT NULL,
          user_email VARCHAR(180) DEFAULT NULL,
          subject VARCHAR(40) NOT NULL DEFAULT 'autre',
          message TEXT NOT NULL,
          photos TEXT DEFAULT NULL,
          status VARCHAR(20) NOT NULL DEFAULT 'open',
          response TEXT DEFAULT NULL,
          responded_by VARCHAR(160) DEFAULT NULL,
          responded_at DATETIME DEFAULT NULL,
          closed_at DATETIME DEFAULT NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (id),
          UNIQUE KEY uq_claims_uuid (uuid),
          UNIQUE KEY uq_claims_reference (reference),
          KEY idx_claims_statut (status),
          KEY idx_claims_client (user_id),
          KEY idx_claims_colis (parcel_id),
          KEY idx_claims_cree (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Migrations tolérantes pour les installations antérieures
    ensureColumn('cargo_users', 'avatar', "VARCHAR(600) DEFAULT NULL");
    ensureColumn('cargo_users', 'token_version', "INT UNSIGNED NOT NULL DEFAULT 0");
    ensureColumn('cargo_users', 'agence', "VARCHAR(40) DEFAULT NULL");
    ensureColumn('cargo_users', 'code_acces', "VARCHAR(10) DEFAULT NULL");
    ensureColumn('cargo_fichiers', 'reference', "VARCHAR(120) DEFAULT NULL");

    // ── Administrateur par défaut si la table est vide ────────────────────
    $total = (int)db()->query("SELECT COUNT(*) FROM cargo_users")->fetchColumn();
    if ($total === 0) {
        $stmt = db()->prepare("
            INSERT INTO cargo_users (uuid, nom, prenom, email, telephone, password_hash, role, statut, pays, ville, agence, code_acces)
            VALUES (?, ?, ?, ?, ?, ?, 'admin', 'actif', 'CI', 'Abidjan', 'abidjan', ?)
        ");
        $stmt->execute([
            uuid4(),
            'Administrateur',
            'Cargo Star',
            'admin@cargo-star.com',
            '+2250700000000',
            // Mot de passe par défaut : Admin@2026 — À CHANGER
            password_hash('Admin@2026', PASSWORD_BCRYPT, ['cost' => 10]),
            // Code d'accès entrepôt par défaut — À CHANGER
            '482913',
        ]);
    }
}

/** Retrouve un utilisateur par son identifiant numérique. */
function getUser(int $id): ?array {
    $stmt = db()->prepare("SELECT * FROM cargo_users WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Retrouve un utilisateur par e-mail OU téléphone. */
function findUser(string $identifiant): ?array {
    $identifiant = trim($identifiant);
    if ($identifiant === '') return null;

    if (str_contains($identifiant, '@')) {
        $stmt = db()->prepare("SELECT * FROM cargo_users WHERE email = ? LIMIT 1");
        $stmt->execute([cleanEmail($identifiant)]);
    } else {
        $stmt = db()->prepare("SELECT * FROM cargo_users WHERE telephone = ? LIMIT 1");
        $stmt->execute([cleanPhone($identifiant)]);
    }

    return $stmt->fetch() ?: null;
}

/** Retrouve un membre du personnel par son code d'accès entrepôt. */
function findUserByCode(string $code): ?array {
    $code = preg_replace('/\D/', '', trim($code));
    if ($code === '') return null;

    $stmt = db()->prepare("SELECT * FROM cargo_users WHERE code_acces = ? LIMIT 1");
    $stmt->execute([$code]);
    return $stmt->fetch() ?: null;
}

/** Version publique d'un utilisateur : sans mot de passe ni données internes. */
function userPublic(array $u): array {
    return [
        'id'                 => (int)$u['id'],
        'uuid'               => $u['uuid'],
        'nom'                => $u['nom'],
        'prenom'             => $u['prenom'],
        'nom_complet'        => trim(($u['prenom'] ?? '') . ' ' . ($u['nom'] ?? '')),
        'email'              => $u['email'],
        'telephone'          => $u['telephone'],
        'role'               => $u['role'],
        'statut'             => $u['statut'],
        'avatar'             => $u['avatar'] ?? null,
        'agence'             => $u['agence'] ?? null,
        // Le code d'accès n'est jamais renvoyé : on indique seulement s'il existe.
        'a_code_acces'       => !empty($u['code_acces']),
        'pays'               => $u['pays'] ?? null,
        'ville'              => $u['ville'] ?? null,
        'langue'             => $u['langue'] ?? 'fr',
        'derniere_connexion' => $u['derniere_connexion'] ?? null,
        'created_at'         => $u['created_at'],
    ];
}
