<?php
/**
 * SERVICE UTILISATEURS — règles métier et garde-fous
 *
 * Entre le contrôleur, qui ne fait que traduire du HTTP, et le dépôt, qui ne
 * fait que parler à MySQL. C'est ici que vivent la validation, l'unicité,
 * les refus, et la mise en forme publique d'un compte.
 *
 * Le mot de passe n'est jamais stocké en clair : il est haché en bcrypt à
 * l'entrée, et ne ressort jamais — ni dans une liste, ni dans une fiche.
 */

declare(strict_types=1);

namespace Modules\Users;

use Core\Auth;
use Core\Response;
use Core\Validator;
use Domain\Agencies;
use Domain\Roles;

final class UserService
{
    public function __construct(private readonly UserRepository $users)
    {
    }

    /* ═════════════════════════ Vue publique ════════════════════════════ */

    /**
     * Compte tel que le Dashboard le reçoit.
     *
     * `password_hash`, `token_version`, `tentatives` et le code d'accès en
     * clair n'en font pas partie : ce sont des données internes. Du code
     * d'accès on ne dit que s'il existe.
     */
    public function present(array $row): array
    {
        $role = $row['role'] ?? null;

        return [
            'id'          => (int) $row['id'],
            'uuid'        => $row['uuid'] ?? null,
            'nom'         => $row['nom'] ?? '',
            'prenom'      => $row['prenom'] ?? null,
            'nom_complet' => trim(($row['prenom'] ?? '') . ' ' . ($row['nom'] ?? '')),
            'username'    => $row['username'] ?? null,
            'email'       => $row['email'] ?? '',
            'telephone'   => $row['telephone'] ?? null,

            'role'        => $role,
            'role_niveau' => Roles::level($role),
            'portee'      => Roles::scope($role),
            // Droits effectifs : ceux du rôle plus ceux accordés à la
            // personne. `permissions_sup` isole la part accordée à la main,
            // pour que le formulaire puisse la remettre telle quelle.
            'permissions'     => Roles::effective($role, $row['permissions'] ?? null),
            'permissions_sup' => Roles::decode($row['permissions'] ?? null),

            'agence'        => $row['agence'] ?? null,
            'agence_libelle' => Agencies::find($row['agence'] ?? null)['ville'] ?? null,
            'statut'        => $row['statut'] ?? 'actif',
            'actif'         => (int) ($row['actif'] ?? 1) === 1,

            'a_code_acces' => !empty($row['code_acces']),
            'avatar'       => $row['avatar'] ?? null,
            'pays'         => $row['pays'] ?? null,
            'ville'        => $row['ville'] ?? null,
            'langue'       => $row['langue'] ?? 'fr',
            'notes'        => $row['notes'] ?? null,

            'derniere_connexion' => $row['derniere_connexion'] ?? null,
            'created_at'         => $row['created_at'] ?? null,
            'updated_at'         => $row['updated_at'] ?? null,
        ];
    }

    /** @param array<int, array> $rows */
    public function presentAll(array $rows): array
    {
        return array_map(fn (array $row) => $this->present($row), $rows);
    }

    /* ═════════════════════════ Périmètre ═══════════════════════════════ */

    /**
     * Agence à laquelle la lecture doit se limiter, ou null si le compte voit
     * tout le réseau.
     */
    public function scopeFor(array $reader): ?string
    {
        return Roles::scope($reader['role'] ?? null) === 'network'
            ? null
            : (string) ($reader['agence'] ?? '');
    }

    /* ═════════════════════════ Garde-fous ══════════════════════════════ */

    /**
     * Charge la cible d'une action, ou répond 404.
     * Un compte qui n'est pas du personnel du back-office — un client de
     * l'application mobile, par exemple — n'est pas administrable ici.
     */
    public function requireTarget(int $id): array
    {
        $user = $id > 0 ? $this->users->find($id) : null;

        if ($user === null || !Roles::exists($user['role'] ?? null)) {
            Response::notFound('Utilisateur introuvable.');
        }

        return $user;
    }

