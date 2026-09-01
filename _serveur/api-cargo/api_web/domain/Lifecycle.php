<?php
/**
 * CYCLE DE VIE, TRANSPORT ET TARIFICATION — DOMAINE PARTAGÉ
 *
 * Les règles écrites ici sont celles que les deux Dashboards appliquaient
 * déjà chacun de son côté :
 *   • `types/parcel.ts`      dans l'application Mobile
 *   • `src/lib/status.js` et `src/lib/parcels.js` dans le Dashboard Web
 *
 * Les avoir en trois exemplaires marchait tant que personne n'écrivait en
 * base. À partir du moment où les deux interfaces partagent les mêmes
 * lignes, c'est le serveur qui doit trancher : un colis passé « arrivé »
 * depuis un téléphone doit être refusé exactement comme il le serait depuis
 * le navigateur. Les deux fronts gardent leurs règles pour griser un bouton
 * avant le clic ; celles-ci sont celles qui font foi.
 */

declare(strict_types=1);

namespace Domain;

final class Lifecycle
{
    /**
     * Les cinq étapes, dans l'ordre.
     *
     * 1. preparation — facultative : sautée quand l'agence ne prépare pas le colis
     * 2. received    — pris en charge à l'entrepôt, envoi programmable
     * 3. departed    — départ confirmé depuis la Chine ou la Turquie
     * 4. arrived     — arrivé dans la ville de destination
     * 5. collected   — remis au destinataire
     */
    public const STATUSES = ['preparation', 'received', 'departed', 'arrived', 'collected'];

    /**
     * Étape zéro : le colis est annoncé, pas encore arrivé à l'entrepôt.
     *
     * Elle ne concerne que les colis déclarés par un client depuis
     * l'application : il dit ce qu'il a commandé, le colis existe dans son
     * suivi, mais rien n'est encore entre nos mains. L'agent le fait passer
     * en « Reçu » quand il le constate physiquement.
     *
     * Elle est tenue à part de STATUSES pour que les cinq étapes du cycle
     * restent les cinq étapes du cycle : rien ne bouge pour un colis
     * enregistré par un agent, et les deux Dashboards continuent d'afficher
     * la même frise.
     */
    public const AWAITING = 'awaiting';

    /** Étape à laquelle le suivi commence lorsque la préparation est sautée. */
    public const FIRST_MANDATORY = 'received';

    /**
     * Dernière étape : le colis est remis, il n'est plus entre nos mains.
     *
     * Nommée parce que plusieurs endroits ont besoin de dire « après ça, on
     * ne touche plus à rien » — le client ne complète plus son descriptif,
     * le statut d'une expédition ne redescend plus sur ce colis. La chaîne
     * écrite en dur à trois endroits finit toujours par diverger d'un.
     */
    public const COLLECTED = 'collected';

    /** Tous les états qu'une ligne peut porter, étape zéro comprise. */
    public static function allStatuses(): array
    {
        return array_merge([self::AWAITING], self::STATUSES);
    }

    public const MODES = ['sea', 'air', 'groupage'];

    public const PAYMENT_STATUSES = ['paid', 'partial', 'unpaid'];

    public const PAYMENT_METHODS = ['cash', 'mobile_money', 'transfer', 'card'];

    public const PACKING_UNITS = ['CTN', 'PCS', 'PKG', 'BOX'];

    /**
     * Anciens libellés rencontrés dans les jeux de données du Dashboard Web
     * avant l'alignement sur le vocabulaire du mobile. Ils sont traduits à
     * la lecture plutôt que refusés : une donnée ancienne ne doit pas faire
     * échouer une requête.
     */
    public const LEGACY = [
        'en_preparation' => 'preparation',
        'recu'           => 'received',
        'en_transit'     => 'departed',
        'parti'          => 'departed',
        'arrive'         => 'arrived',
        'livre'          => 'collected',
        'retire'         => 'collected',
    ];

    public static function normalizeStatus(?string $status): ?string
    {
        $value = strtolower(trim((string) $status));
        $value = self::LEGACY[$value] ?? $value;

        return in_array($value, self::allStatuses(), true) ? $value : null;
    }

    /**
     * Rang de l'étape dans l'ordre complet, étape zéro comprise.
     * « À recevoir » vaut 0, « Préparation » 1, et ainsi de suite.
     */
    public static function indexOf(string $status): int
    {
        $index = array_search($status, self::allStatuses(), true);
        return $index === false ? -1 : (int) $index;
    }

