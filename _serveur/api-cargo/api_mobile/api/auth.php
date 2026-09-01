<?php
/**
 * API AUTHENTIFICATION & JETONS — CARGO STAR
 *
 * Tout ce qui touche au compte et au cycle de vie du jeton.
 * La seule vérification d'identifiants est dans api/login.php.
 *
 *   POST auth.php?action=register   inscription + jeton immédiat
 *   GET  auth.php?action=me         profil du porteur du jeton
 *   GET  auth.php?action=verify     le jeton est-il encore valide ?
 *   POST auth.php?action=refresh    nouveau couple de jetons (refresh_token)
 *   POST auth.php?action=password   changement de mot de passe
 *   POST auth.php?action=profile    mise à jour de son propre profil
 *   POST auth.php?action=revoke     invalide tous les jetons du compte
 *
 *   GET  auth.php?action=users      liste des comptes        (admin)
 *   POST auth.php?action=statut     activer / suspendre      (admin)
 *   POST auth.php?action=role       changer le rôle          (admin)
 *
 * Le jeton se transmet dans l'en-tête :
 *   Authorization: Bearer <access_token>
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/token.php';

// Rôles acceptés par l'API.
//
// CARGO STAR n'a plus que DEUX rôles pour son personnel : « admin » et
// « agent ». « supervisor » a été supprimé — ses permissions sont passées à
// l'agent — et n'est volontairement plus listé ici : il ne peut donc plus
// être attribué ni par l'inscription, ni par le changement de rôle. Les
// comptes qui le portaient encore sont ramenés sur « agent » par la
// migration de config/database.php.
//
// « client » et « transporteur » ne sont pas des rôles du personnel : ils
// n'ouvrent pas l'espace agent.
$ROLES   = ['admin', 'agent', 'client', 'transporteur'];

/** Rôles qui donnent accès à l'espace du personnel. */
const ROLES_PERSONNEL = ['admin', 'agent'];
$STATUTS = ['actif', 'inactif', 'suspendu', 'en_attente'];

