<?php

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Lugar;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    private User $conductor;

    private User $counter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'name'      => 'Sucursal Huánuco',
            'address'   => 'Terminal Huánuco',
            'is_active' => true,
        ]);

        $this->admin = User::factory()->create([
            'name'      => 'Administrador Shinhua',
            'username'  => 'admin',
            'email'     => 'admin@shinhua.pe',
            'password'  => Hash::make('Admin2026*'),
            'role'      => 'admin',
            'branch_id' => $this->branch->id,
        ]);

        $this->conductor = User::factory()->create([
            'name'      => 'Pedro Conductor',
            'username'  => 'pedro.conductor',
            'email'     => 'pedro.conductor@shinhua.pe',
            'password'  => Hash::make('Conductor2026*'),
            'role'      => 'conductor',
            'branch_id' => $this->branch->id,
        ]);

        $this->counter = User::factory()->create([
            'name'      => 'Maria Counter',
            'username'  => 'maria.counter',
            'email'     => 'maria.counter@shinhua.pe',
            'password'  => Hash::make('Counter2026*'),
            'role'      => 'counter',
            'branch_id' => $this->branch->id,
        ]);
    }

    public function test_unauthenticated_users_receive_401_on_admin_users_endpoints(): void
    {
        $this->getJson('/api/v1/admin/users')->assertUnauthorized();
        $this->postJson('/api/v1/admin/users', [])->assertUnauthorized();
        $this->getJson("/api/v1/admin/users/{$this->conductor->id}")->assertUnauthorized();
        $this->putJson("/api/v1/admin/users/{$this->conductor->id}", [])->assertUnauthorized();
        $this->deleteJson("/api/v1/admin/users/{$this->conductor->id}")->assertUnauthorized();
    }

    public function test_conductor_and_counter_receive_403_on_all_admin_users_endpoints(): void
    {
        foreach ([$this->conductor, $this->counter] as $nonAdmin) {
            Sanctum::actingAs($nonAdmin);

            $this->getJson('/api/v1/admin/users')->assertForbidden();
            $this->postJson('/api/v1/admin/users', [
                'name'     => 'Nuevo',
                'username' => 'nuevo.user',
                'password' => 'Secret1234',
                'role'     => 'conductor',
            ])->assertForbidden();
            $this->getJson("/api/v1/admin/users/{$this->admin->id}")->assertForbidden();
            $this->putJson("/api/v1/admin/users/{$this->admin->id}", ['name' => 'Hack'])->assertForbidden();
            $this->patchJson("/api/v1/admin/users/{$this->admin->id}", ['name' => 'Hack'])->assertForbidden();
            $this->deleteJson("/api/v1/admin/users/{$this->admin->id}")->assertForbidden();
        }
    }

    public function test_admin_can_list_filter_create_show_update_and_delete_users(): void
    {
        Sanctum::actingAs($this->admin);

        // 1. Listar todos
        $this->getJson('/api/v1/admin/users')
            ->assertOk()
            ->assertJsonCount(3);

        // 2. Filtrar por role y search
        $this->getJson('/api/v1/admin/users?role=conductor')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.username', 'pedro.conductor');

        $this->getJson('/api/v1/admin/users?search=maria')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.username', 'maria.counter');

        // 3. Crear usuario solo con username (sin email) y mayúsculas normalizadas
        $createRes = $this->postJson('/api/v1/admin/users', [
            'name'      => 'Luis Chofer',
            'username'  => 'Luis.Chofer',
            'password'  => 'Conductor2026*',
            'role'      => 'conductor',
            'branch_id' => $this->branch->id,
        ]);

        $createRes->assertCreated()
            ->assertJsonPath('name', 'Luis Chofer')
            ->assertJsonPath('username', 'luis.chofer')
            ->assertJsonPath('email', null)
            ->assertJsonPath('role', 'conductor')
            ->assertJsonPath('branch.id', $this->branch->id);

        $createdId = $createRes->json('id');

        // Validar username duplicado y formato inválido
        $this->postJson('/api/v1/admin/users', [
            'name'     => 'Duplicado',
            'username' => 'luis.chofer',
            'password' => 'Conductor2026*',
            'role'     => 'conductor',
        ])->assertUnprocessable()->assertJsonValidationErrors(['username']);

        $this->postJson('/api/v1/admin/users', [
            'name'     => 'Espacios',
            'username' => 'con espacios',
            'password' => 'Conductor2026*',
            'role'     => 'conductor',
        ])->assertUnprocessable()->assertJsonValidationErrors(['username']);

        // 4. Ver detalle
        $this->getJson("/api/v1/admin/users/{$createdId}")
            ->assertOk()
            ->assertJsonPath('username', 'luis.chofer');

        // 5. Actualizar usuario (y revocar tokens al cambiar password)
        $createdUser = User::findOrFail($createdId);
        $createdUser->createToken('old-device');
        $this->assertSame(1, $createdUser->tokens()->count());

        $this->putJson("/api/v1/admin/users/{$createdId}", [
            'name'     => 'Luis Chofer Editado',
            'username' => 'luis.editado',
            'role'     => 'counter',
            'password' => 'NuevaClave2026*',
        ])->assertOk()
            ->assertJsonPath('name', 'Luis Chofer Editado')
            ->assertJsonPath('username', 'luis.editado')
            ->assertJsonPath('role', 'counter');

        $this->assertSame(0, $createdUser->fresh()->tokens()->count());
        $this->assertTrue(Hash::check('NuevaClave2026*', $createdUser->fresh()->password));

        // 6. Admin no puede degradarse ni eliminarse a sí mismo
        $this->patchJson("/api/v1/admin/users/{$this->admin->id}", [
            'role' => 'conductor',
        ])->assertUnprocessable();

        $this->deleteJson("/api/v1/admin/users/{$this->admin->id}")
            ->assertUnprocessable();

        // 7. Eliminar otro usuario
        $this->deleteJson("/api/v1/admin/users/{$createdId}")
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertDatabaseMissing('users', ['id' => $createdId]);
    }

    public function test_api_login_supports_username_and_retrocompatible_email(): void
    {
        // Login del admin usando solo username = 'admin'
        $loginAdmin = $this->postJson('/api/v1/auth/login', [
            'username' => 'admin',
            'password' => 'Admin2026*',
        ]);

        $loginAdmin->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'username', 'email', 'role', 'branch_id']])
            ->assertJsonPath('user.username', 'admin')
            ->assertJsonPath('user.role', 'admin');

        $token = $loginAdmin->json('token');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('username', 'admin')
            ->assertJsonPath('role', 'admin');

        // Login de usuario sin email usando solo username
        User::factory()->create([
            'name'     => 'Conductor Sin Email',
            'username' => 'chofer.libre',
            'email'    => null,
            'password' => Hash::make('Libre2026*'),
            'role'     => 'conductor',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'CHOFER.LIBRE',
            'password' => 'Libre2026*',
        ])->assertOk()
            ->assertJsonPath('user.username', 'chofer.libre')
            ->assertJsonPath('user.email', null);

        // Retrocompatibilidad: login enviando email
        $this->postJson('/api/v1/auth/login', [
            'email'    => 'pedro.conductor@shinhua.pe',
            'password' => 'Conductor2026*',
        ])->assertOk()
            ->assertJsonPath('user.username', 'pedro.conductor');

        // Credenciales inválidas
        $this->postJson('/api/v1/auth/login', [
            'username' => 'admin',
            'password' => 'incorrecta',
        ])->assertUnauthorized();
    }

    public function test_web_fortify_login_works_with_username_admin(): void
    {
        $response = $this->post(route('login.store'), [
            'email'    => 'admin',
            'password' => 'Admin2026*',
        ]);

        $this->assertAuthenticatedAs($this->admin);
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_conductor_is_subject_to_daily_sales_amount_limit_while_admin_is_not(): void
    {
        config([
            'transporte.conductor.max_tickets_diarios' => 10,
            'transporte.conductor.max_monto_diario'    => 100.00,
        ]);

        $origen = Lugar::create(['nombre' => 'HUANUCO', 'activo' => true]);
        $destino = Lugar::create(['nombre' => 'PUNOS', 'activo' => true]);

        // Conductor intenta vender 120.00 (supera tope de 100.00) -> 422
        Sanctum::actingAs($this->conductor);

        $this->postJson('/api/v1/tickets', [
            'uuid_local'       => (string) Str::uuid(),
            'lugar_origen_id'  => $origen->id,
            'lugar_destino_id' => $destino->id,
            'precio'           => 120.00,
            'metodo_pago'      => 'efectivo',
            'tipo_documento'   => 'TICKET_INTERNO',
            'emitido_en'       => now()->toIso8601String(),
        ])->assertUnprocessable();

        // Conductor vende 60.00 (dentro del tope) -> 201
        $this->postJson('/api/v1/tickets', [
            'uuid_local'       => (string) Str::uuid(),
            'lugar_origen_id'  => $origen->id,
            'lugar_destino_id' => $destino->id,
            'precio'           => 60.00,
            'metodo_pago'      => 'efectivo',
            'tipo_documento'   => 'TICKET_INTERNO',
            'emitido_en'       => now()->toIso8601String(),
        ])->assertCreated();

        // Admin vende 500.00 (sin límite de conductor) -> 201
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/tickets', [
            'uuid_local'       => (string) Str::uuid(),
            'lugar_origen_id'  => $origen->id,
            'lugar_destino_id' => $destino->id,
            'precio'           => 500.00,
            'metodo_pago'      => 'efectivo',
            'tipo_documento'   => 'TICKET_INTERNO',
            'emitido_en'       => now()->toIso8601String(),
        ])->assertCreated();
    }
}
