<?php

namespace App\Services\OoredooPrivileges;

use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Écriture des réglages de la rubrique rangés dans users.preferences['ooredoo_privileges'] :
 * la vue du compte (« vue ») et le masquage des revenus (« masquer_revenus »).
 *
 * Ces deux réglages vivent dans la même colonne JSON et sont écrits par deux personnes
 * différentes (le compte lui-même pour sa vue, un gestionnaire pour le masquage). Chaque
 * écriture relit donc la ligne en base, verrouillée, et ne modifie que sa propre clé : une
 * écriture partie d'une copie plus ancienne des préférences ne peut pas annuler l'autre
 * (par exemple réafficher des revenus qu'un gestionnaire vient de masquer).
 */
final class OpPreferences
{
    private const CLE = 'ooredoo_privileges';

    /**
     * Applique une modification aux réglages de la rubrique d'un compte, de façon atomique.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $modification  reçoit les réglages
     *                                                                             lus en base, rend les nouveaux
     *
     * @throws ModelNotFoundException si le compte n'existe plus
     */
    public static function modifier(User $utilisateur, callable $modification): void
    {
        $connexion = $utilisateur->getConnectionName();

        DB::connection($connexion)->transaction(static function () use ($utilisateur, $modification): void {
            /** @var User $frais */
            $frais = User::query()->whereKey($utilisateur->getKey())->lockForUpdate()->firstOrFail();

            $preferences = is_array($frais->preferences) ? $frais->preferences : [];
            $reglages = is_array($preferences[self::CLE] ?? null) ? $preferences[self::CLE] : [];

            $reglages = $modification($reglages);

            if ($reglages === []) {
                unset($preferences[self::CLE]);
            } else {
                $preferences[self::CLE] = $reglages;
            }

            $frais->preferences = $preferences;
            $frais->save();

            // L'instance reçue (souvent le compte connecté, chargé au début de la requête) suit l'état
            // écrit : la réponse est construite avec les réglages réellement en base.
            $utilisateur->setRawAttributes(
                array_merge($utilisateur->getAttributes(), ['preferences' => $frais->getAttributes()['preferences'] ?? null])
            );
            $utilisateur->syncOriginalAttribute('preferences');
        });
    }
}
