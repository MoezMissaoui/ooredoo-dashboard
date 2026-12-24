<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RepondOoredooPrivileges;
use App\Models\User;
use App\Services\OoredooPrivileges\OpDashboardService;
use App\Services\OoredooPrivileges\OpPeriode;
use App\Services\OoredooPrivileges\OpVue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Dashboard Ooredoo Privilèges (boutique 16) — page et API de consultation.
 *
 * Accès : compte personnel autorisé (middleware « check.op »), lecture seule. Uniquement des
 * chiffres agrégés : aucune réponse ne contient de client_id, de numéro de téléphone ni de nom
 * de client (cahier des charges §9).
 *
 * CONVENTIONS COMMUNES À TOUTES LES RÉPONSES JSON
 *  - Envoyer « Accept: application/json » ; pour PUT/POST/DELETE, l'en-tête « X-CSRF-TOKEN ».
 *  - Dates : 'AAAA-MM-JJ' (jours de Tunis). Heures : 'HH:MM'. Horodatages : 'AAAA-MM-JJ HH:MM:SS' (Tunis).
 *  - Une donnée absente vaut null => afficher « non disponible », jamais 0.
 *  - Variations : en % pour un nombre ('pct'), en points pour un taux ('points') ; null si non calculable.
 *  - Toute réponse 200 porte : revenus_masques (bool) et mention_revenus ("TTC, avant partage avec l'opérateur").
 *    Si revenus_masques = true, tous les montants (clés revenu*, montant*) valent null, et la carte
 *    « revenu_tnd » porte masque = true : le masquage est fait par le serveur.
 *  - Filtres de période : soit debut + fin (bornes incluses, debut >= historique, fin <= hier),
 *    soit raccourci (hier | 7j | 30j | mois | depuis_octobre) ; sans rien : 7j.
 *    Filtre d'offre : offre = Toutes | Daily | Weekly | Monthly (défaut Toutes).
 *  - Erreurs : 401 {message} ; 403 {message} ; 404 {message} ;
 *    422 {message, errors: {champ: [messages]}} (champs : debut, fin, raccourci, offre, heure...) ;
 *    503 {message} (panne inattendue).
 *  - periode / precedente : {debut, fin, duree, libelle}.
 *
 * GET /ooredoo-privileges                      -> page (vue ooredoo-privileges.index, variable $bootstrap)
 *   bootstrap : {utilisateur: {nom, profil}, peut_gerer, revenus_masques, lecture_seule, vue (vue enregistrée|null),
 *     vue_defaut, fuseau, aujourdhui, bornes: {min, max}, periode_defaut: {raccourci, debut, fin, duree, libelle},
 *     raccourcis: [{code, libelle, debut, fin}], offres: [{code, libelle, depuis}], offre_defaut,
 *     blocs: [{id, numero, titre, api, filtre_offre, filtre_dates, revenus}], migration_le,
 *     echecs_disponibles_depuis, mention_revenus, devise, avertissement_communication,
 *     libelle_non_disponible, csrf, urls: {page, synthese, semaines, heures, conversion, prelevements_matin,
 *     usage, migration, vue, parametres, seuils, communications, utilisateurs, dashboard, deconnexion}}
 *
 * GET /ooredoo-privileges/api/synthese?debut&fin&raccourci&offre     (blocs 1, 2, 3, 5, 6, 7, 8, 9)
 *   {periode, precedente, raccourci: code|null, offre,
 *    comparaison: {comparable, message, motif}, jours_manquants: [date], jours_manquants_precedents: [date],
 *    dernier_jour_enregistre: date|null,
 *    alertes: [{indicateur, libelle, niveau: alerte|surveiller, niveau_libelle, unite, valeur, precedent,
 *               variation, unite_variation, regle, taux_hors_essais?: {libelle, valeur, precedent, variation, unite_variation}}],
 *    indicateurs: [5 x {cle: facturations|taux_facturation|actifs|nouveaux|desabonnes, libelle, unite: nombre|pct,
 *               valeur, precedent, variation, unite_variation, statut: alerte|surveiller|normal|indisponible,
 *               statut_libelle, regle, seuil: {sens, seuil, unite, niveau}, taux_hors_essais? (sur taux_facturation)}],
 *    autres: [4 x {cle: taux_hors_essais|actifs_hors_essai|en_essai|revenu_tnd, libelle, unite: nombre|pct|tnd,
 *               valeur, precedent, variation, unite_variation, mention? (sur revenu_tnd)}],
 *    detail: {jours: [{jour, disponible, nouveaux, desabonnes, actifs, actifs_hors_essai, facturations, taux,
 *               taux_hors_essais, revenu_tnd}], total: {mêmes colonnes}, precedent: {…}, variation: {…}},
 *    series: {jours: [date],
 *             revenus_par_offre: [{offre, valeurs: [..]}],           (bloc 6 ; une seule offre si filtre d'offre)
 *             actifs_par_offre: [{offre, valeurs: [..]}],            (bloc 7)
 *             taux_facturation: {taux: [..], taux_hors_essais: [..]}, (bloc 8)
 *             nouveaux_desabonnes: {nouveaux: [..], desabonnes: [..]}}} (bloc 9)
 *   « Remises utilisées » (bloc 3) est rendu par /api/usage.
 *
 * GET /ooredoo-privileges/api/semaines?fin&offre                      (bloc 4)
 *   {reference, offre, courante: {debut, fin, duree, libelle}, precedente: {…},
 *    points: [7 x {jour_semaine: lundi..dimanche, jour, nouveaux, jour_precedent, nouveaux_precedent, variation}],
 *    avertissement}
 *
 * GET /ooredoo-privileges/api/heures?debut&fin&raccourci&offre        (bloc 10)
 *   {periode, precedente, offre,
 *    courante: [{jour, jour_semaine, disponible, heures: [24 valeurs, null si jour non disponible]}],
 *    precedents: [idem, aligné par indice sur « courante »],
 *    communications: [{id, date, heure, libelle, serie: courante|precedente, index_jour, index_heure}],
 *    avertissement}
 *
 * GET /ooredoo-privileges/api/conversion?debut&fin&raccourci&offre    (bloc 11)
 *   {periode, precedente, offre, fenetre_jours, maturite_jours,
 *    jours: [{jour, statut: disponible|en_observation|indisponible, statut_libelle, inscrits, factures_7j, taux,
 *             disponible_le}], jours_precedents: [idem],
 *    total: {inscrits, factures_7j, taux, jours}, precedent: {…}, variation (points),
 *    comparaison: {comparable, message}}
 *
 * GET /ooredoo-privileges/api/prelevements-matin?offre&heure          (bloc 12, en direct)
 *   {offre, aujourdhui, veille, heure, heure_demandee, heure_plafonnee, disponible, message,
 *    lignes: [{role: veille|aujourdhui, jour, reussis, echoues, montant_tnd, taux_reussite}],
 *    variation: {reussis, echoues, montant_tnd, taux_reussite (points)}, notes: [texte], genere_le}
 *   Si disponible = false : seules les clés d'en-tête et message sont présentes.
 *
 * GET /ooredoo-privileges/api/usage?debut&fin&raccourci               (blocs 13, 14 et « remises utilisées », en direct)
 *   {periode, precedente, disponible, message, comparaison: {comparable, message},
 *    remises_utilisees: {cle, libelle, unite, valeur, precedent, variation, unite_variation, clients, clients_precedent},
 *    marchands: [20 max x {rang, marchand, categorie, remises, clients}],
 *    categories: [{categorie, remises, clients, precedent, variation}], genere_le}
 *
 * GET /ooredoo-privileges/api/migration?debut&fin&raccourci           (bloc 15, en direct)
 *   {periode, migration_le, disponible, message,
 *    controles: [6 x {code: A..F, libelle, valeur, statut: conforme|a_verifier|indisponible, statut_libelle, note}],
 *    resume: {conformes, a_verifier, indisponibles}, genere_le}
 *
 * GET    /ooredoo-privileges/api/vue   -> {vue: {blocs, masques, raccourci, offre}|null, vue_defaut, personnalisee}
 * PUT    /ooredoo-privileges/api/vue   corps {blocs: [id], masques: [id], raccourci, offre} -> même réponse
 * DELETE /ooredoo-privileges/api/vue   -> même réponse (vue = null)
 *
 * Les réglages (seuils, dates de communication, comptes) sont dans Admin\OoredooPrivilegesAdminController.
 */
class OoredooPrivilegesController extends Controller
{
    use RepondOoredooPrivileges;

    /**
     * Service du dashboard, construit à chaque appel : une instance gardée d'une requête à
     * l'autre (worker persistant, tests) relirait des seuils périmés.
     */
    private function service(): OpDashboardService
    {
        return app(OpDashboardService::class);
    }

    /**
     * Page du dashboard : la vue reçoit $bootstrap, tout ce qu'il faut pour le premier affichage.
     */
    public function index(Request $request): Response
    {
        /** @var User $utilisateur */
        $utilisateur = $request->user();
        $peutGerer = $utilisateur->canManageOoredooPrivileges();

        $bootstrap = [
            'utilisateur' => [
                'nom' => self::nomAffiche($utilisateur),
                'profil' => $utilisateur->getUserTypeLabel(),
            ],
            'peut_gerer' => $peutGerer,
            'revenus_masques' => $utilisateur->opRevenusMasques(),
            'lecture_seule' => ! $peutGerer,
            'vue' => $this->vueEnregistree($utilisateur),
        ] + $this->service()->contexte() + [
            'csrf' => csrf_token(),
            'urls' => [
                'page' => route('op.index', [], false),
                'synthese' => route('op.api.synthese', [], false),
                'semaines' => route('op.api.semaines', [], false),
                'heures' => route('op.api.heures', [], false),
                'conversion' => route('op.api.conversion', [], false),
                'prelevements_matin' => route('op.api.prelevements-matin', [], false),
                'usage' => route('op.api.usage', [], false),
                'migration' => route('op.api.migration', [], false),
                'vue' => route('op.api.vue', [], false),
                // Réglages : renseignés uniquement pour les comptes qui peuvent les modifier.
                'parametres' => $peutGerer ? route('op.api.parametres', [], false) : null,
                'seuils' => $peutGerer ? route('op.api.parametres.seuils', [], false) : null,
                'communications' => $peutGerer ? route('op.api.communications.creer', [], false) : null,
                'utilisateurs' => $peutGerer ? route('op.api.utilisateurs', [], false) : null,
                'dashboard' => route('dashboard', [], false),
                'deconnexion' => route('auth.logout', [], false),
            ],
        ];

        return response()
            ->view('ooredoo-privileges.index', ['bootstrap' => $bootstrap])
            ->header('Cache-Control', 'no-store, private');
    }

    /** Blocs 1, 2, 3, 5, 6, 7, 8 et 9. */
    public function synthese(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            $offre = $this->service()->validerOffre($this->texte($request, 'offre'));

            return $this->repondre($request, $this->service()->synthese($this->periode($request), $offre));
        });
    }

    /** Bloc 4 : semaine en cours et semaine précédente. */
    public function semaines(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            $offre = $this->service()->validerOffre($this->texte($request, 'offre'));
            $reference = $this->service()->validerJourReference($this->texte($request, 'fin'));

            return $this->repondre($request, $this->service()->semaines($reference, $offre));
        });
    }

    /** Bloc 10 : nouveaux abonnés par heure. */
    public function heures(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            $offre = $this->service()->validerOffre($this->texte($request, 'offre'));

            return $this->repondre($request, $this->service()->heures($this->periode($request), $offre));
        });
    }

    /** Bloc 11 : conversion après essai gratuit. */
    public function conversion(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            $offre = $this->service()->validerOffre($this->texte($request, 'offre'));

            return $this->repondre($request, $this->service()->conversion($this->periode($request), $offre));
        });
    }

    /** Bloc 12 : prélèvements du matin (seul bloc qui montre la journée en cours). */
    public function prelevementsMatin(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            $offre = $this->service()->validerOffre($this->texte($request, 'offre'));
            $heure = $this->service()->validerHeure($this->texte($request, 'heure'));

            return $this->repondre($request, $this->service()->prelevementsMatin($offre, $heure));
        });
    }

    /** Blocs 13 et 14, et « remises utilisées » du bloc 3. Le filtre d'offre ne s'applique pas. */
    public function usage(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            return $this->repondre($request, $this->service()->usage($this->periode($request)));
        });
    }

    /** Bloc 15 : contrôles de la migration. Le filtre d'offre ne s'applique pas. */
    public function migration(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            return $this->repondre($request, $this->service()->migration($this->periode($request)));
        });
    }

    /** Vue enregistrée du compte connecté. */
    public function vue(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            return $this->reponseVue($request);
        });
    }

    /** Enregistre la vue du compte connecté (ordre des blocs, blocs masqués, période et offre par défaut). */
    public function enregistrerVue(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            // Corps accepté : la vue directement, ou {vue: {...}}.
            $donnees = $request->input('vue');
            $donnees = is_array($donnees) ? $donnees : $request->only(['blocs', 'masques', 'raccourci', 'offre']);

            $this->ecrireVue($request->user(), OpVue::valider($donnees, $this->service()->offres()));

            return $this->reponseVue($request);
        });
    }

    /** Supprime la vue enregistrée : retour à la vue par défaut. */
    public function supprimerVue(Request $request): JsonResponse
    {
        return $this->executer($request, function () use ($request) {
            $this->ecrireVue($request->user(), null);

            return $this->reponseVue($request);
        });
    }

    // ------------------------------------------------------------------

    /**
     * Période demandée : dates libres (debut + fin), sinon raccourci, sinon 7 derniers jours complets.
     *
     * @throws \App\Services\OoredooPrivileges\OpPeriodeInvalideException
     */
    private function periode(Request $request): OpPeriode
    {
        return OpPeriode::resoudre(
            $this->texte($request, 'debut'),
            $this->texte($request, 'fin'),
            $this->texte($request, 'raccourci')
        );
    }

    private function reponseVue(Request $request): JsonResponse
    {
        $vue = $this->vueEnregistree($request->user());

        return $this->repondre($request, [
            'vue' => $vue,
            'vue_defaut' => OpVue::parDefaut(),
            'personnalisee' => $vue !== null,
        ], 200, false);
    }

    /**
     * @return array{blocs: list<string>, masques: list<string>, raccourci: string, offre: string}|null
     */
    private function vueEnregistree(User $utilisateur): ?array
    {
        $preferences = is_array($utilisateur->preferences) ? $utilisateur->preferences : [];

        return OpVue::relire($preferences['ooredoo_privileges']['vue'] ?? null, $this->service()->offres());
    }

    /**
     * Écrit (ou retire) la vue dans users.preferences sans toucher aux autres préférences,
     * en particulier au réglage « masquer_revenus » que seul un gestionnaire peut modifier.
     *
     * @param  array<string, mixed>|null  $vue
     */
    private function ecrireVue(User $utilisateur, ?array $vue): void
    {
        $preferences = is_array($utilisateur->preferences) ? $utilisateur->preferences : [];
        $reglages = is_array($preferences['ooredoo_privileges'] ?? null) ? $preferences['ooredoo_privileges'] : [];

        if ($vue === null) {
            unset($reglages['vue']);
        } else {
            $reglages['vue'] = $vue;
        }

        if ($reglages === []) {
            unset($preferences['ooredoo_privileges']);
        } else {
            $preferences['ooredoo_privileges'] = $reglages;
        }

        $utilisateur->preferences = $preferences;
        $utilisateur->save();
    }

    /**
     * Nom affiché du compte connecté (son propre nom : ce n'est pas une donnée de client).
     */
    public static function nomAffiche(User $utilisateur): string
    {
        $nom = trim(trim((string) $utilisateur->first_name).' '.trim((string) $utilisateur->last_name));

        return $nom !== '' ? $nom : (string) $utilisateur->name;
    }
}
