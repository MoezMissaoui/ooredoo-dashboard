<?php

namespace App\Services\OoredooPrivileges;

use InvalidArgumentException;

/**
 * Réglage refusé (seuil d'alerte ou date de communication invalide).
 *
 * Les messages sont en français et peuvent être affichés tels quels à l'utilisateur.
 */
class OpParametresInvalidesException extends InvalidArgumentException
{
    /** @var array<string, list<string>> */
    private array $erreurs;

    /**
     * @param  array<string, list<string>>  $erreurs  Messages par champ, exemple : ['nouveaux.seuil' => ['…']]
     */
    public function __construct(array $erreurs)
    {
        $this->erreurs = $erreurs;

        $premier = reset($erreurs);
        parent::__construct(is_array($premier) && $premier !== [] ? (string) reset($premier) : 'Réglage invalide.');
    }

    /**
     * Messages d'erreur par champ.
     *
     * @return array<string, list<string>>
     */
    public function erreurs(): array
    {
        return $this->erreurs;
    }

    /**
     * Filet de sécurité : si personne n'attrape l'exception, une requête JSON reçoit un 422
     * au format des erreurs de validation Laravel. Les requêtes de page gardent le traitement par défaut.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse|false
     */
    public function render($request)
    {
        if (! $request->expectsJson()) {
            return false;
        }

        return response()->json([
            'message' => $this->getMessage(),
            'errors' => $this->erreurs,
        ], 422);
    }
}
