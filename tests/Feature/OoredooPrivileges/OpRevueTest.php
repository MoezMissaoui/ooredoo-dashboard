<?php

namespace Tests\Feature\OoredooPrivileges;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\OpSourceSchema as S;

/**
 * Corrections issues de la revue : écritures concurrentes des préférences, limite d'appels des
 * blocs en direct, heure réelle du calcul, fraîcheur de la source et commandes qui disent quelle
 * base elles lisent.
 */
class OpRevueTest extends OpApiTestCase
{
    // ------------------------------------------------------------------
    // Préférences : la vue du compte et le masquage des revenus ne s'écrasent pas
    // ------------------------------------------------------------------

    public function test_enregistrer_sa_vue_avec_des_preferences_perimees_n_annule_pas_un_masquage_recent(): void
    {
        $admin = $this->compte('super_admin');
        $compte = $this->compte('ooredoo');

        // Le compte est chargé AVANT que le gestionnaire masque ses revenus : c'est l'état d'une
        // requête « enregistrer ma vue » commencée juste avant l'écriture du gestionnaire.
        /** @var User $perime */
        $perime = User::query()->findOrFail($compte->getKey());
        $this->assertFalse($perime->opRevenusMasques());

        $this->actingAs($admin)
            ->putJson($this->api('utilisateurs/'.$compte->getKey().'/revenus'), ['masquer' => true])
            ->assertOk()
            ->assertJsonPath('utilisateur.masquer_revenus', true);

        // La requête du compte aboutit ensuite, avec sa copie périmée des préférences.
        $this->actingAs($perime)
            ->putJson($this->api('vue'), ['raccourci' => '30j', 'offre' => 'Daily'])
            ->assertOk()
            ->assertJsonPath('vue.raccourci', '30j')
            ->assertJsonPath('revenus_masques', true);

        /** @var User $relu */
        $relu = $compte->fresh();
        $this->assertTrue($relu->opRevenusMasques(), 'Le masquage posé par le gestionnaire a été annulé par la vue.');
        $this->assertSame('30j', $relu->preferences['ooredoo_privileges']['vue']['raccourci']);

        // Même chose pour la suppression de la vue.
        $this->actingAs($perime)->deleteJson($this->api('vue'))->assertOk();
        $this->assertTrue($compte->fresh()->opRevenusMasques());
    }

    public function test_masquer_les_revenus_conserve_la_vue_et_les_autres_preferences_du_compte(): void
    {
        $admin = $this->compte('super_admin');
        $compte = $this->compte('ooredoo', ['preferences' => ['theme' => 'sombre']]);

        $this->actingAs($compte)->putJson($this->api('vue'), ['raccourci' => 'hier'])->assertOk();
        $this->actingAs($admin)
            ->putJson($this->api('utilisateurs/'.$compte->getKey().'/revenus'), ['masquer' => true])
            ->assertOk();
        $this->actingAs($admin)
            ->putJson($this->api('utilisateurs/'.$compte->getKey().'/revenus'), ['masquer' => false])
            ->assertOk()
            ->assertJsonPath('utilisateur.masquer_revenus', false);

        $preferences = $compte->fresh()->preferences;
        $this->assertSame('sombre', $preferences['theme']);
        $this->assertSame('hier', $preferences['ooredoo_privileges']['vue']['raccourci']);
        $this->assertFalse($preferences['ooredoo_privileges']['masquer_revenus']);
    }

    // ------------------------------------------------------------------
    // Limite d'appels des blocs calculés en direct
    // ------------------------------------------------------------------

    public function test_les_blocs_en_direct_sont_limites_par_compte_et_par_minute(): void
    {
        config(['ooredoo_privileges.limite_direct_par_minute' => 3]);
        $this->chargerJeuComplet();
        $compte = $this->compte('ooredoo');
        $this->actingAs($compte);

        // Trois appels (périodes différentes : le cache ne les absorbe pas), tous acceptés.
        $this->getJson($this->api('usage', ['debut' => '2026-12-01', 'fin' => '2026-12-10']))->assertOk();
        $this->getJson($this->api('migration', ['debut' => '2026-12-02', 'fin' => '2026-12-10']))->assertOk();
        $this->getJson($this->api('prelevements-matin', ['heure' => '09:00']))
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '3');

        // Le quatrième est refusé, en français, quel que soit le bloc en direct.
        foreach (['usage', 'migration', 'prelevements-matin'] as $bloc) {
            $reponse = $this->getJson($this->api($bloc, ['debut' => '2026-12-03', 'fin' => '2026-12-10']));
            $reponse->assertStatus(429)->assertHeader('Retry-After');
            $this->assertStringContainsString('Trop de demandes', (string) $reponse->json('message'));
            $this->assertStringContainsString('no-store', (string) $reponse->headers->get('Cache-Control'));
        }

