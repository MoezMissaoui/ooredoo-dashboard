<?php

namespace Tests\Unit\OoredooPrivileges;

use App\Services\OoredooPrivileges\OpIndicateurs;
use App\Services\OoredooPrivileges\OpPeriode;
use PHPUnit\Framework\TestCase;

/**
 * Indicateurs, variations, statuts et tableau jour par jour, vérifiés avec les valeurs
 * de contrôle de la section 8. Tests purs : ni base de données, ni application Laravel.
 */
class OpIndicateursTest extends TestCase
{
    /** @var array{lignes: list<array<string,mixed>>, attendus: array<string,mixed>} */
    private array $section8;

    private OpIndicateurs $calcul;

    protected function setUp(): void
    {
        parent::setUp();
        $this->section8 = require __DIR__.'/../../Fixtures/op_section8.php';
        $this->calcul = new OpIndicateurs;
    }

    // ----- Section 8 : taux du jour -----

    public function test_les_taux_de_facturation_de_la_section_8_sont_retrouves(): void
    {
        $lignes = $this->lignes('Toutes', '2026-12-14', '2026-12-23');
        $this->assertCount(10, $lignes);

        foreach ($lignes as $ligne) {
            $jour = $ligne['jour'];
            $this->assertSame(
                $this->section8['attendus']['taux'][$jour],
                OpIndicateurs::taux($ligne['facturations'], $ligne['actifs']),
                'Taux de facturation du '.$jour
            );
            $this->assertSame(
                $this->section8['attendus']['taux_hors_essais'][$jour],
                OpIndicateurs::taux($ligne['facturations'], $ligne['actifs_hors_essai']),
                'Taux hors essais du '.$jour
            );
        }
    }

    public function test_le_tableau_jour_par_jour_reprend_la_section_8(): void
    {
        $resultat = $this->calculer('2026-12-14', '2026-12-23');

        $this->assertCount(10, $resultat['jours']);
        $this->assertSame(
            array_values($this->section8['attendus']['taux']),
            array_column($resultat['jours'], 'taux')
        );
        $this->assertSame(
            array_values($this->section8['attendus']['taux_hors_essais']),
            array_column($resultat['jours'], 'taux_hors_essais')
        );

        $dernier = $resultat['jours'][9];
        $this->assertSame([
            'jour' => '2026-12-23',
            'disponible' => true,
            'nouveaux' => 2657,
            'desabonnes' => 181,
            'actifs' => 6481,
            'actifs_hors_essai' => 1861,
            'facturations' => 1079,
            'taux' => 16.6,
            'taux_hors_essais' => 58.0,
            'revenu_tnd' => 383.8,
        ], $dernier);
    }

    public function test_les_abonnes_en_essai_du_piege_a_eviter(): void
    {
        $resultat = $this->calculer('2026-12-23', '2026-12-23');
        $enEssai = $this->parCle($resultat['autres'], 'en_essai');

        $this->assertSame(4620, $enEssai['valeur']);
        $this->assertSame(2546, $enEssai['precedent']);
    }

    // ----- Critère d'acceptation 4 -----

    public function test_le_23_compare_au_22_donne_exactement_2_alertes_facturations_et_taux(): void
    {
        $resultat = $this->calculer('2026-12-23', '2026-12-23');

        $this->assertSame(
            $this->section8['attendus']['alertes_23_vs_22'],
            array_column($resultat['alertes'], 'indicateur')
        );
        $this->assertSame(['alerte', 'alerte'], array_column($resultat['alertes'], 'niveau'));

        $statuts = array_column($resultat['indicateurs'], 'statut', 'cle');
        $this->assertSame([
            'facturations' => 'alerte',
            'taux_facturation' => 'alerte',
            'actifs' => 'normal',
            'nouveaux' => 'normal',
            'desabonnes' => 'normal',
        ], $statuts);

        $facturations = $resultat['alertes'][0];
        $this->assertSame('Facturations réussies', $facturations['libelle']);
        $this->assertSame(1079, $facturations['valeur']);
        $this->assertSame(1417, $facturations['precedent']);
        $this->assertSame(-23.9, $facturations['variation']);
        $this->assertSame('pct', $facturations['unite_variation']);
        $this->assertSame('Alerte', $facturations['niveau_libelle']);

        $taux = $resultat['alertes'][1];
        $this->assertSame(16.6, $taux['valeur']);
        $this->assertSame(29.2, $taux['precedent']);
        $this->assertSame(-12.6, $taux['variation']);
        $this->assertSame('points', $taux['unite_variation']);
    }

    public function test_le_taux_en_alerte_porte_le_taux_hors_essais(): void
    {
        $resultat = $this->calculer('2026-12-23', '2026-12-23');
        $attendu = [
            'libelle' => 'Taux hors essais gratuits',
            'valeur' => 58.0,
            'precedent' => 61.5,
            'variation' => -3.5,
            'unite_variation' => 'points',
        ];

        $this->assertSame($attendu, $this->parCle($resultat['indicateurs'], 'taux_facturation')['taux_hors_essais']);
        $this->assertSame($attendu, $resultat['alertes'][1]['taux_hors_essais']);
        $this->assertArrayNotHasKey('taux_hors_essais', $resultat['alertes'][0]);
        $this->assertArrayNotHasKey('taux_hors_essais', $this->parCle($resultat['indicateurs'], 'facturations'));
    }

