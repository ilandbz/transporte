<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CpeSerie extends Model
{
    protected $table = 'cpe_series';

    protected $fillable = [
        'tipo_documento',
        'serie',
        'ultimo_correlativo',
    ];

    protected $casts = [
        'ultimo_correlativo' => 'integer',
    ];
}
