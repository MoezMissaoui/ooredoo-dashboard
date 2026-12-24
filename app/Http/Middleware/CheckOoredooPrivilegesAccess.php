<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accès au dashboard Ooredoo Privilèges (boutique 16) : compte personnel uniquement,
 * jamais de lien public ni de lien signé (cahier des charges §9).
 *
 *  - non connecté : 401 en JSON, sinon redirection vers la page de connexion ;
 *  - connecté mais non autorisé (autre opérateur, sub-store) : 403 ;
 *  - paramètre « gestion » : réservé aux comptes qui peuvent modifier les réglages.
 *
 * Les réponses sont en JSON pour les routes /ooredoo-privileges/api/* et pour toute
 * requête qui attend du JSON.
 */
class CheckOoredooPrivilegesAccess
{
    public const NIVEAU_GESTION = 'gestion';

    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     * @param  string|null  $niveau  null = consultation ; 'gestion' = modification des réglages
     */
    public function handle(Request $request, Closure $next, ?string $niveau = null): Response
    {
        $utilisateur = $request->user();

        if (! $utilisateur) {
            if ($this->attendJson($request)) {
                return response()->json(['message' => 'Authentification requise.'], 401);
            }

            return redirect()->guest(route('auth.login'));
        }

        if (! $utilisateur->canAccessOoredooPrivileges()) {
            return $this->refuser($request, 'Accès refusé au dashboard Ooredoo Privilèges.');
        }

        if ($niveau === self::NIVEAU_GESTION && ! $utilisateur->canManageOoredooPrivileges()) {
            return $this->refuser(
                $request,
                'Action réservée aux administrateurs Club Privilèges : votre accès est en lecture seule.'
            );
        }

        return $next($request);
    }

    private function refuser(Request $request, string $message): Response
    {
        if ($this->attendJson($request)) {
            return response()->json(['message' => $message], 403);
        }

        abort(403, $message);
    }

    private function attendJson(Request $request): bool
    {
        return $request->expectsJson() || $request->is('ooredoo-privileges/api', 'ooredoo-privileges/api/*');
    }
}