    public function test_les_5_indicateurs_sont_dans_l_ordre_du_cahier_des_charges(): void
    {
        $resultat = $this->calculer('2026-12-23', '2026-12-23');

        $this->assertSame(
            ['facturations', 'taux_facturation', 'actifs', 'nouveaux', 'desabonnes'],
            array_column($resultat['indicateurs'], 'cle')
        );
        $this->assertSame(
            ['Facturations réussies', 'Taux de facturation', 'Abonnés actifs en fin de journée', 'Nouveaux abonnés', 'Désabonnés'],
            array_column($resultat['indicateurs'], 'libelle')
        );
        $this->assertSame([
            'Toute baisse par rapport à la période précédente',
            'Toute baisse par rapport à la période précédente',
            'Toute baisse par rapport à la période précédente',
            'Baisse de plus de 20 %',
            'Hausse de plus de 30 %',
        ], array_column($resultat['indicateurs'], 'regle'));

        $actifs = $this->parCle($resultat['indicateurs'], 'actifs');
        $this->assertSame(6481, $actifs['valeur']);
        $this->assertSame(4849, $actifs['precedent']);
        $this->assertSame(33.7, $actifs['variation']);
        $this->assertSame('Normal', $actifs['statut_libelle']);

        $nouveaux = $this->parCle($resultat['indicateurs'], 'nouveaux');
        $this->assertSame([2657, 1586, 67.5], [$nouveaux['valeur'], $nouveaux['precedent'], $nouveaux['variation']]);

        $desabonnes = $this->parCle($resultat['indicateurs'], 'desabonnes');
        $this->assertSame([181, 268, -32.5], [$desabonnes['valeur'], $desabonnes['precedent'], $desabonnes['variation']]);
    }

    public function test_les_autres_chiffres_du_23_decembre(): void
    {
        $resultat = $this->calculer('2026-12-23', '2026-12-23');

        $this->assertSame(
            ['taux_hors_essais', 'actifs_hors_essai', 'en_essai', 'revenu_tnd'],
            array_column($resultat['autres'], 'cle')
        );

        $horsEssai = $this->parCle($resultat['autres'], 'actifs_hors_essai');
        $this->assertSame([1861, 2303, -19.2, 'pct'], [
            $horsEssai['valeur'], $horsEssai['precedent'], $horsEssai['variation'], $horsEssai['unite_variation'],
        ]);

        $revenu = $this->parCle($resultat['autres'], 'revenu_tnd');
        $this->assertSame([383.8, 495.3, -22.5, 'tnd'], [
            $revenu['valeur'], $revenu['precedent'], $revenu['variation'], $revenu['unite'],
        ]);

        $taux = $this->parCle($resultat['autres'], 'taux_hors_essais');
        $this->assertSame([58.0, 61.5, -3.5, 'points'], [
            $taux['valeur'], $taux['precedent'], $taux['variation'], $taux['unite_variation'],
        ]);
    }

    // ----- Formules sur une période -----

    public function test_le_taux_d_une_periode_est_somme_sur_somme_et_non_la_moyenne_des_taux(): void
    {
        // 17 au 23 décembre : 8 523 facturations ÷ 29 725 actifs cumulés.
        $resultat = $this->calculer('2026-12-17', '2026-12-23');
        $taux = $this->parCle($resultat['indicateurs'], 'taux_facturation');

        $this->assertSame(28.7, $taux['valeur']);
        $this->assertSame(round(8523 * 100 / 29725, 1), $taux['valeur']);
        // La moyenne des 7 taux du jour donnerait 29,9 % : ce n'est pas la formule du cahier des charges.
        $this->assertNotSame(29.9, $taux['valeur']);

        // Hors essais : 8 523 ÷ 14 208.
        $this->assertSame(60.0, $taux['taux_hors_essais']['valeur']);
        $this->assertSame(28.7, $resultat['total']['taux']);
        $this->assertSame(60.0, $resultat['total']['taux_hors_essais']);
    }

    public function test_sur_une_periode_les_flux_sont_sommes_et_les_actifs_pris_en_fin_de_periode(): void
    {
        // 19 au 23 décembre (5 jours), comparé au 14 au 18 décembre.
        $resultat = $this->calculer('2026-12-19', '2026-12-23');

        $facturations = $this->parCle($resultat['indicateurs'], 'facturations');
        $this->assertSame(6296, $facturations['valeur']);   // 1220 + 1241 + 1339 + 1417 + 1079
        $this->assertSame(5274, $facturations['precedent']); // 981 + 1020 + 1046 + 1081 + 1146
        $this->assertSame(19.4, $facturations['variation']);
        $this->assertSame('normal', $facturations['statut']);

        $nouveaux = $this->parCle($resultat['indicateurs'], 'nouveaux');
        $this->assertSame([6344, 3247], [$nouveaux['valeur'], $nouveaux['precedent']]);

        $desabonnes = $this->parCle($resultat['indicateurs'], 'desabonnes');
        $this->assertSame([950, 983], [$desabonnes['valeur'], $desabonnes['precedent']]);

        // Stock de fin de période : le 23 comparé au 18, jamais une somme.
        $actifs = $this->parCle($resultat['indicateurs'], 'actifs');
        $this->assertSame([6481, 3672], [$actifs['valeur'], $actifs['precedent']]);

        $horsEssai = $this->parCle($resultat['autres'], 'actifs_hors_essai');
        $this->assertSame([1861, 1948], [$horsEssai['valeur'], $horsEssai['precedent']]);

        $revenu = $this->parCle($resultat['autres'], 'revenu_tnd');
        $this->assertSame([2285.8, 2002.1], [$revenu['valeur'], $revenu['precedent']]);

        // Taux : 6 296 ÷ 22 522 = 28,0 % contre 5 274 ÷ 17 168 = 30,7 % : baisse = alerte.
        $taux = $this->parCle($resultat['indicateurs'], 'taux_facturation');
        $this->assertSame([28.0, 30.7, -2.7, 'alerte'], [
            $taux['valeur'], $taux['precedent'], $taux['variation'], $taux['statut'],
        ]);
        $this->assertSame(['taux_facturation'], array_column($resultat['alertes'], 'indicateur'));
    }

