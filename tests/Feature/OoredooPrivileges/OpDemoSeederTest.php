<?php

namespace Tests\Feature\OoredooPrivileges;

use App\Models\User;
use Database\Seeders\OpDemoSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\OpSourceSchema as S;

/**
 * Jeu de démonstration local : garde-fous, valeurs de contrôle de la section 8, comptes, et
 * réponses de l'API sur ce jeu.
 */
class OpDemoSeederTest extends OpApiTestCase
{
    public function test_le_jeu_de_demonstration_reproduit_les_valeurs_de_controle(): void
    {
        $this->seed(OpDemoSeeder::class);

        // Du 14 au 23 décembre : exactement les lignes de la section 8.
        foreach ($this->section8()['lignes'] as $attendu) {
            $ligne = (array) DB::table('op_kpi_jour')->where('jour', $attendu['jour'])->where('offre', $attendu['offre'])->first();
            foreach (['nouveaux', 'desabonnes', 'actifs', 'actifs_hors_essai', 'facturations'] as $champ) {
                $this->assertSame($attendu[$champ], (int) $ligne[$champ], "{$attendu['jour']} {$attendu['offre']} {$champ}");
            }
            $this->assertEqualsWithDelta($attendu['revenu_tnd'], (float) $ligne['revenu_tnd'], 0.0001);
            // TIMWE n'enregistrait pas les échecs : inconnu, pas 0.
            $this->assertNull($ligne['prelevements_echoues']);
        }

        // Historique complet du 1er janvier au 23 décembre, une ligne « Toutes » par jour.
        $this->assertSame(357, DB::table('op_kpi_jour')->where('offre', 'Toutes')->count());
        $this->assertSame('2026-01-01', DB::table('op_kpi_jour')->min('jour'));
        $this->assertSame('2026-12-23', DB::table('op_kpi_jour')->max('jour'));
        // Daily et Weekly n'existent que depuis le 30 juillet.
        $this->assertSame('2026-07-30', DB::table('op_kpi_jour')->where('offre', 'Daily')->min('jour'));
        $this->assertSame('2026-07-30', DB::table('op_kpi_jour')->where('offre', 'Weekly')->min('jour'));
        $this->assertSame('2026-01-01', DB::table('op_kpi_jour')->where('offre', 'Monthly')->min('jour'));

        // Chaque jour, les offres retombent sur le total (les nouveaux abonnés peuvent le dépasser).
        $ecarts = DB::select(<<<'SQL'
SELECT t.jour FROM op_kpi_jour t
JOIN (SELECT jour, SUM(actifs) actifs, SUM(actifs_hors_essai) hors_essai, SUM(facturations) facturations,
             SUM(desabonnes) desabonnes, SUM(revenu_tnd) revenu, SUM(nouveaux) nouveaux
      FROM op_kpi_jour WHERE offre <> 'Toutes' GROUP BY jour) o ON o.jour = t.jour
WHERE t.offre = 'Toutes'
  AND (t.actifs <> o.actifs OR t.actifs_hors_essai <> o.hors_essai OR t.facturations <> o.facturations
       OR t.desabonnes <> o.desabonnes OR ABS(t.revenu_tnd - o.revenu) > 0.0005 OR t.nouveaux > o.nouveaux)
SQL);
        $this->assertSame([], $ecarts);
        $this->assertSame(0, DB::table('op_kpi_jour')->whereColumn('actifs_hors_essai', '>', 'actifs')->count());
        $this->assertSame(0, DB::table('op_kpi_jour')->where(static function ($q): void {
            $q->where('nouveaux', '<', 0)->orWhere('desabonnes', '<', 0)->orWhere('actifs', '<', 0)
                ->orWhere('actifs_hors_essai', '<', 0)->orWhere('facturations', '<', 0)->orWhere('revenu_tnd', '<', 0);
        })->count());

        // Les heures d'un jour retombent sur ses nouveaux abonnés.
        $ecarts = DB::select(<<<'SQL'
SELECT k.jour, k.offre FROM op_kpi_jour k
LEFT JOIN (SELECT jour, offre, SUM(nouveaux) nouveaux FROM op_nouveaux_heure GROUP BY jour, offre) h
  ON h.jour = k.jour AND h.offre = k.offre
WHERE COALESCE(h.nouveaux, 0) <> k.nouveaux
SQL);
        $this->assertSame([], $ecarts);

        // Conversion : uniquement les jours mûrs (inscrits au plus tard le 16 décembre).
        $this->assertSame('2026-12-16', DB::table('op_conversion_jour')->max('jour'));
        $conversion = DB::table('op_conversion_jour')->where('offre', 'Toutes')
            ->whereBetween('jour', ['2026-12-07', '2026-12-15'])
            ->selectRaw('SUM(inscrits) inscrits, SUM(factures_7j) factures')->first();
        $this->assertSame([6239, 1795], [(int) $conversion->inscrits, (int) $conversion->factures]);
        $this->assertSame(0, DB::table('op_conversion_jour')->whereColumn('factures_7j', '>', 'inscrits')->count());
    }

