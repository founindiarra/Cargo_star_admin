<?php
/**
 * CONFIGURATION — API DASHBOARD WEB
 *
 * Le seul fichier à modifier lors d'un déploiement. Tout le reste de
 * `api_web/` s'y réfère et n'a pas besoin d'être touché.
 *
 * Les valeurs peuvent aussi venir de l'environnement (`getenv`) : pratique
 * pour ne pas écrire un mot de passe en clair sur un serveur partagé.
 */

declare(strict_types=1);

/**
 * Lit une variable d'environnement.
 * On distingue « absente » (getenv renvoie false) de « vide », sinon un mot
 * de passe volontairement vide retomberait sur la valeur par défaut sans
 * prévenir.
 */
function env_web(string $cle, mixed $defaut = null): mixed
{
    $valeur = getenv($cle);
    return $valeur === false ? $defaut : $valeur;
}

return [
    /* ── Base de données ──────────────────────────────────────────────
     *
     * Attention à la graphie : la BASE prend un souligné
     * (capbvkkqah_cargo_star) mais l'UTILISATEUR un trait d'union
     * (capbvkkqah_cargo-star). Les deux ne se déduisent pas l'un de
     * l'autre — c'est la première chose à revérifier devant un SQLSTATE 1045.
     *
     * Le mot de passe est en GUILLEMETS SIMPLES, et ce n'est pas un détail :
     * en guillemets doubles, PHP lirait « $2026 » comme une variable et
     * n'enverrait que « Cargo » au serveur MySQL.
     */
    'db' => [
        'host'     => env_web('CARGO_DB_HOST', 'localhost'),
        'port'     => (int) env_web('CARGO_DB_PORT', 3306),
        'name'     => env_web('CARGO_DB_NAME', 'capbvkkqah_cargo_star'),
        'user'     => env_web('CARGO_DB_USER', 'capbvkkqah_cargo-star'),
        'password' => env_web('CARGO_DB_PASS', 'Cargo$2026'),
        'charset'  => 'utf8mb4',
    ],

    /* ── Table des utilisateurs ───────────────────────────────────────
     *
     * `cargo_users` est la table du backend central : c'est elle qui porte
     * déjà les comptes du personnel, et c'est contre elle que l'application
     * mobile authentifie ses agents. Le Dashboard Web s'y branche plutôt que
     * de tenir une seconde liste — sans quoi un agent aurait deux comptes et
     * deux mots de passe, et personne ne saurait lequel fait foi.
     *
     * Pour isoler complètement le Dashboard, il suffit de changer ce nom :
     * la migration crée la table si elle n'existe pas.
     */
    'table_users' => env_web('CARGO_WEB_TABLE_USERS', 'cargo_users'),

    /* ── Jetons ───────────────────────────────────────────────────────
     *
     * Même secret que le backend central : une session ouverte d'un côté
     * reste valable de l'autre. Changer ce secret déconnecte tout le monde.
     *   php -r 'echo bin2hex(random_bytes(32));'
     */
    'auth' => [
        'secret'      => env_web('CARGO_SECRET', '4e684b1d628914034f2202fd8bc10818b9d45ccf29b95619b132b0f87d89d22c'),
        'access_ttl'  => (int) env_web('CARGO_TOKEN_TTL', 86400),     // 24 h
        'refresh_ttl' => (int) env_web('CARGO_REFRESH_TTL', 2592000), // 30 j
        // Verrouillage après cinq échecs consécutifs
        'max_attempts'   => 5,
        'lockout_seconds' => 900,
    ],

    /* ── CORS ─────────────────────────────────────────────────────────
     *
     * `*` accepte tout : suffisant tant que l'API ne pose pas de cookie et
     * n'accepte que des jetons portés par un en-tête. Pour restreindre,
     * remplacer par la liste des origines du Dashboard.
     */
    'cors' => [
        'origins' => ['*'],
        // `X-Cargo-Source` dit à l'API si la requête vient du Dashboard Web
        // ou de l'application Mobile — c'est ce qui alimente la colonne
        // `source` du journal. Sans lui dans cette liste, le navigateur
        // refuse la requête AVANT de l'envoyer, et l'écran ne voit qu'un
        // « serveur injoignable » sans cause visible.
        'headers' => 'Content-Type, Authorization, X-Requested-With, Accept, X-Cargo-Source',
        'methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
    ],

    /* ── Photos des colis ─────────────────────────────────────────────
     *
     * Les images sont déposées sur le disque du serveur et le colis ne
     * garde que leur ADRESSE. Elles étaient auparavant encodées en `data:`
     * URL dans la fiche : base64 gonfle un fichier d'un tiers, trois photos
     * de 2 Mo faisaient 8 Mo de texte dans la ligne du colis, et cette
     * ligne est relue à CHAQUE affichage de la liste — y compris quand
     * personne ne regarde les photos.
     *
     * `dir` est un chemin sur le disque, `url` l'adresse publique du même
     * dossier. Les deux doivent désigner le même endroit : sinon
     * l'enregistrement réussit et l'image ne s'affiche jamais.
     *
     * Par défaut, `uploads/` à côté de l'API. Sur un hébergement où ce
     * dossier n'est pas servi par le web, renseigner CARGO_UPLOAD_DIR et
     * CARGO_UPLOAD_URL.
     */
    'uploads' => [
        'dir'      => rtrim((string) env_web('CARGO_UPLOAD_DIR', dirname(__DIR__, 2) . '/uploads'), '/\\'),
        'url'      => rtrim((string) env_web('CARGO_UPLOAD_URL', ''), '/'),
        'max_size' => (int) env_web('CARGO_MAX_UPLOAD', 8 * 1024 * 1024),
        'max_files' => (int) env_web('CARGO_MAX_FILES', 6),
    ],

    'timezone' => 'Africa/Abidjan',

    /**
     * En développement, les erreurs serveur renvoient leur message d'origine.
     * En production on ne renvoie qu'un message générique : le détail d'une
     * requête SQL en dit trop long à qui n'a rien à y faire.
     */
    'debug' => filter_var(env_web('CARGO_WEB_DEBUG', '0'), FILTER_VALIDATE_BOOL),
];
