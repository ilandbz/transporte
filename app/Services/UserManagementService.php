<?php

namespace App\Services;

use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Hash;

class UserManagementService
{
    /**
     * Lista usuarios con su sucursal, filtrables por rol y texto de búsqueda.
     *
     * @return Collection<int, User>
     */
    public function listar(?string $role = null, ?string $search = null): Collection
    {
        $query = User::query()
            ->with('branch:id,name')
            ->orderBy('name')
            ->orderBy('id');

        if ($role !== null && $role !== '') {
            $query->where('role', $role);
        }

        if ($search !== null && trim($search) !== '') {
            $term = '%' . trim($search) . '%';
            $query->where(function ($q) use ($term): void {
                $q->where('name', 'like', $term)
                    ->orWhere('username', 'like', $term)
                    ->orWhere('email', 'like', $term);
            });
        }

        return $query->get();
    }

    /**
     * Crea un usuario nuevo con username normalizado en minúsculas.
     *
     * @param  array<string, mixed>  $data
     */
    public function crear(array $data): User
    {
        $user = User::create([
            'name'      => trim((string) $data['name']),
            'username'  => strtolower(trim((string) $data['username'])),
            'email'     => isset($data['email']) && trim((string) $data['email']) !== ''
                ? strtolower(trim((string) $data['email']))
                : null,
            'password'  => Hash::make((string) $data['password']),
            'role'      => (string) $data['role'],
            'branch_id' => $data['branch_id'] ?? null,
        ]);

        return $user->load('branch:id,name');
    }

    /**
     * Actualiza un usuario existente. Impide que el admin autenticado se quite su propio rol admin.
     *
     * @param  array<string, mixed>  $data
     */
    public function actualizar(User $user, array $data, User $actor): User
    {
        if (isset($data['role']) && $user->id === $actor->id && $data['role'] !== 'admin') {
            throw new DomainException('No puedes cambiar tu propio rol de administrador.');
        }

        $payload = [];

        if (array_key_exists('name', $data)) {
            $payload['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('username', $data)) {
            $payload['username'] = strtolower(trim((string) $data['username']));
        }
        if (array_key_exists('email', $data)) {
            $payload['email'] = $data['email'] !== null && trim((string) $data['email']) !== ''
                ? strtolower(trim((string) $data['email']))
                : null;
        }
        if (array_key_exists('role', $data)) {
            $payload['role'] = (string) $data['role'];
        }
        if (array_key_exists('branch_id', $data)) {
            $payload['branch_id'] = $data['branch_id'];
        }
        if (! empty($data['password'])) {
            $payload['password'] = Hash::make((string) $data['password']);
        }

        $user->update($payload);

        // Si se degradó de rol o cambió contraseña de otro usuario, revocar tokens móviles previos
        if ($user->id !== $actor->id && (! empty($data['password']) || array_key_exists('role', $data))) {
            $user->tokens()->delete();
        }

        return $user->fresh('branch:id,name') ?? $user;
    }

    /**
     * Elimina un usuario y revoca sus tokens Sanctum. Impide eliminarse a sí mismo.
     */
    public function eliminar(User $user, User $actor): void
    {
        if ($user->id === $actor->id) {
            throw new DomainException('No puedes eliminar tu propio usuario.');
        }

        $user->tokens()->delete();
        $user->delete();
    }
}
