<?php
/**
 * SCHÉMA PARTAGÉ — LA SOURCE DE DONNÉES COMMUNE
 *
 * Ces tables sont celles que le Dashboard Admin Web et le Dashboard Admin
 * de l'application Mobile lisent et écrivent **toutes les deux**. Il n'y a
 * pas de table « pour le web » et de table « pour le mobile » : une donnée
 * créée d'un côté est lue de l'autre parce que c'est la même ligne.
 *
 *   Dashboard Admin Web  ─┐
 *                         ├─→  api_web  →  MySQL
 *   Dashboard Admin Mobile┘
 *
 * Les noms de colonnes reprennent ceux du modèle métier déjà écrit des deux
 * côtés (`types/parcel.ts` côté mobile, `src/lib/parcels.js` côté web) : les
 * deux applications décrivaient déjà le même objet, il ne restait qu'à le
 * poser en base.
 *
 * Ce qui est stocké en JSON l'est parce que la forme appartient au métier et
 * n'est jamais interrogée par le SQL : le destinataire, le détail de la
 * tarification, les photos. Tout ce qui sert à chercher, filtrer, trier ou
 * compter a sa propre colonne — sans quoi la liste des colis obligerait à
 * lire toute la table.
 */

declare(strict_types=1);

namespace Config;

use Domain\Phone;
use PDO;
use Throwable;

final class SharedSchema
{
    /**
     * Crée ou complète les tables partagées.
     *
     * Appelée à chaque requête, comme la migration des comptes : aucun
     * script à lancer à la main après un déploiement, et une installation
     * neuve fonctionne au premier appel.
     */
    public static function migrate(PDO $pdo): void
    {
        self::agencies($pdo);
        self::carriers($pdo);
        self::tariffs($pdo);
        self::parcels($pdo);
        self::events($pdo);
        self::payments($pdo);
        self::shipments($pdo);
        self::packing($pdo);
        self::activity($pdo);
        self::clients($pdo);
        self::claims($pdo);
        self::shipmentColumns($pdo);
        self::parcelColumns($pdo);
        self::widenMoney($pdo);
        self::adoptFranc($pdo);
        self::linkRecipients($pdo);
        self::lookups($pdo);
    }

