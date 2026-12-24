<?php

namespace Tests\Feature\OoredooPrivileges;

use App\Services\OoredooPrivileges\OpIndicateurs;
use Illuminate\Support\Facades\DB;

/**
 * API de consultation du dashboard Ooredoo Privilèges : accès, blocs enregistrés (1 à 11),
 * filtres et validation. Les valeurs attendues sont celles de la section 8 du cahier des charges.
 */
class OpApiTest extends OpApiTestCase
{
    // ------------------------------------------------------------------
    // Accès (cahier des charges §9)
    // ------------------------------------------------------------------

    public function test_un_visiteur_non_connecte_est_renvoye_vers_la_connexion(): void
    {
        $this->get(self::BASE)->assertRedirect(route('auth.login'));
        $this->getJson(self::BASE)->assertStatus(401);

        foreach ($this->consultations() as $adresse) {
            $this->getJson($adresse)->assertStatus(401);
        }
        $this->getJson($this->api('parametres'))->assertStatus(401);
        $this->putJson($this->api('vue'), [])->assertStatus(401);
    }

    /**
     * @dataProvider profilsRefuses
     */
    public function test_les_comptes_des_autres_operateurs_et_des_sub_stores_sont_refuses(string $profil): void
    {
        $this->chargerSection8();
        $this->actingAs($this->compte($profil));

        $this->get(self::BASE)->assertStatus(403);

        foreach ($this->consultations() as $nom => $adresse) {
            // Sans en-tête « Accept » : une route de l'API répond quand même en JSON.
            $reponse = $this->get($adresse);
            $reponse->assertStatus(403)->assertJsonStructure(['message']);
            $this->assertStringNotContainsString('2657', (string) $reponse->getContent(), $nom);
        }
    }

    public static function profilsRefuses(): array
    {
        return [
            'collaborateur d\'un autre opérateur' => ['autre'],
            'collaborateur d\'un sub-store' => ['sub_store'],
            'admin d\'un autre opérateur' => ['admin_autre'],
        ];
    }

    public function test_un_compte_inactif_est_refuse(): void
    {
        $this->actingAs($this->compte('ooredoo', ['status' => 'suspended']));

        $this->getJson($this->api('synthese'))->assertStatus(403);
    }

    public function test_un_sub_store_dont_le_nom_contient_ooredoo_reste_refuse(): void
    {
        $compte = $this->compte('sub_store');
        DB::table('user_operators')->where('user_id', $compte->id)->update(['operator_name' => 'Ooredoo Store Lac']);
        cache()->put(\App\Services\SubStoreService::CACHE_KEY, ['Ooredoo Store Lac'], 60);

        $this->actingAs($compte->fresh())->getJson($this->api('synthese'))->assertStatus(403);
    }

    /**
     * @dataProvider profilsAutorises
     */
    public function test_les_profils_autorises_ouvrent_la_page_et_l_api(string $profil, bool $peutGerer): void
    {
        $this->chargerSection8();
        $compte = $this->compte($profil);
        $this->actingAs($compte);

        // L'ancienne adresse renvoie vers l'onglet du tableau de bord, qui porte l'objet de départ.
        $this->get(self::BASE)->assertRedirect(self::ONGLET);
        $bootstrap = $this->amorce();
        $this->assertNotNull($bootstrap);

        $this->assertSame($peutGerer, $bootstrap['peut_gerer']);
        $this->assertSame(! $peutGerer, $bootstrap['lecture_seule']);
        $this->assertFalse($bootstrap['revenus_masques']);
        $this->assertSame($compte->name, $bootstrap['utilisateur']['nom']);
        $this->assertSame($peutGerer, $bootstrap['urls']['parametres'] !== null);

        $this->getJson($this->api('synthese'))->assertOk()->assertJsonPath('offre', 'Toutes');
        $this->getJson($this->api('parametres'))->assertStatus($peutGerer ? 200 : 403);
    }

    public static function profilsAutorises(): array
    {
        return [
            'super admin' => ['super_admin', true],
            'admin Club Privilèges' => ['admin_cp', true],
            'équipe Ooredoo (plateforme timwe_ooredoo)' => ['ooredoo', false],
            'collaborateur rattaché à l\'opérateur Timwe' => ['operateur_timwe', false],
        ];
    }

