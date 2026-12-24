<?php

namespace Tests\Unit\OoredooPrivileges;

use App\Models\OpCommunication;
use App\Models\OpParametre;
use App\Services\OoredooPrivileges\OpIndicateurs;
use App\Services\OoredooPrivileges\OpParametres;
use App\Services\OoredooPrivileges\OpParametresInvalidesException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Throwable;

/**
 * Réglages enregistrés en base : tables op_parametres et op_communications.
 *
 * SÉCURITÉ : ce test crée et supprime ces deux tables. Il ne s'exécute que si la base de la
 * connexion par défaut porte un nom terminé par « _test » ; sinon il est ignoré, sans le
 * moindre accès à la base (un .env pointant sur la production ne risque rien).
 */
class OpParametresBaseTest extends TestCase
{
    private const MIGRATIONS = [
        'op_parametres' => '2026_12_24_000004_create_op_parametres_table.php',
        'op_communications' => '2026_12_24_000005_create_op_communications_table.php',
    ];

    private bool $tablesCreees = false;

    protected function setUp(): void
    {
        parent::setUp();

        $connexion = (string) config('database.default');
        $base = (string) config('database.connections.'.$connexion.'.database');
        if (! str_ends_with($base, '_test')) {
            $this->markTestSkipped('Base « '.$base.' » : ces tests exigent une base dont le nom se termine par _test.');
        }

        try {
            DB::connection()->getPdo();
        } catch (Throwable $e) {
            $this->markTestSkipped('Base de test injoignable : '.get_class($e));
        }

        // Tables repartant de zéro, créées par les vraies migrations.
        $this->tablesCreees = true;
        foreach (self::MIGRATIONS as $table => $fichier) {
            Schema::dropIfExists($table);
            $this->migration($fichier)->up();
        }
    }

    protected function tearDown(): void
    {
        if ($this->tablesCreees) {
            foreach (array_keys(self::MIGRATIONS) as $table) {
                Schema::dropIfExists($table);
            }
        }

        parent::tearDown();
    }

    // ----- Migrations -----

    public function test_la_migration_cree_les_deux_reperes_connus(): void
    {
        $this->assertSame([
            ['date' => '2026-12-18', 'heure' => '15:00', 'libelle' => 'Vidéo 1'],
            ['date' => '2026-12-21', 'heure' => '18:00', 'libelle' => 'Vidéo 2'],
        ], array_map(
            static fn (array $c): array => ['date' => $c['date'], 'heure' => $c['heure'], 'libelle' => $c['libelle']],
            (new OpParametres)->communications()
        ));

        $this->assertSame(0, OpParametre::query()->count());
    }

    public function test_les_migrations_peuvent_etre_rejouees_et_annulees(): void
    {
        // Rejouer up() sur des tables existantes ne fait rien (pas de doublon des repères).
        foreach (self::MIGRATIONS as $fichier) {
            $this->migration($fichier)->up();
        }
        $this->assertSame(2, OpCommunication::query()->count());

        foreach (self::MIGRATIONS as $table => $fichier) {
            $this->migration($fichier)->down();
            $this->assertFalse(Schema::hasTable($table));
        }

        // Tables absentes : repli sur la configuration, sans exception.
        $parametres = new OpParametres;
        $this->assertSame(OpIndicateurs::normaliserSeuils(config('ooredoo_privileges.seuils')), $parametres->seuils());
        $this->assertNull($parametres->communications()[0]['id'] ?? null);
    }

    // ----- Seuils -----

