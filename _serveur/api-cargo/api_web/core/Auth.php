<?php
/**
 * AUTHENTIFICATION — API DASHBOARD WEB
 *
 * Jeton signé HMAC-SHA256, sans dépendance externe.
 *
 * Format, avant encodage base64url :
 *     id : type : token_version : expiration : signature
 *
 *   • type            « access » ou « refresh »
 *   • token_version   copie de la colonne du même nom au moment de l'émission.
 *                     L'incrémenter invalide instantanément TOUS les jetons
 *                     déjà distribués : déconnexion, changement de mot de
 *                     passe, changement de rôle, compte suspendu.
 *   • signature       comparée avec hash_equals, en temps constant.
 *
 * Un jeton n'est donc pas stocké en base : il se vérifie tout seul. Le format
 * et le secret sont ceux du backend central, pour qu'une session ouverte d'un
 * côté reste valable de l'autre.
 */

declare(strict_types=1);

namespace Core;

use Config\Database;
use Domain\Roles;

final class Auth
{
    private static array $config = [];
    private static ?array $user = null;
    private static bool $resolved = false;

    public static function configure(array $config): void
    {
        self::$config = $config;
    }

    /* ═════════════════════════ Fabrication ═════════════════════════════ */

    public static function makeToken(array $user, string $type = 'access'): string
    {
        $ttl     = $type === 'refresh' ? self::$config['refresh_ttl'] : self::$config['access_ttl'];
        $expire  = time() + (int) $ttl;
        $payload = implode(':', [
            (int) $user['id'],
            $type,
            (int) ($user['token_version'] ?? 0),
            $expire,
        ]);

        return self::b64url($payload . ':' . hash_hmac('sha256', $payload, (string) self::$config['secret']));
    }

    /** Couple access + refresh, prêt à être renvoyé au Dashboard. */
    public static function tokenPair(array $user): array
    {
        return [
            'access_token'  => self::makeToken($user, 'access'),
            'refresh_token' => self::makeToken($user, 'refresh'),
            'token_type'    => 'Bearer',
            'expires_in'    => (int) self::$config['access_ttl'],
            'expire_le'     => date('c', time() + (int) self::$config['access_ttl']),
        ];
    }

    /* ═════════════════════════ Vérification ════════════════════════════ */

    /** @return array{id:int,type:string,tv:int,expire:int}|null */
    public static function readToken(string $token, string $expected = 'access'): ?array
    {
        if ($token === '') {
            return null;
        }

        $raw = self::b64urlDecode($token);
        if ($raw === '') {
            return null;
        }

        $parts = explode(':', $raw);
        if (count($parts) !== 5) {
            return null;
        }

        [$id, $type, $tv, $expire, $signature] = $parts;

        $payload = implode(':', [$id, $type, $tv, $expire]);
        if (!hash_equals(hash_hmac('sha256', $payload, (string) self::$config['secret']), $signature)) {
            return null;
        }
        if ($type !== $expected || (int) $expire < time()) {
            return null;
        }

        return ['id' => (int) $id, 'type' => $type, 'tv' => (int) $tv, 'expire' => (int) $expire];
    }

    /**
     * Utilisateur correspondant au jeton de la requête, ou null.
     * Vérifie aussi que le compte est actif et que le jeton n'a pas été
     * révoqué depuis son émission.
     */
    public static function user(): ?array
    {
        if (self::$resolved) {
            return self::$user;
        }
        self::$resolved = true;

        $data = self::readToken(Request::bearer());
        if ($data === null) {
            return null;
        }

        $table = Database::usersTable();
        $stmt  = Database::pdo()->prepare("SELECT * FROM {$table} WHERE id = ? LIMIT 1");
        $stmt->execute([$data['id']]);
        $user = $stmt->fetch() ?: null;

        if ($user === null) {
            return null;
        }
        if ((int) $user['token_version'] !== $data['tv']) {
            return null; // jeton révoqué
        }
        if ((int) ($user['actif'] ?? 0) !== 1 || ($user['statut'] ?? '') !== 'actif') {
            return null;
        }

        return self::$user = $user;
    }

    /** Exige une session ouverte, sinon 401. */
    public static function require(): array
    {
        $user = self::user();
        if ($user === null) {
            Response::unauthorized();
        }

        return $user;
    }

    /** Exige une session ouverte détenant cette permission, sinon 401 ou 403. */
    public static function requirePermission(string $permission): array
    {
        $user = self::require();

        if (!Roles::can($user, $permission)) {
            Response::forbidden();
        }

        return $user;
    }

    /** Révoque tous les jetons d'un compte. */
    public static function revoke(int $userId): void
    {
        $table = Database::usersTable();
        Database::pdo()
            ->prepare("UPDATE {$table} SET token_version = token_version + 1 WHERE id = ?")
            ->execute([$userId]);
    }

    /* ═════════════════════════ Encodage ════════════════════════════════ */

    private static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $data): string
    {
        return (string) base64_decode(strtr($data, '-_', '+/'), true);
    }
}