    public function test_la_page_fournit_tout_le_contexte_de_depart(): void
    {
        $this->actingAs($this->compte('ooredoo'));

        $page = $this->get(self::PAGE)->assertOk();
        $bootstrap = $this->amorce((string) $page->getContent());

        $this->assertSame('ooredoo-privileges', $bootstrap['onglet']);
        $this->assertSame(self::ONGLET, $bootstrap['urls']['page']);
        $this->assertSame('00:30', $bootstrap['heure_calcul']);
        $this->assertSame('Africa/Tunis', $bootstrap['fuseau']);
        $this->assertSame('2026-12-24', $bootstrap['aujourdhui']);
        $this->assertSame(['min' => '2026-01-01', 'max' => '2026-12-23'], $bootstrap['bornes']);
        $this->assertSame('7j', $bootstrap['periode_defaut']['raccourci']);
        $this->assertSame('2026-12-17', $bootstrap['periode_defaut']['debut']);
        $this->assertSame('2026-12-23', $bootstrap['periode_defaut']['fin']);
        $this->assertSame(['hier', '7j', '30j', 'mois', 'depuis_octobre'], array_column($bootstrap['raccourcis'], 'code'));
        $this->assertSame(['Toutes', 'Daily', 'Weekly', 'Monthly'], array_column($bootstrap['offres'], 'code'));
        $this->assertSame('2026-07-30', $this->parCle($bootstrap['offres'], 'code', 'Daily')['depuis']);
        $this->assertCount(15, $bootstrap['blocs']);
        $this->assertSame(range(1, 15), array_column($bootstrap['blocs'], 'numero'));
        $this->assertNull($bootstrap['vue']);
        $this->assertSame("TTC, avant partage avec l'opérateur", $bootstrap['mention_revenus']);
        $this->assertStringContainsString('ne prouve pas', $bootstrap['avertissement_communication']);

        // Le JSON de départ est bien écrit dans la page, sans balise exploitable.
        $page->assertSee('id="op-bootstrap"', false);
        $this->assertStringContainsString('"periode_defaut"', (string) $page->getContent());
        // La redirection de l'ancienne adresse n'est pas mise en cache.
        $this->assertStringContainsString('no-store', (string) $this->get(self::BASE)->headers->get('Cache-Control'));
    }

    // ------------------------------------------------------------------
    // Synthèse : blocs 1, 2, 3, 5, 6, 7, 8, 9
    // ------------------------------------------------------------------

    public function test_les_valeurs_de_controle_de_la_section_8_sont_retrouvees(): void
    {
        $this->chargerSection8();
        $this->actingAs($this->compte('ooredoo'));
        $section8 = $this->section8();

        $donnees = $this->getJson($this->api('synthese', ['debut' => '2026-12-14', 'fin' => '2026-12-23']))
            ->assertOk()->json();

        $this->assertSame(['debut' => '2026-12-14', 'fin' => '2026-12-23', 'duree' => 10, 'libelle' => 'du 14 au 23 décembre 2026'], $donnees['periode']);
        $this->assertSame('2026-12-04', $donnees['precedente']['debut']);
        $this->assertSame('2026-12-13', $donnees['precedente']['fin']);
        $this->assertSame([], $donnees['jours_manquants']);
        $this->assertCount(10, $donnees['detail']['jours']);

        foreach ($section8['lignes'] as $attendu) {
            if ($attendu['offre'] !== 'Toutes') {
                continue;
            }
            $jour = $this->parCle($donnees['detail']['jours'], 'jour', $attendu['jour']);
            $this->assertTrue($jour['disponible']);
            foreach (['nouveaux', 'desabonnes', 'actifs', 'actifs_hors_essai', 'facturations'] as $champ) {
                $this->assertSame($attendu[$champ], $jour[$champ], $attendu['jour'].' '.$champ);
            }
            $this->assertEqualsWithDelta($attendu['revenu_tnd'], $jour['revenu_tnd'], 0.0001);
            $this->assertEqualsWithDelta($section8['attendus']['taux'][$attendu['jour']], $jour['taux'], 0.0001);
            $this->assertEqualsWithDelta($section8['attendus']['taux_hors_essais'][$attendu['jour']], $jour['taux_hors_essais'], 0.0001);
        }

        // Critère 2 : le 23 décembre affiche 2 657 nouveaux abonnés, et non 454.
        $this->assertSame(2657, $this->parCle($donnees['detail']['jours'], 'jour', '2026-12-23')['nouveaux']);

        // Total : sommes, sauf les actifs (stock du dernier jour).
        $this->assertSame(9591, $donnees['detail']['total']['nouveaux']);
        $this->assertSame(11570, $donnees['detail']['total']['facturations']);
        $this->assertSame(6481, $donnees['detail']['total']['actifs']);
        $this->assertEqualsWithDelta(4287.9, $donnees['detail']['total']['revenu_tnd'], 0.0001);
        $this->assertEqualsWithDelta(29.2, $donnees['detail']['total']['taux'], 0.0001);

        // Séries des graphiques, alignées sur les jours.
        $this->assertSame(array_column($donnees['detail']['jours'], 'jour'), $donnees['series']['jours']);
        $this->assertSame(2657, $donnees['series']['nouveaux_desabonnes']['nouveaux'][9]);
        $this->assertSame(181, $donnees['series']['nouveaux_desabonnes']['desabonnes'][9]);
        $this->assertEqualsWithDelta(16.6, $donnees['series']['taux_facturation']['taux'][9], 0.0001);
        $this->assertEqualsWithDelta(58.0, $donnees['series']['taux_facturation']['taux_hors_essais'][9], 0.0001);
        $this->assertSame(['Daily', 'Weekly', 'Monthly'], array_column($donnees['series']['revenus_par_offre'], 'offre'));
        $this->assertEqualsWithDelta(316.8, $donnees['series']['revenus_par_offre'][0]['valeurs'][9], 0.0001);
        $this->assertSame(5691, $donnees['series']['actifs_par_offre'][0]['valeurs'][9]);
        $this->assertSame(772, $donnees['series']['actifs_par_offre'][2]['valeurs'][9]);

        // Les revenus sont visibles, avec leur mention.
        $this->assertFalse($donnees['revenus_masques']);
        $this->assertSame("TTC, avant partage avec l'opérateur", $donnees['mention_revenus']);
        $this->assertSame("TTC, avant partage avec l'opérateur", $this->parCle($donnees['autres'], 'cle', 'revenu_tnd')['mention']);
    }

