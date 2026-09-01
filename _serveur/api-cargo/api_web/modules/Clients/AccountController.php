<?php
/**
 * COMPTES CLIENTS — QUI S'EST INSCRIT, ET QU'EN FAIT-IL
 *
 * Il existe déjà une page « Utilisateurs » : elle sert à administrer le
 * PERSONNEL — créer un agent, lui donner une agence, des permissions, le
 * suspendre. Ce n'est pas la même question que celle-ci.
 *
 * Ici, la question est commerciale : combien de clients ont installé
 * l'application, lesquels s'en servent vraiment, lesquels expédient
 * beaucoup, et lesquels doivent de l'argent. Un compte créé il y a trois
 * mois et jamais rouvert depuis ne dit pas la même chose qu'un compte
 * consulté hier ; un client à quatorze colis ne se traite pas comme un
 * client à un.
 *
 * D'où les trois blocs que renvoie chaque ligne :
 *
 *   IDENTITÉ    nom, téléphone, e-mail, ville, inscription
 *   USAGE       dernière connexion — ou son absence, qui est l'information
 *   ACTIVITÉ    colis, volume, réglé, restant dû, réclamations ouvertes
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  UNE SEULE REQUÊTE, ET POURQUOI
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Les compteurs se calculent en SQL, dans des sous-requêtes agrégées jointes
 * une fois. La version naïve — lire les comptes, puis pour chacun compter
 * ses colis — fait une requête par ligne : quarante clients, quarante et une
 * requêtes, et une page qui rame dès la première centaine d'inscrits.
 *
 * Le rattachement colis ↔ compte se fait sur `recipient_account_id`, que la
 * consultation depuis l'application renseigne d'elle-même. Un client qui
 * n'a jamais ouvert l'application affiche donc zéro colis même s'il en a :
 * ses colis ne sont pas encore rattachés. C'est exact plutôt que flatteur,
 * et cela se lit comme tel — la colonne « dernière connexion » vide est à
 * côté, et explique l'autre.
 */

declare(strict_types=1);

namespace Modules\Clients;

use Config\Database;
use Core\Auth;
use Core\Request;
use Core\Response;
use Domain\Phone;
use PDO;

