<?php

use App\Services\OoredooPrivileges\OpSql;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard Ooredoo Privilèges : vue op_evenements (cahier des charges §6.1).
 *
 * Vue de confort pour les vérifications en console SQL. Les services ne s'en servent pas :
 * ils recopient le même SELECT en sous-requête. Un échec (droit CREATE VIEW absent, table
 * source absente) ne doit donc jamais bloquer « migrate ».
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                return;
            }
            if (! Schema::hasTable('transactions_history')) {
                return;
            }

            DB::statement((new OpSql)->vueEvenements());
        } catch (\Throwable $e) {
            Log::warning('Vue op_evenements non créée : '.$e->getMessage());
        }
    }

    public function down(): void
    {
        try {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::statement('DROP VIEW IF EXISTS op_evenements');
            }
        } catch (\Throwable $e) {
            Log::warning('Vue op_evenements non supprimée : '.$e->getMessage());
        }
    }
};
