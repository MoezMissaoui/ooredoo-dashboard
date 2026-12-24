<?php

namespace Tests\Unit\OoredooPrivileges;

use App\Services\OoredooPrivileges\OpRevenus;
use App\Services\OoredooPrivileges\OpVue;
use PHPUnit\Framework\TestCase;

/**
 * Masquage des revenus (§9) et liste des blocs de la vue : règles pures, sans base.
 */
class OpRevenusTest extends TestCase
{
    public function test_les_cles_de_revenu_sont_reconnues_par_leur_nom(): void
    {
        foreach (['revenu_tnd', 'revenus_par_offre', 'montant_tnd', 'montant', 'Revenu_TND', 'revenus'] as $cle) {
            $this->assertTrue(OpRevenus::estCleRevenu($cle), $cle);
        }
        foreach (['mention_revenus', 'reussis', 'facturations', 'taux_facturation', 'revenir', 'montantes', 'nouveaux'] as $cle) {
            $this->assertFalse(OpRevenus::estCleRevenu($cle), $cle);
        }
    }

    public function test_tous_les_montants_deviennent_null_et_la_structure_reste(): void
    {
        $reponse = [
            'periode' => ['debut' => '2026-12-23', 'duree' => 1],
            'autres' => [
                ['cle' => 'en_essai', 'valeur' => 4620, 'precedent' => 2546, 'variation' => 81.5],
                ['cle' => 'revenu_tnd', 'libelle' => 'Revenu', 'unite' => 'tnd', 'valeur' => 383.8, 'precedent' => 477.3,
                    'variation' => -19.6, 'mention' => OpRevenus::MENTION],
            ],
            'detail' => [
                'jours' => [['jour' => '2026-12-23', 'facturations' => 1079, 'revenu_tnd' => 383.8]],
                'total' => ['facturations' => 1079, 'revenu_tnd' => '383.800'],
            ],
            'series' => [
                'jours' => ['2026-12-22', '2026-12-23'],
                'revenus_par_offre' => [
                    ['offre' => 'Daily', 'valeurs' => [411.3, 316.8]],
                    ['offre' => 'Monthly', 'valeurs' => [null, 66]],
                ],
            ],
            'lignes' => [['role' => 'veille', 'reussis' => 3, 'montant_tnd' => 3.6]],
            'variation' => ['reussis' => -33.3, 'montant_tnd' => -8.3],
        ];

        $masquee = OpRevenus::masquer($reponse);

        $this->assertSame([
            'periode' => ['debut' => '2026-12-23', 'duree' => 1],
            'autres' => [
                ['cle' => 'en_essai', 'valeur' => 4620, 'precedent' => 2546, 'variation' => 81.5],
                ['masque' => true, 'cle' => 'revenu_tnd', 'libelle' => 'Revenu', 'unite' => 'tnd', 'valeur' => null,
                    'precedent' => null, 'variation' => null, 'mention' => OpRevenus::MENTION],
            ],
            'detail' => [
                'jours' => [['jour' => '2026-12-23', 'facturations' => 1079, 'revenu_tnd' => null]],
                'total' => ['facturations' => 1079, 'revenu_tnd' => null],
            ],
            'series' => [
                'jours' => ['2026-12-22', '2026-12-23'],
                'revenus_par_offre' => [
                    ['offre' => 'Daily', 'valeurs' => [null, null]],
                    ['offre' => 'Monthly', 'valeurs' => [null, null]],
                ],
            ],
            'lignes' => [['role' => 'veille', 'reussis' => 3, 'montant_tnd' => null]],
            'variation' => ['reussis' => -33.3, 'montant_tnd' => null],
        ], $masquee);

        // Aucun des montants d'origine ne subsiste dans le JSON.
        $json = (string) json_encode($masquee);
        foreach (['383.8', '477.3', '316.8', '411.3', '3.6', '-19.6', '66'] as $montant) {
            $this->assertStringNotContainsString($montant, $json);
        }
        $this->assertSame($masquee, OpRevenus::masquer($masquee));
        $this->assertSame([], OpRevenus::masquer([]));
    }

    public function test_les_quinze_blocs_sont_decrits_dans_l_ordre_du_cahier_des_charges(): void
    {
        $blocs = OpVue::blocs();

        $this->assertCount(15, $blocs);
        $this->assertSame(range(1, 15), array_column($blocs, 'numero'));
        $this->assertSame(OpVue::identifiants(), array_column($blocs, 'id'));
        $this->assertSame(array_unique(OpVue::identifiants()), OpVue::identifiants());
        foreach ($blocs as $bloc) {
            $this->assertNotSame('', $bloc['titre']);
            $this->assertContains($bloc['api'], ['synthese', 'semaines', 'heures', 'conversion', 'prelevements_matin', 'usage', 'migration']);
        }

        // Le filtre d'offre s'applique partout sauf à l'usage et aux contrôles de la migration.
        $sansFiltre = array_column(array_filter($blocs, static fn (array $b): bool => ! $b['filtre_offre']), 'id');
        $this->assertSame(['marchands', 'categories', 'migration'], array_values($sansFiltre));
        // Blocs qui affichent un montant.
        $this->assertSame(
            ['autres_chiffres', 'detail_jours', 'revenus_offres', 'prelevements_matin'],
            array_values(array_column(array_filter($blocs, static fn (array $b): bool => $b['revenus']), 'id'))
        );
        $this->assertSame(OpVue::identifiants(), OpVue::parDefaut()['blocs']);
    }
}
