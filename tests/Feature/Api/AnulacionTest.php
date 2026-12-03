<?php

namespace Tests\Feature\Api;

use App\Jobs\SyncBatchJob;
use App\Models\CpeError;
use App\Models\Package;
use App\Models\Ticket;
use App\Models\User;
use App\Services\SunatGreenterService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class AnulacionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $conductor;

    private User $otroConductor;

    private User $counter;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-02 22:50:00', 'America/Lima'));

        $this->admin = User::factory()->create([
            'name' => 'Admin Shinhua',
            'role' => 'admin',
        ]);

        $this->conductor = User::factory()->create([
            'name' => 'Carlos Conductor',
            'role' => 'conductor',
        ]);

        $this->otroConductor = User::factory()->create([
            'name' => 'Luis Conductor',
            'role' => 'conductor',
        ]);

        $this->counter = User::factory()->create([
            'name' => 'Ana Counter',
            'role' => 'counter',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_ticket_anular_validates_motivo_min_5_max_255(): void
    {
        Sanctum::actingAs($this->admin);
        $ticket = $this->crearTicket();

        // Sin motivo
        $this->patchJson("/api/v1/tickets/{$ticket->id}/anular", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['motivo']);

        // Menos de 5 caracteres (incluyendo espacios en blanco)
        $this->patchJson("/api/v1/tickets/{$ticket->id}/anular", ['motivo' => '  abc  '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['motivo']);

        // Más de 255 caracteres
        $this->patchJson("/api/v1/tickets/{$ticket->id}/anular", ['motivo' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['motivo']);
    }

    public function test_conductor_and_counter_can_only_anular_own_same_day_tickets_in_lima(): void
    {
        $ticketPropioHoy = $this->crearTicket([
            'user_id'    => $this->conductor->id,
            'emitido_en' => Carbon::parse('2026-12-02 22:30:00', 'America/Lima')->utc(), // 03:30 UTC día siguiente
        ]);

        $ticketPropioAyer = $this->crearTicket([
            'user_id'    => $this->conductor->id,
            'emitido_en' => Carbon::parse('2026-12-01 23:00:00', 'America/Lima')->utc(),
        ]);

        $ticketOtroUsuarioHoy = $this->crearTicket([
            'user_id'    => $this->otroConductor->id,
            'emitido_en' => Carbon::parse('2026-12-02 10:00:00', 'America/Lima')->utc(),
        ]);

        $ticketCounterHoy = $this->crearTicket([
            'user_id'    => $this->counter->id,
            'emitido_en' => Carbon::parse('2026-12-02 11:00:00', 'America/Lima')->utc(),
        ]);

        Sanctum::actingAs($this->conductor);

        // Otro usuario -> 403
        $this->patchJson("/api/v1/tickets/{$ticketOtroUsuarioHoy->id}/anular", [
            'motivo' => 'Intento anular ticket ajeno',
        ])
            ->assertForbidden()
            ->assertExactJson([
                'error' => 'Solo un administrador puede anular comprobantes de fechas anteriores o de otro usuario.',
            ]);

        // Fecha anterior -> 403
        $this->patchJson("/api/v1/tickets/{$ticketPropioAyer->id}/anular", [
            'motivo' => 'Intento anular ticket de ayer',
        ])
            ->assertForbidden()
            ->assertExactJson([
                'error' => 'Solo un administrador puede anular comprobantes de fechas anteriores o de otro usuario.',
            ]);

        // Propio mismo día (incluso a las 22:30 Lima = UTC día siguiente) -> 200 OK
        $this->patchJson("/api/v1/tickets/{$ticketPropioHoy->id}/anular", [
            'motivo' => 'Error en los datos del pasajero',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ticket.estado', 'anulado')
            ->assertJsonPath('ticket.motivo_anulacion', 'Error en los datos del pasajero')
            ->assertJsonPath('ticket.anulado_por', $this->conductor->id)
            ->assertJsonPath('ticket.anulado_en', '2026-12-02T22:50:00-05:00')
            ->assertJsonPath('ticket.estado_sunat', null);

        // Counter: puede anular el suyo hoy, pero no el de otro usuario
        Sanctum::actingAs($this->counter);

        $this->patchJson("/api/v1/tickets/{$ticketOtroUsuarioHoy->id}/anular", [
            'motivo' => 'Intento counter ticket ajeno',
        ])->assertForbidden();

        $this->patchJson("/api/v1/tickets/{$ticketCounterHoy->id}/anular", [
            'motivo' => 'Pasajero canceló viaje en counter',
        ])->assertOk()->assertJsonPath('ticket.estado', 'anulado');

        // Admin: puede anular ticket de ayer y de otro usuario -> 200 OK
        Sanctum::actingAs($this->admin);

        $this->patchJson("/api/v1/tickets/{$ticketPropioAyer->id}/anular", [
            'motivo' => 'Anulación autorizada por administración',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ticket.estado', 'anulado')
            ->assertJsonPath('ticket.anulado_por', $this->admin->id);
    }

    public function test_ticket_anular_is_idempotent_and_never_duplicates_sunat_call(): void
    {
        $greenterMock = Mockery::mock(SunatGreenterService::class);
        $greenterMock->shouldNotReceive('anularComprobante');
        $this->app->instance(SunatGreenterService::class, $greenterMock);

        Sanctum::actingAs($this->admin);

        $ticket = $this->crearTicket([
            'tipo_documento'  => 'BOLETA',
            'serie_cpe'       => 'B001',
            'correlativo_cpe' => 10,
            'cdr_status'      => '0',
            'sincronizado'    => true,
            'estado'          => 'anulado',
            'estado_sunat'    => 'baja_aceptada',
            'documento_baja'  => 'RC-20261202-1',
        ]);

        $this->patchJson("/api/v1/tickets/{$ticket->id}/anular", [
            'motivo' => 'Intento duplicado de anulación',
        ])
            ->assertUnprocessable()
            ->assertExactJson([
                'error' => 'Este comprobante ya se encuentra anulado.',
            ]);
    }

    public function test_boleta_not_accepted_by_sunat_is_annulled_locally_and_excluded_from_future_resends(): void
    {
        $greenterMock = Mockery::mock(SunatGreenterService::class);
        $greenterMock->shouldNotReceive('anularComprobante');
        $greenterMock->shouldNotReceive('emitirBoleta');
        $greenterMock->shouldNotReceive('emitirFactura');
        $this->app->instance(SunatGreenterService::class, $greenterMock);

        Sanctum::actingAs($this->admin);

        $boletaPendiente = $this->crearTicket([
            'tipo_documento'  => 'BOLETA',
            'serie_cpe'       => null,
            'correlativo_cpe' => null,
            'cdr_status'      => null,
            'sincronizado'    => false,
        ]);

        $response = $this->patchJson("/api/v1/tickets/{$boletaPendiente->id}/anular", [
            'motivo' => 'Pasajero desistió antes del envío',
        ]);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ticket.estado', 'anulado')
            ->assertJsonPath('ticket.estado_sunat', 'anulado_local')
            ->assertJsonPath('ticket.documento_baja', null)
            ->assertJsonPath('ticket.nota_credito_numero', null);

        // No debe aparecer en pendienteSync()
        $this->assertSame(0, Ticket::pendienteSync()->whereKey($boletaPendiente->id)->count());

        // SyncBatchJob tampoco debe enviarla a SUNAT si estuviera en cola
        (new SyncBatchJob($boletaPendiente))->handle($greenterMock);

        $boletaPendiente->refresh();
        $this->assertFalse($boletaPendiente->sincronizado);
        $this->assertSame('anulado', $boletaPendiente->estado);
    }

    public function test_accepted_boleta_and_factura_run_sunat_baja_and_nota_credito_flows(): void
    {
        $greenterMock = Mockery::mock(SunatGreenterService::class);

        $greenterMock->shouldReceive('anularComprobante')
            ->once()
            ->andReturn([
                'status'              => true,
                'estado_sunat'        => 'baja_enviada',
                'documento_baja'      => 'RC-20261202-1',
                'nota_credito_numero' => null,
                'cdr'                 => '98',
                'descripcion'         => 'En proceso SUNAT',
                'error'               => null,
            ]);

        $greenterMock->shouldReceive('anularComprobante')
            ->once()
            ->andReturn([
                'status'              => true,
                'estado_sunat'        => 'nc_emitida',
                'documento_baja'      => null,
                'nota_credito_numero' => 'FC01-00000001',
                'cdr'                 => '0',
                'descripcion'         => 'Nota de Crédito aceptada',
                'error'               => null,
            ]);

        $this->app->instance(SunatGreenterService::class, $greenterMock);
        Sanctum::actingAs($this->admin);

        // 1) Boleta aceptada dentro de 7 días -> baja_enviada
        $boleta = $this->crearTicket([
            'tipo_documento'  => 'BOLETA',
            'serie_cpe'       => 'B001',
            'correlativo_cpe' => 123,
            'cdr_status'      => '0',
            'sincronizado'    => true,
        ]);

        $this->patchJson("/api/v1/tickets/{$boleta->id}/anular", [
            'motivo' => 'Error en los datos del pasajero',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message', 'Boleta B001-00000123 anulada correctamente (enviada a baja SUNAT).')
            ->assertJsonPath('ticket.id', $boleta->id)
            ->assertJsonPath('ticket.estado', 'anulado')
            ->assertJsonPath('ticket.motivo_anulacion', 'Error en los datos del pasajero')
            ->assertJsonPath('ticket.anulado_en', '2026-12-02T22:50:00-05:00')
            ->assertJsonPath('ticket.estado_sunat', 'baja_enviada')
            ->assertJsonPath('ticket.documento_baja', 'RC-20261202-1')
            ->assertJsonPath('ticket.nota_credito_numero', null);

        // cdr_status original permanece en '0'
        $this->assertSame('0', $boleta->fresh()->cdr_status);

        // 2) Factura aceptada con más de 7 días -> Nota de Crédito emitida
        $facturaAntigua = $this->crearTicket([
            'tipo_documento'  => 'FACTURA',
            'serie_cpe'       => 'F001',
            'correlativo_cpe' => 42,
            'cdr_status'      => '0',
            'sincronizado'    => true,
            'emitido_en'      => Carbon::parse('2026-11-20 10:00:00', 'America/Lima')->utc(),
        ]);

        $this->patchJson("/api/v1/tickets/{$facturaAntigua->id}/anular", [
            'motivo' => 'Anulación de operación fuera de plazo',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ticket.estado', 'anulado')
            ->assertJsonPath('ticket.estado_sunat', 'nc_emitida')
            ->assertJsonPath('ticket.documento_baja', null)
            ->assertJsonPath('ticket.nota_credito_numero', 'FC01-00000001');

        // 3) GET /api/v1/tickets expone los campos de anulación y estado SUNAT
        $listado = $this->getJson('/api/v1/tickets')->assertOk()->json();
        $boletaListada = collect($listado)->firstWhere('id', $boleta->id);
        $facturaListada = collect($listado)->firstWhere('id', $facturaAntigua->id);

        $this->assertSame('Error en los datos del pasajero', $boletaListada['motivo_anulacion']);
        $this->assertSame('baja_enviada', $boletaListada['estado_sunat']);
        $this->assertSame('RC-20261202-1', $boletaListada['documento_baja']);
        $this->assertNull($boletaListada['nota_credito_numero']);
        $this->assertSame('2026-12-02T22:50:00-05:00', $boletaListada['anulado_en']);

        $this->assertSame('nc_emitida', $facturaListada['estado_sunat']);
        $this->assertSame('FC01-00000001', $facturaListada['nota_credito_numero']);
    }

    public function test_sunat_rejection_returns_422_and_does_not_mark_ticket_as_anulado(): void
    {
        $greenterMock = Mockery::mock(SunatGreenterService::class);
        $greenterMock->shouldReceive('anularComprobante')
            ->once()
            ->andReturn([
                'status'              => false,
                'estado_sunat'        => 'baja_rechazada',
                'documento_baja'      => null,
                'nota_credito_numero' => null,
                'cdr'                 => '2323',
                'descripcion'         => 'El comprobante ya fue dado de baja anteriormente',
                'error'               => '[2323] El comprobante ya fue dado de baja anteriormente',
            ]);

        $this->app->instance(SunatGreenterService::class, $greenterMock);
        Sanctum::actingAs($this->admin);

        $factura = $this->crearTicket([
            'tipo_documento'  => 'FACTURA',
            'serie_cpe'       => 'F001',
            'correlativo_cpe' => 77,
            'cdr_status'      => '0',
            'sincronizado'    => true,
            'estado'          => 'confirmado',
        ]);

        $this->patchJson("/api/v1/tickets/{$factura->id}/anular", [
            'motivo' => 'Error de RUC en la factura',
        ])
            ->assertUnprocessable()
            ->assertExactJson([
                'error' => 'SUNAT rechazó la anulación: [2323] El comprobante ya fue dado de baja anteriormente',
            ]);

        $factura->refresh();
        $this->assertSame('confirmado', $factura->estado);
        $this->assertSame('0', $factura->cdr_status);
        $this->assertSame('baja_rechazada', $factura->estado_sunat);
        $this->assertNull($factura->anulado_en);
        $this->assertSame(1, CpeError::where('documento_id', $factura->id)->count());
    }

    public function test_annulled_ticket_is_excluded_from_conductor_quota_and_admin_metrics(): void
    {
        config([
            'transporte.conductor.max_tickets_diarios' => 5,
            'transporte.conductor.max_monto_diario'    => 300.00,
        ]);

        $ticket1 = $this->crearTicket([
            'user_id'    => $this->conductor->id,
            'precio'     => 100.00,
            'emitido_en' => Carbon::parse('2026-12-02 22:10:00', 'America/Lima')->utc(),
        ]);

        $ticket2 = $this->crearTicket([
            'user_id'    => $this->conductor->id,
            'precio'     => 80.00,
            'emitido_en' => Carbon::parse('2026-12-02 22:20:00', 'America/Lima')->utc(),
        ]);

        // Antes de anular: 2 tickets, S/ 180.00
        Sanctum::actingAs($this->conductor);
        $this->getJson('/api/v1/tickets/resumen-conductor')
            ->assertOk()
            ->assertJsonPath('tickets_emitidos', 2)
            ->assertJsonPath('tickets_restantes', 3)
            ->assertJsonPath('monto_acumulado', 180)
            ->assertJsonPath('monto_disponible', 120);

        // Anular ticket2 (S/ 80.00)
        $this->patchJson("/api/v1/tickets/{$ticket2->id}/anular", [
            'motivo' => 'Pasajero reprogramó su viaje',
        ])->assertOk();

        // Después de anular: cupo diario del conductor se recalcula automáticamente
        $this->getJson('/api/v1/tickets/resumen-conductor')
            ->assertOk()
            ->assertJsonPath('tickets_emitidos', 1)
            ->assertJsonPath('tickets_restantes', 4)
            ->assertJsonPath('monto_acumulado', 100)
            ->assertJsonPath('monto_disponible', 200);

        // Admin: resumen de conductores y dashboard coinciden (y mantiene pasajes_anulados = 1)
        Sanctum::actingAs($this->admin);

        $resumenConductores = $this->getJson('/api/v1/admin/conductores/resumen?fecha=2026-12-02')
            ->assertOk()
            ->json();

        $carlos = collect($resumenConductores)->firstWhere('conductor_id', $this->conductor->id);
        $this->assertSame(1, $carlos['tickets_emitidos']);
        $this->assertSame(100.0, (float) $carlos['monto_acumulado']);

        $this->getJson('/api/v1/admin/dashboard?fecha=2026-12-02')
            ->assertOk()
            ->assertJsonPath('resumen_hoy.recaudacion_pasajes', 100.0)
            ->assertJsonPath('resumen_hoy.pasajes_emitidos', 1)
            ->assertJsonPath('resumen_hoy.pasajes_anulados', 1);

        $this->assertNotNull($ticket1->id);
    }

    public function test_package_anular_validates_permissions_state_optional_motivo_and_response_format(): void
    {
        $pkgEnTransitoPropio = $this->crearEncomienda([
            'user_id' => $this->conductor->id,
            'estado'  => 'en_transito',
        ]);
        $pkgEnTransitoAjeno = $this->crearEncomienda([
            'user_id' => $this->otroConductor->id,
            'estado'  => 'en_transito',
        ]);
        $pkgEntregado = $this->crearEncomienda([
            'user_id' => $this->conductor->id,
            'estado'  => 'entregado',
        ]);
        $pkgPendiente = $this->crearEncomienda([
            'user_id' => $this->conductor->id,
            'estado'  => 'pendiente',
        ]);

        Sanctum::actingAs($this->conductor);

        // Permiso denegado si es de otro usuario -> 403
        $this->patchJson("/api/v1/packages/{$pkgEnTransitoAjeno->id}/anular", [
            'motivo' => 'No soy el dueño',
        ])
            ->assertForbidden()
            ->assertJsonStructure(['error']);

        // Estado entregado -> 422
        $this->patchJson("/api/v1/packages/{$pkgEntregado->id}/anular")
            ->assertUnprocessable()
            ->assertJsonStructure(['error']);

        // Estado pendiente (no en_transito) -> 422
        $this->patchJson("/api/v1/packages/{$pkgPendiente->id}/anular")
            ->assertUnprocessable()
            ->assertJsonStructure(['error']);

        // Motivo > 255 -> 422 con errors
        $this->patchJson("/api/v1/packages/{$pkgEnTransitoPropio->id}/anular", [
            'motivo' => str_repeat('x', 256),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['motivo']);

        // Propia en_transito sin motivo (motivo opcional) -> 200 OK
        $this->patchJson("/api/v1/packages/{$pkgEnTransitoPropio->id}/anular")
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message', 'Encomienda anulada correctamente.')
            ->assertJsonPath('package.id', $pkgEnTransitoPropio->id)
            ->assertJsonPath('package.estado', 'anulado')
            ->assertJsonPath('package.estado_pago', 'anulado')
            ->assertJsonPath('package.motivo_anulacion', null)
            ->assertJsonPath('package.anulado_por', $this->conductor->id)
            ->assertJsonPath('package.anulado_en', '2026-12-02T22:50:00-05:00');

        // Ya anulada -> 422
        $this->patchJson("/api/v1/packages/{$pkgEnTransitoPropio->id}/anular")
            ->assertUnprocessable()
            ->assertJsonStructure(['error']);

        // Admin puede anular encomienda de otro usuario con motivo -> 200 OK
        Sanctum::actingAs($this->admin);

        $this->patchJson("/api/v1/packages/{$pkgEnTransitoAjeno->id}/anular", [
            'motivo' => 'Remitente retiró el paquete',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message', 'Encomienda anulada correctamente.')
            ->assertJsonPath('package.estado', 'anulado')
            ->assertJsonPath('package.motivo_anulacion', 'Remitente retiró el paquete')
            ->assertJsonPath('package.anulado_por', $this->admin->id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function crearTicket(array $overrides = []): Ticket
    {
        return Ticket::create(array_merge([
            'uuid_local'              => (string) Str::uuid(),
            'user_id'                 => $this->conductor->id,
            'origen_tramo'            => 'HUANUCO',
            'destino_tramo'           => 'PUÑOS',
            'nombre_pasajero'         => 'PASAJERO TEST',
            'precio'                  => 50.00,
            'estado_pago'             => 'pagado',
            'estado'                  => 'confirmado',
            'metodo_pago'             => 'efectivo',
            'tipo_documento'          => 'TICKET_INTERNO',
            'sincronizado'            => false,
            'emitido_en_contingencia' => false,
            'emitido_en'              => Carbon::now('America/Lima')->utc(),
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
            'emitido_en'              => Carbon::now('America/Lima')->utc(),
        ], $overrides));
    }
}