    public function test_les_seuils_enregistres_l_emportent_sur_la_configuration(): void
    {
        config(['ooredoo_privileges.seuils' => OpIndicateurs::SEUILS_DEFAUT]);
        $parametres = new OpParametres;
        $this->assertSame(OpIndicateurs::SEUILS_DEFAUT, $parametres->seuils());
        $this->assertFalse($parametres->seuilsPersonnalises());

        $enregistres = $parametres->enregistrerSeuils([
            'nouveaux' => ['seuil' => 25],
            'desabonnes' => ['sens' => 'hausse', 'seuil' => '12,5', 'niveau' => 'alerte'],
        ], 7);

        $this->assertSame(['sens' => 'baisse', 'seuil' => 25, 'unite' => 'pct', 'niveau' => 'surveiller'], $enregistres['nouveaux']);
        $this->assertSame(['sens' => 'hausse', 'seuil' => 12.5, 'unite' => 'pct', 'niveau' => 'alerte'], $enregistres['desabonnes']);

        // Relu par une autre instance (autre requête) : le cache a bien été vidé à l'écriture.
        $relus = (new OpParametres)->seuils();
        $this->assertSame($enregistres, $relus);
        $this->assertSame(OpIndicateurs::SEUILS_DEFAUT['facturations'], $relus['facturations']);
        $this->assertTrue((new OpParametres)->seuilsPersonnalises());

        $ligne = OpParametre::query()->find('seuils');
        $this->assertSame(7, $ligne->updated_by);
        $this->assertSame(25, $ligne->valeur['nouveaux']['seuil']);

        // Une seconde modification partielle part des seuils en vigueur et ne crée pas de doublon.
        $parametres->enregistrerSeuils(['nouveaux' => ['niveau' => 'alerte']], 8);
        $this->assertSame(
            ['sens' => 'baisse', 'seuil' => 25, 'unite' => 'pct', 'niveau' => 'alerte'],
            (new OpParametres)->seuils()['nouveaux']
        );
        $this->assertSame(1, OpParametre::query()->count());
        $this->assertSame(8, OpParametre::query()->find('seuils')->updated_by);
    }

    public function test_des_seuils_modifies_changent_les_alertes_sans_toucher_au_code(): void
    {
        $section8 = require __DIR__.'/../../Fixtures/op_section8.php';
        $jour = static fn (string $j): array => array_values(array_filter(
            $section8['lignes'],
            static fn (array $l): bool => $l['offre'] === 'Toutes' && $l['jour'] === $j
        ));
        $calcul = new OpIndicateurs;
        $parametres = new OpParametres;

        $avant = $calcul->calculer($jour('2026-12-23'), $jour('2026-12-22'), ['2026-12-23'], ['2026-12-22'], $parametres->seuils());
        $this->assertSame(['facturations', 'taux_facturation'], array_column($avant['alertes'], 'indicateur'));

        $parametres->enregistrerSeuils([
            'facturations' => ['seuil' => 25],
            'taux_facturation' => ['seuil' => 15],
        ]);

        $apres = $calcul->calculer($jour('2026-12-23'), $jour('2026-12-22'), ['2026-12-23'], ['2026-12-22'], (new OpParametres)->seuils());
        $this->assertSame([], $apres['alertes']);
    }

    public function test_un_seuil_invalide_ne_modifie_rien(): void
    {
        $parametres = new OpParametres;

        try {
            $parametres->enregistrerSeuils(['nouveaux' => ['seuil' => 25], 'desabonnes' => ['seuil' => -1]]);
            $this->fail('Exception attendue.');
        } catch (OpParametresInvalidesException $e) {
            $this->assertSame(['desabonnes.seuil'], array_keys($e->erreurs()));
        }

        $this->assertSame(0, OpParametre::query()->count());
    }

    public function test_reinitialiser_revient_aux_seuils_de_la_configuration(): void
    {
        $parametres = new OpParametres;
        $parDefaut = $parametres->seuilsParDefaut();
        $parametres->enregistrerSeuils(['actifs' => ['seuil' => 5]]);
        $this->assertSame(5, (new OpParametres)->seuils()['actifs']['seuil']);

        $this->assertSame($parDefaut, $parametres->reinitialiserSeuils());
        $this->assertSame($parDefaut, (new OpParametres)->seuils());
        $this->assertSame(0, OpParametre::query()->count());
    }

