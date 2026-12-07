<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Support\AdminPermissionCatalog;
use App\Support\XenditPaymentChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminXenditChannelConfigTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('bimbelku.primary_admin_email', 'primary@example.test');
        config()->set('xendit.enabled', true);
        config()->set('xendit.secret_key', 'xnd_development_test');
        config()->set('xendit.webhook_token', 'test-webhook-token');
        config()->set('xendit.base_url', 'https://api.xendit.test');
        config()->set('xendit.allowed_payment_channels', []);
        config()->set('xendit.enforce_allowed_payment_channels', false);
    }

    public function test_primary_admin_and_finance_payments_admin_can_read_update_and_reset_channels_with_audit_log(): void
    {
        $primary = $this->makeAdmin('primary@example.test', null, 'super_admin');
        $financePaymentsAdmin = $this->makeAdmin('payments@example.test', [AdminPermissionCatalog::FINANCE_PAYMENTS]);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);

        Sanctum::actingAs($primary);
        $initial = $this->getJson('/api/admin/finance/payment-channels')->assertOk();
        $initial->assertJsonPath('source', 'default');
        $initial->assertJsonPath('enforce_session_channels', false);
        $this->assertCount(7, $initial->json('categories'));
        $this->assertCount(
            32,
            collect($initial->json('categories'))->flatMap(fn (array $category) => $category['channels'])->all()
        );

        // Env fallback loses to explicit DB update once saved.
        config()->set('xendit.allowed_payment_channels', ['OVO']);

        Sanctum::actingAs($financePaymentsAdmin);
        $this->getJson('/api/admin/finance/payment-channels')->assertOk();

        $updated = $this->putJson('/api/admin/finance/payment-channels', [
            'channels' => ['QRIS', 'GOPAY', 'BCA_VIRTUAL_ACCOUNT', 'MANDIRI_DIRECT_DEBIT', 'NEXCASH'],
        ])->assertOk();

        $updated->assertJsonPath('source', 'database');
        $this->assertEqualsCanonicalizing(
            ['QRIS', 'GOPAY', 'BCA_VIRTUAL_ACCOUNT', 'DD_MANDIRI', 'NEXCASH'],
            $updated->json('active_channels')
        );
        $this->assertSame(
            'QRIS dan GoPay (khusus QRIS hanya mendukung auto-refund pembatalan penuh 100%; pengembalian sisa sesi di tengah paket otomatis masuk ke Saldo BimbelKu).',
            $updated->json('checkout_policy.auto_refund_summary')
        );
        $this->assertSame(
            'Virtual Account (1 bank) dan Mandiri Direct Debit (tidak mendukung auto-refund ke penyedia asal; dana dikembalikan 100% secara instan ke Saldo BimbelKu).',
            $updated->json('checkout_policy.wallet_refund_summary')
        );

        $this->assertDatabaseHas('settings', [
            'key' => XenditPaymentChannel::ACTIVE_CHANNELS_SETTING_KEY,
        ]);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'PUT:api/admin/finance/payment-channels',
            'actor_id' => $financePaymentsAdmin->id,
            'permission_code' => AdminPermissionCatalog::FINANCE_PAYMENTS,
            'response_status' => 200,
        ]);

        // Student checkout reflects DB setting immediately, while POST /sessions stays isolated.
        Sanctum::actingAs($student);
        $studentSettings = $this->getJson('/api/payment-settings')->assertOk();
        $studentSettings->assertJsonPath('refund_channel_policy.config_source', 'database');
        $this->assertStringNotContainsString('NexCash', (string) $studentSettings->json('refund_channel_policy.wallet_refund_summary'));

        $order = Order::create([
            'user_id' => $student->id,
            'order_id' => 'ORD-ADMIN-CHAN-ISO-1',
            'amount' => 100000,
            'status' => 'pending',
        ]);
        Http::fake([
            'https://api.xendit.test/sessions' => Http::response([
                'payment_session_id' => 'ps-admin-iso-1',
                'status' => 'ACTIVE',
                'payment_link_url' => 'https://checkout.xendit.test/ps-admin-iso-1',
            ]),
        ]);
        $this->postJson("/api/orders/{$order->id}/xendit-session", ['mode' => 'payment_link'], [
            'Idempotency-Key' => 'admin-chan-iso-1',
        ])->assertOk();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sessions')
            && ! array_key_exists('allowed_payment_channels', $request->data()));

        // Reset back to default removes DB override.
        config()->set('xendit.allowed_payment_channels', []);
        Sanctum::actingAs($primary);
        $reset = $this->putJson('/api/admin/finance/payment-channels', [
            'reset_to_default' => true,
        ])->assertOk();
        $reset->assertJsonPath('source', 'default');
        $this->assertNull(Setting::query()->where('key', XenditPaymentChannel::ACTIVE_CHANNELS_SETTING_KEY)->first());
        $this->assertGreaterThanOrEqual(2, AdminAuditLog::query()->where('action', 'PUT:api/admin/finance/payment-channels')->count());
    }

    public function test_non_finance_and_non_payments_admins_receive_403_forbidden(): void
    {
        $this->makeAdmin('primary@example.test', null, 'super_admin');
        $contentAdmin = $this->makeAdmin('content@example.test', [AdminPermissionCatalog::CONTENT_MANAGE]);
        $reportsOnlyAdmin = $this->makeAdmin('reports@example.test', [AdminPermissionCatalog::FINANCE_REPORTS]);

        foreach ([$contentAdmin, $reportsOnlyAdmin] as $admin) {
            Sanctum::actingAs($admin);
            $this->getJson('/api/admin/finance/payment-channels')
                ->assertStatus(403)
                ->assertJsonPath('required_permission', AdminPermissionCatalog::FINANCE_PAYMENTS);
            $this->putJson('/api/admin/finance/payment-channels', [
                'channels' => ['QRIS', 'GOPAY'],
            ])->assertStatus(403)
                ->assertJsonPath('required_permission', AdminPermissionCatalog::FINANCE_PAYMENTS);
        }
    }

    public function test_update_validation_rejects_empty_unknown_and_sandbox_only_channel_lists(): void
    {
        Sanctum::actingAs($this->makeAdmin('primary@example.test', null, 'super_admin'));

        $this->putJson('/api/admin/finance/payment-channels', [
            'channels' => [],
        ])->assertStatus(422);

        $this->putJson('/api/admin/finance/payment-channels', [
            'channels' => ['NOT_A_XENDIT_CHANNEL'],
        ])->assertStatus(422);

        $this->putJson('/api/admin/finance/payment-channels', [
            'channels' => ['NEXCASH'],
        ])->assertStatus(422);
    }

    private function makeAdmin(string $email, ?array $permissions, string $adminType = 'standard_admin'): User
    {
        return User::factory()->create([
            'name' => 'Admin Test',
            'email' => $email,
            'password' => Hash::make('password'),
            'role' => 'admin',
            'admin_type' => $adminType,
            'status' => 'active',
            'admin_permissions' => $permissions,
        ]);
    }
}
