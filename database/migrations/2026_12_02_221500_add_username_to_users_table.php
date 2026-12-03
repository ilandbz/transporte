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
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 60)->nullable()->unique()->after('name');
        });

        // Permitir email nulo para usuarios que ingresen únicamente con username
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('users', function (Blueprint $table) {
                $table->string('email')->nullable()->change();
            });
        } else {
            DB::statement('ALTER TABLE users MODIFY email VARCHAR(255) NULL');
        }

        // Poblar username para los usuarios existentes:
        // - El administrador principal usa 'admin'
        // - El resto deriva su username del prefijo del email asegurando unicidad
        $users = DB::table('users')->orderBy('id')->get(['id', 'email', 'role', 'username']);
        $usados = [];

        foreach ($users as $user) {
            if (! empty($user->username)) {
                $usados[] = strtolower((string) $user->username);
                continue;
            }

            if ($user->role === 'admin' && ! in_array('admin', $usados, true)) {
                $base = 'admin';
            } else {
                $prefijo = explode('@', (string) ($user->email ?? 'usuario'))[0];
                $base = strtolower((string) preg_replace('/[^a-zA-Z0-9._-]/', '', $prefijo));
                if ($base === '') {
                    $base = 'usuario' . $user->id;
                }
            }

            $candidato = $base;
            $contador = 2;
            while (in_array($candidato, $usados, true)) {
                $candidato = $base . $contador;
                $contador++;
            }

            $usados[] = $candidato;

            DB::table('users')
                ->where('id', $user->id)
                ->update(['username' => $candidato]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropColumn('username');
        });
    }
};
