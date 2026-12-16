<?php

namespace App\Services;

use App\Models\Package;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;

class PackageService
{
    public function __construct(
        private SunatGreenterService $greenter,
    ) {}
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

        $motivoLimpio = $motivo !== null ? trim($motivo) : null;
        $esCpe = in_array($package->tipo_documento, ['BOLETA', 'FACTURA'], true);

        if ($esCpe && (!$motivoLimpio || mb_strlen($motivoLimpio) < 3)) {
            throw new DomainException('El motivo de anulación es obligatorio (mínimo 3 caracteres) para comprobantes electrónicos.');
        }

        $estadoSunat = null;
        if ($esCpe) {
            $aceptadoSunat = $package->cdr_status === '0'
                && !empty($package->serie_cpe)
                && $package->correlativo_cpe !== null;

            if ($aceptadoSunat) {
                $res = $this->greenter->anularComprobante($package, (string) $motivoLimpio);
                $estadoSunat = !empty($res['status']) ? ($res['estado_sunat'] ?? 'anulado_sunat') : 'pendiente_baja';
            } else {
                $estadoSunat = 'anulado_local';
            }
        }

        $package->update([
            'estado'           => 'anulado',
            'estado_pago'      => 'anulado',
            'motivo_anulacion' => $motivoLimpio,
            'anulado_por'      => $actor->id,
            'anulado_en'       => now(),
            'estado_sunat'     => $estadoSunat,
        ]);

        return $package->fresh();
    }
}
