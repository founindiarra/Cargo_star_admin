<?php
/**
 * RÔLES, PERMISSIONS ET AGENCES — DOMAINE
 *
 * Deux rôles de back-office, et deux seulement :
 *   • admin — le sommet du système, toutes les permissions, tout le réseau ;
 *   • agent — l'opérationnel, son agence.
 *
 * Ce fichier est le miroir serveur de `src/lib/roles.js` du Dashboard. Il
 * faut le tenir aligné : le front décide ce qu'il affiche, le serveur décide
 * ce qu'il autorise, et un écart entre les deux se voit comme un bouton qui
 * échoue au clic. L'API expose le registre (`GET /reference/roles`)
 * précisément pour qu'on puisse comparer les deux sans deviner.
 */

declare(strict_types=1);

namespace Domain;

final class Roles
{
    /** Permissions regroupées par domaine, dans l'ordre d'affichage. */
    public const GROUPS = [
        'shipments'  => ['shipment.create', 'shipment.edit', 'shipment.delete'],
        'parcels'    => ['parcel.create', 'parcel.edit', 'parcel.delete'],
        'lifecycle'  => [
            'status.preparation',
            'status.received',
            'status.departed',
            'status.arrived',
            'status.collected',
        ],
        'operations' => ['batch.apply', 'import.run'],
        // L'agent enregistre les armateurs autant que l'administrateur :
        // c'est lui qui découvre une compagnie au moment de charger un
        // conteneur, pas le siège.
        'carriers'   => ['carrier.manage'],
        'finance'    => ['pricing.edit', 'payment.record', 'tariffs.edit'],
        /*
         * Réclamations.
         *
         * `claim.view` est séparé de `claim.reply` parce que lire la file et
         * y répondre ne sont pas le même geste : un agent de comptoir doit
         * voir ce qui concerne son agence pour ne pas être pris de court
         * quand le client se présente, sans nécessairement engager la
         * maison par une réponse écrite.
         */
        'claims'     => ['claim.view', 'claim.reply'],
        'network'    => ['agency.manage', 'user.view', 'user.manage'],
        'scope'      => ['scope.all'],
    ];

    /** Statuts de compte. Un seul ouvre une session. */
    public const STATUSES = ['actif', 'inactif', 'suspendu'];

    /** Toutes les permissions connues, à plat. */
    public static function allPermissions(): array
    {
        static $liste = null;
        $liste ??= array_merge(...array_values(self::GROUPS));

        return $liste;
    }

    /**
     * `level` ordonne les rôles : on n'accorde jamais un rôle plus puissant
     * que le sien, et on n'agit pas sur un compte plus puissant que soi.
     * L'égalité est permise entre administrateurs — sinon un réseau à un seul
     * administrateur ne pourrait jamais en désigner un second.
     */
    public static function all(): array
    {
        return [
            'admin' => [
                'id'          => 'admin',
                'level'       => 100,
                'scope'       => 'network',
                'permissions' => self::allPermissions(),
            ],
            'agent' => [
                'id'    => 'agent',
                'level' => 50,
                'scope' => 'agency',
                // L'agent tient une agence de bout en bout : il enregistre
                // les colis, les fait avancer sur les cinq étapes, encaisse,
                // traite par lot et importe un manifeste. Il n'administre ni
                // les comptes, ni les agences, ni le barème.
                'permissions' => [
                    'shipment.create',
                    'shipment.edit',
                    'parcel.create',
                    'parcel.edit',
                    'status.preparation',
                    'status.received',
                    'status.departed',
                    'status.arrived',
                    'status.collected',
                    'payment.record',
                    'batch.apply',
                    'import.run',
                    'user.view',
                    'carrier.manage',
                    // L'agent répond aux réclamations : c'est lui qui a le
                    // client au téléphone, et faire remonter chaque carton
                    // ouvert au siège ferait attendre une semaine ce qui se
                    // règle en deux phrases.
                    'claim.view',
                    'claim.reply',
                ],
            ],
        ];
    }

    /** Identifiants de rôle acceptés, du plus puissant au plus restreint. */
    public static function ids(): array
    {
        return array_keys(self::all());
    }

    public static function exists(?string $id): bool
    {
        return $id !== null && isset(self::all()[$id]);
    }

    public static function level(?string $id): int
    {
        return self::all()[$id]['level'] ?? 0;
    }

    public static function scope(?string $id): string
    {
        return self::all()[$id]['scope'] ?? 'agency';
    }

    public static function permissions(?string $id): array
    {
        return self::all()[$id]['permissions'] ?? [];
    }

    /**
     * Permissions effectives d'un compte : celles du rôle, plus celles qui
     * lui ont été accordées individuellement.
     */
    public static function effective(?string $role, mixed $extra = null): array
    {
        return array_values(array_unique(array_merge(
            self::permissions($role),
            self::decode($extra),
        )));
    }

    /** Lit la colonne `permissions` (JSON) et n'en garde que les droits connus. */
    public static function decode(mixed $value): array
    {
        if (is_array($value)) {
            $liste = $value;
        } else {
            $decoded = json_decode((string) ($value ?: '[]'), true);
            $liste   = is_array($decoded) ? $decoded : [];
        }

        $connues = self::allPermissions();

        return array_values(array_filter(
            array_map('strval', $liste),
            static fn (string $p) => in_array($p, $connues, true),
        ));
    }

    /**
     * Prépare la colonne `permissions` : on n'y stocke que ce qui dépasse le
     * rôle. Recopier les droits déjà donnés par le rôle rendrait impossible
     * de savoir, plus tard, ce qui a été accordé à la main.
     */
    public static function encodeExtra(?string $role, mixed $liste): string
    {
        $extra = array_values(array_diff(self::decode($liste), self::permissions($role)));

        return json_encode($extra, JSON_UNESCAPED_UNICODE) ?: '[]';
    }

    /** Vrai si le compte détient cette permission. */
    public static function can(array $user, string $permission): bool
    {
        $granted = self::effective($user['role'] ?? null, $user['permissions'] ?? null);

        // `status.update` n'est pas un droit du registre : c'est la question
        // « ce compte peut-il faire avancer quoi que ce soit ? ».
        if ($permission === 'status.update') {
            foreach (self::GROUPS['lifecycle'] as $etape) {
                if (in_array($etape, $granted, true)) {
                    return true;
                }
            }

            return false;
        }

        return in_array($permission, $granted, true);
    }

    /** Registre complet, tel que renvoyé au Dashboard. */
    public static function payload(): array
    {
        $groupes = [];
        foreach (self::GROUPS as $id => $permissions) {
            $groupes[] = ['id' => $id, 'permissions' => $permissions];
        }

        return [
            'roles'             => array_values(self::all()),
            'permission_groups' => $groupes,
            'permissions'       => self::allPermissions(),
            'statuts'           => self::STATUSES,
        ];
    }
}
