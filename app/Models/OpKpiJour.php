<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Chiffres figés d'un jour et d'une offre (table op_kpi_jour, cahier des charges §7).
 *
 * Clé composée (jour, offre) : pas d'identifiant auto-incrémenté ni de timestamps Eloquent.
 * Les écritures passent par OpSnapshotService (query builder), jamais par save().
 * « jour » reste une chaîne AAAA-MM-JJ (jour calendaire de Tunis, sans conversion de fuseau).
 *
 * @property string $jour
 * @property string $offre Toutes, Daily, Weekly, Monthly
 * @property int $nouveaux
 * @property int $desabonnes
 * @property int $actifs
 * @property int $actifs_hors_essai
 * @property int $facturations
 * @property int|null $prelevements_echoues null avant le 24/12/2026 : non disponible
 * @property float $revenu_tnd
 * @property string $calcule_le heure de Tunis
 */
class OpKpiJour extends Model
{
    protected $table = 'op_kpi_jour';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'nouveaux' => 'integer',
        'desabonnes' => 'integer',
        'actifs' => 'integer',
        'actifs_hors_essai' => 'integer',
        'facturations' => 'integer',
        'prelevements_echoues' => 'integer',
        'revenu_tnd' => 'float',
    ];

    /**
     * Lignes d'une période (bornes incluses) au format partagé entre les couches,
     * triées par jour. Un jour ou une offre sans ligne est « non disponible » : rien n'est inventé.
     *
     * @param  string|null  $offre  Toutes, Daily, Weekly, Monthly ; null = toutes les lignes
     * @return list<array{jour: string, offre: string, nouveaux: int, desabonnes: int, actifs: int,
     *                    actifs_hors_essai: int, facturations: int, prelevements_echoues: int|null,
     *                    revenu_tnd: float}>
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
                'nouveaux' => (int) $l->nouveaux,
                'desabonnes' => (int) $l->desabonnes,
                'actifs' => (int) $l->actifs,
                'actifs_hors_essai' => (int) $l->actifs_hors_essai,
                'facturations' => (int) $l->facturations,
                'prelevements_echoues' => $l->prelevements_echoues === null ? null : (int) $l->prelevements_echoues,
                'revenu_tnd' => (float) $l->revenu_tnd,
            ])
            ->all();
    }

    /**
     * Jours déjà figés dans une période (présence de la ligne « Toutes »).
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