    public function test_l_api_repond_sur_le_jeu_de_demonstration(): void
    {
        $this->seed(OpDemoSeeder::class);
        $this->actingAs(User::query()->where('email', 'ooredoo@demo.test')->firstOrFail());

        // Critère 4 : le 23 comparé au 22.
        $synthese = $this->getJson($this->api('synthese', ['debut' => '2026-12-23', 'fin' => '2026-12-23']))->assertOk()->json();
        $this->assertSame(['facturations', 'taux_facturation'], array_column($synthese['alertes'], 'indicateur'));
        $this->assertSame(2657, $synthese['detail']['jours'][0]['nouveaux']);

        // Critère 5 : depuis le 1er octobre, la période précédente s'affiche.
        $octobre = $this->getJson($this->api('synthese', ['raccourci' => 'depuis_octobre']))->assertOk()->json();
        $this->assertTrue($octobre['comparaison']['comparable']);
        $this->assertSame([], $octobre['jours_manquants']);
        // Daily et Weekly n'existaient pas sur toute la période précédente (9 juillet au 30 septembre).
        $daily = $this->getJson($this->api('synthese', ['raccourci' => 'depuis_octobre', 'offre' => 'Daily']))->assertOk()->json();
        $this->assertFalse($daily['comparaison']['comparable']);

        // Conversion de la section 8 : 28,8 %.
        $conversion = $this->getJson($this->api('conversion', ['debut' => '2026-12-07', 'fin' => '2026-12-15']))->assertOk()->json();
        $this->assertSame(6239, $conversion['total']['inscrits']);
        $this->assertEqualsWithDelta(28.8, $conversion['total']['taux'], 0.0001);
        $this->assertTrue($conversion['comparaison']['comparable']);

        // Bloc 10 : la vidéo 2 du 21 décembre à 18 h se voit sur la courbe.
        $heures = $this->getJson($this->api('heures', ['debut' => '2026-12-21', 'fin' => '2026-12-21']))->assertOk()->json();
        $courbe = $heures['courante'][0]['heures'];
        $this->assertSame(851, array_sum($courbe));
        $this->assertSame(18, array_search(max($courbe), $courbe, true));

        // Bloc 12 : la veille (TIMWE) sans échec connu, aujourd'hui (Playholding) avec ses échecs.
        $matin = $this->getJson($this->api('prelevements-matin'))->assertOk()->json();
        $this->assertTrue($matin['disponible']);
        [$veille, $jour] = $matin['lignes'];
        $this->assertGreaterThan(40, $veille['reussis']);
        $this->assertNull($veille['echoues']);
        $this->assertGreaterThan(40, $jour['reussis']);
        $this->assertGreaterThan(300, $jour['echoues']);
        $this->assertGreaterThan(5, $jour['taux_reussite']);
        $this->assertLessThan(20, $jour['taux_reussite']);

        // Blocs 13 et 14 : top 3 du cahier des charges du 1er au 23 décembre.
        $usage = $this->getJson($this->api('usage', ['debut' => '2026-12-01', 'fin' => '2026-12-23']))->assertOk()->json();
        $this->assertSame(
            [['Baguette & Baguette', 24], ['Waffle Snap', 9], ['Zen', 8]],
            array_map(static fn (array $m): array => [$m['marchand'], $m['remises']], array_slice($usage['marchands'], 0, 3))
        );
        $this->assertCount(20, $usage['marchands']);
        $this->assertSame(24 + 9 + 8 + 74, $usage['remises_utilisees']['valeur']);
        $this->assertTrue($usage['comparaison']['comparable']);
        $this->assertNotNull($usage['remises_utilisees']['variation']);
        $this->assertSame($usage['remises_utilisees']['valeur'], array_sum(array_column($usage['categories'], 'remises')));

        // Bloc 15 : contrôles de la section 8 le jour de la migration.
        $migration = $this->getJson($this->api('migration', ['debut' => '2026-12-23', 'fin' => '2026-12-23']))->assertOk()->json();
        $this->assertSame(['A' => 1, 'B' => 0, 'C' => 0, 'D' => 6, 'E' => 17, 'F' => 0], array_column($migration['controles'], 'valeur', 'code'));
    }

