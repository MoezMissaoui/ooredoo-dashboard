<?php

namespace Tests\Feature\OoredooPrivileges;

use App\Services\OoredooPrivileges\OpDashboardService;
use App\Services\OoredooPrivileges\OpRevenus;
use App\Services\OoredooPrivileges\OpSource;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Support\OpSourceSchema as S;

/**
 * Blocs calculés en direct (12 à 15), masquage des revenus et confidentialité (§9).
 */
class OpApiDirectTest extends OpApiTestCase
{
    // ------------------------------------------------------------------
    // Bloc 12 : prélèvements du matin
    // ------------------------------------------------------------------

    public function test_prelevements_du_matin_compares_a_la_veille_avant_la_meme_heure(): void
    {
        $this->chargerSource();
        $this->actingAs($this->compte('ooredoo'));

        $donnees = $this->getJson($this->api('prelevements-matin', ['heure' => '10:30']))->assertOk()->json();

        $this->assertTrue($donnees['disponible']);
        $this->assertNull($donnees['message']);
        $this->assertSame('2026-12-24', $donnees['aujourdhui']);
        $this->assertSame('2026-12-23', $donnees['veille']);
        $this->assertSame('10:30', $donnees['heure']);
        $this->assertFalse($donnees['heure_plafonnee']);
        $this->assertSame(['veille', 'aujourdhui'], array_column($donnees['lignes'], 'role'));

        [$veille, $jour] = $donnees['lignes'];
        // Veille (TIMWE) : les échecs n'étaient pas enregistrés => null, jamais 0.
        $this->assertSame('2026-12-23', $veille['jour']);
        $this->assertSame(3, $veille['reussis']);
        $this->assertNull($veille['echoues']);
        $this->assertNull($veille['taux_reussite']);
        $this->assertEqualsWithDelta(3.6, $veille['montant_tnd'], 0.0001);
        // Aujourd'hui (Playholding) : 2 réussis sur 8 tentatives.
        $this->assertSame(2, $jour['reussis']);
        $this->assertSame(6, $jour['echoues']);
        $this->assertEqualsWithDelta(3.3, $jour['montant_tnd'], 0.0001);
        $this->assertEqualsWithDelta(25.0, $jour['taux_reussite'], 0.0001);

        $this->assertEqualsWithDelta(-33.3, $donnees['variation']['reussis'], 0.0001);
        $this->assertNull($donnees['variation']['echoues']);
        $this->assertNull($donnees['variation']['taux_reussite']);
        $this->assertStringContainsString('non disponible', $donnees['notes'][0]);
        $this->assertStringContainsString('24/12/2026', $donnees['notes'][0]);
        $this->assertSame('2026-12-24 13:17:00', $donnees['genere_le']);

        // Filtre d'offre.
        $daily = $this->getJson($this->api('prelevements-matin', ['heure' => '10:30', 'offre' => 'Daily']))->assertOk()->json();
        $this->assertSame(2, $daily['lignes'][0]['reussis']);
        $this->assertSame(1, $daily['lignes'][1]['reussis']);
        $this->assertEqualsWithDelta(0.3, $daily['lignes'][1]['montant_tnd'], 0.0001);

        // Sans heure : l'heure actuelle (13 h 17) ; une heure à venir y est ramenée.
        $maintenant = $this->getJson($this->api('prelevements-matin'))->assertOk()->json();
        $this->assertSame('13:17', $maintenant['heure']);
        $this->assertNull($maintenant['heure_demandee']);
        $this->assertSame(4, $maintenant['lignes'][0]['reussis']);
        $this->assertSame(3, $maintenant['lignes'][1]['reussis']);
        $this->assertSame(7, $maintenant['lignes'][1]['echoues']);

        $futur = $this->getJson($this->api('prelevements-matin', ['heure' => '18:00']))->assertOk()->json();
        $this->assertSame('13:17', $futur['heure']);
        $this->assertSame('18:00', $futur['heure_demandee']);
        $this->assertTrue($futur['heure_plafonnee']);
    }

