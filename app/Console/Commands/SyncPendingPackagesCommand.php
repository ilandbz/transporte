<?php

namespace App\Console\Commands;

use App\Models\Package;
use App\Services\SunatGreenterService;
use Illuminate\Console\Command;

class SyncPendingPackagesCommand extends Command
{
    protected $signature = 'sunat:sync-packages {--id= : ID específico de la encomienda}';

    protected $description = 'Emite a SUNAT las encomiendas (BOLETA/FACTURA) pendientes de sincronización';

    public function handle(SunatGreenterService $greenter): int
    {
        $query = Package::with(['lugarOrigen', 'lugarDestino'])
            ->whereIn('tipo_documento', ['BOLETA', 'FACTURA'])
            ->where('sincronizado', false)
            ->where('estado', '!=', 'anulado');

        if ($id = $this->option('id')) {
            $query->where('id', (int) $id);
        }

        $packages = $query->orderBy('id')->get();

        if ($packages->isEmpty()) {
            $this->info('No hay encomiendas pendientes de sincronización.');
            return self::SUCCESS;
        }

        $this->info("Procesando {$packages->count()} encomienda(s)...");

        foreach ($packages as $package) {
            $res = $greenter->emitirComprobante($package);

            if (!empty($res['status'])) {
                $package->update([
                    'serie_cpe'       => $res['serie'] ?? null,
                    'correlativo_cpe' => $res['correlativo'] ?? null,
                    'hash_cpe'        => $res['hash'] ?? null,
                    'cdr_status'      => $res['cdr'] ?? null,
                    'cdr_descripcion' => $res['descripcion'] ?? null,
                    'sincronizado'    => true,
                    'sincronizado_en' => now(),
                ]);

                $this->info("✔ Package #{$package->id} ({$package->tipo_documento}): {$res['serie']}-{$res['correlativo']} — {$res['descripcion']}");
            } else {
                if (!empty($res['serie']) && ($res['correlativo'] ?? null) !== null && ($res['cdr'] ?? null) !== null) {
                    $package->update([
                        'serie_cpe'       => $res['serie'],
                        'correlativo_cpe' => $res['correlativo'],
                        'hash_cpe'        => $res['hash'] ?? null,
                        'cdr_status'      => $res['cdr'],
                        'cdr_descripcion' => $res['descripcion'] ?? $res['error'] ?? null,
                    ]);
                }

                $this->error("✘ Package #{$package->id} ({$package->tipo_documento}): " . ($res['error'] ?? 'Error desconocido'));
            }
        }

        return self::SUCCESS;
    }
}
