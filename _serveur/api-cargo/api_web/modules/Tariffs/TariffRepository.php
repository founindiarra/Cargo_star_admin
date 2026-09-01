<?php
/**
 * BARÈME — ACCÈS AUX DONNÉES
 *
 * Une seule ligne en base, versionnée. Les deux Dashboards l'écrivent, les
 * deux la lisent, et chaque colis conserve le numéro de révision qui a servi
 * à le tarifer : c'est ce qui rend un montant explicable après coup.
 */

declare(strict_types=1);

namespace Modules\Tariffs;

use Config\Database;

final class TariffRepository
{
    /** Le barème courant, dans le vocabulaire du métier. */
    public function current(): array
    {
        $row = Database::pdo()->query('SELECT * FROM cargo_tariffs WHERE id = 1 LIMIT 1')->fetch();

        // La migration insère toujours la ligne 1 ; si elle manque malgré
        // tout, on rend des valeurs cohérentes plutôt que de faire échouer
        // toute tarification.
        if (!$row) {
            return [
                // Zéro plutôt qu'un montant d'exemple : un tarif inventé
                // finirait sur la facture d'un vrai client.
                'seaPerCbm' => 0.0, 'groupagePerCbm' => 0.0, 'airPerKg' => 0.0,
                'handlingFee' => 0.0, 'globalDiscountPercent' => 0.0,
                'currency' => 'XOF', 'revision' => 1,
                'updatedAt' => date('c'), 'updatedBy' => null,
            ];
        }

        return [
            'seaPerCbm'             => (float) $row['sea_per_cbm'],
            'groupagePerCbm'        => (float) $row['groupage_per_cbm'],
            'airPerKg'              => (float) $row['air_per_kg'],
            'handlingFee'           => (float) $row['handling_fee'],
            'globalDiscountPercent' => (float) $row['global_discount_percent'],
            'currency'              => $row['currency'] ?: 'XOF',
            'revision'              => (int) $row['revision'],
            'updatedAt'             => $row['updated_at'],
            'updatedBy'             => $row['updated_by'],
        ];
    }

    /**
     * Enregistre un nouveau barème et incrémente la révision.
     *
     * Les colis déjà tarifés ne bougent pas : leur montant a été calculé
     * avec l'ancien barème, et le recalculer changerait des factures déjà
     * remises. Seuls les colis créés ensuite utilisent le nouveau.
     */
    public function save(array $valeurs, ?string $par): array
    {
        $courant = $this->current();

        Database::pdo()->prepare('
            UPDATE cargo_tariffs SET
              sea_per_cbm = ?, groupage_per_cbm = ?, air_per_kg = ?,
              handling_fee = ?, global_discount_percent = ?, currency = ?,
              revision = revision + 1, updated_by = ?
            WHERE id = 1
        ')->execute([
            $valeurs['seaPerCbm']             ?? $courant['seaPerCbm'],
            $valeurs['groupagePerCbm']        ?? $courant['groupagePerCbm'],
            $valeurs['airPerKg']              ?? $courant['airPerKg'],
            $valeurs['handlingFee']           ?? $courant['handlingFee'],
            $valeurs['globalDiscountPercent'] ?? $courant['globalDiscountPercent'],
            $valeurs['currency']              ?? $courant['currency'],
            $par,
        ]);

        return $this->current();
    }
}
