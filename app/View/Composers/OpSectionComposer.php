<?php

namespace App\View\Composers;

use App\Models\User;
use App\Services\OoredooPrivileges\OpBootstrap;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Throwable;

/**
 * Fournit $bootstrap à la vue partielle « ooredoo-privileges.section » (onglet Ooredoo Privilèges
 * du tableau de bord).
 *
 *  - $opAutorise : le compte connecté peut consulter la rubrique (User::canAccessOoredooPrivileges) ;
 *  - $bootstrap  : objet de départ (OpBootstrap), ou null si le compte n'est pas autorisé ou si
 *    sa construction a échoué — une panne de la rubrique ne doit jamais casser le tableau de bord.
 */
class OpSectionComposer
{
    public function compose(View $view): void
    {
        $utilisateur = Auth::user();
        $autorise = $utilisateur instanceof User && $utilisateur->canAccessOoredooPrivileges();
        $bootstrap = null;

        if ($autorise) {
            try {
                $bootstrap = app(OpBootstrap::class)->pour($utilisateur);
            } catch (Throwable $e) {
                report($e);
            }
        }

        $view->with('opAutorise', $autorise)->with('bootstrap', $bootstrap);
    }
}
