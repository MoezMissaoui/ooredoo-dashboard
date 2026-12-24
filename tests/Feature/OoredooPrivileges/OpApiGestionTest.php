<?php

namespace Tests\Feature\OoredooPrivileges;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Vue enregistrée de chaque compte et réglages réservés aux administrateurs Club Privilèges :
 * seuils d'alerte, dates de communication, masquage des revenus par compte.
 */
class OpApiGestionTest extends OpApiTestCase
{
    // ------------------------------------------------------------------
    // Lecture seule
    // ------------------------------------------------------------------

    /**
     * @dataProvider actionsDeGestion
     */
    public function test_les_reglages_sont_interdits_aux_comptes_en_lecture_seule(string $methode, string $chemin, array $corps): void
    {
        $cible = $this->compte('ooredoo');
        $communication = DB::table('op_communications')->insertGetId([
            'date' => '2026-12-18', 'heure' => '15:00:00', 'libelle' => 'Repère', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $chemin = str_replace(['{id}', '{user}'], [(string) $communication, (string) $cible->id], $chemin);

        foreach (['ooredoo', 'operateur_timwe'] as $profil) {
            $reponse = $this->actingAs($this->compte($profil))->json($methode, $this->api($chemin), $corps);
            $reponse->assertStatus(403);
            $this->assertStringContainsString('lecture seule', $reponse->json('message'));
        }
        // Un compte sans accès au dashboard reçoit le refus général, pas celui de la lecture seule.
        $this->actingAs($this->compte('autre'))->json($methode, $this->api($chemin), $corps)->assertStatus(403);

        // Rien n'a été modifié.
        $this->assertSame(0, DB::table('op_parametres')->count());
        $this->assertSame(1, DB::table('op_communications')->where('libelle', 'Repère')->count());
        $this->assertFalse($cible->fresh()->opRevenusMasques());
    }

    public static function actionsDeGestion(): array
    {
        return [
            'lire les réglages' => ['GET', 'parametres', []],
            'modifier les seuils' => ['PUT', 'parametres/seuils', ['seuils' => ['nouveaux' => ['seuil' => 50]]]],
            'rétablir les seuils' => ['DELETE', 'parametres/seuils', []],
            'ajouter une date' => ['POST', 'communications', ['date' => '2026-12-22', 'heure' => '10:00', 'libelle' => 'X']],
            'modifier une date' => ['PUT', 'communications/{id}', ['libelle' => 'Y']],
            'supprimer une date' => ['DELETE', 'communications/{id}', []],
            'lister les comptes' => ['GET', 'utilisateurs', []],
            'masquer les revenus' => ['PUT', 'utilisateurs/{user}/revenus', ['masquer' => true]],
        ];
    }

    // ------------------------------------------------------------------
    // Seuils d'alerte
    // ------------------------------------------------------------------

    public function test_un_administrateur_modifie_puis_retablit_les_seuils(): void
    {
        $this->chargerSection8();
        $admin = $this->compte('admin_cp');
        $this->actingAs($admin);

        $depart = $this->getJson($this->api('parametres'))->assertOk()->json();
        $this->assertFalse($depart['seuils_personnalises']);
        $this->assertSame($depart['seuils_par_defaut'], $depart['seuils']);
        $this->assertSame(['facturations', 'taux_facturation', 'actifs', 'nouveaux', 'desabonnes'], array_keys($depart['seuils']));
        $this->assertSame(['sens' => 'baisse', 'seuil' => 20, 'unite' => 'pct', 'niveau' => 'surveiller'], $depart['seuils']['nouveaux']);
        $this->assertSame(['hausse', 'baisse'], array_values(array_intersect(['hausse', 'baisse'], $depart['options']['sens'])));
        $this->assertSame(['alerte', 'surveiller'], array_column($depart['options']['niveaux'], 'code'));
        $this->assertSame(array_keys($depart['seuils']), array_column($depart['indicateurs'], 'cle'));
        $this->assertSame(['Vidéo 1', 'Vidéo 2'], array_column($depart['communications'], 'libelle'));
        $this->assertStringContainsString('no-store', (string) $this->getJson($this->api('parametres'))->headers->get('Cache-Control'));

        // Modification partielle : seuls les champs envoyés changent.
        $apres = $this->putJson($this->api('parametres/seuils'), [
            'seuils' => ['facturations' => ['seuil' => 30], 'desabonnes' => ['seuil' => 40, 'niveau' => 'alerte']],
        ])->assertOk()->json();

        $this->assertTrue($apres['seuils_personnalises']);
        $this->assertSame(['sens' => 'baisse', 'seuil' => 30, 'unite' => 'pct', 'niveau' => 'alerte'], $apres['seuils']['facturations']);
        $this->assertSame(['sens' => 'hausse', 'seuil' => 40, 'unite' => 'pct', 'niveau' => 'alerte'], $apres['seuils']['desabonnes']);
        $this->assertSame($depart['seuils']['nouveaux'], $apres['seuils']['nouveaux']);
        $this->assertSame('Baisse de plus de 30 %', $this->parCle($apres['indicateurs'], 'cle', 'facturations')['regle']);
        $this->assertSame($admin->id, (int) DB::table('op_parametres')->where('cle', 'seuils')->value('updated_by'));

        // Effet immédiat sur les statuts : −23,9 % de facturations n'est plus une alerte.
        $synthese = $this->getJson($this->api('synthese', ['debut' => '2026-12-23', 'fin' => '2026-12-23']))->assertOk()->json();
        $this->assertSame(['taux_facturation'], array_column($synthese['alertes'], 'indicateur'));

        // Retour aux seuils du cahier des charges.
        $retablis = $this->deleteJson($this->api('parametres/seuils'))->assertOk()->json();
        $this->assertFalse($retablis['seuils_personnalises']);
        $this->assertSame($depart['seuils'], $retablis['seuils']);
        $this->assertCount(2, $this->getJson($this->api('synthese', ['debut' => '2026-12-23', 'fin' => '2026-12-23']))->json('alertes'));
    }

    /**
     * @dataProvider seuilsInvalides
     */
    public function test_les_seuils_invalides_sont_refuses(array $corps, string $champ, string $extrait): void
    {
        $this->actingAs($this->compte('super_admin'));

        $reponse = $this->putJson($this->api('parametres/seuils'), $corps)->assertStatus(422);

        $this->assertStringContainsString($extrait, $reponse->json('errors')[$champ][0]);
        $this->assertSame(0, DB::table('op_parametres')->count());
    }

    public static function seuilsInvalides(): array
    {
        return [
            'corps vide' => [[], 'seuils', 'Aucun seuil'],
            'seuils vide' => [['seuils' => []], 'seuils', 'Aucun seuil'],
            'seuils non structuré' => [['seuils' => 'x'], 'seuils', 'Aucun seuil'],
            'indicateur inconnu' => [['seuils' => ['revenu' => ['seuil' => 5]]], 'seuils', 'Indicateur inconnu'],
            'seuil négatif' => [['seuils' => ['nouveaux' => ['seuil' => -5]]], 'nouveaux.seuil', 'compris entre 0 et'],
            'seuil non numérique' => [['seuils' => ['nouveaux' => ['seuil' => 'beaucoup']]], 'nouveaux.seuil', 'nombre'],
            'sens inconnu' => [['seuils' => ['actifs' => ['sens' => 'stable']]], 'actifs.sens', '« baisse » ou « hausse »'],
            'niveau inconnu' => [['seuils' => ['actifs' => ['niveau' => 'critique']]], 'actifs.niveau', '« alerte » ou « surveiller »'],
        ];
    }

    // ------------------------------------------------------------------
    // Dates de communication
    // ------------------------------------------------------------------

    public function test_un_administrateur_ajoute_modifie_et_supprime_une_date_de_communication(): void
    {
        $this->chargerSection8();
        $this->chargerHeures();
        $admin = $this->compte('super_admin');
        $this->actingAs($admin);

        $creation = $this->postJson($this->api('communications'), [
            'date' => '2026-12-23', 'heure' => '16:00', 'libelle' => '  Migration   Playholding ',
        ])->assertStatus(201)->json();

        $id = $creation['communication']['id'];
        $this->assertSame(['id' => $id, 'date' => '2026-12-23', 'heure' => '16:00', 'libelle' => 'Migration Playholding'], $creation['communication']);
        $this->assertSame(['Vidéo 1', 'Vidéo 2', 'Migration Playholding'], array_column($creation['communications'], 'libelle'));
        $this->assertSame($admin->id, (int) DB::table('op_communications')->where('id', $id)->value('created_by'));

        // Le repère apparaît sur le bloc 10, pour tous les comptes.
        $heures = $this->actingAs($this->compte('ooredoo'))
            ->getJson($this->api('heures', ['debut' => '2026-12-23', 'fin' => '2026-12-23']))->assertOk()->json();
        $this->assertSame(
            [['id' => $id, 'date' => '2026-12-23', 'heure' => '16:00', 'libelle' => 'Migration Playholding',
                'serie' => 'courante', 'index_jour' => 0, 'index_heure' => 16]],
            $heures['communications']
        );

        // Modification partielle.
        $this->actingAs($admin);
        $modifiee = $this->putJson($this->api('communications/'.$id), ['heure' => '17:30'])->assertOk()->json();
        $this->assertSame(['id' => $id, 'date' => '2026-12-23', 'heure' => '17:30', 'libelle' => 'Migration Playholding'], $modifiee['communication']);

        $this->putJson($this->api('communications/'.$id), ['date' => '23/12/2026'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['date']]);
        $this->putJson($this->api('communications/999999'), ['heure' => '10:00'])->assertStatus(404);

        // Suppression, puis identifiant devenu inconnu.
        $suppression = $this->deleteJson($this->api('communications/'.$id))->assertOk()->json();
        $this->assertTrue($suppression['supprime']);
        $this->assertSame(['Vidéo 1', 'Vidéo 2'], array_column($suppression['communications'], 'libelle'));
        $this->deleteJson($this->api('communications/'.$id))->assertStatus(404);
        $this->deleteJson($this->api('communications/abc'))->assertStatus(404);
    }

    public function test_une_date_de_communication_invalide_est_refusee(): void
    {
        $this->actingAs($this->compte('super_admin'));
        $avant = DB::table('op_communications')->count();

        $reponse = $this->postJson($this->api('communications'), ['date' => '2026-02-30', 'heure' => '24:00', 'libelle' => ''])
            ->assertStatus(422);

        $this->assertSame(['date', 'heure', 'libelle'], array_keys($reponse->json('errors')));
        $this->assertStringContainsString('AAAA-MM-JJ', $reponse->json('errors.date.0'));
        $this->assertStringContainsString('HH:MM', $reponse->json('errors.heure.0'));
        $this->assertStringContainsString('obligatoire', $reponse->json('errors.libelle.0'));

        $this->postJson($this->api('communications'), ['date' => '2026-12-22', 'heure' => '10:00', 'libelle' => str_repeat('a', 151)])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['libelle']]);
        $this->assertSame($avant, DB::table('op_communications')->count());
    }

