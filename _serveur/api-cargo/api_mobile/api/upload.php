<?php
/**
 * API FICHIERS — CARGO STAR
 *
 * Téléversement, listage, téléchargement et suppression de fichiers.
 * Toutes les actions exigent un jeton valide (Authorization: Bearer …).
 *
 *   POST upload.php                      envoi d'un fichier (multipart/form-data)
 *   POST upload.php?action=multiple      envoi de plusieurs fichiers d'un coup
 *   POST upload.php?action=avatar        envoi + rattachement à son profil
 *   GET  upload.php?action=list          liste des fichiers
 *   GET  upload.php?action=get&uuid=…    métadonnées d'un fichier
 *   GET  upload.php?action=download&uuid=…  téléchargement du contenu
 *   POST upload.php?action=delete        suppression (propriétaire ou admin)
 *
 * Envoi type (champ de formulaire nommé « fichier ») :
 *   curl -X POST https://…/api/upload.php \
 *        -H "Authorization: Bearer <token>" \
 *        -F "fichier=@facture.pdf" \
 *        -F "categorie=document" \
 *        -F "reference=CS-2026-001"
 *
 * Sécurité :
 *   • extension ET type MIME réel vérifiés (finfo, pas le type déclaré)
 *   • nom de stockage aléatoire : le nom d'origine ne touche jamais le disque
 *   • taille plafonnée (MAX_UPLOAD_SIZE)
 *   • le dossier uploads/ interdit l'exécution de PHP via son .htaccess
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/token.php';

// ═══════════════════════════ Outils ═══════════════════════════════════════

/** Crée le dossier de stockage et le protège si nécessaire. */
function preparerDossier(): void {
    if (!is_dir(UPLOAD_DIR)) {
        if (!@mkdir(UPLOAD_DIR, 0755, true) && !is_dir(UPLOAD_DIR)) {
            respond(['success' => false, 'message' => 'Dossier de stockage inaccessible.'], 500);
        }
    }

    if (!is_writable(UPLOAD_DIR)) {
        respond(['success' => false, 'message' => 'Dossier de stockage non inscriptible (chmod 755 requis).'], 500);
    }

    // Interdit l'exécution de scripts dans le dossier des fichiers reçus.
    $htaccess = UPLOAD_DIR . '/.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents($htaccess, "php_flag engine off\nOptions -Indexes -ExecCGI\nAddType text/plain .php .phtml .php3 .php7 .phps\n");
    }
}

/** Catégorie déduite de l'extension, ou null si l'extension est refusée. */
function categoriePour(string $extension): ?string {
    global $ALLOWED_EXT;
    foreach ($ALLOWED_EXT as $categorie => $liste) {
        if (in_array($extension, $liste, true)) return $categorie;
    }
    return null;
}

/** Message lisible pour un code d'erreur PHP d'upload. */
function messageErreurUpload(int $code): string {
    return match ($code) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Fichier trop volumineux.',
        UPLOAD_ERR_PARTIAL   => 'Envoi interrompu, fichier incomplet.',
        UPLOAD_ERR_NO_FILE   => 'Aucun fichier reçu.',
        UPLOAD_ERR_NO_TMP_DIR=> 'Dossier temporaire manquant sur le serveur.',
        UPLOAD_ERR_CANT_WRITE=> 'Écriture impossible sur le disque du serveur.',
        UPLOAD_ERR_EXTENSION => 'Envoi bloqué par une extension PHP.',
        default              => 'Erreur inconnue lors de l\'envoi.',
    };
}

/**
 * Traite un fichier issu de $_FILES et l'enregistre.
 *
 * @return array{ok: bool, data?: array, message?: string}
 */
