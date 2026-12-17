@php
    $codigo = 'ENC-' . str_pad((string) $package->id, 6, '0', STR_PAD_LEFT);
    $tituloDoc = match ($package->tipo_documento) {
        'FACTURA' => 'FACTURA ELECTRÓNICA',
        'BOLETA'  => 'BOLETA DE VENTA ELECTRÓNICA',
        default   => 'GUÍA DE ENCOMIENDA',
    };
    $esCpe = in_array($package->tipo_documento, ['FACTURA', 'BOLETA'], true);
    $numeroDoc = $esCpe
        ? ($package->numero_completo ?: 'PENDIENTE DE SERIE')
        : $codigo;
    $precio = round((float) $package->precio, 2);
    $estadoPago = $package->estado_pago === 'pagado' ? 'PAGADO' : 'POR COBRAR';

    $empresaNombre = $empresa['nombre'] ?? config('transporte.empresa.nombre', 'TRANSPORTES SHINHUA');
    $empresaRazon = $empresa['razon_social'] ?? config('transporte.empresa.razon_social', config('greenter.razon_social', 'ASOCIACION DE TRANSPORTISTAS SHINHUA DE PUÑOS'));
    $empresaRuc = $empresa['ruc'] ?? config('transporte.empresa.ruc', config('greenter.ruc', '20603371292'));
    $empresaDireccion = $empresa['direccion'] ?? config('transporte.empresa.direccion', 'Jr. Huánuco S/N, Puños - Huamalíes');

    $origen = $package->lugarOrigen?->nombre ?? 'N/A';
    $destino = $package->lugarDestino?->nombre ?? 'N/A';
    $fechaEmision = $package->emitido_en
        ? $package->emitido_en->copy()->setTimezone('America/Lima')->format('d/m/Y H:i')
        : now('America/Lima')->format('d/m/Y H:i');
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $tituloDoc }} {{ $numeroDoc }}</title>
    <style>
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
            border: 1px solid #1B3A5C;
            border-radius: 4px;
            padding: 5px 6px;
            text-align: center;
            margin: 6px 0;
            background-color: #F8FAFC;
        }
        .doc-title {
            font-size: 9.5px;
            font-weight: bold;
            color: #1B3A5C;
            margin: 0;
        }
        .doc-number {
            font-size: 11px;
            font-weight: bold;
            color: #111827;
            margin: 2px 0 0;
        }
        .divider {
            border-top: 1px dashed #9CA3AF;
            margin: 6px 0;
        }
        table.info {
            width: 100%;
            border-collapse: collapse;
        }
        table.info td {
            padding: 1.5px 0;
            vertical-align: top;
            font-size: 8.5px;
        }
        table.info td.label {
            width: 34%;
            font-weight: bold;
            color: #374151;
        }
        table.info td.val {
            width: 66%;
            color: #111827;
            word-break: break-word;
        }
        .service-sub {
            font-size: 7.5px;
            color: #475569;
        }
        .route-title {
            font-weight: bold;
            color: #0F172A;
            font-size: 8.8px;
        }
        .totals-box {
            background-color: #F3F4F6;
            border-radius: 4px;
            padding: 5px 7px;
            margin: 6px 0;
        }
        .total-row {
            width: 100%;
            border-collapse: collapse;
        }
        .total-row td {
            font-size: 10px;
            font-weight: bold;
            color: #1B3A5C;
            padding: 1px 0;
        }
        .total-row td.amount {
            text-align: right;
            font-size: 11px;
        }
        .badge-pago {
            display: inline-block;
            padding: 1px 5px;
            border-radius: 3px;
            font-size: 8px;
            font-weight: bold;
            color: #FFFFFF;
            background-color: {{ $package->estado_pago === 'pagado' ? '#059669' : '#D97706' }};
        }
        .qr-wrap {
            text-align: center;
            margin-top: 6px;
        }
        .qr-wrap img {
            width: 82px;
            height: 82px;
        }
        .footer {
            text-align: center;
            margin-top: 6px;
            font-size: 7.5px;
            color: #6B7280;
        }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <div class="container">
        <div class="header">
            @if(!empty($logoBase64))
                <div class="logo-wrap">
                    <img src="{{ $logoBase64 }}" alt="Logo">
                </div>
            @endif
            <p class="company-name">{{ $empresaNombre }}</p>
            <p class="company-legal">{{ $empresaRazon }}</p>
            <p class="company-meta"><span class="company-ruc">RUC: {{ $empresaRuc }}</span></p>
            <p class="company-meta">{{ $empresaDireccion }}</p>
        </div>

        <div class="doc-box">
            <p class="doc-title">{{ $tituloDoc }}</p>
            <p class="doc-number">{{ $numeroDoc }}</p>
        </div>

        <table class="info">
            @if($esCpe)
            <tr>
                <td class="label">Guía Ref.:</td>
                <td class="val">{{ $codigo }}</td>
            </tr>
            @endif
            <tr>
                <td class="label">Fecha:</td>
                <td class="val">{{ $fechaEmision }}</td>
            </tr>
            <tr>
                <td class="label">Origen:</td>
                <td class="val">{{ $origen }}</td>
            </tr>
            <tr>
                <td class="label">Destino:</td>
                <td class="val">{{ $destino }}</td>
            </tr>
        </table>

        <div class="divider"></div>

        <table class="info">
            <tr>
                <td class="label">Remitente:</td>
                <td class="val">{{ $package->remitente_nombre ?: 'N/A' }}</td>
            </tr>
            @if($package->remitente_dni)
            <tr>
                <td class="label">Doc. Remit.:</td>
                <td class="val">{{ $package->remitente_dni }}</td>
            </tr>
            @endif
            @if($package->remitente_telefono)
            <tr>
                <td class="label">Tel. Remit.:</td>
                <td class="val">{{ $package->remitente_telefono }}</td>
            </tr>
            @endif
            <tr>
                <td class="label">Destinatario:</td>
                <td class="val">{{ $package->destinatario_nombre ?: 'N/A' }}</td>
            </tr>
            @if($package->destinatario_dni)
            <tr>
                <td class="label">Doc. Destin.:</td>
                <td class="val">{{ $package->destinatario_dni }}</td>
            </tr>
            @endif
            @if($package->destinatario_telefono)
            <tr>
                <td class="label">Tel. Destin.:</td>
                <td class="val">{{ $package->destinatario_telefono }}</td>
            </tr>
            @endif
        </table>

        <div class="divider"></div>

        <table class="info">
            <tr>
                <td class="label">Descripción:</td>
                <td class="val">
                    <div class="service-sub">SERVICIO DE TRANSPORTE</div>
                    <div class="route-title">{{ $origen }} - {{ $destino }}</div>
                    <div>{{ $package->descripcion }}</div>
                </td>
            </tr>
            <tr>
                <td class="label">Bultos:</td>
                <td class="val">{{ $package->cantidad_bultos }}</td>
            </tr>
            @if($package->peso_kg !== null)
            <tr>
                <td class="label">Peso:</td>
                <td class="val">{{ number_format((float) $package->peso_kg, 2) }} kg</td>
            </tr>
            @endif
            <tr>
                <td class="label">Estado Pago:</td>
                <td class="val"><span class="badge-pago">{{ $estadoPago }}</span></td>
            </tr>
        </table>

        <div class="totals-box">
            <table class="total-row">
                <tr>
                    <td>TOTAL</td>
                    <td class="amount">S/ {{ number_format($precio, 2) }}</td>
                </tr>
            </table>
        </div>

        @if(!empty($qrBase64))
            <div class="qr-wrap">
                <img src="{{ $qrBase64 }}" alt="QR">
            </div>
        @endif

        <div class="footer">
            Gracias por su preferencia.<br>
            Conserve esta guía para el recojo de su encomienda.
        </div>
    </div>
</body>
</html>
