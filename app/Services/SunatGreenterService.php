<?php

namespace App\Services;

use App\Models\CpeSerie;
use App\Models\Package;
use App\Models\Ticket;
use Carbon\Carbon;
use Greenter\Model\Client\Client;
use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company;
use Greenter\Model\Response\BillResult;
use Greenter\Model\Response\SummaryResult;
use Greenter\Model\Sale\FormaPagos\FormaPagoContado;
use Greenter\Model\Sale\Invoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\Note;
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
    public const TZ_PERU = 'America/Lima';

    private ?See $see = null;

    public function __construct()
    {
    }

    /**
     * Permite inyectar una instancia personalizada de See (útil para pruebas unitarias).
     */
    public function setSee(See $see): self
    {
        $this->see = $see;

        return $this;
    }

    /**
     * Obtiene la instancia See de forma diferida (lazy) para no requerir el certificado
     * cuando solo se ejecutan operaciones locales.
     */
    private function getSee(): See
    {
        if ($this->see === null) {
            $this->see = $this->buildSee();
        }

        return $this->see;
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

        // setClaveSOL concatena automáticamente RUC + usuario secundario.
        // Defensa: si sol_user trae el RUC antepuesto por error de configuración, se recorta.
        $ruc = (string) config('greenter.ruc');
        $solUser = (string) config('greenter.sol_user');
        if ($ruc !== '' && str_starts_with($solUser, $ruc) && strlen($solUser) > strlen($ruc)) {
            $solUser = substr($solUser, strlen($ruc));
        }

        $see->setClaveSOL(
            $ruc,
            $solUser,
            (string) config('greenter.sol_pass')
        );

        return $see;
    }

    /**
     * Reserva y retorna el siguiente correlativo secuencial para una serie usando la tabla
     * persistente `cpe_series` con bloqueo de fila (`lockForUpdate`), tomando el máximo entre:
     * - último correlativo persistido en `cpe_series`,
     * - máximo correlativo existente en BD (`tickets`/`packages`),
     * - piso mínimo configurado en `config/greenter.php` (`GREENTER_ULTIMO_CORRELATIVO_*`).
     */
    private function reservarSiguienteCorrelativo(string $tipoDocumento, string $serie, int $maxEnBd, int $pisoConfig): int
    {
        return DB::transaction(function () use ($tipoDocumento, $serie, $maxEnBd, $pisoConfig) {
            $registro = CpeSerie::where('serie', $serie)->lockForUpdate()->first();

            if (!$registro) {
                $registro = CpeSerie::create([
                    'tipo_documento'     => $tipoDocumento,
                    'serie'              => $serie,
                    'ultimo_correlativo' => 0,
                ]);
                $registro = CpeSerie::whereKey($registro->id)->lockForUpdate()->firstOrFail();
            }

            $base = max((int) $registro->ultimo_correlativo, $maxEnBd, $pisoConfig);
            $siguiente = $base + 1;

            $registro->update(['ultimo_correlativo' => $siguiente]);

            return $siguiente;
        });
    }

    /**
     * Detecta el mayor correlativo con CDR aceptado/guardado en disco (`R-{ruc}-{tipoDoc}-{serie}-{n}.zip`).
     */
    public function detectarMaxCorrelativoEnStorage(string $tipoDocCodigo, string $serie, ?string $cpeDir = null): int
    {
        $dir = $cpeDir ?? storage_path('app/cpe');
        if (!is_dir($dir)) {
            return 0;
        }

        $ruc = (string) config('greenter.ruc');
        $patron = sprintf(
            '/^R-%s-%s-%s-(\d+)\.zip$/',
            preg_quote($ruc, '/'),
            preg_quote($tipoDocCodigo, '/'),
            preg_quote($serie, '/')
        );

        $files = @scandir($dir);
        if (!is_array($files)) {
            return 0;
        }

        $max = 0;
        foreach ($files as $file) {
            if (preg_match($patron, $file, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return $max;
    }

    /**
     * Sincroniza la tabla `cpe_series` con el máximo correlativo encontrado entre:
     * `cpe_series`, registros en BD (`tickets`/`packages`), CDRs en `storage/app/cpe/`,
     * pisos de `.env` y pisos manuales opcionales. Nunca retrocede salvo `$forzar = true`.
     *
     * @param  array<string, int>  $pisosManuales  Claves: FACTURA, BOLETA, NC_FACTURA, NC_BOLETA, GRE
     * @return array<int, array<string, mixed>>
     */
    public function sincronizarSeries(array $pisosManuales = [], ?string $cpeDir = null, bool $forzar = false): array
    {
        $definiciones = [
            [
                'tipo'       => 'FACTURA',
                'tipo_sunat' => '01',
                'serie'      => (string) config('greenter.serie_factura', 'F001'),
                'piso_env'   => (int) config('greenter.ultimo_correlativo_factura', 0),
            ],
            [
                'tipo'       => 'BOLETA',
                'tipo_sunat' => '03',
                'serie'      => (string) config('greenter.serie_boleta', 'B001'),
                'piso_env'   => (int) config('greenter.ultimo_correlativo_boleta', 0),
            ],
            [
                'tipo'       => 'NC_FACTURA',
                'tipo_sunat' => '07',
                'serie'      => (string) config('greenter.serie_nc_factura', 'FC01'),
                'piso_env'   => (int) config('greenter.ultimo_correlativo_nc_factura', 0),
            ],
            [
                'tipo'       => 'NC_BOLETA',
                'tipo_sunat' => '07',
                'serie'      => (string) config('greenter.serie_nc_boleta', 'BC01'),
                'piso_env'   => (int) config('greenter.ultimo_correlativo_nc_boleta', 0),
            ],
            [
                'tipo'       => 'GRE',
                'tipo_sunat' => '31',
                'serie'      => (string) config('greenter.serie_gre', 'T001'),
                'piso_env'   => (int) config('greenter.ultimo_correlativo_gre', 0),
            ],
        ];

        $resumen = [];

        foreach ($definiciones as $def) {
            $tipo = $def['tipo'];
            $serie = $def['serie'];
            $maxBd = $this->obtenerMaxCorrelativoEnBd($tipo, $serie);
            $maxCdr = $this->detectarMaxCorrelativoEnStorage($def['tipo_sunat'], $serie, $cpeDir);
            $pisoEnv = max(0, $def['piso_env']);
            $pisoManual = isset($pisosManuales[$tipo]) ? max(0, (int) $pisosManuales[$tipo]) : null;

            $registro = DB::transaction(function () use ($tipo, $serie, $maxBd, $maxCdr, $pisoEnv, $pisoManual, $forzar) {
                $row = CpeSerie::where('serie', $serie)->lockForUpdate()->first();
                $actual = (int) ($row?->ultimo_correlativo ?? 0);

                if ($forzar && $pisoManual !== null) {
                    $nuevo = $pisoManual;
                } else {
                    $nuevo = max($actual, $maxBd, $maxCdr, $pisoEnv, $pisoManual ?? 0);
                }

                if ($row) {
                    if ($row->ultimo_correlativo !== $nuevo) {
                        $row->update(['ultimo_correlativo' => $nuevo]);
                    }
                    return $row->fresh();
                }

                return CpeSerie::create([
                    'tipo_documento'     => $tipo,
                    'serie'              => $serie,
                    'ultimo_correlativo' => $nuevo,
                ]);
            });

            $resumen[] = [
                'tipo'               => $tipo,
                'serie'              => $serie,
                'max_bd'             => $maxBd,
                'max_cdr'            => $maxCdr,
                'piso_env'           => $pisoEnv,
                'ultimo_correlativo' => (int) $registro->ultimo_correlativo,
                'proximo'            => (int) $registro->ultimo_correlativo + 1,
            ];
        }

        return $resumen;
    }

    private function obtenerMaxCorrelativoEnBd(string $tipo, string $serie): int
    {
        return match ($tipo) {
            'FACTURA', 'BOLETA' => (int) (Ticket::where('serie_cpe', $serie)->max('correlativo_cpe') ?? 0),
            'NC_FACTURA', 'NC_BOLETA' => $this->obtenerMaxNotaCreditoEnBd($serie),
            'GRE' => (int) (Package::where('serie_cpe', $serie)->max('correlativo_cpe') ?? 0),
            default => 0,
        };
    }

    private function obtenerMaxNotaCreditoEnBd(string $serieNc): int
    {
        $patron = "{$serieNc}-";
        $existentes = Ticket::where('nota_credito_numero', 'like', $patron . '%')
            ->pluck('nota_credito_numero');

        $max = 0;
        foreach ($existentes as $doc) {
            $sufijo = substr((string) $doc, strlen($patron));
            if (ctype_digit($sufijo)) {
                $max = max($max, (int) $sufijo);
            }
        }

        return $max;
    }

    /**
     * Obtiene y reserva el siguiente correlativo para Boleta o Factura.
     * Usa bloqueo de BD en `cpe_series` para evitar duplicados y pérdida de secuencia.
     */
    private function getSiguienteCorrelativo(string $tipo): int
    {
        $esBoleta = $tipo === 'BOLETA';
        $serie = $esBoleta
            ? (string) config('greenter.serie_boleta', 'B001')
            : (string) config('greenter.serie_factura', 'F001');
        $pisoConfig = $esBoleta
            ? (int) config('greenter.ultimo_correlativo_boleta', 0)
            : (int) config('greenter.ultimo_correlativo_factura', 0);

        $maxBd = (int) (Ticket::where('serie_cpe', $serie)->max('correlativo_cpe') ?? 0);

        return $this->reservarSiguienteCorrelativo($esBoleta ? 'BOLETA' : 'FACTURA', $serie, $maxBd, $pisoConfig);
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

        $descripcion = $this->construirDescripcionServicio($ticket);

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
     * Construye la descripción del servicio de transporte para el detalle del CPE.
     */
    private function construirDescripcionServicio(Ticket $ticket): string
    {
        return $ticket->concepto ?: implode(' | ', array_filter([
            'SERVICIO DE TRANSPORTE DE PASAJEROS',
            trim("{$ticket->origen_tramo} - {$ticket->destino_tramo}", ' -'),
            $ticket->ida_vuelta ? 'IDA Y VUELTA' : null,
            $ticket->numero_asiento ? "ASIENTO N°{$ticket->numero_asiento}" : null,
            $ticket->placa_vehiculo ? "PLACA: {$ticket->placa_vehiculo}" : null,
            $ticket->trip?->numero_manifiesto ? "MANIF: {$ticket->trip->numero_manifiesto}" : null,
        ]));
    }

    /**
     * Guarda XML firmado y CDR (.zip) en storage/app/cpe/ y extrae el DigestValue (hash).
     * Si ya existe un CDR guardado para ese nombre base, no sobrescribe el XML con un intento fallido.
     */
    private function persistirArchivosCpe(string $nombreBase, ?string $xml, ?string $cdrZip = null): ?string
    {
        $dir = storage_path('app/cpe');
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $hash = null;
        if ($xml !== null && $xml !== '') {
            $hash = (new XmlUtils())->getHashSign($xml) ?: null;
            $cdrYaExiste = is_file("{$dir}/R-{$nombreBase}.zip");

            if ($cdrZip !== null || !$cdrYaExiste) {
                file_put_contents("{$dir}/{$nombreBase}.xml", $xml);
            }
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
            // Validar certificado/See antes de consumir correlativo
            $see = $this->getSee();
            $correlativo = $this->getSiguienteCorrelativo($tipoComprobante);
            $invoice = $this->buildInvoice($ticket, $tipoDoc, $serie, $correlativo);

            $result = $see->send($invoice);
            $lastXml = $see->getFactory()->getLastXml();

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

            $result = $this->getSee()->send($testInvoice);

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
     * Determina si un comprobante electrónico aceptado por SUNAT supera el plazo de
     * días calendario para Comunicación de Baja (RA) / Resumen Diario (RC) y debe
     * anularse mediante Nota de Crédito Electrónica (tipo 07, motivo 01).
     */
    public function debeUsarNotaCredito(Ticket $ticket, ?Carbon $ahoraLima = null): bool
    {
        $hoyLima = ($ahoraLima ?? Carbon::now(self::TZ_PERU))->copy()->setTimezone(self::TZ_PERU)->startOfDay();
        $fechaEmisionLima = ($ticket->emitido_en ?? $ticket->created_at ?? $hoyLima)
            ->copy()
            ->setTimezone(self::TZ_PERU)
            ->startOfDay();

        $diasTranscurridos = (int) $fechaEmisionLima->diffInDays($hoyLima, false);
        $plazoMaximo = (int) config('transporte.sunat.dias_maximos_baja', 7);

        return $diasTranscurridos > $plazoMaximo;
    }

    /**
     * Construye el objeto Voided (Comunicación de Baja RA) para una Factura (01).
     */
    public function buildVoided(
        Ticket $ticket,
        string $motivo,
        string $correlativoDiario,
        ?\DateTimeInterface $fecComunicacion = null,
    ): Voided {
        $fecGeneracion = $ticket->emitido_en
            ? $ticket->emitido_en->copy()->setTimezone(self::TZ_PERU)->toDateTime()
            : Carbon::now(self::TZ_PERU)->toDateTime();

        $fecCom = $fecComunicacion ?? Carbon::now(self::TZ_PERU)->toDateTime();

        $detail = (new VoidedDetail())
            ->setTipoDoc('01')
            ->setSerie((string) $ticket->serie_cpe)
            ->setCorrelativo((string) $ticket->correlativo_cpe)
            ->setDesMotivoBaja(mb_substr(trim($motivo), 0, 100));

        return (new Voided())
            ->setCorrelativo($correlativoDiario)
            ->setFecGeneracion($fecGeneracion)
            ->setFecComunicacion($fecCom)
            ->setCompany($this->buildCompany())
            ->setDetails([$detail]);
    }

    /**
     * Construye el objeto Summary (Resumen Diario RC con estado 3 = Anulado) para una Boleta (03).
     */
    public function buildSummaryBaja(
        Ticket $ticket,
        string $correlativoDiario,
        ?\DateTimeInterface $fecResumen = null,
    ): Summary {
        $fecGeneracion = $ticket->emitido_en
            ? $ticket->emitido_en->copy()->setTimezone(self::TZ_PERU)->toDateTime()
            : Carbon::now(self::TZ_PERU)->toDateTime();

        $fecRes = $fecResumen ?? Carbon::now(self::TZ_PERU)->toDateTime();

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

        return (new Summary())
            ->setCorrelativo($correlativoDiario)
            ->setFecGeneracion($fecGeneracion)
            ->setFecResumen($fecRes)
            ->setCompany($this->buildCompany())
            ->setDetails([$detail]);
    }

    /**
     * Construye el objeto Note (Nota de Crédito Electrónica tipo 07, motivo 01 "Anulación de la operación").
     */
    public function buildNotaCredito(
        Ticket $ticket,
        string $motivo,
        string $serieNc,
        int $correlativoNc,
        ?\DateTimeInterface $fechaEmision = null,
    ): Note {
        $tipoDocAfectado = $ticket->tipo_documento === 'FACTURA' ? '01' : '03';
        $precio = round((float) $ticket->precio, 2);
        $exonerado = $this->esExonerado();

        if ($exonerado) {
            $valorVenta = $precio;
            $igv = 0.00;
            $porcentajeIgv = 0.0;
            $tipAfeIgv = '20';
        } else {
            $valorVenta = round($precio / 1.18, 2);
            $igv = round($precio - $valorVenta, 2);
            $porcentajeIgv = 18.0;
            $tipAfeIgv = '10';
        }

        $clienteData = $this->resolverCliente($ticket, $tipoDocAfectado);
        $client = (new Client())
            ->setTipoDoc($clienteData['tipo'])
            ->setNumDoc($clienteData['numero'])
            ->setRznSocial($clienteData['nombre']);

        $detail = (new SaleDetail())
            ->setCodProducto('PASAJE')
            ->setUnidad('ZZ')
            ->setCantidad(1)
            ->setDescripcion($this->construirDescripcionServicio($ticket))
            ->setMtoValorUnitario($valorVenta)
            ->setMtoValorVenta($valorVenta)
            ->setMtoBaseIgv($valorVenta)
            ->setPorcentajeIgv($porcentajeIgv)
            ->setIgv($igv)
            ->setTotalImpuestos($igv)
            ->setTipAfeIgv($tipAfeIgv)
            ->setMtoPrecioUnitario($precio);

        $fecEmision = $fechaEmision ?? Carbon::now(self::TZ_PERU)->toDateTime();

        $note = (new Note())
            ->setUblVersion('2.1')
            ->setTipoDoc('07')
            ->setSerie($serieNc)
            ->setCorrelativo((string) $correlativoNc)
            ->setFechaEmision($fecEmision)
            ->setTipDocAfectado($tipoDocAfectado)
            ->setNumDocfectado("{$ticket->serie_cpe}-{$ticket->correlativo_cpe}")
            ->setCodMotivo('01') // Catálogo N°09 SUNAT: Anulación de la operación
            ->setDesMotivo(mb_substr(trim($motivo), 0, 250))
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
            $note->setMtoOperExoneradas($valorVenta);
        } else {
            $note->setMtoOperGravadas($valorVenta);
        }

        return $note;
    }

    /**
     * Calcula el siguiente correlativo diario para RA (Comunicación de Baja) o RC (Resumen Diario).
     */
    private function getSiguienteCorrelativoBaja(string $prefijo, string $fechaYmd): string
    {
        $patron = "{$prefijo}-{$fechaYmd}-";
        $existentes = Ticket::where('documento_baja', 'like', $patron . '%')
            ->pluck('documento_baja');

        $max = 0;
        foreach ($existentes as $doc) {
            $sufijo = substr((string) $doc, strlen($patron));
            if (ctype_digit($sufijo)) {
                $max = max($max, (int) $sufijo);
            }
        }

        return (string) ($max + 1);
    }

    /**
     * Calcula y reserva el siguiente correlativo secuencial para una serie de Nota de Crédito (FC01 / BC01).
     */
    private function getSiguienteCorrelativoNotaCredito(string $serieNc, bool $esFactura = true): int
    {
        $tipo = $esFactura ? 'NC_FACTURA' : 'NC_BOLETA';
        $pisoConfig = $esFactura
            ? (int) config('greenter.ultimo_correlativo_nc_factura', 0)
            : (int) config('greenter.ultimo_correlativo_nc_boleta', 0);

        $maxBd = $this->obtenerMaxNotaCreditoEnBd($serieNc);

        return $this->reservarSiguienteCorrelativo($tipo, $serieNc, $maxBd, $pisoConfig);
    }

    /**
     * Emite una Nota de Crédito Electrónica (tipo 07, motivo 01) en SUNAT para anular la operación.
     *
     * @return array<string, mixed>
     */
    public function emitirNotaCreditoAnulacion(Ticket $ticket, string $motivo): array
    {
        $esFactura = $ticket->tipo_documento === 'FACTURA';
        $serieNc = $esFactura
            ? (string) config('greenter.serie_nc_factura', 'FC01')
            : (string) config('greenter.serie_nc_boleta', 'BC01');

        try {
            $see = $this->getSee();
            $correlativoNc = $this->getSiguienteCorrelativoNotaCredito($serieNc, $esFactura);
            $note = $this->buildNotaCredito($ticket, $motivo, $serieNc, $correlativoNc);
            $numeroNc = $serieNc . '-' . str_pad((string) $correlativoNc, 8, '0', STR_PAD_LEFT);

            $result = $see->send($note);
            $lastXml = $see->getFactory()->getLastXml();

            if (!$result || !$result->isSuccess()) {
                $this->persistirArchivosCpe($note->getName(), $lastXml);
                $errorMsg = $result?->getError()?->getMessage() ?? 'Error desconocido al emitir Nota de Crédito en SUNAT';
                $errorCode = $result?->getError()?->getCode();
                $detalleError = $errorCode ? "[{$errorCode}] {$errorMsg}" : $errorMsg;

                Log::error("Greenter error NC {$note->getName()}: {$detalleError}");

                return [
                    'status'              => false,
                    'estado_sunat'        => 'baja_rechazada',
                    'documento_baja'      => null,
                    'nota_credito_numero' => null,
                    'cdr'                 => $errorCode ? (string) $errorCode : null,
                    'descripcion'         => null,
                    'error'               => $detalleError,
                ];
            }

            /** @var BillResult $result */
            $this->persistirArchivosCpe($note->getName(), $lastXml, $result->getCdrZip());
            $cdr = $result->getCdrResponse();
            $code = (int) $cdr->getCode();

            Log::info("NC {$note->getName()}: CDR code={$code} — {$cdr->getDescription()}");

            if ($code !== 0) {
                $detalleError = "[{$code}] {$cdr->getDescription()}";

                return [
                    'status'              => false,
                    'estado_sunat'        => 'baja_rechazada',
                    'documento_baja'      => null,
                    'nota_credito_numero' => null,
                    'cdr'                 => (string) $code,
                    'descripcion'         => $cdr->getDescription(),
                    'error'               => $detalleError,
                ];
            }

            return [
                'status'              => true,
                'estado_sunat'        => 'nc_emitida',
                'documento_baja'      => null,
                'nota_credito_numero' => $numeroNc,
                'cdr'                 => '0',
                'descripcion'         => $cdr->getDescription(),
                'notas'               => $cdr->getNotes(),
                'error'               => null,
            ];
        } catch (\Exception $e) {
            Log::error("SunatGreenterService::emitirNotaCreditoAnulacion — " . $e->getMessage());

            return [
                'status'              => false,
                'estado_sunat'        => 'baja_rechazada',
                'documento_baja'      => null,
                'nota_credito_numero' => null,
                'cdr'                 => null,
                'descripcion'         => null,
                'error'               => $e->getMessage(),
            ];
        }
    }

    /**
     * Anula un comprobante electrónico aceptado por SUNAT:
     * - Si han pasado más de 7 días calendario: Nota de Crédito Electrónica (tipo 07, motivo 01)
     * - Dentro de los 7 días calendario:
     *   - Factura (01): Comunicación de Baja (RA)
     *   - Boleta  (03): Resumen Diario (RC) con estado '3' (Anulado)
     *
     * @return array<string, mixed>
     */
    public function anularComprobante(Ticket $ticket, string $motivo): array
    {
        if ($this->debeUsarNotaCredito($ticket)) {
            return $this->emitirNotaCreditoAnulacion($ticket, $motivo);
        }

        try {
            $esFactura = $ticket->tipo_documento === 'FACTURA';
            $ahoraLima = Carbon::now(self::TZ_PERU);
            $prefijo = $esFactura ? 'RA' : 'RC';
            $correlativoDiario = $this->getSiguienteCorrelativoBaja($prefijo, $ahoraLima->format('Ymd'));

            $documento = $esFactura
                ? $this->buildVoided($ticket, $motivo, $correlativoDiario, $ahoraLima->toDateTime())
                : $this->buildSummaryBaja($ticket, $correlativoDiario, $ahoraLima->toDateTime());

            $documentoBaja = $documento->getXmlId();

            $see = $this->getSee();
            $result = $see->send($documento);
            $lastXml = $see->getFactory()->getLastXml();

            if (!$result || !$result->isSuccess()) {
                $this->persistirArchivosCpe($documento->getName(), $lastXml);
                $errorMsg = $result?->getError()?->getMessage() ?? 'Error al enviar baja/resumen a SUNAT';
                $errorCode = $result?->getError()?->getCode();
                $detalleError = $errorCode ? "[{$errorCode}] {$errorMsg}" : $errorMsg;
                Log::error("Greenter error baja {$documento->getName()}: {$detalleError}");

                return [
                    'status'              => false,
                    'estado_sunat'        => 'baja_rechazada',
                    'documento_baja'      => null,
                    'nota_credito_numero' => null,
                    'cdr'                 => $errorCode ? (string) $errorCode : null,
                    'descripcion'         => null,
                    'error'               => $detalleError,
                ];
            }

            /** @var SummaryResult $result */
            $ticketSunat = $result->getTicket();
            $statusResult = null;

            // Consultar el estado del ticket asíncrono (hasta 3 intentos si SUNAT responde 98 = En proceso)
            for ($intento = 0; $intento < 3; $intento++) {
                $statusResult = $see->getStatus($ticketSunat);
                if ((int) $statusResult->getCode() !== 98) {
                    break;
                }
                if ($intento < 2 && !app()->runningUnitTests()) {
                    sleep(2);
                }
            }

            // Código 98 = En proceso en SUNAT (enviada correctamente, pendiente de confirmación)
            if ($statusResult && (int) $statusResult->getCode() === 98) {
                $this->persistirArchivosCpe($documento->getName(), $lastXml);
                $descProceso = "Comunicación {$documentoBaja} enviada a SUNAT, en proceso (ticket {$ticketSunat}).";
                Log::info("BAJA/RC {$documento->getName()} (ticket {$ticketSunat}): en proceso (código 98)");

                return [
                    'status'              => true,
                    'estado_sunat'        => 'baja_enviada',
                    'documento_baja'      => $documentoBaja,
                    'nota_credito_numero' => null,
                    'cdr'                 => '98',
                    'descripcion'         => $descProceso,
                    'ticket_sunat'        => $ticketSunat,
                    'error'               => null,
                ];
            }

            if (!$statusResult || !$statusResult->isSuccess()) {
                $this->persistirArchivosCpe($documento->getName(), $lastXml);
                $cdr = $statusResult?->getCdrResponse();
                $errorCode = $statusResult?->getError()?->getCode() ?? $cdr?->getCode() ?? $statusResult?->getCode();
                $errorMsg = $statusResult?->getError()?->getMessage()
                    ?? $cdr?->getDescription()
                    ?? "SUNAT rechazó el ticket {$ticketSunat}";
                $detalleError = $errorCode ? "[{$errorCode}] {$errorMsg}" : $errorMsg;
                Log::error("Greenter error getStatus({$ticketSunat}): {$detalleError}");

                return [
                    'status'              => false,
                    'estado_sunat'        => 'baja_rechazada',
                    'documento_baja'      => null,
                    'nota_credito_numero' => null,
                    'cdr'                 => $errorCode ? (string) $errorCode : null,
                    'descripcion'         => $cdr?->getDescription(),
                    'ticket_sunat'        => $ticketSunat,
                    'error'               => $detalleError,
                ];
            }

            $this->persistirArchivosCpe($documento->getName(), $lastXml, $statusResult->getCdrZip());
            $cdr = $statusResult->getCdrResponse();
            $code = (int) $cdr->getCode();

            Log::info("BAJA/RC {$documento->getName()} (ticket {$ticketSunat}): CDR code={$code} — {$cdr->getDescription()}");

            if ($code !== 0) {
                $detalleError = "[{$code}] {$cdr->getDescription()}";

                return [
                    'status'              => false,
                    'estado_sunat'        => 'baja_rechazada',
                    'documento_baja'      => null,
                    'nota_credito_numero' => null,
                    'cdr'                 => (string) $code,
                    'descripcion'         => $cdr->getDescription(),
                    'ticket_sunat'        => $ticketSunat,
                    'error'               => $detalleError,
                ];
            }

            return [
                'status'              => true,
                'estado_sunat'        => 'baja_aceptada',
                'documento_baja'      => $documentoBaja,
                'nota_credito_numero' => null,
                'cdr'                 => '0',
                'descripcion'         => $cdr->getDescription(),
                'notas'               => $cdr->getNotes(),
                'ticket_sunat'        => $ticketSunat,
                'error'               => null,
            ];
        } catch (\Exception $e) {
            Log::error("SunatGreenterService::anularComprobante — " . $e->getMessage());

            return [
                'status'              => false,
                'estado_sunat'        => 'baja_rechazada',
                'documento_baja'      => null,
                'nota_credito_numero' => null,
                'cdr'                 => null,
                'descripcion'         => null,
                'error'               => $e->getMessage(),
            ];
        }
    }
}