function enregistrerFichier(array $file, int $userId, string $reference = ''): array {
    global $ALLOWED_MIME;

    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'message' => messageErreurUpload((int)$file['error'])];
    }

    if (!is_uploaded_file($file['tmp_name'])) {
        return ['ok' => false, 'message' => 'Fichier invalide.'];
    }

    $taille = (int)$file['size'];
    if ($taille <= 0) {
        return ['ok' => false, 'message' => 'Fichier vide.'];
    }
    if ($taille > MAX_UPLOAD_SIZE) {
        return [
            'ok'      => false,
            'message' => 'Fichier trop volumineux (' . round($taille / 1048576, 2)
                . ' Mo). Maximum : ' . round(MAX_UPLOAD_SIZE / 1048576) . ' Mo.',
        ];
    }

    $nomOriginal = (string)($file['name'] ?? 'fichier');
    $extension   = strtolower(pathinfo($nomOriginal, PATHINFO_EXTENSION));

    $categorie = categoriePour($extension);
    if ($categorie === null) {
        global $ALLOWED_EXT;
        return [
            'ok'      => false,
            'message' => 'Extension « ' . $extension . ' » non autorisée.',
            'permis'  => array_merge(...array_values($ALLOWED_EXT)),
        ];
    }

    // Type MIME réel, lu dans le contenu du fichier — pas celui annoncé
    // par le navigateur, qui est falsifiable.
    $mime = 'application/octet-stream';
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = (string)$finfo->file($file['tmp_name']);
    }

    if (!in_array($mime, $ALLOWED_MIME, true)) {
        return ['ok' => false, 'message' => 'Type de fichier refusé (' . $mime . ').'];
    }

    // Nom de stockage aléatoire : aucun nom fourni par l'utilisateur
    // n'atteint le système de fichiers.
    $nomStocke = date('Ymd') . '_' . bin2hex(random_bytes(12)) . '.' . $extension;
    $chemin    = UPLOAD_DIR . '/' . $nomStocke;

    if (!move_uploaded_file($file['tmp_name'], $chemin)) {
        return ['ok' => false, 'message' => 'Enregistrement du fichier impossible.'];
    }

    @chmod($chemin, 0644);

    $uuid = uuid4();
    $url  = UPLOAD_URL . '/' . $nomStocke;

    $stmt = db()->prepare("
        INSERT INTO cargo_fichiers
            (uuid, user_id, nom_original, nom_stocke, categorie, extension, mime, taille, url, reference)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $uuid,
        $userId ?: null,
        cutText($nomOriginal, 255),
        $nomStocke,
        $categorie,
        $extension,
        $mime,
        $taille,
        $url,
        $reference !== '' ? cutText($reference, 120) : null,
    ]);

    return ['ok' => true, 'data' => fichierPublic(getFichier($uuid) ?? [])];
}

/** Lit une ligne de cargo_fichiers par son uuid. */
function getFichier(string $uuid): ?array {
    $stmt = db()->prepare("SELECT * FROM cargo_fichiers WHERE uuid = ? LIMIT 1");
    $stmt->execute([$uuid]);
    return $stmt->fetch() ?: null;
}

/** Représentation renvoyée au client. */
function fichierPublic(array $f): array {
    if (!$f) return [];
    return [
        'uuid'         => $f['uuid'],
        'nom'          => $f['nom_original'],
        'categorie'    => $f['categorie'],
        'extension'    => $f['extension'],
        'mime'         => $f['mime'],
        'taille'       => (int)$f['taille'],
        'taille_lisible' => tailleLisible((int)$f['taille']),
        'url'          => $f['url'],
        'reference'    => $f['reference'],
        'user_id'      => $f['user_id'] !== null ? (int)$f['user_id'] : null,
        'created_at'   => $f['created_at'],
    ];
}

function tailleLisible(int $octets): string {
    if ($octets >= 1048576) return round($octets / 1048576, 2) . ' Mo';
    if ($octets >= 1024)    return round($octets / 1024, 1) . ' Ko';
    return $octets . ' o';
}

// ═══════════════════════════ Actions ══════════════════════════════════════

/** Un seul fichier, champ « fichier » (ou « file »). */
function televerser(): void {
    $user = requireAuth();
    preparerDossier();

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        respond(['success' => false, 'message' => 'Méthode POST requise.'], 405);
    }

    $file = $_FILES['fichier'] ?? $_FILES['file'] ?? null;
    if (!$file) {
        respond([
            'success' => false,
            'message' => 'Aucun fichier reçu. Utilisez un envoi multipart/form-data avec le champ « fichier ».',
        ], 422);
    }

    $resultat = enregistrerFichier($file, (int)$user['id'], clean(param('reference', '')));

    if (!$resultat['ok']) {
        $erreur = ['success' => false, 'message' => $resultat['message']];
        if (!empty($resultat['permis'])) $erreur['permis'] = $resultat['permis'];
        respond($erreur, 422);
    }

    respond([
        'success' => true,
        'message' => 'Fichier téléversé.',
        'data'    => $resultat['data'],
    ], 201);
}

