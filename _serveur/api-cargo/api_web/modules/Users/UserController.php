<?php
/**
 * CONTRÔLEUR UTILISATEURS — points d'entrée HTTP
 *
 * Ne fait que traduire : lire la requête, appeler le service, rendre la
 * réponse. Aucune règle métier, aucune requête SQL.
 *
 *   GET    /users                 liste + recherche + filtres + pagination
 *   GET    /users/{id}            fiche détaillée
 *   POST   /users                 créer
 *   PUT    /users/{id}            modifier
 *   DELETE /users/{id}            supprimer
 *   PATCH  /users/{id}/role       changer le rôle
 *   PATCH  /users/{id}/agence     rattacher à une agence
 *   PATCH  /users/{id}/statut     fixer le statut
 *   PATCH  /users/{id}/permissions accorder des droits en plus du rôle
 *   POST   /users/{id}/password   réinitialiser le mot de passe
 *   GET    /users/stats           compteurs seuls
 *
 * Lecture : permission `user.view`. Écriture : `user.manage`.
 */

declare(strict_types=1);

namespace Modules\Users;

use Core\Auth;
use Core\Request;
use Core\Response;
use Core\Validator;

final class UserController
{
    private UserRepository $users;
    private UserService $service;

    public function __construct()
    {
        $this->users   = new UserRepository();
        $this->service = new UserService($this->users);
    }

    /* ═════════════════════════ Lecture ═════════════════════════════════ */

    public function index(): never
    {
        $reader = Auth::requirePermission('user.view');
        $scope  = $this->service->scopeFor($reader);

        $result = $this->users->search([
            'search'   => Request::query('search', ''),
            'role'     => Request::query('role', ''),
            'statut'   => Request::query('statut', ''),
            'agence'   => Request::query('agence', ''),
            'sort'     => Request::query('sort', 'recent'),
            'page'     => Request::query('page', 1),
            'per_page' => Request::query('per_page', 200),
        ], $scope);

        Response::ok(
            $this->service->presentAll($result['rows']),
            '',
            [
                'pagination' => [
                    'total'        => $result['total'],
                    'page'         => $result['page'],
                    'per_page'     => $result['per_page'],
                    'dernier_page' => max(1, (int) ceil($result['total'] / $result['per_page'])),
                ],
                // Les compteurs voyagent avec la liste : l'écran les affiche
                // côte à côte, et deux appels séparés les laisseraient
                // afficher deux vérités différentes le temps d'un aller-retour.
                'stats' => $this->users->stats($scope),
            ],
        );
    }

    public function stats(): never
    {
        $reader = Auth::requirePermission('user.view');

        Response::ok(['stats' => $this->users->stats($this->service->scopeFor($reader))]);
    }

    public function show(int $id): never
    {
        $reader = Auth::requirePermission('user.view');
        $user   = $this->service->requireTarget($id);

        // Un agent ne consulte pas la fiche d'un compte d'une autre agence.
        $scope = $this->service->scopeFor($reader);
        if ($scope !== null && ($user['agence'] ?? null) !== ($scope ?: null)) {
            Response::forbidden('Compte hors de votre périmètre.');
        }

        Response::ok($this->service->present($user));
    }

    /* ═════════════════════════ Création ════════════════════════════════ */

    public function store(): never
    {
        $actor  = Auth::requirePermission('user.manage');
        $input  = Request::body();
        $fields = $this->service->validate($input, true);

        $this->service->assertCanAssign($actor, (string) $fields['role']);

        $fields['statut']      ??= 'actif';
        $fields['actif']       ??= 1;
        $fields['permissions'] ??= '[]';

        $id = $this->users->insert($fields);

        // On relit la ligne écrite plutôt que de renvoyer ce qu'on croit
        // avoir écrit : les valeurs par défaut et les horodatages viennent de
        // MySQL, et c'est cette ligne-là que le Dashboard doit afficher.
        Response::created(
            $this->service->present($this->users->find($id) ?? []),
            'Compte créé.',
        );
    }

    /* ═════════════════════════ Modification ════════════════════════════ */

    public function update(int $id): never
    {
        $actor  = Auth::requirePermission('user.manage');
        $target = $this->service->requireTarget($id);
        $input  = Request::body();

        // On peut corriger ses propres coordonnées ; son rôle et son statut,
        // non — c'est le meilleur moyen de se verrouiller dehors.
        $isSelf = (int) $target['id'] === (int) $actor['id'];
        $this->service->assertCanManage($actor, $target, true);

        if ($isSelf && isset($input['role']) && $input['role'] !== $target['role']) {
            Response::fail('self', 'Vous ne pouvez pas modifier votre propre rôle.', 400);
        }
        if ($isSelf && isset($input['statut']) && $input['statut'] !== $target['statut']) {
            Response::fail('self', 'Vous ne pouvez pas modifier votre propre statut.', 400);
        }

        $fields = $this->service->validate($input, false, $id);

        if (isset($fields['role'])) {
            $this->service->assertCanAssign($actor, (string) $fields['role']);
        }

        // Rétrograder ou éteindre le dernier administrateur actif reviendrait
        // à supprimer toute administration du réseau.
        $perdAdmin = isset($fields['role']) && $fields['role'] !== 'admin';
        $perdActif = isset($fields['statut']) && $fields['statut'] !== 'actif';
        if ($perdAdmin || $perdActif) {
            $this->service->refuseIfLastAdmin($target);
        }

        // Les permissions supplémentaires se calculent contre le rôle FINAL,
        // sinon un changement de rôle simultané les recalculerait à l'envers.
        if (array_key_exists('permissions', $input)) {
            $fields['permissions'] = \Domain\Roles::encodeExtra(
                $fields['role'] ?? $target['role'],
                $input['permissions'],
            );
        }

        $this->users->update($id, $fields);
        $this->revokeIfSensitive($id, $fields);

        Response::ok($this->service->present($this->users->find($id) ?? []), 'Compte mis à jour.');
    }

