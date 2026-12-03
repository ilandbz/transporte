<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AdminDashboardRequest;
use App\Services\AdminDashboardService;
use Illuminate\Http\JsonResponse;

class AdminDashboardController extends Controller
{
    public function __construct(
        private AdminDashboardService $dashboardService,
    ) {}

    // GET /api/v1/admin/dashboard?fecha=YYYY-MM-DD
    public function dashboard(AdminDashboardRequest $request): JsonResponse
    {
        $fecha = $request->validated('fecha');
        $data = $this->dashboardService->obtenerDashboard($fecha);

        return response()->json($data, 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }

    // GET /api/v1/admin/jornadas/activas
    public function jornadasActivas(): JsonResponse
    {
        $data = $this->dashboardService->obtenerJornadasActivas();

        return response()->json($data, 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }

    // GET /api/v1/admin/conductores/resumen
    public function resumenConductores(AdminDashboardRequest $request): JsonResponse
    {
        $fecha = $request->validated('fecha');
        $data = $this->dashboardService->obtenerResumenConductores($fecha);

        return response()->json($data, 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }
}
