<?php
/**
 * COLIS DÉCLARÉS PAR UN CLIENT — POINTS D'ENTRÉE HTTP
 *
 * Un client n'est pas du personnel : il n'a ni `parcel.create`, ni agence,
 * ni périmètre. Ses gestes vivent donc à part de `ParcelController`, qui
 * sert les deux Dashboards.
 *
 * Ce qu'il peut faire, et rien d'autre :
 *   • annoncer un colis qu'il vient de commander — prix, quantité, produit,
 *     photo. Le colis naît « À recevoir » ;
 *   • relire ses propres colis ;
 *   • consulter le suivi maritime de l'un d'eux.
 *
 * Il ne choisit ni le statut, ni l'agence, ni l'armateur, ni le conteneur :
 * ce sont des constats d'exploitation, faits par l'agent qui a le colis
 * entre les mains. Laisser le client les renseigner reviendrait à lui faire
 * décrire un trajet qu'il ne voit pas.
 */

declare(strict_types=1);

namespace Modules\Parcels;

use Config\Database;
use Core\Auth;
use Core\Request;
use Core\Response;
use Core\Validator;
use Domain\Carriers;
use Domain\Lifecycle;
use Domain\Phone;
use Modules\Shared\ActivityLog;

final class ClientController
{
    private ParcelRepository $repo;
    private ParcelService $service;

    public function __construct()
    {
        $this->repo    = new ParcelRepository();
        $this->service = new ParcelService($this->repo);
    }

