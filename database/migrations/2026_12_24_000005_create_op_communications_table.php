<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard Ooredoo Privilèges : dates de communication affichées sur le bloc 10
 * (cahier des charges §4). Petite table modifiable : date, heure (Tunis), libellé.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('op_communications')) {
            return;
        }

        Schema::create('op_communications', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->time('heure');                                 // heure de Tunis
            $table->string('libelle', 150);
            $table->unsignedBigInteger('created_by')->nullable(); // compte du dashboard qui a créé le repère
            $table->timestamps();
            $table->index(['date', 'heure']);
        });

        // Repères déjà connus : vidéo 1 le 18 décembre 2026 vers 15 h, vidéo 2 le 21 décembre 2026 à 18 h.
        $maintenant = now();
        DB::table('op_communications')->insert([
            ['date' => '2026-12-18', 'heure' => '15:00:00', 'libelle' => 'Vidéo 1', 'created_by' => null,
                'created_at' => $maintenant, 'updated_at' => $maintenant],
            ['date' => '2026-12-21', 'heure' => '18:00:00', 'libelle' => 'Vidéo 2', 'created_by' => null,
                'created_at' => $maintenant, 'updated_at' => $maintenant],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('op_communications');
    }
};
