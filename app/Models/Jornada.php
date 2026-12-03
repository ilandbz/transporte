<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Jornada extends Model
{
    protected $fillable = [
        'user_id',
        'vehicle_id',
        'fecha',
        'estado',
        'lat_inicio',
        'lng_inicio',
        'iniciado_en',
        'cerrado_en',
    ];

    protected $casts = [
        'fecha'       => 'date',
        'iniciado_en' => 'datetime',
        'cerrado_en'  => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function conductor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<Vehicle, $this>
     */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /**
     * @return HasMany<GpsTrack, $this>
     */
    public function gpsTracks(): HasMany
    {
        return $this->hasMany(GpsTrack::class);
    }

    /**
     * @return HasOne<GpsTrack, $this>
     */
    public function ultimaPosicion(): HasOne
    {
        return $this->hasOne(GpsTrack::class)->latestOfMany(['registrado_en', 'id']);
    }
}
