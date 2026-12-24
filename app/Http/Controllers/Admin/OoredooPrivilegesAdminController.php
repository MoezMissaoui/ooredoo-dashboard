<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\RepondOoredooPrivileges;
use App\Http\Controllers\Controller;
use App\Http\Controllers\OoredooPrivilegesController;
use App\Models\User;
use App\Services\OoredooPrivileges\OpIndicateurs;
use App\Services\OoredooPrivileges\OpParametres;
use App\Services\OoredooPrivileges\OpParametresInvalidesException;
use App\Services\OoredooPrivileges\OpPreferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Dashboard Ooredoo Privilèges — réglages, réservés aux comptes qui peuvent les modifier
 * (super admin et admin Club Privilèges ; middleware « check.op:gestion »). Tous les autres
 * comptes sont en lecture seule et reçoivent 403.
 *
 * Mêmes conventions que OoredooPrivilegesController (JSON, erreurs 422 en français, X-CSRF-TOKEN).
 * Ces réponses ne sont jamais conservées par le navigateur (Cache-Control: no-store).
 *
 * GET    /ooredoo-privileges/api/parametres
 *   {seuils: {<indicateur>: {sens: baisse|hausse, seuil, unite: pct|points, niveau: alerte|surveiller}},
 *    seuils_par_defaut: {…}, seuils_personnalises: bool,
 *    indicateurs: [{cle, libelle, unite_variation, regle}],
 *    options: {sens: [baisse, hausse], niveaux: [{code, libelle}], seuil_max},
 *    communications: [{id, date, heure, libelle}]}
 * PUT    /ooredoo-privileges/api/parametres/seuils   corps {seuils: {nouveaux: {seuil: 25}, ...}} (partiel accepté)
 *   -> {seuils, seuils_par_defaut, seuils_personnalises, indicateurs}
 * DELETE /ooredoo-privileges/api/parametres/seuils   -> idem, seuils du cahier des charges rétablis
 *
 * POST   /ooredoo-privileges/api/communications       corps {date, heure, libelle} -> 201 {communication, communications}
 * PUT    /ooredoo-privileges/api/communications/{id}  corps partiel               -> {communication, communications}
 * DELETE /ooredoo-privileges/api/communications/{id}                              -> {supprime: true, communications}
 *
 * GET    /ooredoo-privileges/api/utilisateurs
 *   {utilisateurs: [{id, nom, email, role, role_libelle, plateforme, operateur, peut_gerer, masquer_revenus}]}
 *   Comptes du dashboard uniquement (personnel et équipe Ooredoo) : ce ne sont pas des données de clients.
 * PUT    /ooredoo-privileges/api/utilisateurs/{id}/revenus   corps {masquer: true|false} -> {utilisateur: {…}}
 */
class OoredooPrivilegesAdminController extends Controller
{
    use RepondOoredooPrivileges;

    /**
     * Réglages, relus à chaque appel : une instance gardée d'une requête à l'autre (worker
     * persistant, tests) rendrait des valeurs périmées.
     */
    private function reglages(): OpParametres
    {
        return app(OpParametres::class);
    }

