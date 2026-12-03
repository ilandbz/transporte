<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->string('motivo_anulacion', 255)->nullable()->after('estado');
            $table->foreignId('anulado_por')->nullable()->after('motivo_anulacion')->constrained('users')->nullOnDelete();
            $table->timestamp('anulado_en')->nullable()->after('anulado_por');
            $table->string('estado_sunat', 30)->nullable()->after('cdr_descripcion');
            $table->string('documento_baja', 50)->nullable()->after('estado_sunat');
            $table->string('nota_credito_numero', 30)->nullable()->after('documento_baja');
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->string('motivo_anulacion', 255)->nullable()->after('estado');
            $table->foreignId('anulado_por')->nullable()->after('motivo_anulacion')->constrained('users')->nullOnDelete();
            $table->timestamp('anulado_en')->nullable()->after('anulado_por');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropForeign(['anulado_por']);
            $table->dropColumn([
                'motivo_anulacion',
                'anulado_por',
                'anulado_en',
                'estado_sunat',
                'documento_baja',
                'nota_credito_numero',
            ]);
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->dropForeign(['anulado_por']);
            $table->dropColumn([
                'motivo_anulacion',
                'anulado_por',
                'anulado_en',
            ]);
        });
    }
};
