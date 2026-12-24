<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard Ooredoo Privilèges : nouveaux abonnés par heure (bloc 10).
 * Seules les heures avec au moins un nouvel abonné sont enregistrées : une heure absente
 * d'un jour présent dans op_kpi_jour vaut 0 ; un jour absent d'op_kpi_jour est « non disponible ».
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('op_nouveaux_heure')) {
            return;
        }

        Schema::create('op_nouveaux_heure', function (Blueprint $table) {
            $table->date('jour');
            $table->unsignedTinyInteger('heure');   // 0 à 23, heure de Tunis
            $table->string('offre', 10);            // Toutes, Daily, Weekly, Monthly
            $table->integer('nouveaux');
            $table->dateTime('calcule_le');         // heure de Tunis
            $table->primary(['jour', 'heure', 'offre']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('op_nouveaux_heure');
    }
};