    public function test_le_23_compare_au_22_donne_deux_alertes_avec_le_taux_hors_essais(): void
    {
        $this->chargerSection8();
        $this->actingAs($this->compte('ooredoo'));

        $donnees = $this->getJson($this->api('synthese', ['debut' => '2026-12-23', 'fin' => '2026-12-23']))
            ->assertOk()->json();

        $this->assertSame('hier', $donnees['raccourci']);
        $this->assertSame(['debut' => '2026-12-22', 'fin' => '2026-12-22', 'duree' => 1, 'libelle' => 'le 22 décembre 2026'], $donnees['precedente']);
        $this->assertTrue($donnees['comparaison']['comparable']);

        // Critère 4 : exactement 2 alertes, facturations et taux.
        $this->assertSame($this->section8()['attendus']['alertes_23_vs_22'], array_column($donnees['alertes'], 'indicateur'));
        $this->assertSame(['alerte', 'alerte'], array_column($donnees['alertes'], 'niveau'));

        [$facturations, $taux] = $donnees['alertes'];
        $this->assertSame(1079, $facturations['valeur']);
        $this->assertSame(1417, $facturations['precedent']);
        $this->assertEqualsWithDelta(-23.9, $facturations['variation'], 0.0001);
        $this->assertEqualsWithDelta(16.6, $taux['valeur'], 0.0001);
        $this->assertEqualsWithDelta(29.2, $taux['precedent'], 0.0001);
        $this->assertEqualsWithDelta(-12.6, $taux['variation'], 0.0001);
        $this->assertSame('points', $taux['unite_variation']);
        // Le taux hors essais gratuits accompagne l'alerte sur le taux (58,0 contre 61,5).
        $this->assertEqualsWithDelta(58.0, $taux['taux_hors_essais']['valeur'], 0.0001);
        $this->assertEqualsWithDelta(61.5, $taux['taux_hors_essais']['precedent'], 0.0001);

        $statuts = array_column($donnees['indicateurs'], 'statut', 'cle');
        $this->assertSame([
            'facturations' => 'alerte', 'taux_facturation' => 'alerte', 'actifs' => 'normal',
            'nouveaux' => 'normal', 'desabonnes' => 'normal',
        ], $statuts);

        // Bloc 3 : essais gratuits du 23 (4 620) contre le 22 (2 546).
        $enEssai = $this->parCle($donnees['autres'], 'cle', 'en_essai');
        $this->assertSame(4620, $enEssai['valeur']);
        $this->assertSame(2546, $enEssai['precedent']);
    }