    public function test_un_matin_sans_aucun_prelevement_rend_zero_reussi_et_des_echecs_inconnus(): void
    {
        $this->maintenant('2026-12-20 09:00:00'); // avant Playholding : aucun échec enregistré
        $this->actingAs($this->compte('ooredoo'));

        $donnees = $this->getJson($this->api('prelevements-matin'))->assertOk()->json();

        $this->assertTrue($donnees['disponible']);
        foreach ($donnees['lignes'] as $ligne) {
            $this->assertSame(0, $ligne['reussis']);
            $this->assertNull($ligne['echoues']);
            $this->assertNull($ligne['taux_reussite']);
        }
        $this->assertNull($donnees['variation']['reussis']);
    }

    // ------------------------------------------------------------------
    // Blocs 13 et 14 : marchands, catégories, remises utilisées
    // ------------------------------------------------------------------

    public function test_marchands_categories_et_remises_utilisees(): void
    {
        $this->chargerSource();
        $this->actingAs($this->compte('ooredoo'));

        $donnees = $this->getJson($this->api('usage', ['debut' => '2026-12-17', 'fin' => '2026-12-23']))->assertOk()->json();

        $this->assertTrue($donnees['disponible']);
        $this->assertSame('2026-12-10', $donnees['precedente']['debut']);
        $this->assertTrue($donnees['comparaison']['comparable']);

        // Remises utilisées : 5 (une même offre scannée deux fois le même jour ne compte qu'une fois,
        // un client d'une autre boutique ne compte pas) contre 4.
        $total = $donnees['remises_utilisees'];
        $this->assertSame(5, $total['valeur']);
        $this->assertSame(4, $total['precedent']);
        $this->assertEqualsWithDelta(25.0, $total['variation'], 0.0001);
        $this->assertSame(4, $total['clients']);

        $this->assertSame([1, 2], array_column($donnees['marchands'], 'rang'));
        $this->assertSame(['baguette & baguette', 'zen'], array_map('mb_strtolower', array_column($donnees['marchands'], 'marchand')));
        $this->assertSame([3, 2], array_column($donnees['marchands'], 'remises'));
        $this->assertSame([2, 2], array_column($donnees['marchands'], 'clients'));
        $this->assertSame('Restauration', $donnees['marchands'][0]['categorie']);

        $categories = array_column($donnees['categories'], null, 'categorie');
        $this->assertSame(['Restauration', 'Beauté', 'Loisirs'], array_keys($categories));
        $this->assertSame([3, 3], [$categories['Restauration']['remises'], $categories['Restauration']['precedent']]);
        $this->assertEqualsWithDelta(0.0, $categories['Restauration']['variation'], 0.0001);
        // Rien avant : variation incalculable, null.
        $this->assertSame([2, 0], [$categories['Beauté']['remises'], $categories['Beauté']['precedent']]);
        $this->assertNull($categories['Beauté']['variation']);
        // Plus rien maintenant : un vrai 0.
        $this->assertSame([0, 1], [$categories['Loisirs']['remises'], $categories['Loisirs']['precedent']]);
        $this->assertEqualsWithDelta(-100.0, $categories['Loisirs']['variation'], 0.0001);

        // Le filtre d'offre ne s'applique pas à l'usage : même réponse.
        $avecOffre = $this->getJson($this->api('usage', ['debut' => '2026-12-17', 'fin' => '2026-12-23', 'offre' => 'Daily']))
            ->assertOk()->json();
        $this->assertSame($donnees['marchands'], $avecOffre['marchands']);
        $this->assertSame($donnees['categories'], $avecOffre['categories']);
    }

    public function test_usage_sans_periode_precedente_dans_l_historique(): void
    {
        $this->actingAs($this->compte('ooredoo'));

        // Du 1er au 10 janvier : la période précédente est antérieure au début de l'historique.
        $donnees = $this->getJson($this->api('usage', ['debut' => '2026-01-01', 'fin' => '2026-01-10']))->assertOk()->json();

        $this->assertTrue($donnees['disponible']);
        $this->assertFalse($donnees['comparaison']['comparable']);
        $this->assertSame('Pas de période précédente comparable', $donnees['comparaison']['message']);
        $this->assertSame(0, $donnees['remises_utilisees']['valeur']);
        $this->assertNull($donnees['remises_utilisees']['precedent']);
        $this->assertNull($donnees['remises_utilisees']['variation']);
        $this->assertSame([], $donnees['marchands']);
        $this->assertSame([], $donnees['categories']);
    }