    /**
     * Colonnes ajoutées après coup, pour les installations antérieures.
     *
     * Elles portent trois choses nouvelles : la déclaration par un client,
     * le rattachement à un conteneur, et les deux dates d'arrivée.
     */
    private static function parcelColumns(PDO $pdo): void
    {
        $colonnes = [
            // Vrai quand le colis a été annoncé depuis l'application par un
            // client : c'est ce qui ajoute l'étape « À recevoir » devant le
            // cycle, et rien que pour ces colis-là.
            'declared_by_client' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'declared_by_user_id' => 'INT UNSIGNED DEFAULT NULL',

            // Armateur et conteneur, saisis par l'agent à la réception.
            'carrier'          => 'VARCHAR(40) DEFAULT NULL',
            'container_number' => 'VARCHAR(20) DEFAULT NULL',

            // Les deux dates de l'étape « Arrivée », côte à côte :
            //  · `eta`        ce que l'armateur annonce, et qui bouge ;
            //  · `arrived_at` ce qui s'est réellement passé.
            // Les garder séparées est tout l'intérêt : c'est l'écart entre
            // les deux qui dit au client qu'il y a du retard.
            'eta'        => 'DATETIME DEFAULT NULL',
            'eta_source' => "VARCHAR(20) DEFAULT NULL",
            'arrived_at' => 'DATETIME DEFAULT NULL',

            /*
             * Ville d'arrivée, et ce qu'elle coûte en plus.
             *
             * `destination_agency_id` désigne l'agence où le conteneur est
             * dédouané — Abidjan pour tout le monde. La ville de livraison
             * est autre chose : un colis pour Bouaké est dédouané à Abidjan
             * puis repart par la route, et ce trajet-là est facturé à part.
             *
             * `transfer_fee` reste à zéro tant que personne ne l'a fixé, et
             * c'est voulu : il n'y a pas de barème routier, le montant se
             * décide au cas par cas, souvent à l'arrivée quand le
             * transporteur du jour est connu. `transfer_note` garde la
             * raison — sans elle, un supplément de 15 000 F six mois plus
             * tard ne s'explique plus.
             */
            'destination_city' => 'VARCHAR(80) DEFAULT NULL',
            'transfer_fee'     => 'DECIMAL(12,2) NOT NULL DEFAULT 0',
            'transfer_note'    => 'VARCHAR(200) DEFAULT NULL',

            /*
             * Date prévisionnelle de DÉPART, à ne pas confondre avec `eta`.
             *
             *   · `etd`        quand le navire doit quitter la Chine ;
             *   · `eta`        quand il doit toucher Abidjan ;
             *   · `arrived_at` quand il y est réellement arrivé.
             *
             * Les trois sont utiles séparément : un client qui appelle
             * demande d'abord « c'est parti ? », puis « ça arrive quand ? ».
             * Une seule date répondrait mal aux deux.
             */
            'etd' => 'DATETIME DEFAULT NULL',

            /*
             * Suppression : on marque, on n'efface pas.
             *
             * Un DELETE réel emporterait le colis, ses étapes et ses
             * règlements — et avec eux la réponse à « qui a supprimé quoi,
             * et pourquoi ». Or c'est exactement la question qu'on pose
             * quand un colis manque à l'appel.
             *
             * Le colis marqué disparaît de toutes les listes, de la
             * recherche et des compteurs : pour l'agent, il est supprimé.
             * Pour l'administrateur, il reste explicable.
             */
            /*
             * Le retrait, tel qu'il s'est passé au guichet.
             *
             * `collected_by` est la personne qui EMPORTE le colis — le
             * destinataire, ou quelqu'un venu pour lui. Ce n'est pas l'agent
             * qui pose l'étape : lui est déjà dans l'événement, et confondre
             * les deux rendrait la colonne inutile le jour où l'on cherche à
             * qui la marchandise a été remise.
             *
             * `collected_at` double la date de l'événement « Retiré », et
             * c'est assumé : la liste des colis affiche cette colonne pour
             * des centaines de lignes, et aller la chercher dans la table
             * des étapes ferait une jointure par ligne affichée.
             */
            'collected_at' => 'DATETIME DEFAULT NULL',
            'collected_by' => 'VARCHAR(160) DEFAULT NULL',

            /*
             * Les deux clés de rapprochement d'un colis avec un compte.
             *
             * Un colis est enregistré au comptoir bien avant que son
             * destinataire n'installe l'application — souvent il ne
             * l'installera jamais. Quand il finit par créer un compte, il
             * doit voir ses colis le jour même, sans qu'un agent aille les
             * rattacher un par un.
             *
             * `recipient_phone` garde le numéro TEL QU'IL A ÉTÉ DICTÉ, avec
             * ses espaces et son indicatif : c'est celui qu'on rappelle. Il
             * ne sert pas à comparer, parce que « +225 07 01 03 40 » et
             * « 07010340 » sont le même abonné et deux chaînes différentes.
             * `recipient_phone_local` porte la forme réduite, celle qui se
             * compare — la même règle que `cargo_clients.telephone_local`.
             *
             * `recipient_email` sort l'adresse du JSON `recipient` pour la
             * même raison : une adresse enfouie dans du JSON ne s'indexe
             * pas, et le rapprochement se ferait alors par un parcours de
             * toute la table à chaque connexion.
             *
             * La chaîne vide ne veut pas dire « inconnu » mais « examiné et
             * sans numéro » : c'est ce qui permet au rattrapage ci-dessous
             * de s'arrêter au lieu de repasser sur les mêmes lignes.
             */
            'recipient_phone_local' => 'VARCHAR(32) DEFAULT NULL',
            'recipient_email'       => 'VARCHAR(180) DEFAULT NULL',

            'deleted_at'     => 'DATETIME DEFAULT NULL',
            'deleted_by'     => 'VARCHAR(160) DEFAULT NULL',
            'deleted_reason' => 'VARCHAR(300) DEFAULT NULL',
        ];

        foreach ($colonnes as $nom => $definition) {
            if (self::hasColumn($pdo, 'cargo_parcels', $nom)) {
                continue;
            }

            try {
                $pdo->exec("ALTER TABLE cargo_parcels ADD {$nom} {$definition}");
            } catch (Throwable) {
                // Une colonne qu'on n'arrive pas à ajouter ne doit pas
                // empêcher l'API de répondre.
            }
        }

        try {
            $pdo->exec('ALTER TABLE cargo_parcels ADD KEY idx_parcels_conteneur (container_number)');
        } catch (Throwable) {
            // L'index existe déjà.
        }

        try {
            $pdo->exec('ALTER TABLE cargo_parcels ADD KEY idx_parcels_declarant (declared_by_user_id)');
        } catch (Throwable) {
        }

        // Toutes les lectures filtrent sur `deleted_at IS NULL` : sans index,
        // c'est un parcours complet de la table à chaque affichage de liste.
        try {
            $pdo->exec('ALTER TABLE cargo_parcels ADD KEY idx_parcels_supprime (deleted_at)');
        } catch (Throwable) {
        }

        try {
            $pdo->exec('ALTER TABLE cargo_parcels ADD KEY idx_parcels_conteneur_num (container_number, carrier)');
        } catch (Throwable) {
        }

        // Les deux clés du rattachement à un compte. Sans index, chaque
        // ouverture de l'application mobile lirait toute la table des colis.
        try {
            $pdo->exec('ALTER TABLE cargo_parcels ADD KEY idx_parcels_destinataire_tel (recipient_phone_local)');
        } catch (Throwable) {
        }

        try {
            $pdo->exec('ALTER TABLE cargo_parcels ADD KEY idx_parcels_destinataire_mail (recipient_email)');
        } catch (Throwable) {
        }
    }

