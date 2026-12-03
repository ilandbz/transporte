<?php

namespace App\Services;

use App\Models\Package;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;

class PackageService
{
    /**
     * Anula una encomienda validando permisos por rol y estado actual.
     *
     * @throws AuthorizationException
     * @throws DomainException
     */
    public function anular(Package $package, User $actor, ?string $motivo = null): Package
    {
        if ($actor->role !== 'admin' && (int) $package->user_id !== (int) $actor->id) {
            throw new AuthorizationException('No tienes permiso para anular esta encomienda.');
        }

        if ($package->estado === 'entregado') {
            throw new DomainException('No se puede anular una encomienda que ya fue entregada.');
        }

        if ($package->estado === 'anulado') {
            throw new DomainException('Esta encomienda ya se encuentra anulada.');
        }

        if ($package->estado !== 'en_transito') {
            throw new DomainException('Solo se pueden anular encomiendas en estado en_transito.');
        }

        $package->update([
            'estado'           => 'anulado',
            'estado_pago'      => 'anulado',
            'motivo_anulacion' => $motivo,
            'anulado_por'      => $actor->id,
            'anulado_en'       => now(),
        ]);

        return $package->fresh();
    }
}
