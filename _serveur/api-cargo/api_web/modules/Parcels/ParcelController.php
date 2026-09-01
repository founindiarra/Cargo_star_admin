<?php
/**
 * COLIS — POINTS D'ENTRÉE HTTP
 *
 * Les mêmes routes servent le Dashboard Admin Web et le Dashboard Admin de
 * l'application Mobile. Il n'y a pas de variante « web » et de variante
 * « mobile » : ce sont les mêmes lignes, les mêmes règles et les mêmes
 * garde-fous, quelle que soit l'interface qui appelle.
 *
 * Les permissions sont celles du registre CARGO STAR (`domain/Roles.php`) :
 *   parcel.create   enregistrer un colis
 *   parcel.edit     modifier ses informations
 *   status.<étape>  poser une étape du cycle — une permission par étape
 *   payment.record  encaisser
 *   pricing.edit    remise ou prix forcé
 *   scope.all       voir au-delà de son agence
 *
 * La suppression existe depuis, sous une permission dédiée — `parcel.delete`,
 * qui n'est pas accordée d'office à un agent : supprimer n'est pas corriger.
 * Elle MARQUE le colis plutôt que de l'effacer ; voir `destroy()`.
 */

declare(strict_types=1);

namespace Modules\Parcels;

use Config\Database;
use Core\Auth;
use Core\Request;
use Core\Response;
use Core\Validator;
use Domain\Agencies;
use Domain\Carriers;
use Domain\Lifecycle;
use Domain\Roles;
use Modules\Shared\ActivityLog;
use Modules\Tariffs\TariffRepository;

final class ParcelController
{
    private ParcelRepository $repo;
    private ParcelService $service;

    public function __construct()
    {
        $this->repo    = new ParcelRepository();
        $this->service = new ParcelService($this->repo);
    }

    /**
     * Périmètre de la session.
     *
     * `null` signifie « aucune restriction » — c'est plus honnête que de
     * rendre la liste complète des agences, car l'appelant sait alors qu'il
     * n'a rien à filtrer.
     */
    private function scopeOf(array $user): ?array
    {
        if (Roles::can($user, 'scope.all')) {
            return null;
        }

        $agence = $user['agence'] ?? '';

        // Un agent sans agence ne voit rien plutôt que tout : le contraire
        // serait une fuite silencieuse.
        return $agence === '' ? [] : [$agence];
    }

    /** Vérifie qu'un colis est dans le périmètre de la session. */
    private function reachable(array $colis, ?array $scope): bool
    {
        if ($scope === null) {
            return true;
        }

        return in_array($colis['origin_agency_id'], $scope, true)
            || in_array($colis['destination_agency_id'], $scope, true);
    }

