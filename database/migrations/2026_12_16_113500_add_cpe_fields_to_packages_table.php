<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            if (!Schema::hasColumn('packages', 'documento_facturacion')) {
                $table->string('documento_facturacion', 20)->nullable()->after('tipo_documento');
            }
            if (!Schema::hasColumn('packages', 'nombre_facturacion')) {
                $table->string('nombre_facturacion', 200)->nullable()->after('documento_facturacion');
            }
            if (!Schema::hasColumn('packages', 'serie_cpe')) {
                $table->string('serie_cpe', 10)->nullable()->after('nombre_facturacion');
            }
            if (!Schema::hasColumn('packages', 'correlativo_cpe')) {
                $table->unsignedInteger('correlativo_cpe')->nullable()->after('serie_cpe');
            }
            if (!Schema::hasColumn('packages', 'hash_cpe')) {
                $table->string('hash_cpe', 100)->nullable()->after('correlativo_cpe');
            }
            if (!Schema::hasColumn('packages', 'cdr_status')) {
                $table->string('cdr_status', 20)->nullable()->after('hash_cpe');
            }
            if (!Schema::hasColumn('packages', 'cdr_descripcion')) {
                $table->text('cdr_descripcion')->nullable()->after('cdr_status');
            }
            if (!Schema::hasColumn('packages', 'estado_sunat')) {
                $table->string('estado_sunat', 30)->nullable()->after('cdr_descripcion');
            }
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $columns = [
                'documento_facturacion',
                'nombre_facturacion',
                'serie_cpe',
                'correlativo_cpe',
                'hash_cpe',
                'cdr_status',
                'cdr_descripcion',
                'estado_sunat',
            ];
            foreach ($columns as $column) {
                if (Schema::hasColumn('packages', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