// ═══════════════════════════ Inscription ══════════════════════════════════
function inscription(): void {
    global $ROLES;

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        respond(['success' => false, 'message' => 'Méthode POST requise.'], 405);
    }

    $nom       = clean(param('nom', ''));
    $prenom    = clean(param('prenom', ''));
    $email     = cleanEmail(param('email', ''));
    $telephone = cleanPhone(param('telephone', ''));
    $password  = (string)param('password', '');
    $role      = clean(param('role', 'client'));

    // ── Validation ────────────────────────────────────────────────────────
    $erreurs = [];

    if ($nom === '')                                       $erreurs['nom'] = 'Le nom est obligatoire.';
    if ($email === '')                                     $erreurs['email'] = 'L\'e-mail est obligatoire.';
    elseif (!filter_var($email, FILTER_VALIDATE_EMAIL))    $erreurs['email'] = 'Adresse e-mail invalide.';
    if (strlen($password) < 8)                             $erreurs['password'] = 'Le mot de passe doit contenir au moins 8 caractères.';
    elseif (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password))
                                                           $erreurs['password'] = 'Le mot de passe doit contenir au moins une lettre et un chiffre.';
    if ($telephone !== '' && strlen($telephone) < 8)       $erreurs['telephone'] = 'Numéro de téléphone invalide.';

    // Seul un administrateur connecté peut créer un compte privilégié.
    $auteur = currentUser();
    $parAdmin = $auteur && $auteur['role'] === 'admin';

    if (!in_array($role, $ROLES, true)) $role = 'client';
    if (in_array($role, ROLES_PERSONNEL, true) && !$parAdmin) {
        $role = 'client';
    }

    // Agence et code d'accès entrepôt : réservés aux comptes créés par un admin.
    $agence    = $parAdmin ? (clean(param('agence', '')) ?: null) : null;
    $codeAcces = null;

    if ($parAdmin && in_array($role, ROLES_PERSONNEL, true)) {
        $codeAcces = preg_replace('/\D/', '', clean(param('code_acces', '')));

        if ($codeAcces === '') {
            $codeAcces = null;
        } elseif (strlen($codeAcces) < 4 || strlen($codeAcces) > 10) {
            $erreurs['code_acces'] = 'Le code d\'accès doit contenir entre 4 et 10 chiffres.';
        } else {
            $stmt = db()->prepare("SELECT id FROM cargo_users WHERE code_acces = ? LIMIT 1");
            $stmt->execute([$codeAcces]);
            if ($stmt->fetch()) $erreurs['code_acces'] = 'Ce code d\'accès est déjà attribué.';
        }
    }

    if ($erreurs) {
        respond(['success' => false, 'message' => 'Données invalides.', 'errors' => $erreurs], 422);
    }

    // ── Doublons ──────────────────────────────────────────────────────────
    $stmt = db()->prepare("SELECT id FROM cargo_users WHERE email = ? LIMIT 1");
    $stmt->execute([$email]);
    if ($stmt->fetch()) {
        respond(['success' => false, 'message' => 'Cette adresse e-mail est déjà utilisée.'], 409);
    }

    if ($telephone !== '') {
        $stmt = db()->prepare("SELECT id FROM cargo_users WHERE telephone = ? LIMIT 1");
        $stmt->execute([$telephone]);
        if ($stmt->fetch()) {
            respond(['success' => false, 'message' => 'Ce numéro de téléphone est déjà utilisé.'], 409);
        }
    }

    // ── Création ──────────────────────────────────────────────────────────
    $stmt = db()->prepare("
        INSERT INTO cargo_users (uuid, nom, prenom, email, telephone, password_hash, role, statut, pays, ville, langue, agence, code_acces)
        VALUES (?, ?, ?, ?, ?, ?, ?, 'actif', ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        uuid4(),
        upperText($nom),
        $prenom ?: null,
        $email,
        $telephone ?: null,
        password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]),
        $role,
        clean(param('pays', '')) ?: null,
        clean(param('ville', '')) ?: null,
        in_array(param('langue', 'fr'), ['fr', 'en', 'zh'], true) ? param('langue', 'fr') : 'fr',
        $agence,
        $codeAcces,
    ]);

    $user = getUser((int)db()->lastInsertId());

    respond([
        'success' => true,
        'message' => 'Compte créé avec succès.',
        'user'    => userPublic($user),
        'tokens'  => makeTokenPair($user),
    ], 201);
}

// ═══════════════════════════ Profil du porteur ════════════════════════════
function moi(): void {
    $user = requireAuth();
    respond(['success' => true, 'user' => userPublic($user)]);
}

// ═══════════════════════════ Vérification du jeton ════════════════════════
function verifier(): void {
    $user = currentUser();

    if (!$user) {
        respond([
            'success' => false,
            'valide'  => false,
            'message' => 'Jeton absent, expiré ou révoqué.',
        ], 401);
    }

    $data = readToken(bearerToken(), 'access');

    respond([
        'success'    => true,
        'valide'     => true,
        'user'       => userPublic($user),
        'expire_le'  => date('c', $data['expire']),
        'expire_dans'=> max(0, $data['expire'] - time()),
    ]);
}

// ═══════════════════════════ Renouvellement ═══════════════════════════════
function renouveler(): void {
    $refresh = clean(param('refresh_token', ''));

    // À défaut, on accepte le refresh_token dans l'en-tête Authorization.
    if ($refresh === '') $refresh = bearerToken();

    $data = readToken($refresh, 'refresh');
    if (!$data) {
        respond([
            'success' => false,
            'code'    => 'refresh_invalide',
            'message' => 'Jeton de rafraîchissement invalide ou expiré. Reconnectez-vous.',
        ], 401);
    }

    $user = getUser($data['id']);
    if (!$user || (int)$user['token_version'] !== $data['tv']) {
        respond([
            'success' => false,
            'code'    => 'refresh_revoque',
            'message' => 'Session révoquée. Reconnectez-vous.',
        ], 401);
    }

    if ((int)$user['actif'] !== 1 || $user['statut'] !== 'actif') {
        respond(['success' => false, 'message' => 'Compte inactif.'], 403);
    }

    respond([
        'success' => true,
        'message' => 'Jetons renouvelés.',
        'user'    => userPublic($user),
        'tokens'  => makeTokenPair($user),
    ]);
}