    // ------------------------------------------------------------------
    // Bloc 15 : contrôles de la migration
    // ------------------------------------------------------------------

    public function test_controles_de_la_migration_avec_nombre_et_statut(): void
    {
        $this->chargerSource();
        $this->actingAs($this->compte('ooredoo'));

        $donnees = $this->getJson($this->api('migration', ['debut' => '2026-12-23', 'fin' => '2026-12-23']))->assertOk()->json();

        $this->assertTrue($donnees['disponible']);
        $this->assertSame('2026-12-23 16:00:00', $donnees['migration_le']);
        $this->assertSame(['A', 'B', 'C', 'D', 'E', 'F'], array_column($donnees['controles'], 'code'));
        $this->assertSame([1, 1, 1, 1, 1, 0], array_column($donnees['controles'], 'valeur'));
        $this->assertSame(
            ['a_verifier', 'a_verifier', 'a_verifier', 'a_verifier', 'a_verifier', 'conforme'],
            array_column($donnees['controles'], 'statut')
        );
        $this->assertSame('À vérifier', $donnees['controles'][0]['statut_libelle']);
        foreach ($donnees['controles'] as $controle) {
            $this->assertNotSame('', $controle['libelle']);
        }
        // F porte sur les opérations à partir du 24 : sa requête (§6.7) rend 0 le 23, donc « Conforme »
        // (§4, §8, maquette validée), avec une remarque qui dit à partir de quand il porte.
        $this->assertSame('Conforme', $donnees['controles'][5]['statut_libelle']);
        $this->assertStringContainsString('24/12/2026', $donnees['controles'][5]['note']);
        $this->assertStringContainsString('aucune sur cette période', $donnees['controles'][5]['note']);
        foreach (range(0, 4) as $i) {
            $this->assertNull($donnees['controles'][$i]['note']);
        }
        $this->assertSame(['conformes' => 1, 'a_verifier' => 5, 'indisponibles' => 0], $donnees['resume']);
        $this->assertNull($donnees['message']);

        // Le filtre d'offre ne s'applique pas aux contrôles.
        $avecOffre = $this->getJson($this->api('migration', ['debut' => '2026-12-23', 'fin' => '2026-12-23', 'offre' => 'Monthly']))
            ->assertOk()->json();
        $this->assertSame($donnees['controles'], $avecOffre['controles']);
    }

    public function test_un_controle_sans_anomalie_est_conforme_et_f_detecte_un_passage_par_timwe(): void
    {
        $this->chargerSource();
        $this->maintenant('2026-12-25 09:00:00');
        $this->actingAs($this->compte('ooredoo'));
        $jour = ['debut' => '2026-12-24', 'fin' => '2026-12-24'];

        $donnees = $this->getJson($this->api('migration', $jour))->assertOk()->json();
        $this->assertSame([0, 0, 0, 0, 0, 0], array_column($donnees['controles'], 'valeur'));
        $this->assertSame(array_fill(0, 6, 'conforme'), array_column($donnees['controles'], 'statut'));
        $this->assertSame('Conforme', $donnees['controles'][0]['statut_libelle']);
        $this->assertSame(['conformes' => 6, 'a_verifier' => 0, 'indisponibles' => 0], $donnees['resume']);
        $this->assertNull($donnees['message']);

        // Une facturation encore passée par TIMWE le 24 : F = 1 (le cache est vidé pour relire).
        S::facturationTimwe(self::CLIENT + 11, S::PRODUIT_DAILY, 300, '2026-12-24 09:00:00');
        Cache::flush();
        $donnees = $this->getJson($this->api('migration', $jour))->assertOk()->json();
        $this->assertSame([0, 0, 0, 0, 0, 1], array_column($donnees['controles'], 'valeur'));
        $this->assertSame('a_verifier', $donnees['controles'][5]['statut']);
    }

