<?php

namespace Tests\Feature\OoredooPrivileges;

use App\Models\Role;
use App\Models\User;
use App\Models\UserOperator;
use Illuminate\Support\Facades\DB;

/**
 * Qui voit la rubrique : super admin, admin Club Privilèges SANS opérateur (équipe interne) et
 * comptes Ooredoo. Un admin rattaché à un autre opérateur n'est pas un responsable produit, quel
 * que soit le nom de cet opérateur et qu'il soit principal ou non ; et aucun compte ne peut se
 * donner lui-même, par la gestion des utilisateurs, le rôle ou l'opérateur qui ouvre la rubrique.
 */
class OpAccesComptesTest extends OpApiTestCase
{
    private const TRACES = ['ooredoo-privileges', 'op-bootstrap', 'op-root', 'data-op-', 'Ooredoo Privilèges'];

    /**
     * @dataProvider adminsDAutresOperateurs
     *
     * @param  list<array{0: string, 1: bool, 2: bool}>  $operateurs  [nom, principal, actif]
     */
    public function test_un_admin_rattache_a_un_autre_operateur_ne_voit_rien(array $operateurs): void
    {
        $this->chargerSection8();
        $compte = $this->admin($operateurs);

        $this->assertFalse($compte->canAccessOoredooPrivileges());
        $this->assertFalse($compte->canManageOoredooPrivileges());

        $this->actingAs($compte);
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString('class="nav-tab', $html);
        foreach (self::TRACES as $trace) {
            $this->assertStringNotContainsString($trace, $html, $trace);
        }

        $this->get(self::BASE)->assertStatus(403);
        foreach ($this->consultations() as $nom => $adresse) {
            $reponse = $this->getJson($adresse);
            $reponse->assertStatus(403);
            $this->assertStringNotContainsString('2657', (string) $reponse->getContent(), $nom);
        }
        $this->getJson($this->api('parametres'))->assertStatus(403);
        $this->getJson($this->api('utilisateurs'))->assertStatus(403);
        $this->putJson($this->api('parametres/seuils'), ['seuils' => ['nouveaux' => ['seuil' => 50]]])->assertStatus(403);
        $this->postJson($this->api('communications'), ['date' => '2026-12-22', 'heure' => '10:00', 'libelle' => 'Test'])
            ->assertStatus(403);
        $cible = $this->compte('ooredoo');
        $this->putJson($this->api('utilisateurs/'.$cible->id.'/revenus'), ['masquer' => true])->assertStatus(403);
        $this->assertFalse($cible->fresh()->opRevenusMasques());
    }

    public static function adminsDAutresOperateurs(): array
    {
        return [
            'opérateur principal Taraji' => [[["S'abonner via Taraji", true, true]]],
            'opérateur principal IZI' => [[["S'abonner via IZI", true, true]]],
            'opérateur principal Solde téléphonique' => [[['Solde téléphonique', true, true]]],
            'opérateur principal inconnu de l\'application' => [[['Opérateur quelconque', true, true]]],
            'Orange non principal' => [[["S'abonner via Orange", false, true]]],
            'TT non principal' => [[["S'abonner via TT", false, true]]],
            'sub-store non principal' => [[['Sofrecom', false, true]]],
            'opérateur désactivé' => [[["S'abonner via Taraji", true, false]]],
            'deux opérateurs, aucun principal' => [[["S'abonner via Orange", false, true], ["S'abonner via Taraji", false, true]]],
        ];
    }

    public function test_un_admin_rattache_a_l_operateur_ooredoo_consulte_sans_regler(): void
    {
        $this->chargerSection8();
        $compte = $this->admin([["S'abonner via Timwe", true, true]]);

        $this->assertTrue($compte->canAccessOoredooPrivileges());
        $this->assertFalse($compte->canManageOoredooPrivileges());

        $this->actingAs($compte);
        $amorce = $this->amorce();
        $this->assertNotNull($amorce);
        $this->assertFalse($amorce['peut_gerer']);
        $this->getJson($this->api('synthese'))->assertOk();
        $this->getJson($this->api('parametres'))->assertStatus(403);
        $this->getJson($this->api('utilisateurs'))->assertStatus(403);
    }

