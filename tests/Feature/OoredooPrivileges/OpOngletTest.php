<?php

namespace Tests\Feature\OoredooPrivileges;

/**
 * Intégration de la rubrique « Ooredoo Privilèges » dans le tableau de bord existant (/dashboard) :
 * l'onglet, son contenu, ses fichiers et son objet de départ n'existent que pour les comptes
 * autorisés ; les réglages, que pour ceux qui peuvent les modifier.
 */
class OpOngletTest extends OpApiTestCase
{
    /** Tout ce qui trahirait la rubrique dans la page d'un compte non autorisé. */
    private const TRACES = [
        'ooredoo-privileges', 'op-bootstrap', 'op-tab-active', 'op-root', 'data-op-', 'Ooredoo Privilèges', 'html2canvas',
    ];

    /** Blocs de la rubrique, dans l'ordre du cahier des charges. */
    private const BLOCS = [
        'alertes', 'indicateurs', 'autres_chiffres', 'semaines', 'detail_jours', 'revenus_offres', 'actifs_offres',
        'taux_facturation', 'nouveaux_desabonnes', 'nouveaux_heure', 'conversion', 'prelevements_matin', 'marchands',
        'categories', 'migration',
    ];

    /**
     * @dataProvider profilsAutorises
     */
    public function test_le_tableau_de_bord_porte_l_onglet_la_rubrique_et_l_objet_de_depart(string $profil, bool $peutGerer): void
    {
        $this->chargerSection8();
        $compte = $this->compte($profil);
        $this->actingAs($compte);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        // Onglet et contenu, dans la page existante.
        $this->assertStringContainsString('data-tab="ooredoo-privileges"', $html);
        $this->assertStringContainsString("showTab('ooredoo-privileges')", $html);
        $this->assertSame(1, substr_count($html, '<div id="ooredoo-privileges" class="tab-content">'));
        $this->assertMatchesRegularExpression('/<section class="op-root" id="op-root" lang="fr"/', $html);
        // L'onglet n'est pas l'onglet ouvert par défaut : rien n'est chargé avant son ouverture.
        $this->assertStringNotContainsString('<div id="ooredoo-privileges" class="tab-content active">', $html);

        // Fichiers de la rubrique, avec leur version ; html2canvas n'est chargé qu'à l'export en image.
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="[^"]*/css/ooredoo-privileges\.css\?v=\d+"#', $html);
        $this->assertMatchesRegularExpression('#<script defer src="[^"]*/js/ooredoo-privileges\.js\?v=\d+"#', $html);
        $this->assertDoesNotMatchRegularExpression('#<script[^>]+html2canvas#', $html);
        $this->assertMatchesRegularExpression('#data-op-html2canvas="[^"]*/vendor/html2canvas/html2canvas\.min\.js\?v=\d+"#', $html);

        // Les 15 blocs, numérotés, dans l'ordre.
        preg_match_all('/data-op-bloc="([a-z_]+)"/', $html, $blocs);
        $this->assertSame(self::BLOCS, $blocs[1]);

        // Objet de départ.
        $amorce = $this->amorce($html);
        $this->assertNotNull($amorce);
        $this->assertSame($peutGerer, $amorce['peut_gerer']);
        $this->assertSame(! $peutGerer, $amorce['lecture_seule']);
        $this->assertSame('ooredoo-privileges', $amorce['onglet']);
        $this->assertSame(self::ONGLET, $amorce['urls']['page']);
        $this->assertSame('/dashboard', $amorce['urls']['dashboard']);
        $this->assertSame('/ooredoo-privileges/api/synthese', $amorce['urls']['synthese']);

