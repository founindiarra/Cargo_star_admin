<?php
/**
 * IMPORT D'UN CONTENEUR — CARGO STAR
 *
 * Charge en base une expédition et ses colis, depuis le manifeste transmis
 * par l'entrepôt de Foshan (« Cargo Start fichier 6.xlsx »).
 *
 * ── Ce qu'il crée ───────────────────────────────────────────────────────
 *
 *   • une expédition : le conteneur CAIU4776479, chez MSC, à destination
 *     d'Abidjan ;
 *   • les destinataires, dans l'annuaire du comptoir — aucun n'a de compte
 *     sur l'application, et ce n'est pas un obstacle : l'annuaire existe
 *     précisément pour eux ;
 *   • les colis, un par balle, rattachés au conteneur et au destinataire ;
 *   • les étapes du cycle, pour que la frise de chaque colis ne soit pas
 *     vide.
 *
 * ── Ce qu'il ne fait PAS ────────────────────────────────────────────────
 *
 * Aucun prix. Le manifeste donne les volumes, pas les montants : inventer
 * un tarif ici mettrait un chiffre faux sur quarante factures. Les colis
 * arrivent donc mesurés et non tarifés — l'écran affiche un tiret, pas un
 * zéro — et il suffira de saisir le barème puis de reprendre la mesure
 * pour les tarifer d'un coup.
 *
 * ── Comment l'exécuter ──────────────────────────────────────────────────
 *
 * En ligne de commande, depuis le dossier api_web :
 *
 *     php tools/import-conteneur.php
 *
 * Ou depuis un navigateur, en ajoutant le jeton ci-dessous à l'adresse :
 *
 *     https://…/api_web/tools/import-conteneur.php?jeton=VOTRE-JETON
 *
 * ── Il s'efface tout seul ───────────────────────────────────────────────
 *
 * Après un import réussi, le script SE SUPPRIME. Un fichier qui écrit en
 * base et qu'on atteint par une URL n'a rien à faire en ligne une seconde
 * de plus que nécessaire, et « pensez à le supprimer » est une consigne
 * qu'on oublie.
 *
 * Il est de toute façon sans danger si on le relance : il vérifie d'abord
 * si le conteneur est déjà chargé et s'arrête plutôt que de créer un second
 * exemplaire des mêmes quarante colis.
 */

declare(strict_types=1);

/** Changez-le avant de déposer le fichier, et supprimez le fichier après. */
const JETON = 'cargo-import-2026';

/* ══════════════════════ Le manifeste ═══════════════════════════════════ */

/**
 * L'en-tête du manifeste, recopié tel quel.
 *
 * `etd` reste vide : le manifeste donne la date de CHARGEMENT, pas celle du
 * départ du navire. Les confondre afficherait au client une date de départ
 * que personne n'a annoncée.
 */
const ENTETE = [
    'connaissement' => 'STA261021',
    'conteneur'     => 'CAIU4776479',
    'armateur'      => 'msc',
    'navire'        => '',
    'mode'          => 'sea',
    'origine'       => 'foshan',
    'destination'   => 'abidjan',
    'chargement'    => '2026-08-25 00:00:00',
    'eta'           => '2026-10-30 00:00:00',
    // Chargé le 25 août, arrivée annoncée au 30 octobre : le conteneur a
    // quitté la Chine. Corrigez ici s'il est encore à quai.
    'statut'        => 'departed',
];

