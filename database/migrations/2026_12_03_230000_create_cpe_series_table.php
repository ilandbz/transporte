<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cpe_series', function (Blueprint $table) {
            $table->id();
            $table->string('tipo_documento', 20);
            $table->string('serie', 10)->unique();
            $table->unsignedBigInteger('ultimo_correlativo')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cpe_series');
    }
};
