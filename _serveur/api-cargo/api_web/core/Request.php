<?php
/**
 * REQUÊTE ENTRANTE — API DASHBOARD WEB
 *
 * Lit une fois le corps de la requête et le tient à disposition. Les
 * paramètres sont cherchés dans le corps JSON, puis dans POST, puis dans la
 * chaîne de requête : le Dashboard envoie du JSON, mais un test au curl ou
 * un formulaire brut restent utilisables sans rien changer.
 */

declare(strict_types=1);

namespace Core;

final class Request
{
    private static ?array $body = null;

    /** Méthode HTTP, avec prise en compte de l'override. */
    public static function method(): string
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        // Certains hébergements mutualisés filtrent PUT, PATCH et DELETE.
        // On accepte alors un POST accompagné de `_method`, ou de l'en-tête
        // X-HTTP-Method-Override — sinon l'API serait inutilisable là-bas.
        if ($method === 'POST') {
            $override = strtoupper(
                (string) ($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? self::query('_method', '')),
            );
            if (in_array($override, ['PUT', 'PATCH', 'DELETE'], true)) {
                return $override;
            }
        }

        return $method;
    }

    /**
     * Chemin demandé, sans le préfixe du script.
     *
     * Deux formes acceptées :
     *   • `/api_web/users/12/role`  — quand la réécriture d'URL fonctionne ;
     *   • `/api_web/?route=users/12/role` — repli universel, y compris sur un
     *     hébergement sans mod_rewrite.
     */
    public static function path(): string
    {
        $route = (string) self::query('route', '');
        if ($route !== '') {
            return trim($route, '/');
        }

        $info = (string) ($_SERVER['PATH_INFO'] ?? '');
        if ($info !== '') {
            return trim($info, '/');
        }

        $uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $base = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')));

        if ($base !== '/' && $base !== '' && str_starts_with($uri, $base)) {
            $uri = substr($uri, strlen($base));
        }

        return trim(preg_replace('#^/?index\.php#', '', $uri) ?? '', '/');
    }

    /** Corps JSON de la requête, sous forme de tableau. */
    public static function body(): array
    {
        if (self::$body !== null) {
            return self::$body;
        }

        $raw     = file_get_contents('php://input') ?: '';
        $decoded = json_decode($raw, true);
        self::$body = is_array($decoded) ? $decoded : [];

        return self::$body;
    }

    /** Paramètre de la chaîne de requête. */
    public static function query(string $key, mixed $default = null): mixed
    {
        return $_GET[$key] ?? $default;
    }

    /** Paramètre, cherché dans le corps puis dans POST puis dans l'URL. */
    public static function input(string $key, mixed $default = null): mixed
    {
        $body = self::body();
        if (array_key_exists($key, $body)) {
            return $body[$key];
        }
        if (isset($_POST[$key])) {
            return $_POST[$key];
        }

        return $_GET[$key] ?? $default;
    }

    /** Vrai si le champ figure explicitement dans la requête. */
    public static function has(string $key): bool
    {
        return array_key_exists($key, self::body())
            || isset($_POST[$key])
            || isset($_GET[$key]);
    }

    /** Jeton porté par l'en-tête « Authorization: Bearer … ». */
    public static function bearer(): string
    {
        $header = (string) (
            $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? ''
        );

        // Apache en CGI ne transmet pas toujours l'en-tête : on va le
        // chercher dans la liste complète avant d'abandonner.
        if ($header === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strtolower((string) $name) === 'authorization') {
                    $header = (string) $value;
                }
            }
        }

        return preg_match('/Bearer\s+(.+)/i', $header, $m) ? trim($m[1]) : '';
    }

    /** Adresse IP du client, pour la traçabilité des connexions. */
    public static function ip(): string
    {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
            if (!empty($_SERVER[$key])) {
                $ip = trim(explode(',', (string) $_SERVER[$key])[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }

        return '0.0.0.0';
    }
}