    // ------------------------------------------------------------------
    // Comptes et masquage des revenus
    // ------------------------------------------------------------------

    public function test_un_administrateur_masque_puis_reaffiche_les_revenus_d_un_compte(): void
    {
        $this->chargerSection8();
        $admin = $this->compte('super_admin', ['name' => 'Admin Principal']);
        $ooredoo = $this->compte('ooredoo', ['name' => 'Equipe Ooredoo']);
        $this->compteSansRevenus();
        $autre = $this->compte('autre');
        $this->compte('ooredoo', ['status' => 'suspended', 'name' => 'Compte suspendu']);

        $this->actingAs($admin);
        $liste = $this->getJson($this->api('utilisateurs'))->assertOk()->json('utilisateurs');

        // Uniquement les comptes actifs qui ont accès au dashboard.
        $this->assertCount(3, $liste);
        $this->assertNull($this->parCle($liste, 'id', $autre->id));
        $this->assertNull($this->parCle($liste, 'nom', 'Compte suspendu'));
        $ligne = $this->parCle($liste, 'id', $ooredoo->id);
        $this->assertSame([
            'id' => $ooredoo->id, 'nom' => 'Equipe Ooredoo', 'email' => $ooredoo->email, 'role' => 'collaborator',
            'role_libelle' => 'Collaborator', 'plateforme' => 'timwe_ooredoo', 'operateur' => "S'abonner via Timwe",
            'peut_gerer' => false, 'masquer_revenus' => false,
        ], $ligne);
        $this->assertTrue($this->parCle($liste, 'id', $admin->id)['peut_gerer']);
        $this->assertCount(1, array_filter(array_column($liste, 'masquer_revenus')));

        // Masquer : effet immédiat sur les réponses du compte.
        $adresse = $this->api('synthese', ['debut' => '2026-12-23', 'fin' => '2026-12-23']);
        $this->putJson($this->api('utilisateurs/'.$ooredoo->id.'/revenus'), ['masquer' => true])
            ->assertOk()->assertJsonPath('utilisateur.masquer_revenus', true)->assertJsonPath('utilisateur.id', $ooredoo->id);

        $masquee = $this->actingAs($ooredoo->fresh())->getJson($adresse)->assertOk()->json();
        $this->assertTrue($masquee['revenus_masques']);
        $this->assertNull($masquee['detail']['jours'][0]['revenu_tnd']);

        // Réafficher.
        $this->actingAs($admin)->putJson($this->api('utilisateurs/'.$ooredoo->id.'/revenus'), ['masquer' => false])
            ->assertOk()->assertJsonPath('utilisateur.masquer_revenus', false);
        $claire = $this->actingAs($ooredoo->fresh())->getJson($adresse)->assertOk()->json();
        $this->assertFalse($claire['revenus_masques']);
        $this->assertEqualsWithDelta(383.8, $claire['detail']['jours'][0]['revenu_tnd'], 0.0001);
    }

