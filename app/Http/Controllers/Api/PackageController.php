<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AnularPackageRequest;
use App\Http\Requests\Api\ListadoDocumentosRequest;
use App\Http\Resources\PackageResource;
use App\Models\Lugar;
use App\Models\Package;
use App\Models\User;
use App\Services\AdminDashboardService;
use App\Services\ClienteService;
use App\Services\PackageService;
use App\Services\SunatGreenterService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use DomainException;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class PackageController extends Controller
{
    public function __construct(
        private ClienteService $clienteService,
        private AdminDashboardService $dashboardService,
        private PackageService $packageService,
        private SunatGreenterService $greenter,
    ) {}

    // GET /api/v1/packages?mine=1&fecha=YYYY-MM-DD&desde=...&hasta=...&estado=...&limit=50 — Historial de encomiendas
    public function index(ListadoDocumentosRequest $request): JsonResponse
    {
        $filtros = $request->validated();
        $query = Package::with(['lugarOrigen', 'lugarDestino'])->orderBy('created_at', 'desc');

        if ($request->boolean('mine')) {
            $query->where('user_id', auth()->id());
        }

        $this->dashboardService->aplicarFiltrosListado($query, $filtros);
        $limit = isset($filtros['limit']) ? (int) $filtros['limit'] : 200;

        return response()->json(PackageResource::collection($query->limit($limit)->get()));
    }

    // POST /api/v1/packages — Registrar encomienda (simplificado: sin viaje
    // obligatorio, origen/destino desde el catálogo de Lugares, clientes
    // reutilizables por DNI/RUC)
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'uuid_local'             => 'required|uuid',
            'lugar_origen_id'        => 'required|exists:lugars,id',
            'lugar_destino_id'       => 'required|exists:lugars,id|different:lugar_origen_id',
            'remitente_documento'    => 'nullable|string|max:15',
            'remitente_nombre'       => 'nullable|string|max:200',
            'remitente_telefono'     => 'nullable|string|max:15',
            'destinatario_documento' => 'nullable|string|max:15',
            'destinatario_nombre'    => 'nullable|string|max:200',
            'destinatario_telefono'  => 'nullable|string|max:15',
            'descripcion'            => 'required|string|max:500',
            'peso_kg'                => 'nullable|numeric|min:0.1',
            'cantidad_bultos'        => 'required|integer|min:1',
            'precio'                 => 'required|numeric|min:0',
            'estado_pago'            => 'required|in:pagado,por_cobrar',
            'vehicle_id'             => 'nullable|exists:vehicles,id',
            'tipo_documento'         => 'nullable|in:BOLETA,FACTURA,TICKET_INTERNO',
            'emitido_en'             => 'required|date',
        ]);

        $tipoDoc = $validated['tipo_documento'] ?? 'TICKET_INTERNO';
        $remitenteDoc = isset($validated['remitente_documento']) ? trim((string) $validated['remitente_documento']) : null;
        $remitenteNom = isset($validated['remitente_nombre']) ? trim((string) $validated['remitente_nombre']) : null;

        // Validar fecha de emisión (zona America/Lima: no futura ni > 3 días atrás)
        $ahoraLima = Carbon::now('America/Lima');
        $fechaEmision = Carbon::parse($validated['emitido_en'], 'America/Lima');
        if ($fechaEmision->greaterThan($ahoraLima->copy()->addMinutes(5))) {
            return response()->json(['error' => 'La fecha de emisión no puede ser futura.'], 422);
        }
        if ($fechaEmision->startOfDay()->lt($ahoraLima->copy()->startOfDay()->subDays(3))) {
            return response()->json(['error' => 'La fecha de emisión no puede ser mayor a 3 días calendario atrás (regla SUNAT).'], 422);
        }

        if ($tipoDoc === 'FACTURA') {
            if (!$remitenteDoc || !preg_match('/^\d{11}$/', $remitenteDoc)) {
                return response()->json(['error' => 'Para emitir FACTURA el documento del remitente debe ser un RUC válido de 11 dígitos.'], 422);
            }
            if (!$remitenteNom) {
                return response()->json(['error' => 'Para emitir FACTURA el nombre o razón social del remitente es obligatorio.'], 422);
            }
        } elseif ($tipoDoc === 'BOLETA' && $remitenteDoc && !preg_match('/^\d{8}$/', $remitenteDoc)) {
            return response()->json(['error' => 'Para emitir BOLETA el documento del remitente debe ser un DNI válido de 8 dígitos.'], 422);
        }

        $clienteRemitente = $this->clienteService->resolver(
            $remitenteDoc ?: null,
            $remitenteNom ?: null,
        );
        $clienteDestinatario = $this->clienteService->resolver(
            $validated['destinatario_documento'] ?? null,
            $validated['destinatario_nombre'] ?? null,
        );

        $origenLugar = Lugar::find($validated['lugar_origen_id']);
        $destinoLugar = Lugar::find($validated['lugar_destino_id']);

        $package = Package::create([
            'uuid_local'              => $validated['uuid_local'],
            'user_id'                 => auth()->id(),
            'branch_id'               => auth()->user()->branch_id,
            'cliente_remitente_id'    => $clienteRemitente?->id,
            'cliente_destinatario_id' => $clienteDestinatario?->id,
            'vehicle_id'              => $validated['vehicle_id'] ?? null,
            'lugar_origen_id'         => $origenLugar?->id,
            'lugar_destino_id'        => $destinoLugar?->id,
            'remitente_nombre'        => $clienteRemitente?->nombre ?? $validated['remitente_nombre'] ?? null,
            'remitente_dni'           => $clienteRemitente?->documento ?? $validated['remitente_documento'] ?? null,
            'remitente_telefono'      => $validated['remitente_telefono'] ?? null,
            'destinatario_nombre'     => $clienteDestinatario?->nombre ?? $validated['destinatario_nombre'] ?? null,
            'destinatario_dni'        => $clienteDestinatario?->documento ?? $validated['destinatario_documento'] ?? null,
            'destinatario_telefono'   => $validated['destinatario_telefono'] ?? null,
            'descripcion'             => $validated['descripcion'],
            'peso_kg'                 => $validated['peso_kg'] ?? null,
            'cantidad_bultos'         => $validated['cantidad_bultos'],
            'precio'                  => $validated['precio'],
            'estado_pago'             => $validated['estado_pago'],
            'estado'                  => 'en_transito',
            'qr_code'                 => hash('sha256', $validated['uuid_local']),
            'sincronizado'            => false,
            'emitido_en_contingencia' => false,
            'tipo_documento'          => $tipoDoc,
            'documento_facturacion'   => in_array($tipoDoc, ['BOLETA', 'FACTURA'], true) ? ($clienteRemitente?->documento ?? $remitenteDoc) : null,
            'nombre_facturacion'      => in_array($tipoDoc, ['BOLETA', 'FACTURA'], true) ? ($clienteRemitente?->nombre ?? $remitenteNom) : null,
            'emitido_en'              => $validated['emitido_en'],
        ]);

        if (in_array($package->tipo_documento, ['BOLETA', 'FACTURA'], true) && !$package->emitido_en_contingencia) {
            try {
                $res = $this->greenter->emitirComprobante($package);
                if (!empty($res['status'])) {
                    $package->update([
                        'serie_cpe'       => $res['serie'] ?? null,
                        'correlativo_cpe' => $res['correlativo'] ?? null,
                        'hash_cpe'        => $res['hash'] ?? null,
                        'cdr_status'      => $res['cdr'] ?? null,
                        'cdr_descripcion' => $res['descripcion'] ?? null,
                        'sincronizado'    => true,
                        'sincronizado_en' => now(),
                    ]);
                } elseif (!empty($res['serie']) && ($res['correlativo'] ?? null) !== null && ($res['cdr'] ?? null) !== null) {
                    $package->update([
                        'serie_cpe'       => $res['serie'],
                        'correlativo_cpe' => $res['correlativo'],
                        'hash_cpe'        => $res['hash'] ?? null,
                        'cdr_status'      => $res['cdr'],
                        'cdr_descripcion' => $res['descripcion'] ?? $res['error'] ?? null,
                    ]);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error("Api\\PackageController::store CPE error (Package #{$package->id}): " . $e->getMessage());
            }
        }

        return response()->json(new PackageResource($package->fresh()), 201);
    }

    // GET /api/v1/packages/{package}/qr
    public function qr(Package $package): JsonResponse
    {
        return response()->json([
            'qr_code'     => $package->qr_code,
            'package_id'  => $package->id,
            'descripcion' => $package->descripcion,
            'remitente'   => $package->remitente_nombre,
            'destinatario' => $package->destinatario_nombre,
        ]);
    }

    // GET /api/v1/packages/{package}/pdf — Guía/comprobante de encomienda descargable
    public function pdf(Package $package): Response
    {
        $package->loadMissing(['lugarOrigen', 'lugarDestino', 'vehicle']);

        $qrCode = new QrCode($package->qr_code ?: $package->uuid_local);
        $writer = new PngWriter();
        $qrBase64 = 'data:image/png;base64,' . base64_encode($writer->write($qrCode)->getString());

        $logoPath = public_path('images/logo-shinhua.jpg');
        $logoBase64 = is_file($logoPath)
            ? 'data:image/jpeg;base64,' . base64_encode(file_get_contents($logoPath))
            : null;

        $empresa = [
            'nombre'       => config('transporte.empresa.nombre', 'TRANSPORTES SHINHUA'),
            'razon_social' => config('transporte.empresa.razon_social', config('greenter.razon_social', 'ASOCIACION DE TRANSPORTISTAS SHINHUA DE PUÑOS')),
            'ruc'          => config('transporte.empresa.ruc', config('greenter.ruc', '20603371292')),
            'direccion'    => config('transporte.empresa.direccion', 'Jr. Huánuco S/N, Puños - Huamalíes'),
        ];

        $baseHeight = 400;
        if ($package->peso_kg !== null) {
            $baseHeight += 14;
        }
        if ($package->descripcion && mb_strlen($package->descripcion) > 40) {
            $baseHeight += 24;
        }
        if ($package->remitente_telefono || $package->destinatario_telefono) {
            $baseHeight += 14;
        }

        $pdf = Pdf::loadView('pdf.package', [
            'package'    => $package,
            'qrBase64'   => $qrBase64,
            'logoBase64' => $logoBase64,
            'empresa'    => $empresa,
        ])->setPaper([0, 0, 226.77, $baseHeight], 'portrait'); // 80mm de ancho

        $codigo = 'ENC-' . str_pad((string) $package->id, 6, '0', STR_PAD_LEFT);
        $nombre = 'encomienda-' . $codigo . '.pdf';

        return $pdf->stream($nombre);
    }

    // PATCH /api/v1/packages/{package}/deliver
    public function deliver(Request $request, Package $package): JsonResponse
    {
        if ($package->user_id !== auth()->id() && auth()->user()->role !== 'admin') {
            return response()->json(['error' => 'No autorizado'], 403);
        }

        $package->update([
            'estado'       => 'entregado',
            'entregado_en' => now(),
        ]);

        return response()->json(new PackageResource($package));
    }

    // PATCH /api/v1/packages/{package}
    public function update(Request $request, Package $package): JsonResponse
    {
        if ($package->estado === 'entregado') {
            return response()->json(['error' => 'No se puede editar una encomienda entregada.'], 400);
        }

        $validated = $request->validate([
            'remitente_nombre'      => 'sometimes|required|string|max:200',
            'remitente_dni'         => 'nullable|string|max:15',
            'remitente_telefono'    => 'nullable|string|max:15',
            'destinatario_nombre'   => 'sometimes|required|string|max:200',
            'destinatario_dni'      => 'nullable|string|max:15',
            'destinatario_telefono' => 'nullable|string|max:15',
            'descripcion'           => 'sometimes|required|string|max:500',
            'peso_kg'               => 'nullable|numeric|min:0.1',
            'cantidad_bultos'       => 'sometimes|required|integer|min:1',
            'precio'                => 'sometimes|required|numeric|min:0',
            'estado_pago'           => 'sometimes|required|in:pagado,por_cobrar',
        ]);

        $package->update($validated);

        return response()->json(new PackageResource($package));
    }

    // PATCH /api/v1/packages/{package}/anular
    public function anular(AnularPackageRequest $request, Package $package): JsonResponse
    {
        try {
            /** @var User $actor */
            $actor = $request->user();
            $anulada = $this->packageService->anular(
                $package,
                $actor,
                $request->validated('motivo'),
            );

            return response()->json([
                'ok'      => true,
                'message' => 'Encomienda anulada correctamente.',
                'package' => new PackageResource($anulada),
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['error' => $e->getMessage()], 403);
        } catch (DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }
}
