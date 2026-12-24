<?php

namespace App\Http\Controllers\Concerns;

use App\Services\OoredooPrivileges\OpDashboardService;
use App\Services\OoredooPrivileges\OpParametresInvalidesException;
use App\Services\OoredooPrivileges\OpPeriodeInvalideException;
use App\Services\OoredooPrivileges\OpRevenus;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Réponses JSON de l'API du dashboard Ooredoo Privilèges : masquage des revenus côté serveur,
 * erreurs de validation en 422 avec des messages en français, pannes isolées.
 */
trait RepondOoredooPrivileges
{
    /**
     * Exécute une action de l'API et convertit ses erreurs en réponses JSON.
     *
     * @param  callable(): JsonResponse  $action
     */
    protected function executer(Request $request, callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (OpPeriodeInvalideException $e) {
            return $this->refuser([$e->champ() => [$e->getMessage()]]);
        } catch (OpParametresInvalidesException $e) {
            return $this->refuser($e->erreurs());
        } catch (ModelNotFoundException $e) {
            return $this->introuvable('Élément introuvable.');
        } catch (Throwable $e) {
            // Panne inattendue (table absente, base indisponible) : journalisée, jamais détaillée au client.
            report($e);

            return response()->json(['message' => OpDashboardService::MESSAGE_INDISPONIBLE], 503)
                ->header('Cache-Control', 'no-store, private');
        }
    }

    /**
     * Réponse de données. Si les revenus sont masqués pour le compte connecté, tous les montants
     * sont retirés ici, côté serveur (cahier des charges §9) ; la mention des revenus et
     * l'indicateur « revenus_masques » accompagnent toujours la réponse.
     *
     * @param  array<string, mixed>  $donnees
     * @param  bool  $revalidable  true : le navigateur peut garder la réponse et la revalider (ETag) ;
     *                             false : jamais conservée (réglages, comptes)
     */
    protected function repondre(Request $request, array $donnees, int $statut = 200, bool $revalidable = true): JsonResponse
    {
        $masques = (bool) optional($request->user())->opRevenusMasques();
        if ($masques) {
            $donnees = OpRevenus::masquer($donnees);
        }

        $donnees['revenus_masques'] = $masques;
        $donnees['mention_revenus'] = OpRevenus::MENTION;

        $reponse = response()->json($donnees, $statut, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (! $revalidable || $statut !== 200 || ! $request->isMethod('GET')) {
            return $reponse->header('Cache-Control', 'no-store, private');
        }

        // Cache privé, revalidé à chaque appel : jamais de chiffres périmés ni partagés entre comptes.
        $reponse->setEtag(md5((string) $reponse->getContent()));
        $reponse->headers->set('Cache-Control', 'private, no-cache, must-revalidate');
        $reponse->isNotModified($request);

        return $reponse;
    }

    /**
     * Erreur de validation (422), au format des erreurs Laravel : {message, errors: {champ: [messages]}}.
     *
     * @param  array<string, list<string>>  $erreurs
     */
    protected function refuser(array $erreurs): JsonResponse
    {
        $premier = reset($erreurs);

        return response()->json([
            'message' => is_array($premier) && $premier !== [] ? (string) reset($premier) : 'Demande invalide.',
            'errors' => $erreurs,
        ], 422, [], JSON_UNESCAPED_UNICODE)->header('Cache-Control', 'no-store, private');
    }

    protected function introuvable(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 404, [], JSON_UNESCAPED_UNICODE)
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Paramètre de requête sous forme de texte ; une valeur non scalaire (tableau) devient
     * une valeur invalide plutôt qu'une erreur de type.
     */
    protected function texte(Request $request, string $cle): ?string
    {
        $valeur = $request->query($cle);
        if ($valeur === null) {
            return null;
        }

        return is_scalar($valeur) ? trim((string) $valeur) : '?';
    }
}
