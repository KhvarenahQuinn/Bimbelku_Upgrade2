<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AdminController;
use App\Models\BookingRequest;
use App\Models\CustomerWallet;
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
use Illuminate\Support\Facades\Http;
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

    public function test_admin_report_filters_compound_debit_sum_validates_ranges_searches_cross_entities_and_decorates_wallet(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'admin_type' => 'super_admin', 'status' => 'active']);
        $student = User::factory()->create([
            'role' => 'student',
            'status' => 'active',
            'name' => 'Siti Rahmawati',
            'email' => 'siti.rahmawati@example.test',
        ]);
        $teacher = User::factory()->create([
            'role' => 'teacher',
            'status' => 'active',
            'name' => 'Tutor Hendra',
            'email' => 'hendra.tutor@example.test',
        ]);

        // Compound multi-debit order: Rp 100.000 wallet + Rp 200.000 Xendit = Rp 300.000 total_debit.
        $order = tap(new Order(), function (Order $order) use ($student): void {
            $order->forceFill([
                'user_id' => $student->id,
                'order_id' => 'PKG-COMPOUND-300K',
                'amount' => 300000,
                'wallet_applied_amount' => 100000,
                'external_received_amount' => 200000,
                'status' => 'paid',
                'payment_provider' => 'wallet_plus_xendit',
                'gateway_channel_code' => 'QRIS',
                'provider_reference' => 'PROV-REF-COMP-1',
            ])->save();
        });
        $ledger = app(FinancialLedgerService::class);
        $ledger->recordPaymentReceived($order);

        $refund = tap(new Refund(), function (Refund $refund) use ($order, $student): void {
            $refund->forceFill([
                'order_id' => $order->id,
                'user_id' => $student->id,
                'amount' => 80000,
                'reason' => 'Refund parsial uji pencarian',
                'status' => 'pending',
                'destination_method' => 'xendit_original',
                'destination_selected_at' => now(),
                'gateway_refund_id' => 'rfd-xendit-search-99',
                'gateway_reference_id' => 'gw-ref-search-99',
            ])->save();
        });
        $ledger->recordRefundQueued($refund);

        $payout = Payout::create([
            'user_id' => $teacher->id,
            'amount' => 120000,
            'period' => 'Des 2026',
            'total_classes' => 2,
            'status' => 'completed',
            'processed_at' => now(),
            'gateway_payout_id' => 'po-xendit-search-77',
            'gateway_reference_id' => 'BKU-PO-SEARCH-77',
        ]);
        $ledger->recordPayout($payout);

        $wallet = tap(new CustomerWallet(), function (CustomerWallet $wallet) use ($student): void {
            $wallet->forceFill([
                'user_id' => $student->id,
                'current_balance' => 25000,
                'reserved_balance' => 0,
            ])->save();
        });
        $ledger->record(
            'wallet:'.$wallet->id.':legacy_credit',
            'wallet_credited',
            CustomerWallet::class,
            $wallet->id,
            'Kredit saldo legacy uji dekorasi',
            [
                ['account' => 'platform_cash', 'side' => 'debit', 'amount' => 25000],
                ['account' => 'customer_wallet_liability', 'side' => 'credit', 'amount' => 25000],
            ]
        );

        Sanctum::actingAs($admin);

        // Compound debit SUM(debit)=300.000 must match min_amount=250000 and be excluded by max_amount=250000.
        $minRes = $this->getJson('/api/admin/finance/report?min_amount=250000&sort=amount_desc')->assertOk();
        $this->assertSame(1, $minRes->json('meta.total'));
        $this->assertSame('payment_received', $minRes->json('data.0.event_type'));

        $maxRes = $this->getJson('/api/admin/finance/report?max_amount=250000')->assertOk();
        $this->assertNotContains('payment_received', collect($maxRes->json('data'))->pluck('event_type')->all());

        // Inverted amount range must fail validation with 422.
        $this->getJson('/api/admin/finance/report?min_amount=500000&max_amount=100000')->assertStatus(422);

        // Empty date_from with date_to must succeed cleanly.
        $this->getJson('/api/admin/finance/report?date_from=&date_to='.now()->timezone('Asia/Jakarta')->format('Y-m-d'))
            ->assertOk();

        // Cross-entity searches: user email, provider_reference, refund gateway_refund_id, payout WD code.
        $this->getJson('/api/admin/finance/report?q=siti.rahmawati@example.test')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);
        $this->getJson('/api/admin/finance/report?q=PROV-REF-COMP-1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
        $this->getJson('/api/admin/finance/report?q=rfd-xendit-search-99')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
        $wdCode = 'WD-'.str_pad((string) $payout->id, 8, '0', STR_PAD_LEFT);
        $this->getJson('/api/admin/finance/report?q='.$wdCode)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.event_type', 'payout_completed');

        // CustomerWallet row is decorated with student identity and Saldo BimbelKu label.
        $walletReport = $this->getJson('/api/admin/finance/report?event_type=wallet_credited')->assertOk();
        $walletReport->assertJsonPath('data.0.user_name', 'Siti Rahmawati');
        $walletReport->assertJsonPath('data.0.user_email', 'siti.rahmawati@example.test');
        $walletReport->assertJsonPath('data.0.reference_label', 'Saldo BimbelKu #'.$wallet->id);

        // Dead event types are omitted when absent from DB; active account codes are always listed.
        $allReport = $this->getJson('/api/admin/finance/report')->assertOk();
        $this->assertNotContains('order_paid', $allReport->json('event_types'));
        $this->assertNotContains('wallet_debited', $allReport->json('event_types'));
        $this->assertContains('tax_payable', $allReport->json('account_codes'));
        $this->assertContains('tutor_receivable', $allReport->json('account_codes'));

        // PDF & Excel exports succeed with full filter parameters.
        $this->get('/api/admin/finance/report.pdf?q=Siti&min_amount=10000&max_amount=500000&sort=amount_desc')->assertOk();
        $this->get('/api/admin/finance/report.xlsx?q=Siti&min_amount=10000&max_amount=500000&sort=amount_desc')->assertOk();
    }

    public function test_admin_payments_tab_supports_failed_status_extended_search_and_masks_sender_account(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'admin_type' => 'super_admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active', 'name' => 'Dedi Pratama']);

        tap(new Order(), function (Order $order) use ($student): void {
            $order->forceFill([
                'user_id' => $student->id,
                'order_id' => 'PKG-FAIL-MASK-1',
                'amount' => 95000,
                'status' => 'failed',
                'payment_provider' => 'manual_transfer',
                'bank_name' => 'BCA',
                'sender_name' => 'Dedi Pratama',
                'sender_account_number' => '1122334455',
                'provider_reference' => 'PROV-FAIL-99',
                'gateway_reference_id' => 'GW-REF-FAIL-99',
            ])->save();
        });

        Sanctum::actingAs($admin);

        $res = $this->getJson('/api/admin/finance/payments?status=failed&search=PROV-FAIL-99')->assertOk();
        $this->assertCount(1, $res->json('history'));
        $this->assertSame('PKG-FAIL-MASK-1', $res->json('history.0.order_id'));
        $this->assertSame('•••• 4455', $res->json('history.0.sender_account_number'));
        $this->assertStringNotContainsString('1122334455', $res->getContent());

        $this->getJson('/api/admin/finance/payments?search=GW-REF-FAIL-99')
            ->assertOk()
            ->assertJsonCount(1, 'history');
    }

    public function test_admin_refunds_tab_default_get_is_readonly_searches_gateway_ids_counts_failed_and_masks_account(): void
    {
        config()->set('xendit.enabled', true);
        config()->set('xendit.secret_key', 'xnd_development_test');
        config()->set('xendit.base_url', 'https://api.xendit.test');
        Http::fake();

        $admin = User::factory()->create(['role' => 'admin', 'admin_type' => 'super_admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active', 'name' => 'Lina Kusuma']);

        $order = tap(new Order(), function (Order $order) use ($student): void {
            $order->forceFill([
                'user_id' => $student->id,
                'order_id' => 'PKG-RFD-MASK-1',
                'amount' => 110000,
                'status' => 'refund_pending',
                'payment_provider' => 'xendit',
                'gateway_channel_code' => 'QRIS',
            ])->save();
        });

        tap(new Refund(), function (Refund $refund) use ($order, $student): void {
            $refund->forceFill([
                'order_id' => $order->id,
                'user_id' => $student->id,
                'amount' => 110000,
                'reason' => 'Refund gagal Xendit',
                'status' => 'failed',
                'destination_method' => 'bank_transfer',
                'destination_selected_at' => now(),
                'destination_bank_name' => 'BCA',
                'destination_account_name' => 'Lina Kusuma',
                'destination_account_number' => '5566778899',
                'gateway_refund_id' => 'rfd-gw-search-55',
                'gateway_reference_id' => 'gw-ref-rfd-55',
            ])->save();
        });

        Sanctum::actingAs($admin);

        // Default GET must be read-only and never trigger outbound Xendit requests.
        $res = $this->getJson('/api/admin/finance/refunds?search=rfd-gw-search-55')->assertOk();
        Http::assertNothingSent();

        $res->assertJsonPath('summary.pending_count', 1);
        $res->assertJsonPath('summary.failed_count', 1);
        $this->assertCount(1, $res->json('pending'));
        $res->assertJsonPath('pending.0.bank_destination.account_number', '•••• 8899');
        $res->assertJsonPath('pending.0.bank_destination.is_complete', true);
        $this->assertStringNotContainsString('5566778899', $res->getContent());

        $this->getJson('/api/admin/finance/refunds?search=gw-ref-rfd-55&status=failed')
            ->assertOk()
            ->assertJsonCount(1, 'pending');
    }

    public function test_admin_payouts_tab_supports_server_side_search_status_filter_idempotent_force_fail_and_masked_response(): void
    {
        $this->assertFalse(method_exists(AdminController::class, 'processPayout'));

        $admin = User::factory()->create(['role' => 'admin', 'admin_type' => 'super_admin', 'status' => 'active']);
        $teacher = User::factory()->create([
            'role' => 'teacher',
            'status' => 'active',
            'name' => 'Tutor Bagas',
            'email' => 'bagas.payout@example.test',
        ]);

        $heldPayout = Payout::create([
            'user_id' => $teacher->id,
            'amount' => 175000,
            'period' => 'Des 2026',
            'total_classes' => 2,
            'status' => 'on_hold',
            'bank_name' => 'Bank BNI',
            'account_name' => 'Tutor Bagas',
            'account_number' => '4455667788',
            'payout_channel_code' => 'ID_BNI',
            'gateway_payout_id' => 'po-held-search-1',
            'gateway_reference_id' => 'BKU-PO-HELD-1',
            'gateway_status' => 'ACCEPTED',
        ]);

        Payout::create([
            'user_id' => $teacher->id,
            'amount' => 200000,
            'period' => 'Des 2026',
            'total_classes' => 2,
            'status' => 'completed',
            'processed_at' => now()->subDay(),
            'bank_name' => 'Bank BNI',
            'account_name' => 'Tutor Bagas',
            'account_number' => '4455667788',
            'payout_channel_code' => 'ID_BNI',
            'gateway_payout_id' => 'po-done-search-2',
            'gateway_reference_id' => 'BKU-PO-DONE-2',
            'gateway_status' => 'SUCCEEDED',
        ]);

        Sanctum::actingAs($admin);

        $byEmail = $this->getJson('/api/admin/finance?search=bagas.payout@example.test&status=on_hold')->assertOk();
        $this->assertCount(1, $byEmail->json('pending'));
        $this->assertCount(0, $byEmail->json('history'));
        $byEmail->assertJsonPath('stats.paid_count_7days', 1);
        $this->assertStringNotContainsString('4455667788', $byEmail->getContent());

        $wdCode = 'WD-'.str_pad((string) $heldPayout->id, 8, '0', STR_PAD_LEFT);
        $this->getJson('/api/admin/finance?search='.$wdCode)
            ->assertOk()
            ->assertJsonCount(1, 'pending');

        // Force-fail is idempotent and returns a masked payout payload (zero raw account_number).
        $idemKey = 'force-fail-payout-'.$heldPayout->id;
        $first = $this->withHeaders(['Idempotency-Key' => $idemKey])
            ->postJson("/api/admin/finance/payouts/{$heldPayout->id}/force-fail", [
                'reason' => 'Pencairan ditahan dan dibatalkan oleh admin keuangan.',
            ])->assertOk();
        $first->assertJsonPath('payout.maskedAccountNumber', '•••• 7788');
        $this->assertStringNotContainsString('4455667788', $first->getContent());

        $replay = $this->withHeaders(['Idempotency-Key' => $idemKey])
            ->postJson("/api/admin/finance/payouts/{$heldPayout->id}/force-fail", [
                'reason' => 'Pencairan ditahan dan dibatalkan oleh admin keuangan.',
            ])->assertOk();
        $replay->assertJsonPath('payout.status', 'failed');
    }
}