    public function test_les_lignes_de_pied_du_tableau(): void
    {
        $resultat = $this->calculer('2026-12-19', '2026-12-23');

        $this->assertSame([
            'nouveaux' => 6344,
            'desabonnes' => 950,
            'actifs' => 6481,
            'actifs_hors_essai' => 1861,
            'facturations' => 6296,
            'taux' => 28.0,
            'taux_hors_essais' => 60.7,
            'revenu_tnd' => 2285.8,
        ], $resultat['total']);

        $this->assertSame([
            'nouveaux' => 3247,
            'desabonnes' => 983,
            'actifs' => 3672,
            'actifs_hors_essai' => 1948,
            'facturations' => 5274,
            'taux' => 30.7,
            'taux_hors_essais' => 56.6,
            'revenu_tnd' => 2002.1,
        ], $resultat['precedent']);

        $this->assertSame([
            'nouveaux' => 95.4,
            'desabonnes' => -3.4,
            'actifs' => 76.5,
            'actifs_hors_essai' => -4.5,
            'facturations' => 19.4,
            'taux' => -2.7,          // points
            'taux_hors_essais' => 4.1, // points
            'revenu_tnd' => 14.2,
        ], $resultat['variation']);
    }

    public function test_une_offre_se_calcule_avec_ses_propres_lignes(): void
    {
        $resultat = $this->calcul->calculer(
            $this->lignes('Daily', '2026-12-23', '2026-12-23'),
            [],
            ['2026-12-23'],
            ['2026-12-22']
        );

        $valeurs = array_column($resultat['indicateurs'], 'valeur', 'cle');
        $this->assertSame(1056, $valeurs['facturations']);
        $this->assertSame(18.6, $valeurs['taux_facturation']); // 1 056 ÷ 5 691
        $this->assertSame(5691, $valeurs['actifs']);
        $this->assertSame(2649, $valeurs['nouveaux']);
        $this->assertSame(163, $valeurs['desabonnes']);
        $this->assertSame(96.1, $this->parCle($resultat['autres'], 'taux_hors_essais')['valeur']); // 1 056 ÷ 1 099
        $this->assertSame(316.8, $this->parCle($resultat['autres'], 'revenu_tnd')['valeur']);
    }

    // ----- Seuils -----

    public function test_nouveaux_une_baisse_de_20_pour_cent_exactement_n_est_pas_signalee(): void
    {
        $this->assertSame('normal', $this->statutIndicateur('nouveaux', 800, 1000));   // −20,0 %
        $this->assertSame('surveiller', $this->statutIndicateur('nouveaux', 799, 1000)); // −20,1 %
        $this->assertSame('normal', $this->statutIndicateur('nouveaux', 801, 1000));   // −19,9 %
        $this->assertSame('normal', $this->statutIndicateur('nouveaux', 1500, 1000));  // une hausse n'alerte pas
    }

    public function test_desabonnes_une_hausse_de_30_pour_cent_exactement_n_est_pas_signalee(): void
    {
        $this->assertSame('normal', $this->statutIndicateur('desabonnes', 1300, 1000));     // +30,0 %
        $this->assertSame('surveiller', $this->statutIndicateur('desabonnes', 1301, 1000)); // +30,1 %
        $this->assertSame('normal', $this->statutIndicateur('desabonnes', 200, 1000));      // une baisse n'alerte pas
    }

    public function test_toute_baisse_des_facturations_et_des_actifs_est_une_alerte_meme_d_une_unite(): void
    {
        $this->assertSame('alerte', $this->statutIndicateur('facturations', 99999, 100000));
        $this->assertSame('normal', $this->statutIndicateur('facturations', 100000, 100000));
        $this->assertSame('normal', $this->statutIndicateur('facturations', 100001, 100000));
        $this->assertSame('alerte', $this->statutIndicateur('actifs', 4848, 4849));
        $this->assertSame('normal', $this->statutIndicateur('actifs', 4849, 4849));
    }

    public function test_le_statut_du_taux_est_juge_sur_les_taux_affiches(): void
    {
        // 30,04 % puis 29,96 % : les deux s'affichent 30,0 %, aucune baisse visible, pas d'alerte.
        $stable = $this->calcul->calculer(
            [$this->ligne('2026-12-02', ['facturations' => 2996, 'actifs' => 10000])],
            [$this->ligne('2026-12-01', ['facturations' => 3004, 'actifs' => 10000])],
            ['2026-12-02'],
            ['2026-12-01']
        );
        $taux = $this->parCle($stable['indicateurs'], 'taux_facturation');
        $this->assertSame([30.0, 30.0, 0.0, 'normal'], [$taux['valeur'], $taux['precedent'], $taux['variation'], $taux['statut']]);

        // 30,0 % puis 29,9 % : la baisse est visible, c'est une alerte.
        $baisse = $this->calcul->calculer(
            [$this->ligne('2026-12-02', ['facturations' => 2990, 'actifs' => 10000])],
            [$this->ligne('2026-12-01', ['facturations' => 3000, 'actifs' => 10000])],
            ['2026-12-02'],
            ['2026-12-01']
        );
        $taux = $this->parCle($baisse['indicateurs'], 'taux_facturation');
        $this->assertSame([29.9, 30.0, -0.1, 'alerte'], [$taux['valeur'], $taux['precedent'], $taux['variation'], $taux['statut']]);
    }

