<?php
/**
 * ANNUAIRE DES DESTINATAIRES — POINTS D'ENTRÉE HTTP
 *
 * Un agent au comptoir n'a jamais un nom correctement orthographié : il a un
 * numéro, dicté à voix haute, parfois avec l'indicatif, parfois sans. Tout
 * ce module existe pour que ce numéro suffise.
 *
 * Deux sources sont interrogées ensemble :
 *   • `cargo_clients` — les destinataires connus du comptoir, sans compte ;
 *   • `cargo_users` (role = client) — ceux qui ont un compte sur
 *     l'application, et dont les colis doivent rejoindre leur espace.
 *
 * Les fusionner ici plutôt que côté interface évite qu'un client apparaisse
 * deux fois, ou pire, qu'un titulaire de compte soit re-créé en fiche
 * d'annuaire parce que la recherche ne regardait pas au bon endroit — ses
 * colis n'arriveraient alors jamais dans son application.
 */

declare(strict_types=1);

namespace Modules\Clients;

use Config\Database;
use Domain\Phone;
use Core\Auth;
use Core\Request;
use Core\Response;
use Core\Validator;
use Modules\Shared\ActivityLog;
use PDO;
use Throwable;

final class DirectoryController
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::pdo();
    }

    /* ═══════════════════════ Normalisation ═════════════════════════════ */

    /**
     * Le numéro réduit à sa forme comparable.
     *
     * La règle — chiffres seuls, `00` puis l'indicatif retirés tant qu'il
     * reste un numéro plausible — vit dans `Domain\Phone`, parce que les
     * colis et la consultation invitée s'en servent aussi. Deux copies
     * divergentes de cette fonction, et un client cesse un jour de voir
     * ses colis sans que rien ne le signale.
     */
    private function local(string $value): string
    {
        return Phone::local($value);
    }

    /** Nom complet lisible, sans double espace quand le prénom manque. */
    private function fullName(?string $prenom, ?string $nom): string
    {
        return trim(trim((string) $prenom) . ' ' . trim((string) $nom));
    }

    /* ═══════════════════════ Recherche ═════════════════════════════════ */

    /**
     * Les destinataires dont le numéro contient la suite de chiffres tapée.
     *
     * Le classement n'est pas cosmétique : l'agent tape, regarde la première
     * ligne et la choisit. On remonte donc d'abord la correspondance exacte,
     * puis les numéros qui COMMENCENT par ce qui a été tapé — c'est ce que
     * fait quelqu'un qui compose un numéro de gauche à droite — et seulement
     * ensuite ceux qui le contiennent ailleurs.
     *
     * Une recherche par nom reste possible : au téléphone, un client se
     * présente parfois avant de donner son numéro.
     */
    public function index(): never
    {
        Auth::require();

        $requete = Validator::text(Request::query('q', ''));

        // Deux caractères ne discriminent rien : la réponse serait l'annuaire
        // entier, et l'agent devrait le lire pour trouver sa ligne.
        if (mb_strlen($requete) < 3) {
            Response::ok([], 'Tapez au moins trois caractères.');
        }

        $local = $this->local($requete);

        if ($local !== '') {
            $this->searchByPhone($local);
        }

        $this->searchByName($requete);
    }

    private function searchByPhone(string $local): never
    {
        $contient  = '%' . $local . '%';
        $commence  = $local . '%';

        $lignes = [];

        /*
         * L'annuaire du comptoir.
         *
         * `FIELD`-like : on trie par qualité de correspondance dans le SQL
         * plutôt qu'en PHP, sinon la limite de vingt lignes couperait les
         * meilleures avant même qu'on puisse les classer.
         */
        $stmt = $this->db->prepare("
            SELECT id, code, nom, prenom, telephone, telephone_local, email, ville, pays,
                   CASE
                     WHEN telephone_local = ?  THEN 0
                     WHEN telephone_local LIKE ? THEN 1
                     ELSE 2
                   END AS rang
            FROM cargo_clients
            WHERE telephone_local LIKE ?
            ORDER BY rang, nom, prenom
            LIMIT 20
        ");
        $stmt->execute([$local, $commence, $contient]);

        foreach ($stmt->fetchAll() as $row) {
            $lignes[$row['telephone_local']] = [
                'accountId' => $row['code'],
                'name'      => $this->fullName($row['prenom'], $row['nom']),
                'phone'     => $row['telephone'],
                'email'     => $row['email'],
                'city'      => $row['ville'],
                'country'   => $row['pays'],
                'source'    => 'annuaire',
                'rank'      => (int) $row['rang'],
            ];
        }

        /*
         * Les titulaires de compte.
         *
         * Leur numéro est stocké tel qu'ils l'ont saisi, sans colonne
         * normalisée : la comparaison se fait donc sur une expression, ce
         * qui interdit l'index. C'est acceptable ici — la table des comptes
         * se compte en milliers, pas en millions — et le prix à payer pour
         * ne pas ajouter une colonne à une table que l'application mobile
         * écrit aussi.
         */
        $users = Database::usersTable();
        $stmt  = $this->db->prepare("
            SELECT id, uuid, code_acces, nom, prenom, telephone, email, ville, pays
            FROM {$users}
            WHERE role = 'client'
              AND telephone IS NOT NULL
              AND REPLACE(REPLACE(REPLACE(REPLACE(telephone, ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?
            ORDER BY nom, prenom
            LIMIT 20
        ");
        $stmt->execute(['%' . $local . '%']);

        foreach ($stmt->fetchAll() as $row) {
            $cle = $this->local((string) $row['telephone']);

            // Un titulaire de compte l'emporte toujours sur une fiche
            // d'annuaire portant le même numéro : c'est lui qui reçoit le
            // colis dans son application.
            $lignes[$cle] = [
                'accountId' => $row['code_acces'] ?: $row['uuid'],
                'name'      => $this->fullName($row['prenom'], $row['nom']),
                'phone'     => $row['telephone'],
                'email'     => $row['email'],
                'city'      => $row['ville'],
                'country'   => $row['pays'],
                'source'    => 'compte',
                'rank'      => $cle === $local ? 0 : (str_starts_with($cle, $local) ? 1 : 2),
            ];
        }

        $resultats = array_values($lignes);
        usort($resultats, static fn (array $a, array $b): int => [$a['rank'], $a['name']] <=> [$b['rank'], $b['name']]);

        Response::ok(array_slice($resultats, 0, 20));
    }

    private function searchByName(string $requete): never
    {
        $like = '%' . $requete . '%';

        $stmt = $this->db->prepare('
            SELECT code, nom, prenom, telephone, email, ville, pays
            FROM cargo_clients
            WHERE nom LIKE ? OR prenom LIKE ?
            ORDER BY nom, prenom
            LIMIT 20
        ');
        $stmt->execute([$like, $like]);

        $resultats = array_map(fn (array $row): array => [
            'accountId' => $row['code'],
            'name'      => $this->fullName($row['prenom'], $row['nom']),
            'phone'     => $row['telephone'],
            'email'     => $row['email'],
            'city'      => $row['ville'],
            'country'   => $row['pays'],
            'source'    => 'annuaire',
        ], $stmt->fetchAll());

        Response::ok($resultats);
    }

    /* ═══════════════════════ Création ══════════════════════════════════ */

    /**
     * Ajoute un destinataire à l'annuaire.
     *
     * Appelé au fil de l'eau, pendant l'enregistrement d'un colis : le
     * client saisi une fois est retrouvable au colis suivant par son seul
     * numéro. Un écran séparé « créer un client » ne serait jamais utilisé
     * dans le rythme du comptoir.
     *
     * Un numéro déjà connu ne crée pas de doublon : la fiche existante est
     * renvoyée, complétée de ce qui manquait. Deux fiches pour un numéro
     * ramèneraient exactement le désordre que l'annuaire supprime.
     */
    public function store(): never
    {
        $user = Auth::requirePermission('parcel.create');

        $nom       = Validator::text(Request::input('nom', ''));
        $prenom    = Validator::text(Request::input('prenom', ''));
        $telephone = Validator::phone(Request::input('telephone', ''));
        $local     = $this->local($telephone);

        $erreurs = [];

        if ($nom === '' && $prenom === '') {
            $erreurs['nom'] = 'Le nom du destinataire est obligatoire.';
        }

        // Six chiffres : le plus court numéro national plausible. En dessous,
        // ce n'est pas un numéro, c'est une saisie interrompue — et elle
        // occuperait définitivement la place du vrai.
        if (strlen($local) < 6) {
            $erreurs['telephone'] = 'Numéro de téléphone incomplet.';
        }

        if ($erreurs !== []) {
            Response::invalid($erreurs);
        }

        $existant = $this->findByLocal($local);

        if ($existant !== null) {
            $this->completeMissing((int) $existant['id'], [
                'email' => Validator::email(Request::input('email', '')) ?: null,
                'ville' => Validator::text(Request::input('ville', '')) ?: null,
                'pays'  => Validator::text(Request::input('pays', '')) ?: null,
            ]);

            Response::ok($this->present($this->findByLocal($local)), 'Ce destinataire était déjà à l’annuaire.');
        }

        $code = $this->newCode();

        $stmt = $this->db->prepare('
            INSERT INTO cargo_clients
              (uuid, code, nom, prenom, telephone, telephone_local, email, ville, pays, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');

        try {
            $stmt->execute([
                Database::uuid4(),
                $code,
                $nom !== '' ? $nom : $prenom,
                $nom !== '' ? ($prenom ?: null) : null,
                $telephone,
                $local,
                Validator::email(Request::input('email', '')) ?: null,
                Validator::text(Request::input('ville', '')) ?: null,
                Validator::text(Request::input('pays', '')) ?: null,
                trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? '')),
            ]);
        } catch (Throwable) {
            // Deux agents ont enregistré le même client à la même seconde :
            // la contrainte d'unicité a tranché, et la fiche gagnante fait
            // parfaitement l'affaire.
            $deja = $this->findByLocal($local);

            if ($deja !== null) {
                Response::ok($this->present($deja), 'Ce destinataire était déjà à l’annuaire.');
            }

            Response::fail('annuaire', 'Ce destinataire n’a pas pu être enregistré.', 500);
        }

        $fiche = $this->findByLocal($local);

        ActivityLog::write('client', 'create', $code, $code,
            'Destinataire ' . $this->fullName($prenom, $nom) . ' ajouté à l’annuaire', $user);

        Response::created($this->present($fiche), 'Destinataire enregistré.');
    }

    private function findByLocal(string $local): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM cargo_clients WHERE telephone_local = ? LIMIT 1');
        $stmt->execute([$local]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Complète les champs vides d'une fiche existante.
     *
     * On n'ÉCRASE jamais une valeur déjà présente : la fiche a pu être
     * corrigée à la main, et un formulaire de colis rempli à la hâte ne doit
     * pas défaire cette correction. On ne fait que boucher les trous.
     */
    private function completeMissing(int $id, array $valeurs): void
    {
        $sets   = [];
        $params = [];

        foreach ($valeurs as $colonne => $valeur) {
            if ($valeur === null || $valeur === '') {
                continue;
            }

            $sets[]   = "{$colonne} = COALESCE(NULLIF({$colonne}, ''), ?)";
            $params[] = $valeur;
        }

        if ($sets === []) {
            return;
        }

        $params[] = $id;
        $this->db->prepare('UPDATE cargo_clients SET ' . implode(', ', $sets) . ' WHERE id = ?')
            ->execute($params);
    }

    /** Code lisible et dictable : CS-CLI-0007. */
    private function newCode(): string
    {
        $dernier = (int) $this->db->query("
            SELECT COALESCE(MAX(CAST(SUBSTRING(code, 8) AS UNSIGNED)), 0)
            FROM cargo_clients WHERE code LIKE 'CS-CLI-%'
        ")->fetchColumn();

        return sprintf('CS-CLI-%04d', $dernier + 1);
    }

    private function present(?array $row): ?array
    {
        if (!$row) {
            return null;
        }

        return [
            'accountId' => $row['code'],
            'name'      => $this->fullName($row['prenom'], $row['nom']),
            'phone'     => $row['telephone'],
            'email'     => $row['email'],
            'city'      => $row['ville'],
            'country'   => $row['pays'],
            'source'    => 'annuaire',
        ];
    }
}