    /**
     * Peut-on agir sur ce compte ?
     *
     * Deux refus : son propre compte pour les actions qui pourraient
     * s'enfermer dehors, et un compte d'un rôle plus puissant que le sien.
     */
    public function assertCanManage(array $actor, array $target, bool $selfAllowed = false): void
    {
        if (!$selfAllowed && (int) $target['id'] === (int) $actor['id']) {
            Response::fail('self', 'Vous ne pouvez pas effectuer cette action sur votre propre compte.', 400);
        }

        if (Roles::level($target['role'] ?? null) > Roles::level($actor['role'] ?? null)) {
            Response::fail('higherRole', 'Ce compte a un rôle supérieur au vôtre.', 403);
        }
    }

    /** Retirer le dernier administrateur actif fermerait la porte à clé. */
    public function refuseIfLastAdmin(array $target): void
    {
        $isLast = ($target['role'] ?? '') === 'admin'
            && ($target['statut'] ?? '') === 'actif'
            && (int) ($target['actif'] ?? 0) === 1
            && $this->users->activeAdminCount() <= 1;

        if ($isLast) {
            Response::fail(
                'lastAdmin',
                "C'est le dernier administrateur actif : plus personne ne pourrait administrer le réseau.",
                409,
            );
        }
    }

    /** On n'accorde jamais un rôle plus puissant que le sien. */
    public function assertCanAssign(array $actor, string $role): void
    {
        if (Roles::level($role) > Roles::level($actor['role'] ?? null)) {
            Response::fail(
                'higherRole',
                'Vous ne pouvez pas attribuer un rôle supérieur au vôtre.',
                403,
                ['role' => 'Rôle supérieur au vôtre.'],
            );
        }
    }

    /* ═════════════════════════ Validation ══════════════════════════════ */

