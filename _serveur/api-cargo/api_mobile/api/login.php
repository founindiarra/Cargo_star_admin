<?php
/**
 * API LOGIN — CARGO STAR
 *
 * Un seul rôle : vérifier des identifiants et rendre un jeton.
 * La suite du cycle de vie du jeton (vérification, renouvellement,
 * inscription) est dans api/auth.php.
 *
 *   POST  login.php                → connexion
 *   POST  login.php?action=logout  → déconnexion (révoque tous les jetons)
 *
 * Corps attendu pour la connexion :
 *   { "identifiant": "admin@cargo-star.com", "password": "Admin@2026" }
 *
 * « identifiant » accepte indifféremment l'e-mail ou le numéro de téléphone.
 *
 * Protections :
 *   • Message d'erreur identique que le compte existe ou non (pas d'énumération)
 *   • Compte verrouillé 15 minutes après 5 échecs consécutifs
 *   • Mot de passe vérifié par password_verify (bcrypt), jamais comparé en clair
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/token.php';

const MAX_TENTATIVES   = 5;
const DUREE_BLOCAGE    = 900; // 15 minutes

// ═══════════════════════════ Connexion ════════════════════════════════════
function connexion(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        respond(['success' => false, 'message' => 'Méthode POST requise.'], 405);
    }

    $identifiant = clean(param('identifiant', param('email', param('telephone', ''))));
    $password    = (string)param('password', '');

    if ($identifiant === '' || $password === '') {
        respond([
            'success' => false,
            'message' => 'Identifiant et mot de passe sont requis.',
        ], 422);
    }

    $user = findUser($identifiant);

    // Compte inexistant : même message que mot de passe faux.
    if (!$user) {
        respond([
            'success' => false,
            'code'    => 'identifiants_invalides',
            'message' => 'Identifiant ou mot de passe incorrect.',
        ], 401);
    }

    // ── Compte verrouillé ? ───────────────────────────────────────────────
    if (!empty($user['bloque_jusqu_a']) && strtotime($user['bloque_jusqu_a']) > time()) {
        $reste = strtotime($user['bloque_jusqu_a']) - time();
        respond([
            'success'        => false,
            'code'           => 'compte_bloque',
            'message'        => 'Trop de tentatives. Compte bloqué pendant ' . ceil($reste / 60) . ' minute(s).',
            'bloque_jusqu_a' => $user['bloque_jusqu_a'],
        ], 423);
    }

    // ── Mot de passe ──────────────────────────────────────────────────────
    if (!password_verify($password, (string)$user['password_hash'])) {
        echecConnexion((int)$user['id']);
        respond([
            'success' => false,
            'code'    => 'identifiants_invalides',
            'message' => 'Identifiant ou mot de passe incorrect.',
        ], 401);
    }

    // ── Compte utilisable ? ───────────────────────────────────────────────
    if ((int)$user['actif'] !== 1 || $user['statut'] !== 'actif') {
        respond([
            'success' => false,
            'code'    => 'compte_inactif',
            'message' => 'Votre compte est ' . $user['statut'] . '. Contactez l\'administrateur.',
        ], 403);
    }

    // Le coût bcrypt a pu changer depuis la création du compte : on réhache.
    if (password_needs_rehash((string)$user['password_hash'], PASSWORD_BCRYPT, ['cost' => 10])) {
        db()->prepare("UPDATE cargo_users SET password_hash = ? WHERE id = ?")
            ->execute([password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]), (int)$user['id']]);
    }

    succesConnexion((int)$user['id']);

    // On relit la ligne pour renvoyer la dernière connexion à jour
    $user = getUser((int)$user['id']);

    respond([
        'success' => true,
        'message' => 'Connexion réussie.',
        'user'    => userPublic($user),
        'tokens'  => makeTokenPair($user),
    ]);
}

/** Remet les compteurs à zéro et trace la connexion. */
function succesConnexion(int $id): void {
    db()->prepare("
        UPDATE cargo_users
           SET tentatives = 0,
               bloque_jusqu_a = NULL,
               derniere_connexion = NOW(),
               derniere_ip = ?
         WHERE id = ?
    ")->execute([clientIp(), $id]);
}

/** Incrémente les échecs et verrouille au-delà du seuil. */
function echecConnexion(int $id): void {
    db()->prepare("UPDATE cargo_users SET tentatives = tentatives + 1 WHERE id = ?")->execute([$id]);

    $stmt = db()->prepare("SELECT tentatives FROM cargo_users WHERE id = ?");
    $stmt->execute([$id]);
    $tentatives = (int)($stmt->fetch()['tentatives'] ?? 0);

    if ($tentatives >= MAX_TENTATIVES) {
        db()->prepare("
            UPDATE cargo_users
               SET bloque_jusqu_a = DATE_ADD(NOW(), INTERVAL ? SECOND),
                   tentatives = 0
             WHERE id = ?
        ")->execute([DUREE_BLOCAGE, $id]);
    }
}

// ═══════════════════ Connexion rapide par code d'accès ═══════════════════
/**
 * Saisie à une main en entrepôt : un code à 6 chiffres, pas de mot de passe.
 * Réservé au personnel (admin, agent) — un client n'a pas de code d'accès.
 *
 * Le code est un secret court : il subit donc le même verrouillage que le
 * mot de passe, mais compté par adresse IP puisqu'on ne sait pas à l'avance
 * de quel compte il s'agit.
 */
function connexionParCode(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        respond(['success' => false, 'message' => 'Méthode POST requise.'], 405);
    }

    $code = preg_replace('/\D/', '', clean(param('code', '')));

    if (strlen($code) < 4) {
        respond(['success' => false, 'code' => 'code_invalide', 'message' => 'Code d\'accès invalide.'], 422);
    }

    if (codeIpBloquee()) {
        respond([
            'success' => false,
            'code'    => 'trop_de_tentatives',
            'message' => 'Trop de tentatives depuis cet appareil. Réessayez dans quelques minutes.',
        ], 429);
    }

    $user = findUserByCode($code);

    if (!$user || !in_array($user['role'], ['admin', 'agent'], true)) {
        enregistrerEchecCode();
        respond(['success' => false, 'code' => 'code_invalide', 'message' => 'Code d\'accès invalide.'], 401);
    }

    if ((int)$user['actif'] !== 1 || $user['statut'] !== 'actif') {
        respond([
            'success' => false,
            'code'    => 'compte_inactif',
            'message' => 'Ce compte est ' . $user['statut'] . '.',
        ], 403);
    }

    reinitialiserEchecsCode();
    succesConnexion((int)$user['id']);
    $user = getUser((int)$user['id']);

    respond([
        'success' => true,
        'message' => 'Connexion réussie.',
        'user'    => userPublic($user),
        'tokens'  => makeTokenPair($user),
    ]);
}

/** Fichier compteur des essais de code, par IP. */
function fichierCompteurCode(): string {
    $dossier = dirname(__DIR__) . '/storage';
    if (!is_dir($dossier)) @mkdir($dossier, 0755, true);
    return $dossier . '/code_' . sha1(clientIp()) . '.json';
}

function codeIpBloquee(): bool {
    $fichier = fichierCompteurCode();
    if (!is_file($fichier)) return false;

    $etat = json_decode((string)@file_get_contents($fichier), true);
    if (!is_array($etat)) return false;

    return (int)($etat['essais'] ?? 0) >= MAX_TENTATIVES
        && (int)($etat['jusqu_a'] ?? 0) > time();
}

function enregistrerEchecCode(): void {
    $fichier = fichierCompteurCode();
    $etat    = ['essais' => 0, 'jusqu_a' => 0];

    if (is_file($fichier)) {
        $lu = json_decode((string)@file_get_contents($fichier), true);
        if (is_array($lu) && (int)($lu['jusqu_a'] ?? 0) > time()) $etat = $lu;
    }

    $etat['essais']  = (int)$etat['essais'] + 1;
    $etat['jusqu_a'] = time() + DUREE_BLOCAGE;

    @file_put_contents($fichier, json_encode($etat), LOCK_EX);
}

function reinitialiserEchecsCode(): void {
    $fichier = fichierCompteurCode();
    if (is_file($fichier)) @unlink($fichier);
}

// ═══════════════════════════ Déconnexion ══════════════════════════════════
function deconnexion(): void {
    $user = requireAuth();

    // Invalide instantanément tous les jetons émis pour ce compte,
    // sur tous les appareils.
    revokeTokens((int)$user['id']);

    respond([
        'success' => true,
        'message' => 'Déconnexion effectuée. Tous les jetons de ce compte sont invalidés.',
    ]);
}

// ═══════════════════════════ Routage ══════════════════════════════════════
try {
    ensureSchema();

    $action = clean($_GET['action'] ?? 'login');

    if ($action === 'login')  connexion();
    if ($action === 'code')   connexionParCode();
    if ($action === 'logout') deconnexion();

    respond([
        'success' => false,
        'message' => 'Action inconnue : ' . $action,
        'actions' => ['login', 'code', 'logout'],
    ], 404);
} catch (Throwable $e) {
    respond(['success' => false, 'message' => 'Erreur serveur.', 'detail' => $e->getMessage()], 500);
}