    public function test_sans_periode_precedente_complete_les_chiffres_restent_affiches(): void
    {
        $this->chargerSection8();
        $this->actingAs($this->compte('ooredoo'));

        // Exemple du cahier des charges : du 16 au 22 décembre se compare au 9 au 15 décembre.
        $donnees = $this->getJson($this->api('synthese', ['debut' => '2026-12-16', 'fin' => '2026-12-22']))
            ->assertOk()->json();

        $this->assertSame('2026-12-09', $donnees['precedente']['debut']);
        $this->assertSame('2026-12-15', $donnees['precedente']['fin']);
        $this->assertFalse($donnees['comparaison']['comparable']);
        $this->assertSame('Pas de période précédente comparable', $donnees['comparaison']['message']);
        $this->assertSame(['2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13'], $donnees['jours_manquants_precedents']);

        $facturations = $this->parCle($donnees['indicateurs'], 'cle', 'facturations');
        $this->assertSame(8490, $facturations['valeur']);
        $this->assertNull($facturations['precedent']);
        $this->assertNull($facturations['variation']);
        $this->assertSame('indisponible', $facturations['statut']);
        $this->assertSame([], $donnees['alertes']);
    }

    public function test_depuis_le_1er_octobre_affiche_la_periode_precedente_quand_l_historique_existe(): void
    {
        $this->actingAs($this->compte('ooredoo'));
        $adresse = $this->api('synthese', ['raccourci' => 'depuis_octobre']);

        // Sans historique : les chiffres disponibles sont rendus, la comparaison ne l'est pas.
        $this->chargerSection8();
        $donnees = $this->getJson($adresse)->assertOk()->json();
        $this->assertSame('depuis_octobre', $donnees['raccourci']);
        $this->assertSame(['debut' => '2026-10-01', 'fin' => '2026-12-23', 'duree' => 84, 'libelle' => 'du 1er octobre au 23 décembre 2026'], $donnees['periode']);
        $this->assertSame('2026-07-09', $donnees['precedente']['debut']);
        $this->assertSame('2026-09-30', $donnees['precedente']['fin']);
        $this->assertFalse($donnees['comparaison']['comparable']);
        $this->assertSame(OpIndicateurs::MESSAGE_NON_COMPARABLE, $donnees['comparaison']['message']);
        $this->assertSame(2657, $this->parCle($donnees['detail']['jours'], 'jour', '2026-12-23')['nouveaux']);
        $this->assertNull($this->parCle($donnees['detail']['jours'], 'jour', '2026-10-01')['nouveaux']);
        $this->assertSame('2026-12-23', $donnees['dernier_jour_enregistre']);

        // Avec l'historique chargé depuis le 9 juillet : critère 5, la période précédente s'affiche.
        $historique = [];
        for ($jour = '2026-07-09'; $jour <= '2026-12-13'; $jour = date('Y-m-d', strtotime($jour.' UTC +1 day'))) {
            $historique[] = $this->ligneKpi($jour);
        }
        $this->enregistrerKpi($historique);

        $donnees = $this->getJson($adresse)->assertOk()->json();
        $this->assertTrue($donnees['comparaison']['comparable']);
        $this->assertNull($donnees['comparaison']['message']);
        $this->assertSame([], $donnees['jours_manquants']);
        $this->assertSame([], $donnees['jours_manquants_precedents']);

        $nouveaux = $this->parCle($donnees['indicateurs'], 'cle', 'nouveaux');
        $this->assertSame(74 * 500 + 9591, $nouveaux['valeur']);
        $this->assertSame(84 * 500, $nouveaux['precedent']);
        $this->assertNotNull($nouveaux['variation']);
        $this->assertNotSame('indisponible', $nouveaux['statut']);
        $this->assertSame(84 * 500, $donnees['detail']['precedent']['nouveaux']);
    }

    public function test_une_donnee_absente_vaut_null_jamais_zero(): void
    {
        $this->chargerSection8();
        $this->actingAs($this->compte('ooredoo'));

        // Le 13 décembre n'est pas enregistré : null partout, et la période est signalée incomplète.
        $donnees = $this->getJson($this->api('synthese', ['debut' => '2026-12-13', 'fin' => '2026-12-14']))
            ->assertOk()->json();

        $this->assertSame(['2026-12-13'], $donnees['jours_manquants']);
        $absent = $donnees['detail']['jours'][0];
        $this->assertFalse($absent['disponible']);
        foreach (['nouveaux', 'desabonnes', 'actifs', 'actifs_hors_essai', 'facturations', 'taux', 'taux_hors_essais', 'revenu_tnd'] as $champ) {
            $this->assertNull($absent[$champ], $champ);
        }
        $this->assertNull($donnees['series']['nouveaux_desabonnes']['nouveaux'][0]);
        $this->assertNull($donnees['series']['taux_facturation']['taux'][0]);
        $this->assertSame(615, $donnees['series']['nouveaux_desabonnes']['nouveaux'][1]);

        // Le détail par offre n'existe pas le 14 décembre : null, pas 0.
        foreach ($donnees['series']['revenus_par_offre'] as $serie) {
            $this->assertSame([null, null], $serie['valeurs'], $serie['offre']);
        }
        foreach ($donnees['series']['actifs_par_offre'] as $serie) {
            $this->assertSame([null, null], $serie['valeurs'], $serie['offre']);
        }

        // Aucune période sans la moindre donnée ne produit de zéro.
        $vide = $this->getJson($this->api('synthese', ['debut' => '2026-03-01', 'fin' => '2026-03-02']))->assertOk()->json();
        foreach ($vide['indicateurs'] as $indicateur) {
            $this->assertNull($indicateur['valeur'], $indicateur['cle']);
            $this->assertSame('indisponible', $indicateur['statut']);
        }
        $this->assertSame([], $vide['alertes']);
        $this->assertNull($vide['detail']['total']['nouveaux']);
    }

