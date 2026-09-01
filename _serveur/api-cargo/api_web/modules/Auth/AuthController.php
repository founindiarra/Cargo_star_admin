<?php
/**
 * CONTRÔLEUR AUTHENTIFICATION — API DASHBOARD WEB
 *
 *   POST /auth/login    connexion, renvoie le compte et un couple de jetons
 *   POST /auth/refresh  renouvelle le couple à partir du jeton long
 *   GET  /auth/me       compte du porteur du jeton
 *   POST /auth/logout   invalide tous les jetons du compte
 *
 * Protections :
 *   • message identique que le compte existe ou non — on n'aide pas à
 *     énumérer les comptes ;
 *   • verrouillage temporaire après cinq échecs consécutifs ;
 *   • mot de passe vérifié par password_verify, jamais comparé en clair.
 */

declare(strict_types=1);

namespace Modules\Auth;

use Core\Auth;
use Core\Request;
use Core\Response;
use Core\Validator;
use Modules\Users\UserRepository;
use Modules\Users\UserService;

final class AuthController
{
    private UserRepository $users;
    private UserService $service;
    private array $config;

    public function __construct(array $authConfig)
    {
        $this->users   = new UserRepository();
        $this->service = new UserService($this->users);
        $this->config  = $authConfig;
    }

    public function login(): never
    {
        $identifiant = Validator::text(
            Request::input('identifiant', Request::input('email', Request::input('telephone', ''))),
        );
        $password = (string) Request::input('password', '');

        if ($identifiant === '' || $password === '') {
            Response::invalid([
                'identifiant' => $identifiant === '' ? 'Identifiant requis.' : '',
                'password'    => $password === '' ? 'Mot de passe requis.' : '',
            ], 'Identifiant et mot de passe requis.');
        }

        $user = $this->users->findByIdentifier($identifiant);

        // Même réponse dans les deux cas : un message différent dirait à un
        // inconnu quels comptes existent.
        if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
            if ($user !== null) {
                $this->users->registerFailedAttempt(
                    $user,
                    (int) $this->config['max_attempts'],
                    (int) $this->config['lockout_seconds'],
                );
            }

            Response::fail('identifiants', 'Identifiant ou mot de passe incorrect.', 401);
        }

        $bloque = $user['bloque_jusqu_a'] ?? null;
        if ($bloque !== null && strtotime((string) $bloque) > time()) {
            $minutes = (int) ceil((strtotime((string) $bloque) - time()) / 60);
            Response::fail(
                'compte_bloque',
                "Trop de tentatives. Réessayez dans {$minutes} minute" . ($minutes > 1 ? 's' : '') . '.',
                429,
            );
        }

        if ((int) ($user['actif'] ?? 0) !== 1 || ($user['statut'] ?? '') !== 'actif') {
            Response::fail('compte_inactif', 'Ce compte est désactivé. Contactez un administrateur.', 403);
        }

        $this->users->registerSuccessfulLogin($user, Request::ip());
        $user = $this->users->find((int) $user['id']) ?? $user;

        Response::ok(
            [
                'user'   => $this->service->present($user),
                'tokens' => Auth::tokenPair($user),
            ],
            'Connexion réussie.',
        );
    }

    public function refresh(): never
    {
        $token = Validator::text(Request::input('refresh_token', ''));
        if ($token === '') {
            $token = Request::bearer();
        }

        $data = Auth::readToken($token, 'refresh');
        if ($data === null) {
            Response::fail('refresh_invalide', 'Jeton de rafraîchissement invalide ou expiré. Reconnectez-vous.', 401);
        }

        $user = $this->users->find($data['id']);
        if ($user === null || (int) $user['token_version'] !== $data['tv']) {
            Response::fail('refresh_revoque', 'Session révoquée. Reconnectez-vous.', 401);
        }

        if ((int) ($user['actif'] ?? 0) !== 1 || ($user['statut'] ?? '') !== 'actif') {
            Response::fail('compte_inactif', 'Ce compte est désactivé.', 403);
        }

        Response::ok(
            [
                'user'   => $this->service->present($user),
                'tokens' => Auth::tokenPair($user),
            ],
            'Jetons renouvelés.',
        );
    }

    public function me(): never
    {
        Response::ok($this->service->present(Auth::require()));
    }

    public function logout(): never
    {
        $user = Auth::user();
        if ($user !== null) {
            Auth::revoke((int) $user['id']);
        }

        // Même sans session valide, la déconnexion réussit : le client veut
        // fermer, et lui répondre « échec » n'aurait aucune utilité.
        Response::ok(null, 'Déconnexion effectuée.');
    }
}