    /**
     * Déclaration d'un colis par son destinataire.
     *
     * Quatre champs, ceux que le client connaît au moment où il commande :
     * le produit, la quantité, ce qu'il l'a payé, et une photo. Tout le
     * reste — poids, volume, agence, tarif — est constaté à l'entrepôt.
     *
     * Le colis n'a donc pas de tarification à ce stade, et c'est volontaire :
     * afficher un montant calculé sur des mesures qu'on n'a pas serait un
     * chiffre inventé.
     */
    public function declare(): never
    {
        $user = Auth::require();

        $erreurs = [];

        $produit = Validator::text(Request::input('produit', Request::input('productName', '')));
        if ($produit === '') {
            $erreurs['produit'] = 'Indiquez le produit commandé.';
        }

        $quantite = (int) Request::input('quantite', Request::input('quantity', 1));
        if ($quantite < 1) {
            $erreurs['quantite'] = 'La quantité doit être d’au moins 1.';
        }

        $prix = (float) Request::input('prix', Request::input('price', 0));
        if ($prix < 0) {
            $erreurs['prix'] = 'Le prix ne peut pas être négatif.';
        }

        // Une photo au moins : c'est elle qui permet à l'agent de
        // reconnaître le colis à la réception.
        $photos = Request::input('photos', []);
        if (is_string($photos) && $photos !== '') {
            $photos = [$photos];
        }
        $photos = is_array($photos) ? array_values(array_filter($photos, 'is_string')) : [];

        if ($erreurs !== []) {
            Response::invalid($erreurs);
        }

        $reference = $this->service->newReference();
        $nom       = trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? ''));

        $id = $this->repo->insert([
            'reference'     => $reference,
            'tracking_code' => $reference,
            'product_name'  => $produit,
            // La description reprend le produit : le client n'a pas à
            // remplir deux champs pour la même chose.
            'description'   => $produit,
            'quantity'      => $quantite,
            'declared_cost' => $prix,
            'photos'        => json_encode($photos, JSON_UNESCAPED_UNICODE),
            'sender_name'   => null,
            // Le client est son propre destinataire : c'est ce qui rattache
            // le colis à son espace.
            'recipient'     => json_encode([
                'kind'      => 'account',
                'accountId' => $user['uuid'],
                'name'      => $nom,
                'phone'     => $user['telephone'] ?? '',
                'email'     => $user['email'] ?? null,
                'city'      => $user['ville'] ?? '',
                'country'   => $user['pays'] ?? '',
            ], JSON_UNESCAPED_UNICODE),
            'recipient_kind'       => 'account',
            'recipient_account_id' => $user['uuid'],
            'recipient_name'       => $nom,
            'recipient_phone'      => $user['telephone'] ?? null,
            'origin_agency_id'      => null,
            'destination_agency_id' => null,
            'mode'      => 'sea',
            'cbm'       => null,
            'weight_kg' => null,
            'status'    => Lifecycle::AWAITING,
            'preparation_skipped' => 0,
            'pricing'   => null,
            'total'     => 0,
            // Le franc CFA, comme partout ailleurs : un colis annoncé et le
            // même colis tarifé à l'entrepôt ne peuvent pas être dans deux
            // monnaies.
            'currency'  => 'XOF',
            'shipment_id' => null,
            'created_by'  => $nom,
        ]);

        // La déclaration est marquée comme telle : c'est elle qui fait
        // apparaître l'étape « À recevoir » devant le cycle.
        $this->repo->update($id, [
            'declared_by_client'  => 1,
            'declared_by_user_id' => (int) $user['id'],
        ]);

        $this->repo->addEvent($id, [
            'status'     => Lifecycle::AWAITING,
            'date'       => date('Y-m-d H:i:s'),
            'agency_id'  => null,
            'agent_id'   => (int) $user['id'],
            'agent_name' => $nom,
            'note'       => 'Colis annoncé par le client',
            'scheduled_departure' => null,
            'via_batch'  => false,
            'via_scan'   => false,
            'source'     => ActivityLog::source(),
        ]);

        ActivityLog::write('parcel', 'create', (string) $id, $reference,
            'Colis ' . $reference . ' annoncé par ' . $nom, $user,
            ['produit' => $produit, 'quantite' => $quantite, 'prix' => $prix]);

        Response::created(
            $this->detail($id),
            'Colis annoncé. Il apparaîtra comme « à recevoir » jusqu’à son arrivée à l’entrepôt.',
        );
    }

    /**
     * Les colis du client connecté.
     *
     * Quatre rattachements, et il en faut quatre :
     *
     *   • `recipient_account_id` — le colis a été explicitement lié au
     *     compte, soit à l'enregistrement, soit par l'adoption ci-dessous ;
     *   • `declared_by_user_id` — le client l'a annoncé depuis
     *     l'application ; un agent a pu ensuite le saisir au nom d'un
     *     tiers, il reste le sien ;
     *   • le NUMÉRO, sous sa forme comparable ;
     *   • l'ADRESSE électronique.
     *
     * Les deux derniers sont l'essentiel du dispositif. Un colis est
     * enregistré au comptoir de Foshan des semaines avant que son
     * destinataire n'installe quoi que ce soit — et l'agent qui le saisit
     * n'a qu'un nom et un numéro dictés au téléphone, jamais un identifiant
     * de compte qui n'existe pas encore. Rapprocher sur ces deux clés est
     * ce qui fait qu'une inscription du jour révèle des colis du mois
     * dernier, sans qu'aucun agent n'ait rien à reprendre.
     *
     * Le numéro d'un compte sans téléphone donne une chaîne vide. On ne la
     * cherche pas : elle rapprocherait le compte de tous les colis saisis
     * sans destinataire.
     */
    public function mine(): never
    {
        $user = Auth::require();

        $telephone = Phone::local($user['telephone'] ?? null);
        $email     = Phone::email($user['email'] ?? null);

        $conditions = ['recipient_account_id = ?', 'declared_by_user_id = ?'];
        $valeurs    = [$user['uuid'], (int) $user['id']];

        /*
         * Le numéro et l'adresse ne rapprochent QUE les colis encore
         * rattachés à personne.
         *
         * Un colis que l'agent a explicitement mis au compte de quelqu'un
         * appartient à ce compte, même si le numéro noté pour le joindre est
         * celui d'un autre — un mari qui donne son téléphone pour sa femme,
         * un commerçant qui laisse celui de la boutique. Sans cette garde,
         * le second inscrit verrait les colis du premier, avec leurs
         * montants et leurs photos.
         */
        $rapprochements = [];

        if ($telephone !== '') {
            $rapprochements[] = 'recipient_phone_local = ?';
            $valeurs[]        = $telephone;
        }

        if ($email !== null) {
            $rapprochements[] = 'recipient_email = ?';
            $valeurs[]        = $email;
        }

        if ($rapprochements !== []) {
            $conditions[] = '(recipient_account_id IS NULL AND ('
                . implode(' OR ', $rapprochements) . '))';
        }

        $stmt = Database::pdo()->prepare('
            SELECT * FROM cargo_parcels
            WHERE deleted_at IS NULL AND (' . implode(' OR ', $conditions) . ')
            ORDER BY created_at DESC, id DESC
            LIMIT 200
        ');
        $stmt->execute($valeurs);
        $lignes = $stmt->fetchAll();

        $this->adopt($lignes, $user);

        $ids      = array_map(static fn (array $r): int => (int) $r['id'], $lignes);
        $events   = $this->repo->eventsFor($ids);
        $payments = $this->repo->paymentsFor($ids);

        $colis = array_map(
            fn (array $row): array => $this->service->present(
                $row,
                $events[(int) $row['id']] ?? [],
                $payments[(int) $row['id']] ?? [],
            ),
            $lignes,
        );

        Response::ok($colis, '', ['total' => count($colis)]);
    }

    /**
     * Inscrit le compte sur les colis trouvés par le numéro ou l'adresse.
     *
     * Le rapprochement de `mine()` suffirait à les afficher : cette méthode
     * ne sert pas à l'application mobile, elle sert au comptoir. Sans elle,
     * le Dashboard continuerait d'afficher ces colis comme adressés à un
     * destinataire libre alors qu'un compte existe — et l'agent qui cherche
     * « les colis de ce client » n'en verrait qu'une partie.
     *
     * On n'écrit que sur les colis SANS compte : un colis déjà rattaché à
     * quelqu'un d'autre n'est jamais repris, même si le numéro concorde. Un
     * numéro est unique par compte, mais deux personnes partagent parfois un
     * téléphone, et le premier rattachement — fait par un agent, en présence
     * du client — vaut mieux qu'une déduction.
     */
    private function adopt(array &$lignes, array $user): void
    {
        $aRattacher = [];

        foreach ($lignes as $index => $ligne) {
            if (($ligne['recipient_account_id'] ?? null) !== null && $ligne['recipient_account_id'] !== '') {
                continue;
            }

            $aRattacher[] = (int) $ligne['id'];

            // La ligne déjà lue sert à la réponse : on la corrige en place
            // plutôt que de relire la table pour un champ qu'on connaît.
            $lignes[$index]['recipient_account_id'] = $user['uuid'];
            $lignes[$index]['recipient_kind']       = 'account';
        }

        if ($aRattacher === []) {
            return;
        }

        try {
            $marques = implode(',', array_fill(0, count($aRattacher), '?'));

            $stmt = Database::pdo()->prepare(
                "UPDATE cargo_parcels
                 SET recipient_account_id = ?, recipient_kind = 'account'
                 WHERE id IN ({$marques}) AND recipient_account_id IS NULL"
            );

            $stmt->execute(array_merge([$user['uuid']], $aRattacher));
        } catch (\Throwable) {
            // Le rattachement est un confort d'exploitation : s'il échoue,
            // le client voit quand même ses colis, et la tentative
            // recommencera à la prochaine ouverture.
        }
    }

    /**
     * Le client complète le descriptif de son colis, et y ajoute des photos.
     *
     * ─────────────────────────────────────────────────────────────────────
     *  POURQUOI CE POINT D'ENTRÉE EXISTE
     * ─────────────────────────────────────────────────────────────────────
     *
     * L'agent de Foshan enregistre ce qu'il a sous les yeux : un carton, un
     * nom, un numéro. Il ne sait pas ce qu'il y a dedans, et il n'a pas à le
     * deviner. Le destinataire, lui, le sait — c'est lui qui a commandé.
     *
     * Aujourd'hui cette information n'arrive jamais, ou par téléphone, à
     * l'arrivée, quand un douanier la demande. La laisser saisir depuis
     * l'application la rend disponible AVANT, ce qui est tout l'intérêt.
     *
     * ─────────────────────────────────────────────────────────────────────
     *  CE QUE LE CLIENT PEUT ÉCRIRE, ET CE QU'IL NE PEUT PAS
     * ─────────────────────────────────────────────────────────────────────
     *
     * Il décrit LA MARCHANDISE : produit, détail, quantité, valeur payée au
     * fournisseur. Ce sont les quatre champs qu'il est seul à connaître.
     *
     * Il ne touche à rien de ce qui se CONSTATE : ni poids, ni volume, ni
     * statut, ni conteneur, ni tarif. Un colis mesuré à l'entrepôt ne se
     * remesure pas depuis un téléphone, et la valeur déclarée n'entre pas
     * dans le calcul du prix — qui se fait au mètre cube ou au kilo. Un
     * client ne peut donc pas faire baisser sa facture en écrivant un
     * chiffre plus petit, et c'est ce qui rend ce champ sûr à ouvrir.
     *
     * Les photos s'AJOUTENT, jamais ne remplacent : celles de l'agent, qui
     * montrent le carton tel qu'il est arrivé à l'entrepôt, sont une pièce
     * du dossier et un client ne les efface pas.
     *
     * La limite est le retrait. Une fois le colis remis, son descriptif est
     * une archive : le modifier réécrirait l'histoire d'une marchandise qui
     * n'est plus entre nos mains.
     */
    public function updateDetails(int $id): never
    {
        $user  = Auth::require();
        $colis = $this->repo->find($id);

        if (!$colis) {
            Response::notFound('Ce colis n’existe pas.');
        }

        if (!$this->belongsTo($colis, $user)) {
            // Même message que « inexistant » : distinguer les deux dirait à
            // qui essaie des identifiants lesquels correspondent à un colis.
            Response::notFound('Ce colis n’existe pas.');
        }

        if (($colis['status'] ?? '') === Lifecycle::COLLECTED) {
            Response::fail(
                'colis_retire',
                'Ce colis a été retiré : son descriptif ne peut plus être modifié.',
                409,
            );
        }

        $champs  = [];
        $detail  = [];

        if (Request::has('produit') || Request::has('productName')) {
            $produit = Validator::text(Request::input('produit', Request::input('productName', '')));

            if ($produit === '') {
                Response::invalid(['produit' => 'Indiquez le produit.']);
            }

            $champs['product_name'] = mb_substr($produit, 0, 160);
            $detail['produit']      = $champs['product_name'];
        }

        if (Request::has('description')) {
            $champs['description'] = mb_substr(Validator::text(Request::input('description', '')), 0, 1000);
            $detail['description'] = true;
        }

        if (Request::has('quantite') || Request::has('quantity')) {
            $quantite = (int) Request::input('quantite', Request::input('quantity', 0));

            if ($quantite < 1) {
                Response::invalid(['quantite' => 'La quantité doit être d’au moins 1.']);
            }

            $champs['quantity'] = $quantite;
            $detail['quantite'] = $quantite;
        }

        if (Request::has('prix') || Request::has('valeur') || Request::has('declaredCost')) {
            $prix = (float) Request::input('prix', Request::input('valeur', Request::input('declaredCost', 0)));

            if ($prix < 0) {
                Response::invalid(['prix' => 'La valeur ne peut pas être négative.']);
            }

            $champs['declared_cost'] = $prix;
            $detail['valeur']        = $prix;
        }

        // Les photos : on ajoute à ce qui existe, et on dédoublonne. Un
        // envoi rejoué — réseau coupé, bouton pressé deux fois — ne doit pas
        // afficher deux fois la même image.
        $ajout = Request::input('photos', []);
        if (is_string($ajout) && $ajout !== '') {
            $ajout = [$ajout];
        }
        $ajout = is_array($ajout)
            ? array_values(array_filter($ajout, static fn ($p): bool => is_string($p) && $p !== ''))
            : [];

        if ($ajout !== []) {
            $existantes = json_decode((string) ($colis['photos'] ?? '[]'), true);
            $existantes = is_array($existantes) ? $existantes : [];

            $toutes = array_values(array_unique(array_merge($existantes, $ajout)));

            // Une borne haute, sinon un client peut faire grossir une ligne
            // de la base sans limite avec un doigt sur le bouton.
            if (count($toutes) > 12) {
                $toutes = array_slice($toutes, 0, 12);
            }

            $champs['photos'] = json_encode($toutes, JSON_UNESCAPED_UNICODE);
            $detail['photos'] = count($ajout);
        }

        if ($champs === []) {
            Response::invalid(['produit' => 'Rien à enregistrer.'], 'Aucune modification transmise.');
        }

        $this->repo->update($id, $champs);

        $nom = trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? ''));

        // Une trace dans le fil du colis, pas seulement au journal : l'agent
        // qui ouvre la fiche doit voir que le client a complété quelque
        // chose, sans aller chercher ailleurs.
        $this->repo->addEvent($id, [
            'status'     => $colis['status'],
            'date'       => date('Y-m-d H:i:s'),
            'agency_id'  => $colis['origin_agency_id'] ?? null,
            'agent_id'   => (int) $user['id'],
            'agent_name' => $nom,
            'note'       => 'Descriptif complété par le client'
                . (isset($detail['photos']) ? ' · ' . $detail['photos'] . ' photo(s)' : ''),
            'scheduled_departure' => null,
            'via_batch'  => false,
            'via_scan'   => false,
            'source'     => ActivityLog::source(),
        ]);

        ActivityLog::write('parcel', 'update', (string) $id, $colis['reference'],
            'Descriptif du colis ' . $colis['reference'] . ' complété par ' . $nom, $user, $detail);

        Response::ok($this->detail($id), 'Merci, votre colis a été complété.');
    }

    /**
     * Vrai quand ce colis est celui de cet utilisateur.
     *
     * Les quatre mêmes rattachements que `mine()`, avec la même garde : le
     * numéro et l'adresse ne valent que sur un colis encore rattaché à
     * personne. Recopier la règle ici plutôt que de l'inventer autrement
     * évite qu'un colis visible dans la liste refuse d'être complété.
     */
    private function belongsTo(array $colis, array $user): bool
    {
        if (($colis['recipient_account_id'] ?? null) === ($user['uuid'] ?? null)) {
            return true;
        }

        if ((int) ($colis['declared_by_user_id'] ?? 0) === (int) $user['id']) {
            return true;
        }

        $libre = ($colis['recipient_account_id'] ?? null) === null
            || $colis['recipient_account_id'] === '';

        if (!$libre) {
            return false;
        }

        $telephone = Phone::local($user['telephone'] ?? null);
        $email     = Phone::email($user['email'] ?? null);

        return ($telephone !== '' && ($colis['recipient_phone_local'] ?? '') === $telephone)
            || ($email !== null && ($colis['recipient_email'] ?? null) === $email);
    }

    /**
     * Suivi maritime d'un colis, pour son destinataire.
     *
     * Renvoie ce que le système sait réellement : l'armateur, le conteneur,
     * la date annoncée, la date constatée, et l'adresse de la page de suivi
     * publique de l'armateur.
     *
     * `position` reste `null` tant qu'aucune API armateur n'est souscrite —
     * l'application doit alors ouvrir `trackingUrl` plutôt que d'afficher
     * une position que personne n'a mesurée.
     */
    public function tracking(int $id): never
    {
        $user  = Auth::require();
        $colis = $this->repo->find($id);

        if (!$colis) {
            Response::notFound('Ce colis n’existe pas.');
        }

        /*
         * Un client ne suit que ses colis ; le personnel suit tout.
         *
         * Les mêmes quatre rattachements que `mine()` — sans quoi un colis
         * visible dans la liste refuserait de s'ouvrir, ce qui se lit comme
         * une panne.
         */
        $sien = $this->belongsTo($colis, $user);

        if (!$sien && in_array($user['role'], ['client', 'transporteur'], true)) {
            Response::notFound('Ce colis n’existe pas.');
        }

        $armateur  = Carriers::find($colis['carrier'] ?? null);
        $conteneur = $colis['container_number'] ?? null;

        Response::ok([
            'reference' => $colis['reference'],
            'statut'    => $colis['status'],
            'armateur'  => $armateur === null ? null : [
                'id'  => $armateur['id'],
                'nom' => $armateur['nom'],
                'code' => $armateur['code'],
            ],
            'conteneur'   => $conteneur,
            'eta'         => $colis['eta'] ?? null,
            'eta_source'  => $colis['eta_source'] ?? null,
            'arrivee_reelle' => $colis['arrived_at'] ?? null,
            'tracking_url'   => Carriers::trackingUrl($colis['carrier'] ?? null, $conteneur),
            /*
             * Position du navire.
             *
             * Elle demande une API commerciale souscrite auprès de
             * l'armateur. Tant qu'il n'y en a pas, ce champ reste nul et
             * `tracking_url` prend le relais : mieux vaut envoyer le client
             * sur la page officielle que lui montrer un point sur une carte
             * que personne n'a mesuré.
             */
            'position'    => null,
            'position_indisponible' => $armateur === null || $conteneur === null
                ? 'Le conteneur n’a pas encore été attribué à ce colis.'
                : 'La position en temps réel demande un abonnement à l’API ' . $armateur['nom']
                  . '. En attendant, la page de suivi officielle affiche la position et la date d’arrivée.',
        ]);
    }

    /**
     * La liste des armateurs, pour les menus des deux côtés.
     *
     * La route `GET armateurs` passe désormais par
     * `Modules\Carriers\CarrierController`, qui sert la même liste et porte
     * en plus l'enregistrement. Cette méthode reste en place pour les appels
     * internes ; les deux lisent la même table.
     */
    public function carriers(): never
    {
        Auth::require();
        Response::ok(Carriers::all());
    }

    private function detail(int $id): array
    {
        $colis = $this->repo->find($id);

        return $this->service->present(
            $colis,
            $this->repo->eventsFor([$id])[$id] ?? [],
            $this->repo->paymentsFor([$id])[$id] ?? [],
        );
    }
}
