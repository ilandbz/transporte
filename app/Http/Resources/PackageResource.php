<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PackageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                  => $this->id,
            'uuid_local'          => $this->uuid_local,
            'remitente_nombre'    => $this->remitente_nombre,
            'destinatario_nombre' => $this->destinatario_nombre,
            'descripcion'         => $this->descripcion,
            'peso_kg'             => $this->peso_kg,
            'cantidad_bultos'     => $this->cantidad_bultos,
            'precio'              => $this->precio,
            'estado_pago'         => $this->estado_pago,
            'estado'              => $this->estado,
            'motivo_anulacion'    => $this->motivo_anulacion,
            'anulado_por'         => $this->anulado_por,
            'anulado_en'          => $this->anulado_en?->copy()->setTimezone('America/Lima')->toIso8601String(),
            'qr_code'             => $this->qr_code,
            'tipo_documento'      => $this->tipo_documento ?? 'TICKET_INTERNO',
            'serie_cpe'           => $this->serie_cpe,
            'correlativo_cpe'     => $this->correlativo_cpe,
            'numero_completo'     => $this->numero_completo,
            'estado_sunat'        => $this->estado_sunat,
            'hash_cpe'            => $this->hash_cpe,
            'sincronizado'        => $this->sincronizado,
            'emitido_en'          => $this->emitido_en?->toISOString(),
        ];
    }
}
