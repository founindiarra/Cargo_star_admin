<?php
/**
 * RÉPONSES JSON — API DASHBOARD WEB
 *
 * Une seule enveloppe pour toute l'API, quel que soit le point d'entrée :
 *
 *   { "success": bool, "message": string, "data": mixed,
 *     "meta": object|null, "errors": object|null, "code": string|null }
 *
 * Le Dashboard n'a donc qu'une forme à connaître. `code` porte un
 * identifiant stable — `validation`, `forbidden`, `self`, `lastAdmin`,
 * `notFound` — plutôt qu'une phrase : c'est le front qui possède les
 * traductions, et il en a trois.
 */

declare(strict_types=1);

namespace Core;

final class Response
{
    /** Réponse de succès. */
    public static function ok(
        mixed $data = null,
        string $message = '',
        ?array $meta = null,
        int $status = 200,
    ): never {
        self::send([
            'success' => true,
            'message' => $message,
            'data'    => $data,
            'meta'    => $meta,
        ], $status);
    }

    /** Ressource créée. */
    public static function created(mixed $data, string $message = ''): never
    {
        self::ok($data, $message, null, 201);
    }

    /** Échec applicatif : le client peut en tirer quelque chose. */
    public static function fail(
        string $code,
        string $message,
        int $status = 400,
        ?array $errors = null,
    ): never {
        self::send([
            'success' => false,
            'code'    => $code,
            'message' => $message,
            'errors'  => $errors,
            'data'    => null,
        ], $status);
    }

    /** Erreurs de saisie, champ par champ. */
    public static function invalid(array $errors, string $message = 'Données invalides.'): never
    {
        self::fail('validation', $message, 422, $errors);
    }

    public static function unauthorized(string $message = 'Session invalide ou expirée. Reconnectez-vous.'): never
    {
        self::fail('non_authentifie', $message, 401);
    }

    public static function forbidden(string $message = 'Votre rôle ne permet pas cette action.'): never
    {
        self::fail('forbidden', $message, 403);
    }

    public static function notFound(string $message = 'Ressource introuvable.'): never
    {
        self::fail('notFound', $message, 404);
    }

    /**
     * Écrit la réponse et arrête le script.
     *
     * Le tampon de sortie est vidé au préalable : un avertissement PHP
     * imprimé avant nous casserait le JSON, et le Dashboard n'aurait plus
     * qu'une erreur d'analyse illisible à afficher.
     */
    private static function send(array $payload, int $status): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=UTF-8');
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
