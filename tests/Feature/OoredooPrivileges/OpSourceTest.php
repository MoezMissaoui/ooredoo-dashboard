<?php

namespace Tests\Feature\OoredooPrivileges;

use App\Services\OoredooPrivileges\OpSource;
use App\Services\OoredooPrivileges\OpSql;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\OpIntegrationTestCase;
use Tests\Support\OpSourceSchema as S;

/**
 * Lecture de la source : les requêtes du cahier des charges (§6) sur un jeu d'essai MariaDB.
 */
class OpSourceTest extends OpIntegrationTestCase
{
    private const J22 = '2026-12-22';

    private const J23 = '2026-12-23';

    private const J24 = '2026-12-24';

    private OpSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new OpSource;
    }

    // ------------------------------------------------------------------
    // §6.1 / §6.2 : événements
    // ------------------------------------------------------------------

    public function test_les_deux_systemes_de_facturation_sont_lus(): void
    {
        // Le 23/12 : TIMWE jusqu'à 16 h, Playholding ensuite. Un lecteur TIMWE seul n'en verrait que la moitié.
        S::nouveauTimwe(1, S::TARIF_DAILY, '2026-12-23 10:00:00');
        S::nouveauPlayholding(2, S::TARIF_DAILY, '2026-12-23 16:00:00');
        S::nouveauPlayholding(3, S::TARIF_DAILY, '2026-12-23 21:15:00');
        S::facturationTimwe(4, S::PRODUIT_DAILY, 300, '2026-12-23 08:00:00');
        S::facturationPlayholding(5, S::TARIF_DAILY, 0.3, '2026-12-23 17:30:00');
        S::facturationPlayholding(6, S::TARIF_DAILY, 0.3, '2026-12-23 18:00:00', 'PLAYHOLDING_NOTIF_BILLED');
        S::desabonnementTimwe(7, S::TARIF_DAILY, '2026-12-23 09:00:00');
        S::desabonnementPlayholding(8, S::TARIF_DAILY, '2026-12-23 19:00:00');

        $toutes = $this->ligne($this->source->kpiParJour(self::J23, self::J23), self::J23);

        $this->assertSame(3, $toutes['nouveaux']);
        $this->assertSame(3, $toutes['facturations']);
        $this->assertSame(2, $toutes['desabonnes']);
        $this->assertSame(0.9, $toutes['revenu_tnd']);
    }

    public function test_les_lignes_playholding_anterieures_a_la_migration_sont_ignorees(): void
    {
        // Essais techniques avant la bascule du 23/12/2026 à 16 h : ils ne comptent pas.
        S::nouveauPlayholding(1, S::TARIF_DAILY, '2026-12-23 15:59:59');
        S::facturationPlayholding(2, S::TARIF_DAILY, 0.3, '2026-12-23 12:00:00');
        S::facturationPlayholding(2, S::TARIF_DAILY, 0.3, '2026-12-22 12:00:00', 'PLAYHOLDING_NOTIF_BILLED');
        S::desabonnementPlayholding(3, S::TARIF_DAILY, '2026-12-23 15:00:00');
        S::echec(4, S::TARIF_DAILY, '2026-12-23 15:30:00');

        $lignes = $this->source->kpiParJour(self::J22, self::J23);

        foreach ([self::J22, self::J23] as $jour) {
            $toutes = $this->ligne($lignes, $jour);
            $this->assertSame(0, $toutes['nouveaux']);
            $this->assertSame(0, $toutes['facturations']);
            $this->assertSame(0, $toutes['desabonnes']);
            $this->assertSame(0.0, $toutes['revenu_tnd']);
        }
        $this->assertSame([], $this->source->nouveauxParHeure(self::J22, self::J23));
    }

    public function test_le_montant_change_d_unite_entre_timwe_et_playholding(): void
    {
        S::facturationTimwe(1, S::PRODUIT_MONTHLY, 3000, '2026-12-23 08:00:00');          // millimes
        S::facturationPlayholding(2, S::TARIF_WEEKLY, 1.0, '2026-12-23 17:00:00');        // dinars

        $lignes = $this->source->kpiParJour(self::J23, self::J23);

        $this->assertSame(4.0, $this->ligne($lignes, self::J23)['revenu_tnd']);
        $this->assertSame(3.0, $this->ligne($lignes, self::J23, 'Monthly')['revenu_tnd']);
        $this->assertSame(1.0, $this->ligne($lignes, self::J23, 'Weekly')['revenu_tnd']);
    }

    public function test_l_offre_des_notifications_timwe_se_lit_dans_product_id(): void
    {
        // tarif_id faux (Monthly) sur une facturation Daily ; tarif_id absent sur les autres.
        S::facturationTimwe(1, S::PRODUIT_DAILY, 300, '2026-12-22 08:00:00', S::TARIF_MONTHLY);
        S::facturationTimwe(2, S::PRODUIT_WEEKLY, 1000, '2026-12-22 08:05:00');
        S::facturationTimwe(3, S::PRODUIT_MONTHLY, 3000, '2026-12-22 08:10:00');
        S::facturationTimwe(4, S::PRODUIT_MONTHLY_BIS, 3000, '2026-12-22 08:15:00', S::TARIF_DAILY);
        S::desabonnementTimweNotif(5, S::PRODUIT_WEEKLY, '2026-12-22 09:00:00');

        $lignes = $this->source->kpiParJour(self::J22, self::J22);

        $this->assertSame(1, $this->ligne($lignes, self::J22, 'Daily')['facturations']);
        $this->assertSame(0.3, $this->ligne($lignes, self::J22, 'Daily')['revenu_tnd']);
        $this->assertSame(1, $this->ligne($lignes, self::J22, 'Weekly')['facturations']);
        $this->assertSame(1, $this->ligne($lignes, self::J22, 'Weekly')['desabonnes']);
        $this->assertSame(2, $this->ligne($lignes, self::J22, 'Monthly')['facturations']);
        $this->assertSame(6.0, $this->ligne($lignes, self::J22, 'Monthly')['revenu_tnd']);
        $this->assertSame(4, $this->ligne($lignes, self::J22)['facturations']);
    }

    public function test_les_desabonnements_suivent_la_definition_du_document(): void
    {
        S::desabonnementTimwe(1, S::TARIF_MONTHLY, '2026-12-22 09:00:00');             // compte
        S::desabonnementTimweNotif(2, S::PRODUIT_DAILY, '2026-12-22 10:00:00');         // compte
        S::desabonnementTimweNotif(null, S::PRODUIT_DAILY, '2026-12-22 10:30:00');      // sans client : ignorée
        S::transaction('TIMWE_REQUEST_UNSUBSCRIPTION', 3, S::TARIF_DAILY, '2026-12-22 11:00:00',
            ['responseData' => ['subscriptionResult' => 'ERROR_NOT_SUBSCRIBED']]);      // refusée : ignorée
        S::suppressionAbonnement(4, S::TARIF_DAILY, '2026-12-22 12:00:00');             // pas un désabonnement (§8)
        S::desabonnementPlayholding(5, S::TARIF_DAILY, '2026-12-24 09:00:00');          // compte

        $lignes = $this->source->kpiParJour(self::J22, self::J24);

        $this->assertSame(2, $this->ligne($lignes, self::J22)['desabonnes']);
        $this->assertSame(1, $this->ligne($lignes, self::J22, 'Monthly')['desabonnes']);
        $this->assertSame(1, $this->ligne($lignes, self::J22, 'Daily')['desabonnes']);
        $this->assertSame(1, $this->ligne($lignes, self::J24)['desabonnes']);
    }

    public function test_playholding_request_unsubscription_n_est_jamais_un_desabonnement(): void
    {
        // À chaque nouvel abonnement, l'application demande l'arrêt des autres offres.
        S::nouveauPlayholding(1, S::TARIF_DAILY, '2026-12-24 09:00:00');
        S::demandeArretPlayholding(1, S::TARIF_WEEKLY, '2026-12-24 09:00:01');
        S::demandeArretPlayholding(1, S::TARIF_MONTHLY, '2026-12-24 09:00:02');
        S::transaction('PLAYHOLDING_REQUEST_UNSUBSCRIPTION', 2, S::TARIF_DAILY, '2026-12-24 10:00:00',
            ['response' => ['status' => 'OPTOUT_SUCCESS']]);

        $lignes = $this->source->kpiParJour(self::J24, self::J24);

        $this->assertSame(1, $this->ligne($lignes, self::J24)['nouveaux']);
        foreach (['Toutes', 'Daily', 'Weekly', 'Monthly'] as $offre) {
            $this->assertSame(0, $this->ligne($lignes, self::J24, $offre)['desabonnes'], $offre);
        }
    }

    public function test_les_demandes_refusees_et_les_notifications_non_livrees_ne_comptent_pas(): void
    {
        S::nouveauTimweRefuse(1, S::TARIF_DAILY, '2026-12-22 09:00:00');
        S::facturationTimweNonLivree(2, S::PRODUIT_DAILY, '2026-12-22 08:00:00');
        S::nouveauPlayholdingRefuse(3, S::TARIF_DAILY, '2026-12-24 09:00:00');
        S::confirmationPlayholding(4, S::TARIF_DAILY, '2026-12-24 09:00:00');   // pas une demande acceptée

        $lignes = $this->source->kpiParJour(self::J22, self::J24);

        foreach ([self::J22, self::J23, self::J24] as $jour) {
            $this->assertSame(0, $this->ligne($lignes, $jour)['nouveaux']);
            $this->assertSame(0, $this->ligne($lignes, $jour)['facturations']);
        }
    }

    public function test_un_client_qui_change_d_offre_compte_une_fois_dans_le_total_et_une_fois_par_offre(): void
    {
        S::nouveauTimwe(1, S::TARIF_DAILY, '2026-12-22 10:00:00');
        S::nouveauTimwe(1, S::TARIF_WEEKLY, '2026-12-22 11:00:00');   // même client, autre offre
        S::nouveauTimwe(1, S::TARIF_WEEKLY, '2026-12-22 11:05:00');   // même client, même offre : une fois
        S::nouveauTimwe(2, S::TARIF_DAILY, '2026-12-22 12:00:00');

        $lignes = $this->source->kpiParJour(self::J22, self::J22);

        $this->assertSame(2, $this->ligne($lignes, self::J22)['nouveaux']);
        $this->assertSame(2, $this->ligne($lignes, self::J22, 'Daily')['nouveaux']);
        $this->assertSame(1, $this->ligne($lignes, self::J22, 'Weekly')['nouveaux']);
        $this->assertSame(0, $this->ligne($lignes, self::J22, 'Monthly')['nouveaux']);
    }

    public function test_un_evenement_sans_offre_reconnue_ne_compte_que_dans_toutes(): void
    {
        S::nouveauTimwe(1, 999, '2026-12-22 10:00:00');
        S::facturationTimwe(2, 11111, 500, '2026-12-22 08:00:00');

        $lignes = $this->source->kpiParJour(self::J22, self::J22);

        $this->assertCount(4, $lignes);
        $this->assertSame(1, $this->ligne($lignes, self::J22)['nouveaux']);
        $this->assertSame(1, $this->ligne($lignes, self::J22)['facturations']);
        $this->assertSame(0.5, $this->ligne($lignes, self::J22)['revenu_tnd']);
        foreach (['Daily', 'Weekly', 'Monthly'] as $offre) {
            $this->assertSame(0, $this->ligne($lignes, self::J22, $offre)['nouveaux']);
            $this->assertSame(0, $this->ligne($lignes, self::J22, $offre)['facturations']);
        }
        $this->assertSame(['Toutes'], array_column($this->source->nouveauxParHeure(self::J22, self::J22), 'offre'));
    }

    public function test_les_bornes_de_la_periode_sont_incluses_et_chaque_jour_est_rendu(): void
    {
        S::nouveauTimwe(1, S::TARIF_DAILY, '2026-12-19 23:59:59');   // veille : hors période
        S::nouveauTimwe(2, S::TARIF_DAILY, '2026-12-20 00:00:00');
        S::nouveauTimwe(3, S::TARIF_DAILY, '2026-12-22 23:59:59');
        S::nouveauTimwe(4, S::TARIF_DAILY, '2026-12-23 00:00:00');   // lendemain : hors période

        $lignes = $this->source->kpiParJour('2026-12-20', self::J22);

        $this->assertSame(['2026-12-20', '2026-12-21', self::J22], array_values(array_unique(array_column($lignes, 'jour'))));
        $this->assertSame(1, $this->ligne($lignes, '2026-12-20')['nouveaux']);
        $this->assertSame(0, $this->ligne($lignes, '2026-12-21')['nouveaux']);
        $this->assertSame(1, $this->ligne($lignes, self::J22)['nouveaux']);
    }

    public function test_les_prelevements_echoues_sont_non_disponibles_avant_le_24_decembre(): void
    {
        S::echec(1, S::TARIF_DAILY, '2026-12-23 18:00:00');   // enregistré, mais la journée est incomplète
        S::echec(2, S::TARIF_DAILY, '2026-12-24 06:00:00');
        S::echec(3, S::TARIF_WEEKLY, '2026-12-24 06:10:00');

        $lignes = $this->source->kpiParJour(self::J22, '2026-12-25');

        foreach (['Toutes', 'Daily', 'Weekly', 'Monthly'] as $offre) {
            $this->assertNull($this->ligne($lignes, self::J22, $offre)['prelevements_echoues']);
            $this->assertNull($this->ligne($lignes, self::J23, $offre)['prelevements_echoues']);
        }
        $this->assertSame(2, $this->ligne($lignes, self::J24)['prelevements_echoues']);
        $this->assertSame(1, $this->ligne($lignes, self::J24, 'Daily')['prelevements_echoues']);
        $this->assertSame(0, $this->ligne($lignes, self::J24, 'Monthly')['prelevements_echoues']);
        $this->assertSame(0, $this->ligne($lignes, '2026-12-25')['prelevements_echoues']);
        // Un échec n'est ni une facturation ni un revenu.
        $this->assertSame(0, $this->ligne($lignes, self::J24)['facturations']);
        $this->assertSame(0.0, $this->ligne($lignes, self::J24)['revenu_tnd']);
    }

    public function test_une_offre_n_a_pas_de_ligne_avant_son_lancement(): void
    {
        // Daily et Weekly existent depuis le 30/07/2026 : avant, « non disponible », jamais 0.
        S::nouveauTimwe(1, S::TARIF_MONTHLY, '2026-07-29 10:00:00');
        S::nouveauTimwe(2, S::TARIF_DAILY, '2026-07-29 11:00:00');    // donnée parasite avant le lancement
        S::nouveauTimwe(3, S::TARIF_DAILY, '2026-07-30 10:00:00');

        $lignes = $this->source->kpiParJour('2026-07-29', '2026-07-30');
        $offres = static fn (string $jour): array => array_column(
            array_values(array_filter($lignes, static fn (array $l): bool => $l['jour'] === $jour)),
            'offre'
        );

        $this->assertSame(['Toutes', 'Monthly'], $offres('2026-07-29'));
        $this->assertSame(['Toutes', 'Daily', 'Weekly', 'Monthly'], $offres('2026-07-30'));
        $this->assertSame(2, $this->ligne($lignes, '2026-07-29')['nouveaux']);

        $heures = $this->source->nouveauxParHeure('2026-07-29', '2026-07-30');
        $this->assertNull($this->ligne($heures, '2026-07-29', 'Daily'));
        $this->assertNotNull($this->ligne($heures, '2026-07-30', 'Daily'));
    }

    public function test_nouveaux_abonnes_par_heure(): void
    {
        S::nouveauTimwe(1, S::TARIF_DAILY, '2026-12-22 15:05:00');
        S::nouveauTimwe(1, S::TARIF_DAILY, '2026-12-22 15:40:00');     // même client, même heure : une fois
        S::nouveauTimwe(2, S::TARIF_WEEKLY, '2026-12-22 15:59:59');
        S::nouveauTimwe(1, S::TARIF_WEEKLY, '2026-12-22 18:00:00');    // même client, autre heure : recompte
        S::facturationTimwe(3, S::PRODUIT_DAILY, 300, '2026-12-22 08:00:00');   // pas un nouvel abonné

        $heures = $this->source->nouveauxParHeure(self::J22, self::J22);

        $this->assertEqualsCanonicalizing([
            ['jour' => self::J22, 'heure' => 15, 'offre' => 'Toutes', 'nouveaux' => 2],
            ['jour' => self::J22, 'heure' => 18, 'offre' => 'Toutes', 'nouveaux' => 1],
            ['jour' => self::J22, 'heure' => 15, 'offre' => 'Daily', 'nouveaux' => 1],
            ['jour' => self::J22, 'heure' => 15, 'offre' => 'Weekly', 'nouveaux' => 1],
            ['jour' => self::J22, 'heure' => 18, 'offre' => 'Weekly', 'nouveaux' => 1],
        ], $heures);
    }

    public function test_la_vue_op_evenements_donne_les_memes_chiffres_que_la_sous_requete(): void
    {
        $vues = DB::select(
            "SELECT COUNT(*) AS n FROM information_schema.views WHERE table_schema = DATABASE() AND table_name = 'op_evenements'"
        );
        if ((int) $vues[0]->n === 0) {
            $this->markTestSkipped('Vue op_evenements absente (droit CREATE VIEW manquant sur la base de test).');
        }

        S::nouveauTimwe(1, S::TARIF_DAILY, '2026-12-23 10:00:00');
        S::nouveauPlayholding(1, S::TARIF_WEEKLY, '2026-12-23 17:00:00');
        S::nouveauPlayholding(2, S::TARIF_DAILY, '2026-12-23 15:00:00');     // avant la bascule : ignorée
        S::facturationTimwe(3, S::PRODUIT_MONTHLY, 3000, '2026-12-23 08:00:00');
        S::facturationPlayholding(4, S::TARIF_DAILY, 0.3, '2026-12-23 18:00:00');
        S::echec(5, S::TARIF_DAILY, '2026-12-24 06:00:00');
        S::desabonnementTimweNotif(6, S::PRODUIT_DAILY, '2026-12-23 09:00:00');
        S::demandeArretPlayholding(7, S::TARIF_DAILY, '2026-12-24 09:00:00');

        // Requête du §6.2, telle qu'écrite dans le cahier des charges, sur la vue.
        $surLaVue = DB::select(<<<'SQL'
SELECT jour,
       COUNT(DISTINCT IF(type='nouveau', client_id, NULL))     AS nouveaux,
       SUM(type='desabonnement')                               AS desabonnes,
       SUM(type='facturation')                                 AS facturations,
       ROUND(SUM(montant), 1)                                  AS revenu_tnd,
       COUNT(DISTINCT IF(type='facturation', client_id, NULL)) AS clients_factures,
       SUM(type='echec')                                       AS prelevements_echoues
FROM op_evenements
WHERE moment >= ? AND moment < ? + INTERVAL 1 DAY
GROUP BY jour
ORDER BY jour
SQL, [self::J23, self::J24]);
        $sousRequete = DB::select(...(new OpSql)->evenementsParJour(self::J23, self::J24));

        $this->assertCount(2, $surLaVue);
        $this->assertEquals($surLaVue, $sousRequete);
        $this->assertSame(1, (int) $surLaVue[0]->nouveaux);
        $this->assertSame(2, (int) $surLaVue[0]->facturations);
        $this->assertSame(1, (int) $surLaVue[1]->prelevements_echoues);
    }

    // ------------------------------------------------------------------
    // §6.3 : abonnés actifs en fin de journée
    // ------------------------------------------------------------------

    public function test_abonnes_actifs_et_detection_de_l_essai_gratuit(): void
    {
        S::abonnement(1, S::TARIF_DAILY, '2026-12-22 10:00:00');                               // essai de 72 h
        S::abonnement(2, S::TARIF_DAILY, '2026-12-21 08:00:00', '2026-12-24 07:20:00');        // 71 h : essai
        S::abonnement(3, S::TARIF_DAILY, '2026-12-21 08:00:00', '2026-12-24 09:59:00');        // 73 h : essai
        S::abonnement(4, S::TARIF_DAILY, '2026-12-23 06:00:00', '2026-12-24 06:00:00');        // 24 h : payant
        S::abonnement(5, S::TARIF_WEEKLY, '2026-12-20 06:00:00', '2026-12-27 06:00:00');       // payant
        S::abonnement(6, S::TARIF_MONTHLY, '2026-12-01 06:00:00', '2026-12-31 06:00:00');      // payant
        S::abonnement(7, S::TARIF_MONTHLY, '2026-12-20 06:00:00', '2026-12-23 06:00:00');      // essai Monthly, fini le 23
        S::abonnement(8, 77, '2026-12-01 06:00:00', '2026-12-31 06:00:00');                    // autre programme : ignoré

        $lignes = $this->source->kpiParJour(self::J23, self::J23);

        $toutes = $this->ligne($lignes, self::J23);
        $this->assertSame(6, $toutes['actifs']);
        $this->assertSame(3, $toutes['actifs_hors_essai']);
        $this->assertSame(['actifs' => 4, 'hors' => 1], $this->actifs($lignes, self::J23, 'Daily'));
        $this->assertSame(['actifs' => 1, 'hors' => 1], $this->actifs($lignes, self::J23, 'Weekly'));
        $this->assertSame(['actifs' => 1, 'hors' => 1], $this->actifs($lignes, self::J23, 'Monthly'));
    }

    public function test_un_acces_compte_du_jour_de_creation_a_la_veille_de_sa_fin(): void
    {
        // Fin de journée = minuit : un accès qui finit le 23 n'est plus actif le 23 au soir.
        S::abonnement(1, S::TARIF_MONTHLY, '2026-12-21 23:50:00', '2026-12-23 00:10:00');
        S::abonnement(2, S::TARIF_MONTHLY, '2026-12-22 08:00:00', '2026-12-22 20:00:00');   // créé et fini le même jour
        S::abonnementSansFin(3, S::TARIF_MONTHLY, '2026-12-01 08:00:00');                     // sans date de fin : ignoré

        $lignes = $this->source->kpiParJour('2026-12-20', self::J23);

        $this->assertSame(0, $this->ligne($lignes, '2026-12-20')['actifs']);
        $this->assertSame(1, $this->ligne($lignes, '2026-12-21')['actifs']);
        $this->assertSame(1, $this->ligne($lignes, self::J22)['actifs']);
        $this->assertSame(0, $this->ligne($lignes, self::J23)['actifs']);
    }

    public function test_un_client_avec_deux_acces_a_la_meme_offre_compte_une_fois(): void
    {
        S::abonnement(1, S::TARIF_DAILY, '2026-12-21 10:00:00');                              // essai
        S::abonnement(1, S::TARIF_DAILY, '2026-12-22 10:00:00', '2026-12-25 23:00:00');       // payant : l'emporte
        S::abonnement(1, S::TARIF_WEEKLY, '2026-12-22 10:00:00', '2026-12-29 10:00:00');      // autre offre : compte à part

        $lignes = $this->source->kpiParJour(self::J22, self::J22);

        $this->assertSame(['actifs' => 1, 'hors' => 1], $this->actifs($lignes, self::J22, 'Daily'));
        $this->assertSame(['actifs' => 1, 'hors' => 1], $this->actifs($lignes, self::J22, 'Weekly'));
        $this->assertSame(['actifs' => 2, 'hors' => 2], $this->actifs($lignes, self::J22, 'Toutes'));
    }

    public function test_les_arrets_lus_dans_transactions_history_coupent_l_acces(): void
    {
        // Depuis la migration, la date de fin de client_abonnement n'est pas toujours avancée.
        foreach ([1, 2, 3, 4, 5, 6, 7] as $client) {
            S::abonnement($client, S::TARIF_MONTHLY, '2026-12-10 08:00:00', '2027-01-09 08:00:00');
        }
        S::suppressionAbonnement(1, S::TARIF_MONTHLY, '2026-12-22 12:00:00');       // coupe le 22
        S::suppressionAbonnement(2, null, '2026-12-22 12:00:00');                   // sans tarif : coupe aussi
        S::suppressionAbonnement(3, S::TARIF_DAILY, '2026-12-22 12:00:00');         // autre offre : ne coupe pas
        S::suppressionAbonnement(4, S::TARIF_MONTHLY, '2026-12-09 12:00:00');       // avant la création : ne coupe pas
        S::desabonnementPlayholding(5, S::TARIF_MONTHLY, '2026-12-23 17:00:00');    // après la migration : coupe le 23
        S::desabonnementPlayholding(6, S::TARIF_MONTHLY, '2026-12-22 17:00:00');    // avant la migration : ignoré
        S::desabonnementTimweNotif(7, S::PRODUIT_MONTHLY, '2026-12-22 12:00:00');   // notification TIMWE après août : ignorée

        $lignes = $this->source->kpiParJour('2026-12-21', self::J23);

        $this->assertSame(7, $this->ligne($lignes, '2026-12-21', 'Monthly')['actifs']);
        $this->assertSame(5, $this->ligne($lignes, self::J22, 'Monthly')['actifs']);
        $this->assertSame(4, $this->ligne($lignes, self::J23, 'Monthly')['actifs']);
    }

    public function test_les_notifications_d_arret_timwe_ne_coupent_l_acces_qu_avant_aout_2026(): void
    {
        S::abonnement(1, S::TARIF_MONTHLY, '2026-07-01 08:00:00', '2026-07-31 08:00:00');
        S::abonnement(2, S::TARIF_MONTHLY, '2026-07-01 08:00:00', '2026-07-31 08:00:00');
        S::desabonnementTimweNotif(1, S::PRODUIT_MONTHLY, '2026-07-10 12:00:00');     // tarif_id absent : toutes offres
        S::desabonnementTimweNotif(null, S::PRODUIT_MONTHLY, '2026-07-10 12:00:00');  // sans client : ignorée

        $lignes = $this->source->kpiParJour('2026-07-09', '2026-07-10');

        $this->assertSame(2, $this->ligne($lignes, '2026-07-09', 'Monthly')['actifs']);
        $this->assertSame(1, $this->ligne($lignes, '2026-07-10', 'Monthly')['actifs']);
    }

    public function test_la_marge_de_47_jours_s_applique_a_chaque_jour(): void
    {
        // Créé 47 jours avant le 22 (donc 48 jours avant le 23) : vu le 22, plus le 23.
        S::abonnement(1, S::TARIF_MONTHLY, '2026-11-05 09:00:00', '2027-01-31 09:00:00');
        S::abonnement(2, S::TARIF_MONTHLY, '2026-11-06 09:00:00', '2027-01-31 09:00:00');
        S::abonnement(3, S::TARIF_MONTHLY, '2026-11-04 09:00:00', '2027-01-31 09:00:00');   // 48 jours avant le 22

        $fenetre = $this->source->kpiParJour(self::J22, self::J23);
        $seul22 = $this->source->kpiParJour(self::J22, self::J22);
        $seul23 = $this->source->kpiParJour(self::J23, self::J23);

        $this->assertSame(2, $this->ligne($fenetre, self::J22)['actifs']);
        $this->assertSame(1, $this->ligne($fenetre, self::J23)['actifs']);
        // Une fenêtre de plusieurs jours donne exactement le calcul nocturne d'un seul jour.
        $this->assertSame($this->ligne($seul22, self::J22), $this->ligne($fenetre, self::J22));
        $this->assertSame($this->ligne($seul23, self::J23), $this->ligne($fenetre, self::J23));
    }

    // ------------------------------------------------------------------
    // §6.4 : prélèvements du matin
    // ------------------------------------------------------------------

    public function test_prelevements_du_matin_a_la_meme_heure_que_la_veille(): void
    {
        S::facturationTimwe(1, S::PRODUIT_DAILY, 300, '2026-12-23 08:00:00');
        S::facturationTimwe(2, S::PRODUIT_MONTHLY, 3000, '2026-12-23 10:29:59');
        S::facturationTimwe(3, S::PRODUIT_DAILY, 300, '2026-12-23 10:30:00');      // 10 h 30 pile : exclue
        S::facturationPlayholding(4, S::TARIF_DAILY, 0.3, '2026-12-23 17:00:00');  // après-midi : exclue
        S::facturationPlayholding(5, S::TARIF_DAILY, 0.3, '2026-12-24 09:00:00');
        S::echec(6, S::TARIF_DAILY, '2026-12-24 09:10:00');
        S::echec(7, S::TARIF_DAILY, '2026-12-24 09:20:00');
        S::echec(8, S::TARIF_DAILY, '2026-12-24 11:00:00');                        // après l'heure : exclu
        S::nouveauPlayholding(9, S::TARIF_DAILY, '2026-12-24 09:00:00');           // ni réussi ni échoué

        $matin = $this->source->prelevementsMatin(self::J24, '10:30');

        $this->assertSame([
            // TIMWE n'enregistrait pas les échecs : « non disponible », ni 0 ni 100 %.
            ['jour' => self::J23, 'reussis' => 2, 'echoues' => null, 'montant_tnd' => 3.3, 'taux_reussite' => null],
            ['jour' => self::J24, 'reussis' => 1, 'echoues' => 2, 'montant_tnd' => 0.3, 'taux_reussite' => 33.3],
        ], $matin);
    }

    public function test_prelevements_du_matin_filtre_par_offre_et_sans_donnee(): void
    {
        S::facturationPlayholding(1, S::TARIF_DAILY, 0.3, '2026-12-25 09:00:00');
        S::facturationPlayholding(2, S::TARIF_WEEKLY, 1.0, '2026-12-25 09:05:00');
        S::echec(3, S::TARIF_WEEKLY, '2026-12-25 09:10:00');

        $weekly = $this->source->prelevementsMatin('2026-12-25', '10:30:00', 'Weekly');
        $monthly = $this->source->prelevementsMatin('2026-12-25', '10:30', 'Monthly');
        $toutes = $this->source->prelevementsMatin('2026-12-25', '10:30', 'Toutes');

        $this->assertSame(['jour' => '2026-12-25', 'reussis' => 1, 'echoues' => 1, 'montant_tnd' => 1.0, 'taux_reussite' => 50.0], $weekly[1]);
        // Aucun prélèvement : 0 réussi, mais un taux « non disponible » (pas 0 %, pas 100 %).
        $this->assertSame(['jour' => '2026-12-25', 'reussis' => 0, 'echoues' => 0, 'montant_tnd' => 0.0, 'taux_reussite' => null], $monthly[1]);
        $this->assertSame(2, $toutes[1]['reussis']);
        $this->assertSame(self::J24, $toutes[0]['jour']);
        $this->assertSame(0, $toutes[0]['echoues']);
        $this->assertNull($toutes[0]['taux_reussite']);
    }

    public function test_une_offre_ou_une_heure_invalide_est_refusee(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->source->prelevementsMatin(self::J24, '10:30', 'Gold');
    }

    // ------------------------------------------------------------------
    // §6.5 : conversion après l'essai gratuit
    // ------------------------------------------------------------------

    public function test_conversion_apres_essai_sur_7_jours(): void
    {
        $jour = '2026-12-10';
        S::nouveauTimwe(1, S::TARIF_DAILY, "$jour 10:00:00");
        S::nouveauTimwe(1, S::TARIF_DAILY, "$jour 10:05:00");                              // double demande : un inscrit
        S::nouveauTimwe(2, S::TARIF_DAILY, "$jour 11:00:00");
        S::nouveauTimwe(3, S::TARIF_DAILY, "$jour 12:00:00");
        S::nouveauTimwe(4, S::TARIF_DAILY, "$jour 13:00:00");
        S::facturationTimwe(1, S::PRODUIT_DAILY, 300, '2026-12-13 08:00:00');              // facturé à J+3
        S::facturationTimwe(1, S::PRODUIT_DAILY, 300, '2026-12-14 08:00:00');              // deux fois : compte une fois
        S::facturationTimwe(2, S::PRODUIT_DAILY, 300, '2026-12-17 23:59:59');              // dernière seconde de la fenêtre
        S::facturationTimwe(3, S::PRODUIT_DAILY, 300, '2026-12-18 00:00:00');              // trop tard
        S::facturationTimweNonLivree(4, S::PRODUIT_DAILY, '2026-12-12 08:00:00');          // non livrée
        S::facturationTimwe(5, S::PRODUIT_DAILY, 300, '2026-12-12 08:00:00');              // autre client

        $toutes = $this->ligne($this->source->conversion($jour, $jour), $jour);

        $this->assertSame(['jour' => $jour, 'offre' => 'Toutes', 'inscrits' => 4, 'factures_7j' => 2], $toutes);
    }

    public function test_conversion_lit_les_facturations_des_deux_systemes(): void
    {
        S::nouveauTimwe(1, S::TARIF_DAILY, '2026-12-20 10:00:00');
        S::nouveauTimwe(2, S::TARIF_DAILY, '2026-12-20 11:00:00');
        S::nouveauPlayholding(3, S::TARIF_DAILY, '2026-12-23 18:00:00');
        S::facturationPlayholding(1, S::TARIF_DAILY, 0.3, '2026-12-24 06:00:00');                              // Playholding
        S::facturationPlayholding(2, S::TARIF_DAILY, 0.3, '2026-12-23 10:00:00');                              // avant la bascule : ignorée
        S::facturationPlayholding(3, S::TARIF_DAILY, 0.3, '2026-12-26 18:30:00', 'PLAYHOLDING_NOTIF_BILLED');
        S::echec(2, S::TARIF_DAILY, '2026-12-24 06:00:00');                                                    // échec : pas une facturation

        $lignes = $this->source->conversion('2026-12-20', self::J23);

        $this->assertSame(['inscrits' => 2, 'factures_7j' => 1], $this->conv($lignes, '2026-12-20'));
        $this->assertSame(['inscrits' => 0, 'factures_7j' => 0], $this->conv($lignes, '2026-12-21'));
        $this->assertSame(['inscrits' => 1, 'factures_7j' => 1], $this->conv($lignes, self::J23));
    }

    public function test_conversion_par_offre_exige_une_facturation_dans_la_meme_offre(): void
    {
        $jour = '2026-12-10';
        S::nouveauTimwe(1, S::TARIF_DAILY, "$jour 10:00:00");
        S::nouveauTimwe(1, S::TARIF_WEEKLY, "$jour 11:00:00");                   // a changé d'offre le même jour
        S::nouveauTimwe(2, S::TARIF_MONTHLY, "$jour 12:00:00");
        S::facturationTimwe(1, S::PRODUIT_WEEKLY, 1000, '2026-12-13 08:00:00');  // facturé en Weekly seulement
        S::facturationTimwe(2, S::PRODUIT_MONTHLY_BIS, 3000, '2026-12-13 08:00:00', S::TARIF_DAILY);

        $lignes = $this->source->conversion($jour, $jour);

        $this->assertSame(['inscrits' => 2, 'factures_7j' => 2], $this->conv($lignes, $jour, 'Toutes'));
        $this->assertSame(['inscrits' => 1, 'factures_7j' => 0], $this->conv($lignes, $jour, 'Daily'));
        $this->assertSame(['inscrits' => 1, 'factures_7j' => 1], $this->conv($lignes, $jour, 'Weekly'));
        $this->assertSame(['inscrits' => 1, 'factures_7j' => 1], $this->conv($lignes, $jour, 'Monthly'));
    }

    // ------------------------------------------------------------------
    // §6.6 : remises
    // ------------------------------------------------------------------

    public function test_remises_dedoublonnees_et_limitees_a_la_boutique_16(): void
    {
        $this->jeuRemises();

        $marchands = $this->source->marchands('2026-12-01', self::J23);

        $this->assertSame([
            ['marchand' => 'Baguette & Baguette', 'categorie' => 'Restauration', 'remises' => 3, 'clients' => 2],
            ['marchand' => 'Zen', 'categorie' => 'Bien-être', 'remises' => 1, 'clients' => 1],
        ], $marchands);
    }

    public function test_remises_par_categorie_total_et_limite(): void
    {
        $this->jeuRemises();
        S::marchand(3, 'Waffle Snap', 1);
        S::promotion(30, 3);
        S::remise(1, 30, '2026-12-05 10:00:00');

        $this->assertSame([
            ['categorie' => 'Restauration', 'remises' => 4, 'clients' => 2],
            ['categorie' => 'Bien-être', 'remises' => 1, 'clients' => 1],
        ], $this->source->categories('2026-12-01', self::J23));
        $this->assertSame(['remises' => 5, 'clients' => 2], $this->source->totalRemises('2026-12-01', self::J23));

        // À égalité de remises, tri par nom de marchand ; la limite s'applique après le tri.
        $top2 = $this->source->marchands('2026-12-01', self::J23, 2);
        $this->assertSame(['Baguette & Baguette', 'Waffle Snap'], array_column($top2, 'marchand'));

        // Période sans aucune remise.
        $this->assertSame([], $this->source->marchands('2026-11-01', '2026-11-30'));
        $this->assertSame(['remises' => 0, 'clients' => 0], $this->source->totalRemises('2026-11-01', '2026-11-30'));
    }

    // ------------------------------------------------------------------
    // §6.7 : contrôles de la migration
    // ------------------------------------------------------------------

    public function test_controle_a_clients_preleves_deux_fois_le_meme_jour_pour_la_meme_offre(): void
    {
        S::facturationPlayholding(1, S::TARIF_DAILY, 0.3, '2026-12-24 06:00:00');
        S::facturationPlayholding(1, S::TARIF_DAILY, 0.3, '2026-12-24 07:00:00', 'PLAYHOLDING_NOTIF_BILLED');   // doublon
        S::facturationPlayholding(2, S::TARIF_DAILY, 0.3, '2026-12-24 06:00:00');
        S::facturationPlayholding(2, S::TARIF_WEEKLY, 1.0, '2026-12-24 07:00:00');    // autre offre : conforme
        S::facturationPlayholding(3, S::TARIF_DAILY, 0.3, '2026-12-24 06:00:00');
        S::facturationPlayholding(3, S::TARIF_DAILY, 0.3, '2026-12-25 06:00:00');     // autre jour : conforme

        $this->assertSame(1, $this->controle('A', self::J24, '2026-12-25'));
        $this->assertSame(0, $this->controle('A', '2026-12-25', '2026-12-25'));
    }

    public function test_controle_b_clients_preleves_apres_un_arret_sans_nouvel_abonnement(): void
    {
        // Client 1 : arrêt puis prélèvement : à vérifier.
        S::desabonnementPlayholding(1, S::TARIF_DAILY, '2026-12-24 08:00:00');
        S::facturationPlayholding(1, S::TARIF_DAILY, 0.3, '2026-12-25 06:00:00');
        // Client 2 : arrêt, nouvel abonnement confirmé, puis prélèvement : conforme.
        S::desabonnementPlayholding(2, S::TARIF_DAILY, '2026-12-24 08:00:00');
        S::confirmationPlayholding(2, S::TARIF_DAILY, '2026-12-24 12:00:00');
        S::facturationPlayholding(2, S::TARIF_DAILY, 0.3, '2026-12-25 06:00:00');
        // Client 3 : prélèvement avant l'arrêt : conforme.
        S::facturationPlayholding(3, S::TARIF_DAILY, 0.3, '2026-12-25 06:00:00');
        S::desabonnementPlayholding(3, S::TARIF_DAILY, '2026-12-25 08:00:00');
        // Client 4 : arrêt d'une autre offre : conforme.
        S::desabonnementPlayholding(4, S::TARIF_WEEKLY, '2026-12-24 08:00:00');
        S::facturationPlayholding(4, S::TARIF_DAILY, 0.3, '2026-12-25 06:00:00');

        $this->assertSame(1, $this->controle('B', '2026-12-25', '2026-12-25'));
        $this->assertSame(0, $this->controle('B', self::J24, self::J24));
    }

    public function test_controle_c_clients_renouveles_pendant_leur_essai_gratuit(): void
    {
        // Client 1 : renouvelé 24 h après le début de son essai : à vérifier.
        S::confirmationPlayholding(1, S::TARIF_DAILY, '2026-12-24 10:00:00', 3);
        S::facturationPlayholding(1, S::TARIF_DAILY, 0.3, '2026-12-25 10:00:00');
        // Client 2 : renouvelé après 72 h : conforme.
        S::confirmationPlayholding(2, S::TARIF_DAILY, '2026-12-24 10:00:00', 3);
        S::facturationPlayholding(2, S::TARIF_DAILY, 0.3, '2026-12-27 10:00:00');
        // Client 3 : sans essai (freeperiod 0) : conforme.
        S::confirmationPlayholding(3, S::TARIF_DAILY, '2026-12-24 10:00:00', 0);
        S::facturationPlayholding(3, S::TARIF_DAILY, 0.3, '2026-12-25 10:00:00');
        // Client 4 : première facturation (BILLED), pas un renouvellement : conforme.
        S::confirmationPlayholding(4, S::TARIF_DAILY, '2026-12-24 10:00:00', 3);
        S::facturationPlayholding(4, S::TARIF_DAILY, 0.3, '2026-12-25 10:00:00', 'PLAYHOLDING_NOTIF_BILLED');

        $this->assertSame(1, $this->controle('C', '2026-12-25', '2026-12-27'));
        $this->assertSame(0, $this->controle('C', '2026-12-26', '2026-12-27'));
    }

    public function test_controle_d_demandes_acceptees_jamais_confirmees(): void
    {
        S::nouveauPlayholding(1, S::TARIF_DAILY, '2026-12-24 10:00:00');              // jamais confirmée
        S::nouveauPlayholding(2, S::TARIF_DAILY, '2026-12-24 10:00:00');
        S::confirmationPlayholding(2, S::TARIF_DAILY, '2026-12-24 10:00:20');         // confirmée
        S::nouveauPlayholding(3, S::TARIF_DAILY, '2026-12-24 10:00:00');
        S::confirmationPlayholding(3, S::TARIF_DAILY, '2026-12-24 09:57:00');         // confirmation arrivée 3 min avant : admise
        S::nouveauPlayholding(4, S::TARIF_DAILY, '2026-12-24 10:00:00');
        S::confirmationPlayholding(4, S::TARIF_DAILY, '2026-12-24 09:00:00');         // ancienne confirmation : ne vaut pas
        S::nouveauPlayholdingRefuse(5, S::TARIF_DAILY, '2026-12-24 10:00:00');        // refusée : hors contrôle

        $this->assertSame(2, $this->controle('D', self::J24, self::J24));
        $this->assertSame(0, $this->controle('D', '2026-12-25', '2026-12-25'));
    }

    public function test_controle_e_nouveaux_abonnes_confirmes_sans_acces(): void
    {
        S::confirmationPlayholding(1, S::TARIF_DAILY, '2026-12-24 10:00:00');         // aucun accès
        S::confirmationPlayholding(2, S::TARIF_DAILY, '2026-12-24 10:00:00');
        S::abonnement(2, S::TARIF_DAILY, '2026-12-24 10:00:05');                      // accès ouvert
        S::confirmationPlayholding(3, S::TARIF_DAILY, '2026-12-24 10:00:00');
        S::abonnement(3, S::TARIF_DAILY, '2026-12-20 10:00:00', '2026-12-23 10:00:00');   // accès déjà expiré
        S::confirmationPlayholding(4, S::TARIF_DAILY, '2026-12-24 10:00:00');
        S::abonnement(4, 77, '2026-12-24 10:00:05', '2027-01-24 10:00:00');           // accès d'un autre programme

        $this->assertSame(3, $this->controle('E', self::J24, self::J24));
        $this->assertSame(0, $this->controle('E', '2026-12-25', '2026-12-25'));
    }

    public function test_controle_f_operations_encore_traitees_par_timwe(): void
    {
        S::nouveauTimwe(1, S::TARIF_DAILY, '2026-12-23 20:00:00');                    // soir de la bascule : toléré
        S::facturationTimwe(2, S::PRODUIT_DAILY, 300, '2026-12-24 06:00:00');
        S::nouveauTimweRefuse(3, S::TARIF_DAILY, '2026-12-24 07:00:00');              // même refusée, c'est une opération TIMWE
        S::desabonnementTimwe(4, S::TARIF_DAILY, '2026-12-24 08:00:00');              // hors contrôle

        $this->assertSame(0, $this->controle('F', self::J23, self::J23));
        $this->assertSame(2, $this->controle('F', self::J23, self::J24));
    }

    public function test_les_controles_ignorent_les_lignes_anterieures_a_la_migration(): void
    {
        S::facturationPlayholding(1, S::TARIF_DAILY, 0.3, '2026-12-23 10:00:00');
        S::facturationPlayholding(1, S::TARIF_DAILY, 0.3, '2026-12-23 11:00:00');
        S::nouveauPlayholding(2, S::TARIF_DAILY, '2026-12-23 12:00:00');
        S::confirmationPlayholding(3, S::TARIF_DAILY, '2026-12-23 12:00:00');

        $controles = $this->source->controlesMigration(self::J23, self::J23);

        $this->assertSame(['A', 'B', 'C', 'D', 'E', 'F'], array_keys($controles));
        foreach ($controles as $code => $controle) {
            $this->assertSame(0, $controle['total'], "Contrôle {$code}");
            $this->assertTrue($controle['conforme']);
            $this->assertSame(OpSql::CONTROLES[$code], $controle['libelle']);
        }
    }

    // ------------------------------------------------------------------
    // Fraîcheur, confidentialité, connexion
    // ------------------------------------------------------------------

    public function test_derniere_activite_de_la_source(): void
    {
        $this->assertNull($this->source->derniereActivite());

        S::activite('2026-12-24 00:10:00');
        S::nouveauTimwe(1, S::TARIF_DAILY, '2026-12-23 10:00:00');   // insérée après, mais plus ancienne

        $this->assertSame('2026-12-24 00:10:00', $this->source->derniereActivite());
    }

    public function test_aucun_identifiant_client_ne_sort_de_la_source(): void
    {
        $this->jeuRemises();
        S::nouveauPlayholding(987654, S::TARIF_DAILY, '2026-12-23 18:00:00');
        S::facturationPlayholding(987654, S::TARIF_DAILY, 0.3, '2026-12-24 06:00:00');
        S::abonnement(987654, S::TARIF_DAILY, '2026-12-23 18:00:00');

        $resultats = [
            $this->source->kpiParJour(self::J23, self::J24),
            $this->source->nouveauxParHeure(self::J23, self::J24),
            $this->source->conversion(self::J23, self::J24),
            $this->source->prelevementsMatin(self::J24, '10:30'),
            $this->source->marchands('2026-12-01', self::J24),
            $this->source->categories('2026-12-01', self::J24),
            $this->source->totalRemises('2026-12-01', self::J24),
            $this->source->controlesMigration(self::J23, self::J24),
        ];

        $cles = [];
        array_walk_recursive($resultats, static function ($valeur, $cle) use (&$cles): void {
            $cles[(string) $cle] = true;
        });
        foreach (array_keys($cles) as $cle) {
            $this->assertDoesNotMatchRegularExpression('/client_id|telephone|msisdn|phone|nom|name/i', $cle);
        }
        $json = json_encode($resultats);
        $this->assertStringNotContainsString('987654', $json);
        $this->assertStringNotContainsString('216000', $json);
    }

    public function test_le_jeu_d_essai_refuse_une_base_qui_n_est_pas_une_base_de_test(): void
    {
        // Un .env pointé sur une vraie base : aucune table ne doit être créée ni supprimée.
        $defaut = DB::getDefaultConnection();
        config(['database.connections.op_garde' => ['database' => 'clubprivileges'] + config("database.connections.{$defaut}")]);

        try {
            DB::setDefaultConnection('op_garde');
            $this->assertStringContainsString('ne se termine pas par « _test »', (string) S::raisonRefus());
            foreach (['creer', 'vider'] as $operation) {
                try {
                    S::{$operation}();
                    $this->fail("{$operation}() aurait dû être refusée.");
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('refusé', $e->getMessage());
                }
            }

            // Même garde-fou quand seule la connexion source sort de la base de test.
            DB::setDefaultConnection($defaut);
            config(['ooredoo_privileges.connexion_source' => 'op_garde']);
            $this->assertStringContainsString('op_garde', (string) S::raisonRefus());
        } finally {
            DB::setDefaultConnection($defaut);
            config(['ooredoo_privileges.connexion_source' => null]);
        }

        $this->assertNull(S::raisonRefus());
    }

    /**
     * Une URL de connexion (DATABASE_URL) l'emporte sur DB_DATABASE : le nom configuré peut finir
     * par « _test » alors que la base ouverte est une autre. Le garde-fou commun aux tests qui
     * créent ou suppriment des tables (intégration et OpParametresBaseTest) juge la base ouverte.
     */
    public function test_le_garde_fou_refuse_une_url_de_connexion_qui_ouvre_une_autre_base(): void
    {
        $defaut = DB::getDefaultConnection();
        $config = config("database.connections.{$defaut}");
        $url = sprintf(
            'mysql://%s:%s@%s:%s/information_schema',
            rawurlencode((string) $config['username']),
            rawurlencode((string) $config['password']),
            $config['host'],
            $config['port']
        );
        config(['database.connections.op_garde_url' => ['url' => $url] + $config]);

        try {
            DB::setDefaultConnection('op_garde_url');
            // Le nom configuré, seul contrôle de l'ancien garde-fou, est bien celui de la base de test...
            $this->assertStringEndsWith('_test', (string) config('database.connections.op_garde_url.database'));
            // ... mais la base réellement ouverte est une autre : refus.
            $this->assertSame('information_schema', DB::connection()->selectOne('SELECT DATABASE() AS base')->base);
            $this->assertStringContainsString('information_schema', (string) S::raisonRefus());
        } finally {
            DB::setDefaultConnection($defaut);
            DB::purge('op_garde_url');
        }

        $this->assertNull(S::raisonRefus());
        // phpunit.xml neutralise DATABASE_URL : la suite ne peut pas s'ouvrir sur la base d'une URL héritée.
        $this->assertSame('', (string) env('DATABASE_URL'));
        $this->assertStringEndsWith('_test', (string) DB::connection()->selectOne('SELECT DATABASE() AS base')->base);
    }

    public function test_la_connexion_source_est_configurable(): void
    {
        $this->assertSame(DB::getDefaultConnection(), $this->source->connexion()->getName());

        // Vide (variable d'environnement non renseignée) = connexion par défaut.
        $vide = new OpSource(null, ['connexion_source' => ''] + config('ooredoo_privileges'));
        $this->assertSame(DB::getDefaultConnection(), $vide->connexion()->getName());

        config(['database.connections.op_source_essai' => config('database.connections.'.DB::getDefaultConnection())]);
        $autre = new OpSource(null, ['connexion_source' => 'op_source_essai'] + config('ooredoo_privileges'));
        $this->assertSame('op_source_essai', $autre->connexion()->getName());
    }

    // ------------------------------------------------------------------

    /**
     * Client 1 et 2 de la boutique 16, client 9 d'une autre boutique ; deux marchands.
     */
    private function jeuRemises(): void
    {
        S::client(1);
        S::client(2);
        S::client(9, 3);
        S::categorie(1, 'Restauration');
        S::categorie(2, 'Bien-être');
        S::marchand(1, 'Baguette & Baguette', 1);
        S::marchand(2, 'Zen', 2);
        S::promotion(10, 1);
        S::promotion(11, 1);
        S::promotion(20, 2);

        S::remise(1, 10, '2026-12-05 12:00:00');
        S::remise(1, 10, '2026-12-05 19:00:00');   // même client, même offre, même jour : une seule remise
        S::remise(1, 10, '2026-12-06 12:00:00');   // autre jour : compte
        S::remise(2, 11, '2026-12-05 12:00:00');   // autre offre du même marchand : compte
        S::remise(2, 20, '2026-12-23 23:59:59');   // dernier instant de la période
        S::remise(2, 20, '2026-12-24 00:00:00');   // hors période
        S::remise(9, 10, '2026-12-05 12:00:00');   // autre boutique : jamais visible
        S::remise(9, 20, '2026-12-05 12:00:00');
    }

    /**
     * @param  list<array<string, mixed>>  $lignes
     * @return array{actifs: int, hors: int}
     */
    private function actifs(array $lignes, string $jour, string $offre): array
    {
        $ligne = $this->ligne($lignes, $jour, $offre);

        return ['actifs' => $ligne['actifs'], 'hors' => $ligne['actifs_hors_essai']];
    }

    /**
     * @param  list<array<string, mixed>>  $lignes
     * @return array{inscrits: int, factures_7j: int}
     */
    private function conv(array $lignes, string $jour, string $offre = 'Toutes'): array
    {
        $ligne = $this->ligne($lignes, $jour, $offre);

        return ['inscrits' => $ligne['inscrits'], 'factures_7j' => $ligne['factures_7j']];
    }

    private function controle(string $code, string $debut, string $fin): int
    {
        return $this->source->controlesMigration($debut, $fin)[$code]['total'];
    }
}