    public function test_le_filtre_d_offre_change_les_blocs_de_la_synthese(): void
    {
        $this->chargerSection8();
        $this->actingAs($this->compte('ooredoo'));
        $jour = ['debut' => '2026-12-23', 'fin' => '2026-12-23'];

        $attendus = ['Daily' => [2649, 163, 5691, 1056, 316.8], 'Weekly' => [12, 5, 18, 1, 1.0], 'Monthly' => [15, 13, 772, 22, 66.0]];
        foreach ($attendus as $offre => [$nouveaux, $desabonnes, $actifs, $facturations, $revenu]) {
            $donnees = $this->getJson($this->api('synthese', $jour + ['offre' => $offre]))->assertOk()->json();

            $this->assertSame($offre, $donnees['offre']);
            $ligne = $donnees['detail']['jours'][0];
            $this->assertSame([$nouveaux, $desabonnes, $actifs, $facturations], [$ligne['nouveaux'], $ligne['desabonnes'], $ligne['actifs'], $ligne['facturations']]);
            $this->assertEqualsWithDelta($revenu, $ligne['revenu_tnd'], 0.0001);
            $this->assertSame($nouveaux, $this->parCle($donnees['indicateurs'], 'cle', 'nouveaux')['valeur']);

            // Blocs 6 et 7 : seule l'offre choisie est rendue.
            $this->assertSame([$offre], array_column($donnees['series']['revenus_par_offre'], 'offre'));
            $this->assertSame([$offre], array_column($donnees['series']['actifs_par_offre'], 'offre'));
            $this->assertSame([$actifs], $donnees['series']['actifs_par_offre'][0]['valeurs']);

            // Le 22 décembre n'a pas de détail par offre : comparaison indisponible, pas d'alerte inventée.
            $this->assertFalse($donnees['comparaison']['comparable']);
            $this->assertSame([], $donnees['alertes']);
        }

        // L'offre est insensible à la casse.
        $this->getJson($this->api('synthese', $jour + ['offre' => 'daily']))->assertOk()->assertJsonPath('offre', 'Daily');
    }

    public function test_les_seuils_enregistres_changent_les_statuts_sans_toucher_au_code(): void
    {
        $this->chargerSection8();
        $this->actingAs($this->compte('ooredoo'));
        $adresse = $this->api('synthese', ['debut' => '2026-12-23', 'fin' => '2026-12-23']);

        $this->assertCount(2, $this->getJson($adresse)->json('alertes'));

        // Les facturations ne déclenchent plus qu'au-delà de 30 % de baisse (ici −23,9 %).
        (new \App\Services\OoredooPrivileges\OpParametres)->enregistrerSeuils(['facturations' => ['seuil' => 30]]);

        $donnees = $this->getJson($adresse)->assertOk()->json();
        $this->assertSame(['taux_facturation'], array_column($donnees['alertes'], 'indicateur'));
        $facturations = $this->parCle($donnees['indicateurs'], 'cle', 'facturations');
        $this->assertSame('normal', $facturations['statut']);
        $this->assertSame('Baisse de plus de 30 %', $facturations['regle']);
    }

    // ------------------------------------------------------------------
    // Bloc 4 : semaines
    // ------------------------------------------------------------------