    public function test_le_masquage_exige_une_valeur_explicite_et_un_compte_du_dashboard(): void
    {
        $masque = $this->compteSansRevenus();
        $autre = $this->compte('autre');
        $this->actingAs($this->compte('super_admin'));
        $adresse = $this->api('utilisateurs/'.$masque->id.'/revenus');

        // Une valeur absente ou ambiguë ne réaffiche jamais les revenus.
        foreach ([[], ['masquer' => null], ['masquer' => ''], ['masquer' => 'non'], ['masquer' => ['x']], ['masquer' => 2]] as $corps) {
            $this->putJson($adresse, $corps)->assertStatus(422)->assertJsonStructure(['errors' => ['masquer']]);
            $this->assertTrue($masque->fresh()->opRevenusMasques());
        }

        // Compte sans accès au dashboard, compte inconnu.
        $this->putJson($this->api('utilisateurs/'.$autre->id.'/revenus'), ['masquer' => true])->assertStatus(404);
        $this->putJson($this->api('utilisateurs/999999/revenus'), ['masquer' => true])->assertStatus(404);
        $this->assertFalse($autre->fresh()->opRevenusMasques());
    }

    // ------------------------------------------------------------------
    // Vue enregistrée
    // ------------------------------------------------------------------

    public function test_chaque_compte_enregistre_relit_et_supprime_sa_vue(): void
    {
        $compte = $this->compte('ooredoo', ['preferences' => ['langue' => 'fr']]);
        $voisin = $this->compte('ooredoo');
        $this->actingAs($compte);

        $depart = $this->getJson($this->api('vue'))->assertOk()->json();
        $this->assertNull($depart['vue']);
        $this->assertFalse($depart['personnalisee']);
        $this->assertCount(15, $depart['vue_defaut']['blocs']);
        $this->assertSame(['masques' => [], 'raccourci' => '7j', 'offre' => 'Toutes'], array_diff_key($depart['vue_defaut'], ['blocs' => true]));

        // Ordre choisi : la migration d'abord ; les blocs non cités suivent dans l'ordre d'origine.
        $enregistree = $this->putJson($this->api('vue'), [
            'blocs' => ['migration', 'alertes'], 'masques' => ['categories', 'marchands'], 'raccourci' => '30j', 'offre' => 'Daily',
        ])->assertOk()->json();

        $this->assertTrue($enregistree['personnalisee']);
        $this->assertSame(['migration', 'alertes', 'indicateurs'], array_slice($enregistree['vue']['blocs'], 0, 3));
        $this->assertCount(15, $enregistree['vue']['blocs']);
        $this->assertSame(['marchands', 'categories'], $enregistree['vue']['masques']);
        $this->assertSame('30j', $enregistree['vue']['raccourci']);
        $this->assertSame('Daily', $enregistree['vue']['offre']);

        // Relue telle quelle, y compris dans la page ; les autres préférences du compte sont conservées.
        $this->assertSame($enregistree['vue'], $this->getJson($this->api('vue'))->json('vue'));
        $this->assertSame($enregistree['vue'], $this->get(self::BASE)->viewData('bootstrap')['vue']);
        $this->assertSame('fr', $compte->fresh()->preferences['langue']);

        // Forme {vue: {...}} acceptée ; la vue d'un compte ne touche pas celle d'un autre.
        $this->putJson($this->api('vue'), ['vue' => ['raccourci' => 'hier']])->assertOk()->assertJsonPath('vue.raccourci', 'hier');
        $this->assertNull($this->actingAs($voisin)->getJson($this->api('vue'))->json('vue'));

        // Suppression : retour à la vue par défaut.
        $this->actingAs($compte);
        $supprimee = $this->deleteJson($this->api('vue'))->assertOk()->json();
        $this->assertNull($supprimee['vue']);
        $this->assertFalse($supprimee['personnalisee']);
        $this->assertSame('fr', $compte->fresh()->preferences['langue']);
    }

