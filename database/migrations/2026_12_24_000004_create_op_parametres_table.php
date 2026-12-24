<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard Ooredoo Privilèges : réglages modifiables sans toucher au code
 * (seuils d'alerte, cahier des charges §2). Une ligne par clé, valeur en JSON.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('op_parametres')) {
            return;
        }

        Schema::create('op_parametres', function (Blueprint $table) {
            $table->string('cle', 100)->primary();                // exemple : seuils
            $table->json('valeur');                                // LONGTEXT + contrôle JSON sous MariaDB
            $table->unsignedBigInteger('updated_by')->nullable(); // compte du dashboard qui a modifié le réglage
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('op_parametres');
    }
};