    /**
     * Les six requêtes du §6.7 rendent 0 sur une période antérieure à la migration : chaque contrôle
     * est « Conforme » (§4 : « Conforme » ou « À vérifier » ; §6.7 : chaque contrôle doit donner 0),
     * jamais « Non disponible », qui est réservé à une requête en échec.
     */
    public function test_avant_la_migration_les_six_controles_donnent_zero_et_sont_conformes(): void
    {
        $this->chargerSource();
        $this->actingAs($this->compte('ooredoo'));

        $donnees = $this->getJson($this->api('migration', ['debut' => '2026-12-01', 'fin' => '2026-12-22']))->assertOk()->json();

        $this->assertTrue($donnees['disponible']);
        $this->assertSame(array_fill(0, 6, 0), array_column($donnees['controles'], 'valeur'));
        $this->assertSame(array_fill(0, 6, 'conforme'), array_column($donnees['controles'], 'statut'));
        $this->assertSame(['conformes' => 6, 'a_verifier' => 0, 'indisponibles' => 0], $donnees['resume']);
        $this->assertStringContainsString('avant la migration', $donnees['message']);
        $this->assertStringContainsString('23/12/2026', $donnees['message']);
        // Chaque contrôle dit à partir de quand il porte : 23/12 (A à E), 24/12 (F).
        foreach ($donnees['controles'] as $controle) {
            $this->assertStringContainsString($controle['code'] === 'F' ? '24/12/2026' : '23/12/2026', $controle['note']);
        }
    }

    public function test_un_controle_en_echec_ne_fait_pas_relancer_les_cinq_autres(): void
    {
        $this->chargerSource();

        // Source qui compte les requêtes des contrôles et fait échouer le contrôle C.
        $source = new class extends OpSource
        {
            /** @var list<string> */
            public array $lues = [];

            public bool $panneC = true;

            public function lireAvecDelai(array $requete, int $secondes): array
            {
                $controleC = str_contains($requete[0], 'freeperiod');
                $this->lues[] = $controleC ? 'C' : 'autre';
                if ($controleC && $this->panneC) {
                    throw new RuntimeException('Query execution was interrupted (max_statement_time exceeded)');
                }

                return parent::lireAvecDelai($requete, $secondes);
            }
        };
        $this->app->bind(OpDashboardService::class, static fn () => new OpDashboardService($source));
        $this->actingAs($this->compte('ooredoo'));
        $adresse = $this->api('migration', ['debut' => '2026-12-23', 'fin' => '2026-12-23']);

        $donnees = $this->getJson($adresse)->assertOk()->json();
        $this->assertTrue($donnees['disponible']);
        $this->assertSame([1, 1, null, 1, 1, 0], array_column($donnees['controles'], 'valeur'));
        $this->assertSame('indisponible', $donnees['controles'][2]['statut']);
        $this->assertSame(OpDashboardService::MESSAGE_INDISPONIBLE, $donnees['controles'][2]['note']);
        $this->assertSame('Certains contrôles sont momentanément indisponibles.', $donnees['message']);
        $this->assertCount(6, $source->lues);

        // Nouvel affichage : seul le contrôle en échec est relancé, les cinq autres viennent du cache.
        $this->getJson($adresse)->assertOk();
        $this->assertSame(['C'], array_slice($source->lues, 6));

        // Contrôle rétabli : il est calculé, et la réponse d'ensemble est alors mise en cache.
        $source->panneC = false;
        $donnees = $this->getJson($adresse)->assertOk()->json();
        $this->assertSame([1, 1, 1, 1, 1, 0], array_column($donnees['controles'], 'valeur'));
        $this->assertNull($donnees['message']);
        $this->assertSame(['C', 'C'], array_slice($source->lues, 6));
        $this->getJson($adresse)->assertOk();
        $this->assertCount(8, $source->lues);
    }

