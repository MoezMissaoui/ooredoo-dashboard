<?php

namespace Tests\Unit\OoredooPrivileges;

use App\Services\OoredooPrivileges\OpIndicateurs;
use App\Services\OoredooPrivileges\OpParametres;
use App\Services\OoredooPrivileges\OpParametresInvalidesException;
use Tests\TestCase;

/**
 * Réglages : validation des seuils et des dates de communication, repli sur la configuration.
 *
 * Aucune base de données : la connexion par défaut est remplacée par une connexion inexistante,
 * ce qui reproduit le cas « tables pas encore créées / base indisponible ».
 */
class OpParametresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'op_connexion_absente',
            'ooredoo_privileges.seuils' => OpIndicateurs::SEUILS_DEFAUT,
            'ooredoo_privileges.communications' => [
                ['date' => '2026-12-18', 'heure' => '15:00', 'libelle' => 'Vidéo 1'],
                ['date' => '2026-12-21', 'heure' => '18:00', 'libelle' => 'Vidéo 2'],
            ],
        ]);
    }

    // ----- Seuils : lecture et repli -----

    public function test_sans_table_les_seuils_sont_ceux_de_la_configuration(): void
    {
        $parametres = new OpParametres;

        $this->assertSame(OpIndicateurs::SEUILS_DEFAUT, $parametres->seuils());
        $this->assertFalse($parametres->seuilsPersonnalises());
        $this->assertSame('repli', $parametres->lire('cle_inconnue', 'repli'));
    }

    public function test_la_configuration_complete_les_seuils_du_cahier_des_charges(): void
    {
        config(['ooredoo_privileges.seuils' => [
            'nouveaux' => ['sens' => 'baisse', 'seuil' => 35, 'unite' => 'pct', 'niveau' => 'alerte'],
            'desabonnes' => ['seuil' => 'beaucoup', 'niveau' => 'critique'], // invalide : ignoré
        ]]);

        $seuils = (new OpParametres)->seuils();

        $this->assertSame(['sens' => 'baisse', 'seuil' => 35, 'unite' => 'pct', 'niveau' => 'alerte'], $seuils['nouveaux']);
        $this->assertSame(OpIndicateurs::SEUILS_DEFAUT['desabonnes'], $seuils['desabonnes']);
        $this->assertSame(OpIndicateurs::SEUILS_DEFAUT['facturations'], $seuils['facturations']);
        $this->assertSame(OpIndicateurs::INDICATEURS, array_keys($seuils));
    }

    public function test_sans_configuration_les_seuils_du_cahier_des_charges_s_appliquent(): void
    {
        config(['ooredoo_privileges.seuils' => null]);

        $this->assertSame(OpIndicateurs::SEUILS_DEFAUT, (new OpParametres)->seuils());
    }

    // ----- Seuils : validation -----

    public function test_une_modification_partielle_garde_les_autres_seuils(): void
    {
        $seuils = OpParametres::validerSeuils([
            'nouveaux' => ['seuil' => 25],
            'desabonnes' => ['seuil' => '12,5', 'niveau' => 'alerte'],
        ]);

        $this->assertSame(['sens' => 'baisse', 'seuil' => 25, 'unite' => 'pct', 'niveau' => 'surveiller'], $seuils['nouveaux']);
        $this->assertSame(['sens' => 'hausse', 'seuil' => 12.5, 'unite' => 'pct', 'niveau' => 'alerte'], $seuils['desabonnes']);
        $this->assertSame(OpIndicateurs::SEUILS_DEFAUT['facturations'], $seuils['facturations']);
        $this->assertSame(OpIndicateurs::SEUILS_DEFAUT['taux_facturation'], $seuils['taux_facturation']);
        $this->assertSame(OpIndicateurs::SEUILS_DEFAUT['actifs'], $seuils['actifs']);
    }

    public function test_la_modification_s_applique_sur_les_seuils_en_vigueur(): void
    {
        $base = OpIndicateurs::SEUILS_DEFAUT;
        $base['nouveaux']['seuil'] = 40;

        $seuils = OpParametres::validerSeuils(['nouveaux' => ['niveau' => 'alerte']], $base);

        $this->assertSame(['sens' => 'baisse', 'seuil' => 40, 'unite' => 'pct', 'niveau' => 'alerte'], $seuils['nouveaux']);
    }

    public function test_l_unite_n_est_pas_modifiable(): void
    {
        $seuils = OpParametres::validerSeuils([
            'taux_facturation' => ['seuil' => 2, 'unite' => 'pct'],
            'facturations' => ['seuil' => 5, 'unite' => 'points'],
        ]);

        $this->assertSame('points', $seuils['taux_facturation']['unite']);
        $this->assertSame('pct', $seuils['facturations']['unite']);
        $this->assertSame(2, $seuils['taux_facturation']['seuil']);
    }

    public function test_un_seuil_nul_ou_decimal_est_accepte(): void
    {
        $seuils = OpParametres::validerSeuils([
            'nouveaux' => ['seuil' => 0],
            'desabonnes' => ['seuil' => 0.5],
            'actifs' => ['seuil' => '3'],
        ]);

        $this->assertSame(0, $seuils['nouveaux']['seuil']);
        $this->assertSame(0.5, $seuils['desabonnes']['seuil']);
        $this->assertSame(3, $seuils['actifs']['seuil']);
    }

    /**
     * @dataProvider seuilsInvalides
     *
     * @param  array<string,mixed>  $seuils
     */
    public function test_un_seuil_invalide_est_refuse(array $seuils, string $champ, string $extrait): void
    {
        try {
            OpParametres::validerSeuils($seuils);
            $this->fail('Exception attendue.');
        } catch (OpParametresInvalidesException $e) {
            $this->assertArrayHasKey($champ, $e->erreurs());
            $this->assertStringContainsString($extrait, $e->erreurs()[$champ][0]);
            $this->assertSame(reset($e->erreurs()[array_key_first($e->erreurs())]), $e->getMessage());
        }
    }

    public static function seuilsInvalides(): array
    {
        return [
            'seuil négatif' => [['nouveaux' => ['seuil' => -1]], 'nouveaux.seuil', 'Nouveaux abonnés : le seuil doit être un nombre'],
            'seuil non numérique' => [['nouveaux' => ['seuil' => 'vingt']], 'nouveaux.seuil', 'le seuil doit être un nombre'],
            'seuil vide' => [['nouveaux' => ['seuil' => '']], 'nouveaux.seuil', 'le seuil doit être un nombre'],
            'seuil null' => [['nouveaux' => ['seuil' => null]], 'nouveaux.seuil', 'le seuil doit être un nombre'],
            'seuil booléen' => [['nouveaux' => ['seuil' => true]], 'nouveaux.seuil', 'le seuil doit être un nombre'],
            'seuil tableau' => [['nouveaux' => ['seuil' => [20]]], 'nouveaux.seuil', 'le seuil doit être un nombre'],
            'seuil démesuré' => [['desabonnes' => ['seuil' => 1001]], 'desabonnes.seuil', 'compris entre 0 et 1000'],
            'sens inconnu' => [['facturations' => ['sens' => 'stable']], 'facturations.sens', '« baisse » ou « hausse »'],
            'niveau inconnu' => [['actifs' => ['niveau' => 'normal']], 'actifs.niveau', '« alerte » ou « surveiller »'],
            'indicateur inconnu' => [['revenu_tnd' => ['seuil' => 5]], 'seuils', 'Indicateur inconnu'],
            'indicateur mal formé' => [['nouveaux' => 20], 'nouveaux', 'un sens, une valeur et un niveau'],
            'rien à enregistrer' => [[], 'seuils', 'Aucun seuil à enregistrer'],
        ];
    }

    public function test_toutes_les_erreurs_sont_rendues_en_une_fois(): void
    {
        try {
            OpParametres::validerSeuils([
                'nouveaux' => ['sens' => 'x', 'seuil' => -3, 'niveau' => 'y'],
                'desabonnes' => ['seuil' => 'abc'],
            ]);
            $this->fail('Exception attendue.');
        } catch (OpParametresInvalidesException $e) {
            $this->assertSame(
                ['nouveaux.sens', 'nouveaux.seuil', 'nouveaux.niveau', 'desabonnes.seuil'],
                array_keys($e->erreurs())
            );
        }
    }

    public function test_un_seuil_invalide_n_est_jamais_enregistre(): void
    {
        // La validation échoue avant tout accès à la base (ici inexistante).
        $this->expectException(OpParametresInvalidesException::class);

        (new OpParametres)->enregistrerSeuils(['nouveaux' => ['seuil' => -20]], 1);
    }

    // ----- Dates de communication -----

    public function test_sans_table_les_communications_sont_celles_de_la_configuration(): void
    {
        $parametres = new OpParametres;

        $this->assertSame([
            ['id' => null, 'date' => '2026-12-18', 'heure' => '15:00', 'libelle' => 'Vidéo 1'],
            ['id' => null, 'date' => '2026-12-21', 'heure' => '18:00', 'libelle' => 'Vidéo 2'],
        ], $parametres->communications());

        $this->assertSame(
            [['id' => null, 'date' => '2026-12-21', 'heure' => '18:00', 'libelle' => 'Vidéo 2']],
            $parametres->communications('2026-12-19', '2026-12-23')
        );
        $this->assertSame([], $parametres->communications('2026-12-22', '2026-12-23'));
    }

    public function test_les_reperes_de_la_configuration_sont_tries_et_les_invalides_ignores(): void
    {
        config(['ooredoo_privileges.communications' => [
            ['date' => '2026-12-21', 'heure' => '18:00', 'libelle' => 'Vidéo 2'],
            ['date' => '2026-12-32', 'heure' => '18:00', 'libelle' => 'Date impossible'],
            'pas un tableau',
            ['date' => '2026-12-18', 'heure' => '15:00:00', 'libelle' => 'Vidéo 1'],
        ]]);

        $this->assertSame(
            ['Vidéo 1', 'Vidéo 2'],
            array_column((new OpParametres)->communicationsParDefaut(), 'libelle')
        );
    }

    public function test_une_communication_valide_est_normalisee(): void
    {
        $this->assertSame(
            ['date' => '2026-12-18', 'heure' => '15:00', 'libelle' => 'Vidéo 1'],
            OpParametres::validerCommunication(['date' => ' 2026-12-18 ', 'heure' => '15:00:00', 'libelle' => "  Vidéo\t 1 \n"])
        );
        $this->assertSame('00:00', OpParametres::validerCommunication(['date' => '2026-01-01', 'heure' => '00:00', 'libelle' => 'x'])['heure']);
        $this->assertSame('23:59', OpParametres::validerCommunication(['date' => '2028-02-29', 'heure' => '23:59', 'libelle' => 'x'])['heure']);

        $long = str_repeat('é', 150);
        $this->assertSame($long, OpParametres::validerCommunication(['date' => '2026-12-18', 'heure' => '15:00', 'libelle' => $long])['libelle']);
    }

    /**
     * @dataProvider communicationsInvalides
     *
     * @param  array<string,mixed>  $donnees
     */
    public function test_une_communication_invalide_est_refusee(array $donnees, string $champ): void
    {
        try {
            OpParametres::validerCommunication($donnees);
            $this->fail('Exception attendue.');
        } catch (OpParametresInvalidesException $e) {
            $this->assertSame([$champ], array_keys($e->erreurs()));
        }
    }

    public static function communicationsInvalides(): array
    {
        $valide = ['date' => '2026-12-18', 'heure' => '15:00', 'libelle' => 'Vidéo 1'];

        return [
            'date au format français' => [['date' => '18/12/2026'] + $valide, 'date'],
            'date impossible' => [['date' => '2026-02-30'] + $valide, 'date'],
            'date absente' => [['heure' => '15:00', 'libelle' => 'Vidéo 1'], 'date'],
            'date non textuelle' => [['date' => 20261218] + $valide, 'date'],
            'heure 24:00' => [['heure' => '24:00'] + $valide, 'heure'],
            'heure sans minutes' => [['heure' => '15h'] + $valide, 'heure'],
            'heure à un chiffre' => [['heure' => '9:00'] + $valide, 'heure'],
            'minutes impossibles' => [['heure' => '15:60'] + $valide, 'heure'],
            'libellé vide' => [['libelle' => '   '] + $valide, 'libelle'],
            'libellé absent' => [['date' => '2026-12-18', 'heure' => '15:00'], 'libelle'],
            'libellé tableau' => [['libelle' => ['a']] + $valide, 'libelle'],
            'libellé de 151 caractères' => [['libelle' => str_repeat('é', 151)] + $valide, 'libelle'],
        ];
    }

    public function test_toutes_les_erreurs_d_une_communication_sont_rendues(): void
    {
        try {
            OpParametres::validerCommunication([]);
            $this->fail('Exception attendue.');
        } catch (OpParametresInvalidesException $e) {
            $this->assertSame(['date', 'heure', 'libelle'], array_keys($e->erreurs()));
            $this->assertSame('La date est invalide (format attendu : AAAA-MM-JJ).', $e->getMessage());
        }
    }

    public function test_une_requete_json_recoit_une_erreur_422_lisible(): void
    {
        $exception = new OpParametresInvalidesException(['nouveaux.seuil' => ['Seuil invalide.']]);

        $json = request();
        $json->headers->set('Accept', 'application/json');
        $reponse = $exception->render($json);

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertSame(
            ['message' => 'Seuil invalide.', 'errors' => ['nouveaux.seuil' => ['Seuil invalide.']]],
            $reponse->getData(true)
        );
    }
}