    /**
     * Remplit les deux clés de rapprochement sur les colis déjà en base.
     *
     * Sans ce rattrapage, la nouveauté ne servirait qu'aux colis
     * enregistrés APRÈS le déploiement — c'est-à-dire à personne, puisque
     * l'intérêt est justement qu'un client retrouve les colis d'avant.
     *
     * Le travail se fait en PHP et non en SQL parce que la normalisation
     * d'un numéro n'est pas exprimable proprement en SQL : retirer `00`,
     * puis l'indicatif, mais seulement s'il reste un numéro plausible, tient
     * en trois lignes de PHP et en une horreur illisible en MySQL.
     *
     * La reprise est bornée à quelques centaines de lignes par requête et
     * s'éteint d'elle-même : la condition `recipient_phone_local IS NULL`
     * ne ramène plus rien une fois la table parcourue. On écrit la chaîne
     * vide pour un colis sans numéro — « examiné, rien à rattacher » — sans
     * quoi ces lignes-là reviendraient à chaque requête, indéfiniment.
     */
    private static function linkRecipients(PDO $pdo): void
    {
        if (!self::hasColumn($pdo, 'cargo_parcels', 'recipient_phone_local')) {
            return;
        }

        try {
            $lire = $pdo->prepare(
                'SELECT id, recipient_phone, recipient FROM cargo_parcels
                 WHERE recipient_phone_local IS NULL
                 LIMIT 400'
            );

            $ecrire = $pdo->prepare(
                'UPDATE cargo_parcels
                 SET recipient_phone_local = ?, recipient_email = ?
                 WHERE id = ?'
            );

            // La borne haute protège d'une base énorme : le rattrapage
            // reprend à la requête suivante plutôt que de faire expirer
            // celle-ci.
            for ($tour = 0; $tour < 25; $tour++) {
                $lire->execute();
                $lignes = $lire->fetchAll();

                if ($lignes === []) {
                    return;
                }

                foreach ($lignes as $ligne) {
                    $destinataire = json_decode((string) ($ligne['recipient'] ?? ''), true);
                    $destinataire = is_array($destinataire) ? $destinataire : [];

                    // Le numéro de la colonne d'abord — c'est celui que
                    // l'agent a saisi ; celui du JSON ne sert que pour les
                    // colis anciens, écrits avant que la colonne n'existe.
                    $telephone = (string) ($ligne['recipient_phone'] ?? '');
                    if (trim($telephone) === '') {
                        $telephone = (string) ($destinataire['phone'] ?? '');
                    }

                    $ecrire->execute([
                        Phone::local($telephone),
                        Phone::email($destinataire['email'] ?? null),
                        (int) $ligne['id'],
                    ]);
                }
            }
        } catch (Throwable) {
            // Un rattrapage qui échoue ne doit pas empêcher l'API de
            // répondre : il repartira à la requête suivante.
        }
    }

    /**
     * Élargit les colonnes monétaires des installations antérieures.
     *
     * Elles ont été créées en DECIMAL(10,2), ce qui plafonne à 99 999 999,99.
     * En dollars c'était large ; en francs CFA, un conteneur complet le
     * dépasse. MySQL rejetterait alors l'écriture — ou pire, écrêterait le
     * montant en silence selon le mode SQL du serveur.
     */
    private static function widenMoney(PDO $pdo): void
    {
        $colonnes = [
            'cargo_tariffs' => ['sea_per_cbm', 'groupage_per_cbm', 'air_per_kg', 'handling_fee'],
        ];

        foreach ($colonnes as $table => $noms) {
            foreach ($noms as $nom) {
                try {
                    $pdo->exec("ALTER TABLE {$table} MODIFY {$nom} DECIMAL(12,2) NOT NULL DEFAULT 0");
                } catch (Throwable) {
                    // La colonne est déjà assez large, ou la table n'existe
                    // pas encore : dans les deux cas, rien à réparer.
                }
            }
        }
    }

