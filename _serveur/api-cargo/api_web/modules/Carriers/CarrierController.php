<?php
/**
 * ARMATEURS — POINTS D'ENTRÉE HTTP
 *
 * L'administrateur et l'agent enregistrent ici les compagnies maritimes.
 * Le client les retrouve ensuite dans la liste de sélection au moment de
 * suivre son bateau.
 *
 *   GET    armateurs        la liste — toute session, c'est un menu
 *   POST   armateurs        enregistrer — carrier.manage
 *   PATCH  armateurs/{id}   corriger, activer, désactiver — carrier.manage
 *
 * ── Pourquoi l'agent y a droit ──────────────────────────────────────────
 *
 * C'est lui qui découvre une compagnie au moment de charger un conteneur.
 * Lui refuser l'enregistrement obligerait à attendre le siège avant de
 * pouvoir rattacher le colis, et l'attente se paierait en colis sans
 * conteneur.
 *
 * ── Pas de suppression ──────────────────────────────────────────────────
 *
 * `actif = 0` retire l'armateur du menu sans toucher aux colis déjà partis
 * chez lui : leur nom et leur lien de suivi continuent de s'afficher.
 * Supprimer la ligne les laisserait avec un conteneur orphelin.
 */

declare(strict_types=1);

namespace Modules\Carriers;

use Config\Database;
use Core\Auth;
use Core\Request;
use Core\Response;
use Core\Validator;
use Domain\Carriers;
use Modules\Shared\ActivityLog;

final class CarrierController
{
    /**
     * La liste des armateurs actifs.
     *
     * Ouverte à toute session — client compris : c'est précisément lui qui
     * choisit l'armateur pour suivre son bateau.
     */
    public function index(): never
    {
        Auth::require();
        Response::ok(Carriers::all(), '', ['total' => count(Carriers::all())]);
    }

