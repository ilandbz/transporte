<?php

namespace App\Jobs;

use App\Models\CpeError;
use App\Models\Ticket;
use App\Services\SunatGreenterService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 60;

    public function __construct(private Ticket $ticket) {}

    public function handle(SunatGreenterService $greenter): void
    {
        $this->ticket->refresh();

        // Evitar reenviar a SUNAT comprobantes ya aceptados o anulados
        if (
            $this->ticket->estado === 'anulado'
            || $this->ticket->estado_sunat === 'anulado_local'
            || ($this->ticket->cdr_status === '0' && !empty($this->ticket->serie_cpe) && $this->ticket->correlativo_cpe !== null)
        ) {
            return;
        }

        try {
            $tipoDocumento = $this->ticket->tipo_documento === 'FACTURA' ? 'FACTURA' : 'BOLETA';
            $resultado = $tipoDocumento === 'FACTURA'
                ? $greenter->emitirFactura($this->ticket)
                : $greenter->emitirBoleta($this->ticket);

            if ($resultado['status']) {
                $this->ticket->update([
                    'tipo_documento'  => $tipoDocumento,
                    'serie_cpe'       => $resultado['serie'],
                    'correlativo_cpe' => $resultado['correlativo'],
                    'hash_cpe'        => $resultado['hash'] ?? null,
                    'cdr_status'      => $resultado['cdr'],
                    'cdr_descripcion' => $resultado['descripcion'] ?? null,
                    'sincronizado'    => true,
                    'sincronizado_en' => now(),
                ]);

                CpeError::where('documento_type', Ticket::class)
                    ->where('documento_id', $this->ticket->id)
                    ->where('resuelto', false)
                    ->update(['resuelto' => true]);
            } else {
                $this->registrarError($resultado['error'] ?? 'SUNAT retornó status false', $resultado);
            }
        } catch (\Exception $e) {
            $this->registrarError($e->getMessage(), []);
            throw $e;
        }
    }

    private function registrarError(string $mensaje, array $payload): void
    {
        CpeError::create([
            'documento_type'  => Ticket::class,
            'documento_id'    => $this->ticket->id,
            'error_mensaje'   => $mensaje,
            'payload_enviado' => $payload,
            'intentos'        => $this->attempts(),
            'ultimo_intento'  => now(),
        ]);
    }
}