    /**
     * Bascule en francs CFA les installations restées en dollars.
     *
     * Le barème d'origine était libellé en USD — un héritage de la
     * maquette. CARGO STAR encaisse à Abidjan, en francs : tant que la
     * ligne `cargo_tariffs` porte 'USD', chaque colis créé recopie cette
     * devise et le comptoir annonce des dollars.
     *
     * La reprise est conditionnée à `revision <= 1`, c'est-à-dire à un
     * barème que PERSONNE n'a encore enregistré depuis l'écran « Barème ».
     * C'est ce qui rend l'opération sûre et non répétable : dès qu'un
     * responsable enregistre un barème — fût-il en dollars, choisis
     * délibérément dans le sélecteur — la révision passe à 2 et cette
     * migration ne le touche plus jamais.
     *
     * Les tarifs de démonstration (285 / 320 / 12,50 / 15) sont remis à
     * zéro au passage. Les garder aurait annoncé « 285 F le mètre cube » :
     * un prix crédible, faux d'un facteur cent, et que rien à l'écran
     * n'aurait signalé comme provisoire. À zéro, le formulaire affiche
     * « barème non renseigné » et mène à l'écran qui le remplit.
     */
    private static function adoptFranc(PDO $pdo): void
    {
        try {
            $pdo->exec("
                UPDATE cargo_tariffs
                SET currency = 'XOF',
                    sea_per_cbm = 0, groupage_per_cbm = 0,
                    air_per_kg = 0, handling_fee = 0
                WHERE id = 1
                  AND revision <= 1
                  AND (currency IS NULL OR currency = '' OR currency = 'USD')
                  AND sea_per_cbm = 285.00 AND groupage_per_cbm = 320.00
                  AND air_per_kg = 12.50 AND handling_fee = 15.00
            ");

            // Un barème déjà saisi en francs mais resté étiqueté en dollars :
            // les montants sont bons, seule l'étiquette est fausse.
            $pdo->exec("
                UPDATE cargo_tariffs
                SET currency = 'XOF'
                WHERE id = 1 AND revision <= 1
                  AND (currency IS NULL OR currency = '' OR currency = 'USD')
            ");

            /*
             * Pas de frais de dossier : le client paie le transport, et rien
             * d'autre.
             *
             * Le barème est remis à zéro, une fois, sur toutes les
             * installations. Les colis DÉJÀ facturés ne bougent pas : leur
             * décomposition est stockée sur eux, et une facture remise ne se
             * réécrit pas six mois plus tard.
             */
            $pdo->exec('UPDATE cargo_tariffs SET handling_fee = 0 WHERE id = 1');

            self::dropHandlingFee($pdo);

            /*
             * Les colis déjà enregistrés en dollars.
             *
             * Seuls sont repris ceux tarifés avec un barème jamais
             * enregistré (`tariffRevision` 0 ou 1) : ce sont les essais
             * faits avant la mise en service. Un colis tarifé avec un
             * barème validé garde sa devise — sa facture a pu être remise.
             *
             * Les MONTANTS ne sont pas convertis, seule l'étiquette de
             * devise change : convertir supposerait un taux de change,
             * qu'aucune ligne de cette base ne porte.
             */
            $pdo->exec("
                UPDATE cargo_parcels
                SET currency = 'XOF',
                    pricing = REPLACE(pricing, '\"currency\":\"USD\"', '\"currency\":\"XOF\"')
                WHERE currency = 'USD'
                  AND (
                    pricing IS NULL
                    OR pricing LIKE '%\"tariffRevision\":0%'
                    OR pricing LIKE '%\"tariffRevision\":1%'
                  )
            ");
        } catch (Throwable) {
            // Une reprise qui échoue ne doit pas empêcher l'API de
            // répondre : le pire cas est un écran en dollars, pas une API
            // muette.
        }
    }

    /**
     * Efface les frais de dossier des colis déjà enregistrés.
     *
     * Remettre le barème à zéro ne suffit pas : la décomposition est
     * RECOPIÉE sur chaque colis à sa création, et c'est elle qu'imprime la
     * facture. Un colis enregistré avant ce changement continuerait donc
     * d'afficher une ligne « Frais de dossier » que l'entreprise ne facture
     * plus.
     *
     * Le total est recalculé, pas seulement la ligne : mettre le poste à
     * zéro sans toucher au total donnerait une facture qui ne s'additionne
     * pas, ce qui est pire que le poste lui-même.
     *
     * Deux garde-fous :
     *   • un colis DÉJÀ ENCAISSÉ n'est pas touché. Son montant a été annoncé,
     *     réglé et peut-être facturé ; le baisser après coup créerait un
     *     avoir que personne n'a décidé, et un écart de caisse.
     *   • le prix imposé reste imposé. Il a été décidé, pas calculé.
     *
     * La requête ne ramène plus rien dès le premier passage : la migration
     * s'éteint d'elle-même.
     */
    private static function dropHandlingFee(PDO $pdo): void
    {
        try {
            $stmt = $pdo->query("
                SELECT id, pricing, transfer_fee
                FROM cargo_parcels
                WHERE deleted_at IS NULL
                  AND paid_amount = 0
                  AND pricing IS NOT NULL
                  AND pricing <> ''
                  AND pricing NOT LIKE '%\"handlingFee\":0,%'
                LIMIT 500
            ");
        } catch (Throwable) {
            return;
        }

        $ecrire = $pdo->prepare('UPDATE cargo_parcels SET pricing = ?, total = ? WHERE id = ?');

        foreach ($stmt->fetchAll() as $ligne) {
            $prix = json_decode((string) $ligne['pricing'], true);

            if (!is_array($prix) || (float) ($prix['handlingFee'] ?? 0) === 0.0) {
                continue;
            }

            $prix['handlingFee'] = 0.0;

            // La remise porte sur le transport seul, désormais : son assiette
            // change avec la disparition du poste, et le pourcentage accordé
            // reste celui qui avait été décidé.
            $base     = (float) ($prix['baseAmount'] ?? 0);
            $percent  = (float) ($prix['discountPercent'] ?? 0);
            $remise   = round($base * $percent / 100, 2);
            $transfert = (float) ($prix['transferFee'] ?? $ligne['transfer_fee'] ?? 0);

            $prix['discountAmount'] = $remise;
            $prix['computedTotal']  = round(max(0, $base - $remise + $transfert), 2);

            // Un prix imposé a été décidé, pas calculé : il ne bouge pas.
            $impose = $prix['manualTotal'] ?? null;

            $prix['total'] = $impose !== null && $impose !== ''
                ? round((float) $impose + $transfert, 2)
                : $prix['computedTotal'];

            $ecrire->execute([
                json_encode($prix, JSON_UNESCAPED_UNICODE),
                $prix['total'],
                (int) $ligne['id'],
            ]);

            // Le solde suit le total : le laisser en place afficherait un
            // reste à payer supérieur au montant dû.
            $pdo->prepare('
                UPDATE cargo_parcels
                SET balance = GREATEST(0, total - paid_amount)
                WHERE id = ?
            ')->execute([(int) $ligne['id']]);
        }
    }

    /**
     * Colonnes ajoutées après coup sur les expéditions.
     *
     * `etd` complète `loading_date` et `eta` : on charge un jour, le navire
     * part un autre, et il arrive un troisième. Une seule date répondrait
     * mal aux trois questions qu'un client pose.
     */
    private static function shipmentColumns(PDO $pdo): void
    {
        $colonnes = [
            'etd'        => 'DATETIME DEFAULT NULL',
            'created_by' => 'VARCHAR(160) DEFAULT NULL',
        ];

        foreach ($colonnes as $nom => $definition) {
            if (self::hasColumn($pdo, 'cargo_shipments', $nom)) {
                continue;
            }

            try {
                $pdo->exec("ALTER TABLE cargo_shipments ADD {$nom} {$definition}");
            } catch (Throwable) {
                // Une colonne qu'on n'arrive pas à ajouter ne doit pas
                // empêcher l'API de répondre.
            }
        }
    }

    private static function hasColumn(PDO $pdo, string $table, string $colonne): bool
    {
        $stmt = $pdo->prepare('
            SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
        ');
        $stmt->execute([$table, $colonne]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /* ═══════════════════════ Agences ═══════════════════════════════════ */

    /**
     * Le réseau : trois agences de départ, trois d'arrivée.
     *
     * Elles étaient écrites en dur des deux côtés — `domain/Agencies.php`,
     * `src/data/agencies.js`, `data/agencies.ts`. La table les rend
     * modifiables sans redéploiement, et surtout partagées : rattacher un
     * agent à Bamako veut dire la même chose partout.
     *
     * Ce ne sont pas des données de démonstration : c'est le réseau réel de
     * CARGO STAR. La table est donc semée depuis le domaine au premier
     * appel, puis plus jamais touchée.
     */
    private static function agencies(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS cargo_agencies (
              id VARCHAR(40) NOT NULL,
              nom VARCHAR(120) NOT NULL,
              ville VARCHAR(120) NOT NULL,
              pays VARCHAR(120) NOT NULL,
              code_pays CHAR(2) DEFAULT NULL,
              -- 'origine' (Chine, Turquie) ou 'destination' (Afrique de l'Ouest)
              role VARCHAR(20) NOT NULL DEFAULT 'origine',
              telephone VARCHAR(30) DEFAULT NULL,
              adresse VARCHAR(255) DEFAULT NULL,
              actif TINYINT(1) NOT NULL DEFAULT 1,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              KEY idx_agences_role (role)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $total = (int) $pdo->query('SELECT COUNT(*) FROM cargo_agencies')->fetchColumn();
        if ($total > 0) {
            return;
        }

        $stmt = $pdo->prepare("
            INSERT INTO cargo_agencies (id, nom, ville, pays, code_pays, role)
            VALUES (?, ?, ?, ?, ?, ?)
        ");

        foreach (\Domain\Agencies::all() as $agence) {
            $stmt->execute([
                $agence['id'], $agence['nom'], $agence['ville'],
                $agence['pays'], $agence['code_pays'], $agence['role'],
            ]);
        }
    }

    /* ═══════════════════════ Armateurs ═════════════════════════════════ */

    /**
     * Les compagnies maritimes, tenues depuis l'application.
     *
     * L'administrateur et l'agent les enregistrent eux-mêmes ; le client les
     * retrouve dans la liste de sélection au moment de suivre son bateau.
     *
     * La table est semée depuis `Domain\Carriers::BUILTIN` au premier appel,
     * et seulement si elle est vide : une installation neuve part avec les
     * sept armateurs déjà utilisés plutôt qu'avec un menu vide, et une
     * installation en service n'est jamais réécrite.
     *
     * `actif` plutôt qu'une suppression : un armateur qu'on cesse d'utiliser
     * sort du menu, mais les colis déjà partis chez lui gardent leur nom et
     * leur lien de suivi.
     */
    private static function carriers(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS cargo_carriers (
              id VARCHAR(40) NOT NULL,
              nom VARCHAR(120) NOT NULL,
              -- Le préfixe des conteneurs de la compagnie : MAEU, MSCU…
              code VARCHAR(10) DEFAULT NULL,
              -- Contient {conteneur}, remplacé par le numéro au moment du clic
              tracking_url VARCHAR(255) NOT NULL,
              prioritaire TINYINT(1) NOT NULL DEFAULT 0,
              actif TINYINT(1) NOT NULL DEFAULT 1,
              created_by VARCHAR(160) DEFAULT NULL,
              -- 'web' ou 'mobile' : d'où l'armateur a été enregistré
              source VARCHAR(10) DEFAULT NULL,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              KEY idx_armateurs_menu (actif, prioritaire)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $total = (int) $pdo->query('SELECT COUNT(*) FROM cargo_carriers')->fetchColumn();
        if ($total > 0) {
            return;
        }

        $stmt = $pdo->prepare('
            INSERT INTO cargo_carriers (id, nom, code, tracking_url, prioritaire, created_by)
            VALUES (?, ?, ?, ?, ?, ?)
        ');

        foreach (\Domain\Carriers::BUILTIN as $armateur) {
            $stmt->execute([
                $armateur['id'],
                $armateur['nom'],
                $armateur['code'],
                $armateur['tracking_url'],
                $armateur['prioritaire'] ? 1 : 0,
                'CARGO STAR',
            ]);
        }
    }

    /* ═══════════════════════ Barème ════════════════════════════════════ */

    /**
     * Une seule ligne, versionnée.
     *
     * `revision` s'incrémente à chaque enregistrement et se recopie dans la
     * tarification de chaque colis : c'est ce qui permet, six mois plus
     * tard, d'expliquer un montant sans deviner quel tarif s'appliquait.
     */
    private static function tariffs(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS cargo_tariffs (
              id TINYINT UNSIGNED NOT NULL DEFAULT 1,
              -- Zéro, et non un montant d'exemple : tant que personne n'a
              -- saisi le vrai tarif, l'écran d'enregistrement doit le dire
              -- au lieu d'annoncer au client un prix inventé.
              --
              -- DECIMAL(12,2) et non (10,2) : en francs CFA, un tarif au
              -- mètre cube se compte en dizaines de milliers, et un total
              -- d'expédition dépasse vite les huit chiffres entiers que
              -- laissait l'ancienne définition.
              sea_per_cbm DECIMAL(12,2) NOT NULL DEFAULT 0,
              groupage_per_cbm DECIMAL(12,2) NOT NULL DEFAULT 0,
              air_per_kg DECIMAL(12,2) NOT NULL DEFAULT 0,
              handling_fee DECIMAL(12,2) NOT NULL DEFAULT 0,
              global_discount_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00,
              currency CHAR(3) NOT NULL DEFAULT 'XOF',
              revision INT UNSIGNED NOT NULL DEFAULT 1,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              updated_by VARCHAR(160) DEFAULT NULL,
              PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Le barème d'ouverture : sans lui, aucun colis ne peut être tarifé.
        $pdo->exec('INSERT IGNORE INTO cargo_tariffs (id) VALUES (1)');
    }

    /* ═══════════════════════ Colis ═════════════════════════════════════ */

    private static function parcels(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS cargo_parcels (
              id INT UNSIGNED NOT NULL AUTO_INCREMENT,
              uuid CHAR(36) NOT NULL,

              -- Référence unique, encodée dans le QR Code (ex. CS-2026-8F3K2Q).
              -- `tracking_code` lui est identique quand le destinataire a un
              -- compte ; il diffère pour un destinataire sans compte, à qui
              -- l'on ne communique que ce code.
              reference VARCHAR(40) NOT NULL,
              tracking_code VARCHAR(40) NOT NULL,

              -- ── Marchandise ────────────────────────────────────────────
              product_name VARCHAR(200) DEFAULT NULL,
              description TEXT NOT NULL,
              quantity INT UNSIGNED NOT NULL DEFAULT 1,
              declared_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
              photos TEXT DEFAULT NULL,

              -- ── Parties et trajet ──────────────────────────────────────
              sender_name VARCHAR(160) DEFAULT NULL,
              -- Destinataire complet en JSON : jamais interrogé par le SQL.
              -- Son nom et son téléphone sont recopiés à côté parce que la
              -- recherche porte dessus.
              recipient TEXT DEFAULT NULL,
              recipient_kind VARCHAR(10) NOT NULL DEFAULT 'guest',
              recipient_account_id VARCHAR(60) DEFAULT NULL,
              recipient_name VARCHAR(160) DEFAULT NULL,
              recipient_phone VARCHAR(40) DEFAULT NULL,
              origin_agency_id VARCHAR(40) DEFAULT NULL,
              destination_agency_id VARCHAR(40) DEFAULT NULL,

              -- ── Transport et mesure ────────────────────────────────────
              mode VARCHAR(20) NOT NULL DEFAULT 'sea',
              cbm DECIMAL(10,3) DEFAULT NULL,
              weight_kg DECIMAL(10,3) DEFAULT NULL,

              -- ── Cycle de vie ───────────────────────────────────────────
              status VARCHAR(20) NOT NULL DEFAULT 'preparation',
              preparation_skipped TINYINT(1) NOT NULL DEFAULT 0,

              -- ── Tarification ───────────────────────────────────────────
              -- La décomposition complète vit en JSON ; le total est en
              -- colonne parce que c'est lui qu'on somme et qu'on trie.
              pricing TEXT DEFAULT NULL,
              total DECIMAL(12,2) NOT NULL DEFAULT 0,
              currency CHAR(3) NOT NULL DEFAULT 'XOF',

              -- ── Paiement ───────────────────────────────────────────────
              -- Recalculés à chaque encaissement depuis cargo_payments, et
              -- conservés ici pour que la liste et les compteurs n'aient pas
              -- à agréger la table des règlements à chaque affichage.
              paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
              balance DECIMAL(12,2) NOT NULL DEFAULT 0,
              payment_status VARCHAR(10) NOT NULL DEFAULT 'unpaid',

              shipment_id VARCHAR(40) DEFAULT NULL,

              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              created_by VARCHAR(160) DEFAULT NULL,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

              PRIMARY KEY (id),
              UNIQUE KEY uq_parcels_uuid (uuid),
              UNIQUE KEY uq_parcels_reference (reference),
              KEY idx_parcels_tracking (tracking_code),
              KEY idx_parcels_status (status),
              KEY idx_parcels_mode (mode),
              KEY idx_parcels_origin (origin_agency_id),
              KEY idx_parcels_destination (destination_agency_id),
              KEY idx_parcels_payment (payment_status),
              KEY idx_parcels_shipment (shipment_id),
              -- La liste s'ouvre sur « le plus récent d'abord » : c'est cet
              -- index qui la rend instantanée.
              KEY idx_parcels_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    /**
     * Historique du cycle de vie, une ligne par étape franchie.
     *
     * C'est la table qui répond à « qui a fait quoi, quand, depuis où » —
     * et c'est elle qui alimente le suivi côté client comme le journal
     * côté administration.
     */
    private static function events(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS cargo_parcel_events (
              id INT UNSIGNED NOT NULL AUTO_INCREMENT,
              uuid CHAR(36) NOT NULL,
              parcel_id INT UNSIGNED NOT NULL,
              status VARCHAR(20) NOT NULL,
              -- Date effective de l'étape, distincte de l'horodatage de
              -- saisie : une réception constatée hier et enregistrée ce
              -- matin doit rester datée d'hier.
              date DATETIME NOT NULL,
              recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              agency_id VARCHAR(40) DEFAULT NULL,
              agent_id INT UNSIGNED DEFAULT NULL,
              agent_name VARCHAR(160) DEFAULT NULL,
              note VARCHAR(500) DEFAULT NULL,
              scheduled_departure DATETIME DEFAULT NULL,
              -- D'où vient l'étape : saisie, opération groupée, ou scan.
              via_batch TINYINT(1) NOT NULL DEFAULT 0,
              via_scan TINYINT(1) NOT NULL DEFAULT 0,
              -- La plateforme d'origine, pour lire le journal : 'web' ou 'mobile'.
              source VARCHAR(10) NOT NULL DEFAULT 'web',
              PRIMARY KEY (id),
              UNIQUE KEY uq_events_uuid (uuid),
              KEY idx_events_parcel (parcel_id, date),
              KEY idx_events_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    private static function payments(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS cargo_payments (
              id INT UNSIGNED NOT NULL AUTO_INCREMENT,
              uuid CHAR(36) NOT NULL,
              parcel_id INT UNSIGNED NOT NULL,
              amount DECIMAL(12,2) NOT NULL,
              date DATETIME NOT NULL,
              method VARCHAR(20) NOT NULL DEFAULT 'cash',
              agent_id INT UNSIGNED DEFAULT NULL,
              agent_name VARCHAR(160) DEFAULT NULL,
              reference VARCHAR(60) DEFAULT NULL,
              source VARCHAR(10) NOT NULL DEFAULT 'web',
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              UNIQUE KEY uq_payments_uuid (uuid),
              KEY idx_payments_parcel (parcel_id, date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    /* ═══════════════════════ Expéditions et colisage ═══════════════════ */

    private static function shipments(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS cargo_shipments (
              id VARCHAR(40) NOT NULL,
              bill_of_lading VARCHAR(60) NOT NULL,
              container_number VARCHAR(60) DEFAULT NULL,
              mode VARCHAR(20) NOT NULL DEFAULT 'sea',
              -- Une expédition suit exactement le même cycle qu'un colis.
              status VARCHAR(20) NOT NULL DEFAULT 'preparation',
              carrier VARCHAR(120) DEFAULT NULL,
              vessel VARCHAR(120) DEFAULT NULL,
              consignee TEXT DEFAULT NULL,
              shipper TEXT DEFAULT NULL,
              origin_agency_id VARCHAR(40) DEFAULT NULL,
              destination_agency_id VARCHAR(40) DEFAULT NULL,
              agency_id VARCHAR(40) DEFAULT NULL,
              loading_date DATETIME DEFAULT NULL,
              eta DATETIME DEFAULT NULL,
              -- Totaux recalculés depuis cargo_packing à chaque écriture.
              total_cbm DECIMAL(12,3) NOT NULL DEFAULT 0,
              total_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
              total_packages INT UNSIGNED NOT NULL DEFAULT 0,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              UNIQUE KEY uq_shipments_bl (bill_of_lading),
              KEY idx_shipments_status (status),
              KEY idx_shipments_agency (agency_id),
              KEY idx_shipments_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    /**
     * Réclamations déposées par les clients.
     *
     * Un client qui a un problème — un carton ouvert, un colis qui n'arrive
     * pas, un montant qu'il conteste — appelle l'agence aujourd'hui. La
     * réclamation écrite change trois choses : elle est horodatée, elle ne
     * se perd pas quand la personne qui a décroché part en congé, et elle a
     * un état que le client peut consulter sans rappeler.
     *
     * Ce qui est stocké en dur plutôt que joint :
     *
     *   • `parcel_reference` double `parcel_id`. Le colis peut être supprimé
     *     (marqué) ou n'avoir jamais existé — un client se trompe de
     *     référence, ou réclame sur un envoi dont il n'a que le numéro écrit
     *     sur un papier. La réclamation doit survivre à ça : elle garde ce
     *     que le client a donné.
     *
     *   • `user_name` et `user_phone` sont recopiés. Six mois plus tard, le
     *     compte peut avoir changé de nom ou de numéro ; la réclamation doit
     *     dire qui réclamait AU MOMENT du dépôt, sans quoi l'historique
     *     devient illisible.
     *
     * `photos` est un JSON d'URL, comme sur les colis : c'est la preuve du
     * client, et c'est souvent la seule.
     */
    private static function claims(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS cargo_claims (
              id INT UNSIGNED NOT NULL AUTO_INCREMENT,
              uuid CHAR(36) NOT NULL,
              reference VARCHAR(40) NOT NULL,

              -- Le colis concerné, quand il y en a un. Une réclamation peut
              -- porter sur le service lui-même, sans colis : « personne ne
              -- répond au téléphone de l'agence ».
              parcel_id INT UNSIGNED DEFAULT NULL,
              parcel_reference VARCHAR(40) DEFAULT NULL,

              -- Le réclamant, tel qu'il était au dépôt.
              user_id INT UNSIGNED DEFAULT NULL,
              user_uuid CHAR(36) DEFAULT NULL,
              user_name VARCHAR(160) DEFAULT NULL,
              user_phone VARCHAR(30) DEFAULT NULL,
              user_email VARCHAR(180) DEFAULT NULL,

              -- `subject` classe la réclamation ; `message` est ce que le
              -- client a écrit, mot pour mot, jamais reformulé.
              subject VARCHAR(40) NOT NULL DEFAULT 'autre',
              message TEXT NOT NULL,
              photos TEXT DEFAULT NULL,

              status VARCHAR(20) NOT NULL DEFAULT 'open',

              -- La réponse de l'agence, et qui l'a écrite. Sans le nom, une
              -- réponse contestée ne se remonte à personne.
              response TEXT DEFAULT NULL,
              responded_by VARCHAR(160) DEFAULT NULL,
              responded_at DATETIME DEFAULT NULL,
              closed_at DATETIME DEFAULT NULL,

              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              UNIQUE KEY uq_claims_uuid (uuid),
              UNIQUE KEY uq_claims_reference (reference),
              KEY idx_claims_statut (status),
              KEY idx_claims_client (user_id),
              KEY idx_claims_colis (parcel_id),
              KEY idx_claims_cree (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    /**
     * Journal des consultations par numéro, sans compte.
     *
     * Il ne sert pas à l'archive : il sert à compter. Un point d'entrée
     * public qui répond « voici les colis de ce numéro » est, sans limite,
     * un moyen d'essayer les numéros un par un jusqu'à en trouver qui
     * répondent — huit chiffres, c'est cent millions d'essais en théorie,
     * mais un préfixe d'opérateur en réduit beaucoup, et une machine ne se
     * fatigue pas.
     *
     * On garde donc l'origine et le numéro demandé, le temps d'une journée,
     * pour refuser les rafales. La rétention est courte parce que la donnée
     * n'a pas d'autre usage : c'est un compteur, pas un fichier.
     */
    private static function lookups(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS cargo_lookups (
              id INT UNSIGNED NOT NULL AUTO_INCREMENT,
              ip VARCHAR(45) NOT NULL,
              telephone VARCHAR(32) NOT NULL,
              trouves SMALLINT UNSIGNED NOT NULL DEFAULT 0,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              KEY idx_lookups_ip (ip, created_at),
              KEY idx_lookups_tel (telephone, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Purge paresseuse : une ligne de plus d'un jour ne compte plus dans
        // aucune fenêtre. Sans elle, la table grossirait sans fin pour rien.
        try {
            $pdo->exec('DELETE FROM cargo_lookups WHERE created_at < (NOW() - INTERVAL 2 DAY)');
        } catch (Throwable) {
        }
    }

    /** Lignes du tableau de colisage — le manifeste d'une expédition. */
    private static function packing(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS cargo_packing (
              id INT UNSIGNED NOT NULL AUTO_INCREMENT,
              uuid CHAR(36) NOT NULL,
              shipment_id VARCHAR(40) NOT NULL,
              lot_number VARCHAR(60) DEFAULT NULL,
              bill_of_lading VARCHAR(60) DEFAULT NULL,
              -- Libellé de la marchandise dans les trois langues du produit.
              goods_fr VARCHAR(255) DEFAULT NULL,
              goods_zh VARCHAR(255) DEFAULT NULL,
              goods_en VARCHAR(255) DEFAULT NULL,
              quantity INT UNSIGNED NOT NULL DEFAULT 0,
              unit VARCHAR(10) NOT NULL DEFAULT 'CTN',
              cbm DECIMAL(10,3) NOT NULL DEFAULT 0,
              amount DECIMAL(12,2) NOT NULL DEFAULT 0,
              position INT UNSIGNED NOT NULL DEFAULT 0,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              UNIQUE KEY uq_packing_uuid (uuid),
              KEY idx_packing_shipment (shipment_id, position)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    /* ═══════════════════════ Journal des opérations ════════════════════ */

    /**
     * Ce que les deux Dashboards appellent « Historique ».
     *
     * Une ligne par opération sensible, quelle que soit la plateforme qui
     * l'a déclenchée. `source` dit laquelle : c'est ce qui permet de voir,
     * depuis le web, qu'un agent a changé un statut depuis son téléphone.
     */
    private static function activity(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS cargo_activity (
              id INT UNSIGNED NOT NULL AUTO_INCREMENT,
              uuid CHAR(36) NOT NULL,
              -- 'parcel', 'shipment', 'user', 'tariffs', 'agency'
              entity VARCHAR(20) NOT NULL,
              entity_id VARCHAR(60) DEFAULT NULL,
              reference VARCHAR(60) DEFAULT NULL,
              -- 'create', 'update', 'delete', 'status', 'payment', 'pricing'
              action VARCHAR(20) NOT NULL,
              summary VARCHAR(500) DEFAULT NULL,
              detail TEXT DEFAULT NULL,
              user_id INT UNSIGNED DEFAULT NULL,
              user_name VARCHAR(160) DEFAULT NULL,
              user_role VARCHAR(20) DEFAULT NULL,
              agency_id VARCHAR(40) DEFAULT NULL,
              source VARCHAR(10) NOT NULL DEFAULT 'web',
              ip VARCHAR(45) DEFAULT NULL,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              UNIQUE KEY uq_activity_uuid (uuid),
              KEY idx_activity_entity (entity, entity_id),
              KEY idx_activity_created (created_at),
              KEY idx_activity_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    /* ═══════════════════════ Annuaire des clients ══════════════════════ */

    /**
     * Les destinataires connus du comptoir.
     *
     * Ce n'est PAS la table des comptes. Un destinataire qui vient chercher
     * un colis n'a le plus souvent ni e-mail, ni mot de passe, ni compte sur
     * l'application — l'y inscrire de force obligerait à lui inventer une
     * adresse électronique, laquelle finirait par bloquer sa vraie
     * inscription le jour où il la fait (`uq_users_email`).
     *
     * L'annuaire existe pour une seule raison : qu'un numéro dicté au
     * comptoir suffise à retrouver quelqu'un. Sans lui, le même client est
     * ressaisi à chaque colis, avec une orthographe différente à chaque
     * fois, et personne ne retrouve rien au retrait.
     *
     * `telephone_local` est le numéro réduit à ses chiffres, indicatif
     * retiré. C'est cette colonne qu'on interroge — jamais celle affichée —
     * pour que « +225 07 01 03 40 » et « 07010340 » désignent le même
     * abonné. Elle est unique : deux fiches pour un numéro ramèneraient
     * exactement le désordre que l'annuaire supprime.
     */
    private static function clients(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS cargo_clients (
              id INT UNSIGNED NOT NULL AUTO_INCREMENT,
              uuid CHAR(36) NOT NULL,
              code VARCHAR(20) NOT NULL,

              nom VARCHAR(120) NOT NULL,
              prenom VARCHAR(120) DEFAULT NULL,

              -- Le numéro tel qu'il a été saisi, pour l'afficher comme le
              -- client l'écrit lui-même.
              telephone VARCHAR(40) NOT NULL,
              -- Le même, chiffres seuls, indicatif retiré : c'est la clé
              -- de recherche.
              telephone_local VARCHAR(30) NOT NULL,

              email VARCHAR(180) DEFAULT NULL,
              ville VARCHAR(120) DEFAULT NULL,
              pays VARCHAR(80) DEFAULT NULL,
              notes VARCHAR(300) DEFAULT NULL,

              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              created_by VARCHAR(160) DEFAULT NULL,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

              PRIMARY KEY (id),
              UNIQUE KEY uq_clients_uuid (uuid),
              UNIQUE KEY uq_clients_code (code),
              UNIQUE KEY uq_clients_local (telephone_local),
              KEY idx_clients_nom (nom)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
}