// ═══════════════════════════ Mot de passe ═════════════════════════════════
function changerMotDePasse(): void {
    $user = requireAuth();

    $ancien  = (string)param('ancien_password', '');
    $nouveau = (string)param('nouveau_password', '');

    if (!password_verify($ancien, (string)$user['password_hash'])) {
        respond(['success' => false, 'message' => 'L\'ancien mot de passe est incorrect.'], 422);
    }

    if (strlen($nouveau) < 8 || !preg_match('/[A-Za-z]/', $nouveau) || !preg_match('/\d/', $nouveau)) {
        respond([
            'success' => false,
            'message' => 'Le nouveau mot de passe doit contenir au moins 8 caractères, dont une lettre et un chiffre.',
        ], 422);
    }

    if (password_verify($nouveau, (string)$user['password_hash'])) {
        respond(['success' => false, 'message' => 'Le nouveau mot de passe doit être différent de l\'ancien.'], 422);
    }

    // token_version + 1 : tous les jetons existants deviennent invalides.
    db()->prepare("
        UPDATE cargo_users
           SET password_hash = ?, token_version = token_version + 1
         WHERE id = ?
    ")->execute([password_hash($nouveau, PASSWORD_BCRYPT, ['cost' => 10]), (int)$user['id']]);

    $user = getUser((int)$user['id']);

    respond([
        'success' => true,
        'message' => 'Mot de passe modifié. Voici de nouveaux jetons.',
        'tokens'  => makeTokenPair($user),
    ]);
}

// ═══════════════════════════ Profil ═══════════════════════════════════════
function majProfil(): void {
    $user = requireAuth();

    $champs = [];
    $valeurs = [];

    foreach (['nom', 'prenom', 'pays', 'ville', 'avatar'] as $c) {
        $v = param($c, null);
        if ($v !== null) {
            $champs[]  = "{$c} = ?";
            $valeurs[] = clean($v) ?: null;
        }
    }

    $langue = param('langue', null);
    if ($langue !== null && in_array($langue, ['fr', 'en', 'zh'], true)) {
        $champs[]  = 'langue = ?';
        $valeurs[] = $langue;
    }

    $telephone = param('telephone', null);
    if ($telephone !== null) {
        $tel  = cleanPhone($telephone);
        $stmt = db()->prepare("SELECT id FROM cargo_users WHERE telephone = ? AND id <> ? LIMIT 1");
        $stmt->execute([$tel, (int)$user['id']]);
        if ($stmt->fetch()) {
            respond(['success' => false, 'message' => 'Ce numéro de téléphone est déjà utilisé.'], 409);
        }
        $champs[]  = 'telephone = ?';
        $valeurs[] = $tel ?: null;
    }

    if (!$champs) {
        respond(['success' => false, 'message' => 'Aucune donnée à mettre à jour.'], 422);
    }

    $valeurs[] = (int)$user['id'];
    db()->prepare("UPDATE cargo_users SET " . implode(', ', $champs) . " WHERE id = ?")->execute($valeurs);

    respond([
        'success' => true,
        'message' => 'Profil mis à jour.',
        'user'    => userPublic(getUser((int)$user['id'])),
    ]);
}

// ═══════════════════════════ Révocation ═══════════════════════════════════
function revoquer(): void {
    $user = requireAuth();
    revokeTokens((int)$user['id']);

    respond([
        'success' => true,
        'message' => 'Tous les jetons de ce compte ont été invalidés.',
    ]);
}

// ═══════════════════════════ Liste des comptes (admin) ════════════════════
function listeUtilisateurs(): void {
    requireAuth(['admin', 'agent']);

    $where  = ['1 = 1'];
    $params = [];

    $role = clean($_GET['role'] ?? '');
    if ($role !== '') { $where[] = 'role = ?';   $params[] = $role; }

    $statut = clean($_GET['statut'] ?? '');
    if ($statut !== '') { $where[] = 'statut = ?'; $params[] = $statut; }

    $recherche = clean($_GET['search'] ?? '');
    if ($recherche !== '') {
        $where[] = '(nom LIKE ? OR prenom LIKE ? OR email LIKE ? OR telephone LIKE ?)';
        $like = '%' . $recherche . '%';
        array_push($params, $like, $like, $like, $like);
    }

    $sql   = implode(' AND ', $where);
    $page  = max(1, (int)($_GET['page'] ?? 1));
    $taille = min(100, max(1, (int)($_GET['per_page'] ?? 20)));
    $offset = ($page - 1) * $taille;

    $stmt = db()->prepare("SELECT COUNT(*) FROM cargo_users WHERE {$sql}");
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();

    $stmt = db()->prepare("
        SELECT * FROM cargo_users
        WHERE {$sql}
        ORDER BY created_at DESC
        LIMIT {$taille} OFFSET {$offset}
    ");
    $stmt->execute($params);

    respond([
        'success'    => true,
        'data'       => array_map('userPublic', $stmt->fetchAll()),
        'pagination' => [
            'total'        => $total,
            'page'         => $page,
            'per_page'     => $taille,
            'dernier_page' => max(1, (int)ceil($total / $taille)),
        ],
    ]);
}

// ═══════════════════════════ Statut (admin) ═══════════════════════════════
function changerStatut(): void {
    global $STATUTS;

    $admin  = requireAuth(['admin']);
    $id     = (int)param('id', 0);
    $statut = clean(param('statut', ''));

    if ($id <= 0 || !in_array($statut, $STATUTS, true)) {
        respond([
            'success'  => false,
            'message'  => 'Identifiant et statut valides requis.',
            'statuts'  => $STATUTS,
        ], 422);
    }

    if ($id === (int)$admin['id']) {
        respond(['success' => false, 'message' => 'Vous ne pouvez pas modifier votre propre statut.'], 400);
    }

    if (!getUser($id)) {
        respond(['success' => false, 'message' => 'Utilisateur introuvable.'], 404);
    }

    db()->prepare("UPDATE cargo_users SET statut = ?, actif = ? WHERE id = ?")
        ->execute([$statut, $statut === 'actif' ? 1 : 0, $id]);

    // Un compte qui n'est plus actif perd ses sessions en cours.
    if ($statut !== 'actif') revokeTokens($id);

    respond([
        'success' => true,
        'message' => 'Statut mis à jour.',
        'user'    => userPublic(getUser($id)),
    ]);
}

// ═══════════════════════════ Rôle (admin) ═════════════════════════════════
function changerRole(): void {
    global $ROLES;

    $admin = requireAuth(['admin']);
    $id    = (int)param('id', 0);
    $role  = clean(param('role', ''));

    if ($id <= 0 || !in_array($role, $ROLES, true)) {
        respond(['success' => false, 'message' => 'Identifiant et rôle valides requis.', 'roles' => $ROLES], 422);
    }

    if ($id === (int)$admin['id']) {
        respond(['success' => false, 'message' => 'Vous ne pouvez pas modifier votre propre rôle.'], 400);
    }

    if (!getUser($id)) {
        respond(['success' => false, 'message' => 'Utilisateur introuvable.'], 404);
    }

    db()->prepare("UPDATE cargo_users SET role = ? WHERE id = ?")->execute([$role, $id]);
    revokeTokens($id); // le rôle est inscrit dans les jetons côté client

    respond([
        'success' => true,
        'message' => 'Rôle mis à jour.',
        'user'    => userPublic(getUser($id)),
    ]);
}

// ═══════════════════════════ Routage ══════════════════════════════════════
try {
    ensureSchema();

    $action = clean($_GET['action'] ?? 'me');

    if ($action === 'register') inscription();
    if ($action === 'me')       moi();
    if ($action === 'verify')   verifier();
    if ($action === 'refresh')  renouveler();
    if ($action === 'password') changerMotDePasse();
    if ($action === 'profile')  majProfil();
    if ($action === 'revoke')   revoquer();
    if ($action === 'users')    listeUtilisateurs();
    if ($action === 'statut')   changerStatut();
    if ($action === 'role')     changerRole();

    respond([
        'success' => false,
        'message' => 'Action inconnue : ' . $action,
        'actions' => ['register', 'me', 'verify', 'refresh', 'password', 'profile', 'revoke', 'users', 'statut', 'role'],
    ], 404);
} catch (Throwable $e) {
    respond(['success' => false, 'message' => 'Erreur serveur.', 'detail' => $e->getMessage()], 500);
}
