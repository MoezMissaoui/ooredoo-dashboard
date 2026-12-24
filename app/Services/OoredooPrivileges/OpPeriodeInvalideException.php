<?php

namespace App\Services\OoredooPrivileges;

use InvalidArgumentException;

/**
 * Période refusée (dates mal formées, hors bornes, raccourci inconnu).
 *
 * Le message est en français et peut être affiché tel quel à l'utilisateur.
 */
class OpPeriodeInvalideException extends InvalidArgumentException
{
    private string $champ;

    /**
     * @param  string  $message  Message affichable
     * @param  string  $champ  Champ fautif : 'debut', 'fin' ou 'raccourci'
     */
    public function __construct(string $message, string $champ = 'debut')
    {
        parent::__construct($message);
        $this->champ = $champ;
    }

    /**
     * Champ du filtre à l'origine du refus ('debut', 'fin' ou 'raccourci').
     */
    public function champ(): string
    {
        return $this->champ;
    }

    /**
     * Filet de sécurité : si personne n'attrape l'exception, une requête JSON reçoit un 422
     * lisible plutôt qu'une erreur 500. Les requêtes de page gardent le traitement par défaut.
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
            'errors' => [$this->champ => [$this->getMessage()]],
        ], 422);
    }
}
