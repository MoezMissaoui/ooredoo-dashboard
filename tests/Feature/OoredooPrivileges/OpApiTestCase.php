<?php

namespace Tests\Feature\OoredooPrivileges;

use App\Models\Role;
use App\Models\User;
use App\Models\UserOperator;
use Database\Seeders\Support\OpSchemaDemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\OpIntegrationTestCase;
use Tests\Support\OpSourceSchema as S;

/**
 * Base des tests de l'API du dashboard Ooredoo Privilèges.
 *
 * Hérite des garde-fous d'OpIntegrationTestCase (base « _test » uniquement, transaction annulée
 * à la fin de chaque test) et ajoute les tables de comptes, des comptes types et le chargement
 * des valeurs de contrôle de la section 8. L'horloge est figée au 24/12/2026 à 13 h 17 (Tunis),
 * moment du relevé des valeurs de contrôle : hier = 23/12/2026.
 */
abstract class OpApiTestCase extends OpIntegrationTestCase
{
    protected const MAINTENANT = '2026-12-24 13:17:00';

    protected const BASE = '/ooredoo-privileges';

    /** La rubrique est un onglet du tableau de bord existant. */
    protected const PAGE = '/dashboard';

    /** Adresse vers laquelle /ooredoo-privileges renvoie les comptes autorisés. */
    protected const ONGLET = '/dashboard?tab=ooredoo-privileges';

    /** Premier identifiant des clients du jeu d'essai : reconnaissable dans une réponse (confidentialité). */
    protected const CLIENT = 7770001;

    /** Inscrits et facturés en 7 jours du 7 au 15 décembre : 6 239 et 1 795 au total (section 8). */
    protected const CONVERSION = [
        '2026-12-07' => [742, 214], '2026-12-08' => [731, 210], '2026-12-09' => [705, 203],
        '2026-12-10' => [698, 201], '2026-12-11' => [724, 208], '2026-12-12' => [716, 206],
        '2026-12-13' => [706, 203], '2026-12-14' => [615, 177], '2026-12-15' => [602, 173],
    ];

    private static bool $tablesApplication = false;

    private int $sequenceComptes = 0;

    protected function setUp(): void
    {
        parent::setUp(); // ignore le test si la base n'est pas une base « _test »

        if (! self::$tablesApplication || ! Schema::hasColumn('users', 'platform_type')
            || ! Schema::hasTable('country_payments_methods')) {
            // Une création de table valide implicitement la transaction : on la sort de celle du test.
            DB::rollBack();
            OpSchemaDemo::creerTablesApplication();
            OpSchemaDemo::creerTablesPage(); // table lue par /dashboard, qui héberge la rubrique
            DB::beginTransaction();
            self::$tablesApplication = true;
        }

        $this->maintenant(self::MAINTENANT);
    }

    /**
     * Crée un compte type.
     *
     * Profils : super_admin, admin_cp (admin Club Privilèges, sans opérateur), ooredoo (collaborateur
     * de la plateforme Timwe/Ooredoo), operateur_timwe (collaborateur Club Privilèges rattaché à
     * « S'abonner via Timwe »), autre (collaborateur d'un autre opérateur), sub_store (collaborateur
     * d'un sub-store), admin_autre (admin d'un autre opérateur).
     *
     * @param  array<string, mixed>  $attributs  attributs supplémentaires du compte
     */
    protected function compte(string $profil, array $attributs = []): User
    {
        [$role, $plateforme, $operateur] = [
            'super_admin' => ['super_admin', 'club_privileges', null],
            'admin_cp' => ['admin', 'club_privileges', null],
            'ooredoo' => ['collaborator', 'timwe_ooredoo', "S'abonner via Timwe"],
            'operateur_timwe' => ['collaborator', 'club_privileges', "S'abonner via Timwe"],
            'autre' => ['collaborator', 'club_privileges', "S'abonner via Orange"],
            'sub_store' => ['collaborator', 'club_privileges', 'Sofrecom'],
            'admin_autre' => ['admin', 'club_privileges', "S'abonner via Orange"],
        ][$profil];

        $numero = ++$this->sequenceComptes;
        $compte = User::query()->create(array_merge([
            'name' => 'Compte '.$profil.' '.$numero,
            'email' => $profil.'-'.$numero.'@exemple.test',
            'password' => 'secret-de-test',
            'role_id' => Role::query()->firstOrCreate(['name' => $role], ['display_name' => ucfirst($role)])->getKey(),
            'status' => 'active',
            'platform_type' => $plateforme,
        ], $attributs));

        if ($operateur !== null) {
            UserOperator::query()->create([
                'user_id' => $compte->getKey(), 'operator_name' => $operateur, 'is_primary' => true, 'is_active' => true,
            ]);
        }

        return $compte->fresh();
    }

