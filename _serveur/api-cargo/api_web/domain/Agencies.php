<?php
/**
 * AGENCES — DOMAINE
 *
 * Le réseau CARGO STAR : trois agences de départ en Chine et en Turquie,
 * trois agences d'arrivée en Afrique de l'Ouest.
 *
 * La liste est tenue ici plutôt que dans une table parce qu'elle est
 * structurelle : c'est elle qui décide de ce qu'est un départ et de ce qu'est
 * une arrivée dans tout le produit. Elle est le miroir de
 * `src/data/agencies.js` du Dashboard — l'identifiant d'agence stocké sur un
 * compte doit se retrouver des deux côtés.
 *
 * Le jour où le réseau se gère depuis l'interface, cette liste devient une
 * table et `Agencies::all()` la lit : rien d'autre ne bouge, puisque tout
 * passe déjà par ici.
 */

declare(strict_types=1);

namespace Domain;

final class Agencies
{
    public const ORIGIN = 'origine';
    public const DESTINATION = 'destination';

    public static function all(): array
    {
        return [
            ['id' => 'foshan',     'nom' => 'CARGO STAR Foshan',     'ville' => 'Foshan',     'pays' => 'Chine',          'code_pays' => 'CN', 'role' => self::ORIGIN],
            ['id' => 'guangzhou',  'nom' => 'CARGO STAR Guangzhou',  'ville' => 'Guangzhou',  'pays' => 'Chine',          'code_pays' => 'CN', 'role' => self::ORIGIN],
            ['id' => 'istanbul',   'nom' => 'CARGO STAR Istanbul',   'ville' => 'Istanbul',   'pays' => 'Turquie',        'code_pays' => 'TR', 'role' => self::ORIGIN],
            ['id' => 'abidjan',    'nom' => 'CARGO STAR Abidjan',    'ville' => 'Abidjan',    'pays' => "Côte d'Ivoire",  'code_pays' => 'CI', 'role' => self::DESTINATION],
            ['id' => 'bamako',     'nom' => 'CARGO STAR Bamako',     'ville' => 'Bamako',     'pays' => 'Mali',           'code_pays' => 'ML', 'role' => self::DESTINATION],
            ['id' => 'dakar',      'nom' => 'CARGO STAR Dakar',      'ville' => 'Dakar',      'pays' => 'Sénégal',        'code_pays' => 'SN', 'role' => self::DESTINATION],
        ];
    }

    public static function ids(): array
    {
        return array_column(self::all(), 'id');
    }

    public static function exists(?string $id): bool
    {
        return $id !== null && in_array($id, self::ids(), true);
    }

    public static function find(?string $id): ?array
    {
        foreach (self::all() as $agence) {
            if ($agence['id'] === $id) {
                return $agence;
            }
        }

        return null;
    }
}