/** Plusieurs fichiers, champ « fichiers[] ». */
function televerserMultiple(): void {
    $user = requireAuth();
    preparerDossier();

    $lot = $_FILES['fichiers'] ?? $_FILES['files'] ?? null;
    if (!$lot || !is_array($lot['name'])) {
        respond(['success' => false, 'message' => 'Aucun fichier reçu (champ « fichiers[] » attendu).'], 422);
    }

    $reference = clean(param('reference', ''));
    $reussis   = [];
    $echecs    = [];

    foreach ($lot['name'] as $i => $nom) {
        $file = [
            'name'     => $lot['name'][$i],
            'type'     => $lot['type'][$i] ?? '',
            'tmp_name' => $lot['tmp_name'][$i],
            'error'    => $lot['error'][$i],
            'size'     => $lot['size'][$i],
        ];

        $resultat = enregistrerFichier($file, (int)$user['id'], $reference);

        if ($resultat['ok']) $reussis[] = $resultat['data'];
        else $echecs[] = ['nom' => $nom, 'motif' => $resultat['message']];
    }

    respond([
        'success' => count($reussis) > 0,
        'message' => count($reussis) . ' fichier(s) téléversé(s)'
            . (count($echecs) ? ', ' . count($echecs) . ' refusé(s)' : '') . '.',
        'data'    => $reussis,
        'echecs'  => $echecs,
    ], count($reussis) > 0 ? 201 : 422);
}

/** Téléverse une image et la rattache au profil de l'utilisateur. */
function avatar(): void {
    $user = requireAuth();
    preparerDossier();

    $file = $_FILES['fichier'] ?? $_FILES['avatar'] ?? $_FILES['file'] ?? null;
    if (!$file) {
        respond(['success' => false, 'message' => 'Aucune image reçue.'], 422);
    }

    $extension = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (categoriePour($extension) !== 'image') {
        respond(['success' => false, 'message' => 'L\'avatar doit être une image (jpg, png, gif, webp, heic).'], 422);
    }

    $resultat = enregistrerFichier($file, (int)$user['id'], 'avatar');
    if (!$resultat['ok']) {
        respond(['success' => false, 'message' => $resultat['message']], 422);
    }

    db()->prepare("UPDATE cargo_users SET avatar = ? WHERE id = ?")
        ->execute([$resultat['data']['url'], (int)$user['id']]);

    respond([
        'success' => true,
        'message' => 'Avatar mis à jour.',
        'data'    => $resultat['data'],
        'user'    => userPublic(getUser((int)$user['id'])),
    ]);
}

