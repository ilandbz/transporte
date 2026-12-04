<?php

namespace App\Console\Commands;

use App\Services\SunatGreenterService;
use Illuminate\Console\Command;

class SyncSunatCorrelativosCommand extends Command
{
    protected $signature = 'sunat:sync-correlativos
        {--factura= : Último correlativo ya consumido en SUNAT para Factura (F001)}
        {--boleta= : Último correlativo ya consumido en SUNAT para Boleta (B001)}
        {--nc-factura= : Último correlativo ya consumido en SUNAT para NC Factura (FC01)}
        {--nc-boleta= : Último correlativo ya consumido en SUNAT para NC Boleta (BC01)}
        {--gre= : Último correlativo ya consumido en SUNAT para GRE (T001)}
        {--force : Permite sobrescribir hacia abajo con los valores manuales indicados}';

    protected $description = 'Sincroniza la tabla cpe_series con tickets, CDRs en storage/app/cpe y .env para evitar colisiones de correlativos SUNAT';

    public function handle(SunatGreenterService $greenter): int
    {
        $pisosManuales = [];
        $mapa = [
            'factura'    => 'FACTURA',
            'boleta'     => 'BOLETA',
            'nc-factura' => 'NC_FACTURA',
            'nc-boleta'  => 'NC_BOLETA',
            'gre'        => 'GRE',
        ];

        foreach ($mapa as $opcion => $tipo) {
            $valor = $this->option($opcion);
            if ($valor !== null && $valor !== '') {
                if (!ctype_digit((string) $valor)) {
                    $this->error("La opción --{$opcion} debe ser un entero no negativo.");
                    return self::FAILURE;
                }
                $pisosManuales[$tipo] = (int) $valor;
            }
        }

        $resumen = $greenter->sincronizarSeries(
            pisosManuales: $pisosManuales,
            forzar: (bool) $this->option('force'),
        );

        $this->table(
            ['Tipo', 'Serie', 'Max BD', 'Max CDR', 'Piso .env', 'Último Guardado', 'Próximo a Emitir'],
            array_map(fn (array $row): array => [
                $row['tipo'],
                $row['serie'],
                $row['max_bd'],
                $row['max_cdr'],
                $row['piso_env'],
                $row['ultimo_correlativo'],
                $row['serie'] . '-' . str_pad((string) $row['proximo'], 8, '0', STR_PAD_LEFT),
            ], $resumen)
        );

        $this->info('Correlativos SUNAT sincronizados correctamente en cpe_series.');

        return self::SUCCESS;
    }
}