/** Une ligne par balle, dans l'ordre du manifeste. */
const LIGNES = [
    ['client' => 'NOUHOU MOURTALA', 'tel' => '07-47-44-55-58   05-07-15-55-53', 'bill' => 'ST0871-0716', 'balle' => 'T0475', 'emballage' => 'CTN', 'nature' => 'MEN', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'NOUHOU MOURTALA', 'tel' => '07-47-44-55-58   05-07-15-55-53', 'bill' => 'ST0886', 'balle' => 'T0472', 'emballage' => 'CTN', 'nature' => 'MEN', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'NOUHOU MOURTALA', 'tel' => '07-47-44-55-58   05-07-15-55-53', 'bill' => 'ST0891-0886', 'balle' => 'T0474', 'emballage' => 'CTN', 'nature' => 'MEN', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'NOUHOU MOURTALA', 'tel' => '07-47-44-55-58   05-07-15-55-53', 'bill' => 'ST0718-0748', 'balle' => 'T0466', 'emballage' => 'CTN', 'nature' => 'MEN', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'NOUHOU MOURTALA', 'tel' => '07-47-44-55-58   05-07-15-55-53', 'bill' => 'ST0718-0748', 'balle' => 'T0468', 'emballage' => 'CTN', 'nature' => 'MEN', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'NOUHOU MOURTALA', 'tel' => '07-47-44-55-58   05-07-15-55-53', 'bill' => 'ST0718-0748', 'balle' => 'T0467', 'emballage' => 'CTN', 'nature' => 'MEN', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'NOUHOU MOURTALA', 'tel' => '07-47-44-55-58   05-07-15-55-53', 'bill' => 'ST0669', 'balle' => 'T0440', 'emballage' => 'CTN', 'nature' => 'MEN', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'NOUHOU MOURTALA', 'tel' => '07-47-44-55-58   05-07-15-55-53', 'bill' => 'ST0886-0891', 'balle' => 'T0475', 'emballage' => 'CTN', 'nature' => 'MEN', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'NOUHOU MOURTALA', 'tel' => '07-47-44-55-58   05-07-15-55-53', 'bill' => 'ST0895', 'balle' => 'S0350', 'emballage' => 'MCN', 'nature' => 'MEN', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'NOUHOU MOURTALA', 'tel' => '07-47-44-55-58   05-07-15-55-53', 'bill' => 'ST0895', 'balle' => 'S0351', 'emballage' => 'MCN', 'nature' => 'MEN', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'BOUBA SAMASSA', 'tel' => '07-77-60-00-66        07-08-56-75-16', 'bill' => 'ST0708-0663', 'balle' => 'T0462', 'emballage' => 'CTN', 'nature' => 'LADY', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'BOUBA SAMASSA', 'tel' => '07-77-60-00-66        07-08-56-75-16', 'bill' => 'ST0708-0663', 'balle' => 'T0461', 'emballage' => 'CTN', 'nature' => 'LADY', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'BOUBA SAMASSA', 'tel' => '07-77-60-00-66        07-08-56-75-16', 'bill' => 'ST0708', 'balle' => 'T0464', 'emballage' => 'CTN', 'nature' => 'LADY', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'BOUBA SAMASSA', 'tel' => '07-77-60-00-66        07-08-56-75-16', 'bill' => 'ST0708-0663', 'balle' => 'T0465', 'emballage' => 'CTN', 'nature' => 'LADY', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'BOUBA SAMASSA', 'tel' => '07-77-60-00-66        07-08-56-75-16', 'bill' => 'ST0708-0663', 'balle' => 'T0463', 'emballage' => 'CTN', 'nature' => 'LADY', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'DAYABOU ALIYA', 'tel' => '01-41-46-68-42', 'bill' => 'ST0720', 'balle' => 'T0469', 'emballage' => 'CTN', 'nature' => 'LADY', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'FOUSSENI COULIBALY', 'tel' => '07-07-70-61-82', 'bill' => 'ST0685', 'balle' => 'T0456', 'emballage' => 'CTN', 'nature' => 'LADY', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'DOUMBIA KARAMOKO', 'tel' => '05-55-52-36-44', 'bill' => 'ST0766-0751-0798', 'balle' => 'T0461', 'emballage' => 'CTN', 'nature' => 'BOY', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'CHATA KONE', 'tel' => '05-06-01-67-38', 'bill' => 'ST0854', 'balle' => 'T0470', 'emballage' => 'CTN', 'nature' => 'SHOES', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'YAHOUZA', 'tel' => '05-84-05-04-77', 'bill' => 'ST0423', 'balle' => 'T0393', 'emballage' => 'CTN', 'nature' => 'MEN', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'IBRAHIM CAMARA', 'tel' => '07-07-66-61-61', 'bill' => 'ST0647', 'balle' => 'T0434', 'emballage' => 'CTN', 'nature' => 'MEN', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'HAROUNA HAMZA', 'tel' => '07-08-28-51-49', 'bill' => 'ST0222-0272', 'balle' => 'T0399', 'emballage' => 'CTN', 'nature' => 'MEN', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'SAMBA', 'tel' => '07-88-06-44-13', 'bill' => 'ST0866', 'balle' => 'S0353', 'emballage' => 'MCN', 'nature' => 'LEGGINS', 'quantite' => 1, 'cbm' => 0.8],
    ['client' => 'SAMBA', 'tel' => '07-88-06-44-13', 'bill' => 'ST0866', 'balle' => 'S0352', 'emballage' => 'MCN', 'nature' => 'LEGGINS', 'quantite' => 1, 'cbm' => 0.8],
    ['client' => 'SAMBA', 'tel' => '07-88-06-44-13', 'bill' => 'ST0866', 'balle' => 'S0354', 'emballage' => 'MCN', 'nature' => 'LEGGINS', 'quantite' => 1, 'cbm' => 0.8],
    ['client' => 'SAMBA', 'tel' => '07-88-06-44-13', 'bill' => 'ST0866', 'balle' => 'S0356', 'emballage' => 'MCN', 'nature' => 'LEGGINS', 'quantite' => 1, 'cbm' => 0.8],
    ['client' => 'SAMBA', 'tel' => '07-88-06-44-13', 'bill' => 'ST0866', 'balle' => 'S0355', 'emballage' => 'MCN', 'nature' => 'LEGGINS', 'quantite' => 1, 'cbm' => 0.8],
    ['client' => 'SAMBA', 'tel' => '07-88-06-44-13', 'bill' => 'ST0866', 'balle' => 'S0358', 'emballage' => 'MCN', 'nature' => 'LEGGINS', 'quantite' => 1, 'cbm' => 0.8],
    ['client' => 'SAMBA', 'tel' => '07-88-06-44-13', 'bill' => 'ST0866', 'balle' => 'S0361', 'emballage' => 'MCN', 'nature' => 'LEGGINS', 'quantite' => 1, 'cbm' => 0.6],
    ['client' => 'NIAGALE KONE', 'tel' => '07-78-01-34-77', 'bill' => 'ST0871-0796', 'balle' => 'S0349', 'emballage' => 'MCN', 'nature' => 'CHAUSSETTE', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'NIAGALE KONE', 'tel' => '07-78-01-34-77', 'bill' => '', 'balle' => 'S0348', 'emballage' => 'MCN', 'nature' => 'CHAUSSETTE', 'quantite' => 1, 'cbm' => 1.0],
    ['client' => 'SOW', 'tel' => '07-08-38-70-72', 'bill' => 'ST0972', 'balle' => '', 'emballage' => 'CBM', 'nature' => '', 'quantite' => 77, 'cbm' => 13.0],
    ['client' => 'KADAFI', 'tel' => '01-41-41-34-52', 'bill' => 'ST0426', 'balle' => '', 'emballage' => 'CBM', 'nature' => '', 'quantite' => 1, 'cbm' => 0.1],
    ['client' => 'MAMADOU KOME', 'tel' => '07-08-05-00-53', 'bill' => 'ST', 'balle' => '', 'emballage' => 'CBM', 'nature' => '', 'quantite' => 10, 'cbm' => 1.2],
    ['client' => 'DOUMBIA SALIF', 'tel' => '07-79-07-86-03', 'bill' => 'ST0994', 'balle' => '', 'emballage' => 'CBM', 'nature' => '', 'quantite' => 2, 'cbm' => 0.3],
    ['client' => 'BAMBARA FOUSSENI', 'tel' => '07-09-68-43-39', 'bill' => 'ST225', 'balle' => '', 'emballage' => 'CBM', 'nature' => '', 'quantite' => 1, 'cbm' => 0.1],
    ['client' => 'AWA BKE', 'tel' => '01-50-33-63-40', 'bill' => 'ST0847', 'balle' => '', 'emballage' => 'CBM', 'nature' => '', 'quantite' => 4, 'cbm' => 0.2],
    ['client' => 'BAH DIAKITE', 'tel' => '07-78-46-90-76', 'bill' => 'ST0771', 'balle' => '', 'emballage' => 'CBM', 'nature' => '', 'quantite' => 1, 'cbm' => 0.1],
    ['client' => 'IBRAHIM CAMARA', 'tel' => '07-07-66-61-61', 'bill' => 'ST0973-0686', 'balle' => '', 'emballage' => 'CBM', 'nature' => '', 'quantite' => 100, 'cbm' => 12.0],
    ['client' => 'BAOUFA', 'tel' => '07-48-93-95-46', 'bill' => 'ST0731', 'balle' => '', 'emballage' => 'CBM', 'nature' => '', 'quantite' => 1, 'cbm' => 0.1],];

