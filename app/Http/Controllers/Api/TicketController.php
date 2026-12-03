<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ListadoDocumentosRequest;
use App\Http\Resources\TicketResource;
use App\Models\Ticket;
use App\Services\AdminDashboardService;
use App\Services\TicketService;
use App\Services\SunatGreenterService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Barryvdh\DomPDF\Facade\Pdf;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;

class TicketController extends Controller
{
    public function __construct(
        private TicketService $ticketService,
        private SunatGreenterService $greenter,
        private AdminDashboardService $dashboardService,
    ) {}

    // GET /api/v1/tickets?mine=1&fecha=YYYY-MM-DD&desde=...&hasta=...&estado=...&limit=50 — Historial de pasajes
    public function index(ListadoDocumentosRequest $request): JsonResponse
    {
        $filtros = $request->validated();
        $query = Ticket::with(['lugarOrigen', 'lugarDestino'])->orderBy('created_at', 'desc');

        if ($request->boolean('mine')) {
            $query->where('user_id', auth()->id());
        }

        $this->dashboardService->aplicarFiltrosListado($query, $filtros);
        $limit = isset($filtros['limit']) ? (int) $filtros['limit'] : 200;

        return response()->json(TicketResource::collection($query->limit($limit)->get()));
    }

    // GET /api/v1/tickets/resumen-conductor — Consultar cupo y límites diarios
    public function resumenConductor(): JsonResponse
    {
        $user = auth()->user();
        $resumen = $this->ticketService->obtenerResumenConductorHoy($user);

        return response()->json($resumen);
    }

    // POST /api/v1/tickets — Vender pasaje (simplificado: origen/destino
    // libres desde el catálogo de Lugares, sin viaje ni asiento obligatorios)
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'uuid_local'              => 'required|uuid',
            'lugar_origen_id'         => 'required|exists:lugars,id',
            'lugar_destino_id'        => 'required|exists:lugars,id|different:lugar_origen_id',
            'ida_vuelta'              => 'nullable|boolean',
            'concepto'                => 'nullable|string|max:250',
            'precio'                  => 'required|numeric|min:0',
            'vehicle_id'              => 'nullable|exists:vehicles,id',
            'placa_vehiculo'          => 'nullable|string|max:10',
            'dni_pasajero'            => 'nullable|string|max:15',
            'nombre_pasajero'         => 'nullable|string|max:200',
            'telefono_pasajero'       => 'nullable|string|max:15',
            'metodo_pago'             => 'required|in:efectivo,yape,plin,transferencia',
            'tipo_documento'          => 'required|in:BOLETA,FACTURA,TICKET_INTERNO',
            'estado_pago'             => 'nullable|in:pagado,pendiente',
            'emitido_en'              => 'required|date',
            'emitido_en_contingencia' => 'nullable|boolean',
            // Compatibilidad opcional con el flujo anterior (viaje):
            'trip_id'                 => 'nullable|exists:trips,id',
        ]);

        try {
            $ticket = $this->ticketService->create($validated);
            return response()->json(new TicketResource($ticket), 201);
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al crear ticket: ' . $e->getMessage()], 500);
        }
    }

    // GET /api/v1/tickets/{ticket}
    public function show(Ticket $ticket): JsonResponse
    {
        return response()->json(new TicketResource($ticket->load(['trip.route', 'trip.vehicle'])));
    }

    // GET /api/v1/tickets/{ticket}/pdf — Comprobante descargable para compartir (WhatsApp, etc.)
    public function pdf(Ticket $ticket): Response
    {
        $qrCode = new QrCode($ticket->uuid_local);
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

        $exonerado = (string) config('greenter.afectacion_igv', '20') === '20';

        // Calcular altura dinámica en base al contenido para que siempre quepa en 1 página compacta
        $esCpe = in_array($ticket->tipo_documento, ['FACTURA', 'BOLETA'], true);
        $baseHeight = $esCpe ? 430 : 365;
        if ($ticket->ida_vuelta) {
            $baseHeight += 16;
        }
        if ($ticket->numero_asiento) {
            $baseHeight += 14;
        }
        if ($ticket->placa_vehiculo) {
            $baseHeight += 14;
        }
        if ($ticket->nombre_facturacion && $ticket->nombre_pasajero && $ticket->nombre_facturacion !== $ticket->nombre_pasajero) {
            $baseHeight += 16;
        }
        if ($ticket->concepto && mb_strlen($ticket->concepto) > 40) {
            $baseHeight += 24;
        }
        if ($ticket->hash_cpe) {
            $baseHeight += 14;
        }

        $pdf = Pdf::loadView('pdf.ticket', [
            'ticket'     => $ticket,
            'qrBase64'   => $qrBase64,
            'logoBase64' => $logoBase64,
            'empresa'    => $empresa,
            'exonerado'  => $exonerado,
        ])->setPaper([0, 0, 226.77, $baseHeight], 'portrait'); // 80mm de ancho

        $prefijo = match ($ticket->tipo_documento) {
            'FACTURA' => 'factura',
            'BOLETA'  => 'boleta',
            default   => 'ticket',
        };
        $nombre = $prefijo . '-' . ($ticket->serie_cpe ? $ticket->numero_completo : $ticket->uuid_local) . '.pdf';

        return $pdf->stream($nombre);
    }

    // PATCH /api/v1/tickets/{ticket}/anular
    public function anular(Request $request, Ticket $ticket): JsonResponse
    {
        $validated = $request->validate([
            'motivo' => 'required|string|min:3|max:100',
        ]);

        if ($ticket->estado === 'anulado') {
            return response()->json(['error' => 'El ticket ya está anulado.'], 400);
        }

        if (!in_array($ticket->tipo_documento, ['BOLETA', 'FACTURA']) || !$ticket->sincronizado || !$ticket->serie_cpe) {
            // Anulación interna (no requiere Greenter baja)
            $ticket->update([
                'estado' => 'anulado',
                'estado_pago' => 'anulado'
            ]);
            $ticket->trip?->liberarAsiento($ticket->numero_asiento);
            return response()->json(new TicketResource($ticket));
        }

        // Anulación con SUNAT (Comunicación de baja)
        $res = $this->greenter->anularComprobante($ticket, $validated['motivo']);

        if ($res['status']) {
            $ticket->update([
                'estado' => 'anulado',
                'estado_pago' => 'anulado',
                'cdr_status' => $res['cdr'],
                'cdr_descripcion' => $res['descripcion'],
            ]);
            $ticket->trip?->liberarAsiento($ticket->numero_asiento);
            return response()->json(new TicketResource($ticket));
        }

        return response()->json([
            'error' => 'Error al comunicar baja a SUNAT: ' . ($res['error'] ?? $res['descripcion'] ?? 'Error desconocido')
        ], 500);
    }
}
