<?php

use App\Http\Controllers\Api\AdminDashboardController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AuthController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\TripController;
use App\Http\Controllers\Api\TicketController;
use App\Http\Controllers\Api\PackageController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\SyncStatusController;
use App\Http\Controllers\Api\GpsController;
use App\Http\Controllers\Api\ConsultaController;
use App\Http\Controllers\Api\TestSunatController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\RouteManagementController;
use App\Http\Controllers\Api\UbigeoController;
use App\Http\Controllers\Api\LugarController;
use App\Http\Controllers\Api\JornadaController;

Route::prefix('v1')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login']);
});

Route::prefix('v1')->middleware('auth:sanctum')->group(function () {

    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/change-password', [AuthController::class, 'changePassword']);

    // Catálogo
    Route::get('routes', [CatalogController::class, 'routes']);
    Route::get('vehicles', [CatalogController::class, 'vehicles']);
    Route::get('branches', [CatalogController::class, 'branches']);
    Route::get('conductores', [CatalogController::class, 'conductores']);

    Route::get('ubigeo/departamentos', [UbigeoController::class, 'departamentos']);
    Route::get('ubigeo/departamentos/{departamento}/provincias', [UbigeoController::class, 'provincias']);
    Route::get('ubigeo/provincias/{provincia}/distritos', [UbigeoController::class, 'distritos']);

    // Lugares (catálogo simple para origen/destino de pasajes y encomiendas)
    Route::get('lugares', [LugarController::class, 'index']);

    // Jornadas (GPS simplificado, sin relación a venta de pasajes)
    Route::get('jornadas', [JornadaController::class, 'index']);
    Route::post('jornadas', [JornadaController::class, 'store']);
    Route::patch('jornadas/{jornada}/cerrar', [JornadaController::class, 'cerrar']);
    Route::post('jornadas/{jornada}/gps', [JornadaController::class, 'storeGps']);
    Route::get('jornadas/{jornada}/gps', [JornadaController::class, 'gps']);

    // Panel Administrador (solo rol admin)
    Route::prefix('admin')->middleware('admin')->group(function () {
        Route::get('dashboard', [AdminDashboardController::class, 'dashboard']);
        Route::get('jornadas/activas', [AdminDashboardController::class, 'jornadasActivas']);
        Route::get('conductores/resumen', [AdminDashboardController::class, 'resumenConductores']);

        // Gestión de usuarios (control total exclusivo admin)
        Route::get('users', [AdminUserController::class, 'index']);
        Route::post('users', [AdminUserController::class, 'store']);
        Route::get('users/{user}', [AdminUserController::class, 'show']);
        Route::put('users/{user}', [AdminUserController::class, 'update']);
        Route::patch('users/{user}', [AdminUserController::class, 'update']);
        Route::delete('users/{user}', [AdminUserController::class, 'destroy']);
    });

    Route::get('admin/routes', [RouteManagementController::class, 'index']);
    Route::post('admin/routes', [RouteManagementController::class, 'store']);
    Route::patch('admin/routes/{route}/toggle', [RouteManagementController::class, 'toggleActivo']);
    Route::post('admin/routes/{route}/tariffs', [RouteManagementController::class, 'storeTariff']);
    Route::put('admin/routes/tariffs/{tariff}', [RouteManagementController::class, 'updateTariff']);
    Route::delete('admin/routes/tariffs/{tariff}', [RouteManagementController::class, 'destroyTariff']);

    Route::get('admin/lugares', [LugarController::class, 'adminIndex']);
    Route::post('admin/lugares', [LugarController::class, 'store']);
    Route::patch('admin/lugares/{lugar}/toggle', [LugarController::class, 'toggle']);

    // Viajes (manifiestos)
    Route::get('trips', [TripController::class, 'index']);
    Route::post('trips', [TripController::class, 'store']);
    Route::get('trips/{trip}', [TripController::class, 'show']);
    Route::patch('trips/{trip}/close', [TripController::class, 'close']);
    Route::patch('trips/{trip}/start', [TripController::class, 'start']);
    Route::get('trips/{trip}/seats', [TripController::class, 'seats']);
    Route::get('trips/{trip}/tickets', [TripController::class, 'tickets']);
    Route::get('trips/{trip}/packages', [TripController::class, 'packages']);
    Route::get('trips/{trip}/gps', [TripController::class, 'gps']);
    Route::post('trips/{trip}/gps', [GpsController::class, 'store']);

    // Pasajes
    Route::get('tickets', [TicketController::class, 'index']);
    Route::get('tickets/resumen-conductor', [TicketController::class, 'resumenConductor']);
    Route::post('tickets', [TicketController::class, 'store']);
    Route::get('tickets/{ticket}', [TicketController::class, 'show']);
    Route::get('tickets/{ticket}/pdf', [TicketController::class, 'pdf']);
    Route::patch('tickets/{ticket}/anular', [TicketController::class, 'anular']);

    // Encomiendas
    Route::get('packages', [PackageController::class, 'index']);
    Route::post('packages', [PackageController::class, 'store']);
    Route::get('packages/{package}/qr', [PackageController::class, 'qr']);
    Route::get('packages/{package}/pdf', [PackageController::class, 'pdf']);
    Route::patch('packages/{package}/deliver', [PackageController::class, 'deliver']);
    Route::patch('packages/{package}', [PackageController::class, 'update']);
    Route::patch('packages/{package}/anular', [PackageController::class, 'anular']);

    // Sincronización offline
    Route::post('sync/batch', [SyncController::class, 'batch']);
    Route::get('sync/status', [SyncStatusController::class, 'status']);
    Route::get('sync/errors', [SyncStatusController::class, 'errors']);

    // Consulta identidad
    Route::get('consulta/dni/{dni}', [ConsultaController::class, 'dni']);
    Route::get('consulta/ruc/{ruc}', [ConsultaController::class, 'ruc']);

    // Rutas de prueba SUNAT — eliminar en producción
    Route::prefix('test')->group(function () {
        Route::get('sunat/conexion', [TestSunatController::class, 'conexion']);
        Route::post('sunat/boleta/{ticket}', [TestSunatController::class, 'boleta']);
    });
});