/* ══════════════════════ Outils ═════════════════════════════════════════ */

/**
 * Le numéro réduit à ses chiffres, indicatif retiré.
 *
 * Même règle que l'annuaire du comptoir : c'est ce qui fait que
 * « 07-47-44-55-58 » saisi ici et « +225 07 47 44 55 58 » tapé au guichet
 * désignent le même abonné, et donc qu'on ne crée pas deux fiches.
 */
function cargo_local(string $numero): string
{
    $chiffres = preg_replace('/\D+/', '', $numero) ?? '';

    if (str_starts_with($chiffres, '00')) {
        $chiffres = substr($chiffres, 2);
    }

    if (str_starts_with($chiffres, '225') && strlen($chiffres) > 8) {
        $chiffres = substr($chiffres, 3);
    }

    return $chiffres;
}

/**
 * Le premier numéro d'une cellule qui en contient plusieurs.
 *
 * Le manifeste sépare les numéros par des espaces : « 07-47-44-55-58
 * 05-07-15-55-53 ». Le premier devient le numéro de la fiche, le second
 * part en note — le perdre reviendrait à perdre le seul autre moyen de
 * joindre le client.
 */
function cargo_numeros(string $cellule): array
{
    $morceaux = preg_split('/\s{2,}|\s+(?=\d)/', trim($cellule)) ?: [];
    $morceaux = array_values(array_filter(array_map('trim', $morceaux)));

    return [$morceaux[0] ?? '', implode(' · ', array_slice($morceaux, 1))];
}