    /**
     * Compte Ooredoo dont les revenus sont masqués.
     */
    protected function compteSansRevenus(): User
    {
        return $this->compte('ooredoo', ['preferences' => ['ooredoo_privileges' => ['masquer_revenus' => true]]]);
    }

    /**
     * Valeurs de contrôle de la section 8 (tests/Fixtures/op_section8.php).
     *
     * @return array{lignes: list<array<string, mixed>>, attendus: array<string, mixed>}
     */
    protected function section8(): array
    {
        return require base_path('tests/Fixtures/op_section8.php');
    }

    /**
     * Charge dans op_kpi_jour les 13 lignes de la section 8 (14 au 23 décembre 2026).
     */
    protected function chargerSection8(): void
    {
        $this->enregistrerKpi($this->section8()['lignes']);
    }

    /**
     * Insère des lignes au format partagé dans op_kpi_jour.
     *
     * @param  list<array<string, mixed>>  $lignes
     */
    protected function enregistrerKpi(array $lignes): void
    {
        foreach (array_chunk($lignes, 500) as $lot) {
            DB::table('op_kpi_jour')->insert(array_map(
                static fn (array $ligne): array => $ligne + ['calcule_le' => '2026-12-24 00:30:00'],
                $lot
            ));
        }
    }

    /**
     * Ligne de chiffres constante pour un jour et une offre (historique de remplissage).
     *
     * @return array<string, mixed>
     */
    protected function ligneKpi(string $jour, string $offre = 'Toutes', int $nouveaux = 500): array
    {
        return [
            'jour' => $jour, 'offre' => $offre, 'nouveaux' => $nouveaux, 'desabonnes' => 150, 'actifs' => 3000,
            'actifs_hors_essai' => 1800, 'facturations' => 900, 'prelevements_echoues' => null, 'revenu_tnd' => 350.0,
        ];
    }

    /**
     * Nouveaux abonnés par heure : 23/12 (Toutes : 300 à 15 h et 500 à 16 h ; Daily : 290 à 15 h)
     * et 22/12 (Toutes : 100 à 10 h).
     */
    protected function chargerHeures(): void
    {
        DB::table('op_nouveaux_heure')->insert(array_map(
            static fn (array $l): array => array_combine(['jour', 'heure', 'offre', 'nouveaux'], $l)
                + ['calcule_le' => '2026-12-24 00:30:00'],
            [
                ['2026-12-23', 15, 'Toutes', 300], ['2026-12-23', 16, 'Toutes', 500],
                ['2026-12-23', 15, 'Daily', 290], ['2026-12-22', 10, 'Toutes', 100],
            ]
        ));
    }

    /**
     * Conversion du 7 au 15 décembre (Toutes), et du 14 décembre pour Daily (600 inscrits, 150 facturés).
     */
    protected function chargerConversion(): void
    {
        $lignes = [];
        foreach (self::CONVERSION as $jour => [$inscrits, $factures]) {
            $lignes[] = ['jour' => $jour, 'offre' => 'Toutes', 'inscrits' => $inscrits, 'factures_7j' => $factures,
                'calcule_le' => '2026-12-24 00:30:00'];
        }
        $lignes[] = ['jour' => '2026-12-14', 'offre' => 'Daily', 'inscrits' => 600, 'factures_7j' => 150,
            'calcule_le' => '2026-12-24 00:30:00'];
        DB::table('op_conversion_jour')->insert($lignes);
    }