    /**
     * Le cycle réellement applicable à ce colis.
     *
     * @param bool $declaredByClient le colis a été annoncé depuis l'application
     */
    public static function cycleFor(bool $preparationSkipped, bool $declaredByClient = false): array
    {
        $cycle = $preparationSkipped ? array_slice(self::STATUSES, 1) : self::STATUSES;

        return $declaredByClient ? array_merge([self::AWAITING], $cycle) : $cycle;
    }

    /** Étape suivante possible, ou null si le colis est déjà retiré. */
    public static function next(string $status, bool $preparationSkipped = false): ?string
    {
        // Depuis l'étape zéro, la suite dépend de ce que fait l'agence :
        // elle prépare le colis, ou elle le reçoit directement.
        if ($status === self::AWAITING) {
            return $preparationSkipped ? self::FIRST_MANDATORY : 'preparation';
        }

        $tous = self::allStatuses();
        $i    = self::indexOf($status);

        return $i >= 0 && $i < count($tous) - 1 ? $tous[$i + 1] : null;
    }

    /**
     * Une transition est-elle acceptable ?
     *
     * On avance d'une étape à la fois. Reculer est autorisé — une erreur de
     * saisie doit pouvoir se corriger — mais sauter des étapes ne l'est pas :
     * un colis ne peut pas arriver sans être parti, et l'historique n'aurait
     * plus de sens.
     */
    public static function canMove(string $from, string $to, bool $preparationSkipped): ?string
    {
        if (!in_array($to, self::allStatuses(), true)) {
            return 'Statut inconnu.';
        }

        // On ne remet pas un colis « à recevoir » : cette étape dit qu'il
        // n'est pas encore entre nos mains, et il l'est forcément une fois
        // qu'on l'a constaté.
        if ($to === self::AWAITING) {
            return 'Un colis déjà pris en charge ne peut pas redevenir « à recevoir ».';
        }

        // Depuis l'étape zéro, préparation et réception sont toutes deux
        // acceptables : certaines agences conditionnent, d'autres non.
        if ($from === self::AWAITING) {
            return in_array($to, ['preparation', self::FIRST_MANDATORY], true)
                ? null
                : 'Depuis « À recevoir », le colis passe d’abord en préparation ou en réception.';
        }

        if ($preparationSkipped && $to === 'preparation') {
            return "Ce colis n'est pas passé par la préparation : son suivi commence à la réception.";
        }

        $from_i = self::indexOf($from);
        $to_i   = self::indexOf($to);

        if ($from_i === $to_i) {
            return 'Le colis est déjà à cette étape.';
        }

        // Un saut en avant de plus d'une étape laisserait des trous dans
        // l'historique : on refuse et on nomme l'étape manquante.
        if ($to_i > $from_i + 1) {
            $manquante = self::STATUSES[$from_i + 1];
            if (!($preparationSkipped && $manquante === 'preparation')) {
                return 'Étape « ' . self::label($manquante) . ' » manquante : le cycle se suit dans l’ordre.';
            }
        }

        return null;
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::AWAITING => 'À recevoir',
            'preparation' => 'En préparation',
            'received'    => 'Reçu',
            'departed'    => 'Parti',
            'arrived'     => 'Arrivé',
            'collected'   => 'Retiré',
            default       => $status,
        };
    }

    /**
     * La permission qu'il faut détenir pour poser cette étape.
     *
     * L'étape zéro n'en a pas : elle n'est jamais « posée » par le
     * personnel, c'est l'état de départ d'une déclaration client.
     */
    public static function permissionFor(string $status): string
    {
        return 'status.' . $status;
    }

    /* ═══════════════════════ Transport ═════════════════════════════════ */

    public static function normalizeMode(?string $mode): ?string
    {
        $value = strtolower(trim((string) $mode));
        $value = match ($value) {
            'maritime', 'mer' => 'sea',
            'aerien', 'aérien', 'avion' => 'air',
            'groupe', 'groupé' => 'groupage',
            default => $value,
        };

        return in_array($value, self::MODES, true) ? $value : null;
    }

    /** Maritime et groupage se facturent au CBM, l'aérien au kilogramme. */
    public static function unitFor(string $mode): string
    {
        return $mode === 'air' ? 'kg' : 'cbm';
    }

    /* ═══════════════════════ Tarification ══════════════════════════════ */

    /**
     * Calcule la décomposition d'un montant.
     *
     * Le résultat est conservé tel quel sur le colis : c'est lui qui permet,
     * six mois plus tard, d'expliquer un total sans deviner quel barème
     * s'appliquait. `tariffRevision` verrouille cette explication.
     *
     * @param array $tariffs barème courant, tel que rendu par TariffRepository
     */
    public static function price(
        string $mode,
        float $measure,
        array $tariffs,
        ?float $discountPercent = null,
        ?string $discountReason = null,
        ?string $computedBy = null,
        float $transferFee = 0.0,
        ?float $unitRateOverride = null,
    ): array {
        $unit = self::unitFor($mode);

        $baremeRate = match ($mode) {
            'air'      => (float) $tariffs['airPerKg'],
            'groupage' => (float) $tariffs['groupagePerCbm'],
            default    => (float) $tariffs['seaPerCbm'],
        };

        /*
         * Tarif négocié pour ce colis.
         *
         * Un client régulier obtient un prix au mètre cube qui n'est pas
         * celui du barème. On le porte ici, sur le colis, plutôt que par une
         * remise en pourcentage : au comptoir on annonce « 40 000 le cube »,
         * pas « 11 % de remise », et c'est le premier chiffre que le client
         * vérifiera sur sa facture.
         *
         * Le tarif du barème est conservé à côté (`baseRate`) : c'est lui
         * qui permet, six mois plus tard, de dire de combien on est
         * descendu — et pour qui.
         */
        $negocie  = $unitRateOverride !== null && $unitRateOverride >= 0;
        $unitRate = $negocie ? round($unitRateOverride, 2) : $baremeRate;

        $baseAmount  = round($measure * $unitRate, 2);
        $handlingFee = (float) $tariffs['handlingFee'];

        // Faute de remise particulière, celle du barème s'applique.
        $percent = $discountPercent ?? (float) $tariffs['globalDiscountPercent'];
        $percent = max(0.0, min(100.0, $percent));

        $discountAmount = round(($baseAmount + $handlingFee) * $percent / 100, 2);

        /*
         * Le transfert vers l'intérieur — Bouaké aujourd'hui — s'ajoute
         * APRÈS la remise, et jamais avant.
         *
         * La remise porte sur le transport que CARGO STAR assure ;
         * l'acheminement par la route depuis Abidjan est payé à un
         * transporteur tiers. L'inclure dans l'assiette de la remise
         * reviendrait à en offrir une part sans l'avoir décidé.
         */
        $transfer      = round(max(0.0, $transferFee), 2);
        $computedTotal = round(max(0.0, $baseAmount + $handlingFee - $discountAmount + $transfer), 2);

        return [
            'mode'            => $mode,
            'unit'            => $unit,
            'measure'         => round($measure, 3),
            'unitRate'        => $unitRate,
            // Le tarif du barème, gardé même quand il n'est pas celui
            // appliqué : sans lui, l'écart consenti n'est plus calculable.
            'baseRate'        => $baremeRate,
            'unitRateOverride' => $negocie ? $unitRate : null,
            'baseAmount'      => $baseAmount,
            'handlingFee'     => $handlingFee,
            'discountPercent' => $percent,
            'discountAmount'  => $discountAmount,
            'discountReason'  => $discountReason,
            'transferFee'     => $transfer,
            'computedTotal'   => $computedTotal,
            'manualTotal'     => null,
            'manualReason'    => null,
            'manualBy'        => null,
            'total'           => $computedTotal,
            'currency'        => $tariffs['currency'] ?? 'XOF',
            'tariffRevision'  => (int) ($tariffs['revision'] ?? 1),
            'computedAt'      => date('c'),
            'computedBy'      => $computedBy,
        ];
    }

    /** Statut de règlement déduit du montant dû et de ce qui a été encaissé. */
    public static function paymentStatus(float $total, float $paid): string
    {
        if ($paid <= 0) {
            return 'unpaid';
        }

        // La tolérance évite qu'un centime d'arrondi laisse un colis
        // « partiellement payé » alors qu'il est soldé.
        return $paid + 0.001 >= $total ? 'paid' : 'partial';
    }

    /**
     * Référence CARGO STAR — ex. CS-2026-8F3K2Q.
     *
     * Six caractères tirés d'un alphabet sans I, O, 0 ni 1 : ces
     * quatre-là se confondent à l'œil comme au scanner, et une référence se
     * lit parfois à voix haute au téléphone.
     */
    public static function makeReference(): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $suffixe  = '';

        for ($i = 0; $i < 6; $i++) {
            $suffixe .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return 'CS-' . date('Y') . '-' . $suffixe;
    }
}
