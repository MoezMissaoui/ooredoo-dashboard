<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Réglage du dashboard Ooredoo Privilèges (table op_parametres) : une clé, une valeur JSON.
 * Lecture et écriture passent par App\Services\OoredooPrivileges\OpParametres.
 *
 * @property string $cle
 * @property mixed $valeur
 * @property int|null $updated_by
 */
class OpParametre extends Model
{
    protected $table = 'op_parametres';

    protected $primaryKey = 'cle';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['cle', 'valeur', 'updated_by'];

    protected $casts = [
        'valeur' => 'array',
        'updated_by' => 'integer',
    ];
}