    /**
     * Lignes source pour les blocs calculés en direct. Résultats attendus :
     *
     * Prélèvements avant 10 h 30 — 23/12 : 3 réussis, 3,6 TND, échecs inconnus ;
     *   24/12 : 2 réussis, 6 échoués, 3,3 TND, 25,0 %. Daily seul : 2 puis 1 réussi(s).
     * Remises du 17 au 23/12 : 5 (4 clients) contre 4 du 10 au 16/12 ; Baguette 3, Zen 2.
     * Contrôles de la migration du 23/12 : A = B = C = D = E = 1.
     */
    protected function chargerSource(): void
    {
        $c = self::CLIENT;
        foreach (range(0, 11) as $i) {
            S::client($c + $i);
        }
        S::client($c + 50, 5); // autre boutique : jamais comptée

        // --- Prélèvements du matin ---
        S::facturationTimwe($c, S::PRODUIT_DAILY, 300, '2026-12-23 06:00:00');
        S::facturationTimwe($c + 1, S::PRODUIT_DAILY, 300, '2026-12-23 08:00:00');
        S::facturationTimwe($c + 2, S::PRODUIT_MONTHLY, 3000, '2026-12-23 09:59:00');
        S::facturationTimwe($c + 3, S::PRODUIT_DAILY, 300, '2026-12-23 11:00:00');

        S::facturationPlayholding($c, S::TARIF_DAILY, 0.300, '2026-12-24 06:10:00');
        S::facturationPlayholding($c + 2, S::TARIF_MONTHLY, 3.000, '2026-12-24 07:00:00', 'PLAYHOLDING_NOTIF_BILLED');
        foreach (range(4, 9) as $i) {
            S::echec($c + $i, S::TARIF_DAILY, '2026-12-24 06:0'.$i.':00');
        }
        S::facturationPlayholding($c + 1, S::TARIF_DAILY, 0.300, '2026-12-24 12:00:00');
        S::echec($c + 10, S::TARIF_DAILY, '2026-12-24 12:30:00');

        // --- Contrôles de la migration (23/12 après 16 h) ---
        // A : prélevé deux fois le même jour pour la même offre.
        S::facturationPlayholding($c + 5, S::TARIF_DAILY, 0.300, '2026-12-23 17:00:00');
        S::facturationPlayholding($c + 5, S::TARIF_DAILY, 0.300, '2026-12-23 17:05:00');
        // D : demande acceptée, jamais confirmée.
        S::nouveauPlayholding($c + 6, S::TARIF_DAILY, '2026-12-23 18:00:00');
        // E : confirmé, sans accès au service.
        S::nouveauPlayholding($c + 7, S::TARIF_DAILY, '2026-12-23 18:10:00');
        S::confirmationPlayholding($c + 7, S::TARIF_DAILY, '2026-12-23 18:10:20');
        // C : renouvelé pendant son essai gratuit (accès présent).
        S::nouveauPlayholding($c + 8, S::TARIF_DAILY, '2026-12-23 18:20:00');
        S::confirmationPlayholding($c + 8, S::TARIF_DAILY, '2026-12-23 18:20:20');
        S::abonnement($c + 8, S::TARIF_DAILY, '2026-12-23 18:20:20');
        S::facturationPlayholding($c + 8, S::TARIF_DAILY, 0.300, '2026-12-23 21:00:00');
        // B : prélevé après un arrêt, sans nouvel abonnement.
        S::desabonnementPlayholding($c + 9, S::TARIF_DAILY, '2026-12-23 19:00:00');
        S::facturationPlayholding($c + 9, S::TARIF_DAILY, 0.300, '2026-12-23 20:00:00');

        // --- Remises ---
        S::categorie(1, 'Restauration');
        S::categorie(2, 'Beauté');
        S::categorie(3, 'Loisirs');
        S::marchand(1, 'BAGUETTE & BAGUETTE', 1);
        S::marchand(2, 'Zen', 2);
        S::marchand(3, 'Waffle Snap', 1);
        S::marchand(4, 'Parc Aventure', 3);
        foreach ([11 => 1, 12 => 2, 13 => 3, 14 => 4] as $promotion => $marchand) {
            S::promotion($promotion, $marchand);
        }
        // Période du 17 au 23 décembre
        S::remise($c, 11, '2026-12-17 12:00:00');
        S::remise($c + 1, 11, '2026-12-17 13:00:00');
        S::remise($c, 11, '2026-12-18 12:00:00');
        S::remise($c, 11, '2026-12-18 19:00:00');      // même client, même offre, même jour : une seule remise
        S::remise($c + 50, 11, '2026-12-19 12:00:00'); // autre boutique
        S::remise($c + 2, 12, '2026-12-20 12:00:00');
        S::remise($c + 3, 12, '2026-12-21 12:00:00');
        // Période précédente, du 10 au 16 décembre
        S::remise($c, 11, '2026-12-12 12:00:00');
        S::remise($c + 1, 13, '2026-12-11 12:00:00');
        S::remise($c + 2, 13, '2026-12-13 12:00:00');
        S::remise($c + 3, 14, '2026-12-14 12:00:00');
    }

