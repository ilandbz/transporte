<?php

namespace App\Services;

use App\Models\Jornada;
use App\Models\Lugar;
use App\Models\Package;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class AdminDashboardService
{
    public const TZ_PERU = 'America/Lima';

    /**
     * Calcula todas las métricas del Dashboard del Panel Administrador
     * directamente en SQL, usando la zona horaria de Perú (America/Lima).
     *
     * @return array<string, mixed>
     */
    public function obtenerDashboard(?string $fecha = null): array
    {
        $fechaLima = $this->resolverFechaLima($fecha);
        [$inicioHoy, $finHoy] = $this->rangoDiaEnDb($fechaLima);
        [$inicioAyer, $finAyer] = $this->rangoDiaEnDb($fechaLima->copy()->subDay());

        // 1. Resumen de pasajes del día (SQL agregado)
        $ticketStats = $this->aplicarFiltroRangoFecha(Ticket::query(), $inicioHoy, $finHoy)
            ->toBase()
            ->selectRaw("
                COALESCE(SUM(CASE WHEN COALESCE(estado, '') != 'anulado' THEN precio ELSE 0 END), 0) AS recaudacion_pasajes,
                COALESCE(SUM(CASE WHEN COALESCE(estado, '') != 'anulado' THEN 1 ELSE 0 END), 0) AS pasajes_emitidos,
                COALESCE(SUM(CASE WHEN estado = 'anulado' THEN 1 ELSE 0 END), 0) AS pasajes_anulados
            ")
            ->first();

        $recaudacionPasajes = round((float) ($ticketStats->recaudacion_pasajes ?? 0), 2);
        $pasajesEmitidos = (int) ($ticketStats->pasajes_emitidos ?? 0);
        $pasajesAnulados = (int) ($ticketStats->pasajes_anulados ?? 0);

        // 2. Resumen de encomiendas del día (SQL agregado)
        $packageStats = $this->aplicarFiltroRangoFecha(Package::query(), $inicioHoy, $finHoy)
            ->toBase()
            ->selectRaw("
                COALESCE(SUM(CASE WHEN COALESCE(estado, '') != 'anulado' AND estado_pago = 'pagado' THEN precio ELSE 0 END), 0) AS recaudacion_encomiendas_pagadas,
                COALESCE(SUM(CASE WHEN COALESCE(estado, '') != 'anulado' THEN 1 ELSE 0 END), 0) AS encomiendas_registradas,
                COALESCE(SUM(CASE WHEN estado = 'en_transito' THEN 1 ELSE 0 END), 0) AS encomiendas_en_transito,
                COALESCE(SUM(CASE WHEN COALESCE(estado, '') != 'anulado' AND estado_pago = 'por_cobrar' THEN 1 ELSE 0 END), 0) AS encomiendas_por_cobrar_cantidad,
                COALESCE(SUM(CASE WHEN COALESCE(estado, '') != 'anulado' AND estado_pago = 'por_cobrar' THEN precio ELSE 0 END), 0) AS encomiendas_por_cobrar_monto
            ")
            ->first();

        $recaudacionEncomiendasPagadas = round((float) ($packageStats->recaudacion_encomiendas_pagadas ?? 0), 2);
        $recaudacionTotal = round($recaudacionPasajes + $recaudacionEncomiendasPagadas, 2);

        // 3. Comparativa con ayer (SQL agregado)
        $recaudacionPasajesAyer = (float) ($this->aplicarFiltroRangoFecha(Ticket::query(), $inicioAyer, $finAyer)
            ->whereRaw("COALESCE(estado, '') != 'anulado'")
            ->toBase()
            ->selectRaw('COALESCE(SUM(precio), 0) AS total')
            ->value('total') ?? 0);

        $recaudacionEncomiendasAyer = (float) ($this->aplicarFiltroRangoFecha(Package::query(), $inicioAyer, $finAyer)
            ->whereRaw("COALESCE(estado, '') != 'anulado'")
            ->where('estado_pago', 'pagado')
            ->toBase()
            ->selectRaw('COALESCE(SUM(precio), 0) AS total')
            ->value('total') ?? 0);

        $recaudacionTotalAyer = round($recaudacionPasajesAyer + $recaudacionEncomiendasAyer, 2);

        if ($recaudacionTotalAyer > 0.0) {
            $variacionPorcentual = round((($recaudacionTotal - $recaudacionTotalAyer) / $recaudacionTotalAyer) * 100, 2);
        } else {
            $variacionPorcentual = $recaudacionTotal > 0.0 ? 100.0 : 0.0;
        }

        // 4. Operación actual de flota y catálogo (SQL agregado)
        $lugaresStats = Lugar::query()
            ->toBase()
            ->selectRaw('COUNT(*) AS total, COALESCE(SUM(CASE WHEN activo = 1 THEN 1 ELSE 0 END), 0) AS activos')
            ->first();

        $operacion = [
            'vehiculos_activos'   => Vehicle::where('activo', true)->count(),
            'jornadas_activas'    => Jornada::where('estado', 'activa')->count(),
            'conductores_activos' => User::where('role', 'conductor')->count(),
            'lugares_activos'     => (int) ($lugaresStats->activos ?? 0),
            'lugares_total'       => (int) ($lugaresStats->total ?? 0),
        ];

        // 5. Desglose por método de pago del día (excluyendo anulados)
        $metodoRows = $this->aplicarFiltroRangoFecha(Ticket::query(), $inicioHoy, $finHoy)
            ->whereRaw("COALESCE(estado, '') != 'anulado'")
            ->toBase()
            ->selectRaw('metodo_pago, COALESCE(SUM(precio), 0) AS total')
            ->groupBy('metodo_pago')
            ->pluck('total', 'metodo_pago');

        $porMetodoPago = [
            'efectivo'      => round((float) ($metodoRows['efectivo'] ?? 0), 2),
            'yape'          => round((float) ($metodoRows['yape'] ?? 0), 2),
            'plin'          => round((float) ($metodoRows['plin'] ?? 0), 2),
            'transferencia' => round((float) ($metodoRows['transferencia'] ?? 0), 2),
        ];

        // 6. Desglose por tipo de documento del día (excluyendo anulados)
        $tipoDocRows = $this->aplicarFiltroRangoFecha(Ticket::query(), $inicioHoy, $finHoy)
            ->whereRaw("COALESCE(estado, '') != 'anulado'")
            ->toBase()
            ->selectRaw('tipo_documento, COUNT(*) AS cantidad, COALESCE(SUM(precio), 0) AS monto')
            ->groupBy('tipo_documento')
            ->get()
            ->keyBy('tipo_documento');

        $porTipoDocumento = [];
        foreach (['BOLETA', 'FACTURA', 'TICKET_INTERNO'] as $tipo) {
            $row = $tipoDocRows->get($tipo);
            $porTipoDocumento[$tipo] = [
                'cantidad' => (int) ($row->cantidad ?? 0),
                'monto'    => round((float) ($row->monto ?? 0), 2),
            ];
        }

        // 7. Estado de CPE pendientes y rechazados SUNAT (global)
        $sunatStats = Ticket::query()
            ->whereIn('tipo_documento', ['BOLETA', 'FACTURA'])
            ->toBase()
            ->selectRaw("
                COALESCE(SUM(CASE WHEN COALESCE(estado, '') != 'anulado' AND cdr_status IS NULL THEN 1 ELSE 0 END), 0) AS cpe_pendientes_envio,
                COALESCE(SUM(CASE WHEN COALESCE(estado, '') != 'anulado' AND cdr_status IS NOT NULL AND cdr_status != '0' THEN 1 ELSE 0 END), 0) AS cpe_rechazados
            ")
            ->first();

        $sunatPendientes = [
            'cpe_pendientes_envio' => (int) ($sunatStats->cpe_pendientes_envio ?? 0),
            'cpe_rechazados'       => (int) ($sunatStats->cpe_rechazados ?? 0),
        ];

        // 8. Últimos 5 pasajes del día seleccionado
        $ultimosPasajes = $this->aplicarFiltroRangoFecha(Ticket::query(), $inicioHoy, $finHoy)
            ->with(['lugarOrigen:id,nombre', 'lugarDestino:id,nombre'])
            ->orderByRaw('COALESCE(emitido_en, created_at) DESC')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(fn (Ticket $ticket): array => [
                'id'              => (int) $ticket->id,
                'tipo_documento'  => $ticket->tipo_documento,
                'numero_completo' => $ticket->numero_completo,
                'nombre_pasajero' => $ticket->nombre_pasajero,
                'origen_tramo'    => $ticket->origen_tramo ?? $ticket->lugarOrigen?->nombre,
                'destino_tramo'   => $ticket->destino_tramo ?? $ticket->lugarDestino?->nombre,
                'precio'          => round((float) $ticket->precio, 2),
                'metodo_pago'     => $ticket->metodo_pago,
                'estado'          => $ticket->estado,
                'emitido_en'      => ($ticket->emitido_en ?? $ticket->created_at)
                    ?->copy()
                    ->setTimezone(self::TZ_PERU)
                    ->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'fecha' => $fechaLima->toDateString(),
            'resumen_hoy' => [
                'recaudacion_total'               => $recaudacionTotal,
                'recaudacion_pasajes'             => $recaudacionPasajes,
                'recaudacion_encomiendas_pagadas' => $recaudacionEncomiendasPagadas,
                'pasajes_emitidos'                => $pasajesEmitidos,
                'pasajes_anulados'                => $pasajesAnulados,
                'encomiendas_registradas'         => (int) ($packageStats->encomiendas_registradas ?? 0),
                'encomiendas_en_transito'         => (int) ($packageStats->encomiendas_en_transito ?? 0),
                'encomiendas_por_cobrar_cantidad' => (int) ($packageStats->encomiendas_por_cobrar_cantidad ?? 0),
                'encomiendas_por_cobrar_monto'    => round((float) ($packageStats->encomiendas_por_cobrar_monto ?? 0), 2),
            ],
            'comparativa_ayer' => [
                'recaudacion_total_ayer' => $recaudacionTotalAyer,
                'variacion_porcentual'   => $variacionPorcentual,
            ],
            'operacion'          => $operacion,
            'por_metodo_pago'    => $porMetodoPago,
            'por_tipo_documento' => $porTipoDocumento,
            'sunat_pendientes'   => $sunatPendientes,
            'ultimos_pasajes'    => $ultimosPasajes,
        ];
    }

    /**
     * Devuelve todas las jornadas activas de la empresa con su conductor,
     * vehículo y última posición GPS registrada.
     *
     * @return array<int, array<string, mixed>>
     */
    public function obtenerJornadasActivas(): array
    {
        return Jornada::query()
            ->where('estado', 'activa')
            ->with([
                'conductor:id,name',
                'vehicle:id,placa,marca,modelo',
                'ultimaPosicion',
            ])
            ->orderByDesc('iniciado_en')
            ->orderByDesc('id')
            ->get()
            ->map(function (Jornada $jornada): array {
                $posicion = $jornada->ultimaPosicion;

                return [
                    'id' => (int) $jornada->id,
                    'conductor' => $jornada->conductor ? [
                        'id'   => (int) $jornada->conductor->id,
                        'name' => $jornada->conductor->name,
                    ] : null,
                    'vehicle' => $jornada->vehicle ? [
                        'id'     => (int) $jornada->vehicle->id,
                        'placa'  => $jornada->vehicle->placa,
                        'marca'  => $jornada->vehicle->marca,
                        'modelo' => $jornada->vehicle->modelo,
                    ] : null,
                    'iniciada_en' => $jornada->iniciado_en
                        ?->copy()
                        ->setTimezone(self::TZ_PERU)
                        ->toIso8601String(),
                    'ultima_posicion' => $posicion ? [
                        'lat'           => (float) $posicion->lat,
                        'lng'           => (float) $posicion->lng,
                        'velocidad_kmh' => $posicion->velocidad_kmh !== null
                            ? (float) $posicion->velocidad_kmh
                            : null,
                        'registrado_en' => $posicion->registrado_en
                            ->copy()
                            ->setTimezone(self::TZ_PERU)
                            ->toIso8601String(),
                    ] : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Devuelve el estado del cupo diario de cada conductor activo.
     *
     * @return array<int, array<string, mixed>>
     */
    public function obtenerResumenConductores(?string $fecha = null): array
    {
        $fechaLima = $this->resolverFechaLima($fecha);
        [$inicioHoy, $finHoy] = $this->rangoDiaEnDb($fechaLima);

        $maxTickets = (int) config('transporte.conductor.max_tickets_diarios', 10);
        $maxMonto = round((float) config('transporte.conductor.max_monto_diario', 600.00), 2);

        $conductores = User::query()
            ->where('role', 'conductor')
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name']);

        if ($conductores->isEmpty()) {
            return [];
        }

        $statsPorConductor = $this->aplicarFiltroRangoFecha(Ticket::query(), $inicioHoy, $finHoy)
            ->whereIn('user_id', $conductores->pluck('id'))
            ->whereRaw("COALESCE(estado, '') != 'anulado'")
            ->toBase()
            ->selectRaw('user_id, COUNT(*) AS total_tickets, COALESCE(SUM(precio), 0) AS total_monto')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        return $conductores->map(function (User $conductor) use ($statsPorConductor, $maxTickets, $maxMonto): array {
            $stats = $statsPorConductor->get($conductor->id);
            $emitidos = (int) ($stats->total_tickets ?? 0);
            $monto = round((float) ($stats->total_monto ?? 0.0), 2);

            return [
                'conductor_id'      => (int) $conductor->id,
                'nombre'            => $conductor->name,
                'tickets_emitidos'  => $emitidos,
                'tickets_restantes' => max(0, $maxTickets - $emitidos),
                'limite_tickets'    => $maxTickets,
                'monto_acumulado'   => $monto,
                'monto_disponible'  => max(0.0, round($maxMonto - $monto, 2)),
                'limite_monto'      => $maxMonto,
                'puede_vender'      => ($emitidos < $maxTickets) && ($monto < $maxMonto),
            ];
        })->values()->all();
    }

    /**
     * Convierte un día calendario en America/Lima al rango [inicio, finExclusivo)
     * en la zona horaria de almacenamiento de la aplicación (DB).
     *
     * @return array{0: string, 1: string}
     */
    public function rangoDiaEnDb(Carbon $fechaLima): array
    {
        $appTz = (string) (config('app.timezone') ?: 'UTC');
        $inicio = $fechaLima->copy()->startOfDay()->setTimezone($appTz)->format('Y-m-d H:i:s');
        $finExclusivo = $fechaLima->copy()->addDay()->startOfDay()->setTimezone($appTz)->format('Y-m-d H:i:s');

        return [$inicio, $finExclusivo];
    }

    /**
     * Aplica filtro de rango de fechas sobre emitido_en (con fallback a created_at si emitido_en es nulo).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function aplicarFiltroRangoFecha(Builder $query, ?string $inicioDb, ?string $finExclusivoDb): Builder
    {
        if ($inicioDb === null && $finExclusivoDb === null) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($inicioDb, $finExclusivoDb): void {
            $q->where(function (Builder $qEmitido) use ($inicioDb, $finExclusivoDb): void {
                $qEmitido->whereNotNull('emitido_en');
                if ($inicioDb !== null) {
                    $qEmitido->where('emitido_en', '>=', $inicioDb);
                }
                if ($finExclusivoDb !== null) {
                    $qEmitido->where('emitido_en', '<', $finExclusivoDb);
                }
            })->orWhere(function (Builder $qCreated) use ($inicioDb, $finExclusivoDb): void {
                $qCreated->whereNull('emitido_en');
                if ($inicioDb !== null) {
                    $qCreated->where('created_at', '>=', $inicioDb);
                }
                if ($finExclusivoDb !== null) {
                    $qCreated->where('created_at', '<', $finExclusivoDb);
                }
            });
        });
    }

    /**
     * Aplica filtros opcionales (?fecha, ?desde, ?hasta, ?estado) en zona horaria America/Lima.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     * @param  Builder<TModel>  $query
     * @param  array<string, mixed>  $filtros
     * @return Builder<TModel>
     */
    public function aplicarFiltrosListado(Builder $query, array $filtros): Builder
    {
        $appTz = (string) (config('app.timezone') ?: 'UTC');

        if (! empty($filtros['fecha'])) {
            $fechaLima = Carbon::createFromFormat('Y-m-d', (string) $filtros['fecha'], self::TZ_PERU)->startOfDay();
            [$inicio, $finExclusivo] = $this->rangoDiaEnDb($fechaLima);
            $this->aplicarFiltroRangoFecha($query, $inicio, $finExclusivo);
        } else {
            $inicio = ! empty($filtros['desde'])
                ? Carbon::createFromFormat('Y-m-d', (string) $filtros['desde'], self::TZ_PERU)
                    ->startOfDay()
                    ->setTimezone($appTz)
                    ->format('Y-m-d H:i:s')
                : null;

            $finExclusivo = ! empty($filtros['hasta'])
                ? Carbon::createFromFormat('Y-m-d', (string) $filtros['hasta'], self::TZ_PERU)
                    ->addDay()
                    ->startOfDay()
                    ->setTimezone($appTz)
                    ->format('Y-m-d H:i:s')
                : null;

            $this->aplicarFiltroRangoFecha($query, $inicio, $finExclusivo);
        }

        if (! empty($filtros['estado'])) {
            $query->where('estado', (string) $filtros['estado']);
        }

        return $query;
    }

    private function resolverFechaLima(?string $fecha): Carbon
    {
        if ($fecha !== null && $fecha !== '') {
            return Carbon::createFromFormat('Y-m-d', $fecha, self::TZ_PERU)->startOfDay();
        }

        return Carbon::now(self::TZ_PERU)->startOfDay();
    }
}