final class AccountController
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::pdo();
    }

    /**
     * Les comptes clients, avec leur usage et leur activité.
     *
     * Le tri par défaut met les inscriptions récentes en tête : c'est ce
     * qu'on vient voir quand on ouvre la page pour la première fois de la
     * journée. Les autres tris répondent à d'autres questions — qui doit de
     * l'argent, qui a disparu — et sont nommés d'après ces questions.
     */
    public function index(): never
    {
        Auth::requirePermission('user.view');

        $conditions = ["u.role = 'client'"];
        $valeurs    = [];

        $recherche = trim((string) Request::query('recherche', Request::query('search', '')));
        if ($recherche !== '') {
            $conditions[] = '(u.nom LIKE ? OR u.prenom LIKE ? OR u.email LIKE ? OR u.telephone LIKE ?)';
            $motif = '%' . $recherche . '%';
            array_push($valeurs, $motif, $motif, $motif, $motif);
        }

        $statut = (string) Request::query('statut', '');
        if (in_array($statut, ['actif', 'inactif', 'suspendu'], true)) {
            $conditions[] = 'u.statut = ?';
            $valeurs[]    = $statut;
        }

        /*
         * « Jamais connecté » est un filtre à part entière, et non une
         * absence de filtre : c'est la liste des gens qui se sont inscrits
         * puis ne sont pas revenus, celle qu'on veut rappeler.
         */
        if ((string) Request::query('jamais', '') === '1') {
            $conditions[] = 'u.derniere_connexion IS NULL';
        }

        $ordre = match ((string) Request::query('tri', 'recent')) {
            'connexion' => 'u.derniere_connexion IS NULL, u.derniere_connexion DESC',
            'colis'     => 'colis.total DESC',
            'solde'     => 'colis.du DESC',
            'nom'       => 'u.nom ASC, u.prenom ASC',
            default     => 'u.created_at DESC',
        };

        $ou = implode(' AND ', $conditions);

        $stmt = $this->db->prepare("
            SELECT
              u.id, u.uuid, u.nom, u.prenom, u.email, u.telephone,
              u.ville, u.pays, u.statut, u.actif, u.avatar, u.langue,
              u.derniere_connexion, u.created_at,

              COALESCE(colis.total, 0)   AS colis_total,
              COALESCE(colis.cbm, 0)     AS colis_cbm,
              COALESCE(colis.montant, 0) AS colis_montant,
              COALESCE(colis.regle, 0)   AS colis_regle,
              COALESCE(colis.du, 0)      AS colis_du,
              colis.dernier              AS colis_dernier,
              COALESCE(rec.ouvertes, 0)  AS reclamations_ouvertes,
              COALESCE(rec.total, 0)     AS reclamations_total

            FROM cargo_users u

            LEFT JOIN (
              SELECT recipient_account_id AS compte,
                     COUNT(*)            AS total,
                     SUM(cbm)            AS cbm,
                     SUM(total)          AS montant,
                     SUM(paid_amount)    AS regle,
                     SUM(balance)        AS du,
                     MAX(created_at)     AS dernier
              FROM cargo_parcels
              WHERE deleted_at IS NULL AND recipient_account_id IS NOT NULL
              GROUP BY recipient_account_id
            ) AS colis ON colis.compte = u.uuid

            LEFT JOIN (
              SELECT user_id,
                     COUNT(*) AS total,
                     SUM(CASE WHEN status IN ('open','in_progress') THEN 1 ELSE 0 END) AS ouvertes
              FROM cargo_claims
              GROUP BY user_id
            ) AS rec ON rec.user_id = u.id

            WHERE {$ou}
            ORDER BY {$ordre}
            LIMIT 500
        ");
        $stmt->execute($valeurs);

        $lignes = array_map(fn (array $r): array => $this->present($r), $stmt->fetchAll());

        Response::ok($lignes, '', array_merge(
            ['total' => count($lignes)],
            $this->summary(),
        ));
    }

    /**
     * Les compteurs d'en-tête.
     *
     * Comptés sur TOUTE la table, pas sur la page filtrée : « 128 clients,
     * dont 31 jamais revenus » est une phrase sur le réseau, qui ne doit pas
     * changer parce qu'on a tapé trois lettres dans la recherche.
     */
    private function summary(): array
    {
        $ligne = $this->db->query("
            SELECT
              COUNT(*) AS total,
              SUM(CASE WHEN derniere_connexion IS NULL THEN 1 ELSE 0 END) AS jamais,
              SUM(CASE WHEN derniere_connexion >= (NOW() - INTERVAL 30 DAY) THEN 1 ELSE 0 END) AS actifs_30j,
              SUM(CASE WHEN created_at >= (NOW() - INTERVAL 30 DAY) THEN 1 ELSE 0 END) AS nouveaux_30j,
              SUM(CASE WHEN statut <> 'actif' THEN 1 ELSE 0 END) AS bloques
            FROM cargo_users WHERE role = 'client'
        ")->fetch();

        return [
            'inscrits'    => (int) ($ligne['total'] ?? 0),
            'jamais'      => (int) ($ligne['jamais'] ?? 0),
            'actifs30j'   => (int) ($ligne['actifs_30j'] ?? 0),
            'nouveaux30j' => (int) ($ligne['nouveaux_30j'] ?? 0),
            'bloques'     => (int) ($ligne['bloques'] ?? 0),
        ];
    }

    private function present(array $r): array
    {
        return [
            'id'   => (string) $r['id'],
            'uuid' => $r['uuid'],
            'name' => trim(($r['prenom'] ?? '') . ' ' . ($r['nom'] ?? '')),
            'firstName' => $r['prenom'],
            'lastName'  => $r['nom'],
            'email'     => $r['email'],
            'phone'     => $r['telephone'],
            // Le numéro comparable voyage aussi : c'est lui qui permet à
            // l'interface de faire le lien avec la fiche d'un colis sans
            // refaire la normalisation en JavaScript.
            'phoneLocal' => Phone::local($r['telephone'] ?? null),
            'city'    => $r['ville'],
            'country' => $r['pays'],
            'status'  => $r['statut'],
            'active'  => (int) $r['actif'] === 1,
            'avatar'  => $r['avatar'],
            'language' => $r['langue'],

            // `null` et non une date bidon : « jamais connecté » est une
            // information, et l'interface l'affiche comme telle.
            'lastLogin'  => $r['derniere_connexion'],
            'registeredAt' => $r['created_at'],

            'parcels' => [
                'count'   => (int) $r['colis_total'],
                'cbm'     => (float) $r['colis_cbm'],
                'amount'  => (float) $r['colis_montant'],
                'paid'    => (float) $r['colis_regle'],
                'balance' => (float) $r['colis_du'],
                'lastAt'  => $r['colis_dernier'],
            ],

            'claims' => [
                'open'  => (int) $r['reclamations_ouvertes'],
                'total' => (int) $r['reclamations_total'],
            ],
        ];
    }
}
