<?php

namespace Tests\Feature;

use App\Models\CheapClass;
use App\Models\CheapClassEnrollment;
use App\Models\CheapClassSession;
use App\Models\CurriculumChapter;
use App\Models\CurriculumSubject;
use App\Models\CustomerWallet;
use App\Models\CustomerWalletTransaction;
use App\Models\Order;
use App\Models\Refund;
use App\Models\TeacherAvailability;
use App\Models\TeacherProfile;
use App\Models\TeacherSubject;
use App\Models\User;
use App\Services\CheapClassService;
use App\Support\RefundStatusPresenter;
use App\Support\WalletLedgerSignature;
use App\Support\XenditPaymentChannel;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Kelas Bersama refund + lifecycle scenarios.
 *
 * A: tutor locked before visibility, quota met -> confirmed, no refund.
 * B: tutor locked, under-quota -> auto-cancel, wallet refund credited atomically.
 * C: under-quota + VA Permata external refund fails -> student switches to wallet.
 * D: admin completes a failed refund without 502, idempotent, audit logged.
 */
class KelasBersamaRefundAndLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('xendit.enabled', true);
        config()->set('xendit.secret_key', 'xnd_development_test');
        config()->set('xendit.webhook_token', 'refund-webhook-token');
        config()->set('xendit.base_url', 'https://api.xendit.test');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_scenario_a_tutor_locked_and_quota_met_confirms_without_refund(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 10:00:00', 'Asia/Jakarta'));
        [$class, $tutor] = $this->createClassWithLockedTutor(['minimum_participants' => 2, 'maximum_participants' => 4]);

        // The tutor is locked before any student enrolls (class is visible but
        // "tidak ditawarkan tanpa tutor" is already satisfied).
        $this->assertSame($tutor->id, $class->teacher_id);

        [, $o1] = $this->enrollPaid($class, 'INV-KM-A1');
        [, $o2] = $this->enrollPaid($class, 'INV-KM-A2');

        // A locked tutor is announced in the order snapshot, not the placeholder.
        $this->assertSame($tutor->name, $o1->fresh()->class_details_snapshot['teacher_name']);

        $class->forceFill(['registration_deadline' => now()->subMinute(), 'status' => 'registration_closed'])->save();
        app(CheapClassService::class)->finalizeIfReady($class->fresh());

        $this->assertSame('confirmed', $class->fresh()->status);
        $this->assertSame($tutor->id, $class->fresh()->teacher_id);
        $this->assertSame(0, Refund::query()->whereIn('order_id', [$o1->id, $o2->id])->count());
        $this->assertSame('paid', $o1->fresh()->status);
    }

    public function test_scenario_b_under_quota_cancels_and_credits_wallet_with_valid_hmac(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 10:00:00', 'Asia/Jakarta'));
        [$class] = $this->createClassWithLockedTutor(['minimum_participants' => 2, 'maximum_participants' => 4]);

        // Only 1 of 2 required students enrolls.
        [, $order] = $this->enrollPaid($class, 'INV-KM-B1');

        $class->forceFill(['registration_deadline' => now()->subMinute(), 'status' => 'registration_closed'])->save();
        app(CheapClassService::class)->finalizeIfReady($class->fresh());

        $refund = Refund::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame('cancelled', $class->fresh()->status);
        $this->assertSame('platform', $refund->cost_bearer);
        $this->assertTrue($refund->isUnderQuotaCancellation());

        // Student chooses Saldo BimbelKu -> immediate atomic credit.
        Sanctum::actingAs($order->user);
        $response = $this->postJson("/api/student/refunds/{$refund->id}/destination", [
            'destination_method' => 'bimbelku_balance',
        ], ['Idempotency-Key' => "refund-b-wallet-{$refund->id}"])->assertOk();
        $response->assertJsonPath('refund.status', 'paid');
        $response->assertJsonPath('refund.destination_method', 'bimbelku_balance');

        $this->assertSame('paid', $refund->fresh()->status);
        $this->assertSame('refunded', $order->fresh()->status);

        $txn = CustomerWalletTransaction::query()->where('refund_id', $refund->id)->sole();
        $this->assertSame((float) $refund->amount, (float) $txn->amount);
        $this->assertSame((float) $refund->amount, (float) CustomerWallet::query()->where('user_id', $order->user_id)->value('current_balance'));
        $this->assertTrue(app(WalletLedgerSignature::class)->verify($txn), 'Wallet ledger row must carry a valid HMAC signature.');

        // Receipt/refund PDF is accessible after settlement.
        $this->get("/api/student/orders/{$order->id}/refund-receipt")->assertOk();
    }

    public function test_scenario_c_under_quota_va_external_refund_fails_then_switch_to_wallet(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 10:00:00', 'Asia/Jakarta'));
        [$class] = $this->createClassWithLockedTutor(['minimum_participants' => 2, 'maximum_participants' => 4]);

        // Xendit rejects a Virtual Account payment id for the automated refund.
        Http::fake([
            'https://api.xendit.test/v3/refunds' => Http::response([
                'error_code' => 'INVALID_VALUE_ERROR',
                'message' => 'Payment ID specified in refund request is invalid',
            ], 400),
        ]);

        [, $order] = $this->enrollPaid($class, 'INV-KM-C1', 'py-va-permata-c1');

        // Under-quota cancel, but the refund is left un-settled so the student
        // explicitly chooses the original payment method first. This is the
        // real VA path: the student wants the money back on their VA card.
        $refund = Refund::create([
            'order_id' => $order->id,
            'user_id' => $order->user_id,
            'amount' => 25000,
            'reason' => 'Jumlah peserta terverifikasi belum mencapai kuota minimum.',
            'status' => 'pending',
        ]);
        $order->update(['status' => 'refund_pending']);

        Sanctum::actingAs($order->user);

        // Student selects the original payment method -> external refund fails cleanly.
        $this->postJson("/api/student/refunds/{$refund->id}/destination", [
            'destination_method' => 'xendit_original',
        ], ['Idempotency-Key' => "refund-c-original-{$refund->id}"])->assertOk();

        $refund->refresh();
        $this->assertSame('failed', $refund->status);
        $this->assertSame('FAILED', $refund->gateway_status);
        // Localized Indonesian message, not raw Xendit English.
        $this->assertStringNotContainsString('Payment ID specified', (string) $refund->gateway_failure_message);
        $this->assertStringContainsString('Saldo BimbelKu', (string) $refund->gateway_failure_message);

        // The switch-to-wallet affordance is offered for a terminal failure.
        $sync = $this->postJson("/api/student/refunds/{$refund->id}/sync", [], ['Idempotency-Key' => "refund-c-sync-{$refund->id}"]);
        $sync->assertOk();
        $this->assertTrue($sync->json('refund.can_switch_to_balance'));

        // One click -> wallet credit, refund completed.
        $switch = $this->postJson("/api/student/refunds/{$refund->id}/destination", [
            'destination_method' => 'bimbelku_balance',
        ], ['Idempotency-Key' => "refund-c-switch-{$refund->id}"])->assertOk();
        $switch->assertJsonPath('refund.status', 'paid');

        $this->assertSame(1, CustomerWalletTransaction::query()->where('refund_id', $refund->id)->count());

        // Repeat call must never double-credit.
        $this->postJson("/api/student/refunds/{$refund->id}/destination", [
            'destination_method' => 'bimbelku_balance',
        ], ['Idempotency-Key' => "refund-c-switch-again-{$refund->id}"])->assertStatus(422);
        $this->assertSame(1, CustomerWalletTransaction::query()->where('refund_id', $refund->id)->count());
    }

    public function test_scenario_d_admin_completes_failed_refund_without_502_and_never_double_credits(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 10:00:00', 'Asia/Jakarta'));
        $admin = $this->admin();
        [$class] = $this->createClassWithLockedTutor(['minimum_participants' => 2, 'maximum_participants' => 4]);

        Http::fake([
            'https://api.xendit.test/v3/refunds' => Http::response([
                'error_code' => 'INVALID_VALUE_ERROR',
                'message' => 'Payment ID specified in refund request is invalid',
            ], 400),
        ]);

        [, $order] = $this->enrollPaid($class, 'INV-KM-D1', 'py-va-permata-d1');
        $class->forceFill(['registration_deadline' => now()->subMinute(), 'status' => 'registration_closed'])->save();
        app(CheapClassService::class)->finalizeIfReady($class->fresh());

        $refund = Refund::query()->where('order_id', $order->id)->firstOrFail();
        $refund->forceFill([
            'status' => 'failed',
            'destination_method' => 'xendit_original',
            'destination_selected_at' => now(),
            'gateway_status' => 'FAILED',
            'gateway_failure_code' => 'INVALID_VALUE_ERROR',
            'gateway_failure_message' => 'Payment ID specified in refund request is invalid',
        ])->save();

        Sanctum::actingAs($admin);

        // Reconcile against a still-rejecting provider must never 502.
        $reconcile = $this->postJson("/api/admin/refunds/{$refund->id}/reconcile");
        $this->assertContains($reconcile->status(), [200, 422], 'Reconcile must not return 502.');
        $this->assertNotSame(502, $reconcile->status());
        $this->assertNotEmpty($reconcile->json('message'));

        // Admin settles the failed refund into Saldo BimbelKu in one call.
        $complete = $this->postJson("/api/admin/refunds/{$refund->id}/complete", [
            'destination_method' => 'bimbelku_balance',
            'notes' => 'Refund VA diselesaikan ke saldo.',
        ], ['Idempotency-Key' => "refund-d-complete-{$refund->id}"]);
        $this->assertSame(200, $complete->status(), 'Admin complete must never return 502 Bad Gateway.');
        $complete->assertJsonPath('message', 'Refund gagal sudah dipindahkan ke Saldo BimbelKu.');

        $this->assertSame('paid', $refund->fresh()->status);
        $this->assertSame('bimbelku_balance', $refund->fresh()->destination_method);
        $this->assertSame(1, CustomerWalletTransaction::query()->where('refund_id', $refund->id)->count());
        $this->assertSame((float) $refund->amount, (float) CustomerWallet::query()->where('user_id', $order->user_id)->value('current_balance'));

        $txn = CustomerWalletTransaction::query()->where('refund_id', $refund->id)->sole();
        $this->assertTrue(app(WalletLedgerSignature::class)->verify($txn));

        // Repeating with a different idempotency key must not credit twice.
        $this->postJson("/api/admin/refunds/{$refund->id}/complete", [
            'destination_method' => 'bimbelku_balance',
        ], ['Idempotency-Key' => "refund-d-complete-again-{$refund->id}"]);
        $this->assertSame(1, CustomerWalletTransaction::query()->where('refund_id', $refund->id)->count());
        $this->assertSame((float) $refund->amount, (float) CustomerWallet::query()->where('user_id', $order->user_id)->value('current_balance'));
    }

    public function test_32_channel_xendit_capability_matrix_and_refund_guard_never_call_xendit_when_unsupported(): void
    {
        $fullAndPartialAutoRefundChannels = [
            'CARDS',
            'SHOPEEPAY',
            'GOPAY',
            'GOPAY_RECURRING',
            'DANA',
            'JENIUSPAY',
            'AKULAKU',
            'ATOME',
            'INDODANA',
            'KREDIVO',
        ];
        foreach ($fullAndPartialAutoRefundChannels as $channel) {
            $this->assertTrue(
                XenditPaymentChannel::supportsAutoRefund($channel),
                "Expected supportsAutoRefund=true for {$channel}"
            );
            $this->assertTrue(
                XenditPaymentChannel::supportsPartialAutoRefund($channel),
                "Expected supportsPartialAutoRefund=true for {$channel}"
            );
            $note = (string) XenditPaymentChannel::refundPolicyNote($channel, 'xendit');
            $this->assertStringContainsString('auto-refund', $note);
            $this->assertStringNotContainsString('sekali bayar', $note);
            $this->assertStringNotContainsString('transfer manual Admin', $note);
        }

        $fullOnlyAutoRefundChannels = [
            'QRIS',
            'LINKAJA',
            'BRI_DIRECT_DEBIT',
        ];
        foreach ($fullOnlyAutoRefundChannels as $channel) {
            $this->assertTrue(
                XenditPaymentChannel::supportsAutoRefund($channel),
                "Expected supportsAutoRefund=true for {$channel}"
            );
            $this->assertFalse(
                XenditPaymentChannel::supportsPartialAutoRefund($channel),
                "Expected supportsPartialAutoRefund=false for full-only channel {$channel}"
            );
        }

        $nonAutoRefundChannels = [
            // 13 Virtual Accounts
            'BCA_VIRTUAL_ACCOUNT',
            'MANDIRI_VIRTUAL_ACCOUNT',
            'BNI_VIRTUAL_ACCOUNT',
            'BRI_VIRTUAL_ACCOUNT',
            'PERMATA_VIRTUAL_ACCOUNT',
            'BSI_VIRTUAL_ACCOUNT',
            'CIMB_VIRTUAL_ACCOUNT',
            'BNC_VIRTUAL_ACCOUNT',
            'BJB_VIRTUAL_ACCOUNT',
            'BSS_VIRTUAL_ACCOUNT',
            'HANA_VIRTUAL_ACCOUNT',
            'MUAMALAT_VIRTUAL_ACCOUNT',
            'INA_VIRTUAL_ACCOUNT',
            // Direct Debit Mandiri (must never be confused with BRI_DIRECT_DEBIT or CARDS)
            'DD_MANDIRI',
            'DC_MANDIRI',
            'MANDIRI_DIRECT_DEBIT',
            'Direct Debit Mandiri',
            // 2 Retail / OTC
            'ALFAMART',
            'INDOMARET',
            // 3 Non-refundable / CIT-only e-Wallets
            'NEXCASH',
            'ASTRAPAY',
            'OVO',
            // Display alias & fail-safe null/unknown
            'Xendit (Virtual Account Permata)',
            null,
            'UNKNOWN_FUTURE_CHANNEL',
        ];
        foreach ($nonAutoRefundChannels as $channel) {
            $this->assertFalse(
                XenditPaymentChannel::supportsAutoRefund($channel),
                'Expected supportsAutoRefund=false for '.var_export($channel, true)
            );
            $this->assertFalse(
                XenditPaymentChannel::supportsPartialAutoRefund($channel),
                'Expected supportsPartialAutoRefund=false for '.var_export($channel, true)
            );
            $note = (string) XenditPaymentChannel::refundPolicyNote($channel, 'xendit');
            $this->assertNotEmpty($note);
            $this->assertStringContainsString('Saldo BimbelKu', $note);
            $this->assertStringNotContainsString('sekali bayar', $note);
            $this->assertStringNotContainsString('transfer manual Admin', $note);
        }
        $this->assertSame('Xendit (Direct Debit Mandiri)', XenditPaymentChannel::label('DD_MANDIRI'));
        $this->assertSame('Xendit (Direct Debit Mandiri)', XenditPaymentChannel::label('Direct Debit Mandiri'));
        $this->assertSame('Xendit (Direct Debit BRI)', XenditPaymentChannel::label('BRI_DIRECT_DEBIT'));
        $this->assertSame('Xendit (NexCash)', XenditPaymentChannel::label('NEXCASH'));
        $this->assertSame('Xendit (Virtual Account Permata)', XenditPaymentChannel::label('Xendit (Virtual Account Permata)'));

        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Jakarta'));
        [$class] = $this->createClassWithLockedTutor(['minimum_participants' => 2, 'maximum_participants' => 4]);

        foreach (['PERMATA_VIRTUAL_ACCOUNT', 'BJB_VIRTUAL_ACCOUNT', 'HANA_VIRTUAL_ACCOUNT', 'DD_MANDIRI', 'ALFAMART', 'INDOMARET', 'NEXCASH', 'ASTRAPAY', 'OVO'] as $idx => $channel) {
            Http::fake();
            [, $order] = $this->enrollPaid($class, "INV-KM-GUARD-{$idx}", "py-guard-{$idx}");
            $order->forceFill(['gateway_channel_code' => $channel])->save();
            $refund = Refund::create([
                'order_id' => $order->id,
                'user_id' => $order->user_id,
                'amount' => 25000,
                'reason' => 'Jumlah peserta terverifikasi belum mencapai kuota minimum.',
                'status' => 'pending',
            ]);
            $order->update(['status' => 'refund_pending']);

            $presented = RefundStatusPresenter::present($refund->fresh('order'));
            $this->assertFalse($presented['supports_auto_refund']);
            $this->assertStringContainsString('Saldo BimbelKu', (string) $presented['refund_policy_note']);

            Sanctum::actingAs($order->user);
            $res = $this->postJson("/api/student/refunds/{$refund->id}/destination", [
                'destination_method' => 'xendit_original',
            ], ['Idempotency-Key' => "guard-test-{$idx}-{$refund->id}"])->assertOk();

            $res->assertJsonPath('refund.status', 'failed');
            $res->assertJsonPath('refund.supports_auto_refund', false);
            $this->assertSame('CHANNEL_AUTO_REFUND_UNSUPPORTED', $refund->fresh()->gateway_failure_code);

            // Critical invariant: Xendit /v3/refunds must NEVER be called.
            Http::assertNothingSent();
        }

        // Full-only channels (QRIS, LINKAJA, BRI_DIRECT_DEBIT) block partial auto-refunds cleanly.
        foreach ($fullOnlyAutoRefundChannels as $idx => $channel) {
            Http::fake();
            [, $order] = $this->enrollPaid($class, "INV-KM-PARTIAL-{$idx}", "py-partial-{$idx}");
            $order->forceFill([
                'gateway_channel_code' => $channel,
                'external_received_amount' => 25000,
            ])->save();
            $partialRefund = Refund::create([
                'order_id' => $order->id,
                'user_id' => $order->user_id,
                'amount' => 10000,
                'wallet_refund_amount' => 0,
                'external_refund_amount' => 10000,
                'reason' => 'Jumlah peserta terverifikasi belum mencapai kuota minimum.',
                'status' => 'pending',
            ]);

            Sanctum::actingAs($order->user);
            $res = $this->postJson("/api/student/refunds/{$partialRefund->id}/destination", [
                'destination_method' => 'xendit_original',
            ], ['Idempotency-Key' => "partial-guard-{$idx}-{$partialRefund->id}"])->assertOk();

            $res->assertJsonPath('refund.status', 'failed');
            $this->assertSame('PARTIAL_AUTO_REFUND_UNSUPPORTED', $partialRefund->fresh()->gateway_failure_code);
            Http::assertNothingSent();
        }
    }

    public function test_receipt_api_and_nota_refund_pdf_render_destination_breakdown_and_wib_for_settled_va_wallet_refund(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 11:30:00', 'Asia/Jakarta'));
        [$class, $tutor] = $this->createClassWithLockedTutor(['minimum_participants' => 2, 'maximum_participants' => 4]);

        [, $order] = $this->enrollPaid($class, 'INV-KM-RCPT-VA-01', 'py-va-permata-rcpt');
        $order->forceFill([
            'gateway_channel_code' => 'PERMATA_VIRTUAL_ACCOUNT',
            'gateway_paid_at' => Carbon::parse('2026-12-07 09:15:00', 'Asia/Jakarta'),
            'class_details_snapshot' => [
                'kind' => 'cheap_class',
                'subject' => 'Matematika',
                'teacher_name' => 'Tutor diumumkan setelah kelas dikonfirmasi',
                'start_at' => $class->starts_at->toIso8601String(),
            ],
        ])->save();

        $class->forceFill(['registration_deadline' => now()->subMinute(), 'status' => 'registration_closed'])->save();
        app(CheapClassService::class)->finalizeIfReady($class->fresh());

        $refund = Refund::query()->where('order_id', $order->id)->firstOrFail();

        // Origin tender remains frozen at 0 wallet / 25000 external.
        $this->assertSame(0.0, $refund->tenderBreakdown()['wallet_funded_amount']);
        $this->assertSame(25000.0, $refund->tenderBreakdown()['external_funded_amount']);

        Sanctum::actingAs($order->user);
        $this->postJson("/api/student/refunds/{$refund->id}/destination", [
            'destination_method' => 'bimbelku_balance',
        ], ['Idempotency-Key' => "rcpt-va-wallet-{$refund->id}"])->assertOk();

        $refund->refresh()->load('walletTransaction');
        $this->assertSame('paid', $refund->status);

        // tenderBreakdown() stays frozen, while destinationBreakdown() reflects wallet settlement.
        $this->assertSame(0.0, $refund->tenderBreakdown()['wallet_funded_amount']);
        $this->assertSame(25000.0, $refund->tenderBreakdown()['external_funded_amount']);
        $this->assertSame(25000.0, $refund->destinationBreakdown()['wallet_settled_amount']);
        $this->assertSame(0.0, $refund->destinationBreakdown()['external_settled_amount']);

        $row = collect($this->getJson('/api/orders')->assertOk()->json('data'))->firstWhere('id', $order->id);
        $this->assertNotNull($row);
        $this->assertFalse((bool) $row['supports_auto_refund']);
        $this->assertSame('Xendit (Virtual Account Permata)', $row['payment_channel_label']);
        $this->assertStringContainsString('Virtual Account Permata', (string) $row['refund_policy_note']);
        $this->assertSame($tutor->name, $row['tutor_name']);
        $this->assertSame('REFUND SELESAI', $row['refund_summary']['refund_status_label']);
        $this->assertSame(25000.0, (float) $row['refund_summary']['total_wallet_refunded_amount']);
        $this->assertSame(0.0, (float) $row['refund_summary']['total_external_refunded_amount']);

        $pdf = $this->get("/api/student/orders/{$order->id}/refund-receipt")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        $controller = app(\App\Http\Controllers\Api\OrderController::class);
        $method = new \ReflectionMethod($controller, 'buildRefundReceiptPresentation');
        $method->setAccessible(true);
        $presentation = $method->invoke(
            $controller,
            $order->fresh(['learningPackage.plan', 'cheapClassEnrollment.cheapClass.teacher']),
            collect([$refund->fresh('walletTransaction')]),
            'PERMATA_VIRTUAL_ACCOUNT'
        );

        $html = view('reports.refund-receipt', [
            'order' => $order,
            'student' => $order->user,
            'receipt' => $presentation,
            'generatedAt' => now()->timezone('Asia/Jakarta'),
        ])->render();

        $this->assertStringContainsString('REFUND SELESAI', $html);
        $this->assertStringContainsString('Xendit (Virtual Account Permata)', $html);
        $this->assertStringContainsString('Dikembalikan ke Saldo BimbelKu', $html);
        $this->assertStringNotContainsString('Dikembalikan ke metode pembayaran asal', $html);
        $this->assertStringContainsString('07 Dec 2026, 11:30 WIB', $html);
        $this->assertStringContainsString($tutor->name, $html);
        $this->assertStringNotContainsString('Tutor diumumkan setelah kelas dikonfirmasi', $html);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'status' => 'active']);
    }

    public function test_cancelled_class_student_payload_preserves_refunded_participant_count_and_marks_sessions_cancelled(): void
    {
        [$class] = $this->createClassWithLockedTutor(['session_count' => 2]);
        [$enrollment, $order] = $this->enrollPaid($class, 'INV-CANCELLED-HIST-1');

        $class->update(['status' => 'cancelled', 'cancellation_reason' => 'Jumlah peserta minimum tidak terpenuhi.']);
        $enrollment->update(['status' => 'refunded']);
        $order->update(['status' => 'refunded']);

        $student = User::findOrFail($enrollment->student_id);

        $this->actingAs($student)
            ->getJson('/api/student/cheap-classes')
            ->assertOk()
            ->assertJsonPath('0.id', $class->id)
            ->assertJsonPath('0.status', 'cancelled')
            ->assertJsonPath('0.occupied_seat_count', 0)
            ->assertJsonPath('0.confirmed_participant_count', 0)
            ->assertJsonPath('0.refunded_participant_count', 1)
            ->assertJsonPath('0.sessions.0.status', 'cancelled')
            ->assertJsonPath('0.sessions.1.status', 'cancelled');

        $this->actingAs($student)
            ->getJson("/api/student/cheap-classes/{$class->id}")
            ->assertOk()
            ->assertJsonPath('refunded_participant_count', 1)
            ->assertJsonPath('sessions.0.status', 'cancelled');
    }

    /**
     * Create a real Kelas Bersama package through the service so the tutor is
     * locked by the same code path production uses.
     *
     * @return array{0:CheapClass,1:User}
     */
    private function createClassWithLockedTutor(array $overrides = []): array
    {
        $subject = CurriculumSubject::create([
            'name' => 'Matematika',
            'normalized_name' => 'matematika',
            'education_levels' => ['SD'],
            'grades' => ['Kelas 6'],
            'is_active' => true,
        ]);
        $chapter = CurriculumChapter::create([
            'curriculum_subject_id' => $subject->id,
            'education_level' => 'SD',
            'grade' => 'Kelas 6',
            'title' => 'Pecahan',
            'normalized_title' => 'pecahan',
            'is_active' => true,
        ]);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'name' => 'Rina Kartika']);
        $profile = tap(TeacherProfile::create([
            'user_id' => $teacher->id,
            'is_accepting_requests' => true,
        ]), fn ($profile) => $profile->forceFill(['verified_at' => now()])->save());
        TeacherSubject::create([
            'teacher_profile_id' => $profile->id,
            'curriculum_subject_id' => $subject->id,
            'name' => 'Matematika',
            'levels' => ['SD'],
            'is_active' => true,
            'is_online' => true,
            'is_group_active' => true,
        ]);
        $firstSession = now()->addDays(4)->setTime(10, 0);
        $day = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'][$firstSession->dayOfWeekIso];
        TeacherAvailability::create([
            'user_id' => $teacher->id,
            'day' => $day,
            'slots' => [['start_time' => '10:00', 'end_time' => '11:00']],
            'is_active' => true,
        ]);

        $result = app(CheapClassService::class)->createPackage(array_merge([
            'curriculum_subject_id' => $subject->id,
            'curriculum_chapter_id' => $chapter->id,
            'subject_name' => 'Matematika',
            'education_level' => 'SD',
            'grade' => 'Kelas 6',
            'chapter' => 'Pecahan',
            'first_session_date' => $firstSession->toDateString(),
            'start_time' => '10:00',
            'duration_minutes' => 60,
            'session_count' => 4,
            'price_per_session' => 25000,
            'custom_price_per_student' => 75000,
            'price_per_student' => 25000,
            'minimum_participants' => 2,
            'maximum_participants' => 4,
            'registration_window_hours' => 168,
            'registration_closes_before_minutes' => 60,
            'payment_window_minutes' => 60,
        ], $overrides));

        return [$result['class'], $result['teacher']];
    }

    /** @return array{0:CheapClassEnrollment,1:Order} */
    private function enrollPaid(CheapClass $class, string $invoice, string $gatewayPaymentId = 'py-test'): array
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $enrollment = CheapClassEnrollment::create([
            'cheap_class_id' => $class->id,
            'student_id' => $student->id,
            'amount' => 25000,
            'status' => 'confirmed',
            'confirmed_at' => now(),
            'seat_expires_at' => now()->addHour(),
        ]);
        $order = Order::create([
            'user_id' => $student->id,
            'order_id' => $invoice,
            'cheap_class_enrollment_id' => $enrollment->id,
            'amount' => 25000,
            'subtotal_amount' => 25000,
            'discount_amount' => 0,
            'status' => 'paid',
            'gateway_payment_request_id' => 'pr-'.$gatewayPaymentId,
            'gateway_payment_id' => $gatewayPaymentId,
            'class_details_snapshot' => [
                'kind' => 'cheap_class',
                'subject' => 'Matematika',
                'teacher_name' => $class->teacher?->name ?: 'Tutor diumumkan setelah kelas dikonfirmasi',
                'start_at' => $class->starts_at->toIso8601String(),
            ],
        ]);
        $order->forceFill(['payment_provider' => 'xendit'])->save();

        return [$enrollment, $order];
    }
}
