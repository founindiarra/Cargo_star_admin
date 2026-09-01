<?php
/**
 * RÉCLAMATIONS — CE QUI SE PASSE QUAND ÇA SE PASSE MAL
 *
 * Aujourd'hui, un client dont le carton arrive ouvert appelle l'agence. Ce
 * qu'il dit vit dans la mémoire de la personne qui a décroché. S'il rappelle
 * le lendemain, il recommence ; si cette personne est en congé, il
 * recommence aussi ; et personne au siège ne sait combien de cartons sont
 * arrivés ouverts ce mois-ci.
 *
 * Une réclamation écrite change trois choses, et rien d'autre :
 *
 *   • **elle est horodatée**, avec les mots du client, jamais reformulés ;
 *   • **elle a un état** que le client consulte sans rappeler ;
 *   • **elle se compte**, ce qui rend visible ce qui se répète.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Deux publics, deux jeux de gestes, dans un seul fichier parce que ce sont
 * les deux moitiés de la même conversation :
 *
 *   CLIENT     dépose, relit les siennes, répond une fois.
 *   PERSONNEL  lit la file, répond, change l'état.
 *
 * Ce qu'un client ne peut PAS faire, et pourquoi : changer l'état de sa
 * propre réclamation. « Résolu » est un constat de l'agence, pas une
 * opinion — sans quoi la statistique qu'on vient de créer ne vaut rien.
 * Il peut en revanche la retirer tant que personne n'y a touché : une
 * réclamation déposée par erreur ne doit pas encombrer la file.
 */

declare(strict_types=1);

namespace Modules\Claims;

use Config\Database;
use Core\Auth;
use Core\Request;
use Core\Response;
use Core\Validator;
use Domain\Lifecycle;
use Modules\Shared\ActivityLog;
use PDO;
use Throwable;

final class ClaimController
{
    /**
     * Les motifs, fermés volontairement.
     *
     * Un champ libre donnerait quarante formulations de la même chose et
     * aucun compte possible. La liste est courte parce qu'elle sert à
     * TRIER la file, pas à décrire le problème — c'est le rôle du message.
     *
     *   damaged   le colis est abîmé, ouvert, mouillé
     *   missing   il manque des articles, ou le colis entier
     *   delay     il devait être là, il n'y est pas
     *   billing   le montant est contesté
     *   wrong     ce n'est pas le bon colis
     *   other     tout le reste, y compris ce à quoi on n'a pas pensé
     */
    public const SUBJECTS = ['damaged', 'missing', 'delay', 'billing', 'wrong', 'other'];

    /**
     * Les états, dans l'ordre où ils se succèdent.
     *
     *   open        déposée, personne ne l'a encore ouverte
     *   in_progress quelqu'un s'en occupe — c'est ce que le client veut voir
     *   resolved    réglée, avec une réponse
     *   rejected    refusée, avec une réponse : un refus sans motif écrit
     *               est une réclamation qui reviendra par téléphone
     *   withdrawn   retirée par le client lui-même
     */
    public const STATUSES = ['open', 'in_progress', 'resolved', 'rejected', 'withdrawn'];