    public function test_semaine_en_cours_et_semaine_precedente(): void
    {
        $this->chargerSection8();
        $this->actingAs($this->compte('ooredoo'));

        $donnees = $this->getJson($this->api('semaines'))->assertOk()->json();

        $this->assertSame('2026-12-23', $donnees['reference']);
        $this->assertSame('2026-12-21', $donnees['courante']['debut']);
        $this->assertSame('2026-12-27', $donnees['courante']['fin']);
        $this->assertSame('2026-12-14', $donnees['precedente']['debut']);
        $this->assertSame('2026-12-20', $donnees['precedente']['fin']);
        $this->assertSame(['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'], array_column($donnees['points'], 'jour_semaine'));

        $this->assertSame([851, 1586, 2657, null, null, null, null], array_column($donnees['points'], 'nouveaux'));
        $this->assertSame([615, 602, 707, 631, 692, 611, 639], array_column($donnees['points'], 'nouveaux_precedent'));
        // Variation en % sur chaque point ; null pour les jours pas encore disponibles.
        $variations = array_column($donnees['points'], 'variation');
        $this->assertEqualsWithDelta(38.4, $variations[0], 0.0001);
        $this->assertEqualsWithDelta(163.5, $variations[1], 0.0001);
        $this->assertEqualsWithDelta(275.8, $variations[2], 0.0001);
        $this->assertSame([null, null, null, null], array_slice($variations, 3));
        $this->assertStringContainsString('ne prouve pas', $donnees['avertissement']);

        // Une autre date de référence change les deux semaines ; le filtre d'offre s'applique.
        $avant = $this->getJson($this->api('semaines', ['fin' => '2026-12-20']))->assertOk()->json();
        $this->assertSame('2026-12-14', $avant['courante']['debut']);
        $this->assertSame([615, 602, 707, 631, 692, 611, 639], array_column($avant['points'], 'nouveaux'));
        $this->assertSame(array_fill(0, 7, null), array_column($avant['points'], 'nouveaux_precedent'));

        $daily = $this->getJson($this->api('semaines', ['offre' => 'Daily']))->assertOk()->json();
        $this->assertSame('Daily', $daily['offre']);
        $this->assertSame([null, null, 2649, null, null, null, null], array_column($daily['points'], 'nouveaux'));
    }

    // ------------------------------------------------------------------
    // Bloc 10 : nouveaux abonnés par heure
    // ------------------------------------------------------------------

    public function test_nouveaux_abonnes_par_heure_et_dates_de_communication(): void
    {
        $this->chargerSection8();
        $this->chargerHeures();
        $this->actingAs($this->compte('ooredoo'));

        $donnees = $this->getJson($this->api('heures', ['debut' => '2026-12-21', 'fin' => '2026-12-23']))
            ->assertOk()->json();

        $this->assertSame(['2026-12-21', '2026-12-22', '2026-12-23'], array_column($donnees['courante'], 'jour'));
        $this->assertSame(['2026-12-18', '2026-12-19', '2026-12-20'], array_column($donnees['precedents'], 'jour'));

        $le23 = $donnees['courante'][2];
        $this->assertTrue($le23['disponible']);
        $this->assertCount(24, $le23['heures']);
        $this->assertSame(300, $le23['heures'][15]);
        $this->assertSame(500, $le23['heures'][16]);
        // Jour enregistré : une heure sans abonné vaut 0.
        $this->assertSame(0, $le23['heures'][3]);
        $this->assertSame(100, $donnees['courante'][1]['heures'][10]);
        $this->assertSame(array_fill(0, 24, 0), $donnees['precedents'][0]['heures']);

        // Repères connus : vidéo 2 dans la période, vidéo 1 dans la période précédente.
        $this->assertSame([
            ['date' => '2026-12-18', 'heure' => '15:00', 'libelle' => 'Vidéo 1', 'serie' => 'precedente', 'index_jour' => 0, 'index_heure' => 15],
            ['date' => '2026-12-21', 'heure' => '18:00', 'libelle' => 'Vidéo 2', 'serie' => 'courante', 'index_jour' => 0, 'index_heure' => 18],
        ], array_map(static fn (array $c): array => array_diff_key($c, ['id' => true]), $donnees['communications']));
        $this->assertStringContainsString('ne prouve pas', $donnees['avertissement']);

        // Un jour non enregistré vaut 24 fois null, jamais 0.
        $ancien = $this->getJson($this->api('heures', ['debut' => '2026-12-13', 'fin' => '2026-12-14']))->assertOk()->json();
        $this->assertFalse($ancien['courante'][0]['disponible']);
        $this->assertSame(array_fill(0, 24, null), $ancien['courante'][0]['heures']);
        $this->assertTrue($ancien['courante'][1]['disponible']);
        $this->assertSame([], $ancien['communications']);

        // Filtre d'offre : Daily n'est enregistré que le 23.
        $daily = $this->getJson($this->api('heures', ['debut' => '2026-12-22', 'fin' => '2026-12-23', 'offre' => 'Daily']))
            ->assertOk()->json();
        $this->assertFalse($daily['courante'][0]['disponible']);
        $this->assertSame(290, $daily['courante'][1]['heures'][15]);
        $this->assertSame(0, $daily['courante'][1]['heures'][16]);
    }