    public function test_une_requete_de_controle_trop_lente_est_interrompue(): void
    {
        $source = new OpSource;

        // Sans dépassement : la requête est lue normalement, paramètres liés compris.
        $this->assertSame(3, (int) $source->lireAvecDelai(['SELECT ? + 1 AS total', [2]], 5)[0]->total);
        $this->assertSame(3, (int) $source->lireAvecDelai(['SELECT ? + 1 AS total', [2]], 0)[0]->total);

        // Au-delà du délai, le serveur interrompt la requête : une exception, pas une attente.
        $debut = microtime(true);
        try {
            $source->lireAvecDelai(['SELECT SLEEP(?) AS total', [5]], 1);
            $this->fail('La requête aurait dû être interrompue.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('max_statement_time', $e->getMessage());
        }
        $this->assertLessThan(4.0, microtime(true) - $debut);
    }

    // ------------------------------------------------------------------
    // Panne d'un bloc en direct
    // ------------------------------------------------------------------

    public function test_un_bloc_en_direct_en_panne_n_empeche_pas_les_autres(): void
    {
        $this->chargerSection8();

        // Source en panne : toute lecture échoue, avec un message qui contient une donnée sensible.
        $panne = new class extends OpSource
        {
            public function prelevementsMatin(string $jour, string $heure, ?string $offre = null): array
            {
                throw new RuntimeException('Connexion perdue (client 7770001, 21600000000)');
            }

            public function totalRemises(string $debut, string $fin): array
            {
                throw new RuntimeException('Connexion perdue');
            }

            public function connexion(): \Illuminate\Database\ConnectionInterface
            {
                throw new RuntimeException('Connexion perdue');
            }
        };
        $this->app->bind(OpDashboardService::class, static fn () => new OpDashboardService($panne));
        $this->actingAs($this->compte('ooredoo'));
        Log::spy();

        foreach (['prelevements-matin' => [], 'usage' => []] as $chemin => $parametres) {
            $reponse = $this->getJson($this->api($chemin, $parametres))->assertOk();
            $reponse->assertJsonPath('disponible', false);
            $reponse->assertJsonPath('message', OpDashboardService::MESSAGE_INDISPONIBLE);
            // Jamais le message technique, ni de chiffre inventé.
            $this->assertStringNotContainsString('Connexion perdue', (string) $reponse->getContent());
            $this->assertStringNotContainsString('7770001', (string) $reponse->getContent());
            $this->assertArrayNotHasKey('lignes', $reponse->json());
            $this->assertArrayNotHasKey('marchands', $reponse->json());
        }

        $migration = $this->getJson($this->api('migration', ['debut' => '2026-12-23', 'fin' => '2026-12-23']))->assertOk()->json();
        $this->assertFalse($migration['disponible']);
        $this->assertSame(array_fill(0, 6, null), array_column($migration['controles'], 'valeur'));
        $this->assertSame(array_fill(0, 6, 'indisponible'), array_column($migration['controles'], 'statut'));

        // La panne est journalisée, sans identifiant de client ni numéro de téléphone.
        Log::shouldHaveReceived('warning')->withArgs(static function (string $message, array $contexte = []): bool {
            return str_contains($message, 'prelevements_matin') && str_contains($contexte['message'], 'Connexion perdue');
        })->once();
        Log::shouldNotHaveReceived('warning', static function (string $message, array $contexte = []): bool {
            return preg_match('/7770001|21600000000/', $message.json_encode($contexte)) === 1;
        });

        // Les blocs enregistrés restent servis.
        $this->getJson($this->api('synthese', ['debut' => '2026-12-23', 'fin' => '2026-12-23']))
            ->assertOk()->assertJsonPath('detail.jours.0.nouveaux', 2657);

        // Une panne n'est pas mise en cache : la source rétablie, le bloc répond.
        $this->app->bind(OpDashboardService::class, static fn () => new OpDashboardService);
        $this->getJson($this->api('usage'))->assertOk()->assertJsonPath('disponible', true);
    }

    public function test_les_blocs_en_direct_sont_mis_en_cache_quelques_minutes(): void
    {
        $this->chargerSource();
        $this->actingAs($this->compte('ooredoo'));
        $adresse = $this->api('usage', ['debut' => '2026-12-17', 'fin' => '2026-12-23']);

        $this->getJson($adresse)->assertOk()->assertJsonPath('remises_utilisees.valeur', 5);

        // Nouvelle remise : la réponse en cache est rendue, puis recalculée une fois le cache expiré.
        S::remise(self::CLIENT + 4, 12, '2026-12-22 12:00:00');
        $this->getJson($adresse)->assertOk()->assertJsonPath('remises_utilisees.valeur', 5);

        $this->maintenant('2026-12-24 13:40:00');
        $this->getJson($adresse)->assertOk()->assertJsonPath('remises_utilisees.valeur', 6);
    }

    // ------------------------------------------------------------------
    // Masquage des revenus (§9)
    // ------------------------------------------------------------------

    public function test_les_revenus_sont_retires_de_toutes_les_reponses_pour_un_compte_masque(): void
    {
        $this->chargerJeuComplet();
        $visible = $this->compte('ooredoo');
        $masque = $this->compteSansRevenus();

        $this->assertTrue($masque->opRevenusMasques());
        $this->assertFalse($visible->opRevenusMasques());

        foreach ($this->consultations() as $nom => $adresse) {
            $claire = $this->actingAs($visible)->getJson($adresse)->assertOk()->json();
            $this->assertFalse($claire['revenus_masques'], $nom);
            $this->assertSame(OpRevenus::MENTION, $claire['mention_revenus'], $nom);

            $reponse = $this->actingAs($masque)->getJson($adresse)->assertOk();
            $masquee = $reponse->json();
            $this->assertTrue($masquee['revenus_masques'], $nom);
            $this->assertSame([], $this->montantsVisibles($masquee), $nom.' : un montant est resté visible');

            // Seuls les montants changent : mêmes clés, mêmes chiffres par ailleurs.
            $this->assertSame($this->sansMontants($claire), $this->sansMontants($masquee), $nom);
        }

        // Les montants étaient bien présents pour le compte non masqué (sinon le test ne prouve rien).
        $synthese = $this->actingAs($visible)->getJson($this->consultations()['synthese'])->json();
        $this->assertNotSame([], $this->montantsVisibles($synthese));
        $matin = $this->actingAs($visible)->getJson($this->consultations()['prelevements-matin'])->json();
        $this->assertNotSame([], $this->montantsVisibles($matin));
    }

    public function test_detail_du_masquage_dans_la_synthese_et_les_prelevements(): void
    {
        $this->chargerJeuComplet();
        $this->actingAs($this->compteSansRevenus());

        $reponse = $this->getJson($this->api('synthese', ['debut' => '2026-12-23', 'fin' => '2026-12-23']))->assertOk();
        $donnees = $reponse->json();

        // Bloc 3 : la carte existe, sans valeur. Bloc 5 : colonne vide. Bloc 6 : séries vides.
        $carte = $this->parCle($donnees['autres'], 'cle', 'revenu_tnd');
        $this->assertTrue($carte['masque']);
        $this->assertNull($carte['valeur']);
        $this->assertNull($carte['precedent']);
        $this->assertNull($carte['variation']);
        $this->assertNull($donnees['detail']['jours'][0]['revenu_tnd']);
        $this->assertNull($donnees['detail']['total']['revenu_tnd']);
        foreach ($donnees['series']['revenus_par_offre'] as $serie) {
            $this->assertSame([null], $serie['valeurs']);
        }
        // Aucun des montants du 23 décembre (383,80 dont 316,80 en Daily) ni du 22 (495,30) dans le corps.
        foreach (['383.8', '316.8', '495.3'] as $montant) {
            $this->assertStringNotContainsString($montant, (string) $reponse->getContent());
        }
        // Le reste est intact.
        $this->assertSame(2657, $donnees['detail']['jours'][0]['nouveaux']);
        $this->assertSame(1079, $donnees['detail']['jours'][0]['facturations']);
        $this->assertCount(2, $donnees['alertes']);

        $matin = $this->getJson($this->api('prelevements-matin', ['heure' => '10:30']))->assertOk()->json();
        $this->assertSame([null, null], array_column($matin['lignes'], 'montant_tnd'));
        $this->assertNull($matin['variation']['montant_tnd']);
        $this->assertSame(2, $matin['lignes'][1]['reussis']);

        // La page elle-même annonce le masquage.
        $this->assertTrue($this->amorce()['revenus_masques']);
    }

    public function test_le_cache_serveur_ne_fait_pas_fuiter_les_revenus_entre_comptes(): void
    {
        $this->chargerSource();
        $adresse = $this->api('prelevements-matin', ['heure' => '10:30']);

        // Le compte non masqué remplit le cache ; le compte masqué lit la même entrée.
        $claire = $this->actingAs($this->compte('ooredoo'))->getJson($adresse)->assertOk();
        $this->assertEqualsWithDelta(3.3, $claire->json('lignes.1.montant_tnd'), 0.0001);

        $masquee = $this->actingAs($this->compteSansRevenus())->getJson($adresse)->assertOk();
        $this->assertNull($masquee->json('lignes.1.montant_tnd'));
        $this->assertTrue($masquee->json('revenus_masques'));
        // Les deux réponses n'ont pas la même empreinte : pas de 304 croisé.
        $this->assertNotSame($claire->headers->get('ETag'), $masquee->headers->get('ETag'));
    }

    // ------------------------------------------------------------------
    // Confidentialité (§9) : uniquement des chiffres agrégés
    // ------------------------------------------------------------------

    public function test_aucune_reponse_ne_contient_d_identifiant_de_telephone_ni_de_nom(): void
    {
        $this->chargerJeuComplet();
        DB::table('client')->where('client_id', self::CLIENT)->update(['client_telephone' => '21698765432']);
        $compte = $this->compte('super_admin', ['name' => 'Nom Confidentiel', 'email' => 'confidentiel@exemple.test']);
        $this->actingAs($compte);

        $adresses = $this->consultations() + [
            'parametres' => $this->api('parametres'),
            'synthese depuis octobre' => $this->api('synthese', ['raccourci' => 'depuis_octobre']),
            'migration 23' => $this->api('migration', ['debut' => '2026-12-23', 'fin' => '2026-12-23']),
        ];

        foreach ($adresses as $nom => $adresse) {
            $corps = (string) $this->getJson($adresse)->assertOk()->getContent();

            // Identifiants des clients du jeu d'essai (7770001 à 7770051) et numéros de téléphone.
            $this->assertDoesNotMatchRegularExpression('/77700\d\d/', $corps, $nom);
            $this->assertDoesNotMatchRegularExpression('/216\d{8}/', $corps, $nom);
            // Aucune clé nominative.
            $this->assertDoesNotMatchRegularExpression(
                '/"[^"]*(client_id|msisdn|telephone|phone|email|prenom|nom_client|client_nom)[^"]*"\s*:/i',
                $corps,
                $nom
            );
        }

        // La page ne donne que le nom du compte connecté.
        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString('id="op-bootstrap"', $page);
        $this->assertDoesNotMatchRegularExpression('/77700\d\d|216\d{8}/', $page);
        $this->assertStringNotContainsString('confidentiel@exemple.test', $page);
    }

    // ------------------------------------------------------------------
    // Outils
    // ------------------------------------------------------------------

    /**
     * Chemins des valeurs numériques placées sous une clé de revenu ou dans une carte de revenu.
     *
     * @param  array<int|string, mixed>  $donnees
     * @return list<string>
     */
    private function montantsVisibles(array $donnees, string $chemin = '', bool $sousRevenu = false): array
    {
        $trouves = [];
        $carteRevenu = is_string($donnees['cle'] ?? null) && OpRevenus::estCleRevenu($donnees['cle']);

        foreach ($donnees as $cle => $valeur) {
            $ici = $sousRevenu || $carteRevenu || (is_string($cle) && OpRevenus::estCleRevenu($cle));
            if (is_array($valeur)) {
                $trouves = array_merge($trouves, $this->montantsVisibles($valeur, $chemin.'/'.$cle, $ici));
            } elseif ($ici && (is_int($valeur) || is_float($valeur))) {
                $trouves[] = $chemin.'/'.$cle;
            }
        }

        return $trouves;
    }

    /**
     * La même réponse, montants et témoins de masquage retirés : sert à comparer le reste.
     *
     * @param  array<int|string, mixed>  $donnees
     * @return array<int|string, mixed>
     */
    private function sansMontants(array $donnees, bool $sousRevenu = false): array
    {
        $carteRevenu = is_string($donnees['cle'] ?? null) && OpRevenus::estCleRevenu($donnees['cle']);
        unset($donnees['revenus_masques'], $donnees['masque']);

        foreach ($donnees as $cle => $valeur) {
            $ici = $sousRevenu || $carteRevenu || (is_string($cle) && OpRevenus::estCleRevenu($cle));
            if (is_array($valeur)) {
                $donnees[$cle] = $this->sansMontants($valeur, $ici);
            } elseif ($ici && (is_int($valeur) || is_float($valeur) || $valeur === null)) {
                $donnees[$cle] = '(montant)';
            }
        }

        return $donnees;
    }
}
