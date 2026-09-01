<?php
/**
 * RÉFÉRENTIEL PARTAGÉ ET JOURNAL — POINTS D'ENTRÉE HTTP
 *
 * Agences, barème et historique : trois ensembles que les deux Dashboards
 * affichaient chacun depuis sa propre copie en dur. Ils viennent désormais
 * de la même table, ce qui règle une question qui se posait à chaque
 * modification : laquelle des deux copies faisait foi.
 */

declare(strict_types=1);

namespace Modules\Shared;

use Config\Database;
use Core\Auth;
use Core\Request;
use Core\Response;
use Core\Validator;
use Domain\Lifecycle;
use Modules\Tariffs\TariffRepository;

final class SharedController
{
    /* ═══════════════════════ Agences ═══════════════════════════════════ */

    /**
     * Le réseau, lu en base.
     *
     * Ouvert à toute session : les deux Dashboards en ont besoin pour
     * afficher le nom d'une agence dans une ligne de liste, y compris pour
     * un agent qui n'administre rien.
     */
    public function agencies(): never
    {
        Auth::require();

        $stmt = Database::pdo()->query('
            SELECT * FROM cargo_agencies
            ORDER BY FIELD(role, "origine", "destination"), ville ASC
        ');

        Response::ok(array_map(static fn (array $a): array => [
            'id'        => $a['id'],
            'nom'       => $a['nom'],
            'ville'     => $a['ville'],
            'pays'      => $a['pays'],
            'code_pays' => $a['code_pays'],
            'role'      => $a['role'],
            'telephone' => $a['telephone'],
            'adresse'   => $a['adresse'],
            'actif'     => (bool) $a['actif'],
        ], $stmt->fetchAll()));
    }

    /**
     * Modifie une agence.
     *
     * L'identifiant ne change jamais : il est inscrit sur chaque compte et
     * sur chaque colis, et le renommer orphelinerait les deux.
     */
    public function updateAgency(string $id): never
    {
        $user = Auth::requirePermission('agency.manage');

        $stmt = Database::pdo()->prepare('SELECT * FROM cargo_agencies WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $agence = $stmt->fetch();

        if (!$agence) {
            Response::notFound('Cette agence n’existe pas.');
        }

        $champs  = [];
        $valeurs = [];

        foreach (['nom', 'ville', 'pays', 'telephone', 'adresse'] as $colonne) {
            if (Request::has($colonne)) {
                $champs[]  = "{$colonne} = ?";
                $valeurs[] = Validator::text(Request::input($colonne)) ?: null;
            }
        }

        if (Request::has('actif')) {
            $champs[]  = 'actif = ?';
            $valeurs[] = Request::input('actif') ? 1 : 0;
        }

        if ($champs === []) {
            Response::invalid([], 'Aucune donnée à mettre à jour.');
        }

        $valeurs[] = $id;
        Database::pdo()->prepare('UPDATE cargo_agencies SET ' . implode(', ', $champs) . ' WHERE id = ?')
            ->execute($valeurs);

        ActivityLog::write('agency', 'update', $id, $agence['nom'],
            'Agence ' . $agence['nom'] . ' modifiée', $user);

        $stmt->execute([$id]);
        Response::ok($stmt->fetch(), 'Agence mise à jour.');
    }

    /* ═══════════════════════ Barème ════════════════════════════════════ */

    public function tariffs(): never
    {
        Auth::require();
        Response::ok((new TariffRepository())->current());
    }

    public function saveTariffs(): never
    {
        $user = Auth::requirePermission('tariffs.edit');

        $entree  = Request::body();
        $erreurs = [];
        $propres = [];

        $champs = [
            'seaPerCbm'             => 'Le tarif maritime',
            'groupagePerCbm'        => 'Le tarif groupage',
            'airPerKg'              => 'Le tarif aérien',
            'globalDiscountPercent' => 'La remise globale',
        ];

        foreach ($champs as $champ => $libelle) {
            if (!array_key_exists($champ, $entree)) {
                continue;
            }

            $valeur = (float) $entree[$champ];

            if ($valeur < 0) {
                $erreurs[$champ] = $libelle . ' ne peut pas être négatif.';
                continue;
            }

            if ($champ === 'globalDiscountPercent' && $valeur > 100) {
                $erreurs[$champ] = 'Une remise ne peut pas dépasser 100 %.';
                continue;
            }

            $propres[$champ] = $valeur;
        }

        /*
         * La devise fait partie du barème, pas de l'affichage.
         *
         * C'est elle qui décide dans quelle monnaie les colis créés ensuite
         * seront facturés, et elle est recopiée sur chaque colis à sa
         * création : une facture remise ne change donc jamais de monnaie,
         * même si le barème bascule le lendemain.
         *
         * La liste est fermée. Un code inconnu passerait jusqu'aux écrans,
         * où le formatage des montants échouerait — sur TOUTES les pages,
         * pas seulement celle du barème.
         */
        if (array_key_exists('currency', $entree)) {
            $devise = strtoupper(Validator::text($entree['currency']));

            if (!in_array($devise, ['XOF', 'USD', 'EUR', 'CNY'], true)) {
                $erreurs['currency'] = 'Devise inconnue : XOF, USD, EUR ou CNY.';
            } else {
                $propres['currency'] = $devise;
            }
        }

        if ($erreurs !== []) {
            Response::invalid($erreurs);
        }

        if ($propres === []) {
            Response::invalid([], 'Aucune donnée à mettre à jour.');
        }

        /*
         * Pas de frais de dossier chez CARGO STAR : le client paie le
         * transport, et rien d'autre.
         *
         * La colonne reste en base — les colis déjà facturés portent leur
         * propre décomposition et ne doivent pas bouger — mais le barème est
         * remis à zéro à chaque enregistrement, ce qui referme la porte pour
         * les colis à venir.
         */
        $propres['handlingFee'] = 0.0;

        $auteur  = trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? ''));
        $nouveau = (new TariffRepository())->save($propres, $auteur);

        ActivityLog::write('tariffs', 'update', '1', 'barème',
            'Barème mis à jour — révision ' . $nouveau['revision'], $user, $propres);

        // Les colis déjà tarifés gardent leur montant : il a été calculé
        // avec l'ancien barème, et une facture remise ne se réécrit pas.
        Response::ok($nouveau, 'Barème enregistré. Il s’applique aux colis créés à partir de maintenant.');
    }