        // Réglages : balisage et adresses pour les seuls comptes qui peuvent les modifier.
        $marques = ['id="op-reglages"', 'id="op-btn-reglages"', 'op-seuils-corps', 'op-comptes-corps',
            '/api/parametres', '/api/communications', '/api/utilisateurs', 'Réglages'];
        foreach ($marques as $marque) {
            $peutGerer
                ? $this->assertStringContainsString($marque, $html, $marque)
                : $this->assertStringNotContainsString($marque, $html, $marque);
        }
        foreach (['parametres', 'seuils', 'communications', 'utilisateurs'] as $cle) {
            $this->assertSame($peutGerer, $amorce['urls'][$cle] !== null, $cle);
        }
        $this->assertStringContainsString($peutGerer ? 'lecture et réglages' : 'lecture seule', $html);
    }

    public static function profilsAutorises(): array
    {
        return [
            'super admin' => ['super_admin', true],
            'admin Club Privilèges' => ['admin_cp', true],
            'équipe Ooredoo' => ['ooredoo', false],
        ];
    }

    /**
     * @dataProvider profilsRefuses
     */
    public function test_les_autres_comptes_ne_recoivent_ni_onglet_ni_balisage_ni_donnees(string $profil): void
    {
        $this->chargerSection8();
        $this->actingAs($this->compte($profil));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString('class="nav-tab', $html); // c'est bien le tableau de bord
        foreach (self::TRACES as $trace) {
            $this->assertStringNotContainsString($trace, $html, $trace);
        }
        $this->assertNull($this->amorce($html));

        // Le lien direct n'y change rien, et l'ancienne adresse reste refusée.
        $direct = (string) $this->get(self::ONGLET)->assertOk()->getContent();
        foreach (self::TRACES as $trace) {
            $this->assertStringNotContainsString($trace, $direct, $trace);
        }
        $this->get(self::BASE)->assertStatus(403);
        $this->getJson($this->api('synthese'))->assertStatus(403);
    }

    public static function profilsRefuses(): array
    {
        return [
            'collaborateur d\'un autre opérateur' => ['autre'],
            'admin d\'un autre opérateur' => ['admin_autre'],
        ];
    }

    public function test_l_ancienne_adresse_renvoie_les_comptes_autorises_vers_l_onglet(): void
    {
        $this->get(self::BASE)->assertRedirect(route('auth.login'));

        foreach (['super_admin', 'admin_cp', 'ooredoo', 'operateur_timwe'] as $profil) {
            $reponse = $this->actingAs($this->compte($profil))->get(self::BASE);
            $reponse->assertStatus(302)->assertRedirect(self::ONGLET);
            $this->assertStringContainsString('no-store', (string) $reponse->headers->get('Cache-Control'), $profil);
        }

        // Le lien direct affiche le tableau de bord avec la rubrique.
        $html = (string) $this->get(self::ONGLET)->assertOk()->getContent();
        $this->assertStringContainsString('<div id="ooredoo-privileges" class="tab-content">', $html);
        $this->assertNotNull($this->amorce($html));
    }

    public function test_un_compte_en_lecture_seule_est_refuse_sur_les_adresses_de_reglages(): void
    {
        $this->actingAs($this->compte('ooredoo'));
        $cible = $this->compte('ooredoo');

        $this->getJson($this->api('parametres'))->assertStatus(403);
        $this->putJson($this->api('parametres/seuils'), ['seuils' => []])->assertStatus(403);
        $this->deleteJson($this->api('parametres/seuils'))->assertStatus(403);
        $this->postJson($this->api('communications'), ['date' => '2026-12-22', 'heure' => '10:00', 'libelle' => 'Test'])->assertStatus(403);
        $this->getJson($this->api('utilisateurs'))->assertStatus(403);
        $this->putJson($this->api('utilisateurs/'.$cible->id.'/revenus'), ['masquer' => true])->assertStatus(403);
        $this->assertFalse($cible->fresh()->opRevenusMasques());
    }

    public function test_les_revenus_masques_ne_laissent_aucun_bloc_de_revenus_dans_la_page(): void
    {
        $this->chargerSection8();
        $this->actingAs($this->compteSansRevenus());

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $amorce = $this->amorce($html);

        $this->assertTrue($amorce['revenus_masques']);
        $this->assertStringNotContainsString('data-op-bloc="revenus_offres"', $html);
        $this->assertStringContainsString('data-op-bloc="actifs_offres"', $html);
        preg_match_all('/data-op-bloc="([a-z_]+)"/', $html, $blocs);
        $this->assertCount(14, $blocs[1]);
        // Aucun montant de la section 8 n'est écrit dans la page.
        $this->assertStringNotContainsString('383', $this->rubrique($html));
    }

    public function test_l_objet_de_depart_ne_contient_aucun_identifiant_de_client(): void
    {
        $this->chargerJeuComplet();
        $this->actingAs($this->compte('super_admin'));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $rubrique = $this->rubrique($html);
        $amorce = $this->amorce($html);

        // Ni identifiant ni numéro du jeu d'essai, nulle part dans la rubrique.
        $this->assertDoesNotMatchRegularExpression('/77700\d\d|216\d{8}/', $rubrique);
        // Aucune clé nominative ; la seule personne citée est le compte connecté.
        $cles = [];
        array_walk_recursive($amorce, static function ($valeur, $cle) use (&$cles): void {
            $cles[] = (string) $cle;
        });
        foreach ($cles as $cle) {
            $this->assertDoesNotMatchRegularExpression('/client|msisdn|telephone|phone|email|prenom/i', $cle);
        }
        $this->assertSame(['nom', 'profil'], array_keys($amorce['utilisateur']));
        // Aucun chiffre non plus : les données ne partent qu'à l'ouverture de l'onglet, par l'API.
        foreach (['alertes', 'indicateurs', 'detail', 'series', 'marchands', 'controles'] as $cle) {
            $this->assertArrayNotHasKey($cle, $amorce);
        }
        $this->assertStringNotContainsString('2657', $rubrique);
    }

    public function test_l_objet_de_depart_est_ecrit_sans_balise_exploitable(): void
    {
        $piege = '</script><script>alert("op")</script><!-- & \' -->';
        $this->actingAs($this->compte('ooredoo', ['name' => $piege]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert("op")', $html);
        $this->assertStringNotContainsString($piege, $html);
        $this->assertSame($piege, $this->amorce($html)['utilisateur']['nom']);
        // Un seul bloc de données, un seul script pour la rubrique.
        $this->assertSame(1, substr_count($html, 'id="op-bootstrap"'));
        $this->assertSame(1, substr_count($html, 'js/ooredoo-privileges.js'));
    }

    public function test_la_page_previent_la_rubrique_des_changements_d_onglet(): void
    {
        $this->actingAs($this->compte('ooredoo'));
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString("new CustomEvent('dashboard:tab', { detail: { tab: tabName } })", $html);
        $this->assertStringContainsString("document.body.classList.toggle('op-tab-active', tabName === 'ooredoo-privileges')", $html);
        $this->assertStringContainsString('.nav-tab[data-tab="\' + tabName + \'"]', $html);
    }

    /**
     * Contenu de l'onglet (de son ouverture à l'onglet suivant).
     */
    private function rubrique(string $html): string
    {
        $debut = strpos($html, '<div id="ooredoo-privileges" class="tab-content">');
        $this->assertNotFalse($debut);
        $fin = strpos($html, '<div id="comparison"', $debut);
        $this->assertNotFalse($fin);

        return substr($html, $debut, $fin - $debut);
    }
}