    private function nameOf(array $user): string
    {
        return trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? ''));
    }

    /* ═══════════════════════ Lecture ═══════════════════════════════════ */

    public function index(): never
    {
        $user  = Auth::require();
        $scope = $this->scopeOf($user);

        $page = $this->repo->paginate([
            'search'     => Request::query('search'),
            'statut'     => Request::query('statut'),
            'mode'       => Request::query('mode'),
            'agence'     => Request::query('agence'),
            'paiement'   => Request::query('paiement'),
            'expedition' => Request::query('expedition'),
            // « sans_conteneur=1 » ouvre la file de l'empotage.
            'sans_conteneur' => Request::query('sans_conteneur'),
            'sort'       => Request::query('sort', 'recent'),
            'page'       => Request::query('page', 1),
            'per_page'   => Request::query('per_page', 50),
        ], $scope);

        $colis = array_map(
            fn (array $row): array => $this->service->present(
                $row,
                $page['events'][(int) $row['id']] ?? [],
                $page['payments'][(int) $row['id']] ?? [],
            ),
            $page['rows'],
        );

        Response::ok($colis, '', [
            'pagination' => [
                'total'    => $page['total'],
                'page'     => $page['page'],
                'per_page' => $page['per_page'],
                'pages'    => max(1, (int) ceil($page['total'] / $page['per_page'])),
            ],
            // Les compteurs voyagent avec la liste : les deux Dashboards les
            // affichent en en-tête, et un second aller-retour pour cela
            // serait du gaspillage.
            'stats' => $this->repo->stats($scope),
            'scope' => $scope === null ? 'all' : $scope,
        ]);
    }

    public function stats(): never
    {
        $user = Auth::require();
        Response::ok($this->repo->stats($this->scopeOf($user)));
    }

    public function show(int $id): never
    {
        $user  = Auth::require();
        $colis = $this->repo->find($id);

        if (!$colis || !$this->reachable($colis, $this->scopeOf($user))) {
            Response::notFound('Ce colis n’existe pas.');
        }

        Response::ok($this->detail($colis));
    }

    /**
     * Recherche par référence ou code de suivi — ce que rend un scan de QR
     * Code, des deux côtés.
     */
    public function lookup(): never
    {
        $user      = Auth::require();
        $reference = Validator::text(Request::query('reference', Request::input('reference', '')));

        if ($reference === '') {
            Response::invalid(['reference' => 'Indiquez une référence ou un code de suivi.']);
        }

        $colis = $this->repo->findByReference($reference);

        if (!$colis || !$this->reachable($colis, $this->scopeOf($user))) {
            Response::notFound('Aucun colis ne porte cette référence.');
        }

        Response::ok($this->detail($colis));
    }

    /** Le colis complet, étapes et règlements compris. */
    private function detail(array $colis): array
    {
        $id = (int) $colis['id'];

        return $this->service->present(
            $colis,
            $this->repo->eventsFor([$id])[$id] ?? [],
            $this->repo->paymentsFor([$id])[$id] ?? [],
        );
    }

    /* ═══════════════════════ Création ══════════════════════════════════ */

    public function store(): never
    {
        $user   = Auth::requirePermission('parcel.create');
        $entree = Request::body();

        [$erreurs, $propre] = $this->service->validate($entree, true);

        $mode    = $propre['mode'] ?? 'sea';
        $mesure  = $this->service->measureFor($mode, $propre['cbm'] ?? null, $propre['weight_kg'] ?? null);

        if ($mesure === null) {
            $champ = Lifecycle::unitFor($mode) === 'kg' ? 'weightKg' : 'cbm';
            $erreurs[$champ] = Lifecycle::unitFor($mode) === 'kg'
                ? 'Le poids est obligatoire pour un envoi aérien.'
                : 'Le volume en CBM est obligatoire pour un envoi maritime ou groupé.';
        }

        // Un agent n'enregistre que depuis son agence : lui laisser choisir
        // une agence de départ quelconque contournerait le cloisonnement.
        $scope = $this->scopeOf($user);
        if ($scope !== null && !in_array($propre['origin_agency_id'] ?? '', $scope, true)) {
            $erreurs['originAgencyId'] = 'Vous ne pouvez enregistrer un colis que depuis votre agence.';
        }

        if ($erreurs !== []) {
            Response::invalid($erreurs);
        }

        /*
         * Le conteneur vient de l'EXPÉDITION, pas d'une saisie.
         *
         * L'agent choisit un conteneur ouvert dans la liste ; l'armateur, le
         * numéro et la date de départ en découlent. Les faire ressaisir
         * colis par colis garantissait qu'un chiffre finirait par sauter, et
         * qu'un carton partirait avec un numéro qui n'est celui d'aucun
         * conteneur réel.
         *
         * Une saisie directe reste acceptée — un colis peut être rattaché à
         * un conteneur qu'on n'a pas encore créé — mais l'expédition
         * l'emporte quand les deux sont fournies.
         */
        if (!empty($propre['shipment_id'])) {
            $expedition = $this->shipmentOf($propre['shipment_id']);

            if ($expedition === null) {
                Response::invalid(['shipmentId' => 'Cette expédition n’existe pas.']);
            }

            if (!in_array($expedition['status'], ['preparation', 'received'], true)) {
                Response::invalid(['shipmentId' => 'Ce conteneur est déjà parti : choisissez-en un autre.']);
            }

            $propre['carrier']          = $expedition['carrier'];
            $propre['container_number'] = $expedition['container_number'];
            $propre['etd']              = $expedition['etd'] ?? null;
        }

        $tarifs    = (new TariffRepository())->current();
        $transfert = (float) ($propre['transfer_fee'] ?? 0);
        // Le tarif négocié vit dans la tarification, pas dans une colonne :
        // il n'a de sens qu'avec le calcul qu'il a produit.
        $negocie   = $propre['unit_rate_override'] ?? null;
        unset($propre['unit_rate_override']);

        $pricing = Lifecycle::price(
            $mode, $mesure, $tarifs, null, null, $this->nameOf($user), $transfert, $negocie,
        );

        $reference = $this->service->newReference();
        $saute     = (bool) ($propre['preparation_skipped'] ?? 0);
        $statut    = $saute ? Lifecycle::FIRST_MANDATORY : 'preparation';

        $id = $this->repo->insert([
            'reference'     => $reference,
            // Le code de suivi est la référence : un destinataire avec
            // compte retrouve son colis dans son espace, un destinataire
            // sans compte le suit avec ce même code.
            'tracking_code' => $reference,
            'product_name'  => $propre['product_name'] ?? null,
            'description'   => $propre['description'],
            'quantity'      => $propre['quantity'] ?? 1,
            'declared_cost' => $propre['declared_cost'] ?? 0,
            'photos'        => $propre['photos'] ?? '[]',
            'sender_name'   => $propre['sender_name'] ?? null,
            'recipient'     => $propre['recipient'] ?? null,
            'recipient_kind' => $propre['recipient_kind'] ?? 'guest',
            'recipient_account_id' => $propre['recipient_account_id'] ?? null,
            'recipient_name'  => $propre['recipient_name'] ?? null,
            'recipient_phone' => $propre['recipient_phone'] ?? null,
            'origin_agency_id'      => $propre['origin_agency_id'] ?? null,
            'destination_agency_id' => $propre['destination_agency_id'] ?? null,
            'destination_city'      => $propre['destination_city'] ?? null,
            'transfer_fee'          => $transfert,
            'transfer_note'         => $propre['transfer_note'] ?? null,
            // Armateur, conteneur et départ prévu, saisis dès
            // l'enregistrement quand l'agent les connaît déjà.
            'carrier'          => $propre['carrier'] ?? null,
            'container_number' => $propre['container_number'] ?? null,
            'etd'              => $propre['etd'] ?? null,
            'mode'      => $mode,
            'cbm'       => $propre['cbm'] ?? null,
            'weight_kg' => $propre['weight_kg'] ?? null,
            'status'    => $statut,
            'preparation_skipped' => $saute ? 1 : 0,
            'pricing'   => json_encode($pricing, JSON_UNESCAPED_UNICODE),
            'total'     => $pricing['total'],
            'currency'  => $pricing['currency'],
            'shipment_id' => $propre['shipment_id'] ?? null,
            'created_by'  => $this->nameOf($user),
        ]);

        // L'étape d'ouverture est enregistrée comme les autres : sans elle,
        // le suivi commencerait dans le vide.
        $this->repo->addEvent($id, [
            'status'    => $statut,
            'date'      => date('Y-m-d H:i:s'),
            'agency_id' => $propre['origin_agency_id'] ?? null,
            'agent_id'  => (int) $user['id'],
            'agent_name' => $this->nameOf($user),
            'note'      => null,
            'scheduled_departure' => null,
            'via_batch' => false,
            'via_scan'  => false,
            'source'    => ActivityLog::source(),
        ]);

        ActivityLog::write('parcel', 'create', (string) $id, $reference,
            'Colis ' . $reference . ' enregistré', $user, ['mode' => $mode, 'total' => $pricing['total']]);

        Response::created($this->detail($this->repo->find($id)), 'Colis enregistré.');
    }

    /* ═══════════════════════ Modification ══════════════════════════════ */

    public function update(int $id): never
    {
        $user  = Auth::requirePermission('parcel.edit');
        $colis = $this->repo->find($id);

        if (!$colis || !$this->reachable($colis, $this->scopeOf($user))) {
            Response::notFound('Ce colis n’existe pas.');
        }

        [$erreurs, $propre] = $this->service->validate(Request::body(), false);

        if ($erreurs !== []) {
            Response::invalid($erreurs);
        }

        // `$propre` peut être vide alors qu'un tarif négocié vient d'être
        // fixé : celui-là ne s'écrit pas en colonne, mais il change le
        // montant dû, donc il y a bien quelque chose à faire.
        if ($propre === [] && !array_key_exists('unitRate', Request::body())) {
            Response::invalid([], 'Aucune donnée à mettre à jour.');
        }

        // Changer le mode ou la mesure change le montant dû : on retarife,
        // sinon le colis afficherait un total qui ne correspond plus à rien.
        $mode   = $propre['mode'] ?? $colis['mode'];
        $cbm    = array_key_exists('cbm', $propre) ? $propre['cbm'] : ($colis['cbm'] === null ? null : (float) $colis['cbm']);
        $poids  = array_key_exists('weight_kg', $propre) ? $propre['weight_kg'] : ($colis['weight_kg'] === null ? null : (float) $colis['weight_kg']);
        /*
         * Le supplément de transfert fait bouger le total au même titre
         * qu'un changement de volume — c'est même son cas d'usage
         * principal : il est souvent fixé à l'arrivée, une fois connu le
         * transporteur qui montera à Bouaké. L'oublier ici laisserait le
         * colis avec un total calculé sans lui, et un solde faux jusqu'à la
         * prochaine reprise de mesure.
         */
        $transfert = array_key_exists('transfer_fee', $propre)
            ? (float) $propre['transfer_fee']
            : (float) ($colis['transfer_fee'] ?? 0);

        /*
         * Le tarif négocié n'est pas une colonne : il vit dans la
         * tarification, avec le calcul qu'il a produit. On le sort donc de
         * `$propre` avant l'écriture — l'y laisser ferait échouer l'UPDATE
         * sur une colonne inexistante.
         *
         * Absent de la requête, le tarif déjà accordé est repris : modifier
         * le volume d'un colis ne doit pas annuler en silence le prix
         * consenti à ce client.
         */
        // Changer d'expédition change le conteneur : les trois champs
        // suivent, sinon le colis afficherait le numéro de l'ancien.
        if (array_key_exists('shipment_id', $propre) && !empty($propre['shipment_id'])) {
            $expedition = $this->shipmentOf($propre['shipment_id']);

            if ($expedition === null) {
                Response::invalid(['shipmentId' => 'Cette expédition n’existe pas.']);
            }

            $propre['carrier']          = $expedition['carrier'];
            $propre['container_number'] = $expedition['container_number'];
            $propre['etd']              = $expedition['etd'] ?? null;
        }

        $ancienPricing = json_decode((string) $colis['pricing'], true) ?: [];

        $negocie = array_key_exists('unit_rate_override', $propre)
            ? $propre['unit_rate_override']
            : ($ancienPricing['unitRateOverride'] ?? null);

        $tarifBouge = array_key_exists('unit_rate_override', $propre);
        unset($propre['unit_rate_override']);

        $bouge = isset($propre['mode'])
            || array_key_exists('cbm', $propre)
            || array_key_exists('weight_kg', $propre)
            || array_key_exists('transfer_fee', $propre)
            || $tarifBouge;

        if ($bouge) {
            $mesure = $this->service->measureFor($mode, $cbm, $poids);

            if ($mesure === null) {
                $champ = Lifecycle::unitFor($mode) === 'kg' ? 'weightKg' : 'cbm';
                Response::invalid([$champ => 'Cette mesure est obligatoire pour ce mode de transport.']);
            }

            $ancien  = json_decode((string) $colis['pricing'], true) ?: [];
            $tarifs  = (new TariffRepository())->current();
            $pricing = Lifecycle::price(
                $mode,
                $mesure,
                $tarifs,
                // La remise déjà accordée est conservée : retarifer ne doit
                // pas annuler un geste commercial sans le dire.
                isset($ancien['discountPercent']) ? (float) $ancien['discountPercent'] : null,
                $ancien['discountReason'] ?? null,
                $this->nameOf($user),
                $transfert,
                $negocie === null ? null : (float) $negocie,
            );

            /*
             * Un prix forcé reste forcé : il a été décidé, pas calculé.
             *
             * Le transfert s'y ajoute quand même. Le geste commercial
             * portait sur le transport maritime ; l'acheminement routier
             * n'était pas encore chiffré au moment où il a été accordé, et
             * l'absorber reviendrait à élargir la remise sans le décider.
             */
            if (!empty($ancien['manualTotal'])) {
                $pricing['manualTotal']  = (float) $ancien['manualTotal'];
                $pricing['manualReason'] = $ancien['manualReason'] ?? null;
                $pricing['manualBy']     = $ancien['manualBy'] ?? null;
                $pricing['total']        = round((float) $ancien['manualTotal'] + $transfert, 2);
            }

            $propre['pricing'] = json_encode($pricing, JSON_UNESCAPED_UNICODE);
            $propre['total']   = $pricing['total'];
        }

        $this->repo->update($id, $propre);

        if ($bouge) {
            $this->repo->refreshPayment($id);
        }

        ActivityLog::write('parcel', 'update', (string) $id, $colis['reference'],
            'Colis ' . $colis['reference'] . ' modifié', $user, ['champs' => array_keys($propre)]);

        Response::ok($this->detail($this->repo->find($id)), 'Colis mis à jour.');
    }

    /**
     * Attribue le même conteneur à plusieurs colis d'un coup.
     *
     * C'est le geste réel de l'empotage : on charge un conteneur, et les
     * quarante colis qui viennent d'y entrer partagent tous le même numéro,
     * le même armateur et la même date de départ. Les saisir un par un,
     * c'est quarante allers-retours dans la fiche — et, en pratique, une
     * partie du lot qui reste sans conteneur.
     *
     * Le numéro est vérifié UNE fois, avant la boucle : le refuser colis par
     * colis produirait quarante fois le même message et laisserait le lot à
     * moitié traité.
     *
     * Un colis hors périmètre ou introuvable n'interrompt pas les autres :
     * il revient dans `refuses` avec sa raison. Un empotage à moitié fait
     * est plus utile qu'un empotage annulé pour une ligne fautive.
     */
    public function assignContainer(): never
    {
        $user = Auth::requirePermission('parcel.edit');

        $ids = Request::input('colis', Request::input('ids', []));

        if (!is_array($ids) || $ids === []) {
            Response::invalid(['colis' => 'Sélectionnez au moins un colis.']);
        }

        $erreurs = [];
        $champs  = [];

        $armateur = Validator::text(Request::input('armateur', Request::input('carrier', '')));
        if ($armateur === '') {
            $erreurs['armateur'] = 'Choisissez l’armateur du conteneur.';
        } elseif (!Carriers::exists($armateur)) {
            $erreurs['armateur'] = 'Armateur inconnu.';
        } else {
            $champs['carrier'] = $armateur;
        }

        $conteneur = Validator::text(Request::input('conteneur', Request::input('containerNumber', '')));
        if ($conteneur === '') {
            $erreurs['conteneur'] = 'Indiquez le numéro de conteneur.';
        } else {
            $souci = Carriers::containerIssue($conteneur);
            if ($souci !== null) {
                $erreurs['conteneur'] = $souci;
            } else {
                $champs['container_number'] = Carriers::normalizeContainer($conteneur);
            }
        }

        $depart = Validator::text(Request::input('etd', Request::input('depart_prevu', '')));
        if ($depart !== '') {
            $horodatage = strtotime($depart);
            if ($horodatage === false) {
                $erreurs['etd'] = 'Date de départ prévue illisible.';
            } else {
                $champs['etd'] = date('Y-m-d H:i:s', $horodatage);
            }
        }

        if ($erreurs !== []) {
            Response::invalid($erreurs);
        }

        $scope     = $this->scopeOf($user);
        $appliques = [];
        $refuses   = [];

        foreach (array_slice($ids, 0, 500) as $brut) {
            $id    = (int) $brut;
            $colis = $this->repo->find($id);

            if (!$colis || !$this->reachable($colis, $scope)) {
                $refuses[] = ['id' => (string) $id, 'raison' => 'Colis introuvable ou hors de votre périmètre.'];
                continue;
            }

            $this->repo->update($id, $champs);
            $appliques[] = ['id' => (string) $id, 'reference' => $colis['reference']];
        }

        ActivityLog::write('parcel', 'update', null, $champs['container_number'],
            'Conteneur ' . $champs['container_number'] . ' attribué à ' . count($appliques) . ' colis',
            $user,
            ['conteneur' => $champs['container_number'], 'armateur' => $armateur, 'colis' => count($appliques)]);

        Response::ok(
            ['appliques' => $appliques, 'refuses' => $refuses, 'conteneur' => $champs['container_number']],
            count($appliques) . ' colis rattachés au conteneur ' . $champs['container_number'] . '.'
                . ($refuses === [] ? '' : ' ' . count($refuses) . ' refusé(s).'),
        );
    }

    /** L'expédition d'un colis, ou null si l'identifiant ne correspond à rien. */
    private function shipmentOf(string $id): ?array
    {
        $stmt = Database::pdo()->prepare('
            SELECT id, status, carrier, container_number, etd
            FROM cargo_shipments WHERE id = ? LIMIT 1
        ');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /* ═══════════════════════ Suppression ═══════════════════════════════ */

    /**
     * Retire un colis de l'exploitation.
     *
     * Le colis est MARQUÉ supprimé, pas effacé. Il quitte les listes, la
     * recherche et les compteurs — pour l'agent, il a disparu — mais la
     * ligne reste, avec qui l'a supprimé, quand et pourquoi.
     *
     * La raison de ce choix tient en une phrase : un effacement réel
     * emporterait les règlements encaissés sur ce colis, et la caisse ne
     * tomberait plus juste sans que rien n'explique l'écart.
     *
     * Trois garde-fous :
     *   • une permission dédiée, `parcel.delete`, qui n'est pas donnée
     *     d'office à un agent — supprimer n'est pas corriger ;
     *   • un motif obligatoire : c'est lui qu'on lira six mois plus tard ;
     *   • un refus net si le colis a déjà encaissé quelque chose. Un colis
     *     payé se rembourse ou s'annule comptablement, il ne s'escamote
     *     pas.
     */
    public function destroy(int $id): never
    {
        $user  = Auth::requirePermission('parcel.delete');
        $colis = $this->repo->find($id);

        if (!$colis || !$this->reachable($colis, $this->scopeOf($user))) {
            Response::notFound('Ce colis n’existe pas.');
        }

        $motif = Validator::text(Request::input('motif', Request::input('reason', '')));

        if (mb_strlen($motif) < 3) {
            Response::invalid(['motif' => 'Indiquez pourquoi ce colis est supprimé.']);
        }

        if ((float) $colis['paid_amount'] > 0) {
            Response::fail(
                'colis_paye',
                'Ce colis a déjà encaissé ' . rtrim(rtrim(number_format((float) $colis['paid_amount'], 2, ',', ' '), '0'), ',')
                    . ' ' . $colis['currency'] . '. Remboursez ou soldez le règlement avant de le supprimer.',
                409,
            );
        }

        $this->repo->softDelete($id, $this->nameOf($user), mb_substr($motif, 0, 300));

        ActivityLog::write('parcel', 'delete', (string) $id, $colis['reference'],
            'Colis ' . $colis['reference'] . ' supprimé', $user,
            ['motif' => $motif, 'total' => (float) $colis['total'], 'statut' => $colis['status']]);

        Response::ok(['id' => (string) $id, 'reference' => $colis['reference']], 'Colis supprimé.');
    }

    /* ═══════════════════════ Cycle de vie ══════════════════════════════ */

    /**
     * Pose une étape.
     *
     * C'est le point d'entrée le plus sensible du produit : c'est lui qui
     * fait avancer un colis, et c'est par lui que passent le scan de QR Code
     * et le traitement par lot des deux Dashboards.
     */
    public function setStatus(int $id): never
    {
        $user  = Auth::require();
        $colis = $this->repo->find($id);

        if (!$colis || !$this->reachable($colis, $this->scopeOf($user))) {
            Response::notFound('Ce colis n’existe pas.');
        }

        $vise = Lifecycle::normalizeStatus(Request::input('statut', Request::input('status')));
        if ($vise === null) {
            Response::invalid(['statut' => 'Étape inconnue.'], 'Étape inconnue.');
        }

        // Une permission par étape : un opérationnel d'Abidjan constate ce
        // qui arrive et ce qui sort, mais ne décide pas d'un départ de Foshan.
        if (!Roles::can($user, Lifecycle::permissionFor($vise))) {
            Response::forbidden('Votre rôle ne permet pas de poser l’étape « ' . Lifecycle::label($vise) . ' ».');
        }

        $refus = Lifecycle::canMove($colis['status'], $vise, (bool) $colis['preparation_skipped']);
        if ($refus !== null) {
            Response::fail('transition', $refus, 409);
        }

        $date = Validator::text(Request::input('date', '')) ?: date('Y-m-d H:i:s');
        $date = date('Y-m-d H:i:s', strtotime($date) ?: time());

        $this->repo->addEvent($id, [
            'status'     => $vise,
            'date'       => $date,
            'agency_id'  => Validator::text(Request::input('agence', '')) ?: ($user['agence'] ?? null),
            'agent_id'   => (int) $user['id'],
            'agent_name' => $this->nameOf($user),
            'note'       => Validator::text(Request::input('note', '')) ?: null,
            'scheduled_departure' => ($d = Validator::text(Request::input('depart_prevu', ''))) !== ''
                ? date('Y-m-d H:i:s', strtotime($d) ?: time())
                : null,
            'via_batch'  => (bool) Request::input('lot', false),
            'via_scan'   => (bool) Request::input('scan', false),
            'source'     => ActivityLog::source(),
        ]);

        $champs = ['status' => $vise];

        /*
         * L'étape « Arrivée » fixe la date réelle — mais seulement si l'agent
         * ne l'a pas déjà saisie avec le conteneur.
         *
         * L'écraser ici remplacerait la date qu'il a constatée au port par
         * celle du moment où il a touché le bouton, souvent le lendemain. Sa
         * saisie fait foi ; ce repli ne sert qu'aux colis dont personne n'a
         * renseigné l'arrivée.
         */
        if ($vise === 'arrived' && empty($colis['arrived_at'])) {
            $champs['arrived_at'] = $date;
        }

        /*
         * Le retrait : quand, et à qui.
         *
         * `collected_by` est la personne qui EMPORTE le colis — le
         * destinataire, ou quelqu'un venu pour lui. L'agent qui pose l'étape
         * est déjà enregistré dans l'événement ; confondre les deux rendrait
         * la trace inutile le jour où l'on cherche à qui la marchandise a été
         * remise.
         *
         * Le nom n'est pas exigé par l'API : le traitement par lot pose
         * « Retiré » sur plusieurs colis d'un coup, sans guichet devant soi.
         * C'est l'écran de confirmation qui le réclame, là où quelqu'un est
         * effectivement en face.
         */
        if ($vise === 'collected') {
            $champs['collected_at'] = $date;

            $remisA = Validator::text(Request::input('retire_par', Request::input('collectedBy', '')));
            if ($remisA !== '') {
                $champs['collected_by'] = mb_substr($remisA, 0, 160);
            }
        }

        $this->repo->update($id, $champs);

        ActivityLog::write('parcel', 'status', (string) $id, $colis['reference'],
            'Colis ' . $colis['reference'] . ' → ' . Lifecycle::label($vise), $user,
            ['de' => $colis['status'], 'vers' => $vise]);

        Response::ok($this->detail($this->repo->find($id)), 'Statut mis à jour.');
    }

    /* ═══════════════════════ Transport maritime ════════════════════════ */

    /**
     * Rattache le colis à un conteneur : armateur, numéro, date annoncée.
     *
     * C'est le geste que l'agent fait à la réception, quand il sait sur quel
     * navire le colis part. Le numéro de conteneur est vérifié selon la
     * norme ISO 6346 — un chiffre qui saute à la saisie enverrait le client
     * suivre un conteneur qui n'existe pas.
     */
    public function setTransport(int $id): never
    {
        $user  = Auth::requirePermission('parcel.edit');
        $colis = $this->repo->find($id);

        if (!$colis || !$this->reachable($colis, $this->scopeOf($user))) {
            Response::notFound('Ce colis n’existe pas.');
        }

        $erreurs = [];
        $champs  = [];

        if (Request::has('armateur') || Request::has('carrier')) {
            $armateur = Validator::text(Request::input('armateur', Request::input('carrier', '')));

            if ($armateur === '') {
                $champs['carrier'] = null;
            } elseif (!Carriers::exists($armateur)) {
                $erreurs['armateur'] = 'Armateur inconnu.';
            } else {
                $champs['carrier'] = $armateur;
            }
        }

        if (Request::has('conteneur') || Request::has('containerNumber')) {
            $conteneur = Validator::text(Request::input('conteneur', Request::input('containerNumber', '')));

            if ($conteneur === '') {
                $champs['container_number'] = null;
            } else {
                $souci = Carriers::containerIssue($conteneur);
                if ($souci !== null) {
                    $erreurs['conteneur'] = $souci;
                } else {
                    $champs['container_number'] = Carriers::normalizeContainer($conteneur);
                }
            }
        }

        if (Request::has('eta')) {
            $eta = Validator::text(Request::input('eta', ''));

            if ($eta === '') {
                $champs['eta'] = null;
                $champs['eta_source'] = null;
            } else {
                $horodatage = strtotime($eta);
                if ($horodatage === false) {
                    $erreurs['eta'] = 'Date d’arrivée estimée illisible.';
                } else {
                    $champs['eta'] = date('Y-m-d H:i:s', $horodatage);
                    // D'où vient la date : saisie par un agent, ou reprise
                    // d'une API armateur le jour où elle sera souscrite.
                    $champs['eta_source'] = Validator::text(Request::input('eta_source', 'agent')) ?: 'agent';
                }
            }
        }

        /*
         * La date d'arrivée RÉELLE, saisie ici par l'agent au même endroit que
         * le conteneur.
         *
         * Elle reste distincte de `eta` : celle que l'armateur annonce bouge
         * au gré des retards, celle qu'on constate ne bouge plus. C'est
         * l'écart entre les deux qui renseigne le client.
         *
         * La renseigner ne fait PAS avancer le colis à l'étape « Arrivée » :
         * poser une étape est un geste distinct, contrôlé par une permission
         * propre (`status.arrived`) et qui écrit un événement daté dans
         * l'historique. Un agent peut noter la date annoncée par le port
         * avant que le colis ne soit constaté sur place.
         */
        if (Request::has('arrivee_reelle') || Request::has('arrivedAt')) {
            $reelle = Validator::text(Request::input('arrivee_reelle', Request::input('arrivedAt', '')));

            if ($reelle === '') {
                $champs['arrived_at'] = null;
            } else {
                $horodatage = strtotime($reelle);
                if ($horodatage === false) {
                    $erreurs['arrivee_reelle'] = 'Date d’arrivée réelle illisible.';
                } else {
                    $champs['arrived_at'] = date('Y-m-d H:i:s', $horodatage);
                }
            }
        }

        if ($erreurs !== []) {
            Response::invalid($erreurs);
        }

        if ($champs === []) {
            Response::invalid([], 'Aucune donnée de transport à mettre à jour.');
        }

        $this->repo->update($id, $champs);

        ActivityLog::write('parcel', 'update', (string) $id, $colis['reference'],
            'Transport de ' . $colis['reference'] . ' mis à jour', $user, $champs);

        Response::ok($this->detail($this->repo->find($id)), 'Informations de transport enregistrées.');
    }

    /* ═══════════════════════ Paiement ══════════════════════════════════ */

    public function addPayment(int $id): never
    {
        $user  = Auth::requirePermission('payment.record');
        $colis = $this->repo->find($id);

        if (!$colis || !$this->reachable($colis, $this->scopeOf($user))) {
            Response::notFound('Ce colis n’existe pas.');
        }

        $montant = round((float) Request::input('montant', Request::input('amount', 0)), 2);
        $methode = (string) Request::input('methode', Request::input('method', 'cash'));

        if ($montant <= 0) {
            Response::invalid(['montant' => 'Le montant doit être supérieur à zéro.']);
        }

        if (!in_array($methode, Lifecycle::PAYMENT_METHODS, true)) {
            Response::invalid(['methode' => 'Moyen de paiement inconnu.']);
        }

        // Encaisser plus que le solde n'est pas un arrondi mais une erreur
        // de saisie : mieux vaut la refuser que produire un solde négatif.
        $solde = (float) $colis['balance'];
        if ($montant > $solde + 0.01) {
            Response::fail('trop_percu',
                'Le montant dépasse le solde dû (' . number_format($solde, 2, ',', ' ') . ' ' . $colis['currency'] . ').',
                409);
        }

        $this->repo->addPayment($id, [
            'amount'     => $montant,
            'date'       => date('Y-m-d H:i:s'),
            'method'     => $methode,
            'agent_id'   => (int) $user['id'],
            'agent_name' => $this->nameOf($user),
            'reference'  => Validator::text(Request::input('reference', '')) ?: null,
            'source'     => ActivityLog::source(),
        ]);

        $etat = $this->repo->refreshPayment($id);

        ActivityLog::write('parcel', 'payment', (string) $id, $colis['reference'],
            'Paiement de ' . number_format($montant, 2, ',', ' ') . ' ' . $colis['currency']
            . ' sur ' . $colis['reference'], $user, $etat);

        Response::ok($this->detail($this->repo->find($id)), 'Paiement enregistré.');
    }

    /* ═══════════════════════ Tarification ══════════════════════════════ */

    /**
     * Remise ou prix forcé.
     *
     * Les deux exigent un motif. Un montant modifié sans raison écrite est
     * inexplicable trois mois plus tard, et c'est précisément à ce
     * moment-là qu'on cherche à l'expliquer.
     */
    public function setPricing(int $id): never
    {
        $user  = Auth::requirePermission('pricing.edit');
        $colis = $this->repo->find($id);

        if (!$colis || !$this->reachable($colis, $this->scopeOf($user))) {
            Response::notFound('Ce colis n’existe pas.');
        }

        $motif = Validator::text(Request::input('motif', Request::input('reason', '')));
        if ($motif === '') {
            Response::invalid(['motif' => 'Le motif est obligatoire.']);
        }

        $mode   = $colis['mode'];
        $mesure = $this->service->measureFor(
            $mode,
            $colis['cbm'] === null ? null : (float) $colis['cbm'],
            $colis['weight_kg'] === null ? null : (float) $colis['weight_kg'],
        ) ?? 0.0;

        $tarifs  = (new TariffRepository())->current();
        $remise  = Request::has('remise') ? (float) Request::input('remise') : null;

        // Le supplément déjà porté par le colis est repris tel quel : cet
        // écran règle la remise et le prix imposé, pas l'acheminement
        // routier. Le passer sous silence l'effacerait du total.
        $transfert = (float) ($colis['transfer_fee'] ?? 0);

        /*
         * Tarif négocié : le prix au mètre cube — ou au kilo — consenti à ce
         * client-là.
         *
         * Trois leviers coexistent sur cet écran, et ils ne disent pas la
         * même chose :
         *   · le TARIF NÉGOCIÉ change le prix de l'unité, donc le montant
         *     suit le volume — c'est un accord commercial durable ;
         *   · la REMISE retire un pourcentage du total — un geste ponctuel ;
         *   · le PRIX IMPOSÉ fixe le montant final, quel que soit le calcul.
         *
         * Absent de la requête, le tarif déjà accordé est repris : régler une
         * remise ne doit pas effacer en silence le prix consenti.
         */
        $ancienPricing = json_decode((string) $colis['pricing'], true) ?: [];
        $negocie       = $ancienPricing['unitRateOverride'] ?? null;

        if (Request::has('tarif_unitaire') || Request::has('unitRate')) {
            $saisi = Validator::text(Request::input('tarif_unitaire', Request::input('unitRate', '')));

            if ($saisi === '') {
                // Vidé volontairement : on revient au barème.
                $negocie = null;
            } else {
                $valeur = (float) $saisi;

                if ($valeur <= 0) {
                    Response::invalid(['tarif_unitaire' => 'Le tarif négocié doit être supérieur à zéro.']);
                }

                $negocie = $valeur;
            }
        }

        $pricing = Lifecycle::price(
            $mode, $mesure, $tarifs, $remise, $motif, $this->nameOf($user), $transfert,
            $negocie === null ? null : (float) $negocie,
        );

        if (Request::has('prix_force')) {
            $force = round((float) Request::input('prix_force'), 2);

            if ($force < 0) {
                Response::invalid(['prix_force' => 'Le prix ne peut pas être négatif.']);
            }

            $pricing['manualTotal']  = $force;
            $pricing['manualReason'] = $motif;
            $pricing['manualBy']     = $this->nameOf($user);
            // Le prix imposé porte sur le transport ; le transfert routier
            // s'y ajoute, comme lors d'une reprise de mesure.
            $pricing['total']        = round($force + $transfert, 2);
        }

        // Le solde suit le nouveau montant : un colis déjà payé au-delà du
        // prix révisé bascule simplement en « soldé ».
        $this->repo->update($id, [
            'pricing' => json_encode($pricing, JSON_UNESCAPED_UNICODE),
            'total'   => $pricing['total'],
        ]);
        $this->repo->refreshPayment($id);

        ActivityLog::write('parcel', 'pricing', (string) $id, $colis['reference'],
            'Tarification de ' . $colis['reference'] . ' révisée : ' . $motif, $user,
            ['ancien' => (float) $colis['total'], 'nouveau' => $pricing['total']]);

        Response::ok($this->detail($this->repo->find($id)), 'Tarification mise à jour.');
    }

    /* ═══════════════════════ Traitement par lot ════════════════════════ */

    /**
     * Applique une étape à plusieurs colis d'un coup.
     *
     * Chaque colis est traité indépendamment : un refus sur l'un ne fait pas
     * échouer les autres, et le compte rendu dit ligne par ligne ce qui est
     * passé et ce qui ne l'est pas. Un lot silencieusement à moitié appliqué
     * serait pire qu'un lot refusé.
     */
    public function batch(): never
    {
        $user = Auth::requirePermission('batch.apply');

        $ids  = Request::input('colis', []);
        $vise = Lifecycle::normalizeStatus(Request::input('statut'));

        if (!is_array($ids) || $ids === []) {
            Response::invalid(['colis' => 'Sélectionnez au moins un colis.']);
        }

        if ($vise === null) {
            Response::invalid(['statut' => 'Étape inconnue.']);
        }

        if (!Roles::can($user, Lifecycle::permissionFor($vise))) {
            Response::forbidden('Votre rôle ne permet pas de poser l’étape « ' . Lifecycle::label($vise) . ' ».');
        }

        $scope    = $this->scopeOf($user);
        $appliques = [];
        $refuses   = [];

        foreach (array_slice($ids, 0, 500) as $brut) {
            $id    = (int) $brut;
            $colis = $this->repo->find($id);

            if (!$colis || !$this->reachable($colis, $scope)) {
                $refuses[] = ['id' => (string) $id, 'raison' => 'Colis introuvable ou hors de votre périmètre.'];
                continue;
            }

            $refus = Lifecycle::canMove($colis['status'], $vise, (bool) $colis['preparation_skipped']);
            if ($refus !== null) {
                $refuses[] = ['id' => (string) $id, 'reference' => $colis['reference'], 'raison' => $refus];
                continue;
            }

            $this->repo->addEvent($id, [
                'status'     => $vise,
                'date'       => date('Y-m-d H:i:s'),
                'agency_id'  => $user['agence'] ?? null,
                'agent_id'   => (int) $user['id'],
                'agent_name' => $this->nameOf($user),
                'note'       => Validator::text(Request::input('note', '')) ?: null,
                'scheduled_departure' => null,
                'via_batch'  => true,
                'via_scan'   => false,
                'source'     => ActivityLog::source(),
            ]);

            $champs = ['status' => $vise];

            // Même règle qu'à l'unité : la date de retrait est portée par le
            // colis, pas seulement par l'événement, parce que la liste
            // l'affiche pour des centaines de lignes.
            if ($vise === 'collected') {
                $champs['collected_at'] = date('Y-m-d H:i:s');
            }

            $this->repo->update($id, $champs);
            $appliques[] = ['id' => (string) $id, 'reference' => $colis['reference']];
        }

        ActivityLog::write('parcel', 'status', null, null,
            'Opération groupée : ' . count($appliques) . ' colis → ' . Lifecycle::label($vise), $user,
            ['appliques' => count($appliques), 'refuses' => count($refuses)]);

        Response::ok(
            ['appliques' => $appliques, 'refuses' => $refuses],
            count($appliques) . ' colis mis à jour.'
                . ($refuses === [] ? '' : ' ' . count($refuses) . ' refusé(s).'),
        );
    }
}