    public function test_des_seuils_personnalises_changent_le_resultat(): void
    {
        // Seuils par défaut : 2 alertes le 23 décembre.
        $this->assertCount(2, $this->calculer('2026-12-23', '2026-12-23')['alertes']);

        // Facturations tolérées jusqu'à −25 %, taux jusqu'à −15 points, désabonnés surveillés à la baisse.
        $seuils = [
            'facturations' => ['sens' => 'baisse', 'seuil' => 25, 'niveau' => 'alerte'],
            'taux_facturation' => ['sens' => 'baisse', 'seuil' => 15, 'niveau' => 'alerte'],
            'desabonnes' => ['sens' => 'baisse', 'seuil' => 30, 'niveau' => 'surveiller'],
            'nouveaux' => ['sens' => 'hausse', 'seuil' => 50, 'niveau' => 'alerte'],
        ];
        $resultat = $this->calculer('2026-12-23', '2026-12-23', $seuils);

        $statuts = array_column($resultat['indicateurs'], 'statut', 'cle');
        $this->assertSame([
            'facturations' => 'normal',     // −23,9 % : sous le seuil de 25 %
            'taux_facturation' => 'normal', // −12,6 points : sous le seuil de 15 points
            'actifs' => 'normal',           // seuil par défaut conservé
            'nouveaux' => 'alerte',         // +67,5 % > 50 %
            'desabonnes' => 'surveiller',   // −32,5 % < −30 %
        ], $statuts);

        // Les alertes (rouge) passent avant « à surveiller » (orange).
        $this->assertSame(['nouveaux', 'desabonnes'], array_column($resultat['alertes'], 'indicateur'));
        $this->assertSame(['alerte', 'surveiller'], array_column($resultat['alertes'], 'niveau'));

        $regles = array_column($resultat['indicateurs'], 'regle', 'cle');
        $this->assertSame('Baisse de plus de 25 %', $regles['facturations']);
        $this->assertSame('Baisse de plus de 15 points', $regles['taux_facturation']);
        $this->assertSame('Hausse de plus de 50 %', $regles['nouveaux']);
        $this->assertSame('Toute baisse par rapport à la période précédente', $regles['actifs']);
    }

    public function test_normalisation_des_seuils(): void
    {
        $this->assertSame(OpIndicateurs::SEUILS_DEFAUT, OpIndicateurs::normaliserSeuils(null));
        $this->assertSame(OpIndicateurs::SEUILS_DEFAUT, OpIndicateurs::normaliserSeuils([]));

        $seuils = OpIndicateurs::normaliserSeuils([
            'nouveaux' => ['sens' => 'nimporte', 'seuil' => -5, 'unite' => 'points', 'niveau' => 'critique'],
            'desabonnes' => ['seuil' => '12.5'],
            'inconnu' => ['sens' => 'baisse', 'seuil' => 1, 'niveau' => 'alerte'],
        ]);

        $this->assertSame(array_keys(OpIndicateurs::SEUILS_DEFAUT), array_keys($seuils));
        $this->assertSame(OpIndicateurs::SEUILS_DEFAUT['nouveaux'], $seuils['nouveaux']); // valeurs invalides ignorées
        $this->assertSame(['sens' => 'hausse', 'seuil' => 12.5, 'unite' => 'pct', 'niveau' => 'surveiller'], $seuils['desabonnes']);
    }

    public function test_regles_lisibles(): void
    {
        $this->assertSame('Toute hausse par rapport à la période précédente', OpIndicateurs::regle(['sens' => 'hausse', 'seuil' => 0]));
        $this->assertSame('Baisse de plus de 2,5 %', OpIndicateurs::regle(['sens' => 'baisse', 'seuil' => 2.5, 'unite' => 'pct']));
        $this->assertSame('Baisse de plus de 1 point', OpIndicateurs::regle(['sens' => 'baisse', 'seuil' => 1, 'unite' => 'points']));
        $this->assertSame('Hausse de plus de 1,5 point', OpIndicateurs::regle(['sens' => 'hausse', 'seuil' => 1.5, 'unite' => 'points']));
        $this->assertSame('Baisse de plus de 2 points', OpIndicateurs::regle(['sens' => 'baisse', 'seuil' => 2, 'unite' => 'points']));
    }

    // ----- Période précédente non comparable -----