/** UUID v4, comme en produit `Config\Database`. */
function cargo_uuid(): string
{
    $o = random_bytes(16);
    $o[6] = chr((ord($o[6]) & 0x0f) | 0x40);
    $o[8] = chr((ord($o[8]) & 0x3f) | 0x80);

    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($o), 4));
}

/**
 * Référence CARGO STAR — CS-2026-8F3K2Q.
 *
 * Même alphabet que l'application : ni I, ni O, ni 0, ni 1. Ces quatre-là
 * se confondent à l'œil comme au scanner, et une référence se dicte au
 * téléphone.
 */
function cargo_reference(PDO $db, int $annee): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $test     = $db->prepare('SELECT COUNT(*) FROM cargo_parcels WHERE reference = ?');

    for ($essai = 0; $essai < 50; $essai++) {
        $suffixe = '';
        for ($i = 0; $i < 6; $i++) {
            $suffixe .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        $reference = sprintf('CS-%d-%s', $annee, $suffixe);
        $test->execute([$reference]);

        if ((int) $test->fetchColumn() === 0) {
            return $reference;
        }
    }

    throw new RuntimeException('Impossible de tirer une référence libre.');
}

/**
 * La tarification d'un colis mesuré mais pas encore tarifé.
 *
 * `tariffRevision` à zéro dit qu'aucun barème ne s'est appliqué : c'est ce
 * qui permet aux écrans d'afficher un tiret plutôt qu'un « 0 F CFA » qui se
 * lirait « gratuit ».
 */
