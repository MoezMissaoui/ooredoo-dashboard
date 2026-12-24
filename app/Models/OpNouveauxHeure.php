<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Nouveaux abonnés par heure (table op_nouveaux_heure, bloc 10).
 *
 * Seules les heures avec au moins un nouvel abonné sont enregistrées : une heure absente d'un
 * jour présent dans op_kpi_jour vaut 0 ; un jour absent d'op_kpi_jour est « non disponible ».
 * Clé composée (jour, heure, offre) ; écritures par OpSnapshotService uniquement.
 *
 * @property string $jour AAAA-MM-JJ, jour calendaire de Tunis
 * @property int $heure 0 à 23, heure de Tunis
 * @property string $offre Toutes, Daily, Weekly, Monthly
 * @property int $nouveaux
 * @property string $calcule_le heure de Tunis
 */
class OpNouveauxHeure extends Model
{
    protected $table = 'op_nouveaux_heure';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'heure' => 'integer',
        'nouveaux' => 'integer',
    ];

    /**
     * Lignes d'une période (bornes incluses), triées par jour puis par heure.
     *
     * @param  string|null  $offre  Toutes, Daily, Weekly, Monthly ; null = toutes les lignes
     * @return list<array{jour: string, heure: int, offre: string, nouveaux: int}>
     */
    public static function lignes(string $debut, string $fin, ?string $offre = null): array
    {
        return static::query()
            ->toBase()
            ->whereBetween('jour', [$debut, $fin])
            ->when($offre !== null, fn ($q) => $q->where('offre', $offre))
            ->orderBy('jour')
            ->orderBy('heure')
            ->orderBy('offre')
            ->get()
            ->map(static fn (object $l): array => [
                'jour' => (string) $l->jour,
                'heure' => (int) $l->heure,
                'offre' => (string) $l->offre,
                'nouveaux' => (int) $l->nouveaux,
            ])
            ->all();
    }
}
