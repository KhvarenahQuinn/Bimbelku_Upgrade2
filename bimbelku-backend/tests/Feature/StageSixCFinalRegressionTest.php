<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StageSixCFinalRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('bimbelku.primary_admin_email', '');
    }

    public function test_single_admin_finance_has_no_authenticator_route(): void
    {
        Sanctum::actingAs($this->activeAdmin());

        $this->getJson('/api/admin/finance-security')->assertNotFound();
        $this->getJson('/api/admin/finance/payments')
            ->assertOk()
            ->assertJsonStructure(['summary', 'pending', 'history']);
        $this->getJson('/api/admin/finance/refunds')->assertOk();
        $this->getJson('/api/admin/finance')->assertOk();
    }

    public function test_single_admin_has_all_modules_even_with_legacy_permission_data(): void
    {
        $admin = $this->activeAdmin([
            'admin_type' => 'standard_admin',
            'admin_permissions' => [],
        ]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/dashboard-stats')->assertOk();
        $this->getJson('/api/admin/tutor-searches')->assertOk();
        $this->getJson('/api/admin/finance/payments')->assertOk();
        $this->getJson('/api/admin/finance/refunds')->assertOk();
        $this->getJson('/api/admin/finance')->assertOk();
        $this->getJson('/api/admin/audit-log')->assertOk();
    }

    public function test_admin_management_and_second_approval_routes_remain_disabled(): void
    {
        Sanctum::actingAs($this->activeAdmin());

        $this->getJson('/api/admin/access-control')->assertNotFound();
        $this->getJson('/api/admin/payout-approvals')->assertNotFound();
        $this->postJson('/api/admin/payout-approvals', [])->assertNotFound();
    }

    public function test_second_active_admin_can_login_but_primary_remains_account_owner(): void
    {
        $primary = $this->activeAdmin([
            'email' => 'admin-utama@example.com',
        ]);
        $secondary = $this->activeAdmin([
            'email' => 'admin-lama@example.com',
        ]);

        $this->postJson('/api/login', [
            'email' => $secondary->email,
            'password' => 'password',
            'login_portal' => 'admin',
        ])->assertOk();

        $this->postJson('/api/login', [
            'email' => $primary->email,
            'password' => 'password',
            'login_portal' => 'admin',
        ])->assertOk();
    }

    public function test_only_primary_admin_can_manage_other_admin_accounts(): void
    {
        $primary = $this->activeAdmin(['email' => 'primary@example.com']);
        $secondary = $this->activeAdmin(['email' => 'secondary@example.com']);

        Sanctum::actingAs($secondary);
        $this->getJson('/api/admin/accounts')->assertForbidden();
        $this->postJson('/api/admin/accounts', [
            'name' => 'Admin Baru',
            'email' => 'admin.baru@example.com',
            'password' => 'password-baru-aman',
            'super_admin_password' => 'password',
        ])->assertForbidden();

        Sanctum::actingAs($primary);
        $this->getJson('/api/admin/accounts')
            ->assertOk()
            ->assertJsonCount(2);
        $created = $this->postJson('/api/admin/accounts', [
            'name' => 'Admin Baru',
            'email' => 'admin.baru@example.com',
            'password' => 'password-baru-aman',
            'super_admin_password' => 'password',
        ])->assertCreated();

        $adminId = (int) $created->json('data.id');
        $this->putJson('/api/admin/accounts/'.$adminId, [
            'name' => 'Admin Diperbarui',
            'email' => 'admin.update@example.com',
            'password' => null,
            'super_admin_password' => 'password',
        ])->assertOk()->assertJsonPath('data.name', 'Admin Diperbarui');

        $this->patchJson('/api/admin/accounts/'.$adminId.'/status', [
            'status' => 'banned',
            'super_admin_password' => 'password',
        ])->assertOk();
        $this->assertDatabaseHas('users', [
            'email' => 'admin.update@example.com',
            'role' => 'admin',
            'status' => 'banned',
        ]);

        $this->deleteJson('/api/admin/accounts/'.$adminId, [
            'super_admin_password' => 'password',
        ])->assertOk();
        $this->assertSoftDeleted('users', ['id' => $adminId]);
    }

    public function test_admin_seeder_never_silently_disables_secondary_admins(): void
    {
        $seeder = (string) file_get_contents(database_path('seeders/AdminSeeder.php'));

        $this->assertStringContainsString("'admin_type' => 'super_admin'", $seeder);
        $this->assertStringNotContainsString("'admin_type' => 'legacy_disabled'", $seeder);
        $this->assertStringNotContainsString('$legacyAdmin->tokens()->delete()', $seeder);
    }

    public function test_admin_seeder_creates_primary_admin_without_overwriting_existing_password(): void
    {
        config()->set('bimbelku.primary_admin_email', 'seeded-primary@example.com');

        $previousServer = $_SERVER['SEED_ADMIN_PASSWORD'] ?? null;
        $previousEnv = $_ENV['SEED_ADMIN_PASSWORD'] ?? null;
        $previousGetenv = getenv('SEED_ADMIN_PASSWORD');

        $_SERVER['SEED_ADMIN_PASSWORD'] = 'initial-super-secret-123';
        $_ENV['SEED_ADMIN_PASSWORD'] = 'initial-super-secret-123';
        putenv('SEED_ADMIN_PASSWORD=initial-super-secret-123');

        try {
            $this->seed(\Database\Seeders\AdminSeeder::class);

            $admin = User::query()->where('email', 'seeded-primary@example.com')->firstOrFail();
            $this->assertSame('super_admin', $admin->admin_type);
            $this->assertTrue(\Illuminate\Support\Facades\Hash::check('initial-super-secret-123', $admin->password));

            // Simulate a rotated production password before re-running the seeder.
            $admin->forceFill(['password' => \Illuminate\Support\Facades\Hash::make('rotated-prod-secret-456')])->save();

            $_SERVER['SEED_ADMIN_PASSWORD'] = 'another-seed-secret-789';
            $_ENV['SEED_ADMIN_PASSWORD'] = 'another-seed-secret-789';
            putenv('SEED_ADMIN_PASSWORD=another-seed-secret-789');

            $this->seed(\Database\Seeders\AdminSeeder::class);

            $reseeded = User::query()->where('email', 'seeded-primary@example.com')->firstOrFail();
            $this->assertTrue(\Illuminate\Support\Facades\Hash::check('rotated-prod-secret-456', $reseeded->password));
            $this->assertFalse(\Illuminate\Support\Facades\Hash::check('another-seed-secret-789', $reseeded->password));
        } finally {
            if ($previousServer === null) {
                unset($_SERVER['SEED_ADMIN_PASSWORD']);
            } else {
                $_SERVER['SEED_ADMIN_PASSWORD'] = $previousServer;
            }
            if ($previousEnv === null) {
                unset($_ENV['SEED_ADMIN_PASSWORD']);
            } else {
                $_ENV['SEED_ADMIN_PASSWORD'] = $previousEnv;
            }
            putenv($previousGetenv === false ? 'SEED_ADMIN_PASSWORD' : "SEED_ADMIN_PASSWORD={$previousGetenv}");
        }
    }

    public function test_student_teacher_and_admin_routes_remain_isolated(): void
    {
        $student = User::factory()->create([
            'role' => 'student',
            'status' => 'active',
        ]);
        $teacher = User::factory()->create([
            'role' => 'teacher',
            'status' => 'active',
        ]);
        $admin = $this->activeAdmin();

        Sanctum::actingAs($student);
        $this->getJson('/api/admin/dashboard-stats')->assertForbidden();
        $this->getJson('/api/teacher/dashboard-v2')->assertForbidden();

        Sanctum::actingAs($teacher);
        $this->getJson('/api/student/dashboard-v2')->assertForbidden();
        $this->getJson('/api/admin/dashboard-stats')->assertForbidden();

        Sanctum::actingAs($admin);
        $this->getJson('/api/student/dashboard-v2')->assertForbidden();
        $this->getJson('/api/teacher/dashboard-v2')->assertForbidden();
    }

    private function activeAdmin(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'admin',
            'status' => 'active',
            'admin_type' => 'single_admin',
            'admin_permissions' => null,
        ], $overrides));
    }
}
