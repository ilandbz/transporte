<?php

namespace App\Services;

use App\Models\CpeError;
use App\Models\Lugar;
use App\Models\Ticket;
use App\Models\Trip;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class TicketService
{
    public const TZ_PERU = 'America/Lima';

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
     * Retorna el estado y cupo disponible para el conductor en el día actual (America/Lima).
     */
    public function obtenerResumenConductorHoy(User $user): array
    {
        $appTz = (string) (config('app.timezone') ?: 'UTC');
        $hoyLima = Carbon::now(self::TZ_PERU)->startOfDay();
        $inicioHoy = $hoyLima->copy()->setTimezone($appTz)->format('Y-m-d H:i:s');
        $finHoy = $hoyLima->copy()->addDay()->setTimezone($appTz)->format('Y-m-d H:i:s');

        $stats = Ticket::where('user_id', $user->id)
            ->where(function (Builder $q) use ($inicioHoy, $finHoy): void {
                $q->where(function (Builder $qEmitido) use ($inicioHoy, $finHoy): void {
                    $qEmitido->whereNotNull('emitido_en')
                        ->where('emitido_en', '>=', $inicioHoy)
                        ->where('emitido_en', '<', $finHoy);
                })->orWhere(function (Builder $qCreated) use ($inicioHoy, $finHoy): void {
                    $qCreated->whereNull('emitido_en')
                        ->where('created_at', '>=', $inicioHoy)
                        ->where('created_at', '<', $finHoy);
                });
            })
            ->whereRaw("COALESCE(estado, '') != 'anulado'")
            ->selectRaw('COUNT(*) as total_tickets, COALESCE(SUM(precio), 0) as total_monto')
            ->first();

        $emitidos = (int) ($stats->total_tickets ?? 0);
        $monto    = round((float) ($stats->total_monto ?? 0.0), 2);

        $maxTickets = (int) config('transporte.conductor.max_tickets_diarios', 10);
        $maxMonto   = round((float) config('transporte.conductor.max_monto_diario', 600.00), 2);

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
            $esFacturaORuc = $data['tipo_documento'] === 'FACTURA' || $cliente?->tipo_documento === 'RUC';
            $docFacturacion = $esFacturaORuc
                ? ($data['documento_facturacion'] ?? $cliente?->documento ?? $data['dni_pasajero'] ?? null)
                : null;
            $nombreFacturacion = $esFacturaORuc
                ? ($data['nombre_facturacion'] ?? $cliente?->nombre ?? $data['nombre_pasajero'] ?? null)
                : null;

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
                'documento_facturacion'   => $docFacturacion,
                'nombre_facturacion'      => $nombreFacturacion,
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
                    } else {
                        // Si SUNAT devolvió CDR de rechazo (código != 0), conservar serie/correlativo/CDR
                        if (!empty($res['serie']) && $res['correlativo'] !== null && $res['cdr'] !== null) {
                            $ticket->update([
                                'serie_cpe'       => $res['serie'],
                                'correlativo_cpe' => $res['correlativo'],
                                'hash_cpe'        => $res['hash'] ?? null,
                                'cdr_status'      => $res['cdr'],
                                'cdr_descripcion' => $res['descripcion'] ?? $res['error'] ?? null,
                            ]);
                        }

                        CpeError::create([
                            'documento_type'  => Ticket::class,
                            'documento_id'    => $ticket->id,
                            'error_mensaje'   => (string) ($res['error'] ?? 'SUNAT retornó status false'),
                            'payload_enviado' => $res,
                            'intentos'        => 1,
                            'ultimo_intento'  => now(),
                        ]);
                    }
                } catch (\Exception $e) {
                    CpeError::create([
                        'documento_type'  => Ticket::class,
                        'documento_id'    => $ticket->id,
                        'error_mensaje'   => $e->getMessage(),
                        'payload_enviado' => [],
                        'intentos'        => 1,
                        'ultimo_intento'  => now(),
                    ]);
                }
            }

            return $ticket->fresh();
        });
    }

    /**
     * Anula un comprobante aplicando control de permisos por rol, idempotencia
     * y flujo fiscal SUNAT (RA/RC dentro de 7 días o Nota de Crédito tipo 07 motivo 01).
     *
     * @return array{ticket: Ticket, message: string}
     *
     * @throws AuthorizationException
     * @throws DomainException
     */
    public function anular(Ticket $ticket, User $actor, string $motivo): array
    {
        $this->validarPermisoAnulacion($ticket, $actor);

        if ($ticket->estado === 'anulado') {
            throw new DomainException('Este comprobante ya se encuentra anulado.');
        }

        $motivoLimpio = trim($motivo);
        $ahora = now();

        // Caso 1: Ticket interno (no es comprobante electrónico SUNAT)
        if ($ticket->tipo_documento === 'TICKET_INTERNO') {
            $ticket->update([
                'estado'           => 'anulado',
                'motivo_anulacion' => $motivoLimpio,
                'anulado_por'      => $actor->id,
                'anulado_en'       => $ahora,
                'estado_sunat'     => null,
            ]);

            $this->liberarAsientoSiCorresponde($ticket);

            return [
                'ticket'  => $ticket->fresh(),
                'message' => 'Ticket interno anulado correctamente.',
            ];
        }

        // Caso 2: BOLETA / FACTURA no aceptada por SUNAT (pendiente, rechazada o no enviada)
        $aceptadoSunat = in_array($ticket->tipo_documento, ['BOLETA', 'FACTURA'], true)
            && $ticket->cdr_status === '0'
            && !empty($ticket->serie_cpe)
            && $ticket->correlativo_cpe !== null;

        if (!$aceptadoSunat) {
            $ticket->update([
                'estado'           => 'anulado',
                'motivo_anulacion' => $motivoLimpio,
                'anulado_por'      => $actor->id,
                'anulado_en'       => $ahora,
                'estado_sunat'     => 'anulado_local',
            ]);

            $this->liberarAsientoSiCorresponde($ticket);

            $etiqueta = $ticket->tipo_documento === 'FACTURA' ? 'Factura' : 'Boleta';
            $identificador = $ticket->serie_cpe ? " {$ticket->numero_completo}" : '';

            return [
                'ticket'  => $ticket->fresh(),
                'message' => "{$etiqueta}{$identificador} anulada localmente (no fue aceptada por SUNAT).",
            ];
        }

        // Caso 3: BOLETA / FACTURA ya aceptada por SUNAT -> RA/RC (<= 7 días) o Nota de Crédito 07 (> 7 días)
        $res = $this->greenter->anularComprobante($ticket, $motivoLimpio);

        if (!($res['status'] ?? false)) {
            $detalleError = (string) ($res['error'] ?? $res['descripcion'] ?? 'Error desconocido en SUNAT');

            // Registrar rechazo sin marcar el comprobante como anulado ni alterar cdr_status original
            $ticket->update([
                'estado_sunat' => 'baja_rechazada',
            ]);

            CpeError::create([
                'documento_type'  => Ticket::class,
                'documento_id'    => $ticket->id,
                'error_mensaje'   => "Rechazo anulación SUNAT: {$detalleError}",
                'payload_enviado' => [
                    'accion'         => 'anular',
                    'motivo'         => $motivoLimpio,
                    'cdr'            => $res['cdr'] ?? null,
                    'documento_baja' => $res['documento_baja_intentado'] ?? null,
                    'ticket_sunat'   => $res['ticket_sunat'] ?? null,
                ],
                'intentos'        => 1,
                'ultimo_intento'  => $ahora,
            ]);

            throw new DomainException("SUNAT rechazó la anulación: {$detalleError}");
        }

        $estadoSunat = (string) ($res['estado_sunat'] ?? 'baja_aceptada');

        $ticket->update([
            'estado'              => 'anulado',
            'motivo_anulacion'    => $motivoLimpio,
            'anulado_por'         => $actor->id,
            'anulado_en'          => $ahora,
            'estado_sunat'        => $estadoSunat,
            'documento_baja'      => $res['documento_baja'] ?? null,
            'nota_credito_numero' => $res['nota_credito_numero'] ?? null,
            'cdr_descripcion'     => $res['descripcion'] ?? $ticket->cdr_descripcion,
        ]);

        $this->liberarAsientoSiCorresponde($ticket);

        $ticketActualizado = $ticket->fresh();
        $etiqueta = $ticketActualizado->tipo_documento === 'FACTURA' ? 'Factura' : 'Boleta';
        $numero = $ticketActualizado->numero_completo;

        $mensaje = match ($estadoSunat) {
            'nc_emitida'    => "{$etiqueta} {$numero} anulada correctamente (Nota de Crédito {$ticketActualizado->nota_credito_numero} emitida en SUNAT).",
            'baja_enviada'  => "{$etiqueta} {$numero} anulada correctamente (enviada a baja SUNAT).",
            default         => "{$etiqueta} {$numero} anulada correctamente (baja aceptada por SUNAT).",
        };

        return [
            'ticket'  => $ticketActualizado,
            'message' => $mensaje,
        ];
    }

    /**
     * Valida permisos de anulación por rol:
     * - admin: puede anular cualquier comprobante de la empresa.
     * - conductor / counter: solo sus propios comprobantes emitidos el mismo día (America/Lima).
     *
     * @throws AuthorizationException
     */
    private function validarPermisoAnulacion(Ticket $ticket, User $actor): void
    {
        if ($actor->role === 'admin') {
            return;
        }

        $esPropio = (int) $ticket->user_id === (int) $actor->id;

        $fechaEmisionLima = ($ticket->emitido_en ?? $ticket->created_at)
            ?->copy()
            ->setTimezone(self::TZ_PERU)
            ->toDateString();

        $hoyLima = Carbon::now(self::TZ_PERU)->toDateString();
        $esMismoDia = $fechaEmisionLima !== null && $fechaEmisionLima === $hoyLima;

        if (!$esPropio || !$esMismoDia) {
            throw new AuthorizationException(
                'Solo un administrador puede anular comprobantes de fechas anteriores o de otro usuario.'
            );
        }
    }

    private function liberarAsientoSiCorresponde(Ticket $ticket): void
    {
        if ($ticket->trip && $ticket->numero_asiento !== null) {
            $ticket->trip->liberarAsiento((int) $ticket->numero_asiento);
        }
    }
}
