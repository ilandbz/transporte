<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    /**
     * POST /api/v1/auth/login
     * Login para app móvil con username (o email por retrocompatibilidad) — devuelve token Sanctum Bearer
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'username' => ['required_without:email', 'nullable', 'string', 'max:120'],
            'email'    => ['required_without:username', 'nullable', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $identificador = strtolower(trim((string) ($request->input('username') ?: $request->input('email'))));

        $user = User::query()
            ->where('username', $identificador)
            ->orWhere('email', $identificador)
            ->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json([
                'message' => 'Credenciales incorrectas.',
            ], 401);
        }

        $token = $user->createToken('mobile-' . now()->timestamp)->plainTextToken;

        return response()->json([
            'token' => $token,
            'user'  => [
                'id'        => $user->id,
                'name'      => $user->name,
                'username'  => $user->username,
                'email'     => $user->email,
                'role'      => $user->role,
                'branch_id' => $user->branch_id,
            ],
        ]);
    }

    /**
     * POST /api/v1/auth/logout
     * Revoca el token actual
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    /**
     * GET /api/v1/auth/me
     * Datos del usuario autenticado
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'id'        => $user->id,
            'name'      => $user->name,
            'username'  => $user->username,
            'email'     => $user->email,
            'role'      => $user->role,
            'branch_id' => $user->branch_id,
        ]);
    }

    /**
     * POST /api/v1/auth/change-password
     * Cambio de contraseña para el usuario autenticado
     */
    public function changePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => 'required|string',
            'password'         => 'required|string|min:8|confirmed',
        ], [
            'current_password.required' => 'La contraseña actual es requerida.',
            'password.required'         => 'La nueva contraseña es requerida.',
            'password.min'              => 'La nueva contraseña debe tener al menos 8 caracteres.',
            'password.confirmed'        => 'La confirmación de la contraseña no coincide.',
        ]);

        $user = $request->user();

        if (!Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'message' => 'La contraseña actual es incorrecta.',
                'errors'  => [
                    'current_password' => ['La contraseña actual no coincide.']
                ]
            ], 422);
        }

        $user->update([
            'password' => Hash::make($request->password),
        ]);

        return response()->json([
            'message' => 'Contraseña actualizada correctamente.'
        ]);
    }
}