    public function setRole(int $id): never
    {
        $actor  = Auth::requirePermission('user.manage');
        $target = $this->service->requireTarget($id);
        $this->service->assertCanManage($actor, $target);

        $role = Validator::text(Request::input('role', ''));
        if (!\Domain\Roles::exists($role)) {
            Response::invalid(['role' => 'Rôles acceptés : ' . implode(', ', \Domain\Roles::ids()) . '.']);
        }

        $this->service->assertCanAssign($actor, $role);
        if ($role !== 'admin') {
            $this->service->refuseIfLastAdmin($target);
        }

        // Le rôle change : les droits accordés en plus se recalculent contre
        // le nouveau socle, sinon on garderait des doublons invisibles.
        $this->users->update($id, [
            'role'        => $role,
            'permissions' => \Domain\Roles::encodeExtra($role, \Domain\Roles::decode($target['permissions'] ?? null)),
        ]);
        Auth::revoke($id);

        Response::ok($this->service->present($this->users->find($id) ?? []), 'Rôle mis à jour.');
    }

    public function setAgency(int $id): never
    {
        $actor  = Auth::requirePermission('user.manage');
        $target = $this->service->requireTarget($id);
        $this->service->assertCanManage($actor, $target, true);

        $agence = Validator::text(Request::input('agence', ''));
        if ($agence !== '' && !\Domain\Agencies::exists($agence)) {
            Response::invalid(['agence' => 'Agences acceptées : ' . implode(', ', \Domain\Agencies::ids()) . '.']);
        }

        $this->users->update($id, ['agence' => $agence ?: null]);

        Response::ok($this->service->present($this->users->find($id) ?? []), 'Agence mise à jour.');
    }

    public function setStatus(int $id, ?string $forced = null): never
    {
        $actor  = Auth::requirePermission('user.manage');
        $target = $this->service->requireTarget($id);
        $this->service->assertCanManage($actor, $target);

        $statut = $forced ?? Validator::text(Request::input('statut', ''));
        if (!in_array($statut, \Domain\Roles::STATUSES, true)) {
            Response::invalid(['statut' => 'Statuts acceptés : ' . implode(', ', \Domain\Roles::STATUSES) . '.']);
        }

        if ($statut !== 'actif') {
            $this->service->refuseIfLastAdmin($target);
        }

        $this->users->update($id, ['statut' => $statut, 'actif' => $statut === 'actif' ? 1 : 0]);

        // Un compte qui n'est plus actif perd ses sessions en cours.
        if ($statut !== 'actif') {
            Auth::revoke($id);
        }

        Response::ok(
            $this->service->present($this->users->find($id) ?? []),
            $statut === 'actif' ? 'Compte activé.' : 'Compte désactivé.',
        );
    }

    public function activate(int $id): never
    {
        $this->setStatus($id, 'actif');
    }

    public function deactivate(int $id): never
    {
        $this->setStatus($id, 'inactif');
    }

    public function setPermissions(int $id): never
    {
        $actor  = Auth::requirePermission('user.manage');
        $target = $this->service->requireTarget($id);
        $this->service->assertCanManage($actor, $target, true);

        $liste = Request::input('permissions', []);
        if (!is_array($liste)) {
            Response::invalid(['permissions' => 'Le champ « permissions » doit être une liste.']);
        }

        $this->users->update($id, [
            'permissions' => \Domain\Roles::encodeExtra($target['role'], $liste),
        ]);

        Response::ok($this->service->present($this->users->find($id) ?? []), 'Permissions mises à jour.');
    }

    /* ═════════════════════════ Mot de passe ════════════════════════════ */

    public function resetPassword(int $id): never
    {
        $actor  = Auth::requirePermission('user.manage');
        $target = $this->service->requireTarget($id);
        $this->service->assertCanManage($actor, $target);

        // Un mot de passe fourni est accepté ; sinon on en tire un.
        $fourni = (string) Request::input('password', '');
        if ($fourni !== '') {
            $souci = Validator::passwordIssue($fourni);
            if ($souci !== null) {
                Response::invalid(['password' => $souci]);
            }
        }

        $password = $fourni !== '' ? $fourni : Validator::generatePassword();

        $this->users->update($id, [
            'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]),
        ]);
        Auth::revoke($id);

        Response::ok(
            [
                'user' => $this->service->present($this->users->find($id) ?? []),
                // Renvoyé une seule fois : il n'est stocké nulle part en clair.
                'password' => $password,
            ],
            'Mot de passe réinitialisé.',
        );
    }

    /* ═════════════════════════ Suppression ═════════════════════════════ */

    public function destroy(int $id): never
    {
        $actor  = Auth::requirePermission('user.manage');
        $target = $this->service->requireTarget($id);

        $this->service->assertCanManage($actor, $target);
        $this->service->refuseIfLastAdmin($target);

        $this->users->delete($id);

        Response::ok(['id' => $id], 'Compte supprimé.');
    }

    /* ═════════════════════════ Utilitaire ══════════════════════════════ */

    /**
     * Rôle, statut et mot de passe sont inscrits dans les jetons déjà
     * distribués : on les invalide plutôt que de laisser une session ouverte
     * avec d'anciens droits.
     */
    private function revokeIfSensitive(int $id, array $fields): void
    {
        if (isset($fields['role']) || isset($fields['statut']) || isset($fields['password_hash'])) {
            Auth::revoke($id);
        }
    }
}
