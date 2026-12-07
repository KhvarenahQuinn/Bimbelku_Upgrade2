<?php

namespace Tests\Feature;

use App\Models\BookingRequest;
use App\Models\CustomerWallet;
use App\Models\CustomerWalletTransaction;
use App\Models\LearningPackage;
use App\Models\Order;
use App\Models\PackagePlan;
use App\Models\PackageSubject;
use App\Models\Refund;
use App\Models\TeacherReplacementRequest;
use App\Models\TeacherReplacementSession;
use App\Models\User;
use App\Services\CustomerWalletService;
use App\Services\GatewayPaymentSettlementService;
use App\Services\PartialPackageRefundService;
use App\Support\RefundStatusPresenter;
use App\Support\WalletLedgerSignature;
use App\Support\XenditPaymentChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SessionFinanceFixture;
use Tests\TestCase;

class PaymentChannelHardeningAndAsyncRefundTest extends TestCase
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

    public function test_all_32_channels_extract_normalize_persist_monotonically_and_backfill(): void
    {
        $channels = [
            // E-wallets (9)
            ['raw' => 'SHOPEEPAY', 'expected_label' => 'Xendit (ShopeePay)', 'auto' => true, 'partial' => true],
            ['raw' => 'GOPAY', 'expected_label' => 'Xendit (GoPay)', 'auto' => true, 'partial' => true],
            ['raw' => 'GOPAY_RECURRING', 'expected_label' => 'Xendit (GoPay)', 'auto' => true, 'partial' => true],
            ['raw' => 'DANA', 'expected_label' => 'Xendit (DANA)', 'auto' => true, 'partial' => true],
            ['raw' => 'JENIUSPAY', 'expected_label' => 'Xendit (Jenius Pay)', 'auto' => true, 'partial' => true],
            ['raw' => 'LINKAJA', 'expected_label' => 'Xendit (LinkAja)', 'auto' => true, 'partial' => false],
            ['raw' => 'OVO', 'expected_label' => 'Xendit (OVO)', 'auto' => false, 'partial' => false],
            ['raw' => 'ASTRAPAY', 'expected_label' => 'Xendit (AstraPay)', 'auto' => false, 'partial' => false],
            ['raw' => 'NEXCASH', 'expected_label' => 'Xendit (NexCash)', 'auto' => false, 'partial' => false],
            // Cards (1)
            ['raw' => 'CARDS', 'expected_label' => 'Xendit (Kartu Kredit/Debit)', 'auto' => true, 'partial' => true],
            // QRIS (1)
            ['raw' => 'QRIS', 'expected_label' => 'Xendit (QRIS)', 'auto' => true, 'partial' => false],
            // Virtual Accounts (13)
            ['raw' => 'BCA_VIRTUAL_ACCOUNT', 'expected_label' => 'Xendit (Virtual Account BCA)', 'auto' => false, 'partial' => false],
            ['raw' => 'BANK_MANDIRI', 'expected_label' => 'Xendit (Virtual Account Mandiri)', 'auto' => false, 'partial' => false],
            ['raw' => 'BNI_VIRTUAL_ACCOUNT', 'expected_label' => 'Xendit (Virtual Account BNI)', 'auto' => false, 'partial' => false],
            ['raw' => 'BRI_VIRTUAL_ACCOUNT', 'expected_label' => 'Xendit (Virtual Account BRI)', 'auto' => false, 'partial' => false],
            ['raw' => 'PERMATA_VIRTUAL_ACCOUNT', 'expected_label' => 'Xendit (Virtual Account Permata)', 'auto' => false, 'partial' => false],
            ['raw' => 'BSI_VIRTUAL_ACCOUNT', 'expected_label' => 'Xendit (Virtual Account BSI)', 'auto' => false, 'partial' => false],
            ['raw' => 'CIMB_VIRTUAL_ACCOUNT', 'expected_label' => 'Xendit (Virtual Account CIMB Niaga)', 'auto' => false, 'partial' => false],
            ['raw' => 'BNC_VIRTUAL_ACCOUNT', 'expected_label' => 'Xendit (Virtual Account BNC)', 'auto' => false, 'partial' => false],
            ['raw' => 'BJB_VIRTUAL_ACCOUNT', 'expected_label' => 'Xendit (Virtual Account BJB)', 'auto' => false, 'partial' => false],
            ['raw' => 'BSS_VIRTUAL_ACCOUNT', 'expected_label' => 'Xendit (Virtual Account Sahabat Sampoerna)', 'auto' => false, 'partial' => false],
            ['raw' => 'HANA_VIRTUAL_ACCOUNT', 'expected_label' => 'Xendit (Virtual Account Hana)', 'auto' => false, 'partial' => false],
            ['raw' => 'MUAMALAT_VIRTUAL_ACCOUNT', 'expected_label' => 'Xendit (Virtual Account Muamalat)', 'auto' => false, 'partial' => false],
            ['raw' => 'INA_VIRTUAL_ACCOUNT', 'expected_label' => 'Xendit (Virtual Account Bank Ina)', 'auto' => false, 'partial' => false],
            // Direct Debit (2)
            ['raw' => 'DD_BRI', 'expected_label' => 'Xendit (Direct Debit BRI)', 'auto' => true, 'partial' => false],
            ['raw' => 'DD_MANDIRI', 'expected_label' => 'Xendit (Direct Debit Mandiri)', 'auto' => false, 'partial' => false],
            // Retail / OTC (2)
            ['raw' => 'ALFAMART', 'expected_label' => 'Xendit (Alfamart)', 'auto' => false, 'partial' => false],
            ['raw' => 'INDOMARET', 'expected_label' => 'Xendit (Indomaret)', 'auto' => false, 'partial' => false],
            // PayLater (4)
            ['raw' => 'AKULAKU', 'expected_label' => 'Xendit (Akulaku)', 'auto' => true, 'partial' => true],
            ['raw' => 'ATOME', 'expected_label' => 'Xendit (Atome)', 'auto' => true, 'partial' => true],
            ['raw' => 'INDODANA', 'expected_label' => 'Xendit (Indodana)', 'auto' => true, 'partial' => true],
            ['raw' => 'KREDIVO', 'expected_label' => 'Xendit (Kredivo)', 'auto' => true, 'partial' => true],
        ];

        $this->assertCount(32, $channels);

        foreach ($channels as $channel) {
            $v3Payload = ['payment_method' => ['type' => 'EWALLET', 'channel_code' => $channel['raw']]];
            $v2Payload = ['payment_method' => 'VIRTUAL_ACCOUNT', 'payment_channel' => $channel['raw']];
            $extractedV3 = XenditPaymentChannel::codeFromPayload($v3Payload);
            $extractedV2 = XenditPaymentChannel::codeFromPayload($v2Payload);

            $this->assertSame($channel['raw'], $extractedV3);
            $this->assertSame($channel['raw'], $extractedV2);
            $this->assertSame($channel['expected_label'], XenditPaymentChannel::label($extractedV3));
            $this->assertSame($channel['auto'], XenditPaymentChannel::supportsAutoRefund($extractedV3));
            $this->assertSame($channel['partial'], XenditPaymentChannel::supportsPartialAutoRefund($extractedV3));
        }

        // Order settled with null gateway_channel_code heals monotonically via /v3/payments/{id} before refunding.
        Http::fake([
            'https://api.xendit.test/v3/payments/py-6b933202-fe24-433c-b3be-088cecafdbc5' => Http::response([
                'id' => 'py-6b933202-fe24-433c-b3be-088cecafdbc5',
                'payment_request_id' => 'pr-c5b141b2-f4d6-407a-9ad2-489df8d93d43',
                'channel_code' => 'GOPAY',
                'status' => 'SUCCEEDED',
            ]),
            'https://api.xendit.test/v3/refunds' => Http::response([
                'refund_id' => 'rfd-healed-gopay-1',
                'status' => 'PENDING',
            ]),
        ]);

        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $order = Order::create([
            'user_id' => $student->id,
            'order_id' => 'PKG-TEST-NULL-CH-1',
            'amount' => 40000,
            'external_received_amount' => 40000,
            'status' => 'refund_pending',
            'gateway_status' => 'COMPLETED',
            'gateway_session_id' => 'ps-null-ch-1',
            'gateway_payment_id' => 'py-6b933202-fe24-433c-b3be-088cecafdbc5',
            'gateway_reference_id' => 'PKG-TEST-NULL-CH-1',
            'gateway_channel_code' => null,
        ]);
        $order->forceFill(['payment_provider' => 'xendit'])->saveQuietly();
        $refund = Refund::create([
            'order_id' => $order->id,
            'user_id' => $student->id,
            'amount' => 40000,
            'reason' => 'Tutor tidak ditemukan',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($student);
        $res = $this->postJson("/api/student/refunds/{$refund->id}/destination", [
            'destination_method' => 'xendit_original',
        ], ['Idempotency-Key' => 'backfill-then-refund-1'])->assertOk();

        $this->assertSame('GOPAY', $order->fresh()->gateway_channel_code);
        $this->assertSame('processing', $res->json('refund.stage'));
        $this->assertFalse((bool) $res->json('refund.can_switch_to_balance'));

        // Late webhook with generic VIRTUAL_ACCOUNT token on partially_refunded order must NOT overwrite GOPAY.
        $order->forceFill(['status' => 'partially_refunded'])->saveQuietly();
        $this->postJson('/api/webhooks/xendit', [
            'id' => 'evt-generic-after-partial',
            'event' => 'payment.capture',
            'data' => [
                'payment_session_id' => 'ps-null-ch-1',
                'reference_id' => 'PKG-TEST-NULL-CH-1',
                'status' => 'SUCCEEDED',
                'amount' => 40000,
                'payment_method' => ['type' => 'EWALLET'],
            ],
        ], ['x-callback-token' => 'test-webhook-token'])->assertOk();

        $this->assertSame('GOPAY', $order->fresh()->gateway_channel_code);
    }

    public function test_async_gopay_pending_and_requires_action_refunds_block_wallet_switch_until_terminal_failure(): void
    {
        Http::fake([
            'https://api.xendit.test/v3/refunds' => Http::response([
                'refund_id' => 'rfd-gopay-async-1',
                'status' => 'PENDING',
            ]),
        ]);

        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $order = Order::create([
            'user_id' => $student->id,
            'order_id' => 'PKG-GOPAY-ASYNC-1',
            'amount' => 120000,
            'external_received_amount' => 120000,
            'status' => 'refund_pending',
            'gateway_payment_id' => 'py-gopay-async-1',
            'gateway_payment_request_id' => 'pr-gopay-async-1',
            'gateway_channel_code' => 'GOPAY',
        ]);
        $order->forceFill(['payment_provider' => 'xendit'])->saveQuietly();
        $refund = Refund::create([
            'order_id' => $order->id,
            'user_id' => $student->id,
            'amount' => 120000,
            'reason' => 'Tutor tidak ditemukan',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($student);
        $select = $this->postJson("/api/student/refunds/{$refund->id}/destination", [
            'destination_method' => 'xendit_original',
        ], ['Idempotency-Key' => 'gopay-async-orig-1'])->assertOk();

        $select->assertJsonPath('refund.status', 'pending');
        $select->assertJsonPath('refund.stage', 'processing');
        $select->assertJsonPath('refund.is_in_flight', true);
        $select->assertJsonPath('refund.is_terminal_failure', false);
        $select->assertJsonPath('refund.can_switch_to_balance', false);
        $this->assertStringContainsString('GoPay / Xendit', (string) $select->json('refund.status_message'));

        // REQUIRES_ACTION also stays strictly non-terminal & blocks wallet switch.
        $refund->forceFill(['gateway_status' => 'REQUIRES_ACTION'])->save();
        $presented = RefundStatusPresenter::present($refund->fresh('order'));
        $this->assertSame('processing', $presented['stage']);
        $this->assertTrue($presented['is_in_flight']);
        $this->assertFalse($presented['can_switch_to_balance']);

        // Direct API attempt to switch to Saldo BimbelKu while in-flight is rejected with 409 Conflict.
        $this->postJson("/api/student/refunds/{$refund->id}/destination", [
            'destination_method' => 'bimbelku_balance',
        ], ['Idempotency-Key' => 'gopay-premature-switch-1'])->assertStatus(409);

        // Once terminal failure webhook arrives, fallback to Saldo BimbelKu opens and settles once.
        $this->postJson('/api/webhooks/xendit', [
            'id' => 'evt-gopay-rfd-failed-1',
            'event' => 'refund.failed',
            'data' => [
                'refund_id' => 'rfd-gopay-async-1',
                'reference_id' => $refund->fresh()->gateway_reference_id,
                'status' => 'FAILED',
                'failure_code' => 'CHANNEL_REJECTED',
                'failure_message' => 'GoPay timeout',
            ],
        ], ['x-callback-token' => 'test-webhook-token'])->assertOk();

        $failedPresented = RefundStatusPresenter::present($refund->fresh('order'));
        $this->assertTrue($failedPresented['can_switch_to_balance']);
        $this->assertTrue($failedPresented['is_terminal_failure']);
        $this->assertFalse($failedPresented['is_in_flight']);

        $switch = $this->postJson("/api/student/refunds/{$refund->id}/destination", [
            'destination_method' => 'bimbelku_balance',
        ], ['Idempotency-Key' => 'gopay-after-fail-switch-1'])->assertOk();
        $switch->assertJsonPath('refund.status', 'paid');
        $this->assertSame(1, CustomerWalletTransaction::query()->where('refund_id', $refund->id)->count());

        // Late refund.succeeded after wallet fallback must NOT double-credit.
        $this->postJson('/api/webhooks/xendit', [
            'id' => 'evt-gopay-late-succeeded-1',
            'event' => 'refund.succeeded',
            'data' => [
                'refund_id' => 'rfd-gopay-async-1',
                'reference_id' => $refund->fresh()->gateway_reference_id,
                'status' => 'SUCCEEDED',
            ],
        ], ['x-callback-token' => 'test-webhook-token'])->assertOk();
        $this->assertSame(1, CustomerWalletTransaction::query()->where('refund_id', $refund->id)->count());
    }

    public function test_split_payment_preserves_wallet_plus_xendit_provider_and_auto_refunds(): void
    {
        Http::fake([
            'https://api.xendit.test/v3/refunds' => Http::response([
                'refund_id' => 'rfd-split-gopay-1',
                'status' => 'SUCCEEDED',
            ]),
        ]);

        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $seedOrder = Order::create([
            'user_id' => $student->id,
            'order_id' => 'INV-SEED-WALLET-SPLIT-1',
            'amount' => 40000,
            'status' => 'refund_pending',
        ]);
        $seedRefund = Refund::create([
            'order_id' => $seedOrder->id,
            'user_id' => $student->id,
            'amount' => 40000,
            'reason' => 'Seed saldo untuk uji split payment.',
            'status' => 'pending',
            'destination_method' => 'bimbelku_balance',
            'destination_selected_at' => now(),
        ]);
        app(CustomerWalletService::class)->creditRefund($seedRefund, $student->id);
        $seedRefund->forceFill(['status' => 'paid', 'processed_at' => now()])->save();
        $seedOrder->update(['status' => 'refunded']);

        $plan = PackagePlan::create([
            'name' => 'Paket Split',
            'slug' => 'paket-split-test',
            'session_count' => 1,
            'validity_days' => 30,
            'maximum_subjects' => 1,
            'is_active' => true,
        ]);
        $package = LearningPackage::create([
            'student_id' => $student->id,
            'package_plan_id' => $plan->id,
            'package_code' => 'PKG-SPLIT-KEEP-1',
            'education_level' => 'SMP',
            'grade' => 'Kelas 7',
            'learning_mode' => 'online',
            'duration_hours' => 1,
            'status' => 'awaiting_payment',
            'total_sessions' => 1,
            'subtotal_amount' => 100000,
            'discount_amount' => 0,
            'total_amount' => 100000,
            'payment_due_at' => now()->addHour(),
        ]);
        PackageSubject::create([
            'learning_package_id' => $package->id,
            'subject_name' => 'Matematika',
            'allocated_sessions' => 1,
            'unit_price' => 100000,
            'subtotal_amount' => 100000,
            'status' => 'awaiting_payment',
        ]);
        $order = Order::create([
            'user_id' => $student->id,
            'learning_package_id' => $package->id,
            'order_id' => 'ORD-SPLIT-KEEP-1',
            'amount' => 100000,
            'status' => 'pending',
            'gateway_session_id' => 'ps-split-1',
            'gateway_reference_id' => 'ORD-SPLIT-KEEP-1',
            'gateway_expected_amount' => 60000,
        ]);
        app(CustomerWalletService::class)->reserveForPayment($order, $student->id, 40000, $student->id);
        $order->forceFill(['payment_provider' => 'wallet_plus_xendit'])->saveQuietly();

        app(GatewayPaymentSettlementService::class)->settle($order->fresh(), [
            'payment_session_id' => 'ps-split-1',
            'reference_id' => 'ORD-SPLIT-KEEP-1',
            'payment_id' => 'py-split-gopay-1',
            'payment_request_id' => 'pr-split-gopay-1',
            'amount' => 60000,
            'channel_code' => 'GOPAY',
        ]);

        $order->refresh();
        $this->assertSame('wallet_plus_xendit', $order->payment_provider);
        $this->assertSame('GOPAY', $order->gateway_channel_code);
        $this->assertSame(40000.0, (float) $order->wallet_applied_amount);
        $this->assertSame(0.0, (float) CustomerWallet::where('user_id', $student->id)->value('current_balance'));

        $order->forceFill(['status' => 'refund_pending'])->saveQuietly();
        $refund = Refund::create([
            'order_id' => $order->id,
            'user_id' => $student->id,
            'amount' => 100000,
            'wallet_refund_amount' => 40000,
            'external_refund_amount' => 60000,
            'reason' => 'Tutor tidak ditemukan',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($student);
        $res = $this->postJson("/api/student/refunds/{$refund->id}/destination", [
            'destination_method' => 'xendit_original',
        ], ['Idempotency-Key' => 'split-gopay-refund-1'])->assertOk();

        $res->assertJsonPath('refund.status', 'paid');
        $this->assertSame(40000.0, (float) CustomerWallet::where('user_id', $student->id)->value('current_balance'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v3/refunds') && (int) $request['amount'] === 60000);
    }

    public function test_mid_package_partial_refund_on_gopay_transitions_to_partially_refunded_preserving_channel_and_async_guard(): void
    {
        config()->set('features.teacher_replacement', true);
        Http::fake([
            'https://api.xendit.test/v3/refunds' => Http::response([
                'refund_id' => 'rfd-partial-gopay-1',
                'status' => 'PENDING',
            ]),
        ]);

        $fixture = SessionFinanceFixture::make($this, 4, 0);
        $student = $fixture['student'];
        $package = $fixture['package'];
        $subject = $fixture['subject'];
        $order = $fixture['order'];

        $order->forceFill([
            'payment_provider' => 'xendit',
            'gateway_channel_code' => 'GOPAY',
            'gateway_payment_id' => 'py-mid-gopay-1',
            'gateway_payment_request_id' => 'pr-mid-gopay-1',
        ])->saveQuietly();

        // Mark session 1 completed, refund remaining 3 sessions (150,000 of 200,000).
        $fixture['sessions'][0]['booking']->update(['status' => 'completed', 'payout_status' => 'ready']);
        $fixture['sessions'][0]['session']->update(['status' => 'completed']);
        $package->update(['used_sessions' => 1]);

        $matching = BookingRequest::create([
            'student_id' => $student->id,
            'package_subject_id' => $subject->id,
            'subject_name' => 'Matematika',
            'education_level' => 'SMP',
            'grade' => 'Kelas 8',
            'learning_mode' => 'online',
            'class_type' => 'private',
            'scheduled_date' => now()->addDays(2)->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'duration_hours' => 1,
            'status' => 'no_teacher',
        ]);
        $replacement = TeacherReplacementRequest::create([
            'replacement_code' => 'GGR-MID-GOPAY-1',
            'learning_package_id' => $package->id,
            'package_subject_id' => $subject->id,
            'student_id' => $student->id,
            'old_teacher_id' => $fixture['teacher']->id,
            'reason_code' => 'teacher_unavailable',
            'reason_detail' => 'Tutor tidak bisa melanjutkan sisa 3 sesi.',
            'status' => 'no_teacher',
            'booking_request_id' => $matching->id,
        ]);
        foreach (array_slice($fixture['sessions'], 1) as $row) {
            TeacherReplacementSession::create([
                'teacher_replacement_request_id' => $replacement->id,
                'package_session_id' => $row['session']->id,
                'old_booking_id' => $row['booking']->id,
                'status' => 'pending',
            ]);
        }

        $refund = app(PartialPackageRefundService::class)->queueTeacherReplacement($replacement);
        $this->assertSame(150000.0, (float) $refund->amount);

        Sanctum::actingAs($student);
        $res = $this->postJson("/api/student/refunds/{$refund->id}/destination", [
            'destination_method' => 'xendit_original',
        ], ['Idempotency-Key' => 'mid-gopay-partial-1'])->assertOk();

        $res->assertJsonPath('refund.status', 'pending');
        $res->assertJsonPath('refund.stage', 'processing');
        $res->assertJsonPath('refund.is_in_flight', true);
        $res->assertJsonPath('refund.can_switch_to_balance', false);
        $this->assertSame('partially_refunded', $order->fresh()->status);
        $this->assertSame('GOPAY', $order->fresh()->gateway_channel_code);

        // Active package listing must expose latest_refund even when package stays active.
        $packagesRes = $this->getJson('/api/student/packages?scope=active')->assertOk();
        $pkgRow = collect($packagesRes->json('data'))->firstWhere('id', $package->id);
        $this->assertNotNull($pkgRow['latest_refund']);
        $this->assertFalse((bool) $pkgRow['latest_refund']['can_switch_to_balance']);
    }

    public function test_mid_package_partial_refund_on_qris_skips_gateway_and_settles_to_wallet_with_hmac_ledger(): void
    {
        config()->set('features.teacher_replacement', true);
        Http::fake();

        $fixture = SessionFinanceFixture::make($this, 4, 0);
        $student = $fixture['student'];
        $package = $fixture['package'];
        $subject = $fixture['subject'];
        $order = $fixture['order'];

        $order->forceFill([
            'payment_provider' => 'xendit',
            'gateway_channel_code' => 'QRIS',
            'gateway_payment_id' => 'py-mid-qris-1',
            'gateway_payment_request_id' => 'pr-mid-qris-1',
        ])->saveQuietly();

        $fixture['sessions'][0]['booking']->update(['status' => 'completed', 'payout_status' => 'ready']);
        $fixture['sessions'][0]['session']->update(['status' => 'completed']);
        $package->update(['used_sessions' => 1]);

        $replacement = TeacherReplacementRequest::create([
            'replacement_code' => 'GGR-MID-QRIS-1',
            'learning_package_id' => $package->id,
            'package_subject_id' => $subject->id,
            'student_id' => $student->id,
            'old_teacher_id' => $fixture['teacher']->id,
            'reason_code' => 'teacher_unavailable',
            'reason_detail' => 'Tutor pengganti tidak tersedia untuk sisa 3 sesi.',
            'status' => 'no_teacher',
        ]);
        foreach (array_slice($fixture['sessions'], 1) as $row) {
            TeacherReplacementSession::create([
                'teacher_replacement_request_id' => $replacement->id,
                'package_session_id' => $row['session']->id,
                'old_booking_id' => $row['booking']->id,
                'status' => 'pending',
            ]);
        }

        $refund = app(PartialPackageRefundService::class)->queueTeacherReplacement($replacement);
        $presented = RefundStatusPresenter::present($refund->fresh('order'));
        $this->assertTrue($presented['supports_auto_refund']);
        $this->assertFalse($presented['supports_partial_auto_refund']);
        $this->assertTrue($presented['is_partial_refund']);
        $this->assertFalse($presented['eligible_for_original_refund']);

        Sanctum::actingAs($student);
        $res = $this->postJson("/api/student/refunds/{$refund->id}/destination", [
            'destination_method' => 'bimbelku_balance',
        ], ['Idempotency-Key' => 'mid-qris-partial-wallet-1'])->assertOk();

        $res->assertJsonPath('refund.status', 'paid');
        $res->assertJsonPath('refund.destination_method', 'bimbelku_balance');
        Http::assertNothingSent();

        $this->assertSame('partially_refunded', $order->fresh()->status);
        $this->assertSame('QRIS', $order->fresh()->gateway_channel_code);
        $this->assertSame(150000.0, (float) CustomerWallet::where('user_id', $student->id)->value('current_balance'));

        $walletTx = CustomerWalletTransaction::query()->where('refund_id', $refund->id)->firstOrFail();
        $this->assertTrue(app(WalletLedgerSignature::class)->verify($walletTx));
        $this->artisan('finance:verify-ledger')->assertSuccessful();
    }

    public function test_checkout_refund_channel_policy_reflects_configured_and_settled_channels(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $order = Order::create([
            'user_id' => $student->id,
            'order_id' => 'ORD-POLICY-CHECK-1',
            'amount' => 150000,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($student);

        // 1. Default 25 canonical demo channels: exact Indonesian summaries, no NexCash / GoPay Recurring / PayLater / BRI,
        // and POST /sessions must NOT send allowed_payment_channels unless strict mode is explicitly enabled.
        $defaultSettings = $this->getJson('/api/payment-settings')->assertOk();
        $defaultSettings->assertJsonPath('refund_channel_policy.config_source', 'default');
        $defaultSettings->assertJsonPath(
            'refund_channel_policy.auto_refund_summary',
            'QRIS, Kartu Kredit/Debit (nomor kartu), GoPay, DANA, ShopeePay, LinkAja, dan Jenius Pay (khusus QRIS dan LinkAja hanya mendukung auto-refund pembatalan penuh 100%; pengembalian sisa sesi di tengah paket otomatis masuk ke Saldo BimbelKu).'
        );
        $defaultSettings->assertJsonPath(
            'refund_channel_policy.wallet_refund_summary',
            'Virtual Account (12 bank), OVO, AstraPay, Mandiri Direct Debit, dan Gerai Retail (Alfamart, Indomaret) (tidak mendukung auto-refund ke penyedia asal; dana dikembalikan 100% secara instan ke Saldo BimbelKu).'
        );

        $defaultAutoCodes = collect($defaultSettings->json('refund_channel_policy.auto_refund_channels'))->pluck('code')->all();
        $defaultWalletCodes = collect($defaultSettings->json('refund_channel_policy.wallet_refund_channels'))->pluck('code')->all();
        $this->assertNotContains('NEXCASH', $defaultWalletCodes);
        $this->assertNotContains('GOPAY_RECURRING', $defaultAutoCodes);
        $this->assertNotContains('BRI_DIRECT_DEBIT', $defaultAutoCodes);
        $this->assertNotContains('KREDIVO', $defaultAutoCodes);

        // 2. Explicit env channel configuration updates checkoutPolicy(), while POST /sessions stays isolated without strict mode.
        config()->set('xendit.allowed_payment_channels', ['GOPAY', 'QRIS', 'BCA_VIRTUAL_ACCOUNT', 'DD_BRI']);
        config()->set('xendit.enforce_allowed_payment_channels', false);

        $settings = $this->getJson('/api/payment-settings')->assertOk();
        $settings->assertJsonPath('refund_channel_policy.config_source', 'env');
        $autoCodes = collect($settings->json('refund_channel_policy.auto_refund_channels'))->pluck('code')->all();
        $walletCodes = collect($settings->json('refund_channel_policy.wallet_refund_channels'))->pluck('code')->all();
        $this->assertEqualsCanonicalizing(['GOPAY', 'QRIS', 'BRI_DIRECT_DEBIT'], $autoCodes);
        $this->assertSame(['BCA_VIRTUAL_ACCOUNT'], $walletCodes);

        Http::fake([
            'https://api.xendit.test/sessions' => Http::sequence()
                ->push([
                    'payment_session_id' => 'ps-policy-1',
                    'status' => 'ACTIVE',
                    'payment_link_url' => 'https://checkout.xendit.test/ps-policy-1',
                ])
                ->push([
                    'payment_session_id' => 'ps-policy-strict-1',
                    'status' => 'ACTIVE',
                    'payment_link_url' => 'https://checkout.xendit.test/ps-policy-strict-1',
                ]),
        ]);

        $this->postJson("/api/orders/{$order->id}/xendit-session", ['mode' => 'payment_link'], [
            'Idempotency-Key' => 'policy-session-check-1',
        ])->assertOk();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sessions')
            && ! array_key_exists('allowed_payment_channels', $request->data()));

        // 3. When strict mode is enabled on a new order, allowed_payment_channels is sent to POST /sessions.
        $strictOrder = Order::create([
            'user_id' => $student->id,
            'order_id' => 'ORD-POLICY-STRICT-1',
            'amount' => 150000,
            'status' => 'pending',
        ]);
        config()->set('xendit.enforce_allowed_payment_channels', true);
        $this->postJson("/api/orders/{$strictOrder->id}/xendit-session", ['mode' => 'payment_link'], [
            'Idempotency-Key' => 'policy-session-strict-check-1',
        ])->assertOk();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sessions')
            && ($request['allowed_payment_channels'] ?? null) === ['GOPAY', 'QRIS', 'BCA_VIRTUAL_ACCOUNT', 'DD_BRI']);

        // 4. Once settled with GOPAY, order status narrows refund_channel_policy to GOPAY.
        $order->forceFill(['status' => 'paid', 'payment_provider' => 'xendit', 'gateway_channel_code' => 'GOPAY'])->saveQuietly();
        $statusRes = $this->getJson("/api/student/orders/{$order->id}/status")->assertOk();
        $statusRes->assertJsonPath('refund_channel_policy.mode', 'settled_channel');
        $statusRes->assertJsonPath('refund_channel_policy.settled_channel_code', 'GOPAY');
        $this->assertCount(1, $statusRes->json('refund_channel_policy.auto_refund_channels'));
        $this->assertCount(0, $statusRes->json('refund_channel_policy.wallet_refund_channels'));
    }
}