    public function test_seul_l_admin_sans_operateur_est_gestionnaire_dans_la_liste_des_comptes(): void
    {
        $interne = $this->compte('admin_cp');
        $taraji = $this->admin([["S'abonner via Taraji", true, true]]);
        $timwe = $this->admin([["S'abonner via Timwe", true, true]]);

        $this->assertTrue($interne->canAccessOoredooPrivileges());
        $this->assertTrue($interne->canManageOoredooPrivileges());

        $liste = $this->actingAs($this->compte('super_admin'))
            ->getJson($this->api('utilisateurs'))->assertOk()->json('utilisateurs');

        $this->assertTrue($this->parCle($liste, 'id', $interne->id)['peut_gerer']);
        $this->assertNull($this->parCle($liste, 'id', $taraji->id));
        $this->assertFalse($this->parCle($liste, 'id', $timwe->id)['peut_gerer']);
    }

    public function test_un_admin_ne_peut_pas_se_donner_l_operateur_qui_ouvre_la_rubrique(): void
    {
        $compte = $this->admin([["S'abonner via Orange", true, true]]);
        $this->actingAs($compte);
        $this->getJson($this->api('synthese'))->assertStatus(403);

        foreach ([["S'abonner via Orange", "S'abonner via Timwe"], ['Ooredoo'], ["n'importe quoi"]] as $operateurs) {
            $this->from('/admin/users/'.$compte->id.'/edit')
                ->put('/admin/users/'.$compte->id, $this->formulaire($compte, ['operators' => $operateurs]))
                ->assertSessionHasErrors();

            $apres = $compte->fresh();
            $this->assertSame(["S'abonner via Orange"], $apres->operators()->pluck('operator_name')->all());
            $this->assertFalse($apres->canAccessOoredooPrivileges());
            $this->assertFalse($apres->canManageOoredooPrivileges());
        }

        $this->actingAs($compte->fresh())->getJson($this->api('synthese'))->assertStatus(403);
    }

    public function test_un_admin_ne_peut_pas_changer_son_propre_role(): void
    {
        $compte = $this->admin([["S'abonner via Orange", true, true]]);
        $superAdmin = Role::query()->firstOrCreate(['name' => 'super_admin'], ['display_name' => 'Super admin']);

        $this->actingAs($compte)
            ->put('/admin/users/'.$compte->id, $this->formulaire($compte, ['role_id' => $superAdmin->id, 'first_name' => 'Nouveau']))
            ->assertRedirect();

        $apres = $compte->fresh();
        $this->assertTrue($apres->isAdmin());
        $this->assertFalse($apres->isSuperAdmin());
        $this->assertSame('Nouveau', $apres->first_name); // le reste de la fiche est bien enregistré
        $this->assertFalse($apres->canAccessOoredooPrivileges());
        $this->actingAs($apres)->getJson($this->api('synthese'))->assertStatus(403);
    }

    public function test_un_admin_ne_peut_ni_promouvoir_un_collaborateur_ni_lui_donner_un_autre_operateur(): void
    {
        $admin = $this->admin([["S'abonner via Orange", true, true]]);
        $collaborateur = $this->compte('autre'); // collaborateur « S'abonner via Orange »
        $roleAdmin = Role::query()->where('name', 'admin')->firstOrFail();
        $superAdmin = Role::query()->firstOrCreate(['name' => 'super_admin'], ['display_name' => 'Super admin']);
        $this->actingAs($admin);

        foreach ([$roleAdmin->id, $superAdmin->id] as $role) {
            $this->put('/admin/users/'.$collaborateur->id, $this->formulaire($collaborateur, ['role_id' => $role]))
                ->assertSessionHas('error');
            $this->assertTrue($collaborateur->fresh()->isCollaborator());
        }

        $this->put('/admin/users/'.$collaborateur->id, $this->formulaire($collaborateur, ['operators' => ["S'abonner via Timwe"]]))
            ->assertSessionHasErrors();
        $this->assertSame(["S'abonner via Orange"], $collaborateur->fresh()->operators()->pluck('operator_name')->all());
        $this->assertFalse($collaborateur->fresh()->canAccessOoredooPrivileges());

        // La modification ordinaire d'un collaborateur reste possible.
        $this->put('/admin/users/'.$collaborateur->id, $this->formulaire($collaborateur, ['first_name' => 'Renommé']))
            ->assertSessionHas('success');
        $this->assertSame('Renommé', $collaborateur->fresh()->first_name);
    }

