<?php
/**
 * POINT D'ENTRÉE — API DASHBOARD WEB CARGO STAR
 *
 * Toutes les requêtes du Dashboard passent ici. Ce fichier ne contient
 * aucune règle métier : il met en place l'environnement, déclare la table de
 * routage, et laisse les contrôleurs répondre.
 *
 *   api-cargo/
 *   └── api_web/                ← l'API du Dashboard Web, et rien d'autre
 *       ├── index.php           routage
 *       ├── config/             connexion MySQL, secret, CORS
 *       ├── core/               requête, réponse, routeur, jetons, validation
 *       ├── domain/             rôles, permissions, agences
 *       └── modules/            Users, Auth, Reference
 *
 * Deux formes d'URL sont acceptées, pour fonctionner avec ou sans
 * réécriture d'URL :
 *   https://…/api-cargo/api_web/users/12
 *   https://…/api-cargo/api_web/index.php?route=users/12
 */

declare(strict_types=1);

/* ═════════════════════════ Environnement ═══════════════════════════════ */

// Les avertissements ne doivent jamais s'imprimer dans la réponse : ils
// casseraient le JSON et le Dashboard n'aurait qu'une erreur d'analyse
// illisible à afficher.
ini_set('display_errors', '0');
error_reporting(E_ALL);
ob_start();

$config = require __DIR__ . '/config/env.php';
date_default_timezone_set((string) ($config['timezone'] ?? 'UTC'));

/* ═════════════════════════ Chargement des classes ══════════════════════ */

/**
 * Chargeur minimal : `Modules\Users\UserRepository` →
 * `modules/Users/UserRepository.php`. Pas de Composer sur un hébergement
 * mutualisé, et pas besoin : l'arborescence suit déjà les espaces de noms.
 */
spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'Core\\'    => __DIR__ . '/core/',
        'Config\\'  => __DIR__ . '/config/',
        'Domain\\'  => __DIR__ . '/domain/',
        'Modules\\' => __DIR__ . '/modules/',
    ];

    foreach ($prefixes as $prefix => $base) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }

        $relative = substr($class, strlen($prefix));
        $file     = $base . str_replace('\\', '/', $relative) . '.php';

        if (is_file($file)) {
            require_once $file;
            return;
        }
    }
});

use Config\Database;
use Core\Auth;
use Core\Request;
use Core\Response;
use Core\Router;
use Modules\Auth\AuthController;
use Modules\Carriers\CarrierController;
use Modules\Claims\ClaimController;
use Modules\Clients\AccountController;
use Modules\Clients\DirectoryController;
use Modules\Files\UploadController;
use Modules\Parcels\ClientController;
use Modules\Parcels\GuestController;
use Modules\Parcels\ParcelController;
use Modules\Reference\ReferenceController;
use Modules\Shared\SharedController;
use Modules\Shipments\ShipmentController;
use Modules\Users\UserController;

/* ═════════════════════════ En-têtes et CORS ════════════════════════════ */

$origins = $config['cors']['origins'] ?? ['*'];
$origin  = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');

