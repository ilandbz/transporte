<?php

namespace Tests\Feature\Api;

use App\Models\GpsTrack;
use App\Models\Jornada;
use App\Models\Lugar;
use App\Models\Package;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $conductor;

    private User $counter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin Principal',
            'role' => 'admin',
        ]);

        $this->conductor = User::factory()->create([
            'name' => 'Carlos Ramos',
            'role' => 'conductor',
        ]);

        $this->counter = User::factory()->create([
            'name' => 'Maria Counter',
            'role' => 'counter',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_unauthenticated_users_receive_401_on_admin_endpoints(): void
    {
        $this->getJson('/api/v1/admin/dashboard')->assertUnauthorized();
        $this->getJson('/api/v1/admin/jornadas/activas')->assertUnauthorized();
        $this->getJson('/api/v1/admin/conductores/resumen')->assertUnauthorized();
    }

    public function test_conductor_and_counter_receive_403_on_admin_endpoints(): void
    {
        foreach ([$this->conductor, $this->counter] as $nonAdmin) {
            Sanctum::actingAs($nonAdmin);

            $this->getJson('/api/v1/admin/dashboard')
                ->assertForbidden()
                ->assertJson(['error' => 'No autorizado. Solo administradores.']);

            $this->getJson('/api/v1/admin/jornadas/activas')
                ->assertForbidden()
                ->assertJson(['error' => 'No autorizado. Solo administradores.']);

            $this->getJson('/api/v1/admin/conductores/resumen')
                ->assertForbidden()
                ->assertJson(['error' => 'No autorizado. Solo administradores.']);
        }
    }

    public function test_admin_dashboard_returns_accurate_metrics_and_exact_json_types(): void
    {
        Sanctum::actingAs($this->admin);

        // Operación: vehículos, lugares, jornadas, conductores
        $vehiculoActivo1 = $this->crearVehiculo('ABC-101', true);
        $this->crearVehiculo('ABC-102', true);
        $this->crearVehiculo('XYZ-999', false);

        $lima = Lugar::create(['nombre' => 'LIMA', 'activo' => true]);
        $huancayo = Lugar::create(['nombre' => 'HUANCAYO', 'activo' => true]);
        Lugar::create(['nombre' => 'INACTIVO', 'activo' => false]);

        $conductor2 = User::factory()->create([
            'name' => 'Pedro Lopez',
            'role' => 'conductor',
        ]);

        Jornada::create([
            'user_id'     => $this->conductor->id,
            'vehicle_id'  => $vehiculoActivo1->id,
            'fecha'       => '2026-12-02',
            'estado'      => 'activa',
            'iniciado_en' => Carbon::parse('2026-12-02 07:00:00', 'America/Lima')->utc(),
        ]);

        Jornada::create([
            'user_id'     => $conductor2->id,
            'vehicle_id'  => $vehiculoActivo1->id,
            'fecha'       => '2026-12-02',
            'estado'      => 'cerrada',
            'iniciado_en' => Carbon::parse('2026-12-02 06:00:00', 'America/Lima')->utc(),
            'cerrado_en'  => Carbon::parse('2026-12-02 12:00:00', 'America/Lima')->utc(),
        ]);

        // Pasajes de AYER (2026-12-01 America/Lima): 150.00 válido + 100.00 anulado (excluido)
        $this->crearTicket([
            'user_id'        => $this->conductor->id,
            'precio'         => 150.00,
            'estado'         => 'confirmado',
            'metodo_pago'    => 'efectivo',
            'tipo_documento' => 'BOLETA',
            'cdr_status'     => '0',
            'sincronizado'   => true,
            'emitido_en'     => Carbon::parse('2026-12-01 18:00:00', 'America/Lima')->utc(),
        ]);

        $this->crearTicket([
            'user_id'        => $this->conductor->id,
            'precio'         => 100.00,
            'estado'         => 'anulado',
            'metodo_pago'    => 'efectivo',
            'tipo_documento' => 'BOLETA',
            'emitido_en'     => Carbon::parse('2026-12-01 19:00:00', 'America/Lima')->utc(),
        ]);

        // Encomienda pagada de AYER: 50.00 -> Total ayer = 200.00
        $this->crearEncomienda([
            'user_id'     => $this->conductor->id,
            'precio'      => 50.00,
            'estado'      => 'entregado',
            'estado_pago' => 'pagado',
            'emitido_en'  => Carbon::parse('2026-12-01 14:00:00', 'America/Lima')->utc(),
        ]);

        // Pasajes de HOY (2026-12-02 America/Lima):
        // 1) BOLETA efectivo 100.00 aceptada
        $this->crearTicket([
            'user_id'         => $this->conductor->id,
            'lugar_origen_id' => $lima->id,
            'lugar_destino_id'=> $huancayo->id,
            'origen_tramo'    => 'LIMA',
            'destino_tramo'   => 'HUANCAYO',
            'nombre_pasajero' => 'PASAJERO 1',
            'precio'          => 100.00,
            'estado'          => 'confirmado',
            'metodo_pago'     => 'efectivo',
            'tipo_documento'  => 'BOLETA',
            'serie_cpe'       => 'B001',
            'correlativo_cpe' => 1,
            'cdr_status'      => '0',
            'sincronizado'    => true,
            'emitido_en'      => Carbon::parse('2026-12-02 08:00:00', 'America/Lima')->utc(),
        ]);

        // 2) BOLETA yape 50.50 pendiente de envío SUNAT (cdr_status null)
        $this->crearTicket([
            'user_id'         => $this->conductor->id,
            'origen_tramo'    => 'LIMA',
            'destino_tramo'   => 'HUANCAYO',
            'nombre_pasajero' => 'PASAJERO 2',
            'precio'          => 50.50,
            'estado'          => 'confirmado',
            'metodo_pago'     => 'yape',
            'tipo_documento'  => 'BOLETA',
            'cdr_status'      => null,
            'sincronizado'    => false,
            'emitido_en'      => Carbon::parse('2026-12-02 09:00:00', 'America/Lima')->utc(),
        ]);

        // 3) FACTURA plin 75.00 rechazada SUNAT (cdr_status = '2001')
        $this->crearTicket([
            'user_id'         => $this->conductor->id,
            'origen_tramo'    => 'LIMA',
            'destino_tramo'   => 'HUANCAYO',
            'nombre_pasajero' => 'EMPRESA SAC',
            'precio'          => 75.00,
            'estado'          => 'confirmado',
            'metodo_pago'     => 'plin',
            'tipo_documento'  => 'FACTURA',
            'serie_cpe'       => 'F001',
            'correlativo_cpe' => 10,
            'cdr_status'      => '2001',
            'sincronizado'    => false,
            'emitido_en'      => Carbon::parse('2026-12-02 10:00:00', 'America/Lima')->utc(),
        ]);

        // 4) TICKET_INTERNO transferencia 24.50
        $this->crearTicket([
            'user_id'         => $this->conductor->id,
            'origen_tramo'    => 'LIMA',
            'destino_tramo'   => 'HUANCAYO',
            'nombre_pasajero' => 'PASAJERO 4',
            'precio'          => 24.50,
            'estado'          => 'confirmado',
            'metodo_pago'     => 'transferencia',
            'tipo_documento'  => 'TICKET_INTERNO',
            'cdr_status'      => null,
            'sincronizado'    => false,
            'emitido_en'      => Carbon::parse('2026-12-02 11:00:00', 'America/Lima')->utc(),
        ]);

        // 5) Pasaje ANULADO hoy (999.00) -> NO debe sumar a recaudación ni métodos ni tipos ni pendientes SUNAT
        $this->crearTicket([
            'user_id'         => $this->conductor->id,
            'origen_tramo'    => 'LIMA',
            'destino_tramo'   => 'HUANCAYO',
            'nombre_pasajero' => 'PASAJERO ANULADO',
            'precio'          => 999.00,
            'estado'          => 'anulado',
            'metodo_pago'     => 'efectivo',
            'tipo_documento'  => 'BOLETA',
            'cdr_status'      => null,
            'sincronizado'    => false,
            'emitido_en'      => Carbon::parse('2026-12-02 12:00:00', 'America/Lima')->utc(),
        ]);

        // 6) Pasaje emitido a las 22:30 hora Lima (= 03:30 UTC del 3 de diciembre!) -> DEBE contar en 2026-12-02
        $ultimoTicket = $this->crearTicket([
            'user_id'         => $this->conductor->id,
            'origen_tramo'    => 'LIMA',
            'destino_tramo'   => 'HUANCAYO',
            'nombre_pasajero' => 'JUAN PEREZ NOCHE',
            'precio'          => 50.00,
            'estado'          => 'confirmado',
            'metodo_pago'     => 'yape',
            'tipo_documento'  => 'BOLETA',
            'serie_cpe'       => 'B001',
            'correlativo_cpe' => 105,
            'cdr_status'      => '0',
            'sincronizado'    => true,
            'emitido_en'      => Carbon::parse('2026-12-02 22:30:00', 'America/Lima')->utc(),
        ]);

        // Encomiendas de HOY (2026-12-02 America/Lima):
        // 1) pagada en_transito: 80.00
        $this->crearEncomienda([
            'user_id'     => $this->conductor->id,
            'precio'      => 80.00,
            'estado'      => 'en_transito',
            'estado_pago' => 'pagado',
            'emitido_en'  => Carbon::parse('2026-12-02 09:30:00', 'America/Lima')->utc(),
        ]);

        // 2) pagada entregada: 20.00
        $this->crearEncomienda([
            'user_id'     => $this->conductor->id,
            'precio'      => 20.00,
            'estado'      => 'entregado',
            'estado_pago' => 'pagado',
            'emitido_en'  => Carbon::parse('2026-12-02 13:00:00', 'America/Lima')->utc(),
        ]);

        // 3) por_cobrar en_transito: 45.50
        $this->crearEncomienda([
            'user_id'     => $this->conductor->id,
            'precio'      => 45.50,
            'estado'      => 'en_transito',
            'estado_pago' => 'por_cobrar',
            'emitido_en'  => Carbon::parse('2026-12-02 15:00:00', 'America/Lima')->utc(),
        ]);

        // 4) anulada: 500.00 -> excluida
        $this->crearEncomienda([
            'user_id'     => $this->conductor->id,
            'precio'      => 500.00,
            'estado'      => 'anulado',
            'estado_pago' => 'anulado',
            'emitido_en'  => Carbon::parse('2026-12-02 16:00:00', 'America/Lima')->utc(),
        ]);

        // Totales esperados para 2026-12-02:
        // Pasajes válidos: 100 + 50.50 + 75 + 24.50 + 50 = 300.00 (5 emitidos, 1 anulado)
        // Encomiendas pagadas: 80 + 20 = 100.00
        // Recaudación total hoy: 400.00
        // Recaudación total ayer: 200.00 -> variación: ((400 - 200) / 200) * 100 = 100.00%
        $response = $this->getJson('/api/v1/admin/dashboard?fecha=2026-12-02');

        $response->assertOk()
            ->assertJsonStructure([
                'fecha',
                'resumen_hoy' => [
                    'recaudacion_total',
                    'recaudacion_pasajes',
                    'recaudacion_encomiendas_pagadas',
                    'pasajes_emitidos',
                    'pasajes_anulados',
                    'encomiendas_registradas',
                    'encomiendas_en_transito',
                    'encomiendas_por_cobrar_cantidad',
                    'encomiendas_por_cobrar_monto',
                ],
                'comparativa_ayer' => [
                    'recaudacion_total_ayer',
                    'variacion_porcentual',
                ],
                'operacion' => [
                    'vehiculos_activos',
                    'jornadas_activas',
                    'conductores_activos',
                    'lugares_activos',
                    'lugares_total',
                ],
                'por_metodo_pago' => [
                    'efectivo',
                    'yape',
                    'plin',
                    'transferencia',
                ],
                'por_tipo_documento' => [
                    'BOLETA'         => ['cantidad', 'monto'],
                    'FACTURA'        => ['cantidad', 'monto'],
                    'TICKET_INTERNO' => ['cantidad', 'monto'],
                ],
                'sunat_pendientes' => [
                    'cpe_pendientes_envio',
                    'cpe_rechazados',
                ],
                'ultimos_pasajes' => [
                    '*' => [
                        'id',
                        'tipo_documento',
                        'numero_completo',
                        'nombre_pasajero',
                        'origen_tramo',
                        'destino_tramo',
                        'precio',
                        'metodo_pago',
                        'estado',
                        'emitido_en',
                    ],
                ],
            ]);

        $json = $response->json();

        $this->assertSame('2026-12-02', $json['fecha']);

        // Verificar montos exactos y tipos float/int (nunca strings)
        $this->assertIsFloat($json['resumen_hoy']['recaudacion_total']);
        $this->assertSame(400.0, $json['resumen_hoy']['recaudacion_total']);
        $this->assertIsFloat($json['resumen_hoy']['recaudacion_pasajes']);
        $this->assertSame(300.0, $json['resumen_hoy']['recaudacion_pasajes']);
        $this->assertIsFloat($json['resumen_hoy']['recaudacion_encomiendas_pagadas']);
        $this->assertSame(100.0, $json['resumen_hoy']['recaudacion_encomiendas_pagadas']);
        $this->assertSame(5, $json['resumen_hoy']['pasajes_emitidos']);
        $this->assertSame(1, $json['resumen_hoy']['pasajes_anulados']);
        $this->assertSame(3, $json['resumen_hoy']['encomiendas_registradas']);
        $this->assertSame(2, $json['resumen_hoy']['encomiendas_en_transito']);
        $this->assertSame(1, $json['resumen_hoy']['encomiendas_por_cobrar_cantidad']);
        $this->assertIsFloat($json['resumen_hoy']['encomiendas_por_cobrar_monto']);
        $this->assertSame(45.5, $json['resumen_hoy']['encomiendas_por_cobrar_monto']);

        // Comparativa ayer
        $this->assertIsFloat($json['comparativa_ayer']['recaudacion_total_ayer']);
        $this->assertSame(200.0, $json['comparativa_ayer']['recaudacion_total_ayer']);
        $this->assertIsFloat($json['comparativa_ayer']['variacion_porcentual']);
        $this->assertSame(100.0, $json['comparativa_ayer']['variacion_porcentual']);

        // Operación
        $this->assertSame(2, $json['operacion']['vehiculos_activos']);
        $this->assertSame(1, $json['operacion']['jornadas_activas']);
        $this->assertSame(2, $json['operacion']['conductores_activos']);
        $this->assertSame(2, $json['operacion']['lugares_activos']);
        $this->assertSame(3, $json['operacion']['lugares_total']);

        // Por método de pago
        $this->assertSame(100.0, $json['por_metodo_pago']['efectivo']);
        $this->assertSame(100.5, $json['por_metodo_pago']['yape']);
        $this->assertSame(75.0, $json['por_metodo_pago']['plin']);
        $this->assertSame(24.5, $json['por_metodo_pago']['transferencia']);

        // Por tipo de documento
        $this->assertSame(['cantidad' => 3, 'monto' => 200.5], $json['por_tipo_documento']['BOLETA']);
        $this->assertSame(['cantidad' => 1, 'monto' => 75.0], $json['por_tipo_documento']['FACTURA']);
        $this->assertSame(['cantidad' => 1, 'monto' => 24.5], $json['por_tipo_documento']['TICKET_INTERNO']);

        // SUNAT pendientes
        $this->assertSame(1, $json['sunat_pendientes']['cpe_pendientes_envio']);
        $this->assertSame(1, $json['sunat_pendientes']['cpe_rechazados']);

        // Últimos pasajes: máximo 5, el más reciente primero con formato -05:00
        $this->assertCount(5, $json['ultimos_pasajes']);
        $this->assertSame($ultimoTicket->id, $json['ultimos_pasajes'][0]['id']);
        $this->assertSame('B001-00000105', $json['ultimos_pasajes'][0]['numero_completo']);
        $this->assertSame('JUAN PEREZ NOCHE', $json['ultimos_pasajes'][0]['nombre_pasajero']);
        $this->assertIsFloat($json['ultimos_pasajes'][0]['precio']);
        $this->assertSame(50.0, $json['ultimos_pasajes'][0]['precio']);
        $this->assertSame('2026-12-02T22:30:00-05:00', $json['ultimos_pasajes'][0]['emitido_en']);
    }

    public function test_admin_dashboard_uses_america_lima_today_by_default_and_handles_zero_yesterday(): void
    {
        // Simula 2026-12-03 02:00 UTC = 2026-12-02 21:00 America/Lima
        Carbon::setTestNow(Carbon::create(2026, 12, 3, 2, 0, 0, 'UTC'));
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/admin/dashboard');

        $response->assertOk()
            ->assertJsonPath('fecha', '2026-12-02')
            ->assertJsonPath('resumen_hoy.recaudacion_total', 0.0)
            ->assertJsonPath('comparativa_ayer.recaudacion_total_ayer', 0.0)
            ->assertJsonPath('comparativa_ayer.variacion_porcentual', 0.0);

        $this->getJson('/api/v1/admin/dashboard?fecha=invalid-date')->assertUnprocessable();
    }

    public function test_admin_jornadas_activas_returns_active_jornadas_with_latest_gps_or_null(): void
    {
        Sanctum::actingAs($this->admin);

        $conductor2 = User::factory()->create(['name' => 'Luis Diaz', 'role' => 'conductor']);
        $vehiculo1 = $this->crearVehiculo('B1A-111', true, 'Toyota', 'Hiace');
        $vehiculo2 = $this->crearVehiculo('C2B-222', true, 'Mercedes', 'Sprinter');

        $jornadaConGps = Jornada::create([
            'user_id'     => $this->conductor->id,
            'vehicle_id'  => $vehiculo1->id,
            'fecha'       => '2026-12-02',
            'estado'      => 'activa',
            'iniciado_en' => Carbon::parse('2026-12-02 08:00:00', 'America/Lima')->utc(),
        ]);

        GpsTrack::create([
            'jornada_id'    => $jornadaConGps->id,
            'lat'           => -9.9306000,
            'lng'           => -76.2422000,
            'velocidad_kmh' => 45.50,
            'registrado_en' => Carbon::parse('2026-12-02 08:30:00', 'America/Lima')->utc(),
        ]);

        GpsTrack::create([
            'jornada_id'    => $jornadaConGps->id,
            'lat'           => -9.9512345,
            'lng'           => -76.2654321,
            'velocidad_kmh' => 62.25,
            'registrado_en' => Carbon::parse('2026-12-02 09:15:00', 'America/Lima')->utc(),
        ]);

        $jornadaSinGps = Jornada::create([
            'user_id'     => $conductor2->id,
            'vehicle_id'  => $vehiculo2->id,
            'fecha'       => '2026-12-02',
            'estado'      => 'activa',
            'iniciado_en' => Carbon::parse('2026-12-02 09:00:00', 'America/Lima')->utc(),
        ]);

        // Jornada cerrada — no debe aparecer
        Jornada::create([
            'user_id'     => $this->conductor->id,
            'vehicle_id'  => $vehiculo1->id,
            'fecha'       => '2026-12-01',
            'estado'      => 'cerrada',
            'iniciado_en' => Carbon::parse('2026-12-01 07:00:00', 'America/Lima')->utc(),
            'cerrado_en'  => Carbon::parse('2026-12-01 18:00:00', 'America/Lima')->utc(),
        ]);

        $response = $this->getJson('/api/v1/admin/jornadas/activas');

        $response->assertOk();
        $data = $response->json();
        $this->assertCount(2, $data);

        // Ordenadas por iniciado_en DESC: primero jornadaSinGps (09:00), luego jornadaConGps (08:00)
        $this->assertSame($jornadaSinGps->id, $data[0]['id']);
        $this->assertSame(['id' => $conductor2->id, 'name' => 'Luis Diaz'], $data[0]['conductor']);
        $this->assertSame([
            'id'     => $vehiculo2->id,
            'placa'  => 'C2B-222',
            'marca'  => 'Mercedes',
            'modelo' => 'Sprinter',
        ], $data[0]['vehicle']);
        $this->assertSame('2026-12-02T09:00:00-05:00', $data[0]['iniciada_en']);
        $this->assertNull($data[0]['ultima_posicion']);

        $this->assertSame($jornadaConGps->id, $data[1]['id']);
        $this->assertSame(['id' => $this->conductor->id, 'name' => 'Carlos Ramos'], $data[1]['conductor']);
        $this->assertSame('2026-12-02T08:00:00-05:00', $data[1]['iniciada_en']);
        $this->assertIsFloat($data[1]['ultima_posicion']['lat']);
        $this->assertSame(-9.9512345, $data[1]['ultima_posicion']['lat']);
        $this->assertSame(-76.2654321, $data[1]['ultima_posicion']['lng']);
        $this->assertSame(62.25, $data[1]['ultima_posicion']['velocidad_kmh']);
        $this->assertSame('2026-12-02T09:15:00-05:00', $data[1]['ultima_posicion']['registrado_en']);
    }

    public function test_admin_conductores_resumen_returns_daily_quotas_excluding_anulados(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 15:00:00', 'America/Lima'));
        config([
            'transporte.conductor.max_tickets_diarios' => 3,
            'transporte.conductor.max_monto_diario'    => 200.00,
        ]);

        Sanctum::actingAs($this->admin);

        $conductorBloqueado = User::factory()->create([
            'name' => 'Ana Torres',
            'role' => 'conductor',
        ]);

        $conductorSinVentas = User::factory()->create([
            'name' => 'Zulma Perez',
            'role' => 'conductor',
        ]);

        // Ana Torres: alcanza límite de monto (200.00 en 2 tickets) -> puede_vender = false
        $this->crearTicket([
            'user_id'    => $conductorBloqueado->id,
            'precio'     => 120.00,
            'estado'     => 'confirmado',
            'emitido_en' => Carbon::parse('2026-12-02 09:00:00', 'America/Lima')->utc(),
        ]);
        $this->crearTicket([
            'user_id'    => $conductorBloqueado->id,
            'precio'     => 80.00,
            'estado'     => 'confirmado',
            'emitido_en' => Carbon::parse('2026-12-02 10:00:00', 'America/Lima')->utc(),
        ]);

        // Carlos Ramos: 1 ticket válido (50.00), 1 anulado (100.00, ignorado), 1 de ayer (90.00, ignorado)
        $this->crearTicket([
            'user_id'    => $this->conductor->id,
            'precio'     => 50.00,
            'estado'     => 'confirmado',
            'emitido_en' => Carbon::parse('2026-12-02 11:00:00', 'America/Lima')->utc(),
        ]);
        $this->crearTicket([
            'user_id'    => $this->conductor->id,
            'precio'     => 100.00,
            'estado'     => 'anulado',
            'emitido_en' => Carbon::parse('2026-12-02 12:00:00', 'America/Lima')->utc(),
        ]);
        $this->crearTicket([
            'user_id'    => $this->conductor->id,
            'precio'     => 90.00,
            'estado'     => 'confirmado',
            'emitido_en' => Carbon::parse('2026-12-01 12:00:00', 'America/Lima')->utc(),
        ]);

        $response = $this->getJson('/api/v1/admin/conductores/resumen');

        $response->assertOk();
        $data = $response->json();

        // Ordenados alfabéticamente: Ana Torres, Carlos Ramos, Zulma Perez (sin admin ni counter)
        $this->assertCount(3, $data);

        $this->assertSame([
            'conductor_id'      => $conductorBloqueado->id,
            'nombre'            => 'Ana Torres',
            'tickets_emitidos'  => 2,
            'tickets_restantes' => 1,
            'limite_tickets'    => 3,
            'monto_acumulado'   => 200.0,
            'monto_disponible'  => 0.0,
            'limite_monto'      => 200.0,
            'puede_vender'      => false,
        ], $data[0]);

        $this->assertSame([
            'conductor_id'      => $this->conductor->id,
            'nombre'            => 'Carlos Ramos',
            'tickets_emitidos'  => 1,
            'tickets_restantes' => 2,
            'limite_tickets'    => 3,
            'monto_acumulado'   => 50.0,
            'monto_disponible'  => 150.0,
            'limite_monto'      => 200.0,
            'puede_vender'      => true,
        ], $data[1]);

        $this->assertSame([
            'conductor_id'      => $conductorSinVentas->id,
            'nombre'            => 'Zulma Perez',
            'tickets_emitidos'  => 0,
            'tickets_restantes' => 3,
            'limite_tickets'    => 3,
            'monto_acumulado'   => 0.0,
            'monto_disponible'  => 200.0,
            'limite_monto'      => 200.0,
            'puede_vender'      => true,
        ], $data[2]);
    }

    public function test_tickets_and_packages_endpoints_support_retrocompatible_filters(): void
    {
        Sanctum::actingAs($this->admin);

        // Tickets en 3 fechas distintas y estados distintos
        $t1 = $this->crearTicket([
            'user_id'    => $this->conductor->id,
            'estado'     => 'confirmado',
            'emitido_en' => Carbon::parse('2026-12-01 10:00:00', 'America/Lima')->utc(),
        ]);
        $t2 = $this->crearTicket([
            'user_id'    => $this->conductor->id,
            'estado'     => 'anulado',
            'emitido_en' => Carbon::parse('2026-12-02 10:00:00', 'America/Lima')->utc(),
        ]);
        $t3 = $this->crearTicket([
            'user_id'    => $this->conductor->id,
            'estado'     => 'confirmado',
            'emitido_en' => Carbon::parse('2026-12-02 22:00:00', 'America/Lima')->utc(),
        ]);
        $this->crearTicket([
            'user_id'    => $this->conductor->id,
            'estado'     => 'confirmado',
            'emitido_en' => Carbon::parse('2026-12-03 10:00:00', 'America/Lima')->utc(),
        ]);

        // Sin filtros -> array con los 4 tickets (retrocompatible)
        $this->getJson('/api/v1/tickets')->assertOk()->assertJsonCount(4);

        // ?fecha=2026-12-02 -> incluye t2 y t3 (22:00 Lima = 03:00 UTC del día siguiente)
        $porFecha = $this->getJson('/api/v1/tickets?fecha=2026-12-02')->assertOk();
        $porFecha->assertJsonCount(2);
        $this->assertEqualsCanonicalizing([$t2->id, $t3->id], collect($porFecha->json())->pluck('id')->all());

        // ?desde=2026-12-01&hasta=2026-12-02&estado=confirmado -> t1 y t3
        $rangoEstado = $this->getJson('/api/v1/tickets?desde=2026-12-01&hasta=2026-12-02&estado=confirmado')->assertOk();
        $rangoEstado->assertJsonCount(2);
        $this->assertEqualsCanonicalizing([$t1->id, $t3->id], collect($rangoEstado->json())->pluck('id')->all());

        // ?limit=2
        $this->getJson('/api/v1/tickets?limit=2')->assertOk()->assertJsonCount(2);

        // Packages en distintas fechas y estados
        $p1 = $this->crearEncomienda([
            'user_id'    => $this->conductor->id,
            'estado'     => 'entregado',
            'emitido_en' => Carbon::parse('2026-12-01 11:00:00', 'America/Lima')->utc(),
        ]);
        $p2 = $this->crearEncomienda([
            'user_id'    => $this->conductor->id,
            'estado'     => 'en_transito',
            'emitido_en' => Carbon::parse('2026-12-02 23:00:00', 'America/Lima')->utc(),
        ]);
        $this->crearEncomienda([
            'user_id'    => $this->conductor->id,
            'estado'     => 'en_transito',
            'emitido_en' => Carbon::parse('2026-12-03 08:00:00', 'America/Lima')->utc(),
        ]);

        // Sin filtros -> array con las 3 encomiendas
        $this->getJson('/api/v1/packages')->assertOk()->assertJsonCount(3);

        // ?fecha=2026-12-02 -> p2
        $pkgFecha = $this->getJson('/api/v1/packages?fecha=2026-12-02')->assertOk();
        $pkgFecha->assertJsonCount(1);
        $this->assertSame($p2->id, $pkgFecha->json('0.id'));

        // ?desde=2026-12-01&hasta=2026-12-02&estado=entregado -> p1
        $pkgRango = $this->getJson('/api/v1/packages?desde=2026-12-01&hasta=2026-12-02&estado=entregado')->assertOk();
        $pkgRango->assertJsonCount(1);
        $this->assertSame($p1->id, $pkgRango->json('0.id'));

        // ?estado=en_transito&limit=1
        $this->getJson('/api/v1/packages?estado=en_transito&limit=1')->assertOk()->assertJsonCount(1);
    }

    public function test_ticket_anular_updates_estado_without_truncating_estado_pago(): void
    {
        Sanctum::actingAs($this->admin);

        $ticket = $this->crearTicket([
            'user_id'        => $this->conductor->id,
            'tipo_documento' => 'TICKET_INTERNO',
            'estado'         => 'confirmado',
            'estado_pago'    => 'pagado',
            'sincronizado'   => false,
        ]);

        $response = $this->patchJson("/api/v1/tickets/{$ticket->id}/anular", [
            'motivo' => 'Error de digitacion del pasajero',
        ]);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ticket.estado', 'anulado')
            ->assertJsonPath('ticket.motivo_anulacion', 'Error de digitacion del pasajero');

        $ticket->refresh();
        $this->assertSame('anulado', $ticket->estado);
        $this->assertSame('pagado', $ticket->estado_pago);
    }

    public function test_dashboard_handles_ticket_with_serie_cpe_and_null_correlativo_and_api_errors_always_return_json(): void
    {
        Sanctum::actingAs($this->admin);

        $this->crearTicket([
            'user_id'         => $this->conductor->id,
            'tipo_documento'  => 'BOLETA',
            'serie_cpe'       => 'B001',
            'correlativo_cpe' => null,
            'emitido_en'      => Carbon::parse('2026-12-02 10:00:00', 'America/Lima')->utc(),
        ]);

        $this->getJson('/api/v1/admin/dashboard?fecha=2026-12-02')
            ->assertOk()
            ->assertJsonPath('ultimos_pasajes.0.numero_completo', 'B001-00000000');

        // Sin header Accept: application/json, una ruta /api/* debe seguir devolviendo JSON
        $errorResponse = $this->get('/api/v1/admin/dashboard?fecha=invalida');
        $errorResponse->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json');
        $this->assertStringNotContainsString('Sfdump', (string) $errorResponse->getContent());
    }

    private function crearVehiculo(
        string $placa,
        bool $activo = true,
        string $marca = 'Toyota',
        string $modelo = 'Hiace',
    ): Vehicle {
        return Vehicle::create([
            'placa'              => $placa,
            'marca'              => $marca,
            'modelo'             => $modelo,
            'tipo'               => 'minivan',
            'capacidad_asientos' => 15,
            'activo'             => $activo,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function crearTicket(array $overrides = []): Ticket
    {
        return Ticket::create(array_merge([
            'uuid_local'              => (string) Str::uuid(),
            'user_id'                 => $this->conductor->id,
            'origen_tramo'            => 'LIMA',
            'destino_tramo'           => 'HUANCAYO',
            'nombre_pasajero'         => 'PASAJERO TEST',
            'precio'                  => 50.00,
            'estado_pago'             => 'pagado',
            'estado'                  => 'confirmado',
            'metodo_pago'             => 'efectivo',
            'tipo_documento'          => 'TICKET_INTERNO',
            'sincronizado'            => false,
            'emitido_en_contingencia' => false,
            'emitido_en'              => now(),
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function crearEncomienda(array $overrides = []): Package
    {
        $uuid = (string) Str::uuid();

        return Package::create(array_merge([
            'uuid_local'              => $uuid,
            'user_id'                 => $this->conductor->id,
            'remitente_nombre'        => 'REMITENTE TEST',
            'destinatario_nombre'     => 'DESTINATARIO TEST',
            'descripcion'             => 'Caja mediana',
            'cantidad_bultos'         => 1,
            'precio'                  => 30.00,
            'qr_code'                 => hash('sha256', $uuid),
            'estado'                  => 'en_transito',
            'estado_pago'             => 'pagado',
            'tipo_documento'          => 'TICKET_INTERNO',
            'sincronizado'            => false,
            'emitido_en_contingencia' => false,
            'emitido_en'              => now(),
        ], $overrides));
    }
}