    public function test_un_admin_ne_peut_pas_creer_un_compte_avec_un_operateur_qui_n_est_pas_le_sien(): void
    {
        $admin = $this->admin([["S'abonner via TT", true, true]]);
        $collaborateur = Role::query()->firstOrCreate(['name' => 'collaborator'], ['display_name' => 'Collaborateur']);
        $this->actingAs($admin);

        $fiche = [
            'first_name' => 'Jean', 'last_name' => 'Essai', 'email' => 'jean.essai@exemple.test',
            'password' => 'secret-de-test', 'password_confirmation' => 'secret-de-test',
            'role_id' => $collaborateur->id, 'operators' => ["S'abonner via Timwe"],
        ];
        $this->post('/admin/users', $fiche)->assertSessionHasErrors();
        $this->assertNull(User::query()->where('email', 'jean.essai@exemple.test')->first());

        // Avec son propre opérateur, la création reste possible.
        $this->post('/admin/users', ['operators' => ["S'abonner via TT"]] + $fiche)->assertSessionHas('success');
        $cree = User::query()->where('email', 'jean.essai@exemple.test')->firstOrFail();
        $this->assertSame(["S'abonner via TT"], $cree->operators()->pluck('operator_name')->all());
        $this->assertFalse($cree->canAccessOoredooPrivileges());
    }

    public function test_un_super_admin_attribue_librement_roles_et_operateurs(): void
    {
        $collaborateur = $this->compte('autre');
        $roleAdmin = Role::query()->firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin']);

        $this->actingAs($this->compte('super_admin'))
            ->put('/admin/users/'.$collaborateur->id, $this->formulaire($collaborateur, [
                'role_id' => $roleAdmin->id, 'operators' => ["S'abonner via Timwe"],
            ]))
            ->assertSessionHas('success');

        $apres = $collaborateur->fresh();
        $this->assertTrue($apres->isAdmin());
        $this->assertTrue($apres->canAccessOoredooPrivileges());
        $this->assertFalse($apres->canManageOoredooPrivileges());
    }

    // ------------------------------------------------------------------

    /**
     * Admin de la plateforme Club Privilèges avec les opérateurs donnés.
     *
     * @param  list<array{0: string, 1: bool, 2: bool}>  $operateurs  [nom, principal, actif]
     */
    private function admin(array $operateurs): User
    {
        $compte = $this->compte('admin_cp');
        foreach ($operateurs as [$nom, $principal, $actif]) {
            UserOperator::query()->create([
                'user_id' => $compte->getKey(), 'operator_name' => $nom, 'is_primary' => $principal, 'is_active' => $actif,
            ]);
        }
        // Les sub-stores connus de l'application, sans lire les tables de l'ancien tableau de bord.
        cache()->put(\App\Services\SubStoreService::CACHE_KEY, ['Sofrecom'], 60);

        return $compte->fresh();
    }

    /**
     * Champs du formulaire de modification d'un compte, tels que la page les envoie.
     *
     * @param  array<string, mixed>  $champs
     * @return array<string, mixed>
     */
    private function formulaire(User $compte, array $champs = []): array
    {
        return $champs + [
            'first_name' => 'Prénom', 'last_name' => 'Nom', 'email' => $compte->email,
            'role_id' => $compte->role_id, 'status' => 'active',
            'operators' => DB::table('user_operators')->where('user_id', $compte->id)->pluck('operator_name')->all(),
        ];
    }
}
