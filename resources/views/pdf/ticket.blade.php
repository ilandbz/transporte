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
    $esExonerado = $exonerado ?? ((string) config('greenter.afectacion_igv', '20') === '20');
    $opBase = $esExonerado ? $precio : round($precio / 1.18, 2);
    $igvMonto = $esExonerado ? 0.00 : round($precio - $opBase, 2);

    $empresaNombre = $empresa['nombre'] ?? config('transporte.empresa.nombre', 'TRANSPORTES SHINHUA');
    $empresaRazon = $empresa['razon_social'] ?? config('transporte.empresa.razon_social', config('greenter.razon_social', 'ASOCIACION DE TRANSPORTISTAS SHINHUA DE PUÑOS'));
    $empresaRuc = $empresa['ruc'] ?? config('transporte.empresa.ruc', config('greenter.ruc', '20603371292'));
    $empresaDireccion = $empresa['direccion'] ?? config('transporte.empresa.direccion', 'Jr. Huánuco S/N, Puños - Huamalíes');
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $tituloComprobante }} {{ $numeroComprobante ?: $ticket->uuid_local }}</title>
    <style>
        /* dompdf: usar layout con tablas y bloques (sin flex/grid) */
        @page {
            margin: 0;
        }
        html, body {
            margin: 0;
            padding: 0;
        }
        body {
            font-family: 'Helvetica', 'Arial', sans-serif;
            color: #111827;
            width: 80mm;
            font-size: 9px;
            line-height: 1.3;
        }
        .top-bar {
            height: 4px;
            background-color: #1B3A5C;
            border-bottom: 2px solid #D97724;
        }
        .container {
            padding: 8px 10px 10px 10px;
        }
        .header {
            text-align: center;
            margin-bottom: 7px;
        }
        .logo-wrap {
            margin-bottom: 4px;
        }
        .logo-wrap img {
            width: 88px;
            height: auto;
        }
        .company-name {
            margin: 0;
            font-size: 12.5px;
            font-weight: bold;
            color: #1B3A5C;
            letter-spacing: 0.4px;
        }
        .company-legal {
            margin: 2px 0 0;
            font-size: 6.8px;
            color: #4B5563;
            text-transform: uppercase;
        }
        .company-meta {
            margin: 2px 0 0;
            font-size: 8px;
            color: #1F2937;
        }
        .company-ruc {
            font-weight: bold;
            color: #111827;
        }
        .doc-box {
            border: 1.2px solid #1B3A5C;
            background-color: #F4F7FA;
            border-radius: 4px;
            text-align: center;
            padding: 5px 6px;
            margin: 6px 0 8px;
        }
        .doc-type {
            margin: 0;
            font-size: 9.5px;
            font-weight: bold;
            color: #1B3A5C;
            letter-spacing: 0.3px;
        }
        .doc-number {
            margin: 2px 0 0;
            font-size: 11px;
            font-weight: bold;
            color: #0F172A;
            letter-spacing: 0.5px;
        }
        .doc-sub {
            margin: 2px 0 0;
            font-size: 7.5px;
            color: #64748B;
        }
        .badge-anulado {
            display: inline-block;
            margin-top: 3px;
            padding: 1px 6px;
            background-color: #FEE2E2;
            color: #B91C1C;
            border: 1px solid #FCA5A5;
            border-radius: 3px;
            font-size: 7.5px;
            font-weight: bold;
        }
        .divider {
            border: 0;
            border-top: 1px dashed #94A3B8;
            margin: 6px 0;
        }
        table.info-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.5px;
        }
        table.info-table th,
        table.info-table td {
            text-align: left;
            padding: 2px 0;
            vertical-align: top;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        table.info-table th {
            width: 34%;
            color: #475569;
            font-weight: bold;
        }
        table.info-table td {
            width: 66%;
            color: #111827;
        }
        table.items-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 6px;
            font-size: 8.5px;
        }
        table.items-table thead th {
            background-color: #1B3A5C;
            color: #FFFFFF;
            padding: 4px 5px;
            font-size: 7.5px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        table.items-table thead th.right {
            text-align: right;
            width: 30%;
        }
        table.items-table thead th.left {
            text-align: left;
            width: 70%;
        }
        table.items-table tbody td {
            padding: 5px 5px;
            border-bottom: 1px solid #CBD5E1;
            vertical-align: top;
        }
        table.items-table tbody td.right {
            text-align: right;
            font-weight: bold;
            white-space: nowrap;
        }
        .route-title {
            font-weight: bold;
            color: #0F172A;
            font-size: 8.8px;
        }
        .service-sub {
            font-size: 7.5px;
            color: #475569;
        }
        .badge-ida-vuelta {
            display: inline-block;
            margin-top: 2px;
            padding: 1px 4px;
            background-color: #FEF3C7;
            color: #92400E;
            border: 0.6px solid #F59E0B;
            border-radius: 2px;
            font-size: 7px;
            font-weight: bold;
        }
        table.totals-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 4px;
            font-size: 8.5px;
        }
        table.totals-table td {
            padding: 2px 5px;
        }
        table.totals-table td.label {
            text-align: right;
            color: #475569;
            width: 66%;
        }
        table.totals-table td.amount {
            text-align: right;
            color: #111827;
            width: 34%;
            white-space: nowrap;
        }
        table.totals-table tr.grand-total td {
            background-color: #EBF1F6;
            border-top: 1.2px solid #1B3A5C;
            border-bottom: 1.2px solid #1B3A5C;
            padding: 4px 5px;
            font-weight: bold;
            color: #1B3A5C;
        }
        table.totals-table tr.grand-total td.label {
            font-size: 9px;
            color: #1B3A5C;
        }
        table.totals-table tr.grand-total td.amount {
            font-size: 11px;
            color: #1B3A5C;
        }
        .codes {
            text-align: center;
            margin-top: 8px;
            padding-top: 7px;
            border-top: 1px dashed #94A3B8;
        }
        .codes img {
            width: 84px;
            height: 84px;
        }
        .uuid-text {
            font-family: 'Courier New', Courier, monospace;
            font-size: 7px;
            color: #64748B;
            margin: 3px 0 0;
        }
        .hash-text {
            font-size: 6.5px;
            color: #64748B;
            margin: 2px 0 0;
            word-break: break-all;
        }
        .footer {
            text-align: center;
            margin-top: 6px;
        }
        .footer .legal {
            font-size: 6.8px;
            color: #475569;
            margin: 0 0 2px;
        }
        .footer .thanks {
            font-size: 7.5px;
            font-weight: bold;
            color: #1B3A5C;
            margin: 3px 0 0;
        }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <div class="container">
        <div class="header">
            @if(!empty($logoBase64))
                <div class="logo-wrap">
                    <img src="{{ $logoBase64 }}" alt="Logo Shinhua">
                </div>
            @endif
            <h2 class="company-name">{{ $empresaNombre }}</h2>
            <p class="company-legal">{{ $empresaRazon }}</p>
            <p class="company-meta"><span class="company-ruc">RUC: {{ $empresaRuc }}</span></p>
            <p class="company-meta">{{ $empresaDireccion }}</p>
        </div>

        <div class="doc-box">
            <p class="doc-type">{{ $tituloComprobante }}</p>
            @if($numeroComprobante)
                <p class="doc-number">{{ $numeroComprobante }}</p>
            @else
                <p class="doc-sub">COMPROBANTE INTERNO</p>
            @endif
            @if($ticket->estado === 'anulado')
                <div class="badge-anulado">ANULADO</div>
            @endif
        </div>

        <table class="info-table">
            <tr>
                <th>Fecha emisión:</th>
                <td>{{ \Illuminate\Support\Carbon::parse($ticket->emitido_en)->format('d/m/Y H:i') }}</td>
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
                    <td>
                        {{ $ticket->nombre_pasajero }}
                        @if($ticket->dni_pasajero)
                            ({{ $ticket->dni_pasajero }})
                        @endif
                    </td>
                </tr>
            @endif
            <tr>
                <th>Método pago:</th>
                <td style="text-transform: uppercase;">{{ $ticket->metodo_pago }}</td>
            </tr>
            @if($ticket->numero_asiento)
                <tr>
                    <th>Asiento:</th>
                    <td>N° {{ $ticket->numero_asiento }} ({{ ucfirst($ticket->clase) }})</td>
                </tr>
            @endif
            @if($ticket->placa_vehiculo)
                <tr>
                    <th>Placa bus:</th>
                    <td>{{ $ticket->placa_vehiculo }}</td>
                </tr>
            @endif
        </table>

        <table class="items-table">
            <thead>
                <tr>
                    <th class="left">Descripción</th>
                    <th class="right">Importe</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>
                        @if($ticket->concepto)
                            <div class="route-title">{{ $ticket->concepto }}</div>
                        @else
                            <div class="service-sub">SERVICIO DE TRANSPORTE</div>
                            <div class="route-title">{{ $ticket->origen_tramo }} - {{ $ticket->destino_tramo }}</div>
                            @if($ticket->ida_vuelta)
                                <span class="badge-ida-vuelta">IDA Y VUELTA</span>
                            @endif
                        @endif
                    </td>
                    <td class="right">S/ {{ number_format($precio, 2) }}</td>
                </tr>
            </tbody>
        </table>

        <table class="totals-table">
            @if($esCpe)
                <tr>
                    <td class="label">{{ $esExonerado ? 'OP. EXONERADA:' : 'OP. GRAVADA:' }}</td>
                    <td class="amount">S/ {{ number_format($opBase, 2) }}</td>
                </tr>
                <tr>
                    <td class="label">{{ $esExonerado ? 'IGV (0%):' : 'IGV (18%):' }}</td>
                    <td class="amount">S/ {{ number_format($igvMonto, 2) }}</td>
                </tr>
            @endif
            <tr class="grand-total">
                <td class="label">TOTAL PAGADO:</td>
                <td class="amount">S/ {{ number_format($precio, 2) }}</td>
            </tr>
        </table>

        <div class="codes">
            <img src="{{ $qrBase64 }}" alt="QR">
            <p class="uuid-text">{{ $ticket->uuid_local }}</p>
            @if($ticket->hash_cpe)
                <p class="hash-text">Resumen: {{ $ticket->hash_cpe }}</p>
            @endif
        </div>

        <div class="footer">
            @if($esCpe)
                <p class="legal">Representación impresa de la {{ $esFactura ? 'Factura Electrónica' : 'Boleta de Venta Electrónica' }}.</p>
                @if($esExonerado)
                    <p class="legal">Servicio de transporte público exonerado del IGV.</p>
                @endif
            @endif
            <p class="thanks">Conserve este comprobante durante el viaje.</p>
        </div>
    </div>
</body>
</html>
