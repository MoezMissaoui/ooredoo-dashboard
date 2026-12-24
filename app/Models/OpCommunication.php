<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Date de communication affichée sur le bloc « Nouveaux abonnés par heure »
 * (table op_communications). Date et heure sont en heure de Tunis.
 *
 * @property int $id
 * @property string $date AAAA-MM-JJ
 * @property string $heure HH:MM
 * @property string $libelle
 * @property int|null $created_by
 */
class OpCommunication extends Model
{
    protected $table = 'op_communications';

    protected $fillable = ['date', 'heure', 'libelle', 'created_by'];

    protected $casts = [
        'created_by' => 'integer',
    ];

    /**
     * Date calendaire, sans conversion de fuseau : toujours AAAA-MM-JJ.
     *
     * @param  mixed  $valeur
     */
    public function getDateAttribute($valeur): ?string
    {
        return $valeur === null ? null : substr((string) $valeur, 0, 10);
    }

    /**
     * La colonne TIME rend « 15:00:00 » : on expose « 15:00 ».
     *
     * @param  mixed  $valeur
     */
    public function getHeureAttribute($valeur): ?string
    {
        return $valeur === null ? null : substr((string) $valeur, 0, 5);
    }

    /**
     * Forme exposée au dashboard.
     *
     * @return array{id: int, date: string, heure: string, libelle: string}
     */
    public function versTableau(): array
    {
        return [
            'id' => (int) $this->getKey(),
            'date' => (string) $this->date,
            'heure' => (string) $this->heure,
            'libelle' => (string) $this->libelle,
        ];
    }
}