    /** États où le client peut encore retirer sa réclamation. */
    private const WITHDRAWABLE = ['open'];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::pdo();
    }

    /* ═══════════════════════ Côté client ═══════════════════════════════ */

    /**
     * Dépôt d'une réclamation.
     *
     * Le colis est facultatif, et c'est un choix : un client qui n'a pas sa
     * référence sous les yeux doit pouvoir réclamer quand même. Une
     * référence inconnue n'est pas refusée non plus — elle est conservée
     * telle qu'il l'a tapée, et l'agent verra que le colis n'a pas été
     * retrouvé. Refuser ici renverrait le client au téléphone, ce que tout
     * ceci cherche précisément à éviter.
     */
    public function store(): never
    {
        $user = Auth::require();

        $erreurs = [];

        $message = Validator::text(Request::input('message', ''));
        if (mb_strlen($message) < 10) {
            $erreurs['message'] = 'Décrivez le problème en quelques mots (10 caractères au moins).';
        }

        $subject = (string) Request::input('sujet', Request::input('subject', 'other'));
        if (!in_array($subject, self::SUBJECTS, true)) {
            $subject = 'other';
        }

        $photos = Request::input('photos', []);
        if (is_string($photos) && $photos !== '') {
            $photos = [$photos];
        }
        $photos = is_array($photos)
            ? array_values(array_filter($photos, static fn ($p): bool => is_string($p) && $p !== ''))
            : [];

        if ($erreurs !== []) {
            Response::invalid($erreurs);
        }

        // Le colis, quand le client en donne un.
        $referenceColis = Validator::text(Request::input('colis', Request::input('reference', '')));
        $colis = $referenceColis === '' ? null : $this->findParcel($referenceColis, $user);

        $nom = trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? ''));
        $reference = $this->newReference();

        $stmt = $this->db->prepare('
            INSERT INTO cargo_claims
              (uuid, reference, parcel_id, parcel_reference,
               user_id, user_uuid, user_name, user_phone, user_email,
               subject, message, photos, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');

        $stmt->execute([
            Database::uuid4(),
            $reference,
            $colis['id'] ?? null,
            // La référence tapée est gardée même si le colis reste
            // introuvable : c'est la seule piste pour le retrouver.
            $colis['reference'] ?? ($referenceColis === '' ? null : $referenceColis),
            (int) $user['id'],
            $user['uuid'] ?? null,
            $nom,
            $user['telephone'] ?? null,
            $user['email'] ?? null,
            $subject,
            $message,
            json_encode($photos, JSON_UNESCAPED_UNICODE),
            'open',
        ]);

        $id = (int) $this->db->lastInsertId();

        ActivityLog::write('claim', 'create', (string) $id, $reference,
            'Réclamation ' . $reference . ' déposée par ' . $nom, $user,
            ['sujet' => $subject, 'colis' => $colis['reference'] ?? $referenceColis]);

        Response::created(
            $this->present($this->find($id), false),
            'Réclamation enregistrée. Vous serez informé dès qu’elle sera traitée.',
        );
    }

    /** Les réclamations du client connecté, de la plus récente à la plus ancienne. */
    public function mine(): never
    {
        $user = Auth::require();

        $stmt = $this->db->prepare('
            SELECT * FROM cargo_claims WHERE user_id = ?
            ORDER BY created_at DESC, id DESC LIMIT 100
        ');
        $stmt->execute([(int) $user['id']]);

        $liste = array_map(fn (array $r): array => $this->present($r, false), $stmt->fetchAll());

        Response::ok($liste, '', ['total' => count($liste)]);
    }

    /**
     * Retrait par le client.
     *
     * Uniquement tant qu'elle est encore `open` : une fois qu'un agent s'en
     * est saisi, elle appartient à la conversation et disparaître ne serait
     * pas honnête vis-à-vis du travail déjà fait. On marque `withdrawn`
     * plutôt que d'effacer, pour la même raison qu'ailleurs — un motif de
     * réclamation qui s'évapore est un motif qu'on ne comptera jamais.
     */
    public function withdraw(int $id): never
    {
        $user  = Auth::require();
        $fiche = $this->find($id);

        if (!$fiche || (int) $fiche['user_id'] !== (int) $user['id']) {
            Response::notFound('Cette réclamation n’existe pas.');
        }

        if (!in_array($fiche['status'], self::WITHDRAWABLE, true)) {
            Response::fail(
                'deja_traitee',
                'Cette réclamation est déjà prise en charge : contactez l’agence pour la clôturer.',
                409,
            );
        }

        $this->db->prepare("UPDATE cargo_claims SET status = 'withdrawn', closed_at = NOW() WHERE id = ?")
            ->execute([$id]);

        ActivityLog::write('claim', 'withdraw', (string) $id, $fiche['reference'],
            'Réclamation ' . $fiche['reference'] . ' retirée par le client', $user);

        Response::ok($this->present($this->find($id), false), 'Réclamation retirée.');
    }

    /* ═══════════════════════ Côté comptoir ═════════════════════════════ */

    /**
     * La file des réclamations.
     *
     * Triée par état puis par ancienneté : les ouvertes d'abord, la plus
     * vieille en tête. C'est l'ordre dans lequel on veut les traiter, et
     * l'ordre dans lequel on veut les voir en arrivant le matin — une
     * réclamation qui dort depuis huit jours doit crever l'écran.
     */
    public function index(): never
    {
        Auth::requirePermission('claim.view');

        $conditions = [];
        $valeurs    = [];

        $statut = (string) Request::query('statut', '');
        if ($statut !== '' && in_array($statut, self::STATUSES, true)) {
            $conditions[] = 'status = ?';
            $valeurs[]    = $statut;
        }

        $sujet = (string) Request::query('sujet', '');
        if ($sujet !== '' && in_array($sujet, self::SUBJECTS, true)) {
            $conditions[] = 'subject = ?';
            $valeurs[]    = $sujet;
        }

        $recherche = trim((string) Request::query('recherche', ''));
        if ($recherche !== '') {
            $conditions[] = '(reference LIKE ? OR parcel_reference LIKE ? OR user_name LIKE ? OR user_phone LIKE ?)';
            $motif = '%' . $recherche . '%';
            array_push($valeurs, $motif, $motif, $motif, $motif);
        }

        $ou = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);

        $stmt = $this->db->prepare("
            SELECT * FROM cargo_claims{$ou}
            ORDER BY
              CASE status
                WHEN 'open' THEN 0
                WHEN 'in_progress' THEN 1
                ELSE 2
              END,
              created_at ASC, id ASC
            LIMIT 300
        ");
        $stmt->execute($valeurs);

        $liste = array_map(fn (array $r): array => $this->present($r, true), $stmt->fetchAll());

        Response::ok($liste, '', [
            'total'    => count($liste),
            'ouvertes' => $this->countOpen(),
            'sujets'   => self::SUBJECTS,
            'statuts'  => self::STATUSES,
        ]);
    }

    public function show(int $id): never
    {
        Auth::requirePermission('claim.view');

        $fiche = $this->find($id);
        if (!$fiche) {
            Response::notFound('Cette réclamation n’existe pas.');
        }

        Response::ok($this->present($fiche, true));
    }

    /**
     * Réponse et changement d'état.
     *
     * Les deux vont ensemble et c'est délibéré : clore une réclamation sans
     * écrire pourquoi, c'est la renvoyer au téléphone dès le lendemain. Une
     * clôture — `resolved` ou `rejected` — exige donc une réponse, ici ou
     * dans un échange précédent.
     */
    public function update(int $id): never
    {
        $user  = Auth::requirePermission('claim.reply');
        $fiche = $this->find($id);

        if (!$fiche) {
            Response::notFound('Cette réclamation n’existe pas.');
        }

        $champs  = [];
        $valeurs = [];

        $reponse = Validator::text(Request::input('reponse', Request::input('response', '')));
        if ($reponse !== '') {
            $champs[]  = 'response = ?';
            $valeurs[] = $reponse;
            $champs[]  = 'responded_by = ?';
            $valeurs[] = trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? ''));
            $champs[]  = 'responded_at = NOW()';
        }

        $statut = (string) Request::input('statut', Request::input('status', ''));

        if ($statut !== '') {
            if (!in_array($statut, self::STATUSES, true) || $statut === 'withdrawn') {
                Response::invalid(
                    ['statut' => 'État inconnu.'],
                    'Les états possibles sont : ' . implode(', ', array_diff(self::STATUSES, ['withdrawn'])) . '.',
                );
            }

            // Une clôture sans un mot n'en est pas une.
            $cloture   = in_array($statut, ['resolved', 'rejected'], true);
            $motDejaDit = $reponse !== '' || trim((string) ($fiche['response'] ?? '')) !== '';

            if ($cloture && !$motDejaDit) {
                Response::invalid(
                    ['reponse' => 'Écrivez la réponse faite au client avant de clore.'],
                    'Une réclamation ne se clôt pas sans réponse.',
                );
            }

            $champs[]  = 'status = ?';
            $valeurs[] = $statut;
            $champs[]  = 'closed_at = ' . ($cloture ? 'NOW()' : 'NULL');
        }

        if ($champs === []) {
            Response::invalid(['reponse' => 'Rien à enregistrer.'], 'Écrivez une réponse ou changez l’état.');
        }

        $valeurs[] = $id;
        $this->db->prepare('UPDATE cargo_claims SET ' . implode(', ', $champs) . ' WHERE id = ?')
            ->execute($valeurs);

        ActivityLog::write('claim', 'update', (string) $id, $fiche['reference'],
            'Réclamation ' . $fiche['reference'] . ' mise à jour', $user,
            ['statut' => $statut ?: $fiche['status'], 'repondu' => $reponse !== '']);

        Response::ok($this->present($this->find($id), true), 'Réclamation mise à jour.');
    }

    /* ═══════════════════════ Interne ═══════════════════════════════════ */

    private function find(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM cargo_claims WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Le colis visé, s'il appartient bien au réclamant.
     *
     * Un client ne réclame que sur ses propres colis. Une référence qui
     * n'est pas la sienne n'est pas une erreur bruyante : le colis reste
     * simplement non rattaché, et la réclamation part quand même avec la
     * référence tapée. Dire « ce colis n'est pas à vous » confirmerait au
     * passage l'existence d'une référence à qui la devine.
     */
    private function findParcel(string $reference, array $user): ?array
    {
        $stmt = $this->db->prepare('
            SELECT id, reference, recipient_account_id, declared_by_user_id
            FROM cargo_parcels
            WHERE reference = ? AND deleted_at IS NULL
            LIMIT 1
        ');
        $stmt->execute([strtoupper(trim($reference))]);
        $colis = $stmt->fetch();

        if (!$colis) {
            return null;
        }

        $sien = ($colis['recipient_account_id'] ?? null) === ($user['uuid'] ?? null)
            || (int) ($colis['declared_by_user_id'] ?? 0) === (int) $user['id'];

        return $sien ? $colis : null;
    }

    /** Référence lisible : RC pour « réclamation », le reste comme un colis. */
    private function newReference(): string
    {
        for ($essai = 0; $essai < 12; $essai++) {
            $reference = 'RC' . substr(Lifecycle::makeReference(), 2);

            $stmt = $this->db->prepare('SELECT 1 FROM cargo_claims WHERE reference = ? LIMIT 1');
            $stmt->execute([$reference]);

            if (!$stmt->fetch()) {
                return $reference;
            }
        }

        return 'RC-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
    }

    private function countOpen(): int
    {
        try {
            return (int) $this->db
                ->query("SELECT COUNT(*) FROM cargo_claims WHERE status IN ('open','in_progress')")
                ->fetchColumn();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Une réclamation, en JSON.
     *
     * `$comptoir` décide de ce qui sort : le client n'a pas besoin de son
     * propre numéro de téléphone, et le lui renvoyer n'ajoute rien. Le
     * personnel, lui, en a besoin — c'est par là qu'il rappelle.
     */
    private function present(array $r, bool $comptoir): array
    {
        $photos = json_decode((string) ($r['photos'] ?? '[]'), true);

        $fiche = [
            'id'        => (string) $r['id'],
            'reference' => $r['reference'],
            'subject'   => $r['subject'],
            'message'   => $r['message'],
            'photos'    => is_array($photos) ? $photos : [],
            'status'    => $r['status'],
            'parcelId'        => $r['parcel_id'] === null ? null : (string) $r['parcel_id'],
            'parcelReference' => $r['parcel_reference'],
            'response'    => $r['response'],
            'respondedBy' => $r['responded_by'],
            'respondedAt' => $r['responded_at'],
            'closedAt'    => $r['closed_at'],
            'createdAt'   => $r['created_at'],
            'updatedAt'   => $r['updated_at'],
        ];

        if ($comptoir) {
            $fiche['client'] = [
                'id'    => $r['user_id'] === null ? null : (string) $r['user_id'],
                'uuid'  => $r['user_uuid'],
                'name'  => $r['user_name'],
                'phone' => $r['user_phone'],
                'email' => $r['user_email'],
            ];
        }

        return $fiche;
    }
}
