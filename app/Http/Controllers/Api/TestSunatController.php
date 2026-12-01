<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Services\SunatGreenterService;
use Illuminate\Http\JsonResponse;

class TestSunatController extends Controller
{
    public function __construct(private SunatGreenterService $sunat) {}

    // GET /api/v1/test/sunat/conexion
    public function conexion(): JsonResponse
    {
        if ((bool) config('greenter.produccion', false)) {
            return response()->json([
                'ok'      => false,
                'mensaje' => 'Endpoint de prueba deshabilitado en modo PRODUCCIÓN.',
            ], 403);
        }

        $resultado = $this->sunat->testConexion();
        return response()->json($resultado);
    }

    // POST /api/v1/test/sunat/boleta/{ticket}
    public function boleta(Ticket $ticket): JsonResponse
    {
        if ((bool) config('greenter.produccion', false)) {
            return response()->json([
                'status' => false,
                'error'  => 'Endpoint de prueba deshabilitado en modo PRODUCCIÓN.',
            ], 403);
        }

        $resultado = $this->sunat->emitirBoleta($ticket);
        return response()->json($resultado);
    }
}
