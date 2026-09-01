<?php
/**
 * CONFIGURATION GÉNÉRALE — API MOBILE CARGO STAR
 *
 * Fichier chargé en premier par toutes les API du dossier /api.
 * Il regroupe : les constantes, les en-têtes HTTP, et les petites
 * fonctions utilitaires partagées (respond, inputJson, param, clean...).
 *
 *   require_once __DIR__ . '/../config/config.php';
 *
 * Toutes les valeurs sensibles peuvent être surchargées par des variables
 * d'environnement (getenv), ce qui évite de les écrire en clair ici.
 *
 * ── Ce qui a changé en passant dans api_mobile ──────────────────────────
 *
 * Le code des points d'entrée est celui de l'ancienne API, repris tel quel.
 * Seuls quatre réglages ont bougé, et chacun pour une raison précise :
 *
 *   1. les identifiants MySQL, qui étaient encore ceux d'exemple ;
 *   2. le secret des jetons, désormais partagé avec l'API du Dashboard Web ;
 *   3. l'URL publique des fichiers, qui doit suivre le dossier ;
 *   4. la durée de vie des jetons, alignée sur celle du Dashboard.
 *
 * Le reste — respond(), param(), bearerToken(), uuid4() — est identique.
 */

ini_set('display_errors', 0);
error_reporting(E_ALL);
date_default_timezone_set('Africa/Abidjan');

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// ═══════════════════════════ Version de PHP ═══════════════════════════════
// Le code utilise `never`, `match` et `str_contains` : sous PHP 8.1 les
// fichiers ne se compilent même pas, et l'hébergeur renvoie une page HTML
// vide impossible à diagnostiquer depuis l'application. On préfère un
// message clair.
if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'PHP ' . PHP_VERSION . ' est trop ancien : l\'API demande PHP 8.1 ou plus. '
            . 'Changez la version de PHP dans le panneau d\'hébergement.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Lit une variable d'environnement.
 * Attention : on distingue « absente » (getenv renvoie false) de « vide »,
 * sinon un mot de passe volontairement vide retomberait sur la valeur
 * par défaut sans prévenir.
 */
function env(string $cle, mixed $defaut = null): mixed {
    $valeur = getenv($cle);
    return $valeur === false ? $defaut : $valeur;
}

// ═══════════════════════════ Base de données ══════════════════════════════
//
// Ces valeurs étaient encore celles d'exemple (« capbvkkqah_cargo » et
// « change_me ») : c'est ce qui faisait échouer toute connexion, et donc
// ce que l'application affichait comme un serveur injoignable.
//
// Attention à la graphie : la BASE prend un souligné
// (capbvkkqah_cargo_star), l'UTILISATEUR un trait d'union
// (capbvkkqah_cargo-star). Les deux ne se déduisent pas l'un de l'autre.
//
// Le mot de passe est en GUILLEMETS SIMPLES, et ce n'est pas un détail : en
// guillemets doubles, PHP lirait « $2026 » comme une variable et
// n'enverrait que « Cargo » au serveur MySQL.
define('DB_HOST', env('CARGO_DB_HOST', 'localhost'));
define('DB_PORT', (int)env('CARGO_DB_PORT', 3306));
define('DB_NAME', env('CARGO_DB_NAME', 'capbvkkqah_cargo_star'));
define('DB_USER', env('CARGO_DB_USER', 'capbvkkqah_cargo-star'));
define('DB_PASS', env('CARGO_DB_PASS', 'Cargo$2026'));

// ═══════════════════════════ Jetons ═══════════════════════════════════════
//
// MÊME SECRET que l'API du Dashboard Web (api_web/config/env.php). Les deux
// API authentifient les mêmes comptes, dans la même table : partager le
// secret permet à un agent connecté sur le téléphone de rester reconnu par
// le Dashboard, et réciproquement. Changer ce secret déconnecte tout le
// monde, des deux côtés à la fois.
//   php -r 'echo bin2hex(random_bytes(32));'
define('APP_SECRET',  env('CARGO_SECRET', '4e684b1d628914034f2202fd8bc10818b9d45ccf29b95619b132b0f87d89d22c'));
define('TOKEN_TTL',   (int)env('CARGO_TOKEN_TTL', 86400));      // 24 h
define('REFRESH_TTL', (int)env('CARGO_REFRESH_TTL', 2592000));  // 30 j

// ═══════════════════════════ Fichiers ═════════════════════════════════════
define('UPLOAD_DIR', rtrim(env('CARGO_UPLOAD_DIR', dirname(__DIR__) . '/uploads'), '/'));
define('MAX_UPLOAD_SIZE', (int)env('CARGO_MAX_UPLOAD', 10 * 1024 * 1024)); // 10 Mo

