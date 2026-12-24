<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard Ooredoo Privilèges : conversion après essai gratuit, par jour d'inscription (bloc 11).
 * Écrite uniquement pour les jours d'inscription vieux d'au moins 8 jours (cahier des charges §6.5).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('op_conversion_jour')) {
            return;
        }

        Schema::create('op_conversion_jour', function (Blueprint $table) {
            $table->date('jour');                   // jour d'inscription
            $table->string('offre', 10);            // Toutes, Daily, Weekly, Monthly
            $table->integer('inscrits');
            $table->integer('factures_7j');
            $table->dateTime('calcule_le');         // heure de Tunis
            $table->primary(['jour', 'offre']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('op_conversion_jour');
    }
};
