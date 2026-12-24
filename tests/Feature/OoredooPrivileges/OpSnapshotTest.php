<?php

namespace Tests\Feature\OoredooPrivileges;

use App\Console\Kernel;
use App\Models\OpConversionJour;
use App\Models\OpKpiJour;
use App\Models\OpNouveauxHeure;
use App\Services\OoredooPrivileges\OpSnapshotService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\OpIntegrationTestCase;
use Tests\Support\OpSourceSchema as S;

/**
 * Enregistrement nocturne (§7) : chiffres figés, jours complets uniquement, commandes artisan.
 */
class OpSnapshotTest extends OpIntegrationTestCase
{
    private const HIER = '2026-12-26';

    private const AUJOURDHUI = '2026-12-27';

    private OpSnapshotService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->maintenant('2026-12-27 00:30:00');
        $this->service = new OpSnapshotService;
    }

    public function test_enregistre_une_ligne_par_offre_et_une_ligne_toutes(): void
    {
        $this->jeuDuJour(self::HIER);
        S::activite('2026-12-27 00:05:00');

        $rapport = $this->service->enregistrer(self::HIER, self::HIER);

        $this->assertSame([self::HIER], $rapport['jours_enregistres']);
        $this->assertSame([], $rapport['jours_reportes']);

        $lignes = OpKpiJour::lignes(self::HIER, self::HIER);
        $this->assertSame(['Daily', 'Monthly', 'Toutes', 'Weekly'], array_column($lignes, 'offre'));
        $this->assertSame([
            'jour' => self::HIER, 'offre' => 'Toutes', 'nouveaux' => 2, 'desabonnes' => 1, 'actifs' => 3,
            'actifs_hors_essai' => 1, 'facturations' => 2, 'prelevements_echoues' => 1, 'revenu_tnd' => 3.3,
        ], $this->ligne($lignes, self::HIER));
        $this->assertSame([
            'jour' => self::HIER, 'offre' => 'Daily', 'nouveaux' => 2, 'desabonnes' => 1, 'actifs' => 2,
            'actifs_hors_essai' => 0, 'facturations' => 1, 'prelevements_echoues' => 1, 'revenu_tnd' => 0.3,
        ], $this->ligne($lignes, self::HIER, 'Daily'));
        $this->assertSame(3.0, $this->ligne($lignes, self::HIER, 'Monthly')['revenu_tnd']);

        // L'heure de calcul est l'heure de Tunis, pas celle de l'application (UTC).
        $this->assertSame('2026-12-27 00:30:00', (string) DB::table('op_kpi_jour')->where('jour', self::HIER)->value('calcule_le'));

        // Nouveaux par heure : seules les heures non nulles sont enregistrées.
        $this->assertEqualsCanonicalizing([
            ['jour' => self::HIER, 'heure' => 9, 'offre' => 'Toutes', 'nouveaux' => 1],
            ['jour' => self::HIER, 'heure' => 9, 'offre' => 'Daily', 'nouveaux' => 1],
            ['jour' => self::HIER, 'heure' => 18, 'offre' => 'Toutes', 'nouveaux' => 1],
            ['jour' => self::HIER, 'heure' => 18, 'offre' => 'Daily', 'nouveaux' => 1],
        ], OpNouveauxHeure::lignes(self::HIER, self::HIER));
    }

    public function test_les_chiffres_enregistres_sont_figes(): void
    {
        $this->jeuDuJour(self::HIER);
        S::activite('2026-12-27 00:05:00');
        $this->service->enregistrer(self::HIER, self::HIER);

        // Le lendemain, un client supprime son compte : l'historique bouge, pas le chiffre enregistré.
        DB::table('transactions_history')->where('client_id', 1)->delete();
        $this->maintenant('2026-12-28 00:30:00');
        $rapport = $this->service->enregistrer(self::HIER, self::HIER);

        $this->assertSame([], $rapport['jours_enregistres']);
        $this->assertSame([self::HIER], $rapport['jours_figes']);
        $this->assertSame(2, $this->ligne(OpKpiJour::lignes(self::HIER, self::HIER), self::HIER)['nouveaux']);
        $this->assertSame('2026-12-27 00:30:00', (string) DB::table('op_kpi_jour')->where('jour', self::HIER)->value('calcule_le'));
        $this->assertCount(4, OpNouveauxHeure::lignes(self::HIER, self::HIER));
    }

    public function test_forcer_recalcule_un_jour_deja_enregistre(): void
    {
        $this->jeuDuJour(self::HIER);
        S::activite('2026-12-27 00:05:00');
        $this->service->enregistrer(self::HIER, self::HIER);

        DB::table('transactions_history')->where('client_id', 1)->delete();
        $this->maintenant('2026-12-28 00:30:00');
        $rapport = $this->service->enregistrer(self::HIER, self::HIER, true);

        $this->assertSame([self::HIER], $rapport['jours_enregistres']);
        $this->assertSame([], $rapport['jours_figes']);
        $this->assertSame(1, $this->ligne(OpKpiJour::lignes(self::HIER, self::HIER), self::HIER)['nouveaux']);
        $this->assertSame('2026-12-28 00:30:00', (string) DB::table('op_kpi_jour')->where('jour', self::HIER)->value('calcule_le'));
        // Les heures du client supprimé disparaissent avec lui : le jour est réécrit d'un bloc.
        $this->assertSame([18, 18], array_column(OpNouveauxHeure::lignes(self::HIER, self::HIER), 'heure'));
        $this->assertSame(4, DB::table('op_kpi_jour')->where('jour', self::HIER)->count());
    }

    public function test_la_journee_en_cours_est_refusee(): void
    {
        S::activite('2026-12-27 00:05:00');

        try {
            $this->service->enregistrer(self::AUJOURDHUI, self::AUJOURDHUI);
            $this->fail('La journée en cours aurait dû être refusée.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("n'est pas terminée", $e->getMessage());
        }

        $this->assertSame(0, DB::table('op_kpi_jour')->count());
    }

    public function test_une_periode_qui_deborde_sur_aujourd_hui_ou_le_futur_est_refusee_en_entier(): void
    {
        S::activite('2026-12-27 00:05:00');

        foreach ([[self::HIER, self::AUJOURDHUI], ['2026-12-28', '2026-12-29'], ['2026-12-26', '2026-12-20'], ['26/12/2026', self::HIER]] as [$debut, $fin]) {
            try {
                $this->service->enregistrer($debut, $fin);
                $this->fail("La période {$debut} - {$fin} aurait dû être refusée.");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $this->assertSame(0, DB::table('op_kpi_jour')->count());
    }

    public function test_aujourd_hui_se_calcule_a_l_heure_de_tunis(): void
    {
        // 23 h 30 UTC le 26 = 00 h 30 le 27 à Tunis : le 26 est terminé à Tunis, pas encore en UTC.
        $this->maintenant('2026-12-27 00:30:00');
        $this->assertSame('2026-12-26', now('UTC')->format('Y-m-d'));
        $this->assertSame(self::AUJOURDHUI, $this->service->aujourdhui());
        $this->assertSame(self::HIER, $this->service->hier());

        S::activite('2026-12-27 00:05:00');
        $this->assertSame([self::HIER], $this->service->enregistrer(self::HIER, self::HIER)['jours_enregistres']);
    }

    public function test_un_jour_n_est_pas_fige_tant_que_la_source_n_a_pas_recu_le_lendemain(): void
    {
        // La copie de la source s'arrête le 26 à 22 h : la fin de journée manque, on ne fige pas.
        $this->jeuDuJour('2026-12-25');
        $this->jeuDuJour(self::HIER, 10);
        S::activite('2026-12-26 22:00:00');

        $rapport = $this->service->enregistrer('2026-12-25', self::HIER);

        $this->assertSame(['2026-12-25'], $rapport['jours_enregistres']);
        $this->assertSame([self::HIER], $rapport['jours_reportes']);
        $this->assertSame('2026-12-26 22:00:00', $rapport['derniere_activite']);
        $this->assertSame(['2026-12-25'], OpKpiJour::joursEnregistres('2026-12-20', self::HIER));

        // Une fois la source à jour, le jour reporté est enregistré.
        S::activite('2026-12-27 00:00:00');
        $rapport = $this->service->enregistrer('2026-12-25', self::HIER);

        $this->assertSame([self::HIER], $rapport['jours_enregistres']);
        $this->assertSame(['2026-12-25'], $rapport['jours_figes']);
    }

    public function test_une_source_vide_n_enregistre_aucun_zero(): void
    {
        $rapport = $this->service->enregistrer('2026-12-20', self::HIER);

        $this->assertSame([], $rapport['jours_enregistres']);
        $this->assertCount(7, $rapport['jours_reportes']);
        $this->assertNull($rapport['derniere_activite']);
        $this->assertSame(0, DB::table('op_kpi_jour')->count());
        $this->assertSame(0, DB::table('op_conversion_jour')->count());
    }

    public function test_pas_de_ligne_daily_ni_weekly_avant_leur_lancement(): void
    {
        S::nouveauTimwe(1, S::TARIF_MONTHLY, '2026-07-29 10:00:00');
        S::nouveauTimwe(2, S::TARIF_DAILY, '2026-07-30 10:00:00');
        S::activite('2026-12-27 00:05:00');

        $this->service->enregistrer('2026-07-28', '2026-07-31');

        $offres = static fn (string $jour): array => DB::table('op_kpi_jour')->where('jour', $jour)->orderBy('offre')->pluck('offre')->all();
        $this->assertSame(['Monthly', 'Toutes'], $offres('2026-07-28'));
        $this->assertSame(['Monthly', 'Toutes'], $offres('2026-07-29'));
        $this->assertSame(['Daily', 'Monthly', 'Toutes', 'Weekly'], $offres('2026-07-30'));
        $this->assertSame(['Daily', 'Monthly', 'Toutes', 'Weekly'], $offres('2026-07-31'));
        $this->assertSame(['Monthly', 'Toutes'], DB::table('op_conversion_jour')->where('jour', '2026-07-29')->orderBy('offre')->pluck('offre')->all());
    }

    public function test_une_longue_periode_est_traitee_par_lots_et_donne_le_meme_resultat_qu_au_jour_le_jour(): void
    {
        // 17 jours, lots de 7 : un abonné Monthly actif tout du long, des inscrits certains jours.
        S::abonnement(1, S::TARIF_MONTHLY, '2026-11-20 08:00:00', '2026-12-20 08:00:00');
        S::abonnement(2, S::TARIF_DAILY, '2026-12-14 09:00:00');
        foreach (['2026-12-05', '2026-12-11', '2026-12-12', '2026-12-19'] as $i => $jour) {
            S::nouveauTimwe(10 + $i, S::TARIF_DAILY, "$jour 09:00:00");
            S::facturationTimwe(10 + $i, S::PRODUIT_DAILY, 300, "$jour 20:00:00");
        }
        S::activite('2026-12-27 00:05:00');

        $messages = [];
        $rapport = $this->service->enregistrer('2026-12-03', '2026-12-19', false, function (string $m) use (&$messages): void {
            $messages[] = $m;
        });
        $parLots = OpKpiJour::lignes('2026-12-03', '2026-12-19');
        $heuresParLots = OpNouveauxHeure::lignes('2026-12-03', '2026-12-19');

        $this->assertCount(17, $rapport['jours_enregistres']);
        $this->assertCount(17 * 4, $parLots);
        // 3 lots pour les chiffres, 2 pour la conversion (jours mûrs : jusqu'au 19).
        $this->assertCount(3, array_filter($messages, static fn (string $m): bool => str_starts_with($m, 'Chiffres')));
        $this->assertSame(1, $this->ligne($parLots, '2026-12-19', 'Monthly')['actifs']);
        $this->assertSame(1, $this->ligne($parLots, '2026-12-16', 'Daily')['actifs']);
        $this->assertSame(0, $this->ligne($parLots, '2026-12-17', 'Daily')['actifs']);

        DB::table('op_kpi_jour')->delete();
        DB::table('op_nouveaux_heure')->delete();
        foreach ($rapport['jours_enregistres'] as $jour) {
            $this->service->enregistrerKpi($jour, $jour);
        }

        $this->assertSame($parLots, OpKpiJour::lignes('2026-12-03', '2026-12-19'));
        $this->assertSame($heuresParLots, OpNouveauxHeure::lignes('2026-12-03', '2026-12-19'));
    }

    public function test_la_conversion_n_est_enregistree_que_pour_les_jours_murs(): void
    {
        // Aujourd'hui le 27 : le dernier jour d'inscription observable 8 jours est le 19.
        foreach (['2026-12-18', '2026-12-19', '2026-12-20'] as $i => $jour) {
            S::nouveauTimwe(1 + $i, S::TARIF_DAILY, "$jour 10:00:00");
            S::nouveauTimwe(10 + $i, S::TARIF_DAILY, "$jour 11:00:00");
        }
        S::facturationTimwe(1, S::PRODUIT_DAILY, 300, '2026-12-21 08:00:00');
        S::facturationPlayholding(2, S::TARIF_DAILY, 0.3, '2026-12-26 08:00:00');
        S::activite('2026-12-27 00:05:00');

        $rapport = $this->service->enregistrer('2026-12-18', '2026-12-20');

        $this->assertSame(['2026-12-18', '2026-12-19'], $rapport['conversion_enregistres']);
        $this->assertSame(['2026-12-20'], $rapport['conversion_immatures']);
        $this->assertSame(['2026-12-18', '2026-12-19'], OpConversionJour::joursEnregistres('2026-12-01', self::HIER));
        $lignes = OpConversionJour::lignes('2026-12-18', '2026-12-20');
        $this->assertSame(['jour' => '2026-12-18', 'offre' => 'Toutes', 'inscrits' => 2, 'factures_7j' => 1], $this->ligne($lignes, '2026-12-18'));
        $this->assertSame(['jour' => '2026-12-19', 'offre' => 'Daily', 'inscrits' => 2, 'factures_7j' => 1], $this->ligne($lignes, '2026-12-19', 'Daily'));
        $this->assertSame(['jour' => '2026-12-19', 'offre' => 'Weekly', 'inscrits' => 0, 'factures_7j' => 0], $this->ligne($lignes, '2026-12-19', 'Weekly'));

        // La conversion enregistrée est figée elle aussi, sauf recalcul forcé.
        S::facturationTimwe(10, S::PRODUIT_DAILY, 300, '2026-12-22 08:00:00');
        $this->assertSame(['2026-12-18', '2026-12-19'], $this->service->enregistrerConversion('2026-12-18', '2026-12-19')['figes']);
        $this->assertSame(1, $this->ligne(OpConversionJour::lignes('2026-12-18', '2026-12-18'), '2026-12-18')['factures_7j']);
        $this->service->enregistrerConversion('2026-12-18', '2026-12-19', true);
        $this->assertSame(2, $this->ligne(OpConversionJour::lignes('2026-12-18', '2026-12-18'), '2026-12-18')['factures_7j']);
    }

    public function test_la_conversion_attend_que_la_source_couvre_toute_l_observation(): void
    {
        S::nouveauTimwe(1, S::TARIF_DAILY, '2026-12-19 10:00:00');
        S::activite('2026-12-26 22:00:00');   // la fenêtre du 19 finit le 27 à 00 h

        $rapport = $this->service->enregistrerConversion('2026-12-18', '2026-12-19');

        $this->assertSame(['2026-12-18'], $rapport['enregistres']);
        $this->assertSame(['2026-12-19'], $rapport['reportes']);
    }

    public function test_le_passage_quotidien_enregistre_la_veille_rattrape_les_jours_manquants_et_la_conversion(): void
    {
        $this->jeuDuJour(self::HIER);
        $this->jeuDuJour('2026-12-24', 20);
        S::nouveauTimwe(30, S::TARIF_DAILY, '2026-12-19 10:00:00');
        S::activite('2026-12-27 00:05:00');
        // Le 24 a été manqué ; le 25 et le 23 sont déjà enregistrés (et restent figés).
        $this->service->enregistrerKpi('2026-12-25', '2026-12-25');
        $this->service->enregistrerKpi('2026-12-23', '2026-12-23');
        DB::table('op_kpi_jour')->where('jour', '2026-12-25')->update(['nouveaux' => 999]);

        $rapport = $this->service->quotidien();

        // Rattrapage sur 10 jours : du 17 au 26, sauf le 23 et le 25 déjà figés.
        $this->assertSame(
            ['2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21', '2026-12-22', '2026-12-24', self::HIER],
            $rapport['jours_enregistres']
        );
        $this->assertSame(['2026-12-23', '2026-12-25'], $rapport['jours_figes']);
        $this->assertSame(999, $this->ligne(OpKpiJour::lignes('2026-12-25', '2026-12-25'), '2026-12-25')['nouveaux']);
        $this->assertSame(2, $this->ligne(OpKpiJour::lignes('2026-12-24', '2026-12-24'), '2026-12-24')['nouveaux']);
        // Conversion : les 10 derniers jours mûrs, du 10 au 19.
        $this->assertSame('2026-12-10', $rapport['conversion_enregistres'][0]);
        $this->assertSame('2026-12-19', $rapport['conversion_enregistres'][9]);
        $this->assertCount(10, $rapport['conversion_enregistres']);
        $this->assertSame(1, $this->ligne(OpConversionJour::lignes('2026-12-19', '2026-12-19'), '2026-12-19')['inscrits']);

        // Un second passage la même nuit ne change rien.
        $second = $this->service->quotidien();
        $this->assertSame([], $second['jours_enregistres']);
        $this->assertSame([], $second['conversion_enregistres']);

        // Avec « forcer », seule la veille est recalculée.
        $force = $this->service->quotidien(true);
        $this->assertSame([self::HIER], $force['jours_enregistres']);
        $this->assertNotContains(self::HIER, $force['jours_figes']);
        $this->assertSame(999, $this->ligne(OpKpiJour::lignes('2026-12-25', '2026-12-25'), '2026-12-25')['nouveaux']);
    }

    // ------------------------------------------------------------------
    // Commandes artisan
    // ------------------------------------------------------------------

    public function test_commande_op_snapshot_sans_option(): void
    {
        $this->jeuDuJour(self::HIER);
        S::activite('2026-12-27 00:05:00');

        $this->artisan('op:snapshot')
            ->expectsOutputToContain('veille : 2026-12-26')
            ->expectsOutputToContain('Terminé.')
            ->assertExitCode(0);

        $this->assertSame(2, $this->ligne(OpKpiJour::lignes(self::HIER, self::HIER), self::HIER)['nouveaux']);
        $this->assertCount(10, OpKpiJour::joursEnregistres('2026-12-01', self::HIER));
    }

    public function test_commande_op_snapshot_date_periode_et_force(): void
    {
        $this->jeuDuJour('2026-12-24');
        S::activite('2026-12-27 00:05:00');

        $this->artisan('op:snapshot', ['--date' => '2026-12-24'])->assertExitCode(0);
        $this->assertSame(['2026-12-24'], OpKpiJour::joursEnregistres('2026-12-01', self::HIER));

        $this->artisan('op:snapshot', ['--from' => '2026-12-22', '--to' => '2026-12-25'])->assertExitCode(0);
        $this->assertCount(4, OpKpiJour::joursEnregistres('2026-12-01', self::HIER));

        // --from seul : jusqu'à hier.
        $this->artisan('op:snapshot', ['--from' => '2026-12-25'])->assertExitCode(0);
        $this->assertSame(self::HIER, collect(OpKpiJour::joursEnregistres('2026-12-01', self::HIER))->last());

        DB::table('transactions_history')->where('client_id', 1)->delete();
        $this->artisan('op:snapshot', ['--date' => '2026-12-24'])->assertExitCode(0);
        $this->assertSame(2, $this->ligne(OpKpiJour::lignes('2026-12-24', '2026-12-24'), '2026-12-24')['nouveaux']);
        $this->artisan('op:snapshot', ['--date' => '2026-12-24', '--force' => true])->assertExitCode(0);
        $this->assertSame(1, $this->ligne(OpKpiJour::lignes('2026-12-24', '2026-12-24'), '2026-12-24')['nouveaux']);
    }

    public function test_commande_op_snapshot_historique(): void
    {
        config(['ooredoo_privileges.historique_depuis' => '2026-12-15']);
        S::activite('2026-12-27 00:05:00');

        $this->artisan('op:snapshot', ['--historique' => true])->assertExitCode(0);

        $jours = OpKpiJour::joursEnregistres('2026-01-01', self::AUJOURDHUI);
        $this->assertCount(12, $jours);
        $this->assertSame('2026-12-15', $jours[0]);
        $this->assertSame(self::HIER, $jours[11]);
    }

    public function test_commande_op_snapshot_echoue_avec_un_code_de_sortie_non_nul(): void
    {
        S::activite('2026-12-27 00:05:00');

        // Journée en cours.
        $this->artisan('op:snapshot', ['--date' => self::AUJOURDHUI])
            ->expectsOutputToContain("n'est pas terminée")
            ->assertExitCode(1);
        // Date invalide, options incompatibles.
        $this->artisan('op:snapshot', ['--date' => '27/12/2026'])->assertExitCode(1);
        $this->artisan('op:snapshot', ['--date' => self::HIER, '--from' => self::HIER])->assertExitCode(1);
        $this->artisan('op:snapshot', ['--to' => self::HIER])->assertExitCode(1);

        $this->assertSame(0, DB::table('op_kpi_jour')->count());
    }

    public function test_commande_op_snapshot_signale_une_source_pas_a_jour(): void
    {
        DB::table('transactions_history')->delete();
        S::activite('2026-12-26 21:00:00');

        $this->artisan('op:snapshot', ['--date' => self::HIER])
            ->expectsOutputToContain('Jours reportés : 2026-12-26')
            ->assertExitCode(1);

        $this->assertSame(0, DB::table('op_kpi_jour')->count());
    }

    /**
     * Premier passage à 00 h 30 (Tunis), puis un par heure : une journée reportée ou un passage en
     * échec est rattrapé dans l'heure, sans attendre la nuit suivante.
     */
    public function test_la_commande_est_planifiee_a_00h30_puis_toutes_les_heures_a_l_heure_de_tunis(): void
    {
        $schedule = new Schedule;
        Kernel::planifierOoredooPrivileges($schedule);

        $this->assertCount(1, $schedule->events());
        $evenement = $schedule->events()[0];
        $this->assertStringContainsString('op:snapshot', $evenement->command);
        $this->assertSame('30 * * * *', $evenement->expression);
        $this->assertSame('Africa/Tunis', (string) $evenement->timezone);
        $this->assertTrue($evenement->withoutOverlapping);
        $this->assertSame(180, $evenement->expiresAt);
        $this->assertStringEndsWith('logs/op-snapshot.log', $evenement->output);
        $this->assertTrue($evenement->shouldAppendOutput);

        // Heure de Tunis (UTC+1) : jamais avant 00 h 30, puis à chaque heure et demie. Le planning est
        // reconstruit à chaque passage de schedule:run : le test fait de même à chaque instant vérifié.
        $prevu = function (string $heureTunis): bool {
            $this->maintenant($heureTunis);
            $schedule = new Schedule;
            Kernel::planifierOoredooPrivileges($schedule);
            $evenement = $schedule->events()[0];

            return $evenement->isDue($this->app) && $evenement->filtersPass($this->app);
        };
        $this->assertFalse($prevu('2026-12-25 00:00:00'));
        $this->assertFalse($prevu('2026-12-25 00:29:00'));
        $this->assertTrue($prevu('2026-12-25 00:30:00'));
        $this->assertFalse($prevu('2026-12-25 00:31:00'));
        $this->assertTrue($prevu('2026-12-25 01:30:00'));
        $this->assertTrue($prevu('2026-12-25 09:30:00'));
        $this->assertTrue($prevu('2026-12-25 23:30:00'));

        config(['ooredoo_privileges.snapshot.heure' => '01:15']);
        $autre = new Schedule;
        Kernel::planifierOoredooPrivileges($autre);
        $this->assertSame('15 * * * *', $autre->events()[0]->expression);
        $this->assertFalse($prevu('2026-12-25 00:15:00')); // avant l'heure configurée
        $this->assertTrue($prevu('2026-12-25 01:15:00'));
        $this->assertTrue($prevu('2026-12-25 02:15:00'));
        $this->assertFalse($prevu('2026-12-25 02:30:00'));
    }

    public function test_un_deuxieme_passage_rattrape_la_journee_reportee_sans_refaire_les_jours_figes(): void
    {
        // 00 h 30 : la source n'a encore aucune ligne de la nouvelle journée.
        DB::table('transactions_history')->where('created_at', '>=', self::AUJOURDHUI.' 00:00:00')->delete();
        $this->artisan('op:snapshot')->assertExitCode(1);
        $this->assertSame(0, DB::table('op_kpi_jour')->where('jour', self::HIER)->count());
        $avant = DB::table('op_kpi_jour')->count();

        // 01 h 30 : la source a rattrapé son retard, le passage suivant enregistre la veille.
        S::activite(self::AUJOURDHUI.' 00:02:23');
        $this->artisan('op:snapshot')->assertExitCode(0);
        $this->assertGreaterThan(0, DB::table('op_kpi_jour')->where('jour', self::HIER)->count());
        $apres = DB::table('op_kpi_jour')->count();
        $this->assertGreaterThan($avant, $apres);
        $calcule = DB::table('op_kpi_jour')->where('jour', self::HIER)->where('offre', 'Toutes')->value('calcule_le');

        // 02 h 30 : rien à faire, rien n'est réécrit.
        $this->maintenant(self::AUJOURDHUI.' 02:30:00');
        $this->artisan('op:snapshot')->assertExitCode(0);
        $this->assertSame($apres, DB::table('op_kpi_jour')->count());
        $this->assertSame($calcule, DB::table('op_kpi_jour')->where('jour', self::HIER)->where('offre', 'Toutes')->value('calcule_le'));
    }

    public function test_une_panne_de_la_configuration_eklektik_n_annule_pas_le_planning(): void
    {
        if (\Illuminate\Support\Facades\Schema::hasTable('eklektik_cron_config')) {
            $this->markTestSkipped('La table eklektik_cron_config existe dans cette base : la panne ne peut pas être simulée.');
        }

        // La lecture de la configuration Eklektik échoue (table absente) pendant la construction du planning.
        $noyau = $this->app->make(Kernel::class);
        $schedule = new Schedule;
        \Illuminate\Support\Facades\Log::spy(); // la panne est signalée, pas affichée
        (function () use ($schedule): void {
            $this->schedule($schedule);
        })->call($noyau);

        $commandes = implode("\n", array_map(static fn ($e): string => (string) $e->command, $schedule->events()));
        $this->assertStringContainsString('op:snapshot', $commandes);
        $this->assertStringContainsString('cp:visit-sync', $commandes);
        $this->assertStringContainsString('timwe:calculate-daily', $commandes);
        $this->assertStringContainsString('ooredoo:update-daily-stats', $commandes);
        $this->assertStringNotContainsString('eklektik:sync-stats', $commandes);
    }

    // ------------------------------------------------------------------
    // op:recette
    // ------------------------------------------------------------------

    public function test_commande_op_recette_echoue_tant_que_rien_n_est_enregistre(): void
    {
        $this->artisan('op:recette')
            ->expectsOutputToContain('Recette en échec')
            ->assertExitCode(1);
    }

    public function test_commande_op_recette_accepte_les_valeurs_de_controle_avec_la_tolerance(): void
    {
        $this->enregistrerValeursDeControle();

        $this->artisan('op:recette')
            ->expectsOutputToContain('Recette conforme : 95 contrôles.')
            ->assertExitCode(0);

        // Deux unités d'écart (comptes supprimés depuis) : toléré. Trois : écart.
        DB::table('op_kpi_jour')->where('jour', '2026-12-23')->where('offre', 'Toutes')->update(['nouveaux' => 2655]);
        $this->artisan('op:recette')->assertExitCode(0);
        DB::table('op_kpi_jour')->where('jour', '2026-12-23')->where('offre', 'Toutes')->update(['nouveaux' => 2654]);
        $this->artisan('op:recette', ['--ecarts' => true])
            ->expectsOutputToContain('Recette en échec : 1 écart(s) sur 95 contrôles.')
            ->assertExitCode(1);
    }

    public function test_commande_op_recette_detecte_un_lecteur_timwe_seul(): void
    {
        // Critère d'acceptation n° 2 : 454 nouveaux le 23 décembre au lieu de 2 657 = échec.
        $this->enregistrerValeursDeControle();
        DB::table('op_kpi_jour')->where('jour', '2026-12-23')->where('offre', 'Toutes')->update(['nouveaux' => 454]);

        $this->artisan('op:recette')->assertExitCode(1);
    }

    public function test_commande_op_recette_source_signale_les_ecarts_sans_planter(): void
    {
        $this->enregistrerValeursDeControle();

        // Source d'essai presque vide : les contrôles en direct sont en écart, la commande le dit proprement.
        // Une opération TIMWE arrivée le 24 après le relevé de 13 h 17 est signalée, hors recette.
        S::nouveauTimweRefuse(1, S::TARIF_DAILY, '2026-12-24 13:40:00');

        $this->artisan('op:recette', ['--source' => true, '--ecarts' => true])
            ->expectsOutputToContain('À VÉRIFIER (hors recette)')
            ->expectsOutputToContain('Recette en échec : 16 écart(s) sur 116 contrôles.')
            ->assertExitCode(1);
    }

    // ------------------------------------------------------------------

    /**
     * Une journée type : 2 nouveaux Daily (9 h et 18 h), 1 arrêt, 2 facturations (0,3 + 3,0 TND),
     * 1 échec, 3 accès actifs dont 2 en essai. Clients $base+1 à $base+5.
     */
    private function jeuDuJour(string $jour, int $base = 0): void
    {
        S::nouveauPlayholding($base + 1, S::TARIF_DAILY, "$jour 09:00:00");
        S::nouveauPlayholding($base + 2, S::TARIF_DAILY, "$jour 18:00:00");
        S::abonnement($base + 1, S::TARIF_DAILY, "$jour 09:00:05");
        S::abonnement($base + 2, S::TARIF_DAILY, "$jour 18:00:05");
        S::abonnement($base + 3, S::TARIF_MONTHLY, date('Y-m-d H:i:s', strtotime("$jour 08:00:00 UTC -10 days")), date('Y-m-d H:i:s', strtotime("$jour 08:00:00 UTC +20 days")));
        S::facturationPlayholding($base + 3, S::TARIF_MONTHLY, 3.0, "$jour 06:00:00");
        S::facturationPlayholding($base + 4, S::TARIF_DAILY, 0.3, "$jour 06:05:00", 'PLAYHOLDING_NOTIF_BILLED');
        S::echec($base + 5, S::TARIF_DAILY, "$jour 06:10:00");
        S::desabonnementPlayholding($base + 4, S::TARIF_DAILY, "$jour 12:00:00");
    }

    /**
     * Écrit dans op_kpi_jour les valeurs de contrôle du cahier des charges (§8).
     */
    private function enregistrerValeursDeControle(): void
    {
        $toutes = [
            '2026-12-14' => [615, 265, 3195, 1796, 981, 372.6],
            '2026-12-15' => [602, 166, 3282, 1824, 1020, 376.2],
            '2026-12-16' => [707, 143, 3488, 1864, 1046, 408.3],
            '2026-12-17' => [631, 234, 3531, 1890, 1081, 414.8],
            '2026-12-18' => [692, 175, 3672, 1948, 1146, 430.2],
            '2026-12-19' => [611, 148, 3652, 2029, 1220, 445.0],
            '2026-12-20' => [639, 153, 3660, 2044, 1241, 449.3],
            '2026-12-21' => [851, 200, 3880, 2133, 1339, 512.4],
            '2026-12-22' => [1586, 268, 4849, 2303, 1417, 495.3],
            '2026-12-23' => [2657, 181, 6481, 1861, 1079, 383.8],
        ];
        $lignes = [];
        foreach ($toutes as $jour => [$nouveaux, $desabonnes, $actifs, $hors, $facturations, $revenu]) {
            $lignes[] = $this->ligneKpi($jour, 'Toutes', $nouveaux, $desabonnes, $actifs, $hors, $facturations, $revenu);
        }
        $lignes[] = $this->ligneKpi('2026-12-23', 'Daily', 2649, 163, 5691, 1100, 1056, 316.8);
        $lignes[] = $this->ligneKpi('2026-12-23', 'Weekly', 12, 5, 18, 10, 1, 1.0);
        $lignes[] = $this->ligneKpi('2026-12-23', 'Monthly', 15, 13, 772, 751, 22, 66.0);

        DB::table('op_kpi_jour')->insert($lignes);
    }

    /**
     * @return array<string, mixed>
     */
    private function ligneKpi(string $jour, string $offre, int $nouveaux, int $desabonnes, int $actifs, int $hors, int $facturations, float $revenu): array
    {
        return [
            'jour' => $jour, 'offre' => $offre, 'nouveaux' => $nouveaux, 'desabonnes' => $desabonnes,
            'actifs' => $actifs, 'actifs_hors_essai' => $hors, 'facturations' => $facturations,
            'prelevements_echoues' => null, 'revenu_tnd' => $revenu, 'calcule_le' => '2026-12-24 13:17:00',
        ];
    }
}