    public function test_un_jour_manquant_dans_la_periode_precedente_rend_la_comparaison_impossible(): void
    {
        // 19 au 23 comparé au 14 au 18, mais la ligne du 16 manque.
        $precedentes = array_values(array_filter(
            $this->lignes('Toutes', '2026-12-14', '2026-12-18'),
            static fn (array $ligne): bool => $ligne['jour'] !== '2026-12-16'
        ));
        $choisie = OpPeriode::fromDates('2026-12-19', '2026-12-23');

        $resultat = $this->calcul->calculer(
            $this->lignes('Toutes', '2026-12-19', '2026-12-23'),
            $precedentes,
            $choisie->jours(),
            $choisie->precedente()->jours()
        );

        $this->assertSame([
            'comparable' => false,
            'message' => 'Pas de période précédente comparable',
            'motif' => 'periode_precedente_incomplete',
        ], $resultat['comparaison']);
        $this->assertSame(['2026-12-16'], $resultat['jours_manquants_precedents']);
        $this->assertSame([], $resultat['jours_manquants']);

        foreach ($resultat['indicateurs'] as $indicateur) {
            $this->assertNull($indicateur['precedent'], $indicateur['cle']);
            $this->assertNull($indicateur['variation'], $indicateur['cle']);
            $this->assertSame('indisponible', $indicateur['statut'], $indicateur['cle']);
            $this->assertNotNull($indicateur['valeur'], $indicateur['cle']);
        }
        foreach ($resultat['autres'] as $autre) {
            $this->assertNull($autre['precedent'], $autre['cle']);
            $this->assertNull($autre['variation'], $autre['cle']);
            $this->assertNotNull($autre['valeur'], $autre['cle']);
        }
        $compagnon = $this->parCle($resultat['indicateurs'], 'taux_facturation')['taux_hors_essais'];
        $this->assertSame([60.7, null, null], [$compagnon['valeur'], $compagnon['precedent'], $compagnon['variation']]);

        // Jamais d'alerte sans comparaison, et les chiffres de la période choisie restent affichés.
        $this->assertSame([], $resultat['alertes']);
        $this->assertSame(6296, $this->parCle($resultat['indicateurs'], 'facturations')['valeur']);
        $this->assertSame(6296, $resultat['total']['facturations']);
        $this->assertSame(array_fill_keys(array_keys($resultat['total']), null), $resultat['precedent']);
        $this->assertSame(array_fill_keys(array_keys($resultat['total']), null), $resultat['variation']);
    }

    public function test_sans_aucune_ligne_precedente_la_comparaison_est_impossible(): void
    {
        $resultat = $this->calcul->calculer(
            $this->lignes('Toutes', '2026-12-14', '2026-12-14'),
            [],
            ['2026-12-14'],
            ['2026-12-13']
        );

        $this->assertFalse($resultat['comparaison']['comparable']);
        $this->assertSame(OpIndicateurs::MESSAGE_NON_COMPARABLE, $resultat['comparaison']['message']);
        $this->assertSame(['2026-12-13'], $resultat['jours_manquants_precedents']);
        $this->assertSame(981, $this->parCle($resultat['indicateurs'], 'facturations')['valeur']);
        $this->assertSame(30.7, $this->parCle($resultat['indicateurs'], 'taux_facturation')['valeur']);
        $this->assertSame([], $resultat['alertes']);
    }

    // ----- Jours manquants dans la période choisie -----

    public function test_un_jour_manquant_reste_null_et_n_est_jamais_un_zero(): void
    {
        // 21 au 23 décembre, la ligne du 22 manque.
        $lignes = [
            $this->lignes('Toutes', '2026-12-21', '2026-12-21')[0],
            $this->lignes('Toutes', '2026-12-23', '2026-12-23')[0],
        ];
        $resultat = $this->calcul->calculer(
            $lignes,
            $this->lignes('Toutes', '2026-12-18', '2026-12-20'),
            ['2026-12-21', '2026-12-22', '2026-12-23'],
            ['2026-12-18', '2026-12-19', '2026-12-20']
        );

        $this->assertSame(['2026-12-22'], $resultat['jours_manquants']);
        $this->assertSame([
            'jour' => '2026-12-22',
            'disponible' => false,
            'nouveaux' => null,
            'desabonnes' => null,
            'actifs' => null,
            'actifs_hors_essai' => null,
            'facturations' => null,
            'taux' => null,
            'taux_hors_essais' => null,
            'revenu_tnd' => null,
        ], $resultat['jours'][1]);
        $this->assertTrue($resultat['jours'][0]['disponible']);
        $this->assertTrue($resultat['jours'][2]['disponible']);

        // Les sommes portent sur les jours disponibles ; une somme partielle n'est jamais comparée
        // à une période entière (le jour manquant compterait pour zéro : fausse alerte).
        $facturations = $this->parCle($resultat['indicateurs'], 'facturations');
        $this->assertSame(2418, $facturations['valeur']); // 1339 + 1079
        $this->assertNull($facturations['precedent']);
        $this->assertNull($facturations['variation']);
        $this->assertSame('indisponible', $facturations['statut']);
        $this->assertSame([], $resultat['alertes']);
        $this->assertSame([
            'comparable' => false,
            'message' => 'Période choisie incomplète : comparaison non disponible',
            'motif' => 'periode_incomplete',
        ], $resultat['comparaison']);
        $this->assertSame([], $resultat['jours_manquants_precedents']);
    }

    public function test_si_le_dernier_jour_manque_les_actifs_sont_non_disponibles(): void
    {
        $resultat = $this->calcul->calculer(
            $this->lignes('Toutes', '2026-12-21', '2026-12-22'),
            [],
            ['2026-12-21', '2026-12-22', '2026-12-23'],
            ['2026-12-18', '2026-12-19', '2026-12-20']
        );

        // Pas de report du 22 sur le 23 : le stock de fin de période est inconnu.
        $this->assertNull($this->parCle($resultat['indicateurs'], 'actifs')['valeur']);
        $this->assertNull($this->parCle($resultat['autres'], 'actifs_hors_essai')['valeur']);
        $this->assertNull($this->parCle($resultat['autres'], 'en_essai')['valeur']);
        $this->assertNull($resultat['total']['actifs']);
        $this->assertSame(2756, $this->parCle($resultat['indicateurs'], 'facturations')['valeur']);
    }