if (in_array('*', $origins, true)) {
    header('Access-Control-Allow-Origin: *');
} elseif ($origin !== '' && in_array($origin, $origins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}

header('Access-Control-Allow-Methods: ' . ($config['cors']['methods'] ?? 'GET, POST, OPTIONS'));
header('Access-Control-Allow-Headers: ' . ($config['cors']['headers'] ?? 'Content-Type, Authorization'));
header('Access-Control-Max-Age: 86400');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json; charset=UTF-8');

// Le navigateur envoie une requête OPTIONS avant tout PUT, PATCH ou DELETE.
// Elle ne doit ni toucher la base ni exiger un jeton.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/* ═════════════════════════ Garde de version ════════════════════════════ */

// Le code utilise `never`, `readonly` et `enum` : sous PHP 8.1 les fichiers
// ne se compilent même pas, et l'hébergeur renvoie une page blanche
// impossible à diagnostiquer depuis le Dashboard.
if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'code'    => 'php_trop_ancien',
        'message' => 'PHP ' . PHP_VERSION . " est trop ancien : l'API demande PHP 8.1 ou plus. "
            . "Changez la version de PHP dans le panneau d'hébergement.",
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

Database::configure($config);
Auth::configure($config['auth']);

/* ═════════════════════════ Routes ══════════════════════════════════════ */

$router = new Router();

$auth      = static fn (): AuthController => new AuthController($config['auth']);
$users     = static fn (): UserController => new UserController();
$reference = static fn (): ReferenceController => new ReferenceController();
$colis     = static fn (): ParcelController => new ParcelController();
$partage   = static fn (): SharedController => new SharedController();
$client    = static fn (): ClientController => new ClientController();
$invite    = static fn (): GuestController => new GuestController();
$armateurs = static fn (): CarrierController => new CarrierController();
$annuaire  = static fn (): DirectoryController => new DirectoryController();
$comptes   = static fn (): AccountController => new AccountController();
$reclam    = static fn (): ClaimController => new ClaimController();
$fichiers  = static fn (): UploadController => new UploadController($config['uploads'] ?? []);
$expeditions = static fn (): ShipmentController => new ShipmentController();

/* — Session — */
$router->post('auth/login',   static fn () => $auth()->login());
$router->post('auth/refresh', static fn () => $auth()->refresh());
$router->post('auth/logout',  static fn () => $auth()->logout());
$router->get('auth/me',       static fn () => $auth()->me());

/* — Référentiel — */
$router->get('reference/roles',   static fn () => $reference()->roles());
$router->get('reference/agences', static fn () => $reference()->agencies());

/* — Utilisateurs —
 *
 * `users/stats` est déclarée AVANT `users/{id}` : sans cela, « stats »
 * serait pris pour un identifiant et la route ne serait jamais atteinte.
 */
$router->get('users/stats', static fn () => $users()->stats());
$router->get('users',       static fn () => $users()->index());
$router->post('users',      static fn () => $users()->store());

$router->get('users/{id}',    static fn (string $id) => $users()->show((int) $id));
$router->put('users/{id}',    static fn (string $id) => $users()->update((int) $id));
$router->patch('users/{id}',  static fn (string $id) => $users()->update((int) $id));
$router->delete('users/{id}', static fn (string $id) => $users()->destroy((int) $id));

$router->patch('users/{id}/role',        static fn (string $id) => $users()->setRole((int) $id));
$router->patch('users/{id}/agence',      static fn (string $id) => $users()->setAgency((int) $id));
$router->patch('users/{id}/statut',      static fn (string $id) => $users()->setStatus((int) $id));
$router->patch('users/{id}/permissions', static fn (string $id) => $users()->setPermissions((int) $id));
$router->post('users/{id}/activer',      static fn (string $id) => $users()->activate((int) $id));
$router->post('users/{id}/desactiver',   static fn (string $id) => $users()->deactivate((int) $id));
$router->post('users/{id}/password',     static fn (string $id) => $users()->resetPassword((int) $id));

/* — Colis — la donnée centrale, partagée par les deux Dashboards Admin —
 *
 * `colis/stats` et `colis/reference` sont déclarées AVANT `colis/{id}` :
 * sans cela « stats » serait pris pour un identifiant.
 */
$router->get('colis/stats',     static fn () => $colis()->stats());
$router->get('colis/reference', static fn () => $colis()->lookup());
$router->get('colis',           static fn () => $colis()->index());
$router->post('colis',          static fn () => $colis()->store());
$router->post('colis/lot',      static fn () => $colis()->batch());

/*
 * Attribution groupée d'un conteneur.
 *
 * Déclarée AVANT `colis/{id}` : sans cela, « conteneur » serait pris pour
 * un identifiant et la route ne serait jamais atteinte.
 */
$router->post('colis/conteneur', static fn () => $colis()->assignContainer());

/* — Espace client — déclaration, suivi et armateurs —
 *
 * Déclarées AVANT `colis/{id}` : sans cela, « mes » et « declaration »
 * seraient pris pour des identifiants et ces routes ne seraient jamais
 * atteintes.
 */
$router->get('colis/mes',          static fn () => $client()->mine());
$router->post('colis/declaration', static fn () => $client()->declare());

/* — Consultation sans compte —
 *
 * La SEULE route de l'API commune qui ne demande aucun jeton, et la seule
 * qui doive le rester : un client qui ne veut pas de compte entre son
 * numéro de téléphone et voit où en sont ses colis.
 *
 * `POST` parce que le numéro voyagerait sinon dans l'URL — donc dans les
 * journaux du serveur, l'historique du navigateur et l'en-tête `Referer`.
 * Déclarée avant `colis/{id}` pour la même raison que ses voisines.
 *
 * Ce qu'elle renvoie est volontairement pauvre, et le débit en est limité :
 * `GuestController` explique le compromis en tête de fichier.
 */
$router->post('colis/recherche', static fn () => $invite()->lookup());

/* — Armateurs — enregistrés par l'administrateur ET par l'agent —
 *
 * La liste est ouverte à toute session : c'est le menu dans lequel le
 * client choisit l'armateur pour suivre son bateau.
 */
$router->get('armateurs',          static fn () => $armateurs()->index());
$router->post('armateurs',         static fn () => $armateurs()->store());
$router->patch('armateurs/{id}',   static fn (string $id) => $armateurs()->update($id));
$router->put('armateurs/{id}',     static fn (string $id) => $armateurs()->update($id));

$router->get('colis/{id}',       static fn (string $id) => $colis()->show((int) $id));
$router->get('colis/{id}/suivi', static fn (string $id) => $client()->tracking((int) $id));
$router->put('colis/{id}',   static fn (string $id) => $colis()->update((int) $id));
$router->patch('colis/{id}', static fn (string $id) => $colis()->update((int) $id));

/*
 * Suppression d'un colis.
 *
 * Le verbe est DELETE, mais l'effet est un marquage : le colis quitte
 * l'exploitation et la ligne reste, avec qui l'a supprimé et pourquoi.
 * Voir `ParcelController::destroy()`.
 */
$router->delete('colis/{id}', static fn (string $id) => $colis()->destroy((int) $id));

$router->patch('colis/{id}/statut',       static fn (string $id) => $colis()->setStatus((int) $id));
$router->patch('colis/{id}/transport',    static fn (string $id) => $colis()->setTransport((int) $id));
$router->post('colis/{id}/paiement',      static fn (string $id) => $colis()->addPayment((int) $id));
$router->patch('colis/{id}/tarification', static fn (string $id) => $colis()->setPricing((int) $id));

/* — Le destinataire complète son colis —
 *
 * Produit, détail, quantité, valeur payée au fournisseur, photos. Rien de
 * ce qui se constate à l'entrepôt : ni poids, ni volume, ni statut, ni
 * tarif. `ClientController` explique la frontière.
 */
$router->patch('colis/{id}/details', static fn (string $id) => $client()->updateDetails((int) $id));

/* — Référentiel partagé et journal — */
/* — Annuaire des destinataires —
 *
 * L'agent au comptoir a un numéro dicté à voix haute, pas un nom
 * orthographié : c'est par là qu'on retrouve un client, avec ou sans
 * indicatif.
 */
/* — Annuaire du comptoir : les destinataires, avec ou sans compte — */
$router->get('clients',  static fn () => $annuaire()->index());
$router->post('clients', static fn () => $annuaire()->store());

/* — Comptes clients : qui s'est inscrit, qui revient, qui doit —
 *
 * Déclarée AVANT `clients` n'aurait rien changé — les chemins diffèrent —
 * mais elle vit ici pour rester à côté de l'annuaire : les deux parlent de
 * clients, et l'une répond « qui est ce numéro », l'autre « qui utilise
 * l'application ».
 */
$router->get('clients/comptes', static fn () => $comptes()->index());

/* — Réclamations —
 *
 * Le client dépose et relit les siennes ; le personnel tient la file et
 * répond. `reclamations/mes` est déclarée avant `reclamations/{id}`, sinon
 * « mes » serait pris pour un identifiant.
 */
$router->post('reclamations',            static fn () => $reclam()->store());
$router->get('reclamations/mes',         static fn () => $reclam()->mine());
$router->get('reclamations',             static fn () => $reclam()->index());
$router->get('reclamations/{id}',        static fn (string $id) => $reclam()->show((int) $id));
$router->patch('reclamations/{id}',      static fn (string $id) => $reclam()->update((int) $id));
$router->post('reclamations/{id}/retrait', static fn (string $id) => $reclam()->withdraw((int) $id));

/* — Photos des colis —
 *
 * Le fichier part sur le disque, l'API ne rend qu'une URL : c'est elle que
 * le colis stocke, jamais l'image encodée dans la base.
 */
$router->post('fichiers', static fn () => $fichiers()->store());

/* — Expéditions —
 *
 * Une expédition est un conteneur. Poser une étape dessus la pose sur tous
 * ses colis — sauf « Retiré », qui se constate colis par colis au guichet.
 */
$router->get('expeditions',              static fn () => $expeditions()->index());
$router->post('expeditions',             static fn () => $expeditions()->store());
$router->get('expeditions/{id}',         static fn (string $id) => $expeditions()->show($id));
$router->patch('expeditions/{id}',       static fn (string $id) => $expeditions()->update($id));
$router->put('expeditions/{id}',         static fn (string $id) => $expeditions()->update($id));
$router->patch('expeditions/{id}/statut', static fn (string $id) => $expeditions()->setStatus($id));
$router->delete('expeditions/{id}',      static fn (string $id) => $expeditions()->destroy($id));

$router->get('agences',        static fn () => $partage()->agencies());
$router->patch('agences/{id}', static fn (string $id) => $partage()->updateAgency($id));
$router->get('tarifs',         static fn () => $partage()->tariffs());
$router->put('tarifs',         static fn () => $partage()->saveTariffs());
$router->get('activite',       static fn () => $partage()->activity());
$router->get('vocabulaire',    static fn () => $partage()->vocabulary());

/* — Accueil : ce que l'API sait faire, pour qui arrive à la racine — */
$router->get('', static function () use ($router, $config): never {
    Response::ok([
        'api'     => 'CARGO STAR — Dashboard Web',
        'version' => '1.0',
        'table'   => Database::usersTable(),
        'routes'  => $router->inventory(),
    ], 'API opérationnelle.');
});

/* ═════════════════════════ Exécution ═══════════════════════════════════ */

try {
    // La table est créée ou complétée au premier appel : aucun script de
    // migration à lancer à la main après un déploiement.
    Database::migrate();

    $router->dispatch(Request::method(), Request::path());
} catch (Throwable $e) {
    // Le détail d'une requête SQL en dit trop long à qui n'a rien à y faire :
    // il n'apparaît qu'en mode debug, réglé dans config/env.php.
    Response::fail(
        'erreur_serveur',
        'Erreur serveur.',
        500,
        ($config['debug'] ?? false)
            ? ['detail' => $e->getMessage(), 'fichier' => basename($e->getFile()) . ':' . $e->getLine()]
            : null,
    );
}
