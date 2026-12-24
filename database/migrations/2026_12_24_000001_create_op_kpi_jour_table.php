<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard Ooredoo Privilèges : chiffres figés chaque nuit (cahier des charges §7).
 * Une ligne par jour et par offre, plus une ligne « Toutes ».
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('op_kpi_jour')) {
            return;
        }

        Schema::create('op_kpi_jour', function (Blueprint $table) {
            $table->date('jour');
            $table->string('offre', 10);                          // Toutes, Daily, Weekly, Monthly
            $table->integer('nouveaux');
            $table->integer('desabonnes');
            $table->integer('actifs');
            $table->integer('actifs_hors_essai');
            $table->integer('facturations');
            $table->integer('prelevements_echoues')->nullable();  // NULL avant le 24/12/2026 : non disponible
            $table->decimal('revenu_tnd', 12, 3);
            $table->dateTime('calcule_le');                       // heure de Tunis
            $table->primary(['jour', 'offre']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('op_kpi_jour');
    }
};
