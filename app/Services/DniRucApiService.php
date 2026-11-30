<?php

namespace App\Services;

use App\Models\DniCache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DniRucApiService
{
    public function consultarDni(string $dni): ?array
    {
        // 1. Buscar en caché local
        $cache = DniCache::where('tipo', 'dni')->where('numero', $dni)->first();
        if ($cache) {
            $extra = is_array($cache->extra_json) ? $cache->extra_json : (json_decode($cache->extra_json, true) ?? []);
            return [
                'numero'    => $dni,
                'nombre'    => $extra['first_name'] ?? $cache->nombre,
                'apellidos' => trim(($extra['first_last_name'] ?? '') . ' ' . ($extra['second_last_name'] ?? '')),
                'nombre_completo' => $cache->nombre,
                'extra'     => $cache->extra_json,
            ];
        }

        try {
            $url   = config('services.decolecta.url', env('DNI_API_URL', 'https://api.decolecta.com'));
            $token = config('services.decolecta.token', env('DNI_API_TOKEN'));

            if (!$url || !$token) {
                Log::warning("DniRucApiService: URL o Token de Decolecta no configurados.");
                return null;
            }

            // Normalizar URL base
            $baseUrl = rtrim($url, '/');
            // Endpoint estándar Decolecta: /v1/reniec/dni?numero=XXXXXXXX
            $endpoint = str_contains($baseUrl, 'reniec') ? $baseUrl : "{$baseUrl}/v1/reniec/dni";

            $response = Http::timeout(6)
                ->acceptJson()
                ->withToken($token)
                ->get($endpoint, ['numero' => $dni]);

            if (!$response->successful()) {
                Log::warning("DniRucApiService: respuesta no exitosa [{$response->status()}] para DNI {$dni} — " . $response->body());
                return null;
            }

            $data = $response->json();

            $nombreCompleto = $data['full_name'] 
                ?? trim(($data['first_name'] ?? '') . ' ' . ($data['first_last_name'] ?? '') . ' ' . ($data['second_last_name'] ?? ''))
                ?: trim(($data['nombres'] ?? '') . ' ' . ($data['apellidoPaterno'] ?? '') . ' ' . ($data['apellidoMaterno'] ?? ''));

            DniCache::updateOrCreate(
                ['tipo' => 'dni', 'numero' => $dni],
                [
                    'nombre'        => $nombreCompleto,
                    'extra_json'    => $data,
                    'consultado_en' => now(),
                ]
            );

            return [
                'numero'          => $dni,
                'nombre'          => $data['first_name'] ?? $data['nombres'] ?? null,
                'apellidos'       => trim(($data['first_last_name'] ?? $data['apellidoPaterno'] ?? '') . ' ' . ($data['second_last_name'] ?? $data['apellidoMaterno'] ?? '')),
                'nombre_completo' => $nombreCompleto,
            ];
        } catch (\Exception $e) {
            Log::warning("DniRucApiService: fallo DNI {$dni} — " . $e->getMessage());
            return null;
        }
    }

    public function consultarRuc(string $ruc): ?array
    {
        // 1. Buscar en caché local
        $cache = DniCache::where('tipo', 'ruc')->where('numero', $ruc)->first();
        if ($cache) {
            $extra = is_array($cache->extra_json) ? $cache->extra_json : (json_decode($cache->extra_json, true) ?? []);
            return [
                'numero'       => $ruc,
                'razon_social' => $cache->nombre,
                'direccion'    => $extra['direccion'] ?? null,
                'estado'       => $extra['estado'] ?? null,
                'condicion'    => $extra['condicion'] ?? null,
                'extra'        => $cache->extra_json,
            ];
        }

        try {
            $url   = config('services.decolecta.url', env('DNI_API_URL', 'https://api.decolecta.com'));
            $token = config('services.decolecta.token', env('DNI_API_TOKEN'));

            if (!$url || !$token) {
                Log::warning("DniRucApiService: URL o Token de Decolecta no configurados.");
                return null;
            }

            // Normalizar URL base
            $baseUrl = rtrim($url, '/');
            // Endpoint estándar Decolecta: /v1/sunat/ruc?numero=XXXXXXXXXXX
            $endpoint = str_contains($baseUrl, 'sunat') ? $baseUrl : "{$baseUrl}/v1/sunat/ruc";

            $response = Http::timeout(6)
                ->acceptJson()
                ->withToken($token)
                ->get($endpoint, ['numero' => $ruc]);

            if (!$response->successful()) {
                Log::warning("DniRucApiService: respuesta no exitosa [{$response->status()}] para RUC {$ruc} — " . $response->body());
                return null;
            }

            $data = $response->json();
            $razonSocial = $data['razon_social'] ?? $data['razonSocial'] ?? $data['nombre'] ?? '';

            DniCache::updateOrCreate(
                ['tipo' => 'ruc', 'numero' => $ruc],
                [
                    'nombre'        => $razonSocial,
                    'extra_json'    => $data,
                    'consultado_en' => now(),
                ]
            );

            return [
                'numero'       => $ruc,
                'razon_social' => $razonSocial,
                'direccion'    => $data['direccion'] ?? null,
                'estado'       => $data['estado'] ?? null,
                'condicion'    => $data['condicion'] ?? null,
            ];
        } catch (\Exception $e) {
            Log::warning("DniRucApiService: fallo RUC {$ruc} — " . $e->getMessage());
            return null;
        }
    }
}

