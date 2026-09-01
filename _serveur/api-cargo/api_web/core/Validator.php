<?php
/**
 * VALIDATION ET NETTOYAGE — API DASHBOARD WEB
 *
 * Accumule les erreurs plutôt que de s'arrêter à la première : un formulaire
 * qui signale un champ à la fois se remplit trois fois de suite.
 *
 * Les messages sont en français et rédigés, parce que le Dashboard les
 * affiche tels quels sous le champ concerné.
 */

declare(strict_types=1);

namespace Core;

final class Validator
{
    /** @var array<string, string> */
    private array $errors = [];

    public function fail(string $field, string $message): void
    {
        // On garde le premier message : c'est celui de la règle la plus
        // fondamentale, et c'est celle qu'il faut corriger d'abord.
        $this->errors[$field] ??= $message;
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** Répond 422 et arrête, s'il y a la moindre erreur. */
    public function stopIfInvalid(): void
    {
        if ($this->hasErrors()) {
            Response::invalid($this->errors);
        }
    }

    /* ═════════════════════════ Nettoyage ═══════════════════════════════ */

    public static function text(mixed $value): string
    {
        return trim((string) $value);
    }

    public static function email(mixed $value): string
    {
        return strtolower(trim((string) $value));
    }

    /** Conserve le + initial et les chiffres, rien d'autre. */
    public static function phone(mixed $value): string
    {
        $v    = trim((string) $value);
        $plus = str_starts_with($v, '+') ? '+' : '';

        return $plus . preg_replace('/\D/', '', $v);
    }

    public static function digits(mixed $value): string
    {
        return preg_replace('/\D/', '', trim((string) $value)) ?? '';
    }

    /**
     * Majuscules, accents compris.
     * `mb_strtoupper` n'est pas garanti sur tous les hébergements mutualisés :
     * sans ce garde-fou, son absence provoque une erreur fatale et une page
     * blanche au lieu d'une réponse JSON.
     */
    public static function upper(string $value): string
    {
        return function_exists('mb_strtoupper') ? mb_strtoupper($value, 'UTF-8') : strtoupper($value);
    }

    /* ═════════════════════════ Règles ══════════════════════════════════ */

    public static function isEmail(string $value): bool
    {
        return (bool) filter_var($value, FILTER_VALIDATE_EMAIL);
    }

    /** Un identifiant de connexion : lettres, chiffres, point, tiret, souligné. */
    public static function isUsername(string $value): bool
    {
        return (bool) preg_match('/^[a-z0-9._-]{3,60}$/', $value);
    }

    /**
     * Un mot de passe tient s'il fait huit caractères et mêle lettres et
     * chiffres. Renvoie le motif du refus, ou null si la règle est tenue.
     */
    public static function passwordIssue(string $password): ?string
    {
        if (strlen($password) < 8) {
            return 'Le mot de passe doit contenir au moins 8 caractères.';
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            return 'Le mot de passe doit contenir au moins une lettre et un chiffre.';
        }

        return null;
    }

    /** Mot de passe lisible, sans caractères ambigus (ni I, ni l, ni O, ni 0). */
    public static function generatePassword(int $length = 10): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
        $out      = '';

        for ($i = 0; $i < $length - 1; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        // On force un chiffre final : la règle de validation l'exige, et un
        // tirage malchanceux produirait un mot de passe que l'API elle-même
        // refuserait à la modification suivante.
        return $out . random_int(2, 9);
    }
}
