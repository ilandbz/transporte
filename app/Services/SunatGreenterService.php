<?php

namespace App\Services;

use App\Models\Package;
use App\Models\Ticket;
use Greenter\Model\Client\Client;
use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company;
use Greenter\Model\Response\BillResult;
use Greenter\Model\Response\SummaryResult;
use Greenter\Model\Sale\FormaPagos\FormaPagoContado;
use Greenter\Model\Sale\Invoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\SaleDetail;
use Greenter\Model\Summary\Summary;
use Greenter\Model\Summary\SummaryDetail;
use Greenter\Model\Voided\Voided;
use Greenter\Model\Voided\VoidedDetail;
use Greenter\Report\XmlUtils;
use Greenter\See;
use Greenter\Ws\Services\SunatEndpoints;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SunatGreenterService
{
    private See $see;

    public function __construct()
    {
        $this->see = $this->buildSee();
    }

    /**
     * Construye la instancia See con certificado PEM y credenciales SOL.
     */
    private function buildSee(): See
    {
        $see = new See();

        $rawCertPath = (string) config('greenter.cert_path');
        $certPath = is_file($rawCertPath) ? $rawCertPath : base_path($rawCertPath);

        if (!is_file($certPath) || !is_readable($certPath)) {
            throw new \RuntimeException("Certificado SUNAT no encontrado o sin permisos de lectura: {$certPath}");
        }

        $certContent = file_get_contents($certPath);
        if ($certContent === false || trim($certContent) === '') {
            throw new \RuntimeException("No se pudo leer el contenido del certificado SUNAT: {$certPath}");
        }

        $see->setCertificate($certContent);

        $produccion = (bool) config('greenter.produccion', false);
        $see->setService(
            $produccion
                ? SunatEndpoints::FE_PRODUCCION
                : SunatEndpoints::FE_BETA
        );

        // setClaveSOL concatena automáticamente RUC + usuario secundario
        $see->setClaveSOL(
            (string) config('greenter.ruc'),
            (string) config('greenter.sol_user'),
            (string) config('greenter.sol_pass')
        );

        return $see;
    }

    /**
     * Obtiene el siguiente correlativo para una serie.
     * Usa bloqueo de BD para evitar duplicados en concurrencia.
     */
    private function getSiguienteCorrelativo(string $tipo): int
    {
        return DB::transaction(function () use ($tipo) {
            $serie = $tipo === 'BOLETA'
                ? config('greenter.serie_boleta')
                : config('greenter.serie_factura');

            $ultimo = Ticket::where('serie_cpe', $serie)
                ->lockForUpdate()
                ->max('correlativo_cpe');

            return ($ultimo ?? 0) + 1;
        });
    }

    /**
     * Construye el objeto Company (emisor) desde config/greenter.php.
     */
    private function buildCompany(): Company
    {
        $address = (new Address())
            ->setUbigueo((string) config('greenter.ubigeo'))
            ->setDepartamento((string) config('greenter.departamento'))
            ->setProvincia((string) config('greenter.provincia'))
            ->setDistrito((string) config('greenter.distrito'))
            ->setUrbanizacion('-')
            ->setDireccion((string) config('greenter.direccion'))
            ->setCodLocal((string) config('greenter.cod_local', '0000'));

        return (new Company())
            ->setRuc((string) config('greenter.ruc'))
            ->setRazonSocial((string) config('greenter.razon_social'))
            ->setNombreComercial((string) config('greenter.nombre_comercial'))
            ->setAddress($address);
    }

    /**
     * Indica si los pasajes se emiten exonerados de IGV (Código 20 - Apéndice II Ley del IGV).
     */
    private function esExonerado(): bool
    {
        return (string) config('greenter.afectacion_igv', '20') === '20';
    }

    /**
     * Convierte monto numérico a leyenda SUNAT (Catálogo 52 - código 1000).
     */
    private function montoEnLetras(float $monto): string
    {
        $formateado = number_format(round($monto, 2), 2, '.', '');
        [$entero, $centavos] = explode('.', $formateado);

        return "SON {$entero} CON {$centavos}/100 SOLES";
    }

    /**
     * Resuelve tipo y número de documento del cliente según Catálogo N°06 SUNAT.
     *
     * @return array{tipo: string, numero: string, nombre: string}
     */
    private function resolverCliente(Ticket $ticket, string $tipoDoc): array
    {
        if ($tipoDoc === '01') {
            $doc = trim((string) ($ticket->documento_facturacion ?: $ticket->dni_pasajero ?: ''));
            $nombre = trim((string) ($ticket->nombre_facturacion ?: $ticket->nombre_pasajero ?: ''));

            return [
                'tipo'   => '6', // RUC
                'numero' => $doc !== '' ? $doc : '00000000000',
                'nombre' => $nombre !== '' ? $nombre : 'CLIENTE EMPRESA',
            ];
        }

        $doc = trim((string) ($ticket->documento_facturacion ?: $ticket->dni_pasajero ?: ''));
        $nombre = trim((string) ($ticket->nombre_facturacion ?: $ticket->nombre_pasajero ?: 'CLIENTES VARIOS'));

        if (preg_match('/^\d{11}$/', $doc)) {
            $tipDoc = '6';
            $numDoc = $doc;
        } elseif (preg_match('/^\d{8}$/', $doc) && $doc !== '00000000') {
            $tipDoc = '1';
            $numDoc = $doc;
        } else {
            $tipDoc = '0';
            $numDoc = $doc !== '' ? $doc : '-';
        }

        return [
            'tipo'   => $tipDoc,
            'numero' => $numDoc,
            'nombre' => $nombre !== '' ? $nombre : 'CLIENTES VARIOS',
        ];
    }

    /**
     * Construye el objeto Invoice UBL 2.1 para Boleta (03) o Factura (01).
     */
    public function buildInvoice(Ticket $ticket, string $tipoDoc, string $serie, int $correlativo): Invoice
    {
        $precio = round((float) $ticket->precio, 2);
        $exonerado = $this->esExonerado();

        if ($exonerado) {
            $valorVenta = $precio;
            $igv = 0.00;
            $porcentajeIgv = 0.0;
            $tipAfeIgv = '20'; // Exonerado - Operación Onerosa
        } else {
            $valorVenta = round($precio / 1.18, 2);
            $igv = round($precio - $valorVenta, 2);
            $porcentajeIgv = 18.0;
            $tipAfeIgv = '10'; // Gravado - Operación Onerosa
        }

        $clienteData = $this->resolverCliente($ticket, $tipoDoc);
        $client = (new Client())
            ->setTipoDoc($clienteData['tipo'])
            ->setNumDoc($clienteData['numero'])
            ->setRznSocial($clienteData['nombre']);

        $descripcion = $ticket->concepto ?: implode(' | ', array_filter([
            'SERVICIO DE TRANSPORTE DE PASAJEROS',
            trim("{$ticket->origen_tramo} - {$ticket->destino_tramo}", ' -'),
            $ticket->ida_vuelta ? 'IDA Y VUELTA' : null,
            $ticket->numero_asiento ? "ASIENTO N°{$ticket->numero_asiento}" : null,
            $ticket->placa_vehiculo ? "PLACA: {$ticket->placa_vehiculo}" : null,
            $ticket->trip?->numero_manifiesto ? "MANIF: {$ticket->trip->numero_manifiesto}" : null,
        ]));

        $detail = (new SaleDetail())
            ->setCodProducto('PASAJE')
            ->setUnidad('ZZ')               // ZZ = Servicio
            ->setCantidad(1)
            ->setDescripcion($descripcion)
            ->setMtoValorUnitario($valorVenta)
            ->setMtoValorVenta($valorVenta)
            ->setMtoBaseIgv($valorVenta)
            ->setPorcentajeIgv($porcentajeIgv)
            ->setIgv($igv)
            ->setTotalImpuestos($igv)
            ->setTipAfeIgv($tipAfeIgv)
            ->setMtoPrecioUnitario($precio);

        $fechaEmision = $ticket->emitido_en
            ? $ticket->emitido_en->toDateTime()
            : new \DateTime();

        $invoice = (new Invoice())
            ->setUblVersion('2.1')
            ->setTipoOperacion('0101')      // Venta interna
            ->setTipoDoc($tipoDoc)          // 01 = Factura, 03 = Boleta
            ->setSerie($serie)
            ->setCorrelativo((string) $correlativo)
            ->setFechaEmision($fechaEmision)
            ->setTipoMoneda('PEN')
            ->setClient($client)
            ->setCompany($this->buildCompany())
            ->setMtoIGV($igv)
            ->setTotalImpuestos($igv)
            ->setValorVenta($valorVenta)
            ->setSubTotal($precio)
            ->setMtoImpVenta($precio)
            ->setDetails([$detail])
            ->setLegends([
                (new Legend())
                    ->setCode('1000')
                    ->setValue($this->montoEnLetras($precio)),
            ]);

        if ($exonerado) {
            $invoice->setMtoOperExoneradas($valorVenta);
        } else {
            $invoice->setMtoOperGravadas($valorVenta);
        }

        // Obligatorio en UBL 2.1 Producción para Facturas (RS 193-2020/SUNAT)
        if ($tipoDoc === '01') {
            $invoice->setFormaPago(new FormaPagoContado());
        }

        return $invoice;
    }

    /**
     * Guarda XML firmado y CDR (.zip) en storage/app/cpe/ y extrae el DigestValue (hash).
     */
    private function persistirArchivosCpe(string $nombreBase, ?string $xml, ?string $cdrZip = null): ?string
    {
        $dir = storage_path('app/cpe');
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $hash = null;
        if ($xml !== null && $xml !== '') {
            file_put_contents("{$dir}/{$nombreBase}.xml", $xml);
            $hash = (new XmlUtils())->getHashSign($xml) ?: null;
        }

        if ($cdrZip !== null && $cdrZip !== '') {
            file_put_contents("{$dir}/R-{$nombreBase}.zip", $cdrZip);
        }

        return $hash;
    }

    /**
     * Envía un Invoice (Boleta o Factura) a SUNAT y retorna resultado estructurado.
     */
    private function enviarInvoice(Ticket $ticket, string $tipoComprobante): array
    {
        $tipoDoc = $tipoComprobante === 'FACTURA' ? '01' : '03';
        $serie = $tipoComprobante === 'FACTURA'
            ? (string) config('greenter.serie_factura')
            : (string) config('greenter.serie_boleta');

        try {
            $correlativo = $this->getSiguienteCorrelativo($tipoComprobante);
            $invoice = $this->buildInvoice($ticket, $tipoDoc, $serie, $correlativo);

            $result = $this->see->send($invoice);
            $lastXml = $this->see->getFactory()->getLastXml();

            if (!$result || !$result->isSuccess()) {
                $this->persistirArchivosCpe($invoice->getName(), $lastXml);
                $errorMsg = $result?->getError()?->getMessage() ?? 'Error desconocido al conectar con SUNAT';
                $errorCode = $result?->getError()?->getCode();
                $detalleError = $errorCode ? "[{$errorCode}] {$errorMsg}" : $errorMsg;

                Log::error("Greenter error emisión {$invoice->getName()}: {$detalleError}");

                return [
                    'status'      => false,
                    'serie'       => null,
                    'correlativo' => null,
                    'hash'        => null,
                    'cdr'         => null,
                    'descripcion' => null,
                    'error'       => $detalleError,
                ];
            }

            /** @var BillResult $result */
            $hash = $this->persistirArchivosCpe($invoice->getName(), $lastXml, $result->getCdrZip());
            $cdr = $result->getCdrResponse();
            $code = (int) $cdr->getCode();

            Log::info("CPE {$invoice->getName()}: CDR code={$code} — {$cdr->getDescription()}");

            return [
                'status'      => $code === 0,
                'serie'       => $serie,
                'correlativo' => $correlativo,
                'hash'        => $hash,
                'cdr'         => (string) $code,
                'descripcion' => $cdr->getDescription(),
                'notas'       => $cdr->getNotes(),
                'error'       => $code === 0 ? null : $cdr->getDescription(),
            ];
        } catch (\Exception $e) {
            Log::error("SunatGreenterService::enviarInvoice({$tipoComprobante}) — " . $e->getMessage());

            return [
                'status'      => false,
                'serie'       => null,
                'correlativo' => null,
                'hash'        => null,
                'cdr'         => null,
                'descripcion' => null,
                'error'       => $e->getMessage(),
            ];
        }
    }

    /**
     * Emite automáticamente Boleta o Factura según $ticket->tipo_documento.
     */
    public function emitirComprobante(Ticket $ticket): array
    {
        return $ticket->tipo_documento === 'FACTURA'
            ? $this->emitirFactura($ticket)
            : $this->emitirBoleta($ticket);
    }

    /**
     * Emite una Boleta de Venta Electrónica (03) para un pasaje.
     */
    public function emitirBoleta(Ticket $ticket): array
    {
        return $this->enviarInvoice($ticket, 'BOLETA');
    }

    /**
     * Emite una Factura Electrónica (01) para un cliente con RUC.
     */
    public function emitirFactura(Ticket $ticket): array
    {
        return $this->enviarInvoice($ticket, 'FACTURA');
    }

    /**
     * Emite Guía de Remisión Electrónica (GRE) para encomiendas.
     * Tipo T001 — Transportista.
     */
    public function emitirGRE(Package $package): array
    {
        try {
            $serie = config('greenter.serie_gre');
            $correlativo = DB::transaction(function () use ($serie) {
                $ultimo = Package::where('serie_cpe', $serie)->lockForUpdate()->max('correlativo_cpe');
                return ($ultimo ?? 0) + 1;
            });

            // TODO: implementar GRE mediante API REST OAuth2 de SUNAT
            Log::info("GRE {$serie}-{$correlativo} para Package #{$package->id} — pendiente implementación completa");

            return [
                'status'      => false,
                'serie'       => null,
                'correlativo' => null,
                'cdr'         => null,
                'error'       => 'GRE pendiente de implementación completa',
            ];
        } catch (\Exception $e) {
            Log::error("SunatGreenterService::emitirGRE — " . $e->getMessage());

            return [
                'status'      => false,
                'serie'       => null,
                'correlativo' => null,
                'cdr'         => null,
                'error'       => $e->getMessage(),
            ];
        }
    }

    /**
     * Prueba de conexión con SUNAT Beta (bloqueada automáticamente en Producción).
     */
    public function testConexion(): array
    {
        if ((bool) config('greenter.produccion', false)) {
            return [
                'ok'      => false,
                'mensaje' => 'testConexion() está bloqueado en modo PRODUCCIÓN para evitar emitir comprobantes ficticios.',
            ];
        }

        try {
            $exonerado = $this->esExonerado();
            $precio = 10.00;
            $valorVenta = $exonerado ? $precio : round($precio / 1.18, 2);
            $igv = $exonerado ? 0.00 : round($precio - $valorVenta, 2);

            $testInvoice = (new Invoice())
                ->setUblVersion('2.1')
                ->setTipoOperacion('0101')
                ->setTipoDoc('03')
                ->setSerie((string) config('greenter.serie_boleta', 'B001'))
                ->setCorrelativo('99999999')
                ->setFechaEmision(new \DateTime())
                ->setTipoMoneda('PEN')
                ->setClient(
                    (new Client())
                        ->setTipoDoc('0')
                        ->setNumDoc('-')
                        ->setRznSocial('TEST')
                )
                ->setCompany($this->buildCompany())
                ->setMtoIGV($igv)
                ->setTotalImpuestos($igv)
                ->setValorVenta($valorVenta)
                ->setSubTotal($precio)
                ->setMtoImpVenta($precio)
                ->setDetails([
                    (new SaleDetail())
                        ->setCodProducto('TEST')
                        ->setUnidad('ZZ')
                        ->setCantidad(1)
                        ->setDescripcion('PRUEBA CONEXION')
                        ->setMtoValorUnitario($valorVenta)
                        ->setMtoValorVenta($valorVenta)
                        ->setMtoBaseIgv($valorVenta)
                        ->setPorcentajeIgv($exonerado ? 0.0 : 18.0)
                        ->setIgv($igv)
                        ->setTotalImpuestos($igv)
                        ->setTipAfeIgv($exonerado ? '20' : '10')
                        ->setMtoPrecioUnitario($precio),
                ])
                ->setLegends([
                    (new Legend())->setCode('1000')->setValue($this->montoEnLetras($precio)),
                ]);

            if ($exonerado) {
                $testInvoice->setMtoOperExoneradas($valorVenta);
            } else {
                $testInvoice->setMtoOperGravadas($valorVenta);
            }

            $result = $this->see->send($testInvoice);

            if (!$result || !$result->isSuccess()) {
                return [
                    'ok'      => false,
                    'mensaje' => 'Error de conexión: ' . ($result?->getError()?->getMessage() ?? 'Sin respuesta'),
                ];
            }

            /** @var BillResult $result */
            $cdr = $result->getCdrResponse();

            return [
                'ok'          => true,
                'cdr_code'    => $cdr->getCode(),
                'descripcion' => $cdr->getDescription(),
                'mensaje'     => 'Conexión con SUNAT Beta exitosa',
            ];
        } catch (\Exception $e) {
            return ['ok' => false, 'mensaje' => $e->getMessage()];
        }
    }

    /**
     * Anula un comprobante electrónico aceptado por SUNAT:
     * - Factura (01): Comunicación de Baja (RA)
     * - Boleta  (03): Resumen Diario (RC) con estado '3' (Anulado)
     */
    public function anularComprobante(Ticket $ticket, string $motivo): array
    {
        try {
            $esFactura = $ticket->tipo_documento === 'FACTURA';
            $correlativoDiario = str_pad((string) ($ticket->id % 99999), 5, '0', STR_PAD_LEFT);
            $fecGeneracion = $ticket->emitido_en ? $ticket->emitido_en->toDateTime() : new \DateTime();

            if ($esFactura) {
                $detail = (new VoidedDetail())
                    ->setTipoDoc('01')
                    ->setSerie((string) $ticket->serie_cpe)
                    ->setCorrelativo((string) $ticket->correlativo_cpe)
                    ->setDesMotivoBaja($motivo);

                $documento = (new Voided())
                    ->setCorrelativo($correlativoDiario)
                    ->setFecGeneracion($fecGeneracion)
                    ->setFecComunicacion(new \DateTime())
                    ->setCompany($this->buildCompany())
                    ->setDetails([$detail]);
            } else {
                $precio = round((float) $ticket->precio, 2);
                $exonerado = $this->esExonerado();
                $valorVenta = $exonerado ? $precio : round($precio / 1.18, 2);
                $igv = $exonerado ? 0.00 : round($precio - $valorVenta, 2);
                $cliente = $this->resolverCliente($ticket, '03');

                $detail = (new SummaryDetail())
                    ->setTipoDoc('03')
                    ->setSerieNro("{$ticket->serie_cpe}-{$ticket->correlativo_cpe}")
                    ->setClienteTipo($cliente['tipo'])
                    ->setClienteNro($cliente['numero'])
                    ->setEstado('3') // 3 = Anulado
                    ->setTotal($precio)
                    ->setMtoIGV($igv);

                if ($exonerado) {
                    $detail->setMtoOperExoneradas($valorVenta);
                } else {
                    $detail->setMtoOperGravadas($valorVenta);
                }

                $documento = (new Summary())
                    ->setCorrelativo($correlativoDiario)
                    ->setFecGeneracion($fecGeneracion)
                    ->setFecResumen(new \DateTime())
                    ->setCompany($this->buildCompany())
                    ->setDetails([$detail]);
            }

            $result = $this->see->send($documento);
            $lastXml = $this->see->getFactory()->getLastXml();

            if (!$result || !$result->isSuccess()) {
                $this->persistirArchivosCpe($documento->getName(), $lastXml);
                $errorMsg = $result?->getError()?->getMessage() ?? 'Error al enviar baja/resumen a SUNAT';
                Log::error("Greenter error baja {$documento->getName()}: {$errorMsg}");

                return ['status' => false, 'cdr' => null, 'descripcion' => null, 'error' => $errorMsg];
            }

            /** @var SummaryResult $result */
            $ticketSunat = $result->getTicket();
            $statusResult = null;

            // Consultar el estado del ticket asíncrono (hasta 3 intentos si SUNAT responde 98 = En proceso)
            for ($intento = 0; $intento < 3; $intento++) {
                $statusResult = $this->see->getStatus($ticketSunat);
                if ($statusResult->getCode() !== '98') {
                    break;
                }
                sleep(2);
            }

            if (!$statusResult || !$statusResult->isSuccess()) {
                $this->persistirArchivosCpe($documento->getName(), $lastXml);
                $errorMsg = $statusResult?->getError()?->getMessage()
                    ?? "Ticket SUNAT {$ticketSunat} aún en proceso (código: {$statusResult?->getCode()})";
                Log::error("Greenter error getStatus({$ticketSunat}): {$errorMsg}");

                return [
                    'status'       => false,
                    'cdr'          => $statusResult?->getCode(),
                    'descripcion'  => null,
                    'ticket_sunat' => $ticketSunat,
                    'error'        => $errorMsg,
                ];
            }

            $this->persistirArchivosCpe($documento->getName(), $lastXml, $statusResult->getCdrZip());
            $cdr = $statusResult->getCdrResponse();
            $code = (int) $cdr->getCode();

            Log::info("BAJA/RC {$documento->getName()} (ticket {$ticketSunat}): CDR code={$code} — {$cdr->getDescription()}");

            return [
                'status'       => $code === 0,
                'cdr'          => (string) $code,
                'descripcion'  => $cdr->getDescription(),
                'notas'        => $cdr->getNotes(),
                'ticket_sunat' => $ticketSunat,
                'error'        => $code === 0 ? null : $cdr->getDescription(),
            ];
        } catch (\Exception $e) {
            Log::error("SunatGreenterService::anularComprobante — " . $e->getMessage());

            return ['status' => false, 'cdr' => null, 'descripcion' => null, 'error' => $e->getMessage()];
        }
    }
}
