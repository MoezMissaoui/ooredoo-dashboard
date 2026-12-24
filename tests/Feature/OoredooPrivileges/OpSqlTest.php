<?php

namespace Tests\Feature\OoredooPrivileges;

use App\Services\OoredooPrivileges\OpSql;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

/**
 * Constructeur de requêtes : SQL lisible, valeurs toujours liées, constantes tirées de la configuration.
 * Aucune base n'est nécessaire ici.
 */
class OpSqlTest extends TestCase
{
    private OpSql $sql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sql = new OpSql;
    }

    /**
     * @return array<string, array{0: string, 1: list<mixed>}>
     */
    private function toutes(): array
    {
        $debut = '2026-12-16';
        $fin = '2026-12-22';

        $requetes = [
            'jour' => $this->sql->evenementsParJour($debut, $fin),
            'jour-offre' => $this->sql->evenementsParJour($debut, $fin, true),
            'heure' => $this->sql->nouveauxParHeure($debut, $fin),
            'heure-offre' => $this->sql->nouveauxParHeure($debut, $fin, true),
            'actifs' => $this->sql->actifsParJour($debut, $fin),
            'conversion' => $this->sql->conversion($debut, $fin),
            'conversion-offre' => $this->sql->conversion($debut, $fin, true),
            'matin' => $this->sql->prelevementsMatin($debut, $fin, '10:30'),
            'matin-offre' => $this->sql->prelevementsMatin($debut, $fin, '10:30', 'Daily'),
            'marchands' => $this->sql->marchands($debut, $fin),
            'categories' => $this->sql->categories($debut, $fin),
            'remises' => $this->sql->totalRemises($debut, $fin),
            'activite' => $this->sql->derniereActivite(),
        ];
        foreach ($this->sql->controlesMigration($debut, $fin) as $code => $requete) {
            $requetes["controle-{$code}"] = $requete;
        }

        return $requetes;
    }

    public function test_chaque_requete_a_autant_de_valeurs_liees_que_de_marqueurs(): void
    {
        foreach ($this->toutes() as $nom => [$sql, $liaisons]) {
            $this->assertSame(substr_count($sql, '?'), count($liaisons), $nom);
            $this->assertTrue(array_is_list($liaisons), $nom);
            $this->assertDoesNotMatchRegularExpression('/(?<![:\w]):[a-z_]+/', $sql, "{$nom} : paramètre nommé non remplacé");
        }
    }

    public function test_aucune_valeur_n_est_concatenee_dans_le_sql(): void
    {
        // Dates, boutique, tarifs, productId, date de migration : tout passe par les liaisons.
        foreach ($this->toutes() as $nom => [$sql]) {
            foreach (['2026-12-16', '2026-12-22', '2026-12-23 16:00:00', '32878', '32879', '27026', '31251', '10:30'] as $valeur) {
                $this->assertStringNotContainsString($valeur, $sql, "{$nom} contient {$valeur}");
            }
            $this->assertDoesNotMatchRegularExpression('/\b(120|119|55|16|47|71|73)\b/', $sql, $nom);
        }
    }

    public function test_les_constantes_viennent_de_la_configuration(): void
    {
        $config = config('ooredoo_privileges');
        $config['boutique_id'] = 99;
        $config['migration_le'] = '2027-01-01 00:00:00';
        $config['marge_actifs_jours'] = 50;
        $config['essai_heures'] = [47, 49];
        $config['offres'] = ['Hebdo' => ['tarif_id' => 7, 'product_ids' => ['A1', 'A2'], 'prix_ttc' => 1.0, 'depuis' => null]];
        $sql = new OpSql($config);

        $this->assertSame(['Hebdo'], $sql->offres());

        $vue = $sql->vueEvenements();
        $this->assertStringContainsString("WHEN 'A1' THEN 'Hebdo' WHEN 'A2' THEN 'Hebdo'", $vue);
        $this->assertStringContainsString("CASE tarif_id WHEN 7 THEN 'Hebdo' END", $vue);
        $this->assertStringContainsString("created_at >= '2027-01-01 00:00:00'", $vue);

        $actifs = OpSql::interpoler(...$sql->actifsParJour('2026-12-01', '2026-12-02'));
        $this->assertStringContainsString('INTERVAL 50 DAY', $actifs);
        $this->assertStringContainsString('BETWEEN 47 AND 49', $actifs);
        $this->assertStringContainsString('a.tarif_id IN (7)', $actifs);
        $this->assertStringContainsString('SUM(x.tarif_id = 7) AS hebdo_actifs', $actifs);
        $this->assertStringContainsString('SUM(x.tarif_id = 7 AND x.essai = 0) AS hebdo_hors_essai', $actifs);

        $this->assertStringContainsString('c.client_store = 99', OpSql::interpoler(...$sql->marchands('2026-12-01', '2026-12-02')));

        $controles = $sql->controlesMigration('2026-12-01', '2026-12-02');
        $this->assertStringContainsString('INTERVAL 47 HOUR', OpSql::interpoler(...$controles['C']));
        // Contrôle F : à partir du lendemain de la migration.
        $this->assertStringContainsString("created_at >= '2027-01-02'", OpSql::interpoler(...$controles['F']));
    }

    public function test_la_vue_reprend_le_texte_du_cahier_des_charges(): void
    {
        $vue = $this->sql->vueEvenements();

        $attendu = <<<'SQL'
CREATE OR REPLACE VIEW op_evenements AS
SELECT
  created_at       AS moment,
  DATE(created_at) AS jour,
  HOUR(created_at) AS heure,
  client_id,
  CASE
    WHEN status IN ('TIMWE_REQUEST_SUBSCRIPTION','PLAYHOLDING_REQUEST_SUBSCRIPTION') THEN 'nouveau'
    WHEN status IN ('TIMWE_RENEWED_NOTIF','PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED') THEN 'facturation'
    WHEN status = 'PLAYHOLDING_NOTIF_CHARGE_FAILED' THEN 'echec'
    ELSE 'desabonnement'
  END AS type,
  CASE
    WHEN status IN ('TIMWE_RENEWED_NOTIF','TIMWE_OPTOUT_NOTIF') THEN
      CASE JSON_VALUE(result,'$.productId')
        WHEN '32878' THEN 'Daily' WHEN '32879' THEN 'Weekly'
        WHEN '27026' THEN 'Monthly' WHEN '31251' THEN 'Monthly' END
    ELSE
      CASE tarif_id WHEN 120 THEN 'Daily' WHEN 119 THEN 'Weekly' WHEN 55 THEN 'Monthly' END
  END AS offre,
  CASE
    WHEN status = 'TIMWE_RENEWED_NOTIF' THEN JSON_VALUE(result,'$.totalCharged') / 1000
    WHEN status IN ('PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED') THEN JSON_VALUE(result,'$.Amount') + 0
    ELSE 0
  END AS montant
FROM transactions_history
WHERE (status = 'TIMWE_REQUEST_SUBSCRIPTION'   AND result LIKE '%OPTIN_ACTIVE%')
   OR (status = 'TIMWE_RENEWED_NOTIF'          AND result LIKE '%"DELIVERED"%')
   OR (status = 'TIMWE_REQUEST_UNSUBSCRIPTION' AND result LIKE '%OPTOUT_%')
   OR (status = 'TIMWE_OPTOUT_NOTIF'           AND client_id IS NOT NULL)
   OR (status = 'PLAYHOLDING_REQUEST_SUBSCRIPTION' AND result LIKE '%HE_DIRECTSUB_SUCCESS%'
       AND created_at >= '2026-12-23 16:00:00')
   OR (status IN ('PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED',
                  'PLAYHOLDING_NOTIF_CHARGE_FAILED','PLAYHOLDING_NOTIF_OPTOUT')
       AND created_at >= '2026-12-23 16:00:00')
SQL;

        // Même texte que le §6.1, aux blancs près.
        $normaliser = static fn (string $s): string => trim(preg_replace('/\s+/', ' ', $s));
        $this->assertSame($normaliser($attendu), $normaliser($vue));
    }

    public function test_la_periode_est_filtree_a_l_interieur_de_la_sous_requete_sur_created_at(): void
    {
        foreach (['jour', 'jour-offre', 'heure', 'conversion', 'matin'] as $nom) {
            [$sql] = $this->toutes()[$nom];
            $this->assertStringContainsString("FROM transactions_history\nWHERE created_at >= ? AND created_at < ? + INTERVAL 1 DAY\n  AND (", $sql, $nom);
            $this->assertStringNotContainsString('op_evenements', $sql, "{$nom} ne doit pas dépendre de la vue");
        }
    }

    public function test_le_sql_final_est_pret_a_coller_dans_une_console(): void
    {
        $final = OpSql::interpoler(...$this->sql->evenementsParJour('2026-12-23', '2026-12-23'));

        $this->assertStringNotContainsString('?', $final);
        $this->assertStringContainsString("WHERE created_at >= '2026-12-23' AND created_at < '2026-12-23' + INTERVAL 1 DAY", $final);
        $this->assertStringContainsString("CASE tarif_id WHEN 120 THEN 'Daily' WHEN 119 THEN 'Weekly' WHEN 55 THEN 'Monthly' END", $final);
        $this->assertStringContainsString('COUNT(DISTINCT IF(type=\'nouveau\', client_id, NULL))     AS nouveaux', $final);
    }

    public function test_les_litteraux_sont_echappes(): void
    {
        $this->assertSame('NULL', OpSql::litteral(null));
        $this->assertSame('42', OpSql::litteral(42));
        $this->assertSame('0.3', OpSql::litteral(0.3));
        $this->assertSame('1', OpSql::litteral(true));
        $this->assertSame("'2026-12-23'", OpSql::litteral('2026-12-23'));
        $this->assertSame("'l''offre \\\\ x'", OpSql::litteral("l'offre \\ x"));
        $this->assertSame("a = 'x' AND b = 2", OpSql::interpoler('a = ? AND b = ?', ['x', 2]));

        $this->expectException(LogicException::class);
        OpSql::interpoler('a = ? AND b = ?', ['x']);
    }

    /**
     * @dataProvider entreesInvalides
     */
    public function test_les_entrees_invalides_sont_refusees(callable $appel): void
    {
        $this->expectException(InvalidArgumentException::class);

        $appel(new OpSql);
    }

    /**
     * @return array<string, array{0: callable}>
     */
    public static function entreesInvalides(): array
    {
        return [
            'date mal formée' => [static fn (OpSql $s) => $s->evenementsParJour('23/12/2026', '2026-12-23')],
            'date impossible' => [static fn (OpSql $s) => $s->actifsParJour('2026-02-30', '2026-03-01')],
            'tentative d\'injection' => [static fn (OpSql $s) => $s->evenementsParJour("2026-12-23' OR 1=1 -- ", '2026-12-23')],
            'début après la fin' => [static fn (OpSql $s) => $s->conversion('2026-12-23', '2026-12-22')],
            'heure invalide' => [static fn (OpSql $s) => $s->prelevementsMatin('2026-12-23', '2026-12-24', '25:00')],
            'offre inconnue' => [static fn (OpSql $s) => $s->prelevementsMatin('2026-12-23', '2026-12-24', '10:30', "Daily' OR '1'='1")],
            'limite nulle' => [static fn (OpSql $s) => $s->marchands('2026-12-01', '2026-12-23', 0)],
        ];
    }

    public function test_formats_d_heure_et_de_colonne(): void
    {
        $this->assertSame('10:30:00', OpSql::heure('10:30'));
        $this->assertSame('09:05:07', OpSql::heure('09:05:07'));
        $this->assertSame('daily', OpSql::colonneOffre('Daily'));
        $this->assertSame(['Daily', 'Weekly', 'Monthly'], $this->sql->offres());
        $this->assertSame(['A', 'B', 'C', 'D', 'E', 'F'], array_keys(OpSql::CONTROLES));
    }

    public function test_commande_op_sql_affiche_le_sql_final(): void
    {
        $this->artisan('op:sql', ['requete' => 'jour', '--debut' => '2026-12-23', '--fin' => '2026-12-23'])
            ->expectsOutputToContain("WHERE created_at >= '2026-12-23' AND created_at < '2026-12-23' + INTERVAL 1 DAY")
            ->assertExitCode(0);

        $this->artisan('op:sql', ['requete' => 'matin', '--fin' => '2026-12-24', '--heure' => '10:30'])
            ->expectsOutputToContain("WHERE TIME(moment) < '10:30:00'")
            ->assertExitCode(0);

        $this->artisan('op:sql', ['requete' => 'controles', '--debut' => '2026-12-23'])
            ->expectsOutputToContain('-- F. Opérations encore traitées par TIMWE après la migration, du 2026-12-23 au 2026-12-23')
            ->assertExitCode(0);

        foreach (['jour-offre', 'heure', 'heure-offre', 'actifs', 'conversion', 'conversion-offre', 'marchands', 'categories', 'remises', 'vue'] as $requete) {
            $this->artisan('op:sql', ['requete' => $requete, '--debut' => '2026-12-22', '--fin' => '2026-12-23'])->assertExitCode(0);
        }
    }

    public function test_commande_op_sql_refuse_une_requete_ou_une_date_inconnue(): void
    {
        $this->artisan('op:sql', ['requete' => 'inconnue'])->assertExitCode(1);
        $this->artisan('op:sql', ['requete' => 'jour', '--debut' => '23-12-2026'])->assertExitCode(1);
        $this->artisan('op:sql')->assertExitCode(0);
    }
}
