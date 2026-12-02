@php
    $tipoDocumento = $ticket->tipo_documento ?? 'TICKET_INTERNO';
    $esFactura = $tipoDocumento === 'FACTURA';
    $esBoleta = $tipoDocumento === 'BOLETA';
    $esCpe = $esFactura || $esBoleta;

    $tituloComprobante = match ($tipoDocumento) {
        'FACTURA' => 'FACTURA ELECTRÓNICA',
        'BOLETA'  => 'BOLETA DE VENTA ELECTRÓNICA',
        default   => 'TICKET DE VIAJE',
    };

    $numeroComprobante = $ticket->serie_cpe
        ? $ticket->serie_cpe . ' - ' . str_pad((string) $ticket->correlativo_cpe, 8, '0', STR_PAD_LEFT)
        : null;

    $docCliente = trim((string) ($ticket->documento_facturacion ?: $ticket->dni_pasajero ?: ''));
    $nombreCliente = trim((string) ($ticket->nombre_facturacion ?: $ticket->nombre_pasajero ?: 'CLIENTES VARIOS'));
    $etiquetaCliente = $esFactura ? 'Cliente:' : 'Pasajero:';
    $etiquetaDoc = ($esFactura || strlen($docCliente) === 11)
        ? 'RUC:'
        : (strlen($docCliente) === 8 ? 'DNI:' : 'Doc.:');

    $mostrarPasajeroAdicional = $ticket->nombre_facturacion
        && $ticket->nombre_pasajero
        && mb_strtoupper(trim($ticket->nombre_facturacion)) !== mb_strtoupper(trim($ticket->nombre_pasajero));

    $precio = round((float) $ticket->precio, 2);
    $esExonerado = (string) config('greenter.afectacion_igv', '20') === '20';
    $opBase = $esExonerado ? $precio : round($precio / 1.18, 2);
    $igvMonto = $esExonerado ? 0.00 : round($precio - $opBase, 2);

    $empresaNombre = config('transporte.empresa.nombre', 'TRANSPORTES SHINHUA');
    $empresaRazon = config('transporte.empresa.razon_social', config('greenter.razon_social', 'ASOCIACION DE TRANSPORTISTAS SHINHUA DE PUÑOS'));
    $empresaRuc = config('transporte.empresa.ruc', config('greenter.ruc', '20603371292'));
    $empresaDireccion = config('transporte.empresa.direccion', 'Jr. Huánuco S/N, Puños - Huamalíes');
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $tituloComprobante }} - {{ $numeroComprobante ?: $ticket->uuid_local }}</title>
    <!-- JsBarcode and QRCode -->
    <script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.5/dist/JsBarcode.all.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <style>
        body {
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
            margin: 0;
            padding: 0;
            color: #111827;
            background-color: #f0f0f0;
            line-height: 1.35;
        }

        .container {
            background-color: #fff;
            margin: 20px auto;
            box-shadow: 0 2px 12px rgba(0,0,0,0.12);
            overflow: hidden;
        }

        .top-bar {
            height: 5px;
            background-color: #1B3A5C;
            border-bottom: 2px solid #D97724;
        }

        .inner {
            padding: 12px;
        }

        .format-80mm {
            width: 78mm;
            margin: 12px auto;
            font-size: 11px;
        }

        .format-a4 {
            width: 190mm;
            min-height: 277mm;
            font-size: 14px;
        }

        .format-a4 .inner {
            padding: 24px 30px;
        }

        .header {
            text-align: center;
            margin-bottom: 10px;
        }

        .header .logo {
            width: 100px;
            height: auto;
            margin-bottom: 6px;
        }

        .format-a4 .header .logo {
            width: 160px;
        }

        .header h2 {
            margin: 0;
            font-size: 1.35em;
            color: #1B3A5C;
            letter-spacing: 0.4px;
        }

        .header .legal-name {
            margin: 2px 0 0;
            font-size: 0.72em;
            color: #4B5563;
            text-transform: uppercase;
        }

        .header .meta {
            margin: 2px 0 0;
            font-size: 0.85em;
            color: #1F2937;
        }

        .doc-box {
            border: 1.5px solid #1B3A5C;
            background-color: #F4F7FA;
            border-radius: 5px;
            text-align: center;
            padding: 7px 8px;
            margin: 10px 0;
        }

        .doc-type {
            margin: 0;
            font-size: 1.05em;
            font-weight: bold;
            color: #1B3A5C;
        }

        .doc-number {
            margin: 3px 0 0;
            font-size: 1.2em;
            font-weight: bold;
            color: #0F172A;
            letter-spacing: 0.5px;
        }

        .badge-anulado {
            display: inline-block;
            margin-top: 4px;
            padding: 2px 8px;
            background-color: #FEE2E2;
            color: #B91C1C;
            border: 1px solid #FCA5A5;
            border-radius: 3px;
            font-size: 0.8em;
            font-weight: bold;
        }

        .details table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.92em;
        }

        .details table th, .details table td {
            text-align: left;
            padding: 3px 0;
            vertical-align: top;
        }

        .details table th {
            width: 36%;
            font-weight: bold;
            color: #475569;
        }

        table.items-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
            font-size: 0.92em;
        }

        table.items-table thead th {
            background-color: #1B3A5C;
            color: #fff;
            padding: 5px 6px;
            font-size: 0.82em;
            text-transform: uppercase;
            text-align: left;
        }

        table.items-table thead th.right,
        table.items-table tbody td.right {
            text-align: right;
            white-space: nowrap;
        }

        table.items-table tbody td {
            padding: 6px;
            border-bottom: 1px solid #CBD5E1;
            vertical-align: top;
        }

        .badge-ida-vuelta {
            display: inline-block;
            margin-top: 3px;
            padding: 1px 5px;
            background-color: #FEF3C7;
            color: #92400E;
            border: 1px solid #F59E0B;
            border-radius: 3px;
            font-size: 0.78em;
            font-weight: bold;
        }

        table.totals-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 6px;
            font-size: 0.92em;
        }

        table.totals-table td {
            padding: 3px 6px;
            text-align: right;
        }

        table.totals-table td.label {
            color: #475569;
            width: 65%;
        }

        table.totals-table tr.grand-total td {
            background-color: #EBF1F6;
            border-top: 1.5px solid #1B3A5C;
            border-bottom: 1.5px solid #1B3A5C;
            font-weight: bold;
            color: #1B3A5C;
            font-size: 1.1em;
            padding: 5px 6px;
        }

        .codes {
            text-align: center;
            margin-top: 14px;
            border-top: 1px dashed #94A3B8;
            padding-top: 12px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 8px;
        }

        .barcode-container {
            width: 100%;
            overflow: hidden;
            display: flex;
            justify-content: center;
        }

        .barcode-container svg {
            max-width: 100%;
            height: auto;
        }

        .qr-container {
            display: flex;
            justify-content: center;
        }

        .footer {
            text-align: center;
            margin-top: 10px;
            font-size: 0.8em;
            color: #475569;
        }

        .footer .thanks {
            font-weight: bold;
            color: #1B3A5C;
            margin-top: 4px;
        }

        @media print {
            body {
                background-color: transparent;
            }
            .container {
                margin: 0;
                box-shadow: none;
            }
            @page {
                margin: 0;
            }
        }
    </style>
