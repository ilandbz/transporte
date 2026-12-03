<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TicketResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                       => $this->id,
            'uuid_local'               => $this->uuid_local,
            'numero_asiento'           => $this->numero_asiento,
            'clase'                    => $this->clase,
            'estado'                   => $this->estado,
            'origen_tramo'             => $this->origen_tramo,
            'destino_tramo'            => $this->destino_tramo,
            'ida_vuelta'               => $this->ida_vuelta,
            'concepto'                 => $this->concepto,
            'dni_pasajero'             => $this->dni_pasajero,
            'nombre_pasajero'          => $this->nombre_pasajero,
            'telefono_pasajero'        => $this->cliente?->telefono,
            'placa_vehiculo'           => $this->placa_vehiculo,
            'precio'                   => $this->precio,
            'metodo_pago'              => $this->metodo_pago,
            'tipo_documento'           => $this->tipo_documento,
            'numero_completo'          => $this->numero_completo,
            'serie_cpe'                => $this->serie_cpe,
            'correlativo_cpe'          => $this->correlativo_cpe,
            'cdr_status'               => $this->cdr_status,
            'estado_sunat'             => $this->estado_sunat,
            'documento_baja'           => $this->documento_baja,
            'nota_credito_numero'      => $this->nota_credito_numero,
            'motivo_anulacion'         => $this->motivo_anulacion,
            'anulado_por'              => $this->anulado_por,
            'anulado_en'               => $this->anulado_en?->copy()->setTimezone('America/Lima')->toIso8601String(),
            'sincronizado'             => $this->sincronizado,
            'emitido_en_contingencia'  => $this->emitido_en_contingencia,
            'emitido_en'               => $this->emitido_en?->toISOString(),
            'esta_emitido'             => $this->esta_emitido,
            'trip'                     => $this->when($this->relationLoaded('trip') && $this->trip, [
                'id'               => $this->trip?->id,
                'placa_vehiculo'   => $this->trip?->placa_vehiculo,
                'numero_manifiesto' => $this->trip?->numero_manifiesto,
            ]),
        ];
    }
}