/** Liste paginée. Un client ne voit que ses propres fichiers. */
function lister(): void {
    $user = requireAuth();

    $where  = ['1 = 1'];
    $params = [];

    if (!in_array($user['role'], ['admin', 'agent'], true)) {
        $where[]  = 'user_id = ?';
        $params[] = (int)$user['id'];
    } elseif (!empty($_GET['user_id'])) {
        $where[]  = 'user_id = ?';
        $params[] = (int)$_GET['user_id'];
    }

    $categorie = clean($_GET['categorie'] ?? '');
    if ($categorie !== '') { $where[] = 'categorie = ?'; $params[] = $categorie; }

    $reference = clean($_GET['reference'] ?? '');
    if ($reference !== '') { $where[] = 'reference = ?'; $params[] = $reference; }

    $sql    = implode(' AND ', $where);
    $page   = max(1, (int)($_GET['page'] ?? 1));
    $taille = min(100, max(1, (int)($_GET['per_page'] ?? 20)));
    $offset = ($page - 1) * $taille;

    $stmt = db()->prepare("SELECT COUNT(*) FROM cargo_fichiers WHERE {$sql}");
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();

    $stmt = db()->prepare("
        SELECT * FROM cargo_fichiers
        WHERE {$sql}
        ORDER BY created_at DESC
        LIMIT {$taille} OFFSET {$offset}
    ");
    $stmt->execute($params);

    respond([
        'success'    => true,
        'data'       => array_map('fichierPublic', $stmt->fetchAll()),
        'pagination' => [
            'total'    => $total,
            'page'     => $page,
            'per_page' => $taille,
        ],
    ]);
}

/** Métadonnées d'un fichier. */
function detail(): void {
    $user = requireAuth();

    $f = getFichier(clean($_GET['uuid'] ?? ''));
    if (!$f) respond(['success' => false, 'message' => 'Fichier introuvable.'], 404);

    if (!peutAcceder($user, $f)) {
        respond(['success' => false, 'message' => 'Accès refusé à ce fichier.'], 403);
    }

    respond(['success' => true, 'data' => fichierPublic($f)]);
}

/**
 * Renvoie le contenu binaire du fichier.
 * Utile quand le dossier uploads/ n'est pas exposé publiquement :
 * le téléchargement passe alors par l'API, avec contrôle du jeton.
 */
function telecharger(): void {
    $user = requireAuth();

    $f = getFichier(clean($_GET['uuid'] ?? ''));
    if (!$f) respond(['success' => false, 'message' => 'Fichier introuvable.'], 404);

    if (!peutAcceder($user, $f)) {
        respond(['success' => false, 'message' => 'Accès refusé à ce fichier.'], 403);
    }

    $chemin = UPLOAD_DIR . '/' . $f['nom_stocke'];
    if (!is_file($chemin)) {
        respond(['success' => false, 'message' => 'Fichier absent du disque.'], 410);
    }

    // On sort du mode JSON : ici on renvoie le fichier lui-même.
    header_remove('Content-Type');
    header('Content-Type: ' . ($f['mime'] ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($chemin));
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $f['nom_original']) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=0, must-revalidate');

    readfile($chemin);
    exit;
}

/** Propriétaire, admin ou agent. */
function peutAcceder(array $user, array $fichier): bool {
    if (in_array($user['role'], ['admin', 'agent'], true)) return true;
    return (int)$fichier['user_id'] === (int)$user['id'];
}

/** Suppression : ligne en base + fichier sur le disque. */
function supprimer(): void {
    $user = requireAuth();

    $uuid = clean(param('uuid', ''));
    if ($uuid === '') respond(['success' => false, 'message' => 'UUID du fichier requis.'], 422);

    $f = getFichier($uuid);
    if (!$f) respond(['success' => false, 'message' => 'Fichier introuvable.'], 404);

    // Un agent peut consulter mais pas supprimer le fichier d'autrui.
    $proprietaire = (int)$f['user_id'] === (int)$user['id'];
    if (!$proprietaire && $user['role'] !== 'admin') {
        respond(['success' => false, 'message' => 'Seul le propriétaire ou un administrateur peut supprimer ce fichier.'], 403);
    }

    $chemin = UPLOAD_DIR . '/' . $f['nom_stocke'];
    if (is_file($chemin)) @unlink($chemin);

    db()->prepare("DELETE FROM cargo_fichiers WHERE uuid = ?")->execute([$uuid]);

    // Si c'était l'avatar du compte, on nettoie la référence.
    db()->prepare("UPDATE cargo_users SET avatar = NULL WHERE avatar = ?")->execute([$f['url']]);

    respond(['success' => true, 'message' => 'Fichier supprimé.']);
}

// ═══════════════════════════ Routage ══════════════════════════════════════
try {
    ensureSchema();

    $action = clean($_GET['action'] ?? 'upload');

    if ($action === 'upload')   televerser();
    if ($action === 'multiple') televerserMultiple();
    if ($action === 'avatar')   avatar();
    if ($action === 'list')     lister();
    if ($action === 'get')      detail();
    if ($action === 'download') telecharger();
    if ($action === 'delete')   supprimer();

    respond([
        'success' => false,
        'message' => 'Action inconnue : ' . $action,
        'actions' => ['upload', 'multiple', 'avatar', 'list', 'get', 'download', 'delete'],
    ], 404);
} catch (Throwable $e) {
    respond(['success' => false, 'message' => 'Erreur serveur.', 'detail' => $e->getMessage()], 500);
}
