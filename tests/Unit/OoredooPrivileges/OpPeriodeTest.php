<?php

namespace Tests\Unit\OoredooPrivileges;

use App\Services\OoredooPrivileges\OpPeriode;
use App\Services\OoredooPrivileges\OpPeriodeInvalideException;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Périodes, période précédente, raccourcis et bornes (cahier des charges §3).
 * Tests purs : ni base de données, ni application Laravel.
 */
class OpPeriodeTest extends TestCase
{
    /** Horloge de référence : relevé de la section 8, heure de Tunis. */
    private const MAINTENANT = '2026-12-24 13:17:00';

    private const HISTORIQUE = '2026-01-01';

    // ----- Période précédente -----

    public function test_exemple_du_cahier_des_charges_16_au_22_se_compare_au_9_au_15(): void
    {
        $periode = OpPeriode::fromDates('2026-12-16', '2026-12-22');
        $precedente = $periode->precedente();

        $this->assertSame(7, $periode->duree());
        $this->assertSame('2026-12-09', $precedente->debut());
        $this->assertSame('2026-12-15', $precedente->fin());
        $this->assertSame(7, $precedente->duree());
    }

    public function test_un_seul_jour_se_compare_a_la_veille(): void
    {
        $periode = OpPeriode::fromDates('2026-12-23', '2026-12-23');

        $this->assertSame(1, $periode->duree());
        $this->assertSame(['2026-12-23'], $periode->jours());
        $this->assertSame('2026-12-22', $periode->precedente()->debut());
        $this->assertSame('2026-12-22', $periode->precedente()->fin());
    }

    public function test_periode_precedente_a_cheval_sur_un_changement_de_mois(): void
    {
        $precedente = OpPeriode::fromDates('2026-12-01', '2026-12-10')->precedente();

        $this->assertSame('2026-11-21', $precedente->debut());
        $this->assertSame('2026-11-30', $precedente->fin());
    }

    public function test_periode_precedente_d_un_mois_entier_garde_la_meme_duree(): void
    {
        // Mars a 31 jours : la période précédente compte 31 jours, pas « février ».
        $mars = OpPeriode::fromDates('2026-03-01', '2026-03-31');

        $this->assertSame(31, $mars->duree());
        $this->assertSame('2026-01-29', $mars->precedente()->debut());
        $this->assertSame('2026-02-28', $mars->precedente()->fin());
        $this->assertSame(31, $mars->precedente()->duree());
    }

    public function test_periode_precedente_a_cheval_sur_un_changement_d_annee(): void
    {
        $precedente = OpPeriode::fromDates('2026-01-01', '2026-01-07')->precedente();

        $this->assertSame('2025-12-25', $precedente->debut());
        $this->assertSame('2025-12-31', $precedente->fin());
    }

    public function test_jours_liste_tous_les_jours_bornes_incluses(): void
    {
        $jours = OpPeriode::fromDates('2026-11-28', '2026-12-02')->jours();

        $this->assertSame(['2026-11-28', '2026-11-29', '2026-11-30', '2026-12-01', '2026-12-02'], $jours);
    }

    public function test_la_duree_ignore_le_changement_d_heure(): void
    {
        // Fin mars : changement d'heure en Europe ; la durée reste un nombre de jours calendaires.
        $periode = OpPeriode::fromDates('2026-03-27', '2026-03-30');

        $this->assertSame(4, $periode->duree());
        $this->assertCount(4, $periode->jours());
        $this->assertSame('2026-03-31', $periode->finExclue());
    }

    // ----- Raccourcis, horloge fixe -----

    public function test_hier_et_aujourd_hui_sont_calcules_a_tunis(): void
    {
        $this->assertSame('2026-12-24', OpPeriode::aujourdhui(self::MAINTENANT));
        $this->assertSame('2026-12-23', OpPeriode::hier(self::MAINTENANT));
    }

    public function test_l_horloge_utc_est_convertie_en_heure_de_tunis(): void
    {
        // 23:30 UTC le 23 = 00:30 le 24 à Tunis (UTC+1) : hier est le 23, pas le 22.
        $utc = CarbonImmutable::parse('2026-12-23 23:30:00', 'UTC');

        $this->assertSame('2026-12-24', OpPeriode::aujourdhui($utc));
        $this->assertSame('2026-12-23', OpPeriode::hier($utc));

        // 22:30 UTC le 23 = 23:30 le 23 à Tunis : la journée du 23 n'est pas terminée.
        $this->assertSame('2026-12-22', OpPeriode::hier(Carbon::parse('2026-12-23 22:30:00', 'UTC')));
    }

    public function test_raccourci_hier(): void
    {
        $periode = OpPeriode::fromRaccourci('hier', self::MAINTENANT, self::HISTORIQUE);

        $this->assertSame('2026-12-23', $periode->debut());
        $this->assertSame('2026-12-23', $periode->fin());
    }

    public function test_raccourci_7_jours_donne_les_7_derniers_jours_complets(): void
    {
        $periode = OpPeriode::fromRaccourci('7j', self::MAINTENANT, self::HISTORIQUE);

        $this->assertSame('2026-12-17', $periode->debut());
        $this->assertSame('2026-12-23', $periode->fin());
        $this->assertSame(7, $periode->duree());
    }