    /**
     * Valide une charge utile de compte et rend les colonnes à écrire.
     *
     * @param bool $creation à la création, les champs obligatoires le sont
     *                       vraiment ; en modification, un champ absent
     *                       signifie « ne pas y toucher ».
     * @return array<string, mixed>
     */
    public function validate(array $input, bool $creation, int $exceptId = 0): array
    {
        $v      = new Validator();
        $fields = [];

        /* — Identité — */
        if ($creation || array_key_exists('nom', $input)) {
            $nom = Validator::text($input['nom'] ?? '');
            if ($nom === '') {
                $v->fail('nom', 'Le nom est obligatoire.');
            } else {
                $fields['nom'] = Validator::upper($nom);
            }
        }

        if ($creation || array_key_exists('prenom', $input)) {
            $fields['prenom'] = Validator::text($input['prenom'] ?? '') ?: null;
        }

        /* — Identifiant de connexion — */
        if ($creation || array_key_exists('username', $input)) {
            $username = strtolower(Validator::text($input['username'] ?? ''));
            if ($username === '') {
                $fields['username'] = null;
            } elseif (!Validator::isUsername($username)) {
                $v->fail('username', "L'identifiant n'accepte que lettres, chiffres, point, tiret et souligné (3 à 60 caractères).");
            } elseif ($this->users->isTaken('username', $username, $exceptId)) {
                $v->fail('username', 'Cet identifiant est déjà utilisé.');
            } else {
                $fields['username'] = $username;
            }
        }

        /* — E-mail — */
        if ($creation || array_key_exists('email', $input)) {
            $email = Validator::email($input['email'] ?? '');
            if ($email === '') {
                $v->fail('email', "L'e-mail est obligatoire.");
            } elseif (!Validator::isEmail($email)) {
                $v->fail('email', 'Adresse e-mail invalide.');
            } elseif ($this->users->isTaken('email', $email, $exceptId)) {
                $v->fail('email', 'Cette adresse e-mail est déjà utilisée.');
            } else {
                $fields['email'] = $email;
            }
        }

        /* — Téléphone — */
        if ($creation || array_key_exists('telephone', $input)) {
            $tel = Validator::phone($input['telephone'] ?? '');
            if ($tel === '' || $tel === '+') {
                $fields['telephone'] = null;
            } elseif (strlen(Validator::digits($tel)) < 8) {
                $v->fail('telephone', 'Numéro de téléphone invalide.');
            } elseif ($this->users->isTaken('telephone', $tel, $exceptId)) {
                $v->fail('telephone', 'Ce numéro de téléphone est déjà utilisé.');
            } else {
                $fields['telephone'] = $tel;
            }
        }

        /* — Rôle — */
        if ($creation || array_key_exists('role', $input)) {
            $role = Validator::text($input['role'] ?? '');
            if (!Roles::exists($role)) {
                $v->fail('role', 'Rôle inconnu. Rôles acceptés : ' . implode(', ', Roles::ids()) . '.');
            } else {
                $fields['role'] = $role;
            }
        }

        /* — Agence — */
        if ($creation || array_key_exists('agence', $input)) {
            $agence = Validator::text($input['agence'] ?? '');
            if ($agence === '') {
                $fields['agence'] = null;
            } elseif (!Agencies::exists($agence)) {
                $v->fail('agence', 'Agence inconnue. Agences acceptées : ' . implode(', ', Agencies::ids()) . '.');
            } else {
                $fields['agence'] = $agence;
            }
        }

        /* — Statut — */
        if ($creation || array_key_exists('statut', $input)) {
            $statut = Validator::text($input['statut'] ?? 'actif') ?: 'actif';
            if (!in_array($statut, Roles::STATUSES, true)) {
                $v->fail('statut', 'Statut inconnu. Statuts acceptés : ' . implode(', ', Roles::STATUSES) . '.');
            } else {
                $fields['statut'] = $statut;
                $fields['actif']  = $statut === 'actif' ? 1 : 0;
            }
        }

        /* — Code d'accès entrepôt — */
        if ($creation || array_key_exists('code_acces', $input)) {
            $code = Validator::digits($input['code_acces'] ?? '');
            if ($code === '') {
                $fields['code_acces'] = null;
            } elseif (strlen($code) < 4 || strlen($code) > 10) {
                $v->fail('code_acces', "Le code d'accès doit contenir entre 4 et 10 chiffres.");
            } elseif ($this->users->isTaken('code_acces', $code, $exceptId)) {
                $v->fail('code_acces', "Ce code d'accès est déjà attribué.");
            } else {
                $fields['code_acces'] = $code;
            }
        }

        /* — Divers — */
        foreach (['pays', 'ville', 'notes'] as $champ) {
            if (array_key_exists($champ, $input)) {
                $fields[$champ] = Validator::text($input[$champ]) ?: null;
            }
        }

        if (array_key_exists('langue', $input)) {
            $langue = Validator::text($input['langue']);
            $fields['langue'] = in_array($langue, ['fr', 'en', 'zh'], true) ? $langue : 'fr';
        }

        /* — Mot de passe — */
        $password = (string) ($input['password'] ?? '');
        if ($creation || $password !== '') {
            $souci = Validator::passwordIssue($password);
            if ($souci !== null) {
                $v->fail('password', $souci);
            } else {
                // bcrypt : le mot de passe n'existe en clair nulle part, ni en
                // base, ni dans les journaux, ni dans une réponse.
                $fields['password_hash'] = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
            }
        }

        /* — Permissions accordées en plus du rôle — */
        if (array_key_exists('permissions', $input)) {
            $role = $fields['role'] ?? Validator::text($input['role'] ?? '');
            $fields['permissions'] = Roles::encodeExtra($role ?: null, $input['permissions']);
        }

        $v->stopIfInvalid();

        return $fields;
    }
}
