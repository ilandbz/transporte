<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * @return array<class-string, class-string>
     */
    protected function setUpTraits(): array
    {
        if (is_file(base_path('bootstrap/cache/config.php'))) {
            throw new RuntimeException(
                'BLOQUEADO POR SEGURIDAD: existe bootstrap/cache/config.php. Ejecuta "php artisan config:clear" antes de correr tests para no tocar la base de datos real.'
            );
        }

        $defaultConnection = (string) config('database.default');
        $databaseName = (string) config("database.connections.{$defaultConnection}.database");

        if ($defaultConnection !== 'sqlite' || $databaseName !== ':memory:') {
            throw new RuntimeException(
                "BLOQUEADO POR SEGURIDAD: los tests solo pueden ejecutarse con sqlite :memory: (actual: {$defaultConnection} / {$databaseName})."
            );
        }

        return parent::setUpTraits();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