    public function test_la_periode_par_defaut_est_7_jours(): void
    {
        $this->assertTrue(
            OpPeriode::parDefaut(self::MAINTENANT)->egale(OpPeriode::fromDates('2026-12-17', '2026-12-23'))
        );
        $this->assertTrue(
            OpPeriode::resoudre(null, null, null, self::MAINTENANT, self::HISTORIQUE)
                ->egale(OpPeriode::fromDates('2026-12-17', '2026-12-23'))
        );
    }

    public function test_raccourci_30_jours(): void
    {
        $periode = OpPeriode::fromRaccourci('30j', self::MAINTENANT, self::HISTORIQUE);

        $this->assertSame('2026-11-24', $periode->debut());
        $this->assertSame('2026-12-23', $periode->fin());
        $this->assertSame(30, $periode->duree());
    }

    public function test_raccourci_mois_en_cours(): void
    {
        $periode = OpPeriode::fromRaccourci('mois', self::MAINTENANT, self::HISTORIQUE);

        $this->assertSame('2026-12-01', $periode->debut());
        $this->assertSame('2026-12-23', $periode->fin());
    }

    public function test_raccourci_mois_le_premier_du_mois_donne_le_mois_ecoule(): void
    {
        // Le 1er, aucun jour du mois en cours n'est complet.
        $periode = OpPeriode::fromRaccourci('mois', '2026-12-01 09:00:00', self::HISTORIQUE);

        $this->assertSame('2026-11-01', $periode->debut());
        $this->assertSame('2026-11-30', $periode->fin());
    }

    public function test_raccourci_depuis_octobre_et_sa_periode_precedente(): void
    {
        $periode = OpPeriode::fromRaccourci('depuis_octobre', self::MAINTENANT, self::HISTORIQUE);

        $this->assertSame('2026-10-01', $periode->debut());
        $this->assertSame('2026-12-23', $periode->fin());
        $this->assertSame(84, $periode->duree()); // 31 + 30 + 23

        // Critère d'acceptation 5 : la période précédente existe et reste dans l'historique.
        $precedente = $periode->precedente();
        $this->assertSame('2026-07-09', $precedente->debut());
        $this->assertSame('2026-09-30', $precedente->fin());
        $this->assertSame(84, $precedente->duree());
        $this->assertGreaterThanOrEqual(self::HISTORIQUE, $precedente->debut());
    }

    public function test_un_raccourci_ne_remonte_pas_avant_le_debut_de_l_historique(): void
    {
        $periode = OpPeriode::fromRaccourci('30j', '2026-01-10 08:00:00', self::HISTORIQUE);

        $this->assertSame('2026-01-01', $periode->debut());
        $this->assertSame('2026-01-09', $periode->fin());
    }

    public function test_raccourci_inconnu(): void
    {
        try {
            OpPeriode::fromRaccourci('trimestre', self::MAINTENANT, self::HISTORIQUE);
            $this->fail('Exception attendue.');
        } catch (OpPeriodeInvalideException $e) {
            $this->assertSame('raccourci', $e->champ());
            $this->assertStringContainsString('Raccourci de période inconnu', $e->getMessage());
        }
    }

    public function test_bornes_du_selecteur(): void
    {
        $this->assertSame(
            ['min' => '2026-01-01', 'max' => '2026-12-23'],
            OpPeriode::bornes(self::MAINTENANT, self::HISTORIQUE)
        );
    }

    // ----- Validation -----

    public function test_debut_apres_fin_est_refuse(): void
    {
        try {
            OpPeriode::fromDates('2026-12-22', '2026-12-16');
            $this->fail('Exception attendue.');
        } catch (OpPeriodeInvalideException $e) {
            $this->assertSame('debut', $e->champ());
            $this->assertSame('La date de début doit être antérieure ou égale à la date de fin.', $e->getMessage());
        }
    }

    /**
     * @dataProvider datesMalFormees
     */
    public function test_date_mal_formee_est_refusee(string $debut, string $fin, string $champ): void
    {
        try {
            OpPeriode::fromDates($debut, $fin);
            $this->fail('Exception attendue.');
        } catch (OpPeriodeInvalideException $e) {
            $this->assertSame($champ, $e->champ());
            $this->assertStringContainsString('AAAA-MM-JJ', $e->getMessage());
        }
    }

    public static function datesMalFormees(): array
    {
        return [
            'format français' => ['16/12/2026', '2026-12-22', 'debut'],
            'jour inexistant' => ['2026-02-30', '2026-03-02', 'debut'],
            'texte' => ['2026-12-16', 'demain', 'fin'],
            'date et heure' => ['2026-12-16', '2026-12-22 10:00:00', 'fin'],
            'vide' => ['', '2026-12-22', 'debut'],
        ];
    }