    /**
     * @dataProvider vuesInvalides
     */
    public function test_une_vue_invalide_est_refusee(array $corps, string $champ, string $extrait): void
    {
        $compte = $this->compte('ooredoo');
        $this->actingAs($compte);

        $reponse = $this->putJson($this->api('vue'), $corps)->assertStatus(422);

        $this->assertStringContainsString($extrait, $reponse->json('errors')[$champ][0]);
        $this->assertNull($this->getJson($this->api('vue'))->json('vue'));
    }

    public static function vuesInvalides(): array
    {
        return [
            'bloc inconnu' => [['blocs' => ['alertes', '<script>']], 'blocs', 'Bloc inconnu'],
            'bloc en double' => [['blocs' => ['alertes', 'alertes']], 'blocs', 'qu\'une fois'],
            'blocs non structurés' => [['blocs' => 'alertes'], 'blocs', 'liste d\'identifiants'],
            'masque inconnu' => [['masques' => ['revenus']], 'masques', 'Bloc inconnu'],
            'raccourci inconnu' => [['raccourci' => 'annee'], 'raccourci', 'Raccourci de période inconnu'],
            'offre inconnue' => [['offre' => 'Yearly'], 'offre', 'Offre inconnue'],
        ];
    }

    public function test_enregistrer_sa_vue_ne_permet_pas_de_reafficher_les_revenus(): void
    {
        $this->chargerSection8();
        $masque = $this->compteSansRevenus();
        $this->actingAs($masque);

        // Tentatives d'écraser le réglage posé par l'administrateur.
        $this->putJson($this->api('vue'), [
            'raccourci' => '30j', 'masquer_revenus' => false, 'ooredoo_privileges' => ['masquer_revenus' => false],
            'vue' => ['raccourci' => '30j', 'masquer_revenus' => false],
        ])->assertOk();
        $this->deleteJson($this->api('vue'))->assertOk();
        $this->putJson($this->api('vue'), ['offre' => 'Daily'])->assertOk();

        /** @var User $relu */
        $relu = $masque->fresh();
        $this->assertTrue($relu->opRevenusMasques());
        $this->assertSame(['blocs', 'masques', 'raccourci', 'offre'], array_keys($relu->preferences['ooredoo_privileges']['vue']));
        $this->getJson($this->api('synthese'))->assertOk()->assertJsonPath('revenus_masques', true);
    }

    public function test_une_vue_enregistree_devenue_invalide_est_relue_sans_erreur(): void
    {
        $compte = $this->compte('ooredoo', ['preferences' => ['ooredoo_privileges' => ['vue' => [
            'blocs' => ['migration', 'bloc_supprime', 'alertes'], 'masques' => ['bloc_supprime', 'semaines'],
            'raccourci' => 'trimestre', 'offre' => 'Yearly',
        ]]]]);

        $vue = $this->actingAs($compte)->getJson($this->api('vue'))->assertOk()->json('vue');

        $this->assertSame(['migration', 'alertes', 'indicateurs'], array_slice($vue['blocs'], 0, 3));
        $this->assertCount(15, $vue['blocs']);
        $this->assertSame(['semaines'], $vue['masques']);
        $this->assertSame('7j', $vue['raccourci']);
        $this->assertSame('Toutes', $vue['offre']);
    }
}