    public function test_une_periode_sans_aucune_donnee_ne_rend_que_des_null(): void
    {
        // Exemple : offre Daily avant son lancement (fin juillet 2026).
        $resultat = $this->calcul->calculer([], [], ['2026-07-01', '2026-07-02'], ['2026-06-29', '2026-06-30']);

        foreach ($resultat['indicateurs'] as $indicateur) {
            $this->assertNull($indicateur['valeur'], $indicateur['cle']);
            $this->assertSame('indisponible', $indicateur['statut'], $indicateur['cle']);
            $this->assertSame('Non disponible', $indicateur['statut_libelle']);
        }
        foreach ($resultat['autres'] as $autre) {
            $this->assertNull($autre['valeur'], $autre['cle']);
        }
        $this->assertSame(array_fill_keys(array_keys($resultat['total']), null), $resultat['total']);
        $this->assertSame(['2026-07-01', '2026-07-02'], $resultat['jours_manquants']);
        $this->assertSame([false, false], array_column($resultat['jours'], 'disponible'));
        $this->assertSame([], $resultat['alertes']);
        $this->assertFalse($resultat['comparaison']['comparable']);
    }

    public function test_un_vrai_zero_reste_un_zero(): void
    {
        $resultat = $this->calcul->calculer(
            [$this->ligne('2026-12-02', ['facturations' => 0, 'nouveaux' => 0, 'desabonnes' => 0, 'actifs' => 50, 'actifs_hors_essai' => 0, 'revenu_tnd' => 0])],
            [$this->ligne('2026-12-01', ['facturations' => 10, 'nouveaux' => 5, 'desabonnes' => 0, 'actifs' => 50, 'actifs_hors_essai' => 20, 'revenu_tnd' => 3])],
            ['2026-12-02'],
            ['2026-12-01']
        );

        $facturations = $this->parCle($resultat['indicateurs'], 'facturations');
        $this->assertSame([0, 10, -100.0, 'alerte'], [
            $facturations['valeur'], $facturations['precedent'], $facturations['variation'], $facturations['statut'],
        ]);
        $this->assertSame(0.0, $this->parCle($resultat['indicateurs'], 'taux_facturation')['valeur']);
        $this->assertSame(0.0, $this->parCle($resultat['autres'], 'revenu_tnd')['valeur']);
        // Aucun abonné hors essai : le taux hors essais n'existe pas (division par zéro).
        $this->assertNull($this->parCle($resultat['autres'], 'taux_hors_essais')['valeur']);
        $this->assertNull($resultat['jours'][0]['taux_hors_essais']);
    }

    /**
     * Précédent égal à 0 : le pourcentage n'existe pas (variation null), mais les deux valeurs sont
     * connues. Le statut « Non disponible » est réservé aux données absentes (§10.6) : une règle
     * de baisse donne « Normal » (§2 : « dans tous les autres cas »), une règle de hausse se
     * déclenche dès que la valeur est positive.
     */
    public function test_une_valeur_precedente_nulle_donne_une_variation_inconnue_et_un_statut_decide_sur_le_sens(): void
    {
        $resultat = $this->calcul->calculer(
            [$this->ligne('2026-12-02', ['desabonnes' => 12, 'nouveaux' => 3, 'facturations' => 1])],
            [$this->ligne('2026-12-01', ['desabonnes' => 0, 'nouveaux' => 0, 'facturations' => 0])],
            ['2026-12-02'],
            ['2026-12-01']
        );

        $this->assertTrue($resultat['comparaison']['comparable']);

        // Règles de baisse : on ne baisse pas sous 0.
        foreach (['nouveaux' => 3, 'facturations' => 1] as $cle => $valeur) {
            $indicateur = $this->parCle($resultat['indicateurs'], $cle);
            $this->assertSame([$valeur, 0, null, 'normal', 'Normal'], [
                $indicateur['valeur'], $indicateur['precedent'], $indicateur['variation'],
                $indicateur['statut'], $indicateur['statut_libelle'],
            ], $cle);
            $this->assertNotContains($cle, array_column($resultat['alertes'], 'indicateur'));
        }

        // Règle de hausse : de 0 à 12 désabonnés, au-delà de tout seuil en %.
        $desabonnes = $this->parCle($resultat['indicateurs'], 'desabonnes');
        $this->assertSame([12, 0, null, 'surveiller'], [
            $desabonnes['valeur'], $desabonnes['precedent'], $desabonnes['variation'], $desabonnes['statut'],
        ]);
        $alertes = array_column($resultat['alertes'], null, 'indicateur');
        $this->assertArrayHasKey('desabonnes', $alertes);
        $alerte = $alertes['desabonnes'];
        $this->assertSame([12, 0, null, 'surveiller'], [
            $alerte['valeur'], $alerte['precedent'], $alerte['variation'], $alerte['niveau'],
        ]);
    }

    public function test_zero_contre_zero_est_normal_et_non_indisponible(): void
    {
        $resultat = $this->calcul->calculer(
            [$this->ligne('2026-12-02', ['desabonnes' => 0, 'nouveaux' => 0, 'facturations' => 0])],
            [$this->ligne('2026-12-01', ['desabonnes' => 0, 'nouveaux' => 0, 'facturations' => 0])],
            ['2026-12-02'],
            ['2026-12-01']
        );

        foreach (['facturations', 'nouveaux', 'desabonnes'] as $cle) {
            $indicateur = $this->parCle($resultat['indicateurs'], $cle);
            $this->assertSame([0, 0, null, 'normal'], [
                $indicateur['valeur'], $indicateur['precedent'], $indicateur['variation'], $indicateur['statut'],
            ], $cle);
        }
        $this->assertSame([], array_values(array_intersect(
            ['facturations', 'nouveaux', 'desabonnes'], array_column($resultat['alertes'], 'indicateur')
        )));
    }