function cargo_tarification(float $cbm): string
{
    return json_encode([
        'mode' => 'sea', 'unit' => 'cbm', 'measure' => round($cbm, 3),
        'unitRate' => 0.0, 'baseRate' => 0.0, 'unitRateOverride' => null,
        'baseAmount' => 0.0, 'handlingFee' => 0.0,
        'discountPercent' => 0.0, 'discountAmount' => 0.0, 'discountReason' => null,
        'transferFee' => 0.0, 'computedTotal' => 0.0,
        'manualTotal' => null, 'manualReason' => null, 'manualBy' => null,
        'total' => 0.0, 'currency' => 'XOF', 'tariffRevision' => 0,
        'computedAt' => null, 'computedBy' => null,
    ], JSON_UNESCAPED_UNICODE);
}

/* ══════════════════════ L'import ═══════════════════════════════════════ */

/**
 * Charge le conteneur et ses colis.
 *
 * Tout se joue dans UNE transaction : quarante colis à moitié importés
 * seraient plus difficiles à rattraper qu'un import qui n'a rien fait.
 *
 * @return array le compte-rendu, ligne par ligne
 */
function cargo_import(PDO $db, array $entete, array $lignes, string $auteur): array
{
    $rapport = ['expedition' => null, 'clients' => [], 'colis' => [], 'ignores' => []];

    // Déjà chargé ? On s'arrête. Relancer le script ne doit jamais créer un
    // second exemplaire des mêmes quarante colis.
    $deja = $db->prepare('SELECT id FROM cargo_shipments WHERE bill_of_lading = ? LIMIT 1');
    $deja->execute([$entete['connaissement']]);

    if ($deja->fetchColumn() !== false) {
        throw new RuntimeException(
            'Le connaissement ' . $entete['connaissement'] . ' est déjà en base. '
            . 'Rien n’a été importé.'
        );
    }

    $db->beginTransaction();

    try {
        /* ── L'expédition ─────────────────────────────────────────────── */

        $expeditionId = cargo_uuid();

        $db->prepare('
            INSERT INTO cargo_shipments
              (id, bill_of_lading, container_number, mode, status, carrier, vessel,
               origin_agency_id, destination_agency_id, agency_id,
               loading_date, eta, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $expeditionId,
            $entete['connaissement'],
            $entete['conteneur'],
            $entete['mode'],
            $entete['statut'],
            $entete['armateur'],
            $entete['navire'] ?: null,
            $entete['origine'],
            $entete['destination'],
            $entete['origine'],
            $entete['chargement'],
            $entete['eta'],
            $auteur,
        ]);

        $rapport['expedition'] = [
            'id' => $expeditionId,
            'connaissement' => $entete['connaissement'],
            'conteneur' => $entete['conteneur'],
        ];

        /* ── Les destinataires ────────────────────────────────────────── */

        $chercheClient = $db->prepare('SELECT code FROM cargo_clients WHERE telephone_local = ? LIMIT 1');
        $suivant = (int) $db->query("
            -- UNSIGNED et non INTEGER : MySQL refuse INTEGER dans un CAST.
            SELECT COALESCE(MAX(CAST(SUBSTR(code, 8) AS UNSIGNED)), 0)
            FROM cargo_clients WHERE code LIKE 'CS-CLI-%'
        ")->fetchColumn();

        $creeClient = $db->prepare('
            INSERT INTO cargo_clients
              (uuid, code, nom, prenom, telephone, telephone_local, ville, pays, notes, created_by)
            VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?)
        ');

        $codes = [];

        foreach ($lignes as $ligne) {
            [$principal, $autres] = cargo_numeros($ligne['tel']);
            $local = cargo_local($principal);

            if ($local === '' || isset($codes[$local])) {
                continue;
            }

            $chercheClient->execute([$local]);
            $existant = $chercheClient->fetchColumn();

            if ($existant !== false) {
                // Déjà à l'annuaire : on garde sa fiche telle quelle plutôt
                // que d'écraser un nom peut-être corrigé à la main.
                $codes[$local] = $existant;
                $rapport['clients'][] = ['nom' => $ligne['client'], 'code' => $existant, 'nouveau' => false];
                continue;
            }

            $code = sprintf('CS-CLI-%04d', ++$suivant);

            $creeClient->execute([
                cargo_uuid(),
                $code,
                mb_substr($ligne['client'], 0, 120),
                $principal,
                $local,
                'Abidjan',
                "Côte d'Ivoire",
                $autres !== '' ? 'Autre numéro : ' . $autres : null,
                $auteur,
            ]);

            $codes[$local] = $code;
            $rapport['clients'][] = ['nom' => $ligne['client'], 'code' => $code, 'nouveau' => true];
        }

        /* ── Les colis ────────────────────────────────────────────────── */

        $annee = (int) date('Y', strtotime($entete['chargement']) ?: time());

        $creeColis = $db->prepare('
            INSERT INTO cargo_parcels
              (uuid, reference, tracking_code, product_name, description, quantity,
               declared_cost, photos, sender_name, recipient, recipient_kind,
               recipient_account_id, recipient_name, recipient_phone,
               origin_agency_id, destination_agency_id, destination_city,
               transfer_fee, transfer_note, carrier, container_number, etd,
               mode, cbm, weight_kg, status, preparation_skipped,
               pricing, total, currency, paid_amount, balance, payment_status,
               shipment_id, created_at, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');

        $creeEtape = $db->prepare('
            INSERT INTO cargo_parcel_events
              (uuid, parcel_id, status, date, agency_id, agent_id, agent_name,
               note, scheduled_departure, via_batch, via_scan, source)
            VALUES (?, ?, ?, ?, ?, NULL, ?, ?, NULL, 1, 0, ?)
        ');

        // Les étapes déjà franchies au moment du chargement. « Retiré » n'y
        // est pas : chaque client viendra chercher son carton lui-même.
        $etapes = ['preparation', 'received'];
        if ($entete['statut'] === 'departed') {
            $etapes[] = 'departed';
        }

        foreach ($lignes as $rang => $ligne) {
            [$principal, ] = cargo_numeros($ligne['tel']);
            $local = cargo_local($principal);
            $code  = $codes[$local] ?? null;

            $reference = cargo_reference($db, $annee);

            // La désignation reprend ce que porte le manifeste : la balle,
            // le type d'emballage, la nature, et le numéro de bordereau.
            // C'est ce qui permet de retrouver la ligne d'origine six mois
            // plus tard, quand le tableur aura été archivé.
            $designation = implode(' · ', array_filter([
                $ligne['balle'] !== '' ? 'Balle ' . $ligne['balle'] : '',
                $ligne['emballage'],
                $ligne['nature'],
                $ligne['bill'] !== '' ? 'BL ' . $ligne['bill'] : '',
            ]));

            $destinataire = json_encode([
                'kind' => $code ? 'account' : 'guest',
                'accountId' => $code,
                'name' => $ligne['client'],
                'phone' => $principal,
                'email' => null,
                'city' => 'Abidjan',
                'country' => "Côte d'Ivoire",
            ], JSON_UNESCAPED_UNICODE);

            $creeColis->execute([
                cargo_uuid(), $reference, $reference,
                $ligne['nature'] ?: $ligne['emballage'],
                $designation,
                max(1, (int) $ligne['quantite']),
                0,
                '[]',
                'CARGO STAR',
                $destinataire,
                $code ? 'account' : 'guest',
                $code,
                mb_substr($ligne['client'], 0, 160),
                $principal,
                $entete['origine'],
                $entete['destination'],
                'Abidjan',
                0,
                null,
                $entete['armateur'],
                $entete['conteneur'],
                null,
                $entete['mode'],
                round((float) $ligne['cbm'], 3),
                null,
                $entete['statut'],
                0,
                cargo_tarification((float) $ligne['cbm']),
                0, 'XOF',
                0, 0, 'unpaid',
                $expeditionId,
                $entete['chargement'],
                $auteur,
            ]);

            $colisId = (int) $db->lastInsertId();

            foreach ($etapes as $etape) {
                $creeEtape->execute([
                    cargo_uuid(), $colisId, $etape, $entete['chargement'],
                    $etape === 'departed' ? $entete['origine'] : $entete['origine'],
                    $auteur,
                    'Import du manifeste ' . $entete['connaissement'],
                    'import',
                ]);
            }

            $rapport['colis'][] = [
                'reference' => $reference,
                'client' => $ligne['client'],
                'balle' => $ligne['balle'],
                'cbm' => (float) $ligne['cbm'],
            ];
        }

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    return $rapport;
}

/* ══════════════════════ Exécution ══════════════════════════════════════ */

// Le fichier est aussi chargé par le banc d'essai, qui fournit sa propre
// base : dans ce cas il ne doit rien exécuter de lui-même.
if (defined('CARGO_IMPORT_TEST')) {
    return;
}

$enLigneDeCommande = PHP_SAPI === 'cli';

if (!$enLigneDeCommande) {
    header('Content-Type: text/plain; charset=utf-8');

    if (($_GET['jeton'] ?? '') !== JETON) {
        http_response_code(403);
        exit("Jeton absent ou incorrect.\n");
    }
}

$config = require __DIR__ . '/../config/env.php';
$db     = new PDO(
    sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $config['db']['host'], $config['db']['port'],
        $config['db']['name'], $config['db']['charset'],
    ),
    $config['db']['user'],
    $config['db']['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
);

try {
    $rapport = cargo_import($db, ENTETE, LIGNES, 'Import manifeste');
} catch (Throwable $e) {
    http_response_code($enLigneDeCommande ? 1 : 409);
    exit('ÉCHEC : ' . $e->getMessage() . "\n");
}

$nouveaux = count(array_filter($rapport['clients'], static fn (array $c): bool => $c['nouveau']));
$volume   = array_sum(array_column($rapport['colis'], 'cbm'));

echo "IMPORT TERMINÉ\n\n";
echo 'Expédition   : ' . $rapport['expedition']['connaissement']
    . ' · conteneur ' . $rapport['expedition']['conteneur'] . "\n";
echo 'Destinataires: ' . count($rapport['clients']) . ' (' . $nouveaux . " ajoutés à l'annuaire)\n";
echo 'Colis        : ' . count($rapport['colis']) . ' · ' . round($volume, 3) . " m³\n\n";

foreach ($rapport['colis'] as $colis) {
    printf("  %-16s %-24s %-8s %6.3f m3\n",
        $colis['reference'], $colis['client'], $colis['balle'], $colis['cbm']);
}

/*
 * Le script s'efface.
 *
 * S'il n'y arrive pas — droits du dossier —, il le dit clairement plutôt
 * que d'échouer en silence et de rester en ligne à l'insu de tous.
 */
if (@unlink(__FILE__)) {
    echo "\nCe script s'est supprimé du serveur.\n";
} else {
    echo "\nATTENTION : le script n'a pas pu se supprimer. Effacez "
        . basename(__FILE__) . " à la main, tout de suite.\n";
}
