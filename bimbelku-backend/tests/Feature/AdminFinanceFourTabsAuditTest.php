<?php

namespace Tests\Feature;

use App\Models\BookingRequest;
use App\Models\CustomerWalletTransaction;
use App\Models\FinancialJournal;
use App\Models\LearningPackage;
use App\Models\Order;
use App\Models\PackagePlan;
use App\Models\PackageSubject;
use App\Models\Payout;
use App\Models\Refund;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\CustomerWalletService;
use App\Services\FinancialLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminFinanceFourTabsAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_payments_tab_displays_xendit_paid_partially_refunded_and_expired_accurately(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'admin_type' => 'super_admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active', 'name' => 'Budi Santoso']);

        $paidXendit = tap(new Order(), function (Order $order) use ($student): void {
            $order->forceFill([
                'user_id' => $student->id,
                'order_id' => 'PKG-PAID-XENDIT-1',
                'amount' => 150000,
                'wallet_applied_amount' => 0,
                'external_received_amount' => 150000,
                'status' => 'paid',
                'payment_provider' => 'xendit',
                'gateway_channel_code' => 'GOPAY',
                'gateway_session_id' => 'ps-paid-gopay-1',
                'gateway_payment_request_id' => 'pr-paid-gopay-1',
                'gateway_payment_id' => 'py-paid-gopay-1',
                'gateway_paid_at' => now()->subHour(),
            ])->save();
        });

        tap(new Order(), function (Order $order) use ($student): void {
            $order->forceFill([
                'user_id' => $student->id,
                'order_id' => 'PKG-PARTIAL-REFUND-1',
                'amount' => 200000,
                'wallet_applied_amount' => 50000,
                'external_received_amount' => 150000,
                'status' => 'partially_refunded',
                'payment_provider' => 'wallet_plus_xendit',
                'gateway_channel_code' => 'DANA',
                'gateway_session_id' => 'ps-partial-dana-1',
                'gateway_payment_id' => 'py-partial-dana-1',
                'gateway_paid_at' => now()->subHours(2),
            ])->save();
        });

        // Expired & cancelled Xendit orders appear in history cleanly, but NEVER inflate accepted_30_days KPI.
        tap(new Order(), function (Order $order) use ($student): void {
            $order->forceFill([
                'user_id' => $student->id,
                'order_id' => 'PKG-EXPIRED-XENDIT-1',
                'amount' => 160000,
                'wallet_applied_amount' => 0,
                'external_received_amount' => 0,
                'status' => 'expired',
                'payment_provider' => 'xendit',
                'gateway_session_id' => 'ps-expired-1',
                'gateway_reference_id' => 'PKG-EXPIRED-XENDIT-1',
                'gateway_status' => 'EXPIRED',
                'gateway_expires_at' => now()->subMinutes(5),
            ])->save();
        });

        Sanctum::actingAs($admin);
        $response = $this->getJson('/api/admin/finance/payments')->assertOk();

        // accepted_30_days sums only paid (150,000) + partially_refunded external (150,000) = 300,000; excludes 160,000 expired.
        $response->assertJsonPath('summary.pending_count', 0);
        $response->assertJsonPath('summary.accepted_30_days', 300000);

        $history = collect($response->json('history'))->keyBy('order_id');
        $this->assertTrue($history->has('PKG-PAID-XENDIT-1'));
        $this->assertTrue($history->has('PKG-PARTIAL-REFUND-1'));
        $this->assertTrue($history->has('PKG-EXPIRED-XENDIT-1'));

        $paidRow = $history->get('PKG-PAID-XENDIT-1');
        $this->assertSame(150000, $paidRow['display_amount']);
        $this->assertSame(150000, $paidRow['external_paid_amount']);
        $this->assertSame('Xendit (GoPay)', $paidRow['payment_channel_label']);
        $this->assertSame('py-paid-gopay-1', $paidRow['gateway_payment_id']);
        $this->assertSame('ps-paid-gopay-1', $paidRow['gateway_session_id']);

        $partialRow = $history->get('PKG-PARTIAL-REFUND-1');
        $this->assertSame(150000, $partialRow['display_amount']);
        $this->assertSame('Saldo BimbelKu + Xendit (DANA)', $partialRow['payment_channel_label']);

        $expiredRow = $history->get('PKG-EXPIRED-XENDIT-1');
        $this->assertSame(160000, $expiredRow['display_amount']);
        $this->assertSame(0, $expiredRow['external_paid_amount']);
        $this->assertSame('Xendit (Belum dipilih sebelum kedaluwarsa)', $expiredRow['payment_channel_label']);

        // Searching by Xendit session ID locates the paid order directly.
        $search = $this->getJson('/api/admin/finance/payments?search='.$paidXendit->gateway_session_id)->assertOk();
        $this->assertCount(1, $search->json('history'));
        $this->assertSame('PKG-PAID-XENDIT-1', $search->json('history.0.order_id'));
    }

    public function test_admin_refunds_tab_exposes_refund_code_channel_label_and_destination_filter(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'admin_type' => 'super_admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);

        $order = tap(new Order(), function (Order $order) use ($student): void {
            $order->forceFill([
                'user_id' => $student->id,
                'order_id' => 'PKG-RFD-AUDIT-1',
                'amount' => 120000,
                'wallet_applied_amount' => 0,
                'external_received_amount' => 120000,
                'status' => 'partially_refunded',
                'payment_provider' => 'xendit',
                'gateway_channel_code' => 'QRIS',
            ])->save();
        });

        $refundWallet = tap(new Refund(), function (Refund $refund) use ($order, $student): void {
            $refund->forceFill([
                'order_id' => $order->id,
                'user_id' => $student->id,
                'amount' => 60000,
                'reason' => 'Sisa sesi paket',
                'status' => 'pending',
                'destination_method' => 'bimbelku_balance',
                'destination_selected_at' => now(),
                'destination_selection_version' => 1,
            ])->save();
        });

        $refundOriginal = tap(new Refund(), function (Refund $refund) use ($order, $student): void {
            $refund->forceFill([
                'order_id' => $order->id,
                'user_id' => $student->id,
                'amount' => 60000,
                'reason' => 'Uji filter metode asal',
                'status' => 'pending',
                'destination_method' => 'xendit_original',
                'destination_selected_at' => now(),
                'destination_selection_version' => 1,
            ])->save();
        });

        Sanctum::actingAs($admin);
        $filtered = $this->getJson('/api/admin/finance/refunds?destination=bimbelku_balance&search='.$refundWallet->refund_code)
            ->assertOk();

        $this->assertCount(1, $filtered->json('pending'));
        $item = $filtered->json('pending.0');
        $this->assertSame($refundWallet->refund_code, $item['refund_code']);
        $this->assertSame('Xendit (QRIS)', $item['payment_channel_label']);
        $this->assertTrue($item['is_partial_refund']);
        $this->assertNotSame($refundOriginal->id, $item['id']);
    }

    public function test_admin_report_recovers_orphan_refund_users_lists_all_events_and_verifies_ledger_balance(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'admin_type' => 'super_admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active', 'name' => 'Rani Lestari', 'email' => 'rani@example.test']);

        $order = tap(new Order(), function (Order $order) use ($student): void {
            $order->forceFill([
                'user_id' => $student->id,
                'order_id' => 'INV-ORPHAN-REP-1',
                'amount' => 45000,
                'status' => 'refunded',
                'payment_provider' => 'xendit',
                'gateway_channel_code' => 'GOPAY',
            ])->save();
        });
        $refund = tap(new Refund(), function (Refund $refund) use ($order, $student): void {
            $refund->forceFill([
                'order_id' => $order->id,
                'user_id' => $student->id,
                'amount' => 45000,
                'reason' => 'Orphan recovery check',
                'status' => 'pending',
                'destination_method' => 'bimbelku_balance',
                'destination_selected_at' => now(),
            ])->save();
        });

        $walletTxn = app(CustomerWalletService::class)->creditRefund($refund, $student->id);
        $refund->forceFill(['status' => 'paid', 'processed_at' => now()])->save();
        app(FinancialLedgerService::class)->recordRefundCreditedToWallet($refund->fresh());

        // Simulate a historical deleted refund row where ON DELETE SET NULL cleared refund_id on wallet txn
        // while keeping reference_type='refund', reference_id, event_key, and the immutable financial_journal.
        DB::table('customer_wallet_transactions')->where('id', $walletTxn->id)->update(['refund_id' => null]);
        DB::table('refunds')->where('id', $refund->id)->delete();

        $journalHashBefore = FinancialJournal::query()->where('reference_id', $refund->id)->value('entry_hash');

        Sanctum::actingAs($admin);
        $report = $this->getJson('/api/admin/finance/report?event_type=refund_wallet_credited')->assertOk();

        $report->assertJsonPath('data.0.user_name', 'Rani Lestari');
        $report->assertJsonPath('data.0.user_email', 'rani@example.test');
        $report->assertJsonPath('data.0.payment_channel', 'Saldo BimbelKu');
        $report->assertJsonPath('filtered_summary.total_debit', 45000);
        $report->assertJsonPath('filtered_summary.total_credit', 45000);
        $report->assertJsonPath('filtered_summary.is_balanced', true);
        $report->assertJsonPath('ledger_balance.is_balanced', true);

        // Full event_types list includes event types even when zero rows exist in DB yet.
        $this->assertContains('overpayment_wallet_credit', $report->json('event_types'));
        $this->assertContains('payout_reversed', $report->json('event_types'));

        // Journal row hash never mutated and wallet tx still exists.
        $this->assertSame($journalHashBefore, FinancialJournal::query()->where('reference_id', $refund->id)->value('entry_hash'));
        $this->assertDatabaseHas('customer_wallet_transactions', ['id' => $walletTxn->id]);

        // PDF & Excel exports succeed with balance metadata intact.
        $this->get('/api/admin/finance/report.pdf')->assertOk();
        $this->get('/api/admin/finance/report.xlsx')->assertOk();
    }

    public function test_admin_payouts_tab_masks_account_numbers_exposes_wd_code_and_separates_pending_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'admin_type' => 'super_admin', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'name' => 'Tutor Nadia']);
        TeacherProfile::create([
            'user_id' => $teacher->id,
            'location' => 'Yogyakarta',
            'bank_name' => 'Bank BCA',
            'account_name' => 'Tutor Nadia',
            'account_number' => '1234567890',
            'payout_channel_code' => 'ID_BCA',
        ]);

        $pendingPayout = Payout::create([
            'user_id' => $teacher->id,
            'amount' => 160000,
            'period' => 'Des 2026',
            'total_classes' => 2,
            'status' => 'processing',
            'bank_name' => 'Bank BCA',
            'account_name' => 'Tutor Nadia',
            'account_number' => '1234567890',
            'payout_channel_code' => 'ID_BCA',
            'gateway_payout_id' => 'po-pending-1',
            'gateway_reference_id' => 'BKU-PO-0001',
            'gateway_status' => 'ACCEPTED',
        ]);

        $completedPayout = Payout::create([
            'user_id' => $teacher->id,
            'amount' => 240000,
            'period' => 'Nov 2026',
            'total_classes' => 3,
            'status' => 'completed',
            'processed_at' => now()->subDays(2),
            'bank_name' => 'Bank Mandiri',
            'account_name' => 'Tutor Nadia',
            'account_number' => '9876543210',
            'payout_channel_code' => 'ID_MANDIRI',
            'gateway_payout_id' => 'po-done-1',
            'gateway_reference_id' => 'BKU-PO-0002',
            'gateway_status' => 'SUCCEEDED',
        ]);

        Sanctum::actingAs($admin);
        $response = $this->getJson('/api/admin/finance')->assertOk();

        // Raw account numbers must never leak in the response payload.
        $rawBody = $response->getContent();
        $this->assertStringNotContainsString('1234567890', $rawBody);
        $this->assertStringNotContainsString('9876543210', $rawBody);

        $this->assertCount(1, $response->json('pending'));
        $this->assertCount(1, $response->json('history'));

        $expectedPendingCode = 'WD-'.str_pad((string) $pendingPayout->id, 8, '0', STR_PAD_LEFT);
        $expectedCompletedCode = 'WD-'.str_pad((string) $completedPayout->id, 8, '0', STR_PAD_LEFT);

        $response->assertJsonPath('pending.0.payoutCode', $expectedPendingCode);
        $response->assertJsonPath('pending.0.maskedAccountNumber', '•••• 7890');
        $response->assertJsonPath('pending.0.gatewayPayoutId', 'po-pending-1');

        $response->assertJsonPath('history.0.payoutCode', $expectedCompletedCode);
        $response->assertJsonPath('history.0.maskedAccountNumber', '•••• 3210');
        $response->assertJsonPath('history.0.gatewayPayoutId', 'po-done-1');
    }

    public function test_expired_student_order_separates_invoice_from_xendit_session_reference(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $plan = PackagePlan::create([
            'name' => 'Bulanan Dasar',
            'slug' => 'bulanan-dasar-audit',
            'session_count' => 4,
            'validity_days' => 30,
            'maximum_subjects' => 1,
            'is_active' => true,
        ]);
        $package = LearningPackage::create([
            'student_id' => $student->id,
            'package_plan_id' => $plan->id,
            'package_code' => 'BKU-EXPIRED-1',
            'education_level' => 'SMP',
            'grade' => 'Kelas 8',
            'learning_mode' => 'online',
            'duration_hours' => 1,
            'status' => 'payment_expired',
            'total_sessions' => 4,
            'subtotal_amount' => 160000,
            'discount_amount' => 0,
            'total_amount' => 160000,
            'payment_due_at' => null,
        ]);
        PackageSubject::create([
            'learning_package_id' => $package->id,
            'subject_name' => 'Matematika',
            'allocated_sessions' => 4,
            'unit_price' => 40000,
            'subtotal_amount' => 160000,
            'status' => 'payment_expired',
        ]);

        tap(new Order(), function (Order $order) use ($student, $package): void {
            $order->forceFill([
                'user_id' => $student->id,
                'learning_package_id' => $package->id,
                'order_id' => 'PKG-20261207130515-34-68',
                'amount' => 160000,
                'status' => 'expired',
                'payment_provider' => 'xendit',
                'gateway_channel_code' => null,
                'gateway_reference_id' => 'PKG-20261207130515-34-68',
                'gateway_session_id' => 'ps-6b164cba1454799c938d3905',
                'gateway_status' => 'EXPIRED',
                'gateway_expires_at' => now()->subMinute(),
                'class_details_snapshot' => [
                    'subject' => 'Matematika',
                    'teacher_name' => 'Dicari setelah pembayaran',
                    'method' => 'online',
                ],
            ])->save();
        });

        Sanctum::actingAs($student);
        $list = $this->getJson('/api/orders')->assertOk();
        $row = collect($list->json('data'))->firstWhere('order_id', 'PKG-20261207130515-34-68');

        $this->assertNotNull($row);
        $this->assertSame('ps-6b164cba1454799c938d3905', $row['xendit_reference']);
        $this->assertSame('Xendit (Belum dipilih sebelum kedaluwarsa)', $row['payment_channel_label']);
        $this->assertNotEmpty($row['gateway_expires_at']);
        $this->assertFalse($row['receipt_eligible']);
    }
}