    public function test_evaluer_reserve_indisponible_aux_valeurs_absentes(): void
    {
        $baisse = OpIndicateurs::SEUILS_DEFAUT['facturations'];
        $hausse = OpIndicateurs::SEUILS_DEFAUT['desabonnes'];

        $this->assertSame(['variation' => null, 'statut' => 'normal'], OpIndicateurs::evaluer(0, 0, $baisse));
        $this->assertSame(['variation' => null, 'statut' => 'normal'], OpIndicateurs::evaluer(1, 0, $baisse));
        $this->assertSame(['variation' => null, 'statut' => 'normal'], OpIndicateurs::evaluer(0, 0, $hausse));
        $this->assertSame(['variation' => null, 'statut' => 'surveiller'], OpIndicateurs::evaluer(5, 0, $hausse));
        // Une valeur réellement absente reste « indisponible ».
        $this->assertSame(['variation' => null, 'statut' => 'indisponible'], OpIndicateurs::evaluer(5, null, $hausse));
        $this->assertSame(['variation' => null, 'statut' => 'indisponible'], OpIndicateurs::evaluer(null, 0, $baisse));
        // Un taux se compare par différence : rien ne change.
        $this->assertSame(
            ['variation' => 0.0, 'statut' => 'normal'],
            OpIndicateurs::evaluer(0.0, 0.0, OpIndicateurs::SEUILS_DEFAUT['taux_facturation'])
        );
    }

    // ----- Entrées tolérées -----

    public function test_les_lignes_issues_de_la_base_sont_acceptees(): void
    {
        // Décimal rendu en chaîne, date et heure, objet de résultat, ligne hors période.
        $lignes = [
            (object) ['jour' => '2026-12-23 00:00:00', 'offre' => 'Toutes', 'nouveaux' => '2657', 'desabonnes' => '181',
                'actifs' => '6481', 'actifs_hors_essai' => '1861', 'facturations' => '1079',
                'prelevements_echoues' => null, 'revenu_tnd' => '383.800'],
            ['jour' => '2026-11-01', 'offre' => 'Toutes', 'nouveaux' => 999999, 'desabonnes' => 1, 'actifs' => 1,
                'actifs_hors_essai' => 1, 'facturations' => 999999, 'prelevements_echoues' => null, 'revenu_tnd' => 1],
        ];
        $resultat = $this->calcul->calculer(
            new \ArrayIterator($lignes),
            $this->lignes('Toutes', '2026-12-22', '2026-12-22'),
            ['2026-12-23'],
            ['2026-12-22']
        );

        $this->assertSame(1079, $this->parCle($resultat['indicateurs'], 'facturations')['valeur']);
        $this->assertSame(16.6, $this->parCle($resultat['indicateurs'], 'taux_facturation')['valeur']);
        $this->assertSame(383.8, $this->parCle($resultat['autres'], 'revenu_tnd')['valeur']);
        $this->assertCount(2, $resultat['alertes']);
    }

    // ----- Fonctions de calcul -----

    public function test_taux(): void
    {
        $this->assertSame(16.6, OpIndicateurs::taux(1079, 6481));
        $this->assertSame(0.0, OpIndicateurs::taux(0, 6481));
        $this->assertNull(OpIndicateurs::taux(1079, 0));
        $this->assertNull(OpIndicateurs::taux(1079, null));
        $this->assertNull(OpIndicateurs::taux(null, 6481));
    }

    public function test_taux_de_reussite_des_prelevements_du_matin(): void
    {
        foreach ($this->section8['attendus']['matin'] as $matin) {
            $this->assertSame(
                $matin['taux_reussite'],
                OpIndicateurs::tauxReussite($matin['reussis'], $matin['echoues']),
                'Taux de réussite du '.$matin['jour']
            );
        }

        // Échecs non enregistrés : « non disponible », jamais 100 %.
        $this->assertNull(OpIndicateurs::tauxReussite(1075, null));
        $this->assertSame(100.0, OpIndicateurs::tauxReussite(1075, 0));
        $this->assertSame(0.0, OpIndicateurs::tauxReussite(0, 12));
        $this->assertNull(OpIndicateurs::tauxReussite(0, 0));
        $this->assertNull(OpIndicateurs::tauxReussite(null, 12));
    }

    public function test_conversion_apres_essai(): void
    {
        $conversion = $this->section8['attendus']['conversion'];

        $this->assertSame($conversion['taux'], OpIndicateurs::conversion($conversion['inscrits'], $conversion['factures_7j']));
        $this->assertSame(28.8, OpIndicateurs::conversion(6239, 1795));
        $this->assertNull(OpIndicateurs::conversion(0, 0));
        $this->assertNull(OpIndicateurs::conversion(null, null));
    }

    public function test_variation(): void
    {
        $this->assertSame(-23.9, OpIndicateurs::variation(1079, 1417));
        $this->assertSame(67.5, OpIndicateurs::variation(2657, 1586));
        $this->assertSame(0.0, OpIndicateurs::variation(10, 10));
        $this->assertSame(-100.0, OpIndicateurs::variation(0, 10));
        $this->assertNull(OpIndicateurs::variation(10, 0));
        $this->assertNull(OpIndicateurs::variation(10, null));
        $this->assertNull(OpIndicateurs::variation(null, 10));

        // Un taux varie en points : simple différence.
        $this->assertSame(-12.6, OpIndicateurs::variation(16.6, 29.2, 'points'));
        $this->assertSame(-3.5, OpIndicateurs::variation(58.0, 61.5, 'points'));
        $this->assertSame(29.2, OpIndicateurs::variation(29.2, 0.0, 'points'));
        $this->assertNull(OpIndicateurs::variation(null, 29.2, 'points'));

        $this->assertSame(-20.0, OpIndicateurs::variationExacte(800, 1000));
        $this->assertEqualsWithDelta(-23.853, OpIndicateurs::variationExacte(1079, 1417), 0.001);
    }

