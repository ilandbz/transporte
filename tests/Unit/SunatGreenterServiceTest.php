<?php

namespace Tests\Unit;

use App\Models\Ticket;
use App\Services\SunatGreenterService;
use Greenter\Xml\Builder\InvoiceBuilder;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SunatGreenterServiceTest extends TestCase
{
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
}