    public function test_les_comptes_de_demonstration_se_connectent_avec_leur_mot_de_passe(): void
    {
        $this->seed(OpDemoSeeder::class);

        $attendus = [
            'admin@demo.test' => [200, true, false],
            'admin-cp@demo.test' => [200, true, false],
            'ooredoo@demo.test' => [200, false, false],
            'ooredoo-sans-revenus@demo.test' => [200, false, true],
            'autre@demo.test' => [403, false, false],
        ];

        foreach ($attendus as $email => [$statut, $peutGerer, $masque]) {
            /** @var User $compte */
            $compte = User::query()->where('email', $email)->firstOrFail();
            $this->assertTrue($compte->isActive(), $email);
            $this->assertSame($statut === 200, $compte->canAccessOoredooPrivileges(), $email);
            $this->assertSame($peutGerer, $compte->canManageOoredooPrivileges(), $email);
            $this->assertSame($masque, $compte->opRevenusMasques(), $email);

            // Connexion par le formulaire, comme en local.
            $this->post('/login', ['email' => $email, 'password' => OpDemoSeeder::MOT_DE_PASSE])->assertRedirect();
            $this->assertAuthenticatedAs($compte);
            // L'ancienne adresse renvoie vers l'onglet ; le tableau de bord s'affiche pour tous,
            // avec la rubrique pour les seuls comptes autorisés.
            $statut === 200
                ? $this->get(self::BASE)->assertRedirect(self::ONGLET)
                : $this->get(self::BASE)->assertStatus(403);
            $this->getJson($this->api('synthese'))->assertStatus($statut);
            $amorce = $this->amorce();
            $this->assertSame($statut === 200, $amorce !== null, $email);
            if ($amorce !== null) {
                $this->assertSame($peutGerer, $amorce['peut_gerer'], $email);
                $this->assertSame($masque, $amorce['revenus_masques'], $email);
            }

            auth()->logout();
            $this->flushSession();
        }
    }

    public function test_le_jeu_de_demonstration_se_relance_sans_doublon(): void
    {
        $this->seed(OpDemoSeeder::class);
        $compter = static fn (): array => array_map(
            static fn (string $table): int => DB::table($table)->count(),
            array_combine(
                $tables = ['users', 'user_operators', 'op_kpi_jour', 'op_nouveaux_heure', 'op_conversion_jour',
                    'transactions_history', 'client', 'client_abonnement', 'history', 'partner', 'promotion', 'partner_category'],
                $tables
            )
        );
        $avant = $compter();
        $kpi = DB::table('op_kpi_jour')->orderBy('jour')->orderBy('offre')->get(['jour', 'offre', 'nouveaux', 'facturations', 'revenu_tnd'])->toJson();

        // Un réglage posé à la main survit à une relance, sauf le masquage des comptes de démonstration.
        User::query()->where('email', 'ooredoo@demo.test')->firstOrFail()
            ->forceFill(['preferences' => ['ooredoo_privileges' => ['vue' => ['raccourci' => '30j'], 'masquer_revenus' => true]]])->save();

        $this->seed(OpDemoSeeder::class);

        $this->assertSame($avant, $compter());
        // Déterministe : mêmes chiffres d'une exécution à l'autre.
        $this->assertSame($kpi, DB::table('op_kpi_jour')->orderBy('jour')->orderBy('offre')->get(['jour', 'offre', 'nouveaux', 'facturations', 'revenu_tnd'])->toJson());
        $relu = User::query()->where('email', 'ooredoo@demo.test')->firstOrFail();
        $this->assertFalse($relu->opRevenusMasques());
        $this->assertSame('30j', $relu->preferences['ooredoo_privileges']['vue']['raccourci']);
    }

    public function test_le_jeu_de_demonstration_refuse_la_production(): void
    {
        $this->app['env'] = 'production';

        try {
            // Exécution directe : même avec « db:seed --force », le jeu de démonstration refuse.
            (new OpDemoSeeder)->run();
            $this->fail('Le jeu de démonstration aurait dû refuser de s\'exécuter.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('local', $e->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame(0, DB::table('op_kpi_jour')->count());
        $this->assertSame(0, User::query()->where('email', 'like', '%@demo.test')->count());
    }

    public function test_le_jeu_de_demonstration_refuse_une_source_externe(): void
    {
        config(['ooredoo_privileges.connexion_source' => 'mysql_source']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OP_SOURCE_DB_CONNECTION');
        $this->seed(OpDemoSeeder::class);
    }

    /**
     * @dataProvider donneesEtrangeres
     */
    public function test_le_jeu_de_demonstration_refuse_une_base_qui_contient_d_autres_donnees(callable $preparer, string $table): void
    {
        $preparer($this);

        try {
            $this->seed(OpDemoSeeder::class);
            $this->fail('Le jeu de démonstration aurait dû refuser de s\'exécuter.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('« '.$table.' »', $e->getMessage());
        }

        // Rien n'a été écrit ni effacé.
        $this->assertSame(0, User::query()->where('email', 'like', '%@demo.test')->count());
        $this->assertSame(0, DB::table('op_parametres')->where('cle', OpDemoSeeder::MARQUEUR)->count());
    }

    public static function donneesEtrangeres(): array
    {
        return [
            'un client réel' => [static fn () => S::client(123456), 'client'],
            'une transaction réelle' => [static fn () => S::transaction('TIMWE_RENEWED_NOTIF', null, null, '2026-12-01 10:00:00'), 'transactions_history'],
            'un marchand réel' => [static fn () => S::marchand(7, 'Marchand réel', null), 'partner'],
            'des chiffres déjà calculés' => [static fn (self $test) => $test->chargerSection8(), 'op_kpi_jour'],
        ];
    }
}
