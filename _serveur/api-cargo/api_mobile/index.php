<?php
/**
 * ACCUEIL — API MOBILE CARGO STAR
 *
 * Ce fichier ne traite aucune requête de l'application : les points d'entrée
 * restent `api/login.php`, `api/auth.php` et `api/upload.php`, appelés
 * directement comme avant.
 *
 * Il existe pour une seule raison, mais elle compte : quand l'application
 * affiche « Serveur injoignable », il faut pouvoir savoir en une adresse si
 * le problème vient du réseau, du dossier, de PHP ou de MySQL. Ouvrir
 *
 *   https://…/api-cargo/api_mobile/
 *
 * dans un navigateur répond à cette question, sans jeton et sans rien
 * modifier.
 *
 *   api-cargo/
 *   ├── api/          ← l'ancienne API, laissée en place
 *   ├── api_web/      ← API du Dashboard Web
 *   └── api_mobile/   ← API de l'application Mobile (ce dossier)
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  CE QUE CE DOSSIER SERT, ET CE QU'IL NE SERT PAS
 * ─────────────────────────────────────────────────────────────────────────
 *
 * `api_mobile` tient TROIS choses, et rien d'autre :
 *
 *   • les COMPTES — inscription, connexion, profil, mot de passe ;
 *   • les JETONS — émission, renouvellement, révocation ;
 *   • les FICHIERS — téléversement des photos et des pièces jointes.
 *
 * Tout le MÉTIER — colis, expéditions, armateurs, tarifs, réclamations —
 * vit dans `api_web` et l'application l'appelle directement là-bas, via
 * `SHARED_API_URL` dans `lib/api.ts`. Ce n'est pas un provisoire : c'est ce
 * qui garantit qu'un colis enregistré au comptoir et le même colis vu depuis
 * un téléphone sont la même ligne, avec les mêmes règles de cycle de vie.
 * Dupliquer la logique des colis ici la ferait diverger en trois semaines.
 *
 * Les deux API partagent la base et le même secret de signature : un jeton
 * émis ici est accepté là-bas. C'est ce qui permet la répartition ci-dessus
 * sans deux sessions à tenir.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';

/** Diagnostic de la connexion MySQL, sans révéler les identifiants. */
function etatBase(): array
{
    try {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5],
        );

        $comptes = (int) $pdo->query('SELECT COUNT(*) FROM cargo_users')->fetchColumn();

        return [
            'connectee' => true,
            'base'      => DB_NAME,
            'comptes'   => $comptes,
        ];
    } catch (Throwable $e) {
        // Le message brut de PDO nomme l'hôte et l'utilisateur : on n'en
        // garde que le code, qui suffit à orienter le diagnostic.
        return [
            'connectee' => false,
            'base'      => DB_NAME,
            'erreur'    => 'SQLSTATE ' . ($e->getCode() ?: '?'),
            'piste'     => DB_PASS === 'change_me'
                ? "Les identifiants de config/config.php sont encore ceux d'exemple."
                : "Vérifiez le nom de la base, l'utilisateur et son rattachement dans le panneau d'hébergement.",
        ];
    }
}

$base = __DIR__ . '/uploads';

respond([
    'success' => true,
    'message' => 'API Mobile opérationnelle.',
    'api'     => 'CARGO STAR — Application Mobile',
    'version' => '1.0',
    'php'     => PHP_VERSION,
    'base'    => etatBase(),
    'uploads' => [
        'dossier'   => is_dir(UPLOAD_DIR),
        'accessible' => is_dir(UPLOAD_DIR) && is_writable(UPLOAD_DIR),
        'url'       => UPLOAD_URL,
    ],
    // L'en-tête Authorization est la panne la plus fréquente après un
    // déménagement de dossier : on dit tout de suite s'il arrive jusqu'à PHP.
    'authorization_recu' => bearerToken() !== '',
    'points_entree' => [
        'api/login.php?action=login'     => 'connexion par e-mail ou téléphone',
        'api/login.php?action=code'      => 'connexion du personnel par code à 6 chiffres',
        'api/login.php?action=logout'    => 'déconnexion, invalide tous les jetons',
        'api/auth.php?action=register'   => 'inscription d’un client',
        'api/auth.php?action=me'         => 'profil du porteur du jeton',
        'api/auth.php?action=verify'     => 'validité du jeton',
        'api/auth.php?action=refresh'    => 'renouvellement du jeton',
        'api/auth.php?action=password'   => 'changement de mot de passe',
        'api/auth.php?action=profile'    => 'mise à jour du profil',
        'api/auth.php?action=revoke'     => 'révocation des jetons',
        'api/auth.php?action=users'      => 'liste des comptes (personnel)',
        'api/auth.php?action=statut'     => 'changement de statut (personnel)',
        'api/auth.php?action=role'       => 'changement de rôle (administrateur)',
        'api/upload.php?action=upload'   => 'téléversement d’un fichier',
        'api/upload.php?action=multiple' => 'téléversement multiple',
        'api/upload.php?action=avatar'   => 'photo de profil',
        'api/upload.php?action=list'     => 'liste des fichiers',
        'api/upload.php?action=get'      => 'détail d’un fichier',
        'api/upload.php?action=download' => 'téléchargement',
        'api/upload.php?action=delete'   => 'suppression',
    ],
    /*
     * Le métier est ailleurs, et il faut le dire ici : c'est cette page
     * qu'on ouvre quand « ça ne marche pas », et chercher les colis dans ce
     * dossier fait perdre une demi-heure.
     */
    'metier' => [
        'ou'      => '../api_web/index.php?route=…',
        'colis'   => 'route=colis/mes · colis/{id}/details · colis/recherche',
        'reclamations' => 'route=reclamations · reclamations/mes',
        'comptes_clients' => 'route=clients/comptes',
        'note'    => 'Même base, même secret de jeton : le jeton émis ici y est accepté.',
    ],
]);
