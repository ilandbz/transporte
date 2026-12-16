<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Package extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid_local',
        'trip_id',
        'user_id',
        'cliente_remitente_id',
        'cliente_destinatario_id',
        'vehicle_id',
        'lugar_origen_id',
        'lugar_destino_id',
        'remitente_nombre',
        'remitente_dni',
        'remitente_telefono',
        'destinatario_nombre',
        'destinatario_dni',
        'destinatario_telefono',
        'descripcion',
        'peso_kg',
        'cantidad_bultos',
        'precio',
        'qr_code',
        'estado',
        'motivo_anulacion',
        'anulado_por',
        'anulado_en',
        'estado_pago',
        'entregado_en',
        'tipo_documento',
        'documento_facturacion',
        'nombre_facturacion',
        'serie_cpe',
        'correlativo_cpe',
        'hash_cpe',
        'cdr_status',
        'cdr_descripcion',
        'estado_sunat',
        'sincronizado',
        'emitido_en_contingencia',
        'emitido_en',
        'sincronizado_en',
        'branch_id',
    ];

    protected $casts = [
        'precio'                  => 'decimal:2',
        'peso_kg'                 => 'decimal:2',
        'sincronizado'            => 'boolean',
        'emitido_en_contingencia' => 'boolean',
        'emitido_en'              => 'datetime',
        'sincronizado_en'         => 'datetime',
        'entregado_en'            => 'datetime',
        'anulado_en'              => 'datetime',
        'correlativo_cpe'         => 'integer',
    ];

    public function getNumeroCompletoAttribute(): ?string
    {
        if (!$this->serie_cpe || $this->correlativo_cpe === null) {
            return null;
        }

        return $this->serie_cpe . '-' . str_pad((string) $this->correlativo_cpe, 8, '0', STR_PAD_LEFT);
    }

    public function getConceptoAttribute(): ?string
    {
        return $this->descripcion ? 'Encomienda: ' . $this->descripcion : null;
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function lugarOrigen(): BelongsTo
    {
        return $this->belongsTo(Lugar::class, 'lugar_origen_id');
    }

    public function lugarDestino(): BelongsTo
    {
        return $this->belongsTo(Lugar::class, 'lugar_destino_id');
    }

    public function clienteRemitente(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'cliente_remitente_id');
    }

    public function clienteDestinatario(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'cliente_destinatario_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function anuladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulado_por');
    }

    public function scopePendienteSync(Builder $query): Builder
    {
        return $query->where('sincronizado', false)
            ->whereRaw("COALESCE(estado, '') != 'anulado'");
    }

    public function scopePendienteEntrega(Builder $query): Builder
    {
        return $query->where('estado', 'en_transito');
    }
}