/**
 * URL publique du dossier uploads.
 *
 * Elle était déduite du domaine seul — `https://domaine/uploads` — ce qui
 * était juste tant que l'API vivait à la racine. Depuis qu'elle est dans
 * `api-cargo/api_mobile/`, les fichiers sont servis depuis
 * `…/api-cargo/api_mobile/uploads` : une URL construite sur le domaine
 * renverrait un 404 pour chaque photo téléversée.
 *
 * On la déduit donc du chemin du script appelant : `/api-cargo/api_mobile/api/
 * upload.php` → `/api-cargo/api_mobile/uploads`. Aucun chemin n'est écrit en
 * dur, l'API fonctionne quel que soit l'endroit où le dossier est déposé.
 */
function uploadBaseUrl(): string {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';

    // Racine de l'API sur le disque : `config/` est toujours son enfant
    // direct, donc son parent est toujours `api_mobile/`.
    $racineDisque = str_replace('\\', '/', dirname(__DIR__));

    // Chemin du script en cours, côté disque et côté URL. La différence
    // entre les deux donne l'adresse web de la racine — quelle que soit la
    // profondeur du script appelant (`index.php` ou `api/upload.php`) et
    // quel que soit l'endroit où le dossier a été déposé.
    $scriptDisque = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $scriptUrl    = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));

    $racineUrl = '';
    if ($scriptDisque !== '' && str_starts_with($scriptDisque, $racineDisque)) {
        // ex. `/api/upload.php`
        $relatif = substr($scriptDisque, strlen($racineDisque));
        if (str_ends_with($scriptUrl, $relatif)) {
            $racineUrl = substr($scriptUrl, 0, strlen($scriptUrl) - strlen($relatif));
        }
    }

    // Repli : le dossier du script, faute de mieux.
    if ($racineUrl === '') {
        $racineUrl = rtrim(dirname($scriptUrl !== '' ? $scriptUrl : '/index.php'), '/');
    }

    return $scheme . '://' . $host . rtrim($racineUrl, '/') . '/uploads';
}

define('UPLOAD_URL', rtrim(env('CARGO_UPLOAD_URL') ?: uploadBaseUrl(), '/'));

// Extensions autorisées, par catégorie
$ALLOWED_EXT = [
    'image'    => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic'],
    'document' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt'],
    'archive'  => ['zip', 'rar'],
];

// Sécurité : types MIME réellement acceptés (vérifiés sur le contenu du
// fichier, pas sur ce que déclare le navigateur).
$ALLOWED_MIME = [
    'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/heic',
    'application/pdf',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-excel',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'text/plain', 'text/csv',
    'application/zip', 'application/x-rar-compressed', 'application/vnd.rar',
];

// ═══════════════════════════ Utilitaires ══════════════════════════════════

/** Renvoie une réponse JSON et arrête le script. */
function respond(array $payload, int $status = 200): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Corps JSON de la requête, sous forme de tableau. */
function inputJson(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);
    return is_array($data) ? $data : [];
}

/** Lit un paramètre dans le corps JSON, puis dans POST, puis dans GET. */
function param(string $key, $default = null) {
    static $body = null;
    if ($body === null) $body = inputJson();
    if (array_key_exists($key, $body)) return $body[$key];
    if (isset($_POST[$key])) return $_POST[$key];
    if (isset($_GET[$key]))  return $_GET[$key];
    return $default;
}

/** Nettoie une valeur : chaîne, sans espaces autour. */
function clean(mixed $value): string {
    return trim((string)$value);
}

/** Normalise un e-mail. */
function cleanEmail(mixed $value): string {
    return strtolower(trim((string)$value));
}

/** Normalise un téléphone : conserve le + initial et les chiffres. */
function cleanPhone(mixed $value): string {
    $v = trim((string)$value);
    $plus = str_starts_with($v, '+') ? '+' : '';
    return $plus . preg_replace('/\D/', '', $v);
}

/** Récupère le jeton du header « Authorization: Bearer xxx ». */
function bearerToken(): string {
    $header = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if (!$header && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower($k) === 'authorization') $header = $v;
        }
    }

    return preg_match('/Bearer\s+(.+)/i', (string)$header, $m) ? trim($m[1]) : '';
}

/**
 * Passe un texte en majuscules, accents compris.
 * `mb_strtoupper` n'est pas garanti sur tous les hébergements mutualisés :
 * sans ce garde-fou, son absence provoque une erreur fatale et une page
 * blanche au lieu d'une réponse JSON.
 */
function upperText(string $value): string {
    return function_exists('mb_strtoupper') ? mb_strtoupper($value, 'UTF-8') : strtoupper($value);
}

/** Tronque un texte sans couper un caractère accentué en deux. */
function cutText(string $value, int $length): string {
    return function_exists('mb_substr') ? mb_substr($value, 0, $length) : substr($value, 0, $length);
}

/** Génère un UUID v4. */
function uuid4(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/** Adresse IP du client. */
function clientIp(): string {
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $k) {
        if (!empty($_SERVER[$k])) {
            $ip = trim(explode(',', (string)$_SERVER[$k])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
    }
    return '0.0.0.0';
}
