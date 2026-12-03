<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreUserRequest;
use App\Http\Requests\Api\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\UserManagementService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminUserController extends Controller
{
    public function __construct(
        private UserManagementService $userService,
    ) {}

    // GET /api/v1/admin/users?role=conductor&search=pedro
    public function index(Request $request): JsonResponse
    {
        $role = $request->filled('role') ? (string) $request->query('role') : null;
        $search = $request->filled('search') ? (string) $request->query('search') : null;

        $users = $this->userService->listar($role, $search);

        return response()->json(UserResource::collection($users));
    }

    // POST /api/v1/admin/users
    public function store(StoreUserRequest $request): JsonResponse
    {
        $user = $this->userService->crear($request->validated());

        return response()->json(new UserResource($user), 201);
    }

    // GET /api/v1/admin/users/{user}
    public function show(User $user): JsonResponse
    {
        return response()->json(new UserResource($user->load('branch:id,name')));
    }

    // PUT|PATCH /api/v1/admin/users/{user}
    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        try {
            /** @var User $actor */
            $actor = $request->user();
            $actualizado = $this->userService->actualizar($user, $request->validated(), $actor);

            return response()->json(new UserResource($actualizado));
        } catch (DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    // DELETE /api/v1/admin/users/{user}
    public function destroy(Request $request, User $user): JsonResponse
    {
        try {
            /** @var User $actor */
            $actor = $request->user();
            $this->userService->eliminar($user, $actor);

            return response()->json([
                'ok'      => true,
                'message' => 'Usuario eliminado correctamente.',
            ]);
        } catch (DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }
}