    public function test_statut(): void
    {
        $baisse = ['sens' => 'baisse', 'seuil' => 20, 'niveau' => 'surveiller'];
        $this->assertSame('normal', OpIndicateurs::statut(-20.0, $baisse));
        $this->assertSame('surveiller', OpIndicateurs::statut(-20.1, $baisse));
        $this->assertSame('normal', OpIndicateurs::statut(45.0, $baisse));

        $hausse = ['sens' => 'hausse', 'seuil' => 30, 'niveau' => 'surveiller'];
        $this->assertSame('normal', OpIndicateurs::statut(30.0, $hausse));
        $this->assertSame('surveiller', OpIndicateurs::statut(30.1, $hausse));
        $this->assertSame('normal', OpIndicateurs::statut(-80.0, $hausse));

        $touteBaisse = ['sens' => 'baisse', 'seuil' => 0, 'niveau' => 'alerte'];
        $this->assertSame('alerte', OpIndicateurs::statut(-0.001, $touteBaisse));
        $this->assertSame('normal', OpIndicateurs::statut(0.0, $touteBaisse));

        // Variation inconnue : jamais une alerte.
        $this->assertSame('indisponible', OpIndicateurs::statut(null, $touteBaisse));
    }

    public function test_evaluer_et_comparer(): void
    {
        $this->assertSame(
            ['variation' => -23.9, 'statut' => 'alerte'],
            OpIndicateurs::evaluer(1079, 1417, OpIndicateurs::SEUILS_DEFAUT['facturations'])
        );
        $this->assertSame(
            ['variation' => -12.6, 'statut' => 'alerte'],
            OpIndicateurs::evaluer(16.6, 29.2, OpIndicateurs::SEUILS_DEFAUT['taux_facturation'])
        );
        $this->assertSame(
            ['variation' => null, 'statut' => 'indisponible'],
            OpIndicateurs::evaluer(10, null, OpIndicateurs::SEUILS_DEFAUT['nouveaux'])
        );

        // Carte « remises utilisées » : même forme que les autres chiffres.
        $this->assertSame(
            ['valeur' => 120, 'precedent' => 100, 'variation' => 20.0, 'unite_variation' => 'pct'],
            OpIndicateurs::comparer(120, 100)
        );
        $this->assertSame(
            ['valeur' => 120, 'precedent' => null, 'variation' => null, 'unite_variation' => 'pct'],
            OpIndicateurs::comparer(120, null)
        );
    }

    public function test_variations_point_par_point(): void
    {
        // Bloc 4 : semaine en cours (incomplète) contre semaine précédente.
        $this->assertSame(
            [38.4, 148.2, 284.0, null, null, null, null],
            OpIndicateurs::variations(
                [851, 1586, 2657, null, null, null, null],
                [615, 639, 692, 631, 692, 611, 639]
            )
        );
        $this->assertSame([null, null], OpIndicateurs::variations([10, 20], [0]));
    }

    // ----- Outils -----

    /**
     * @param  array<string,array<string,mixed>>|null  $seuils
     * @return array<string,mixed>
     */
    private function calculer(string $debut, string $fin, ?array $seuils = null): array
    {
        $periode = OpPeriode::fromDates($debut, $fin);
        $precedente = $periode->precedente();

        return $this->calcul->calculer(
            $this->lignes('Toutes', $periode->debut(), $periode->fin()),
            $this->lignes('Toutes', $precedente->debut(), $precedente->fin()),
            $periode->jours(),
            $precedente->jours(),
            $seuils
        );
    }

    /**
     * Lignes de la section 8 pour une offre et un intervalle de jours.
     *
     * @return list<array<string,mixed>>
     */
    private function lignes(string $offre, string $debut, string $fin): array
    {
        return array_values(array_filter(
            $this->section8['lignes'],
            static fn (array $ligne): bool => $ligne['offre'] === $offre && $ligne['jour'] >= $debut && $ligne['jour'] <= $fin
        ));
    }

    /**
     * @param  array<string,int|float>  $valeurs
     * @return array<string,mixed>
     */
    private function ligne(string $jour, array $valeurs): array
    {
        return $valeurs + [
            'jour' => $jour,
            'offre' => 'Toutes',
            'nouveaux' => 100,
            'desabonnes' => 10,
            'actifs' => 1000,
            'actifs_hors_essai' => 500,
            'facturations' => 300,
            'prelevements_echoues' => null,
            'revenu_tnd' => 90.0,
        ];
    }

    /**
     * Statut d'un indicateur pour une valeur et une valeur précédente, seuils par défaut.
     */
    private function statutIndicateur(string $cle, int $valeur, int $precedent): string
    {
        $resultat = $this->calcul->calculer(
            [$this->ligne('2026-12-02', [$cle => $valeur])],
            [$this->ligne('2026-12-01', [$cle => $precedent])],
            ['2026-12-02'],
            ['2026-12-01']
        );

        return $this->parCle($resultat['indicateurs'], $cle)['statut'];
    }

    /**
     * @param  list<array<string,mixed>>  $elements
     * @return array<string,mixed>
     */
    private function parCle(array $elements, string $cle): array
    {
        foreach ($elements as $element) {
            if ($element['cle'] === $cle) {
                return $element;
            }
        }

        $this->fail('Élément introuvable : '.$cle);
    }
}