    /** Seuils d'alerte et dates de communication. */
    public function parametres(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            return $this->repondre($request, $this->seuils() + [
                'options' => [
                    'sens' => OpIndicateurs::SENS,
                    'niveaux' => array_map(static fn (string $niveau): array => [
                        'code' => $niveau,
                        'libelle' => OpIndicateurs::STATUTS[$niveau],
                    ], OpIndicateurs::NIVEAUX),
                    'seuil_max' => OpParametres::SEUIL_MAX,
                ],
                'communications' => $this->reglages()->communications(),
            ], 200, false);
        });
    }

    /** Modifie un ou plusieurs seuils d'alerte (sans toucher au code, cahier des charges §2). */
    public function enregistrerSeuils(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            $seuils = $request->input('seuils');
            if (! is_array($seuils)) {
                throw new OpParametresInvalidesException(['seuils' => ['Aucun seuil à enregistrer.']]);
            }

            $this->reglages()->enregistrerSeuils($seuils, (int) $request->user()->getKey());

            return $this->repondre($request, $this->seuils(), 200, false);
        });
    }

    /** Rétablit les seuils du cahier des charges. */
    public function reinitialiserSeuils(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            $this->reglages()->reinitialiserSeuils();

            return $this->repondre($request, $this->seuils(), 200, false);
        });
    }

    /** Ajoute une date de communication (bloc 10). */
    public function creerCommunication(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            $communication = $this->reglages()->creerCommunication(
                $request->only(['date', 'heure', 'libelle']),
                (int) $request->user()->getKey()
            );

            return $this->repondre($request, [
                'communication' => $communication,
                'communications' => $this->reglages()->communications(),
            ], 201, false);
        });
    }

    /** Modifie une date de communication ; les champs absents gardent leur valeur. */
    public function modifierCommunication(Request $request, string $id): JsonResponse
    {
        return $this->executer($request, function () use ($request, $id) {
            $communication = $this->reglages()->modifierCommunication(
                (int) $id,
                $request->only(['date', 'heure', 'libelle'])
            );

            return $this->repondre($request, [
                'communication' => $communication,
                'communications' => $this->reglages()->communications(),
            ], 200, false);
        });
    }

    /** Supprime une date de communication. */
    public function supprimerCommunication(Request $request, string $id): JsonResponse
    {
        return $this->executer($request, function () use ($request, $id) {
            if (! $this->reglages()->supprimerCommunication((int) $id)) {
                return $this->introuvable('Date de communication introuvable.');
            }

            return $this->repondre($request, [
                'supprime' => true,
                'communications' => $this->reglages()->communications(),
            ], 200, false);
        });
    }

    /** Comptes qui ont accès au dashboard, avec leur réglage « masquer les revenus ». */
    public function utilisateurs(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            $utilisateurs = User::query()
                ->with(['role', 'operators'])
                ->where('status', 'active')
                ->orderBy('name')
                ->orderBy('id')
                ->get()
                ->filter(static fn (User $utilisateur): bool => $utilisateur->canAccessOoredooPrivileges())
                ->map(fn (User $utilisateur): array => $this->resume($utilisateur))
                ->values()
                ->all();

            return $this->repondre($request, ['utilisateurs' => $utilisateurs], 200, false);
        });
    }

    /** Masque ou affiche les revenus pour un compte (réglage par profil, cahier des charges §9). */
    public function revenus(Request $request, string $user): JsonResponse
    {
        return $this->executer($request, function () use ($request, $user) {
            // Valeur explicite exigée : une valeur absente ne doit jamais réafficher les revenus.
            $brut = $request->input('masquer');
            $masquer = in_array($brut, [true, 1, '1', 'true'], true)
                ? true
                : (in_array($brut, [false, 0, '0', 'false'], true) ? false : null);
            if ($masquer === null) {
                throw new OpParametresInvalidesException([
                    'masquer' => ['Indiquer « masquer » : true pour masquer les revenus, false pour les afficher.'],
                ]);
            }

            $utilisateur = User::query()->with(['role', 'operators'])->find((int) $user);
            if (! $utilisateur || ! $utilisateur->canAccessOoredooPrivileges()) {
                return $this->introuvable('Compte introuvable ou sans accès au dashboard Ooredoo Privilèges.');
            }

            // Écriture atomique de la seule clé « masquer_revenus » : la vue que le compte enregistre
            // au même moment n'est pas écrasée, et ne peut pas écraser ce réglage (voir OpPreferences).
            OpPreferences::modifier($utilisateur, static function (array $reglages) use ($masquer): array {
                $reglages['masquer_revenus'] = $masquer;

                return $reglages;
            });

            return $this->repondre($request, ['utilisateur' => $this->resume($utilisateur)], 200, false);
        });
    }

    // ------------------------------------------------------------------

    /**
     * @return array{seuils: array<string, array<string, mixed>>, seuils_par_defaut: array<string, array<string, mixed>>,
     *               seuils_personnalises: bool, indicateurs: list<array<string, string>>}
     */
    private function seuils(): array
    {
        $seuils = $this->reglages()->seuils();

        return [
            'seuils' => $seuils,
            'seuils_par_defaut' => $this->reglages()->seuilsParDefaut(),
            'seuils_personnalises' => $this->reglages()->seuilsPersonnalises(),
            'indicateurs' => array_map(static fn (string $cle): array => [
                'cle' => $cle,
                'libelle' => OpIndicateurs::LIBELLES[$cle],
                'unite_variation' => OpIndicateurs::UNITES_VARIATION[$cle],
                'regle' => OpIndicateurs::regle($seuils[$cle]),
            ], OpIndicateurs::INDICATEURS),
        ];
    }

    /**
     * Résumé d'un compte du dashboard. Les relations « role » et « operators » sont déjà chargées.
     *
     * @return array{id: int, nom: string, email: string, role: string|null, role_libelle: string|null,
     *               plateforme: string|null, operateur: string|null, peut_gerer: bool, masquer_revenus: bool}
     */
    private function resume(User $utilisateur): array
    {
        $operateurs = $utilisateur->operators->where('is_active', true);
        $operateur = $operateurs->firstWhere('is_primary', true) ?? $operateurs->first();

        return [
            'id' => (int) $utilisateur->getKey(),
            'nom' => OoredooPrivilegesController::nomAffiche($utilisateur),
            'email' => (string) $utilisateur->email,
            'role' => optional($utilisateur->role)->name,
            'role_libelle' => optional($utilisateur->role)->display_name,
            'plateforme' => $utilisateur->platform_type,
            'operateur' => $operateur ? (string) $operateur->operator_name : null,
            'peut_gerer' => $utilisateur->canManageOoredooPrivileges(),
            'masquer_revenus' => $utilisateur->opRevenusMasques(),
        ];
    }
}