    public function test_la_fin_ne_peut_pas_depasser_hier(): void
    {
        // Le 23 (hier) est accepté.
        $this->assertSame(
            '2026-12-23',
            OpPeriode::fromDates('2026-12-20', '2026-12-23')->valider(self::MAINTENANT, self::HISTORIQUE)->fin()
        );

        // Le 24 (journée en cours, incomplète) est refusé.
        try {
            OpPeriode::fromDates('2026-12-20', '2026-12-24')->valider(self::MAINTENANT, self::HISTORIQUE);
            $this->fail('Exception attendue.');
        } catch (OpPeriodeInvalideException $e) {
            $this->assertSame('fin', $e->champ());
            $this->assertStringContainsString('ne peut pas dépasser hier (23/12/2026)', $e->getMessage());
        }
    }

    public function test_le_debut_ne_peut_pas_preceder_l_historique(): void
    {
        $this->assertSame(
            '2026-01-01',
            OpPeriode::fromDates('2026-01-01', '2026-01-31')->valider(self::MAINTENANT, self::HISTORIQUE)->debut()
        );

        try {
            OpPeriode::fromDates('2025-12-31', '2026-01-31')->valider(self::MAINTENANT, self::HISTORIQUE);
            $this->fail('Exception attendue.');
        } catch (OpPeriodeInvalideException $e) {
            $this->assertSame('debut', $e->champ());
            $this->assertStringContainsString('01/01/2026', $e->getMessage());
        }
    }

    public function test_resoudre_privilegie_les_dates_libres_puis_le_raccourci(): void
    {
        $libre = OpPeriode::resoudre('2026-12-16', '2026-12-22', '30j', self::MAINTENANT, self::HISTORIQUE);
        $this->assertSame(['2026-12-16', '2026-12-22'], [$libre->debut(), $libre->fin()]);

        $raccourci = OpPeriode::resoudre('', '  ', 'hier', self::MAINTENANT, self::HISTORIQUE);
        $this->assertSame(['2026-12-23', '2026-12-23'], [$raccourci->debut(), $raccourci->fin()]);
    }

    public function test_resoudre_refuse_une_seule_date_et_valide_les_bornes(): void
    {
        try {
            OpPeriode::resoudre('2026-12-16', null, null, self::MAINTENANT, self::HISTORIQUE);
            $this->fail('Exception attendue.');
        } catch (OpPeriodeInvalideException $e) {
            $this->assertSame('fin', $e->champ());
        }

        $this->expectException(OpPeriodeInvalideException::class);
        OpPeriode::resoudre('2026-12-20', '2026-12-24', null, self::MAINTENANT, self::HISTORIQUE);
    }

    // ----- Semaines (bloc 4) -----

    public function test_semaine_du_lundi_au_dimanche_et_semaine_precedente(): void
    {
        // Le 23 décembre 2026 est un mercredi.
        $semaines = OpPeriode::semaines('2026-12-23');

        $this->assertSame('2026-12-21', $semaines['courante']->debut());
        $this->assertSame('2026-12-27', $semaines['courante']->fin());
        $this->assertSame('2026-12-14', $semaines['precedente']->debut());
        $this->assertSame('2026-12-20', $semaines['precedente']->fin());
        $this->assertSame('lundi', OpPeriode::jourSemaine($semaines['courante']->debut()));
        $this->assertSame('dimanche', OpPeriode::jourSemaine($semaines['courante']->fin()));
    }

    public function test_semaine_d_un_lundi_et_d_un_dimanche(): void
    {
        $this->assertSame('2026-12-21', OpPeriode::semaine('2026-12-21')->debut());
        $this->assertSame('2026-12-14', OpPeriode::semaine('2026-12-20')->debut());
        $this->assertSame('2026-12-20', OpPeriode::semaine('2026-12-20')->fin());
    }

    // ----- Libellés -----

    public function test_libelles_en_francais(): void
    {
        $this->assertSame('du 16 au 22 décembre 2026', OpPeriode::fromDates('2026-12-16', '2026-12-22')->libelle());
        $this->assertSame('le 23 décembre 2026', OpPeriode::fromDates('2026-12-23', '2026-12-23')->libelle());
        $this->assertSame('du 28 novembre au 4 décembre 2026', OpPeriode::fromDates('2026-11-28', '2026-12-04')->libelle());
        $this->assertSame('du 1er octobre au 23 décembre 2026', OpPeriode::fromDates('2026-10-01', '2026-12-23')->libelle());
        $this->assertSame('du 28 décembre 2025 au 3 janvier 2026', OpPeriode::fromDates('2025-12-28', '2026-01-03')->libelle());
        $this->assertSame('le 1er août 2026', OpPeriode::fromDates('2026-08-01', '2026-08-01')->libelle());
    }

    public function test_serialisation(): void
    {
        $attendu = ['debut' => '2026-12-16', 'fin' => '2026-12-22', 'duree' => 7, 'libelle' => 'du 16 au 22 décembre 2026'];
        $periode = OpPeriode::fromDates('2026-12-16', '2026-12-22');

        $this->assertSame($attendu, $periode->toArray());
        $this->assertSame(json_encode($attendu), json_encode($periode));
        $this->assertTrue($periode->contient('2026-12-16'));
        $this->assertTrue($periode->contient('2026-12-22'));
        $this->assertFalse($periode->contient('2026-12-23'));
    }
}
