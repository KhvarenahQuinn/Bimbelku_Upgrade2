<?php

namespace Tests\Feature;

use App\Models\CustomerWallet;
use App\Models\CustomerWalletTransaction;
use App\Models\FinancialAuditLog;
use App\Models\LearningPackage;
use App\Models\Order;
use App\Models\PackagePlan;
use App\Models\PackageSubject;
use App\Models\Refund;
use App\Models\User;
use App\Services\CustomerWalletService;
use App\Services\RefundSettlementService;
use App\Services\WalletIntegrityService;
use App\Services\XenditMoneyMovementService;
use App\Support\WalletLedgerSignature;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\TestCase;

class RefundCompleteAndWalletLedgerHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('xendit.enabled', true);
        config()->set('xendit.secret_key', 'xnd_development_test');
        config()->set('xendit.webhook_token', 'test-webhook-token');
        config()->set('xendit.base_url', 'https://api.xendit.test');
        config()->set('xendit.allowed_payment_channels', []);
    }

    public function test_admin_completes_pending_wallet_refund_without_hitting_xendit_across_all_channel_types(): void
    {
        Http::fake();

        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $channels = [
            'NEXCASH',
            'PERMATA_VIRTUAL_ACCOUNT',
            'OVO',
            'ALFAMART',
            'QRIS',
            'GOPAY',
        ];

        Sanctum::actingAs($admin);

        foreach ($channels as $index => $channel) {
            $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
            [$order, $refund] = $this->createOrderAndRefund(
                student: $student,
                channelCode: $channel,
                amount: 40000,
                refundOverrides: [
                    'status' => 'pending',
                    'destination_method' => 'bimbelku_balance',
                    'destination_selected_at' => now(),
                    'destination_selection_version' => 2,
                ],
                suffix: "pending-{$index}-{$channel}",
            );

            $response = $this->postJson("/api/admin/refunds/{$refund->id}/complete", [
                'destination_selection_version' => 2,
                'notes' => "Proses saldo untuk kanal {$channel}.",
            ], [
                'Idempotency-Key' => "complete-wallet-{$channel}-{$refund->id}",
            ]);

            $response->assertOk();
            $this->assertSame('paid', $refund->fresh()->status, "Failed for channel {$channel}");
            $this->assertSame('bimbelku_balance', $refund->fresh()->destination_method);
            $this->assertSame(40000.0, (float) CustomerWallet::query()->where('user_id', $student->id)->value('current_balance'));
            $this->assertSame(1, CustomerWalletTransaction::query()->where('refund_id', $refund->id)->count());
            $this->assertSame('refunded', $order->fresh()->status);
        }

        Http::assertNothingSent();
        $this->assertSame([], app(WalletIntegrityService::class)->errors());
    }

    public function test_admin_complete_enforces_version_settles_wallet_only_original_and_blocks_unsupported_retries(): void
    {
        Http::fake();

        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        Sanctum::actingAs($admin);

        // 1. Stale version on pending xendit_original returns 409 before touching Xendit.
        $studentVersion = User::factory()->create(['role' => 'student', 'status' => 'active']);
        [, $versionRefund] = $this->createOrderAndRefund(
            student: $studentVersion,
            channelCode: 'GOPAY',
            amount: 50000,
            refundOverrides: [
                'status' => 'pending',
                'destination_method' => 'xendit_original',
                'destination_selected_at' => now(),
                'destination_selection_version' => 3,
            ],
            suffix: 'stale-version',
        );

        $this->postJson("/api/admin/refunds/{$versionRefund->id}/complete", [
            'destination_selection_version' => 2,
        ], [
            'Idempotency-Key' => "complete-stale-version-{$versionRefund->id}",
        ])->assertStatus(409);

        // 2. xendit_original refund whose external_funded_amount is 0 settles cleanly to Saldo BimbelKu.
        $studentWalletOnly = User::factory()->create(['role' => 'student', 'status' => 'active']);
        [, $walletOnlyRefund] = $this->createOrderAndRefund(
            student: $studentWalletOnly,
            channelCode: 'NEXCASH',
            amount: 40000,
            orderOverrides: [
                'wallet_applied_amount' => 40000,
                'external_received_amount' => 0,
            ],
            refundOverrides: [
                'status' => 'pending',
                'destination_method' => 'xendit_original',
                'destination_selected_at' => now(),
                'destination_selection_version' => 1,
                'wallet_refund_amount' => 40000,
                'external_refund_amount' => 0,
            ],
            suffix: 'wallet-only-original',
        );

        $this->postJson("/api/admin/refunds/{$walletOnlyRefund->id}/complete", [
            'destination_selection_version' => 1,
        ], [
            'Idempotency-Key' => "complete-wallet-only-{$walletOnlyRefund->id}",
        ])->assertOk();
        $this->assertSame('paid', $walletOnlyRefund->fresh()->status);
        $this->assertSame('bimbelku_balance', $walletOnlyRefund->fresh()->destination_method);
        $this->assertSame(40000.0, (float) CustomerWallet::query()->where('user_id', $studentWalletOnly->id)->value('current_balance'));

        // 3. Unsupported channel/partial failures block /complete, /retry, /reconcile, startAutomatic, and reconcile;
        // fallback to bimbelku_balance works cleanly.
        $unsupportedCases = [
            ['channel' => 'NEXCASH', 'code' => 'CHANNEL_AUTO_REFUND_UNSUPPORTED', 'msg' => 'Kanal NexCash tidak mendukung auto-refund.'],
            ['channel' => 'QRIS', 'code' => 'PARTIAL_AUTO_REFUND_UNSUPPORTED', 'msg' => 'Kanal QRIS hanya mendukung auto-refund penuh.'],
        ];

        $settlement = app(RefundSettlementService::class);
        foreach ($unsupportedCases as $idx => $case) {
            $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
            [, $unsupportedRefund] = $this->createOrderAndRefund(
                student: $student,
                channelCode: $case['channel'],
                amount: 40000,
                refundOverrides: [
                    'status' => 'failed',
                    'destination_method' => 'xendit_original',
                    'destination_selected_at' => now(),
                    'destination_selection_version' => 4,
                    'gateway_status' => 'FAILED',
                    'gateway_failure_code' => $case['code'],
                    'gateway_failure_message' => $case['msg'],
                ],
                suffix: "unsupported-{$idx}",
            );

            $this->postJson("/api/admin/refunds/{$unsupportedRefund->id}/complete", [
                'destination_selection_version' => 4,
            ], [
                'Idempotency-Key' => "complete-unsupported-{$unsupportedRefund->id}",
            ])->assertStatus(422);
            $this->postJson("/api/admin/refunds/{$unsupportedRefund->id}/retry", [], [
                'Idempotency-Key' => "retry-unsupported-{$unsupportedRefund->id}",
            ])->assertStatus(422);
            $this->postJson("/api/admin/refunds/{$unsupportedRefund->id}/reconcile")->assertStatus(422);
            $this->assertFalse($settlement->startAutomatic($unsupportedRefund->fresh()));
            $this->assertFalse($settlement->reconcile($unsupportedRefund->fresh()));

            // Switch via Admin "Pindahkan ke saldo" succeeds cleanly.
            $fallback = $this->postJson("/api/admin/refunds/{$unsupportedRefund->id}/complete", [
                'destination_method' => 'bimbelku_balance',
                'notes' => 'Dipindahkan ke saldo oleh admin.',
            ], [
                'Idempotency-Key' => "fallback-wallet-{$unsupportedRefund->id}",
            ]);
            $fallback->assertOk();
            $this->assertSame('paid', $unsupportedRefund->fresh()->status);
            $this->assertSame('bimbelku_balance', $unsupportedRefund->fresh()->destination_method);
            $this->assertSame(40000.0, (float) CustomerWallet::query()->where('user_id', $student->id)->value('current_balance'));
        }

        // 4. Failed refund whose destination was switched to bimbelku_balance can also complete via modal submission.
        $studentSwitched = User::factory()->create(['role' => 'student', 'status' => 'active']);
        [, $switchedRefund] = $this->createOrderAndRefund(
            student: $studentSwitched,
            channelCode: 'OVO',
            amount: 40000,
            refundOverrides: [
                'status' => 'failed',
                'destination_method' => 'bimbelku_balance',
                'destination_selected_at' => now(),
                'destination_selection_version' => 5,
                'gateway_status' => 'FAILED',
                'gateway_failure_code' => 'CHANNEL_AUTO_REFUND_UNSUPPORTED',
            ],
            suffix: 'switched-modal',
        );
        $this->postJson("/api/admin/refunds/{$switchedRefund->id}/complete", [
            'destination_selection_version' => 5,
        ], [
            'Idempotency-Key' => "complete-switched-modal-{$switchedRefund->id}",
        ])->assertOk();
        $this->assertSame('paid', $switchedRefund->fresh()->status);

        Http::assertNothingSent();
        $this->assertSame([], app(WalletIntegrityService::class)->errors());
    }

    public function test_xendit_money_movement_refuses_non_original_destination_and_never_overwrites_switched_destination(): void
    {
        Http::fake();

        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        [, $refund] = $this->createOrderAndRefund(
            student: $student,
            channelCode: 'GOPAY',
            amount: 40000,
            refundOverrides: [
                'status' => 'pending',
                'destination_method' => 'bimbelku_balance',
                'destination_selected_at' => now(),
                'destination_selection_version' => 2,
            ],
            suffix: 'guard-destination',
        );

        $service = app(XenditMoneyMovementService::class);

        try {
            $service->createRefund($refund);
            $this->fail('Expected RuntimeException when destination_method is bimbelku_balance.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('metode pembayaran asal', $exception->getMessage());
        }

        Http::assertNothingSent();

        // Simulate late storeRefundResponse after student switched destination to bimbelku_balance.
        $storeMethod = new ReflectionMethod(XenditMoneyMovementService::class, 'storeRefundResponse');
        $storeMethod->setAccessible(true);
        $result = $storeMethod->invoke($service, $refund, [
            'destination_method' => 'xendit_original',
            'gateway_status' => 'FAILED',
            'gateway_failure_code' => 'LATE_RESPONSE',
        ]);

        $this->assertSame('bimbelku_balance', $result->destination_method);
        $this->assertSame('bimbelku_balance', $refund->fresh()->destination_method);
        $this->assertNull($refund->fresh()->gateway_failure_code);
    }

    public function test_wallet_ledger_foreign_keys_restrict_deletes_and_repair_command_enforces_cryptographic_pre_proof(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        [$order, $refund] = $this->createOrderAndRefund(
            student: $student,
            channelCode: 'NEXCASH',
            amount: 40000,
            refundOverrides: [
                'status' => 'pending',
                'destination_method' => 'bimbelku_balance',
                'destination_selected_at' => now(),
                'destination_selection_version' => 1,
            ],
            suffix: 'fk-and-repair',
        );

        $walletService = app(CustomerWalletService::class);
        $txn = $walletService->creditRefund($refund, $student->id);
        $refund->forceFill(['status' => 'paid', 'processed_at' => now()])->save();

        // 1. Hardened FK constraints prevent deleting referenced Order, Refund, or User.
        $this->expectDeleteRestricted('orders', $order->id);
        $this->expectDeleteRestricted('refunds', $refund->id);
        $this->expectDeleteRestricted('users', $student->id);

        // 2. Simulate pre-migration orphaned row (ON DELETE SET NULL on refund_id/order_id while keeping original checksum).
        Schema::disableForeignKeyConstraints();
        DB::table('customer_wallet_transactions')->where('id', $txn->id)->update([
            'refund_id' => null,
            'order_id' => null,
        ]);
        Schema::enableForeignKeyConstraints();

        $this->assertNotEmpty(app(WalletIntegrityService::class)->errors());

        // Dry run keeps DB untouched and verifies pre-proof candidate.
        $this->artisan('wallet:repair-orphaned-signatures', ['--user' => $student->id])
            ->expectsOutputToContain('Kandidat orphan terverifikasi: 1')
            ->assertExitCode(0);
        $this->assertNotEmpty(app(WalletIntegrityService::class)->errors());

        // Apply repairs genuine orphaned signature and writes chained FinancialAuditLog.
        $this->artisan('wallet:repair-orphaned-signatures', [
            '--apply' => true,
            '--user' => $student->id,
        ])->expectsOutputToContain('Selesai: 1 mutasi wallet orphan diperbarui checksum-nya.')
            ->assertExitCode(0);

        $this->assertSame([], app(WalletIntegrityService::class)->errors());
        $this->assertDatabaseHas('financial_audit_logs', ['action' => 'wallet.repair_orphaned_signatures']);
        $this->assertTrue(FinancialAuditLog::query()->where('action', 'wallet.repair_orphaned_signatures')->exists());
        $this->artisan('finance:verify-ledger')->assertExitCode(0);

        // 3. Tampered row (even with NULL refund_id/order_id) MUST be rejected, never repaired.
        Schema::disableForeignKeyConstraints();
        DB::table('customer_wallet_transactions')->where('id', $txn->id)->update([
            'amount' => 999999.00,
        ]);
        Schema::enableForeignKeyConstraints();

        $originalTamperedChecksum = DB::table('customer_wallet_transactions')->where('id', $txn->id)->value('checksum');
        $this->artisan('wallet:repair-orphaned-signatures', [
            '--apply' => true,
            '--user' => $student->id,
        ])->expectsOutputToContain('Tidak valid / ditolak: 1')
            ->assertExitCode(1);

        $this->assertSame(
            $originalTamperedChecksum,
            DB::table('customer_wallet_transactions')->where('id', $txn->id)->value('checksum')
        );
        $this->assertFalse(app(WalletLedgerSignature::class)->verify($txn->fresh()));
    }

    private function expectDeleteRestricted(string $table, int $id): void
    {
        try {
            DB::table($table)->where('id', $id)->delete();
            $this->fail("Expected QueryException (restrictOnDelete) when deleting {$table}#{$id}.");
        } catch (QueryException) {
            $this->assertDatabaseHas($table, ['id' => $id]);
        }
    }

    /**
     * @param  array<string, mixed>  $orderOverrides
     * @param  array<string, mixed>  $refundOverrides
     * @return array{0: Order, 1: Refund}
     */
    private function createOrderAndRefund(
        User $student,
        string $channelCode,
        float $amount,
        array $orderOverrides = [],
        array $refundOverrides = [],
        string $suffix = '1',
    ): array {
        $plan = PackagePlan::create([
            'name' => 'Paket Uji '.$suffix,
            'slug' => 'paket-uji-'.$suffix.'-'.uniqid(),
            'session_count' => 1,
            'validity_days' => 30,
            'maximum_subjects' => 1,
            'is_active' => true,
        ]);
        $package = LearningPackage::create([
            'student_id' => $student->id,
            'package_plan_id' => $plan->id,
            'package_code' => 'PKG-TEST-'.strtoupper($suffix).'-'.uniqid(),
            'education_level' => 'SMP',
            'grade' => 'Kelas 7',
            'learning_mode' => 'online',
            'duration_hours' => 1,
            'status' => 'refund_pending',
            'total_sessions' => 1,
            'subtotal_amount' => $amount,
            'discount_amount' => 0,
            'total_amount' => $amount,
            'payment_due_at' => now()->addHour(),
        ]);
        PackageSubject::create([
            'learning_package_id' => $package->id,
            'subject_name' => 'Matematika',
            'allocated_sessions' => 1,
            'unit_price' => $amount,
            'subtotal_amount' => $amount,
            'status' => 'refund_pending',
        ]);

        $order = Order::create(array_merge([
            'user_id' => $student->id,
            'learning_package_id' => $package->id,
            'order_id' => 'INV-HARDEN-'.strtoupper(substr(md5($suffix.uniqid()), 0, 10)),
            'amount' => $amount,
            'wallet_applied_amount' => 0,
            'external_received_amount' => $amount,
            'payment_provider' => 'xendit',
            'gateway_channel_code' => $channelCode,
            'gateway_payment_id' => 'py-'.$suffix.'-'.uniqid(),
            'status' => 'refund_pending',
            'paid_at' => now()->subMinute(),
        ], $orderOverrides));

        $refund = tap(new Refund(), function (Refund $refund) use ($order, $student, $amount, $refundOverrides): void {
            $refund->forceFill(array_merge([
                'order_id' => $order->id,
                'user_id' => $student->id,
                'amount' => $amount,
                'reason' => 'Tutor tidak ditemukan',
                'status' => 'pending',
                'payment_provider' => 'xendit',
            ], $refundOverrides))->save();
        });

        return [$order, $refund];
    }
}