</head>
<body>

    <div class="container format-{{ $format }}">
        <div class="top-bar"></div>
        <div class="inner">
            <div class="header">
                @if(file_exists(public_path('images/logo-shinhua.jpg')))
                    <img class="logo" src="{{ asset('images/logo-shinhua.jpg') }}" alt="Logo Shinhua">
                @endif
                <h2>{{ $empresaNombre }}</h2>
                <p class="legal-name">{{ $empresaRazon }}</p>
                <p class="meta"><strong>RUC: {{ $empresaRuc }}</strong></p>
                <p class="meta">{{ $empresaDireccion }}</p>
            </div>

            <div class="doc-box">
                <p class="doc-type">{{ $tituloComprobante }}</p>
                @if($numeroComprobante)
                    <p class="doc-number">{{ $numeroComprobante }}</p>
                @else
                    <p class="meta">COMPROBANTE INTERNO</p>
                @endif
                @if($ticket->estado === 'anulado')
                    <div class="badge-anulado">ANULADO</div>
                @endif
            </div>

            <div class="details">
                <table>
                    <tr>
                        <th>Fecha emisión:</th>
                        <td>{{ date('d/m/Y H:i', strtotime($ticket->emitido_en)) }}</td>
                    </tr>
                    <tr>
                        <th>{{ $etiquetaCliente }}</th>
                        <td><strong>{{ $nombreCliente }}</strong></td>
                    </tr>
                    @if($docCliente !== '')
                    <tr>
                        <th>{{ $etiquetaDoc }}</th>
                        <td>{{ $docCliente }}</td>
                    </tr>
                    @endif
                    @if($mostrarPasajeroAdicional)
                    <tr>
                        <th>Pasajero:</th>
                        <td>{{ $ticket->nombre_pasajero }} {{ $ticket->dni_pasajero ? '(' . $ticket->dni_pasajero . ')' : '' }}</td>
                    </tr>
                    @endif
                    @if($ticket->numero_asiento)
                    <tr>
                        <th>Asiento:</th>
                        <td>N° {{ $ticket->numero_asiento }} ({{ ucfirst($ticket->clase) }})</td>
                    </tr>
                    @endif
                    <tr>
                        <th>Método de pago:</th>
                        <td style="text-transform: uppercase;">{{ $ticket->metodo_pago }}</td>
                    </tr>
                    @if($ticket->placa_vehiculo)
                    <tr>
                        <th>Placa bus:</th>
                        <td>{{ $ticket->placa_vehiculo }}</td>
                    </tr>
                    @endif
                </table>
            </div>

            <table class="items-table">
                <thead>
                    <tr>
                        <th>Descripción</th>
                        <th class="right">Importe</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>
                            @if($ticket->concepto)
                                <strong>{{ $ticket->concepto }}</strong>
                            @else
                                <small style="color:#475569;">SERVICIO DE TRANSPORTE</small><br>
                                <strong>{{ $ticket->origen_tramo }} - {{ $ticket->destino_tramo }}</strong>
                                @if($ticket->ida_vuelta)
                                    <br><span class="badge-ida-vuelta">IDA Y VUELTA</span>
                                @endif
                            @endif
                        </td>
                        <td class="right"><strong>S/ {{ number_format($precio, 2) }}</strong></td>
                    </tr>
                </tbody>
            </table>

            <table class="totals-table">
                @if($esCpe)
                    <tr>
                        <td class="label">{{ $esExonerado ? 'OP. EXONERADA:' : 'OP. GRAVADA:' }}</td>
                        <td>S/ {{ number_format($opBase, 2) }}</td>
                    </tr>
                    <tr>
                        <td class="label">{{ $esExonerado ? 'IGV (0%):' : 'IGV (18%):' }}</td>
                        <td>S/ {{ number_format($igvMonto, 2) }}</td>
                    </tr>
                @endif
                <tr class="grand-total">
                    <td class="label">TOTAL PAGADO:</td>
                    <td>S/ {{ number_format($precio, 2) }}</td>
                </tr>
            </table>

            <div class="codes">
                <div class="barcode-container">
                    <svg id="barcode"></svg>
                </div>
                <div class="qr-container" id="qrcode"></div>
                @if($ticket->hash_cpe)
                    <div style="font-size:0.75em;color:#64748B;word-break:break-all;">Resumen: {{ $ticket->hash_cpe }}</div>
                @endif
            </div>

            <div class="footer">
                @if($esCpe)
                    <div>Representación impresa de la {{ $esFactura ? 'Factura Electrónica' : 'Boleta de Venta Electrónica' }}.</div>
                    @if($esExonerado)
                        <div>Servicio de transporte público exonerado del IGV.</div>
                    @endif
                @endif
                <div class="thanks">Conserve este comprobante durante el viaje.</div>
            </div>
        </div>
    </div>

    <script>
        const qrCodeData = '{{ $ticket->uuid_local }}';

        JsBarcode("#barcode", qrCodeData, {
            format: "CODE128",
            width: {{ $format === 'a4' ? 1.5 : 1 }},
            height: {{ $format === 'a4' ? 60 : 35 }},
            displayValue: true,
            fontSize: {{ $format === 'a4' ? 14 : 10 }},
            margin: 0
        });

        new QRCode(document.getElementById("qrcode"), {
            text: qrCodeData,
            width: {{ $format === 'a4' ? 150 : 100 }},
            height: {{ $format === 'a4' ? 150 : 100 }},
            colorDark : "#000000",
            colorLight : "#ffffff",
            correctLevel : QRCode.CorrectLevel.L
        });

        setTimeout(() => {
            window.print();
        }, 800);
    </script>
</body>
</html>
