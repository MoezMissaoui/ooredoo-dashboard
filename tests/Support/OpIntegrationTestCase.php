<?php

namespace Tests\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Base des tests d'intégration du dashboard Ooredoo Privilèges (MariaDB).
 *
 * - Le test est ignoré si la base n'est pas une base « _test » (garde-fou d'OpSourceSchema).
 * - Les tables sont (re)créées une fois par exécution de phpunit.
 * - Chaque test tourne dans une transaction annulée à la fin : aucune donnée ne reste.
 * - L'horloge est figée (heure de Tunis) par maintenant().
 */
abstract class OpIntegrationTestCase extends TestCase
{
    private static bool $schemaPret = false;

    private bool $transactionOuverte = false;

    protected function setUp(): void
    {
        parent::setUp();

        // La source des tests est toujours la connexion par défaut (base de test).
        config(['ooredoo_privileges.connexion_source' => null]);

        $refus = OpSourceSchema::raisonRefus();
        if ($refus !== null) {
            $this->markTestSkipped("Tests d'intégration Ooredoo Privilèges ignorés : {$refus}.");
        }

        if (! self::$schemaPret || ! Schema::hasTable('transactions_history') || ! Schema::hasTable('op_kpi_jour')) {
            OpSourceSchema::creer();
            self::$schemaPret = true;
        }

        DB::beginTransaction();
        $this->transactionOuverte = true;
    }

    protected function tearDown(): void
    {
        if ($this->transactionOuverte) {
            DB::rollBack();
            $this->transactionOuverte = false;
        }
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Fige l'horloge à un instant donné, exprimé en heure de Tunis.
     */
    protected function maintenant(string $momentTunis): void
    {
        Carbon::setTestNow(Carbon::parse($momentTunis, 'Africa/Tunis'));
    }

    /**
     * Retrouve la ligne (jour, offre) dans une liste de lignes.
     *
     * @param  list<array<string, mixed>>  $lignes
     * @return array<string, mixed>|null
     */
    protected function ligne(array $lignes, string $jour, string $offre = 'Toutes'): ?array
    {
        foreach ($lignes as $ligne) {
            if ($ligne['jour'] === $jour && ($ligne['offre'] ?? 'Toutes') === $offre) {
                return $ligne;
            }
        }

        return null;
    }
}