    /* ═══════════════════════ Journal ═══════════════════════════════════ */

    /**
     * L'historique des opérations, toutes plateformes confondues.
     *
     * C'est l'écran qui rend la synchronisation visible : une ligne marquée
     * « mobile » vue depuis le navigateur, et réciproquement.
     */
    public function activity(): never
    {
        Auth::requirePermission('user.view');

        $journal = ActivityLog::read([
            'entity'    => Request::query('entite'),
            'entity_id' => Request::query('entite_id'),
            'action'    => Request::query('action'),
            'source'    => Request::query('source'),
            'agence'    => Request::query('agence'),
            'search'    => Request::query('search'),
            'page'      => Request::query('page', 1),
            'per_page'  => Request::query('per_page', 100),
        ]);

        Response::ok($journal['data'], '', ['pagination' => ['total' => $journal['total']]]);
    }

    /* ═══════════════════════ Vocabulaire ═══════════════════════════════ */

    /**
     * Le vocabulaire du produit, servi par le serveur.
     *
     * Les deux Dashboards le tenaient en dur, chacun de son côté. Le lire
     * ici garantit qu'ajouter une étape ou un moyen de paiement ne demande
     * pas de republier deux applications.
     */
    public function vocabulary(): never
    {
        Auth::require();

        Response::ok([
            'statuts' => array_map(static fn (string $s): array => [
                'id'      => $s,
                'libelle' => Lifecycle::label($s),
            ], Lifecycle::STATUSES),
            'modes'             => Lifecycle::MODES,
            'statuts_paiement'  => Lifecycle::PAYMENT_STATUSES,
            'moyens_paiement'   => Lifecycle::PAYMENT_METHODS,
            'unites_colisage'   => Lifecycle::PACKING_UNITS,
        ]);
    }
}
