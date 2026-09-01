<?php
/**
 * GÉNÉRATION ET VÉRIFICATION DES JETONS — API CARGO STAR
 *
 * Jeton signé HMAC-SHA256, sans dépendance externe.
 *
 * Format (avant encodage base64url) :
 *     id:type:token_version:expiration:signature
 *
 *   • type            « access » ou « refresh »
 *   • token_version   copie de cargo_users.token_version au moment de l'émission.
 *                     Incrémenter la colonne invalide instantanément TOUS les
 *                     jetons déjà distribués (déconnexion globale, changement
 *                     de mot de passe, compte suspendu).
 *   • signature       hash_hmac sur les 4 champs précédents, comparée avec
 *                     hash_equals (temps constant).
 *
 * Un jeton n'est donc pas stockable en base : il se vérifie tout seul.
 */

require_once __DIR__ . '/database.php';

/** Encodage base64 compatible URL (pas de +, /, =). */
function b64url(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function b64urlDecode(string $data): string {
    return (string)base64_decode(strtr($data, '-_', '+/'), true);
}

/**
 * Fabrique un jeton pour un utilisateur.
 *
 * @param string $type « access » ou « refresh »
 */
function makeToken(array $user, string $type = 'access'): string {
    $ttl     = $type === 'refresh' ? REFRESH_TTL : TOKEN_TTL;
    $expire  = time() + $ttl;
    $payload = implode(':', [
        (int)$user['id'],
        $type,
        (int)($user['token_version'] ?? 0),
        $expire,
    ]);

    return b64url($payload . ':' . hash_hmac('sha256', $payload, APP_SECRET));
}

/**
 * Génère le couple access + refresh, prêt à être renvoyé au client.
 */
function makeTokenPair(array $user): array {
    return [
        'access_token'  => makeToken($user, 'access'),
        'refresh_token' => makeToken($user, 'refresh'),
        'token_type'    => 'Bearer',
        'expires_in'    => TOKEN_TTL,
        'expire_le'     => date('c', time() + TOKEN_TTL),
    ];
}

/**
 * Décode et vérifie un jeton.
 *
 * @return array|null  ['id','type','tv','expire'] ou null si invalide
 */
function readToken(string $token, string $attendu = 'access'): ?array {
    if ($token === '') return null;

    $raw = b64urlDecode($token);
    if ($raw === '') return null;

    $parts = explode(':', $raw);
    if (count($parts) !== 5) return null;

    [$id, $type, $tv, $expire, $sig] = $parts;

    $payload = implode(':', [$id, $type, $tv, $expire]);
    if (!hash_equals(hash_hmac('sha256', $payload, APP_SECRET), $sig)) return null;

    if ($type !== $attendu) return null;
    if ((int)$expire < time())  return null;

    return [
        'id'     => (int)$id,
        'type'   => $type,
        'tv'     => (int)$tv,
        'expire' => (int)$expire,
    ];
}

/**
 * Utilisateur correspondant au jeton Bearer de la requête, ou null.
 * Vérifie aussi que le compte est actif et que le jeton n'a pas été révoqué.
 */
function currentUser(string $attendu = 'access'): ?array {
    $data = readToken(bearerToken(), $attendu);
    if (!$data) return null;

    $user = getUser($data['id']);
    if (!$user) return null;

    // Jeton révoqué (déconnexion, changement de mot de passe, suspension)
    if ((int)$user['token_version'] !== $data['tv']) return null;

    if ((int)$user['actif'] !== 1 || $user['statut'] !== 'actif') return null;

    return $user;
}

/**
 * Exige un utilisateur connecté, sinon renvoie 401.
 * Si $roles est fourni, exige aussi l'un de ces rôles, sinon 403.
 */
function requireAuth(array $roles = []): array {
    $user = currentUser();

    if (!$user) {
        respond([
            'success' => false,
            'code'    => 'non_authentifie',
            'message' => 'Session invalide ou expirée. Reconnectez-vous.',
        ], 401);
    }

    if ($roles && !in_array($user['role'], $roles, true)) {
        respond([
            'success' => false,
            'code'    => 'non_autorise',
            'message' => 'Accès refusé : rôle ' . implode(' ou ', $roles) . ' requis.',
        ], 403);
    }

    return $user;
}

/**
 * Révoque tous les jetons d'un utilisateur en incrémentant token_version.
 */
function revokeTokens(int $userId): void {
    db()->prepare("UPDATE cargo_users SET token_version = token_version + 1 WHERE id = ?")
        ->execute([$userId]);
}