        // Les blocs lus dans les tables de la nuit ne sont pas limités.
        foreach (['synthese', 'semaines', 'heures', 'conversion', 'vue'] as $bloc) {
            $this->getJson($this->api($bloc))->assertOk();
        }

        // La limite est comptée par compte.
        $this->actingAs($this->compte('ooredoo'));
        $this->getJson($this->api('usage', ['debut' => '2026-12-04', 'fin' => '2026-12-10']))->assertOk();
    }

    // ------------------------------------------------------------------
    // En-tête : heure réelle du calcul
    // ------------------------------------------------------------------

    public function test_la_synthese_donne_l_heure_reelle_du_calcul_du_dernier_jour(): void
    {
        $this->chargerSection8();
        $this->actingAs($this->compte('ooredoo'));

        $this->getJson($this->api('synthese'))
            ->assertOk()
            ->assertJsonPath('dernier_jour_enregistre', '2026-12-23')
            ->assertJsonPath('calcule_le', '2026-12-24 00:30:00');

        // Jour reporté à 00 h 30 puis enregistré à la main à 09 h 10 : c'est cette heure qui est rendue.
        DB::table('op_kpi_jour')->where('jour', '2026-12-23')->update(['calcule_le' => '2026-12-24 09:10:00']);
        $this->getJson($this->api('synthese'))->assertOk()->assertJsonPath('calcule_le', '2026-12-24 09:10:00');
        $this->getJson($this->api('synthese', ['offre' => 'Daily']))->assertOk()->assertJsonPath('calcule_le', '2026-12-24 09:10:00');

        // Rien d'enregistré pour une offre : ni jour ni heure.
        DB::table('op_kpi_jour')->where('offre', 'Weekly')->delete();
        $this->getJson($this->api('synthese', ['offre' => 'Weekly']))
            ->assertOk()
            ->assertJsonPath('dernier_jour_enregistre', null)
            ->assertJsonPath('calcule_le', null);
    }

    // ------------------------------------------------------------------
    // Fraîcheur de la source sur les blocs en direct
    // ------------------------------------------------------------------

    public function test_les_prelevements_du_matin_disent_jusqu_ou_la_source_est_a_jour(): void
    {
        $this->chargerSource();                       // dernière ligne : 24/12 à 12 h 30
        S::activite('2026-12-24 13:12:00');           // il est 13 h 17 : source à jour
        $this->actingAs($this->compte('ooredoo'));

        $source = $this->getJson($this->api('prelevements-matin'))->assertOk()->json('source');

        $this->assertSame('2026-12-24 13:12:00', $source['a_jour_jusqua']);
        $this->assertSame(5, $source['retard_minutes']);
        $this->assertSame(20, $source['seuil_minutes']);
        $this->assertFalse($source['en_retard']);
        $this->assertTrue($source['couvre']);
        $this->assertNull($source['message']);
    }

    public function test_une_source_en_retard_est_signalee_sur_les_prelevements_du_matin(): void
    {
        $this->chargerSource();                       // dernière ligne : 24/12 à 12 h 30, il est 13 h 17
        $this->actingAs($this->compte('ooredoo'));

        // Heure actuelle : la ligne « aujourd'hui » s'arrête à 12 h 30, celle d'hier va jusqu'à 13 h 17.
        $source = $this->getJson($this->api('prelevements-matin'))->assertOk()->json('source');
        $this->assertSame('2026-12-24 12:30:00', $source['a_jour_jusqua']);
        $this->assertSame(47, $source['retard_minutes']);
        $this->assertTrue($source['en_retard']);
        $this->assertFalse($source['couvre']);
        $this->assertStringContainsString('Source en retard', $source['message']);
        $this->assertStringContainsString('12 h 30', $source['message']);
        $this->assertStringContainsString('il y a 47 min', $source['message']);
        $this->assertStringContainsString('13 h 17', $source['message']);
        $this->assertStringContainsString('sous-estimé', $source['message']);

        // Comparaison avant 10 h 30 : la source a dépassé cette heure, les deux lignes sont complètes.
        $source = $this->getJson($this->api('prelevements-matin', ['heure' => '10:30']))->assertOk()->json('source');
        $this->assertTrue($source['en_retard']);
        $this->assertTrue($source['couvre']);
        $this->assertStringContainsString('avant 10 h 30', $source['message']);
        $this->assertStringContainsString('pas touchée', $source['message']);

        // Seuil réglable sans toucher au code.
        config(['ooredoo_privileges.source.retard_minutes' => 60]);
        $source = $this->getJson($this->api('prelevements-matin', ['heure' => '13:00']))->assertOk()->json('source');
        $this->assertSame(60, $source['seuil_minutes']);
        $this->assertFalse($source['en_retard']);
        $this->assertNull($source['message']);
    }

    public function test_une_source_arretee_avant_la_fin_de_la_periode_est_signalee_sur_l_usage_et_la_migration(): void
    {
        $this->chargerSource();                       // la source va jusqu'au 24/12 à 12 h 30
        $this->actingAs($this->compte('ooredoo'));

        // Période entièrement arrivée dans la source : rien à signaler, même si la source a 47 minutes de retard.
        foreach (['usage', 'migration'] as $bloc) {
            $source = $this->getJson($this->api($bloc, ['debut' => '2026-12-17', 'fin' => '2026-12-23']))->assertOk()->json('source');
            $this->assertSame('2026-12-24 12:30:00', $source['a_jour_jusqua'], $bloc);
            $this->assertTrue($source['couvre'], $bloc);
            $this->assertNull($source['message'], $bloc);
        }

        // Copie arrêtée le 23/12 à 21 h : la journée du 23 n'y est pas arrivée en entier.
        DB::table('transactions_history')->where('created_at', '>=', '2026-12-23 21:00:01')->delete();
        foreach (['usage', 'migration'] as $bloc) {
            $source = $this->getJson($this->api($bloc, ['debut' => '2026-12-16', 'fin' => '2026-12-23']))->assertOk()->json('source');
            $this->assertSame('2026-12-23 21:00:00', $source['a_jour_jusqua'], $bloc);
            $this->assertFalse($source['couvre'], $bloc);
            $this->assertTrue($source['en_retard'], $bloc);
            $this->assertStringContainsString('le 23/12/2026 à 21 h', $source['message'], $bloc);
            $this->assertStringContainsString('incomplets', $source['message'], $bloc);
        }

        // Période terminée avant l'arrêt de la copie : complète.
        $source = $this->getJson($this->api('usage', ['debut' => '2026-12-15', 'fin' => '2026-12-22']))->assertOk()->json('source');
        $this->assertTrue($source['couvre']);
        $this->assertNull($source['message']);
    }

    public function test_une_source_vide_est_signalee_sans_faire_tomber_le_bloc(): void
    {
        $this->actingAs($this->compte('ooredoo'));

        $donnees = $this->getJson($this->api('prelevements-matin'))->assertOk()->json();

        $this->assertTrue($donnees['disponible']);
        $this->assertNull($donnees['source']['a_jour_jusqua']);
        $this->assertTrue($donnees['source']['en_retard']);
        $this->assertFalse($donnees['source']['couvre']);
        $this->assertStringContainsString('aucune ligne', $donnees['source']['message']);
    }

    // ------------------------------------------------------------------
    // Les commandes disent quelle base elles lisent
    // ------------------------------------------------------------------

    public function test_op_snapshot_et_op_recette_indiquent_la_connexion_lue(): void
    {
        $this->maintenant('2026-12-27 02:00:00');
        S::activite('2026-12-27 00:05:00');
        $base = DB::connection()->getDatabaseName();

        $this->artisan('op:snapshot', ['--date' => '2026-12-26'])
            ->expectsOutputToContain('Source lue : connexion par défaut de l\'application')
            ->expectsOutputToContain('Dernière ligne reçue dans la source : 2026-12-27 00:05:00')
            ->assertExitCode(0);
        $this->artisan('op:snapshot', ['--date' => '2026-12-26'])
            ->expectsOutputToContain('base « '.$base.' »')
            ->assertExitCode(0);
        $this->artisan('op:snapshot', ['--date' => '2026-12-26'])
            ->expectsOutputToContain('OP_SOURCE_DB_CONNECTION est vide')
            ->assertExitCode(0);

        $this->artisan('op:recette')
            ->expectsOutputToContain('Chiffres enregistrés (op_kpi_jour) lus sur : connexion par défaut')
            ->assertExitCode(1);
        $this->artisan('op:recette')
            ->expectsOutputToContain('Source non lue')
            ->assertExitCode(1);
        $this->artisan('op:recette', ['--source' => true])
            ->expectsOutputToContain('Source lue en direct : connexion par défaut de l\'application')
            ->assertExitCode(1);
    }

    public function test_la_description_de_la_source_nomme_une_connexion_dediee_sans_mot_de_passe(): void
    {
        $defaut = (string) config('database.default');
        config([
            'database.connections.op_replica_test' => array_merge((array) config('database.connections.'.$defaut), ['password' => 'mot-de-passe-secret']),
            'ooredoo_privileges.connexion_source' => 'op_replica_test',
        ]);

        $source = new \App\Services\OoredooPrivileges\OpSource;
        $description = $source->description();

        $this->assertFalse($source->estCopieLocale());
        $this->assertStringContainsString('connexion « op_replica_test »', $description);
        $this->assertStringContainsString('désignée par OP_SOURCE_DB_CONNECTION', $description);
        $this->assertStringNotContainsString('mot-de-passe-secret', $description);
        $this->assertStringNotContainsString('copie locale', $description);

        config(['ooredoo_privileges.connexion_source' => null]);
        $this->assertTrue((new \App\Services\OoredooPrivileges\OpSource)->estCopieLocale());
    }
}
