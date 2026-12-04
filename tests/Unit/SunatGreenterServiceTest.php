<?php

namespace Tests\Unit;

use App\Models\CpeError;
use App\Models\CpeSerie;
use App\Models\Lugar;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ClienteService;
use App\Services\SunatGreenterService;
use App\Services\TicketService;
use Illuminate\Support\Str;
use Greenter\Model\Response\BillResult;
use Greenter\Model\Response\CdrResponse;
use Greenter\Model\Response\Error as SunatError;
use Greenter\Model\Response\StatusResult;
use Greenter\Model\Response\SummaryResult;
use Greenter\See;
use Greenter\Xml\Builder\InvoiceBuilder;
use Greenter\Xml\Builder\NoteBuilder;
use Greenter\Xml\Builder\SummaryBuilder;
use Greenter\Xml\Builder\VoidedBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SunatGreenterServiceTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'greenter.ruc'              => '20603371292',
            'greenter.razon_social'     => 'ASOCIACION DE TRANSPORTISTAS SHINHUA DE PUÑOS',
            'greenter.nombre_comercial' => 'SHINHUA TRANSPORTES',
            'greenter.cert_path'        => 'certs/cert.pem',
            'greenter.produccion'       => false,
            'greenter.afectacion_igv'   => '20',
            'greenter.ubigeo'           => '100509',
            'greenter.departamento'     => 'HUANUCO',
            'greenter.provincia'        => 'HUAMALIES',
            'greenter.distrito'         => 'PUÑOS',
            'greenter.direccion'        => 'JR. HUANUCO MZ. A3 LOTE 6 (Ref. A una cuadra de la Casa Comunal)',
            'greenter.cod_local'        => '0000',
        ]);
    }

    public function test_builds_exonerado_boleta_ubl_21_xml(): void
    {
        $service = new SunatGreenterService();
        $ticket = new Ticket([
            'precio'          => 35.00,
            'origen_tramo'    => 'HUANUCO',
            'destino_tramo'   => 'PUÑOS',
            'dni_pasajero'    => '12345678',
            'nombre_pasajero' => 'JUAN PEREZ',
            'placa_vehiculo'  => 'ABC-123',
            'emitido_en'      => Carbon::parse('2026-11-30 15:00:00', 'America/Lima'),
        ]);

        $invoice = $service->buildInvoice($ticket, '03', 'B001', 1);
        $xml = (new InvoiceBuilder())->build($invoice);

        $this->assertStringContainsString('<cbc:ID>B001-1</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:InvoiceTypeCode listID="0101">03</cbc:InvoiceTypeCode>', $xml);
        $this->assertStringContainsString('<cbc:ID>100509</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:ID>9997</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:Name>EXO</cbc:Name>', $xml);
        $this->assertStringContainsString('<cbc:TaxExemptionReasonCode>20</cbc:TaxExemptionReasonCode>', $xml);
        $this->assertStringContainsString('<cbc:TaxAmount currencyID="PEN">0.00</cbc:TaxAmount>', $xml);
        $this->assertStringContainsString('<cbc:PayableAmount currencyID="PEN">35.00</cbc:PayableAmount>', $xml);
        $this->assertStringContainsString('SON 35 CON 00/100 SOLES', $xml);
        $this->assertStringNotContainsString('<cbc:ID>FormaPago</cbc:ID>', $xml);
    }

    public function test_builds_exonerado_factura_with_forma_pago_contado(): void
    {
        $service = new SunatGreenterService();
        $ticket = new Ticket([
            'precio'                => 80.50,
            'origen_tramo'          => 'HUANUCO',
            'destino_tramo'         => 'PUÑOS',
            'documento_facturacion' => '20100047218',
            'nombre_facturacion'    => 'EMPRESA CLIENTE SAC',
            'emitido_en'            => Carbon::parse('2026-11-30 15:00:00', 'America/Lima'),
        ]);

        $invoice = $service->buildInvoice($ticket, '01', 'F001', 1);
        $xml = (new InvoiceBuilder())->build($invoice);

        $this->assertStringContainsString('<cbc:ID>F001-1</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:InvoiceTypeCode listID="0101">01</cbc:InvoiceTypeCode>', $xml);
        $this->assertStringContainsString('<cbc:ID schemeID="6">20100047218</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:ID>FormaPago</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:PaymentMeansID>Contado</cbc:PaymentMeansID>', $xml);
        $this->assertStringContainsString('<cbc:TaxExemptionReasonCode>20</cbc:TaxExemptionReasonCode>', $xml);
        $this->assertStringContainsString('<cbc:PayableAmount currencyID="PEN">80.50</cbc:PayableAmount>', $xml);
        $this->assertStringContainsString('SON 80 CON 50/100 SOLES', $xml);
    }

    public function test_blocks_test_conexion_in_production_mode(): void
    {
        config(['greenter.produccion' => true]);

        $service = new SunatGreenterService();
        $result = $service->testConexion();

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('PRODUCCIÓN', $result['mensaje']);
    }

    public function test_builds_voided_ra_xml_and_truncates_motivo_to_100_chars(): void
    {
        $service = new SunatGreenterService();
        $ticket = new Ticket([
            'tipo_documento'  => 'FACTURA',
            'serie_cpe'       => 'F001',
            'correlativo_cpe' => 45,
            'emitido_en'      => Carbon::parse('2026-12-01 10:00:00', 'America/Lima'),
        ]);

        $motivoLargo = str_repeat('Motivo detallado de anulacion ', 6); // > 100 chars
        $voided = $service->buildVoided(
            $ticket,
            $motivoLargo,
            '1',
            Carbon::parse('2026-12-02 15:00:00', 'America/Lima')->toDateTime(),
        );

        $xml = (new VoidedBuilder())->build($voided);

        $this->assertSame('RA-20261202-1', $voided->getXmlId());
        $this->assertLessThanOrEqual(100, mb_strlen((string) $voided->getDetails()[0]->getDesMotivoBaja()));
        $this->assertStringContainsString('<cbc:ID>RA-20261202-1</cbc:ID>', $xml);
        $this->assertStringContainsString('<sac:DocumentSerialID>F001</sac:DocumentSerialID>', $xml);
        $this->assertStringContainsString('<sac:DocumentNumberID>45</sac:DocumentNumberID>', $xml);
    }

    public function test_builds_summary_rc_baja_xml_for_boleta(): void
    {
        $service = new SunatGreenterService();
        $ticket = new Ticket([
            'tipo_documento'  => 'BOLETA',
            'serie_cpe'       => 'B001',
            'correlativo_cpe' => 123,
            'precio'          => 40.00,
            'dni_pasajero'    => '12345678',
            'nombre_pasajero' => 'JUAN PEREZ',
            'emitido_en'      => Carbon::parse('2026-12-02 09:00:00', 'America/Lima'),
        ]);

        $summary = $service->buildSummaryBaja(
            $ticket,
            '1',
            Carbon::parse('2026-12-02 18:00:00', 'America/Lima')->toDateTime(),
        );

        $xml = (new SummaryBuilder())->build($summary);

        $this->assertSame('RC-20261202-1', $summary->getXmlId());
        $this->assertStringContainsString('<cbc:ID>RC-20261202-1</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:ID>B001-123</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:ConditionCode>3</cbc:ConditionCode>', $xml);
    }

    public function test_builds_nota_credito_07_motivo_01_ubl_21_xml(): void
    {
        $service = new SunatGreenterService();
        $ticket = new Ticket([
            'tipo_documento'        => 'FACTURA',
            'serie_cpe'             => 'F001',
            'correlativo_cpe'       => 88,
            'precio'                => 120.00,
            'origen_tramo'          => 'HUANUCO',
            'destino_tramo'         => 'PUÑOS',
            'documento_facturacion' => '20100047218',
            'nombre_facturacion'    => 'EMPRESA CLIENTE SAC',
            'emitido_en'            => Carbon::parse('2026-11-20 10:00:00', 'America/Lima'),
        ]);

        $note = $service->buildNotaCredito(
            $ticket,
            'Anulación de operación fuera de plazo de baja',
            'FC01',
            1,
            Carbon::parse('2026-12-02 15:00:00', 'America/Lima')->toDateTime(),
        );

        $xml = (new NoteBuilder())->build($note);

        $this->assertStringContainsString('<cbc:ID>FC01-1</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:ReferenceID>F001-88</cbc:ReferenceID>', $xml);
        $this->assertStringContainsString('<cbc:ResponseCode>01</cbc:ResponseCode>', $xml);
        $this->assertStringContainsString('<cbc:DocumentTypeCode>01</cbc:DocumentTypeCode>', $xml);
        $this->assertStringContainsString('<cbc:TaxExemptionReasonCode>20</cbc:TaxExemptionReasonCode>', $xml);
        $this->assertStringContainsString('<cbc:PayableAmount currencyID="PEN">120.00</cbc:PayableAmount>', $xml);
    }

    public function test_debe_usar_nota_credito_respects_7_calendar_days_in_lima(): void
    {
        $service = new SunatGreenterService();
        $ahoraLima = Carbon::parse('2026-12-02 22:00:00', 'America/Lima');

        $ticketDia7 = new Ticket([
            'emitido_en' => Carbon::parse('2026-11-25 08:00:00', 'America/Lima')->utc(),
        ]);
        $ticketDia8 = new Ticket([
            'emitido_en' => Carbon::parse('2026-11-24 23:30:00', 'America/Lima')->utc(),
        ]);

        $this->assertFalse($service->debeUsarNotaCredito($ticketDia7, $ahoraLima));
        $this->assertTrue($service->debeUsarNotaCredito($ticketDia8, $ahoraLima));
    }

    public function test_anular_comprobante_returns_baja_enviada_when_sunat_ticket_stays_in_code_98(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 18:00:00', 'America/Lima'));

        $summaryResult = (new SummaryResult())
            ->setSuccess(true)
            ->setTicket('1701550000001');

        $status98 = (new StatusResult())
            ->setSuccess(false)
            ->setCode('98')
            ->setError(new SunatError('98', 'El procesamiento del comprobante aún no ha terminado'));

        $factoryMock = $this->createMock(\Greenter\Factory\FeFactory::class);
        $factoryMock->method('getLastXml')->willReturn('');

        $seeMock = $this->createMock(See::class);
        $seeMock->method('send')->willReturn($summaryResult);
        $seeMock->method('getStatus')->with('1701550000001')->willReturn($status98);
        $seeMock->method('getFactory')->willReturn($factoryMock);

        $service = (new SunatGreenterService())->setSee($seeMock);
        $ticket = new Ticket([
            'tipo_documento'  => 'BOLETA',
            'serie_cpe'       => 'B001',
            'correlativo_cpe' => 123,
            'precio'          => 35.00,
            'emitido_en'      => Carbon::parse('2026-12-02 10:00:00', 'America/Lima'),
        ]);

        $res = $service->anularComprobante($ticket, 'Error en los datos del pasajero');

        $this->assertTrue($res['status']);
        $this->assertSame('baja_enviada', $res['estado_sunat']);
        $this->assertSame('RC-20261202-1', $res['documento_baja']);
        $this->assertNull($res['nota_credito_numero']);

        Carbon::setTestNow();
    }

    public function test_anular_comprobante_emits_nota_credito_after_7_days_and_handles_acceptance(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 18:00:00', 'America/Lima'));

        $cdr = (new CdrResponse())
            ->setCode('0')
            ->setDescription('La Nota de Credito numero FC01-1, ha sido aceptada')
            ->setNotes([]);

        $billResult = (new BillResult())
            ->setSuccess(true)
            ->setCdrResponse($cdr)
            ->setCdrZip('');

        $factoryMock = $this->createMock(\Greenter\Factory\FeFactory::class);
        $factoryMock->method('getLastXml')->willReturn('');

        $seeMock = $this->createMock(See::class);
        $seeMock->expects($this->once())
            ->method('send')
            ->with($this->isInstanceOf(\Greenter\Model\Sale\Note::class))
            ->willReturn($billResult);
        $seeMock->method('getFactory')->willReturn($factoryMock);

        $service = (new SunatGreenterService())->setSee($seeMock);
        $ticket = new Ticket([
            'tipo_documento'        => 'FACTURA',
            'serie_cpe'             => 'F001',
            'correlativo_cpe'       => 5,
            'precio'                => 80.00,
            'documento_facturacion' => '20100047218',
            'nombre_facturacion'    => 'EMPRESA SAC',
            'emitido_en'            => Carbon::parse('2026-11-20 10:00:00', 'America/Lima'),
        ]);

        $res = $service->anularComprobante($ticket, 'Anulación por error contable');

        $this->assertTrue($res['status']);
        $this->assertSame('nc_emitida', $res['estado_sunat']);
        $this->assertNull($res['documento_baja']);
        $this->assertSame('FC01-00000001', $res['nota_credito_numero']);

        Carbon::setTestNow();
    }

    public function test_anular_comprobante_retries_on_transient_http_bad_request_and_succeeds(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'America/Lima'));

        $httpError = (new SummaryResult())
            ->setSuccess(false)
            ->setError(new SunatError('HTTP', 'Bad Request'));

        $summaryOk = (new SummaryResult())
            ->setSuccess(true)
            ->setTicket('202622733999001');

        $cdrOk = (new CdrResponse())
            ->setCode('0')
            ->setDescription('El Resumen diario RC-20261203-1 ha sido aceptado')
            ->setNotes([]);

        $statusOk = (new StatusResult())
            ->setSuccess(true)
            ->setCode('0')
            ->setCdrResponse($cdrOk)
            ->setCdrZip('');

        $factoryMock = $this->createMock(\Greenter\Factory\FeFactory::class);
        $factoryMock->method('getLastXml')->willReturn('');

        $seeMock = $this->createMock(See::class);
        $seeMock->expects($this->exactly(2))
            ->method('send')
            ->willReturnOnConsecutiveCalls($httpError, $summaryOk);
        $seeMock->expects($this->once())
            ->method('getStatus')
            ->with('202622733999001')
            ->willReturn($statusOk);
        $seeMock->method('getFactory')->willReturn($factoryMock);

        $service = (new SunatGreenterService())->setSee($seeMock);
        $ticket = new Ticket([
            'tipo_documento'  => 'BOLETA',
            'serie_cpe'       => 'B001',
            'correlativo_cpe' => 10,
            'precio'          => 15.00,
            'emitido_en'      => Carbon::parse('2026-12-03 08:00:00', 'America/Lima'),
        ]);

        $res = $service->anularComprobante($ticket, 'Error datos');

        $this->assertTrue($res['status']);
        $this->assertSame('baja_aceptada', $res['estado_sunat']);
        $this->assertSame('RC-20261203-1', $res['documento_baja']);
        $this->assertSame('0', $res['cdr']);

        Carbon::setTestNow();
    }

    public function test_anular_comprobante_bumps_correlativo_automatically_on_cdr_2223_duplicate_file(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 11:00:00', 'America/Lima'));

        $summary1 = (new SummaryResult())->setSuccess(true)->setTicket('TICKET-1');
        $summary2 = (new SummaryResult())->setSuccess(true)->setTicket('TICKET-2');

        $status2223 = (new StatusResult())
            ->setSuccess(true)
            ->setCode('99')
            ->setCdrResponse((new CdrResponse())->setCode('2223')->setDescription('El archivo ya fue presentado anteriormente')->setNotes([]))
            ->setCdrZip('');

        $statusOk = (new StatusResult())
            ->setSuccess(true)
            ->setCode('0')
            ->setCdrResponse((new CdrResponse())->setCode('0')->setDescription('El Resumen diario ha sido aceptado')->setNotes([]))
            ->setCdrZip('');

        $factoryMock = $this->createMock(\Greenter\Factory\FeFactory::class);
        $factoryMock->method('getLastXml')->willReturn('');

        $idsEnviados = [];
        $seeMock = $this->createMock(See::class);
        $seeMock->expects($this->exactly(2))
            ->method('send')
            ->willReturnCallback(function (\Greenter\Model\Summary\Summary $doc) use (&$idsEnviados, $summary1, $summary2) {
                $idsEnviados[] = $doc->getXmlId();

                return count($idsEnviados) === 1 ? $summary1 : $summary2;
            });
        $seeMock->expects($this->exactly(2))
            ->method('getStatus')
            ->willReturnOnConsecutiveCalls($status2223, $statusOk);
        $seeMock->method('getFactory')->willReturn($factoryMock);

        $service = (new SunatGreenterService())->setSee($seeMock);
        $ticket = new Ticket([
            'tipo_documento'  => 'BOLETA',
            'serie_cpe'       => 'B001',
            'correlativo_cpe' => 11,
            'precio'          => 20.00,
            'emitido_en'      => Carbon::parse('2026-12-03 09:00:00', 'America/Lima'),
        ]);

        $res = $service->anularComprobante($ticket, 'Error datos');

        $this->assertSame(['RC-20261203-1', 'RC-20261203-2'], $idsEnviados);
        $this->assertTrue($res['status']);
        $this->assertSame('baja_aceptada', $res['estado_sunat']);
        $this->assertSame('RC-20261203-2', $res['documento_baja']);

        Carbon::setTestNow();
    }

    public function test_anular_comprobante_reconciles_cdr_2987_when_already_annulled_in_sunat(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'America/Lima'));

        $summaryOk = (new SummaryResult())->setSuccess(true)->setTicket('202622733667944');
        $status2987 = (new StatusResult())
            ->setSuccess(true)
            ->setCode('99')
            ->setCdrResponse(
                (new CdrResponse())
                    ->setCode('2987')
                    ->setDescription('El comprobante ya fue informado y se encuentra anulado o rechazado.')
                    ->setNotes([])
            )
            ->setCdrZip('');

        $factoryMock = $this->createMock(\Greenter\Factory\FeFactory::class);
        $factoryMock->method('getLastXml')->willReturn('');

        $seeMock = $this->createMock(See::class);
        $seeMock->expects($this->once())->method('send')->willReturn($summaryOk);
        $seeMock->expects($this->once())->method('getStatus')->willReturn($status2987);
        $seeMock->method('getFactory')->willReturn($factoryMock);

        $service = (new SunatGreenterService())->setSee($seeMock);
        $ticket = new Ticket([
            'tipo_documento'  => 'BOLETA',
            'serie_cpe'       => 'B001',
            'correlativo_cpe' => 1,
            'precio'          => 8.00,
            'emitido_en'      => Carbon::parse('2026-12-02 15:00:00', 'America/Lima'),
        ]);

        $res = $service->anularComprobante($ticket, 'Error datos');

        $this->assertTrue($res['status']);
        $this->assertSame('baja_aceptada', $res['estado_sunat']);
        $this->assertSame('2987', $res['cdr']);
        $this->assertSame('RC-20261203-1', $res['documento_baja']);

        Carbon::setTestNow();
    }

    public function test_anular_comprobante_preserves_baja_enviada_when_get_status_fails_with_http_error(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 13:00:00', 'America/Lima'));

        $summaryOk = (new SummaryResult())->setSuccess(true)->setTicket('202622733777111');
        $statusHttpError = (new StatusResult())
            ->setSuccess(false)
            ->setError(new SunatError('HTTP', 'Bad Request'));

        $factoryMock = $this->createMock(\Greenter\Factory\FeFactory::class);
        $factoryMock->method('getLastXml')->willReturn('');

        $seeMock = $this->createMock(See::class);
        $seeMock->expects($this->once())->method('send')->willReturn($summaryOk);
        $seeMock->expects($this->exactly(3))->method('getStatus')->willReturn($statusHttpError);
        $seeMock->method('getFactory')->willReturn($factoryMock);

        $service = (new SunatGreenterService())->setSee($seeMock);
        $ticket = new Ticket([
            'tipo_documento'  => 'BOLETA',
            'serie_cpe'       => 'B001',
            'correlativo_cpe' => 12,
            'precio'          => 18.00,
            'emitido_en'      => Carbon::parse('2026-12-03 10:00:00', 'America/Lima'),
        ]);

        $res = $service->anularComprobante($ticket, 'Error datos');

        $this->assertTrue($res['status']);
        $this->assertSame('baja_enviada', $res['estado_sunat']);
        $this->assertSame('RC-20261203-1', $res['documento_baja']);
        $this->assertSame('202622733777111', $res['ticket_sunat']);

        Carbon::setTestNow();
    }

    public function test_emitir_factura_uses_cpe_series_and_env_floor_when_tickets_table_is_empty(): void
    {
        config([
            'greenter.serie_factura'              => 'F001',
            'greenter.ultimo_correlativo_factura' => 3,
        ]);

        $cdr = (new CdrResponse())
            ->setCode('0')
            ->setDescription('La Factura numero F001-4, ha sido aceptada')
            ->setNotes([]);

        $billResult = (new BillResult())
            ->setSuccess(true)
            ->setCdrResponse($cdr)
            ->setCdrZip('');

        $factoryMock = $this->createMock(\Greenter\Factory\FeFactory::class);
        $factoryMock->method('getLastXml')->willReturn('');

        $capturedCorrelativos = [];
        $seeMock = $this->createMock(See::class);
        $seeMock->method('send')
            ->willReturnCallback(function (\Greenter\Model\Sale\Invoice $invoice) use (&$capturedCorrelativos, $billResult) {
                $capturedCorrelativos[] = $invoice->getCorrelativo();
                return $billResult;
            });
        $seeMock->method('getFactory')->willReturn($factoryMock);

        $service = (new SunatGreenterService())->setSee($seeMock);
        $ticket = new Ticket([
            'tipo_documento'  => 'FACTURA',
            'precio'          => 60.00,
            'origen_tramo'    => 'LLATA',
            'destino_tramo'   => 'HUACAYBAMBA',
            'dni_pasajero'    => '20612505161',
            'nombre_pasajero' => 'INSTTALE ENGENHARIA LTDA SUCURSAL PERU',
            'emitido_en'      => Carbon::parse('2026-12-03 13:06:55', 'America/Lima'),
        ]);

        $res1 = $service->emitirFactura($ticket);
        $res2 = $service->emitirFactura($ticket);

        $this->assertTrue($res1['status']);
        $this->assertSame(4, $res1['correlativo']);
        $this->assertSame(5, $res2['correlativo']);
        $this->assertSame(['4', '5'], $capturedCorrelativos);
        $this->assertSame(5, CpeSerie::where('serie', 'F001')->value('ultimo_correlativo'));
    }

    public function test_sincronizar_series_detects_cdr_zips_and_never_regresses(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cpe_sync_test_' . Str::random(8);
        mkdir($tmpDir, 0755, true);
        file_put_contents($tmpDir . DIRECTORY_SEPARATOR . 'R-20603371292-01-F001-1.zip', 'zip');
        file_put_contents($tmpDir . DIRECTORY_SEPARATOR . 'R-20603371292-01-F001-3.zip', 'zip');
        file_put_contents($tmpDir . DIRECTORY_SEPARATOR . 'R-20603371292-03-B001-1.zip', 'zip');
        file_put_contents($tmpDir . DIRECTORY_SEPARATOR . '20603371292-01-F001-99.xml', 'xml_sin_cdr');

        try {
            $service = new SunatGreenterService();
            $resumen = $service->sincronizarSeries([], $tmpDir);

            $porTipo = collect($resumen)->keyBy('tipo');
            $this->assertSame(3, $porTipo['FACTURA']['ultimo_correlativo']);
            $this->assertSame(4, $porTipo['FACTURA']['proximo']);
            $this->assertSame(1, $porTipo['BOLETA']['ultimo_correlativo']);
            $this->assertSame(2, $porTipo['BOLETA']['proximo']);

            // Intentar pasar un piso manual menor sin force no debe retroceder
            $service->sincronizarSeries(['FACTURA' => 1], $tmpDir, false);
            $this->assertSame(3, CpeSerie::where('serie', 'F001')->value('ultimo_correlativo'));

            // Comando Artisan con opciones manuales hacia arriba
            $this->artisan('sunat:sync-correlativos', ['--factura' => '5', '--boleta' => '2'])
                ->assertSuccessful();
            $this->assertSame(5, CpeSerie::where('serie', 'F001')->value('ultimo_correlativo'));
            $this->assertSame(2, CpeSerie::where('serie', 'B001')->value('ultimo_correlativo'));
        } finally {
            foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }

    public function test_ticket_service_records_cpe_error_and_populates_ruc_fields_when_sunat_fails(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);

        $origen = Lugar::create(['nombre' => 'LLATA', 'activo' => true]);
        $destino = Lugar::create(['nombre' => 'HUACAYBAMBA', 'activo' => true]);

        $greenterMock = $this->createMock(SunatGreenterService::class);
        $greenterMock->expects($this->once())
            ->method('emitirComprobante')
            ->willReturn([
                'status'      => false,
                'serie'       => null,
                'correlativo' => null,
                'hash'        => null,
                'cdr'         => null,
                'descripcion' => null,
                'error'       => '[1032] Comprobante anulado previamente',
            ]);

        $ticketService = new TicketService($greenterMock, app(ClienteService::class));

        $ticket = $ticketService->create([
            'uuid_local'              => (string) Str::uuid(),
            'lugar_origen_id'         => $origen->id,
            'lugar_destino_id'        => $destino->id,
            'precio'                  => 60.00,
            'dni_pasajero'            => '20612505161',
            'nombre_pasajero'         => 'INSTTALE ENGENHARIA LTDA SUCURSAL PERU',
            'metodo_pago'             => 'efectivo',
            'tipo_documento'          => 'FACTURA',
            'emitido_en'              => now()->toIso8601String(),
            'emitido_en_contingencia' => false,
        ]);

        $this->assertSame('FACTURA', $ticket->tipo_documento);
        $this->assertSame('20612505161', $ticket->documento_facturacion);
        $this->assertSame('INSTTALE ENGENHARIA LTDA SUCURSAL PERU', $ticket->nombre_facturacion);
        $this->assertFalse($ticket->sincronizado);
        $this->assertNull($ticket->cdr_status);

        $error = CpeError::where('documento_type', Ticket::class)
            ->where('documento_id', $ticket->id)
            ->first();
        $this->assertNotNull($error);
        $this->assertStringContainsString('1032', $error->error_mensaje);
    }
}