    // ------------------------------------------------------------------
    // Bloc 11 : conversion après essai
    // ------------------------------------------------------------------

    public function test_conversion_apres_essai_par_jour_d_inscription(): void
    {
        $this->chargerSection8();
        $this->chargerConversion();
        $this->actingAs($this->compte('ooredoo'));
        $attendu = $this->section8()['attendus']['conversion'];

        $donnees = $this->getJson($this->api('conversion', ['debut' => $attendu['debut'], 'fin' => $attendu['fin']]))
            ->assertOk()->json();

        // Section 8 : 1 795 facturés sur 6 239 inscrits, soit 28,8 %.
        $this->assertSame($attendu['inscrits'], $donnees['total']['inscrits']);
        $this->assertSame($attendu['factures_7j'], $donnees['total']['factures_7j']);
        $this->assertEqualsWithDelta($attendu['taux'], $donnees['total']['taux'], 0.0001);
        $this->assertSame(9, $donnees['total']['jours']);
        $this->assertSame(array_fill(0, 9, 'disponible'), array_column($donnees['jours'], 'statut'));
        $this->assertEqualsWithDelta(28.8, $donnees['jours'][0]['taux'], 0.0001);
        $this->assertSame(7, $donnees['fenetre_jours']);
        $this->assertSame(8, $donnees['maturite_jours']);
        // Période précédente (28/11 au 6/12) non enregistrée.
        $this->assertFalse($donnees['comparaison']['comparable']);
        $this->assertNull($donnees['precedent']['taux']);
        $this->assertNull($donnees['variation']);

        // Période par défaut (17 au 23/12) : tous les jours sont encore en observation.
        $recents = $this->getJson($this->api('conversion'))->assertOk()->json();
        $this->assertSame(array_fill(0, 7, 'en_observation'), array_column($recents['jours'], 'statut'));
        $this->assertSame(array_fill(0, 7, null), array_column($recents['jours'], 'taux'));
        $this->assertSame(array_fill(0, 7, null), array_column($recents['jours'], 'factures_7j'));
        $this->assertSame(2657, $recents['jours'][6]['inscrits']);
        $this->assertSame('2026-12-31', $recents['jours'][6]['disponible_le']);
        $this->assertSame(['inscrits' => null, 'factures_7j' => null, 'taux' => null, 'jours' => 0], $recents['total']);
        // Période précédente (10 au 16/12) : le 16 est mûr mais pas enregistré.
        $this->assertSame('indisponible', $recents['jours_precedents'][6]['statut']);
        $this->assertSame('disponible', $recents['jours_precedents'][5]['statut']);
        $this->assertFalse($recents['comparaison']['comparable']);

        // Deux périodes entièrement enregistrées : comparaison en points.
        $compare = $this->getJson($this->api('conversion', ['debut' => '2026-12-12', 'fin' => '2026-12-15']))->assertOk()->json();
        $this->assertTrue($compare['comparaison']['comparable']);
        $this->assertSame(716 + 706 + 615 + 602, $compare['total']['inscrits']);
        $this->assertSame(731 + 705 + 698 + 724, $compare['precedent']['inscrits']);
        $this->assertSame(210 + 203 + 201 + 208, $compare['precedent']['factures_7j']);
        $this->assertEqualsWithDelta(28.8, $compare['total']['taux'], 0.0001);
        $this->assertEqualsWithDelta(28.8, $compare['precedent']['taux'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $compare['variation'], 0.0001);

        // Filtre d'offre.
        $daily = $this->getJson($this->api('conversion', ['debut' => '2026-12-14', 'fin' => '2026-12-15', 'offre' => 'Daily']))
            ->assertOk()->json();
        $this->assertSame(['disponible', 'indisponible'], array_column($daily['jours'], 'statut'));
        $this->assertSame(600, $daily['total']['inscrits']);
        $this->assertEqualsWithDelta(25.0, $daily['total']['taux'], 0.0001);
        $this->assertNull($daily['jours'][1]['inscrits']);
    }

    // ------------------------------------------------------------------
    // Validation des filtres
    // ------------------------------------------------------------------

    /**
     * @dataProvider filtresInvalides
     */
    public function test_les_filtres_invalides_sont_refuses_en_francais(string $chemin, array $parametres, string $champ, string $extrait): void
    {
        $this->chargerSection8();
        $this->actingAs($this->compte('ooredoo'));

        $reponse = $this->getJson($this->api($chemin, $parametres))->assertStatus(422);

        $reponse->assertJsonStructure(['message', 'errors' => [$champ]]);
        $this->assertStringContainsString($extrait, $reponse->json('errors.'.$champ.'.0'));
        $this->assertSame($reponse->json('errors.'.$champ.'.0'), $reponse->json('message'));
    }

    public static function filtresInvalides(): array
    {
        return [
            'date mal formée' => ['synthese', ['debut' => '23/12/2026', 'fin' => '2026-12-23'], 'debut', 'AAAA-MM-JJ'],
            'date inexistante' => ['synthese', ['debut' => '2026-12-01', 'fin' => '2026-02-30'], 'fin', 'AAAA-MM-JJ'],
            'fin aujourd\'hui' => ['synthese', ['debut' => '2026-12-20', 'fin' => '2026-12-24'], 'fin', 'hier (23/12/2026)'],
            'début avant l\'historique' => ['synthese', ['debut' => '2025-12-31', 'fin' => '2026-01-05'], 'debut', '01/01/2026'],
            'début après la fin' => ['synthese', ['debut' => '2026-12-20', 'fin' => '2026-12-10'], 'debut', 'antérieure ou égale'],
            'une seule date' => ['synthese', ['debut' => '2026-12-20'], 'fin', 'la date de début et la date de fin'],
            'date en tableau' => ['synthese', ['debut' => ['x'], 'fin' => '2026-12-20'], 'debut', 'AAAA-MM-JJ'],
            'raccourci inconnu' => ['synthese', ['raccourci' => 'annee'], 'raccourci', 'hier, 7j, 30j, mois, depuis_octobre'],
            'offre inconnue' => ['synthese', ['offre' => 'Yearly'], 'offre', 'Toutes, Daily, Weekly, Monthly'],
            'heures : offre inconnue' => ['heures', ['offre' => 'x'], 'offre', 'Offre inconnue'],
            'heures : fin aujourd\'hui' => ['heures', ['debut' => '2026-12-24', 'fin' => '2026-12-24'], 'fin', 'hier'],
            'conversion : date mal formée' => ['conversion', ['debut' => 'hier', 'fin' => '2026-12-20'], 'debut', 'AAAA-MM-JJ'],
            'semaines : date mal formée' => ['semaines', ['fin' => '2026-13-01'], 'fin', 'AAAA-MM-JJ'],
            'semaines : fin aujourd\'hui' => ['semaines', ['fin' => '2026-12-24'], 'fin', 'hier (23/12/2026)'],
            'semaines : avant l\'historique' => ['semaines', ['fin' => '2025-06-01'], 'fin', '01/01/2026'],
            'usage : fin aujourd\'hui' => ['usage', ['debut' => '2026-12-01', 'fin' => '2026-12-24'], 'fin', 'hier'],
            'migration : début après la fin' => ['migration', ['debut' => '2026-12-23', 'fin' => '2026-12-22'], 'debut', 'antérieure ou égale'],
            'matin : heure invalide' => ['prelevements-matin', ['heure' => '25:00'], 'heure', 'HH:MM'],
            'matin : offre inconnue' => ['prelevements-matin', ['offre' => 'Annual'], 'offre', 'Offre inconnue'],
        ];
    }

    // ------------------------------------------------------------------
    // Cache du navigateur
    // ------------------------------------------------------------------

    public function test_les_reponses_sont_privees_et_revalidees(): void
    {
        $this->chargerSection8();
        $this->actingAs($this->compte('ooredoo'));
        $adresse = $this->api('synthese', ['debut' => '2026-12-23', 'fin' => '2026-12-23']);

        $reponse = $this->getJson($adresse)->assertOk();
        $cache = (string) $reponse->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cache);
        $this->assertStringContainsString('no-cache', $cache);
        $this->assertStringNotContainsString('public', $cache);
        $etag = $reponse->headers->get('ETag');
        $this->assertNotEmpty($etag);

        // Même contenu : 304 sans corps. Les chiffres changent : nouvelle réponse complète.
        $this->getJson($adresse, ['If-None-Match' => $etag])->assertStatus(304);
        DB::table('op_kpi_jour')->where('jour', '2026-12-23')->where('offre', 'Toutes')->update(['nouveaux' => 2658]);
        $this->getJson($adresse, ['If-None-Match' => $etag])->assertOk()->assertJsonPath('detail.jours.0.nouveaux', 2658);
    }
}
