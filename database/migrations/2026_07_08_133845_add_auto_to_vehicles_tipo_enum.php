<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('vehicles', function (Blueprint $table) {
                $table->string('tipo', 20)->change();
            });
        } else {
            DB::statement("ALTER TABLE vehicles MODIFY tipo ENUM('minivan', 'bus', 'coaster', 'auto')");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        // Reverting this might drop 'auto' records, usually we don't fully reverse enum additions unless strictly necessary,
        // but for safety we can revert to original if there are no autos.
        DB::statement("ALTER TABLE vehicles MODIFY tipo ENUM('minivan', 'bus', 'coaster')");
    }
};