    /**
     * Tout le jeu d'essai : section 8, heures, conversion et lignes source.
     */
    protected function chargerJeuComplet(): void
    {
        $this->chargerSection8();
        $this->chargerHeures();
        $this->chargerConversion();
        $this->chargerSource();
    }

    /**
     * Les points d'entrée de consultation, avec des paramètres qui donnent des réponses non vides.
     *
     * @return array<string, string> nom => adresse
     */
    protected function consultations(): array
    {
        $semaine = ['debut' => '2026-12-17', 'fin' => '2026-12-23'];

        return [
            'synthese' => $this->api('synthese', $semaine),
            'semaines' => $this->api('semaines', ['fin' => '2026-12-23']),
            'heures' => $this->api('heures', $semaine),
            'conversion' => $this->api('conversion', ['debut' => '2026-12-07', 'fin' => '2026-12-23']),
            'prelevements-matin' => $this->api('prelevements-matin', ['heure' => '10:30']),
            'usage' => $this->api('usage', $semaine),
            'migration' => $this->api('migration', ['debut' => '2026-12-23', 'fin' => '2026-12-23']),
            'vue' => $this->api('vue'),
        ];
    }

    /**
     * Objet de départ de la rubrique, lu dans le HTML du tableau de bord
     * (<script type="application/json" id="op-bootstrap">). Null s'il n'y est pas.
     *
     * @return array<string, mixed>|null
     */
    protected function amorce(?string $html = null): ?array
    {
        $html = $html ?? (string) $this->get(self::PAGE)->assertOk()->getContent();

        if (! preg_match('#<script type="application/json" id="op-bootstrap">(.*?)</script>#s', $html, $trouve)) {
            return null;
        }

        return json_decode($trouve[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Adresse d'un point d'entrée de l'API, avec ses paramètres.
     *
     * @param  array<string, string>  $parametres
     */
    protected function api(string $chemin, array $parametres = []): string
    {
        return self::BASE.'/api/'.$chemin.($parametres === [] ? '' : '?'.http_build_query($parametres));
    }

    /**
     * Cherche un élément par la valeur d'une de ses clés.
     *
     * @param  list<array<string, mixed>>  $elements
     * @param  mixed  $valeur
     * @return array<string, mixed>|null
     */
    protected function parCle(array $elements, string $cle, $valeur): ?array
    {
        foreach ($elements as $element) {
            if (($element[$cle] ?? null) === $valeur) {
                return $element;
            }
        }

        return null;
    }
}
