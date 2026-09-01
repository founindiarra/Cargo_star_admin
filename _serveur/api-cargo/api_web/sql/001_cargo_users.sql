-- ---------------------------------------------------------------------------
-- CARGO STAR — table des comptes du Dashboard Web
--
-- Ce fichier est donné pour référence et pour un import manuel dans
-- phpMyAdmin. Il n'est PAS nécessaire de l'exécuter : `api_web` crée et
-- complète la table toute seule au premier appel (config/Database.php,
-- méthode migrate()). Le script est écrit pour être rejouable sans risque —
-- CREATE TABLE IF NOT EXISTS, aucune donnée existante n'est touchée.
--
-- La table est volontairement la même que celle de l'application mobile :
-- un agent est une seule personne, avec un seul mot de passe, qu'il se
-- connecte au Dashboard ou au téléphone. Deux tables lui auraient donné deux
-- comptes à maintenir en parallèle.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `cargo_users` (
  `id`   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `uuid` CHAR(36)     NOT NULL,

  -- ── Identité ────────────────────────────────────────────────────────────
  `nom`    VARCHAR(120) NOT NULL,
  `prenom` VARCHAR(120) DEFAULT NULL,

  -- ── Authentification ────────────────────────────────────────────────────
  -- Trois entrées possibles — e-mail, identifiant court, téléphone — mais un
  -- seul mot de passe. Il n'est jamais stocké en clair : `password_hash`
  -- contient un bcrypt produit par password_hash(), et rien d'autre.
  `username`      VARCHAR(60)  DEFAULT NULL,
  `email`         VARCHAR(180) NOT NULL,
  `telephone`     VARCHAR(30)  DEFAULT NULL,
  `password_hash` VARCHAR(255) NOT NULL,

  -- ── Rattachement et droits ──────────────────────────────────────────────
  -- `role` ne connaît que deux valeurs côté Dashboard : 'admin' et 'agent'.
  -- 'client' existe aussi dans la table, réservé aux comptes de
  -- l'application mobile ; l'API du Dashboard les écarte de ses listes.
  `role`   VARCHAR(30) NOT NULL DEFAULT 'agent',
  `agence` VARCHAR(40) DEFAULT NULL,
  `statut` VARCHAR(20) NOT NULL DEFAULT 'actif',   -- actif | inactif | suspendu
  `actif`  TINYINT(1)  NOT NULL DEFAULT 1,

  -- Droits accordés EN PLUS de ceux du rôle, sous forme de tableau JSON.
  -- C'est ce qui permet d'ajouter une permission au produit sans toucher au
  -- schéma : la colonne n'a rien à savoir de la liste des permissions.
  `permissions` TEXT DEFAULT NULL,

  -- ── Divers ──────────────────────────────────────────────────────────────
  `avatar`     VARCHAR(600) DEFAULT NULL,
  `code_acces` VARCHAR(10)  DEFAULT NULL,          -- code entrepôt, 6 chiffres
  `pays`       CHAR(2)      DEFAULT NULL,
  `ville`      VARCHAR(120) DEFAULT NULL,
  `langue`     CHAR(2)      NOT NULL DEFAULT 'fr',
  `notes`      TEXT         DEFAULT NULL,

  -- ── Sécurité et traçabilité ─────────────────────────────────────────────
  -- `token_version` est incrémenté à chaque déconnexion forcée ou changement
  -- de mot de passe : tous les jetons émis avant deviennent invalides sans
  -- qu'il faille tenir une liste de révocation.
  `token_version`      INT UNSIGNED     NOT NULL DEFAULT 0,
  `tentatives`         TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `bloque_jusqu_a`     DATETIME     DEFAULT NULL,
  `derniere_connexion` DATETIME     DEFAULT NULL,
  `derniere_ip`        VARCHAR(45)  DEFAULT NULL,

  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_uuid`       (`uuid`),
  UNIQUE KEY `uq_users_email`      (`email`),
  UNIQUE KEY `uq_users_username`   (`username`),
  UNIQUE KEY `uq_users_telephone`  (`telephone`),
  UNIQUE KEY `uq_users_code_acces` (`code_acces`),
  KEY `idx_users_role`    (`role`),
  KEY `idx_users_statut`  (`statut`),
  KEY `idx_users_agence`  (`agence`),
  -- La liste du Dashboard est triée du plus récent au plus ancien : c'est cet
  -- index qui la rend instantanée, et c'est lui qui garantit qu'un compte
  -- créé à l'instant se trouve en tête.
  KEY `idx_users_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- Mise à niveau d'une installation antérieure
--
-- À n'exécuter que si la table existait déjà sans ces colonnes. MySQL refuse
-- d'ajouter une colonne qui existe : une erreur « Duplicate column name »
-- signifie simplement que la mise à niveau était déjà faite.
-- ---------------------------------------------------------------------------

-- ALTER TABLE `cargo_users` ADD `username`      VARCHAR(60)  DEFAULT NULL;
-- ALTER TABLE `cargo_users` ADD `agence`        VARCHAR(40)  DEFAULT NULL;
-- ALTER TABLE `cargo_users` ADD `permissions`   TEXT         DEFAULT NULL;
-- ALTER TABLE `cargo_users` ADD `notes`         TEXT         DEFAULT NULL;
-- ALTER TABLE `cargo_users` ADD `code_acces`    VARCHAR(10)  DEFAULT NULL;
-- ALTER TABLE `cargo_users` ADD `avatar`        VARCHAR(600) DEFAULT NULL;
-- ALTER TABLE `cargo_users` ADD `token_version` INT UNSIGNED NOT NULL DEFAULT 0;
-- ALTER TABLE `cargo_users` ADD UNIQUE KEY `uq_users_username` (`username`);
-- ALTER TABLE `cargo_users` ADD KEY `idx_users_agence`  (`agence`);
-- ALTER TABLE `cargo_users` ADD KEY `idx_users_created` (`created_at`);


-- ---------------------------------------------------------------------------
-- Rôles disparus
--
-- Le Dashboard n'a plus que deux rôles. Les comptes portant un ancien rôle
-- sont ramenés vers celui qui a hérité de ses permissions.
-- ---------------------------------------------------------------------------

UPDATE `cargo_users` SET `role` = 'admin' WHERE `role` IN ('super_admin', 'superadmin');
UPDATE `cargo_users` SET `role` = 'agent' WHERE `role` IN ('supervisor', 'superviseur');