    public function test_une_valeur_illisible_en_base_ne_casse_pas_la_lecture(): void
    {
        // Écriture directe d'un contenu inattendu : chaque champ invalide garde sa valeur par défaut.
        DB::table('op_parametres')->insert([
            'cle' => 'seuils',
            'valeur' => json_encode(['nouveaux' => ['seuil' => -4, 'sens' => 'hausse'], 'desabonnes' => 'n\'importe quoi', 'x' => 1]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $parametres = new OpParametres;
        $parametres->viderCache();
        $parDefaut = $parametres->seuilsParDefaut();

        $seuils = $parametres->seuils();
        $this->assertSame('hausse', $seuils['nouveaux']['sens']);
        $this->assertSame($parDefaut['nouveaux']['seuil'], $seuils['nouveaux']['seuil']);
        $this->assertSame($parDefaut['desabonnes'], $seuils['desabonnes']);
        $this->assertSame(OpIndicateurs::INDICATEURS, array_keys($seuils));
    }

    public function test_les_reglages_sont_mis_en_cache_puis_relus_apres_ecriture(): void
    {
        $parametres = new OpParametres;
        $parametres->ecrire('option', ['a' => 1]);
        $this->assertSame(['a' => 1], (new OpParametres)->lire('option'));
        $this->assertIsArray(Cache::get(OpParametres::CACHE_CLE));

        // Modification hors service : le cache court masque le changement…
        DB::table('op_parametres')->where('cle', 'option')->update(['valeur' => json_encode(['a' => 2])]);
        $this->assertSame(['a' => 1], (new OpParametres)->lire('option'));

        // …jusqu'à l'invalidation.
        $parametres->viderCache();
        $this->assertSame(['a' => 2], (new OpParametres)->lire('option'));

        $parametres->supprimer('option');
        $this->assertNull((new OpParametres)->lire('option'));
        $this->assertSame('defaut', (new OpParametres)->lire('option', 'defaut'));
    }

    // ----- Dates de communication -----

    public function test_creer_modifier_supprimer_une_communication(): void
    {
        $parametres = new OpParametres;

        $creee = $parametres->creerCommunication(['date' => '2026-12-20', 'heure' => '09:30', 'libelle' => '  SMS de relance '], 3);
        $this->assertSame(['date' => '2026-12-20', 'heure' => '09:30', 'libelle' => 'SMS de relance'], array_slice($creee, 1));
        $this->assertIsInt($creee['id']);
        $this->assertSame(3, OpCommunication::query()->find($creee['id'])->created_by);

        // Liste triée par date puis heure, limitée à l'intervalle demandé.
        $this->assertSame(['Vidéo 1', 'SMS de relance', 'Vidéo 2'], array_column($parametres->communications(), 'libelle'));
        $this->assertSame(['SMS de relance', 'Vidéo 2'], array_column($parametres->communications('2026-12-19', '2026-12-21'), 'libelle'));
        $this->assertSame(['Vidéo 1'], array_column($parametres->communications(null, '2026-12-18'), 'libelle'));
        $this->assertSame($creee, $parametres->communications('2026-12-20', '2026-12-20')[0]);

        // Modification partielle : seule l'heure change.
        $modifiee = $parametres->modifierCommunication($creee['id'], ['heure' => '19:45']);
        $this->assertSame(['id' => $creee['id'], 'date' => '2026-12-20', 'heure' => '19:45', 'libelle' => 'SMS de relance'], $modifiee);
        $this->assertSame($modifiee, $parametres->communications('2026-12-20', '2026-12-20')[0]);

        $this->assertTrue($parametres->supprimerCommunication($creee['id']));
        $this->assertFalse($parametres->supprimerCommunication($creee['id']));
        $this->assertSame(['Vidéo 1', 'Vidéo 2'], array_column($parametres->communications(), 'libelle'));
    }

    public function test_une_communication_invalide_n_est_ni_creee_ni_modifiee(): void
    {
        $parametres = new OpParametres;
        $id = $parametres->communications()[0]['id'];

        try {
            $parametres->creerCommunication(['date' => '2026-13-01', 'heure' => '25:00', 'libelle' => '']);
            $this->fail('Exception attendue.');
        } catch (OpParametresInvalidesException $e) {
            $this->assertSame(['date', 'heure', 'libelle'], array_keys($e->erreurs()));
        }

        try {
            $parametres->modifierCommunication($id, ['libelle' => str_repeat('a', 151)]);
            $this->fail('Exception attendue.');
        } catch (OpParametresInvalidesException $e) {
            $this->assertSame(['libelle'], array_keys($e->erreurs()));
        }

        $this->assertSame(2, OpCommunication::query()->count());
        $this->assertSame('Vidéo 1', $parametres->communications()[0]['libelle']);
    }

    public function test_modifier_une_communication_inconnue_leve_une_exception(): void
    {
        $this->expectException(ModelNotFoundException::class);

        (new OpParametres)->modifierCommunication(999999, ['libelle' => 'x']);
    }

    public function test_une_table_vide_reste_vide_la_configuration_ne_revient_pas(): void
    {
        OpCommunication::query()->delete();

        // La table fait foi : les repères supprimés par l'utilisateur ne réapparaissent pas.
        $this->assertSame([], (new OpParametres)->communications());
    }

    /**
     * @return \Illuminate\Database\Migrations\Migration
     */
    private function migration(string $fichier)
    {
        return require database_path('migrations/'.$fichier);
    }
}