    /**
     * Enregistre un armateur.
     *
     * Deux choses seulement sont exigées : le nom, et l'adresse de suivi
     * portant `{conteneur}`. Le reste — l'identifiant, le rang — se déduit
     * ou a une valeur par défaut, pour que l'agent n'ait pas à inventer une
     * clé technique devant un conteneur qui attend.
     */
    public function store(): never
    {
        $user = Auth::requirePermission('carrier.manage');

        $erreurs = [];

        $nom = Validator::text(Request::input('nom', Request::input('name', '')));
        if ($nom === '') {
            $erreurs['nom'] = 'Indiquez le nom de l’armateur.';
        } elseif (mb_strlen($nom) > 120) {
            $erreurs['nom'] = 'Le nom est trop long (120 caractères au maximum).';
        }

        $url   = Validator::text(Request::input('tracking_url', Request::input('trackingUrl', '')));
        $souci = Carriers::trackingUrlIssue($url);
        if ($souci !== null) {
            $erreurs['tracking_url'] = $souci;
        }

        // Le préfixe des conteneurs de la compagnie — MAEU, MSCU. Facultatif :
        // il sert à l'œil, pas au système.
        $code = strtoupper(Validator::text(Request::input('code', '')));
        if ($code !== '' && !preg_match('/^[A-Z]{2,10}$/', $code)) {
            $erreurs['code'] = 'Le code se compose de 2 à 10 lettres, par exemple MAEU.';
        }

        $id = Carriers::slug($nom);
        if ($id === '' && $nom !== '') {
            $erreurs['nom'] = 'Ce nom ne permet pas de composer un identifiant. Utilisez des lettres.';
        }

        if ($erreurs !== []) {
            Response::invalid($erreurs);
        }

        if (self::row($id) !== null) {
            // Réenregistrer un armateur existant écraserait le lien de suivi
            // de tous les colis déjà partis chez lui. On refuse, en disant
            // quoi faire à la place.
            Response::invalid(
                ['nom' => 'Cet armateur est déjà enregistré. Modifiez-le plutôt que de le recréer.'],
                'Armateur déjà enregistré.',
            );
        }

        Database::pdo()->prepare('
            INSERT INTO cargo_carriers (id, nom, code, tracking_url, prioritaire, actif, created_by, source)
            VALUES (?, ?, ?, ?, ?, 1, ?, ?)
        ')->execute([
            $id,
            $nom,
            $code !== '' ? $code : null,
            trim($url),
            Request::input('prioritaire', false) ? 1 : 0,
            trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? '')),
            ActivityLog::source(),
        ]);

        Carriers::forget();

        ActivityLog::write('carrier', 'create', $id, $nom,
            'Armateur ' . $nom . ' enregistré', $user, ['tracking_url' => trim($url)]);

        Response::created(self::row($id), 'Armateur enregistré.');
    }

    /**
     * Corrige un armateur, ou le retire du menu.
     *
     * L'identifiant ne change jamais : il est inscrit sur chaque colis déjà
     * rattaché, et le renommer les orphelinerait tous.
     */
    public function update(string $id): never
    {
        $user      = Auth::requirePermission('carrier.manage');
        $armateur  = self::row($id);

        if ($armateur === null) {
            Response::notFound('Cet armateur n’existe pas.');
        }

        $erreurs = [];
        $champs  = [];
        $valeurs = [];

        if (Request::has('nom')) {
            $nom = Validator::text(Request::input('nom'));
            if ($nom === '' || mb_strlen($nom) > 120) {
                $erreurs['nom'] = 'Le nom est obligatoire et ne dépasse pas 120 caractères.';
            } else {
                $champs[]  = 'nom = ?';
                $valeurs[] = $nom;
            }
        }

        if (Request::has('tracking_url') || Request::has('trackingUrl')) {
            $url   = Validator::text(Request::input('tracking_url', Request::input('trackingUrl', '')));
            $souci = Carriers::trackingUrlIssue($url);
            if ($souci !== null) {
                $erreurs['tracking_url'] = $souci;
            } else {
                $champs[]  = 'tracking_url = ?';
                $valeurs[] = trim($url);
            }
        }

        if (Request::has('code')) {
            $code = strtoupper(Validator::text(Request::input('code')));
            if ($code !== '' && !preg_match('/^[A-Z]{2,10}$/', $code)) {
                $erreurs['code'] = 'Le code se compose de 2 à 10 lettres, par exemple MAEU.';
            } else {
                $champs[]  = 'code = ?';
                $valeurs[] = $code !== '' ? $code : null;
            }
        }

        foreach (['prioritaire', 'actif'] as $drapeau) {
            if (Request::has($drapeau)) {
                $champs[]  = "{$drapeau} = ?";
                $valeurs[] = Request::input($drapeau) ? 1 : 0;
            }
        }

        if ($erreurs !== []) {
            Response::invalid($erreurs);
        }

        if ($champs === []) {
            Response::invalid([], 'Aucune donnée à mettre à jour.');
        }

        $valeurs[] = $id;
        Database::pdo()
            ->prepare('UPDATE cargo_carriers SET ' . implode(', ', $champs) . ' WHERE id = ?')
            ->execute($valeurs);

        Carriers::forget();

        ActivityLog::write('carrier', 'update', $id, $armateur['nom'],
            'Armateur ' . $armateur['nom'] . ' modifié', $user);

        Response::ok(self::row($id), 'Armateur mis à jour.');
    }

    /** Une ligne, à la forme rendue par l'API. */
    private static function row(string $id): ?array
    {
        $stmt = Database::pdo()->prepare('
            SELECT id, nom, code, tracking_url, prioritaire, actif
            FROM cargo_carriers WHERE id = ? LIMIT 1
        ');
        $stmt->execute([$id]);
        $ligne = $stmt->fetch();

        if (!$ligne) {
            return null;
        }

        return [
            'id'   => (string) $ligne['id'],
            'nom'  => (string) $ligne['nom'],
            'code' => (string) ($ligne['code'] ?? ''),
            'tracking_url' => (string) $ligne['tracking_url'],
            'prioritaire'  => (bool) $ligne['prioritaire'],
            'actif'        => (bool) $ligne['actif'],
        ];
    }
}
