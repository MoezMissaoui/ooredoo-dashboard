<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Conversion après essai gratuit par jour d'inscription (table op_conversion_jour, bloc 11).
 *
 * Une ligne n'existe que pour un jour d'inscription vieux d'au moins 8 jours (§6.5) : un jour
 * sans ligne est « non disponible ». Clé composée (jour, offre) ; écritures par
 * OpSnapshotService uniquement.
 *
 * @property string $jour AAAA-MM-JJ, jour d'inscription (Tunis)
 * @property string $offre Toutes, Daily, Weekly, Monthly
 * @property int $inscrits
 * @property int $factures_7j inscrits facturés au moins une fois en 7 jours
 * @property string $calcule_le heure de Tunis
 */
class OpConversionJour extends Model
{
    protected $table = 'op_conversion_jour';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'inscrits' => 'integer',
        'factures_7j' => 'integer',
    ];

    /**
     * Lignes d'une période de jours d'inscription (bornes incluses), triées par jour.
     *
     * @param  string|null  $offre  Toutes, Daily, Weekly, Monthly ; null = toutes les lignes
     * @return list<array{jour: string, offre: string, inscrits: int, factures_7j: int}>
     */
    public static function lignes(string $debut, string $fin, ?string $offre = null): array
    {
        return static::query()
            ->toBase()
            ->whereBetween('jour', [$debut, $fin])
            ->when($offre !== null, fn ($q) => $q->where('offre', $offre))
            ->orderBy('jour')
            ->orderBy('offre')
            ->get()
            ->map(static fn (object $l): array => [
                'jour' => (string) $l->jour,
                'offre' => (string) $l->offre,
                'inscrits' => (int) $l->inscrits,
                'factures_7j' => (int) $l->factures_7j,
            ])
            ->all();
    }

    /**
     * Jours d'inscription déjà figés dans une période (présence de la ligne « Toutes »).
     *
     * @return list<string> dates AAAA-MM-JJ triées
     */
    public static function joursEnregistres(string $debut, string $fin): array
    {
        return static::query()
            ->toBase()
            ->whereBetween('jour', [$debut, $fin])
            ->where('offre', 'Toutes')
            ->orderBy('jour')
            ->pluck('jour')
            ->map(static fn ($jour): string => (string) $jour)
            ->all();
    }
}
