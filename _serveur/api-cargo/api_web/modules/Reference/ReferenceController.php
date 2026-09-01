<?php
/**
 * CONTRÔLEUR RÉFÉRENTIEL — API DASHBOARD WEB
 *
 *   GET /reference/roles    rôles, permissions et statuts du système
 *   GET /reference/agences  agences du réseau
 *
 * Ces deux listes sont aussi tenues côté Dashboard, pour que ses écrans
 * s'affichent sans attendre un aller-retour. Les exposer permet de vérifier
 * que les deux disent la même chose — et le jour où l'une bouge, c'est le
 * serveur qui tranche.
 */

declare(strict_types=1);

namespace Modules\Reference;

use Core\Auth;
use Core\Response;
use Domain\Agencies;
use Domain\Roles;

final class ReferenceController
{
    public function roles(): never
    {
        Auth::require();
        Response::ok(Roles::payload());
    }

    public function agencies(): never
    {
        Auth::require();
        Response::ok(Agencies::all());
    }
}
