<?php

namespace App\Services;

use App\Models\Lugar;
use App\Models\Ticket;
use App\Models\Trip;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class TicketService
{
    public function __construct(
        private SunatGreenterService $greenter,
        private ClienteService $clienteService,
    ) {}

    /**
     * Valida los límites operativos diarios para conductores:
     * - Máximo 10 comprobantes por día (boletas, tickets o facturas).
     * - Monto total acumulado máximo de S/ 600.00 diarios.
     */
    public function validarLimitesConductor(User $user, float $precioNuevoTicket): void
    {
        if ($user->role !== 'conductor') {
            return;
        }

        $resumen = $this->obtenerResumenConductorHoy($user);

        $maxTickets = config('transporte.conductor.max_tickets_diarios', 10);
        $maxMonto   = config('transporte.conductor.max_monto_diario', 600.00);

        if ($resumen['tickets_emitidos'] >= $maxTickets) {
            throw new DomainException("Has alcanzado el límite diario permitido ({$maxTickets} comprobantes por día). No se puede emitir más ventas hoy.");
        }

        if (($resumen['monto_acumulado'] + $precioNuevoTicket) > $maxMonto) {
            $disponible = max(0, $maxMonto - $resumen['monto_acumulado']);
            throw new DomainException("La venta excede tu monto límite diario de S/ " . number_format($maxMonto, 2) . ". Tu saldo disponible hoy es de S/ " . number_format($disponible, 2) . ".");
        }
    }

    /**
     * Retorna el estado y cupo disponible para el conductor en el día actual.
     */
    public function obtenerResumenConductorHoy(User $user): array
    {
        $hoy = today();

        $stats = Ticket::where('user_id', $user->id)
            ->whereDate('created_at', $hoy)
            ->where('estado', '!=', 'anulado')
            ->selectRaw('COUNT(*) as total_tickets, COALESCE(SUM(precio), 0) as total_monto')
            ->first();

        $emitidos = (int) ($stats->total_tickets ?? 0);
        $monto    = (float) ($stats->total_monto ?? 0.0);

        $maxTickets = config('transporte.conductor.max_tickets_diarios', 10);
        $maxMonto   = config('transporte.conductor.max_monto_diario', 600.00);

        return [
            'tickets_emitidos'  => $emitidos,
            'tickets_restantes' => max(0, $maxTickets - $emitidos),
            'monto_acumulado'   => $monto,
            'monto_disponible'  => max(0.0, round($maxMonto - $monto, 2)),
            'limite_tickets'    => $maxTickets,
            'limite_monto'      => $maxMonto,
            'puede_vender'      => ($emitidos < $maxTickets) && ($monto < $maxMonto),
        ];
    }

    /**
     * Valida reglas de concordancia SUNAT para el tipo de comprobante.
     */
    public function validarReglasSunat(array $data, ?object $cliente): void
    {
        $tipoDoc = $data['tipo_documento'] ?? 'TICKET_INTERNO';
        $precio  = (float) ($data['precio'] ?? 0);
        $docCliente = $cliente?->documento ?? $data['dni_pasajero'] ?? null;

        // Factura exige RUC válido (11 dígitos comenzando en 10 o 20)
        if ($tipoDoc === 'FACTURA') {
            if (!$docCliente || strlen($docCliente) !== 11 || (!str_starts_with($docCliente, '10') && !str_starts_with($docCliente, '20'))) {
                throw new DomainException("Para emitir FACTURA es obligatorio ingresar un RUC válido de 11 dígitos.");
            }
        }

        // Boleta no puede tener RUC de empresa (20)
        if ($tipoDoc === 'BOLETA' && $docCliente && str_starts_with($docCliente, '20') && strlen($docCliente) === 11) {
            throw new DomainException("No se puede emitir BOLETA con un RUC de empresa (inicia con 20). Debe emitir FACTURA.");
        }

        // SUNAT exige identificación con DNI en boletas que superen los S/ 700.00
        $limiteDniSunat = config('transporte.sunat.monto_minimo_dni_obligatorio', 700.00);
        if ($tipoDoc === 'BOLETA' && $precio >= $limiteDniSunat && empty($docCliente)) {
            throw new DomainException("Para boletas iguales o mayores a S/ " . number_format($limiteDniSunat, 2) . ", SUNAT exige registrar obligatoriamente el DNI y nombre del pasajero.");
        }

        // Validación de fecha de emisión (Regla SUNAT: hasta 3 días hacia atrás, no fecha futura)
        if (!empty($data['emitido_en'])) {
            $fechaEmision = \Carbon\Carbon::parse($data['emitido_en']);
            $hoy = today();
            $diasMaximos = config('transporte.sunat.dias_maximos_retroactivos', 3);
            $limiteAtras = $hoy->copy()->subDays($diasMaximos)->startOfDay();

            if ($fechaEmision->startOfDay()->lt($limiteAtras)) {
                throw new DomainException("SUNAT no permite emitir comprobantes con más de {$diasMaximos} días de retroactividad (Fecha mínima permitida: " . $limiteAtras->format('d/m/Y') . ").");
            }

            if ($fechaEmision->startOfDay()->gt($hoy->endOfDay())) {
                throw new DomainException("No se puede emitir un comprobante con fecha futura a la actual.");
            }
        }
    }

    /**
     * Crea un ticket "simplificado": sin viaje/asiento/tarifa obligatorios.
     * El origen/destino se resuelven desde el catálogo de Lugares y el
     * precio lo ingresa directamente quien vende (conductor/counter/admin).
     */
    public function create(array $data): Ticket
    {
        $user = auth()->user();

        // 1. Validar reglas de conductor si aplica
        if ($user) {
            $this->validarLimitesConductor($user, (float) ($data['precio'] ?? 0));
        }

        // 2. Resolver cliente
        $cliente = $this->clienteService->resolver(
            $data['dni_pasajero'] ?? null,
            $data['nombre_pasajero'] ?? null,
            $data['telefono_pasajero'] ?? null,
        );

        // 3. Validar reglas SUNAT y comprobantes
        $this->validarReglasSunat($data, $cliente);

        $origenLugar = Lugar::find($data['lugar_origen_id']);
        $destinoLugar = Lugar::find($data['lugar_destino_id']);

        $trip = !empty($data['trip_id']) ? Trip::find($data['trip_id']) : null;

        return DB::transaction(function () use ($data, $cliente, $origenLugar, $destinoLugar, $trip, $user) {
            $ticket = Ticket::create([
                'uuid_local'              => $data['uuid_local'],
                'trip_id'                 => $trip?->id,
                'user_id'                 => $user?->id,
                'branch_id'               => $user?->branch_id,
                'cliente_id'              => $cliente?->id,
                'vehicle_id'              => $data['vehicle_id'] ?? null,
                'lugar_origen_id'         => $origenLugar?->id,
                'lugar_destino_id'        => $destinoLugar?->id,
                'ida_vuelta'              => $data['ida_vuelta'] ?? false,
                'concepto'                => $data['concepto'] ?? null,
                'origen_tramo'            => $origenLugar?->nombre,
                'destino_tramo'           => $destinoLugar?->nombre,
                'dni_pasajero'            => $cliente?->documento,
                'nombre_pasajero'         => $cliente?->nombre,
                'placa_vehiculo'          => $data['placa_vehiculo'] ?? null,
                'precio'                  => $data['precio'],
                'estado_pago'             => $data['estado_pago'] ?? 'pagado',
                'estado'                  => 'confirmado',
                'metodo_pago'             => $data['metodo_pago'],
                'tipo_documento'          => $data['tipo_documento'],
                'documento_facturacion'   => $cliente?->tipo_documento === 'RUC' ? $cliente->documento : null,
                'nombre_facturacion'      => $cliente?->tipo_documento === 'RUC' ? $cliente->nombre : null,
                'sincronizado'            => false,
                'emitido_en_contingencia' => $data['emitido_en_contingencia'] ?? false,
                'emitido_en'              => $data['emitido_en'],
            ]);

            // Intentar CPE si no es contingencia
            if (in_array($ticket->tipo_documento, ['BOLETA', 'FACTURA']) && !$ticket->emitido_en_contingencia) {
                try {
                    $res = $this->greenter->emitirComprobante($ticket);

                    if ($res['status']) {
                        $ticket->update([
                            'serie_cpe'       => $res['serie'],
                            'correlativo_cpe' => $res['correlativo'],
                            'hash_cpe'        => $res['hash'] ?? null,
                            'cdr_status'      => $res['cdr'],
                            'cdr_descripcion' => $res['descripcion'] ?? null,
                            'sincronizado'    => true,
                            'sincronizado_en' => now(),
                        ]);
                    }
                } catch (\Exception $e) {
                    $ticket->update(['tipo_documento' => 'TICKET_INTERNO']);
                }
            }

            return $ticket->fresh();
        });
    }
}
