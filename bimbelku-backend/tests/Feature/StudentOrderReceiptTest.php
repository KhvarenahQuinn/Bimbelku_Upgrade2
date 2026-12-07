<?php

namespace Tests\Feature;

use App\Models\LearningPackage;
use App\Models\Order;
use App\Models\PackagePlan;
use App\Models\PaymentGatewayEvent;
use App\Models\Refund;
use App\Models\User;
use App\Services\GatewayPaymentSettlementService;
use App\Support\XenditPaymentChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StudentOrderReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_download_pdf_receipt_for_paid_split_wallet_and_xendit_order(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $order = $this->createPackageOrder($student, [
            'order_id' => 'ORD-SPLIT-001',
            'subtotal_amount' => 220000,
            'discount_amount' => 20000,
            'amount' => 200000,
            'status' => 'paid',
            'payment_provider' => 'wallet_plus_xendit',
            'wallet_applied_amount' => 50000,
            'external_received_amount' => 150000,
            'gateway_payment_id' => 'pay-xendit-123',
            'gateway_paid_at' => '2026-11-30 10:00:00',
        ]);

        Sanctum::actingAs($student);

        $ordersResponse = $this->getJson('/api/orders')->assertOk();
        $row = collect($ordersResponse->json('data'))->firstWhere('id', $order->id);
        $this->assertNotNull($row);
        $this->assertSame(150000.0, (float) $row['settled_external_amount']);
        $this->assertSame(50000.0, (float) $row['wallet_applied_amount']);
        $this->assertSame('pay-xendit-123', $row['payment_reference']);
        $this->assertTrue((bool) $row['receipt_eligible']);
        $this->assertSame('Online', $row['learning_mode']);
        $this->assertSame('Saldo BimbelKu + Xendit', $row['payment_channel_label']);

        $pdf = $this->get("/api/student/orders/{$order->id}/receipt")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('x-content-type-options', 'nosniff');

        $disposition = (string) $pdf->headers->get('Content-Disposition');
        $this->assertStringContainsString('attachment;', $disposition);
        $this->assertStringContainsString('Kuitansi-BimbelKu-ORD-SPLIT-001.pdf', $disposition);
        $this->assertStringContainsString('no-store', (string) $pdf->headers->get('Cache-Control'));
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
    }

    public function test_receipt_allowed_for_refund_pending_and_refunded_orders_with_status_stamps(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $refundPending = $this->createPackageOrder($student, [
            'order_id' => 'ORD-REFPEND-001',
            'status' => 'refund_pending',
            'payment_provider' => 'xendit',
            'external_received_amount' => 90000,
            'gateway_reference_id' => 'ref-xendit-pending',
            'class_details_snapshot' => [
                'subject' => '<script>alert(1)</script>Fisika',
                'method' => 'offline',
                'teacher_name' => 'Tutor Ani',
            ],
        ]);
        $refunded = $this->createPackageOrder($student, [
            'order_id' => 'ORD-REFUNDED-001',
            'status' => 'refunded',
            'payment_provider' => 'xendit',
            'external_received_amount' => 90000,
            'gateway_reference_id' => 'ref-xendit-done',
        ]);

        Sanctum::actingAs($student);

        $pendingPdf = $this->get("/api/student/orders/{$refundPending->id}/receipt")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pendingPdf->getContent());

        $refundedPdf = $this->get("/api/student/orders/{$refunded->id}/receipt")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $refundedPdf->getContent());

        $htmlPending = view('reports.payment-receipt', [
            'order' => $refundPending,
            'student' => $student,
            'receipt' => [
                'order_code' => 'ORD-REFPEND-001',
                'subject' => '<script>alert(1)</script>Fisika',
                'tutor_name' => 'Tutor Ani',
                'package_name' => 'Paket Reguler',
                'learning_mode' => 'Tatap Muka',
                'order_kind' => 'package',
                'amount' => 90000,
                'subtotal_amount' => 100000,
                'discount_amount' => 10000,
                'wallet_applied_amount' => 0,
                'settled_external_amount' => 90000,
                'payment_channel_label' => 'Xendit (Pembayaran Otomatis)',
                'payment_reference' => 'ref-xendit-pending',
                'paid_at_wib_label' => '30 Nov 2026, 17:00 WIB',
                'receipt_status_label' => 'PROSES REFUND',
                'receipt_status_tone' => 'refund_pending',
            ],
            'generatedAt' => now(),
        ])->render();

        $this->assertStringContainsString('PROSES REFUND', $htmlPending);
        $this->assertStringContainsString('Bukti Pembayaran Internal (Bukan Faktur Pajak)', $htmlPending);
        $this->assertStringContainsString('Total tagihan', $htmlPending);
        $this->assertStringNotContainsString('Total yang harus dibayar', $htmlPending);
        $this->assertStringContainsString('Metode pembayaran', $htmlPending);
        $this->assertStringNotContainsString('Kanal Pembayaran', $htmlPending);
        $this->assertStringContainsString('Pembayaran via Xendit', $htmlPending);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $htmlPending);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;Fisika', $htmlPending);
    }

    public function test_gateway_channel_resolves_specific_xendit_label_and_falls_back(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $cases = [
            'ORD-CH-QRIS' => ['Xendit (QRIS)', ['payment_method' => ['type' => 'QR_CODE', 'channel_code' => 'QRIS']]],
            'ORD-CH-BCA-VA' => ['Xendit (Virtual Account BCA)', ['payment_channel' => 'BCA_VIRTUAL_ACCOUNT']],
            'ORD-CH-MANDIRI' => ['Xendit (Virtual Account Mandiri)', ['data' => ['payment_method' => ['virtual_account' => ['channel_code' => 'MANDIRI']]]]],
            'ORD-CH-DANA' => ['Xendit (DANA)', ['payment_method' => ['type' => 'EWALLET', 'ewallet' => ['channel_code' => 'ID_DANA']]]],
            // A newer failed attempt must not relabel an order it never paid.
            'ORD-CH-STALE-ATTEMPT' => ['Xendit (Virtual Account BNI)', ['payment_channel' => 'BNI']],
            // A provider code this app does not know must never leak raw to the student.
            'ORD-CH-UNKNOWN' => ['Xendit (Pembayaran Otomatis)', ['gateway_channel' => 'TELKOMSEL_CASH_V9']],
            'ORD-CH-NO-PAYLOAD' => ['Xendit (Pembayaran Otomatis)', null],
        ];

        $orders = [];
        foreach ($cases as $code => [$expected, $payload]) {
            $orders[$code] = $this->createPackageOrder($student, [
                'order_id' => $code,
                'status' => 'paid',
                'payment_provider' => 'xendit',
            ]);
            if ($payload !== null) {
                PaymentGatewayEvent::create([
                    'provider' => 'xendit',
                    'event_id' => 'xendit:test-channel-'.$code,
                    'event_type' => 'payment_session.completed',
                    'order_id' => $orders[$code]->id,
                    'status' => 'processed',
                    'payload' => $payload,
                ]);
            }
        }
        $walletOrder = $this->createPackageOrder($student, [
            'order_id' => 'ORD-CH-WALLET',
            'status' => 'paid',
            'payment_provider' => 'bimbelku_wallet',
            'wallet_applied_amount' => 90000,
            'external_received_amount' => 0,
        ]);
        // Same order, a later failed QRIS attempt sitting above the paid event.
        PaymentGatewayEvent::create([
            'provider' => 'xendit',
            'event_id' => 'xendit:test-channel-stale-'.$orders['ORD-CH-STALE-ATTEMPT']->id,
            'event_type' => 'payment_session.failed',
            'order_id' => $orders['ORD-CH-STALE-ATTEMPT']->id,
            'status' => 'failed',
            'payload' => ['payment_method' => ['channel_code' => 'QRIS']],
        ]);

        Sanctum::actingAs($student);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $items = collect($this->getJson('/api/orders')->assertOk()->json('data'))->keyBy('id');
        $eventQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query) => str_contains((string) $query['query'], 'payment_gateway_events'))
            ->count();
        DB::disableQueryLog();

        foreach ($cases as $code => [$expected, $payload]) {
            $this->assertSame($expected, $items[$orders[$code]->id]['payment_channel_label'], $code);
        }
        $this->assertSame('Saldo BimbelKu', $items[$walletOrder->id]['payment_channel_label']);
        // The whole history page must resolve channels in one query, not per row.
        $this->assertSame(1, $eventQueries);

        $this->get("/api/student/orders/{$orders['ORD-CH-QRIS']->id}/receipt")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $html = view('reports.payment-receipt', [
            'order' => $orders['ORD-CH-QRIS'],
            'student' => $student,
            'receipt' => [
                'order_code' => 'ORD-CH-QRIS',
                'subject' => 'Matematika',
                'tutor_name' => 'Tutor Budi',
                'package_name' => 'Paket Reguler',
                'learning_mode' => 'Online',
                'order_kind' => 'package',
                'amount' => 90000,
                'subtotal_amount' => 90000,
                'discount_amount' => 0,
                'wallet_applied_amount' => 0,
                'settled_external_amount' => 90000,
                'payment_provider' => 'xendit',
                'payment_channel_label' => 'Xendit (QRIS)',
                'payment_reference' => 'pay-xendit-qris',
                'paid_at_wib_label' => '30 Nov 2026, 17:00 WIB',
                'receipt_status_label' => 'LUNAS',
                'receipt_status_tone' => 'paid',
            ],
            'generatedAt' => now(),
        ])->render();

        $this->assertStringContainsString('Xendit (QRIS)', $html);
        $this->assertStringContainsString('Metode pembayaran', $html);
        $this->assertStringContainsString('Pembayaran Xendit', $html);
        $this->assertStringNotContainsString('Pembayaran via Xendit', $html);
        $this->assertStringContainsString('Total tagihan', $html);
        $this->assertStringNotContainsString('Total yang harus dibayar', $html);
    }

    public function test_return_settled_order_resolves_channel_without_a_webhook_row(): void
    {
        // Regression: PKG-20261201165310-6-96 was paid with GoPay but its receipt
        // read "Xendit (Pembayaran Otomatis)". The order had been settled by the
        // return page, so payment_gateway_events stayed empty and the channel was
        // never written anywhere. The Session GET does not carry a channel either
        // (only allowed_payment_channels), so the settlement must persist it.
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $order = $this->createPackageOrder($student, [
            'order_id' => 'PKG-20261201165310-6-96',
            'amount' => 80000,
            'status' => 'paid',
            'payment_provider' => 'xendit',
            'gateway_payment_id' => 'py-ec5001c9-40f1-4fab-bce2-a25a6bd82097',
            'gateway_payment_request_id' => 'pr-5c12d666-4230-4501-a571-acd34b6ded43',
            'xendit_payment_request_id' => 'pr-5c12d666-4230-4501-a571-acd34b6ded43',
            'gateway_session_id' => 'ps-6b0e990a8269bb07ae506628',
            'gateway_reference_id' => 'PKG-20261201165310-6-96',
            'gateway_status' => 'COMPLETED',
            'gateway_channel_code' => 'GOPAY',
            'gateway_paid_at' => '2026-12-01 09:53:52',
            'external_received_amount' => 80000,
        ]);

        // The live symptom only reproduces with no stored gateway event at all.
        $this->assertSame(0, PaymentGatewayEvent::query()->where('order_id', $order->id)->count());

        Sanctum::actingAs($student);

        $row = collect($this->getJson('/api/orders')->assertOk()->json('data'))
            ->firstWhere('id', $order->id);
        $this->assertNotNull($row);
        $this->assertSame('Xendit (GoPay)', $row['payment_channel_label']);
        $this->assertSame('py-ec5001c9-40f1-4fab-bce2-a25a6bd82097', $row['payment_reference']);

        $pdf = $this->get("/api/student/orders/{$order->id}/receipt")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        // The same presentation feeds the PDF template.
        $html = view('reports.payment-receipt', [
            'order' => $order,
            'student' => $student,
            'receipt' => [
                'order_code' => 'PKG-20261201165310-6-96',
                'subject' => 'Matematika',
                'tutor_name' => 'Tutor Budi',
                'package_name' => 'Paket Reguler',
                'learning_mode' => 'Online',
                'order_kind' => 'package',
                'amount' => 80000,
                'subtotal_amount' => 80000,
                'discount_amount' => 0,
                'wallet_applied_amount' => 0,
                'settled_external_amount' => 80000,
                'payment_provider' => 'xendit',
                'payment_channel_label' => 'Xendit (GoPay)',
                'payment_reference' => 'py-ec5001c9-40f1-4fab-bce2-a25a6bd82097',
                'paid_at_wib_label' => '1 Des 2026, 16:53 WIB',
                'receipt_status_label' => 'LUNAS',
                'receipt_status_tone' => 'paid',
            ],
            'generatedAt' => now(),
        ])->render();
        $this->assertStringContainsString('Xendit (GoPay)', $html);
    }

    public function test_persisted_channel_column_labels_qris_va_and_ewallet(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $cases = [
            'ORD-COL-QRIS' => ['QRIS', 'Xendit (QRIS)'],
            'ORD-COL-BCA' => ['BCA', 'Xendit (Virtual Account BCA)'],
            'ORD-COL-DANA' => ['ID_DANA', 'Xendit (DANA)'],
            'ORD-COL-SHOPEE' => ['SHOPEEPAY', 'Xendit (ShopeePay)'],
            // An unknown provider code must degrade to the neutral label.
            'ORD-COL-UNKNOWN' => ['TELKOMSEL_CASH_V9', 'Xendit (Pembayaran Otomatis)'],
        ];

        $orders = [];
        foreach ($cases as $code => [$stored, $expected]) {
            $orders[$code] = $this->createPackageOrder($student, [
                'order_id' => $code,
                'amount' => 80000,
                'status' => 'paid',
                'payment_provider' => 'xendit',
                'gateway_status' => 'COMPLETED',
                'gateway_channel_code' => $stored,
                'gateway_paid_at' => '2026-12-01 09:53:52',
                'external_received_amount' => 80000,
            ]);
        }

        Sanctum::actingAs($student);

        $items = collect($this->getJson('/api/orders')->assertOk()->json('data'))->keyBy('id');
        foreach ($cases as $code => [$stored, $expected]) {
            $this->assertSame($expected, $items[$orders[$code]->id]['payment_channel_label'], $code);
        }
    }

    public function test_v3_payment_request_and_capture_payloads_yield_the_channel(): void
    {
        // GET /v3/payment_requests/{id} puts channel_code at the top level.
        $this->assertSame('GOPAY', XenditPaymentChannel::codeFromPayload([
            'id' => 'pr-5c12d666-4230-4501-a571-acd34b6ded43',
            'reference_id' => 'PKG-20261201165310-6-96',
            'status' => 'SUCCEEDED',
            'channel_code' => 'GOPAY',
            'request_amount' => 80000,
        ]));

        // A v3 payment.capture webhook nests it under data.
        $this->assertSame('QRIS', XenditPaymentChannel::codeFromPayload([
            'event' => 'payment.capture',
            'data' => [
                'payment_id' => 'py-ec5001c9-40f1-4fab-bce2-a25a6bd82097',
                'payment_request_id' => 'pr-5c12d666-4230-4501-a571-acd34b6ded43',
                'channel_code' => 'QRIS',
            ],
        ]));

        // A payment session GET only lists what was offered; it must not be
        // mistaken for the channel that was actually used.
        $this->assertNull(XenditPaymentChannel::codeFromPayload([
            'payment_session_id' => 'ps-6b0e990a8269bb07ae506628',
            'status' => 'COMPLETED',
            'allowed_payment_channels' => ['OVO', 'DANA'],
        ]));
    }

    /**
     * Every Indonesia channel from
     * https://docs.xendit.co/docs/available-payment-methods (30 IDR entries),
     * plus the bare v3 forms Xendit returns in a payment object.
     */
    public function test_indonesia_channel_catalog_covers_every_official_family(): void
    {
        $fallback = XenditPaymentChannel::FALLBACK;
        $cases = [
            // BANK TRANSFER / Virtual Accounts
            'BCA_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account BCA)',
            'BCA' => 'Xendit (Virtual Account BCA)',
            'VA_BCA' => 'Xendit (Virtual Account BCA)',
            'BNI_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account BNI)',
            'BRI_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account BRI)',
            'MANDIRI_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account Mandiri)',
            'PERMATA_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account Permata)',
            'CIMB_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account CIMB Niaga)',
            'BSI_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account BSI)',
            'BSI' => 'Xendit (Virtual Account BSI)',
            'BJB_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account BJB)',
            'BNC_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account BNC)',
            'BNC' => 'Xendit (Virtual Account BNC)',
            'INA_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account Bank Ina)',
            'INA' => 'Xendit (Virtual Account Bank Ina)',
            'BSS_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account Sahabat Sampoerna)',
            'BSS' => 'Xendit (Virtual Account Sahabat Sampoerna)',
            'SAHABAT_SAMPOERNA' => 'Xendit (Virtual Account Sahabat Sampoerna)',
            'MUAMALAT_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account Muamalat)',
            'HANA_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account Hana)',
            'DANAMON_VIRTUAL_ACCOUNT' => 'Xendit (Virtual Account Danamon)',
            // EWALLET
            'GOPAY' => 'Xendit (GoPay)',
            'GOPAY_RECURRING' => 'Xendit (GoPay)',
            'DANA' => 'Xendit (DANA)',
            'ID_DANA' => 'Xendit (DANA)',
            'OVO' => 'Xendit (OVO)',
            'SHOPEEPAY' => 'Xendit (ShopeePay)',
            'LINKAJA' => 'Xendit (LinkAja)',
            'ASTRAPAY' => 'Xendit (AstraPay)',
            'JENIUSPAY' => 'Xendit (Jenius Pay)',
            // QR CODE
            'QRIS' => 'Xendit (QRIS)',
            // OVER THE COUNTER
            'ALFAMART' => 'Xendit (Alfamart)',
            'INDOMARET' => 'Xendit (Indomaret)',
            // PAYLATER
            'AKULAKU' => 'Xendit (Akulaku)',
            'KREDIVO' => 'Xendit (Kredivo)',
            'ATOME' => 'Xendit (Atome)',
            'INDODANA' => 'Xendit (Indodana)',
            // CARDS
            'CARDS' => 'Xendit (Kartu Kredit/Debit)',
            'CREDIT_CARD' => 'Xendit (Kartu Kredit/Debit)',
            'VISA' => 'Xendit (Kartu Kredit/Debit)',
            'MASTERCARD' => 'Xendit (Kartu Kredit/Debit)',
            'JCB' => 'Xendit (Kartu Kredit/Debit)',
            'AMEX' => 'Xendit (Kartu Kredit/Debit)',
            // ONLINE BANKING / DIRECT DEBIT
            'DC_MANDIRI' => 'Xendit (Direct Debit Mandiri)',
            'MANDIRI_DIRECT_DEBIT' => 'Xendit (Direct Debit Mandiri)',
            'BRI_DIRECT_DEBIT' => 'Xendit (Direct Debit BRI)',
            'BCA_ONEKLIK' => 'Xendit (BCA OneKlik)',
            // Category-only tokens must never become a label of their own.
            'EWALLET' => $fallback,
            'VIRTUAL_ACCOUNT' => $fallback,
            'BANK_TRANSFER' => $fallback,
            'OVER_THE_COUNTER' => $fallback,
            'ONLINE_BANKING' => $fallback,
            'DIRECT_DEBIT' => $fallback,
            'QR_CODE' => $fallback,
            'PAYMENT_REQUEST' => $fallback,
            'PAY' => $fallback,
            'TELKOMSEL_CASH_V9' => $fallback,
            '' => $fallback,
            null => $fallback,
        ];

        foreach ($cases as $raw => $expected) {
            $this->assertSame($expected, XenditPaymentChannel::label($raw === '' ? '' : ($raw === null ? null : (string) $raw)), 'channel '.var_export($raw, true));
        }
    }

    public function test_payment_session_order_without_request_id_uses_v3_payment_lookup(): void
    {
        config([
            'xendit.enabled' => true,
            'xendit.secret_key' => 'xnd_development_test',
            'xendit.webhook_token' => 'test-webhook-token',
            'xendit.base_url' => 'https://api.xendit.co',
        ]);

        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $order = $this->createPackageOrder($student, [
            'order_id' => 'PKG-20261202093415-9-92',
            'amount' => 80000,
            'status' => 'paid',
            'payment_provider' => 'xendit',
            'gateway_payment_id' => 'py-00e2ab60-f795-8190-a222-314136b3339a',
            'gateway_session_id' => 'ps-6b0f83ace0483c93dafbd2f7',
            'gateway_status' => 'COMPLETED',
            'gateway_paid_at' => '2026-12-02 02:34:15',
        ]);
        // A Payment Session checkout settles without ever storing pr-...
        $this->assertNull($order->xendit_payment_request_id);

        Http::fake([
            'api.xendit.co/v3/payments/*' => Http::response([
                'payment_id' => 'py-00e2ab60-f795-8190-a222-314136b3339a',
                'payment_request_id' => 'pr-e50439cf-c160-81e9-b382-5a80fdba4295',
                'channel_code' => 'BNC_VIRTUAL_ACCOUNT',
                'status' => 'SUCCEEDED',
            ], 200),
        ]);

        $changed = app(GatewayPaymentSettlementService::class)->backfillChannelCode($order);
        $order->refresh();

        $this->assertTrue($changed);
        $this->assertSame('BNC_VIRTUAL_ACCOUNT', $order->gateway_channel_code);
        // The payment object recovers the request id the session flow never stored.
        $this->assertSame('pr-e50439cf-c160-81e9-b382-5a80fdba4295', $order->xendit_payment_request_id);
        $this->assertSame('Xendit (Virtual Account BNC)', XenditPaymentChannel::label($order->gateway_channel_code));

        Http::assertSent(fn ($request) => str_contains($request->url(), '/v3/payments/py-00e2ab60')
            && $request->hasHeader('api-version', '2024-11-11'));

        Sanctum::actingAs($student);
        $row = collect($this->getJson('/api/orders')->assertOk()->json('data'))->firstWhere('id', $order->id);
        $this->assertSame('Xendit (Virtual Account BNC)', $row['payment_channel_label']);
    }

    public function test_payment_request_lookup_wins_and_skips_the_payment_call(): void
    {
        config([
            'xendit.enabled' => true,
            'xendit.secret_key' => 'xnd_development_test',
            'xendit.webhook_token' => 'test-webhook-token',
            'xendit.base_url' => 'https://api.xendit.co',
        ]);

        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $order = $this->createPackageOrder($student, [
            'order_id' => 'PKG-20261202094023-11-42',
            'amount' => 80000,
            'status' => 'paid',
            'payment_provider' => 'xendit',
            'gateway_payment_id' => 'py-a47e9f98-cd7f-45d9-adec-28d8e043ed1d',
            'xendit_payment_request_id' => 'pr-105fc3c2-f495-4d6b-a776-5c1fad1a627c',
            'gateway_status' => 'COMPLETED',
        ]);

        Http::fake([
            'api.xendit.co/v3/payment_requests/*' => Http::response([
                'id' => 'pr-105fc3c2-f495-4d6b-a776-5c1fad1a627c',
                'channel_code' => 'ALFAMART',
                'status' => 'SUCCEEDED',
            ], 200),
            'api.xendit.co/v3/payments/*' => Http::response([], 500),
        ]);

        $this->assertTrue(app(GatewayPaymentSettlementService::class)->backfillChannelCode($order));
        $order->refresh();

        $this->assertSame('ALFAMART', $order->gateway_channel_code);
        $this->assertSame('Xendit (Alfamart)', XenditPaymentChannel::label($order->gateway_channel_code));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/v3/payment_requests/pr-'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/v3/payments/'));
    }

    public function test_gateway_hiccup_never_blocks_labelling(): void
    {
        config([
            'xendit.enabled' => true,
            'xendit.secret_key' => 'xnd_development_test',
            'xendit.webhook_token' => 'test-webhook-token',
            'xendit.base_url' => 'https://api.xendit.co',
        ]);

        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $order = $this->createPackageOrder($student, [
            'order_id' => 'PKG-GATEWAY-DOWN',
            'amount' => 80000,
            'status' => 'paid',
            'payment_provider' => 'xendit',
            'gateway_payment_id' => 'py-gateway-down-0001',
            'gateway_status' => 'COMPLETED',
        ]);

        Http::fake(['*' => Http::response(['error_code' => 'SERVER_ERROR'], 500)]);

        $changed = app(GatewayPaymentSettlementService::class)->backfillChannelCode($order);
        $order->refresh();

        $this->assertFalse($changed);
        $this->assertNull($order->gateway_channel_code);
        $this->assertSame(XenditPaymentChannel::FALLBACK, XenditPaymentChannel::label($order->gateway_channel_code));
    }

    public function test_wallet_only_zero_discount_and_legacy_paid_fallback_settlement_math(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $walletOnly = $this->createPackageOrder($student, [
            'order_id' => 'ORD-WALLET-ONLY',
            'amount' => 100000,
            'status' => 'paid',
            'payment_provider' => 'bimbelku_wallet',
            'wallet_applied_amount' => 100000,
            'external_received_amount' => 0,
        ]);
        $freeOrder = $this->createPackageOrder($student, [
            'order_id' => 'ORD-FREE-100',
            'amount' => 0,
            'subtotal_amount' => 100000,
            'discount_amount' => 100000,
            'status' => 'paid',
            'payment_provider' => 'xendit',
            'wallet_applied_amount' => 0,
            'external_received_amount' => 0,
        ]);
        $legacyPaid = $this->createPackageOrder($student, [
            'order_id' => 'ORD-LEGACY-MANUAL',
            'amount' => 120000,
            'status' => 'paid',
            'payment_provider' => 'manual_transfer',
            'wallet_applied_amount' => 20000,
            'external_received_amount' => 0,
        ]);

        Sanctum::actingAs($student);

        $items = collect($this->getJson('/api/orders')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(0.0, (float) $items[$walletOnly->id]['settled_external_amount']);
        $this->assertSame(0.0, (float) $items[$freeOrder->id]['settled_external_amount']);
        $this->assertSame(100000.0, (float) $items[$legacyPaid->id]['settled_external_amount']);
    }

    public function test_cross_student_idor_demo_order_and_non_numeric_id_return_uniform_404(): void
    {
        $owner = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $attacker = User::factory()->create(['role' => 'student', 'status' => 'active']);

        $foreignOrder = $this->createPackageOrder($owner, ['status' => 'paid']);
        $demoOrder = $this->createPackageOrder($attacker, [
            'order_id' => 'DEMO-RENEW-OLD-001',
            'status' => 'paid',
        ]);

        Sanctum::actingAs($attacker);

        $this->getJson("/api/student/orders/{$foreignOrder->id}/receipt")->assertNotFound();
        $this->getJson("/api/student/orders/{$demoOrder->id}/receipt")->assertNotFound();
        $this->getJson('/api/student/orders/abc/receipt')->assertNotFound();
    }

    public function test_unpaid_orders_return_409_conflict(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        Sanctum::actingAs($student);

        foreach (['pending', 'submitted', 'cancelled', 'expired'] as $status) {
            $order = $this->createPackageOrder($student, ['status' => $status]);
            $this->getJson("/api/student/orders/{$order->id}/receipt")
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'receipt_not_eligible');
        }
    }

    public function test_unauthenticated_returns_401_and_non_student_returns_403(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $order = $this->createPackageOrder($student, ['status' => 'paid']);

        $this->getJson("/api/student/orders/{$order->id}/receipt")->assertUnauthorized();

        Sanctum::actingAs($teacher);
        $this->getJson("/api/student/orders/{$order->id}/receipt")->assertForbidden();

        Sanctum::actingAs($admin);
        $this->getJson("/api/student/orders/{$order->id}/receipt")->assertForbidden();
    }

    public function test_concurrent_receipt_generation_for_same_student_returns_429(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $order = $this->createPackageOrder($student, ['status' => 'paid']);

        Sanctum::actingAs($student);

        $lock = Cache::lock('student-receipt:'.$student->id, 15);
        $this->assertTrue($lock->get());

        try {
            $this->getJson("/api/student/orders/{$order->id}/receipt")
                ->assertStatus(429)
                ->assertJsonPath('error_code', 'student_receipt_in_progress');
        } finally {
            $lock->release();
        }

        $this->get("/api/student/orders/{$order->id}/receipt")->assertOk();
    }

    /**
     * A brand-new Payment Session checkout: the row is still `pending` and has
     * no `py-...`, no `pr-...` and no channel. The session GET is the first place
     * Xendit exposes those ids, so this is the exact live path that used to
     * settle into a paid order with a blank channel and need a manual backfill.
     */
    public static function liveCheckoutChannels(): array
    {
        return [
            'virtual account' => ['CIMB', 'Xendit (Virtual Account CIMB Niaga)'],
            'qris' => ['QRIS', 'Xendit (QRIS)'],
        ];
    }

    #[DataProvider('liveCheckoutChannels')]
    public function test_live_checkout_sync_resolves_and_stores_the_channel_without_backfill(string $channelCode, string $expectedLabel): void
    {
        config([
            'xendit.enabled' => true,
            'xendit.secret_key' => 'xnd_development_test',
            'xendit.webhook_token' => 'test-webhook-token',
            'xendit.base_url' => 'https://api.xendit.co',
        ]);

        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $order = $this->createPackageOrder($student, [
            'order_id' => 'PKG-20261202105331-12-71',
            'amount' => 90000,
            'status' => 'pending',
            'payment_provider' => 'xendit',
            'external_received_amount' => 0,
            'wallet_reserved_amount' => 0,
            'gateway_session_id' => 'ps-live-checkout',
            'gateway_reference_id' => 'PKG-20261202105331-12-71',
            'gateway_status' => 'ACTIVE',
            'gateway_expected_amount' => 90000,
            'gateway_paid_at' => null,
            'gateway_payment_id' => null,
            'gateway_payment_request_id' => null,
            'xendit_payment_request_id' => null,
            'gateway_channel_code' => null,
        ]);

        $this->assertNull($order->gateway_payment_id);
        $this->assertNull($order->gateway_channel_code);

        Http::fake([
            'api.xendit.co/sessions/ps-live-checkout' => Http::response([
                'payment_session_id' => 'ps-live-checkout',
                'reference_id' => 'PKG-20261202105331-12-71',
                'status' => 'COMPLETED',
                'amount' => 90000,
                'payment_id' => 'py-live-checkout',
                'payment_request_id' => 'pr-live-checkout',
                'latest_payment_request_id' => 'pr-live-checkout',
            ], 200),
            'api.xendit.co/v3/payment_requests/*' => Http::response(['error_code' => 'NOT_FOUND'], 404),
            'api.xendit.co/v3/payments/py-live-checkout' => Http::response([
                'payment_id' => 'py-live-checkout',
                'payment_request_id' => 'pr-live-checkout',
                'channel_code' => $channelCode,
                'status' => 'SUCCEEDED',
            ], 200),
        ]);

        Sanctum::actingAs($student);
        $this->postJson("/api/orders/{$order->id}/payment-status-sync")
            ->assertOk()
            ->assertJsonPath('status', 'paid');

        $order->refresh();
        $this->assertSame('paid', $order->status);
        $this->assertSame($channelCode, $order->gateway_channel_code);
        $this->assertSame('py-live-checkout', $order->gateway_payment_id);
        $this->assertSame($expectedLabel, XenditPaymentChannel::label($order->gateway_channel_code));

        // The channel the resolver read came from the payment id the session
        // GET had just revealed, not from anything already stored on the row.
        Http::assertSent(fn ($request) => str_contains($request->url(), '/v3/payments/py-live-checkout'));

        $row = collect($this->getJson('/api/orders')->assertOk()->json('data'))->firstWhere('id', $order->id);
        $this->assertSame($expectedLabel, $row['payment_channel_label']);
    }

    public function test_student_can_download_refund_receipt_pdf_for_full_refunded_order(): void
    {
        $student = User::factory()->create([
            'role' => 'student',
            'status' => 'active',
            'name' => 'Siti Aisyah',
            'email' => 'siti@example.com',
        ]);
        $order = $this->createPackageOrder($student, [
            'order_id' => 'ORD-REF-FULL-001',
            'amount' => 150000,
            'subtotal_amount' => 150000,
            'discount_amount' => 0,
            'status' => 'refunded',
            'payment_provider' => 'xendit',
            'gateway_channel_code' => 'QRIS',
            'external_received_amount' => 150000,
            'class_details_snapshot' => [
                'subject' => '<script>alert(1)</script>Kimia Organik',
                'method' => 'online',
                'teacher_name' => 'Tutor Rina',
                'duration_hours' => 2,
            ],
        ]);
        $refund = $this->createOrderRefund($order, $student, [
            'amount' => 150000,
            'wallet_refund_amount' => 0,
            'external_refund_amount' => 150000,
            'destination_method' => 'xendit_original',
            'reason' => '<img src=x onerror=alert(1)>Tutor berhalangan',
            'status' => 'paid',
            'gateway_status' => 'SUCCEEDED',
            'gateway_refund_id' => 'rf-xendit-full-001',
            'gateway_processed_at' => '2026-12-01 15:30:00',
        ]);

        Sanctum::actingAs($student);

        $row = collect($this->getJson('/api/orders')->assertOk()->json('data'))->firstWhere('id', $order->id);
        $this->assertNotNull($row);
        $this->assertTrue((bool) $row['refund_receipt_eligible']);

        $pdf = $this->get("/api/student/orders/{$order->id}/refund-receipt")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('x-content-type-options', 'nosniff')
            ->assertHeader('content-security-policy');
        $this->assertStringContainsString("default-src 'none'", (string) $pdf->headers->get('Content-Security-Policy'));

        $disposition = (string) $pdf->headers->get('Content-Disposition');
        $this->assertStringContainsString('attachment;', $disposition);
        $this->assertStringContainsString('Nota-Refund-BimbelKu-ORD-REF-FULL-001.pdf', $disposition);
        $this->assertStringContainsString('no-store', (string) $pdf->headers->get('Cache-Control'));
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        $presentation = $this->invokeRefundPresentation($order->fresh(['learningPackage.plan', 'cheapClassEnrollment.cheapClass']), collect([$refund]), 'QRIS');
        $html = view('reports.refund-receipt', [
            'order' => $order,
            'student' => $student,
            'receipt' => $presentation,
            'generatedAt' => now()->timezone('Asia/Jakarta'),
        ])->render();

        $this->assertStringContainsString('Nota Pengembalian Dana', $html);
        $this->assertStringContainsString('Bukti Refund Internal (Bukan Faktur Pajak)', $html);
        $this->assertStringContainsString('REFUND SELESAI', $html);
        $this->assertStringContainsString('ORD-REF-FULL-001', $html);
        $this->assertStringContainsString('Siti Aisyah', $html);
        $this->assertStringContainsString('siti@example.com', $html);
        $this->assertStringContainsString('Metode pembayaran asal (Xendit (QRIS))', $html);
        $this->assertStringContainsString('rf-xendit-full-001', $html);
        $this->assertStringContainsString('01 Dec 2026, 15:30 WIB', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;Kimia Organik', $html);
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $html);
    }

    public function test_student_can_download_refund_receipt_pdf_for_partially_refunded_order_with_masked_bank_account(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $order = $this->createPackageOrder($student, [
            'order_id' => 'ORD-REF-PARTIAL-002',
            'amount' => 200000,
            'subtotal_amount' => 200000,
            'discount_amount' => 0,
            'status' => 'partially_refunded',
            'payment_provider' => 'wallet_plus_manual_transfer',
            'wallet_applied_amount' => 50000,
            'external_received_amount' => 150000,
        ]);

        // Failed attempt must be ignored completely by the refund receipt.
        $this->createOrderRefund($order, $student, [
            'amount' => 50000,
            'wallet_refund_amount' => 0,
            'external_refund_amount' => 50000,
            'destination_method' => 'xendit_original',
            'reason' => 'Percobaan gagal',
            'status' => 'failed',
            'gateway_status' => 'FAILED',
            'gateway_refund_id' => 'rf-failed-ignore',
        ]);

        $walletRefund = $this->createOrderRefund($order, $student, [
            'amount' => 40000,
            'wallet_refund_amount' => 40000,
            'external_refund_amount' => 0,
            'destination_method' => 'bimbelku_balance',
            'reason' => 'Sesi 1 dibatalkan',
            'status' => 'paid',
            'processed_at' => '2026-12-01 05:00:00',
        ]);

        $bankRefund = $this->createOrderRefund($order, $student, [
            'amount' => 60000,
            'wallet_refund_amount' => 0,
            'external_refund_amount' => 60000,
            'destination_method' => 'bank_transfer',
            'destination_bank_name' => 'BCA',
            'destination_account_name' => 'Siti Aisyah',
            'destination_account_number' => '1234567890',
            'reason' => 'Sesi 2 dibatalkan',
            'status' => 'paid',
            'gateway_refund_id' => 'TRF-MANUAL-8899',
            'processed_at' => '2026-12-02 16:15:00',
        ]);

        Sanctum::actingAs($student);

        $pdf = $this->get("/api/student/orders/{$order->id}/refund-receipt")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-security-policy');
        $this->assertStringContainsString("default-src 'none'", (string) $pdf->headers->get('Content-Security-Policy'));
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        $paidRefunds = collect([$walletRefund->fresh(), $bankRefund->fresh()]);
        $presentation = $this->invokeRefundPresentation($order->fresh(['learningPackage.plan', 'cheapClassEnrollment.cheapClass']), $paidRefunds);

        $this->assertSame('REFUND SEBAGIAN', $presentation['refund_status_label']);
        $this->assertSame(100000.0, $presentation['total_refunded_amount']);
        $this->assertSame(40000.0, $presentation['total_wallet_refunded_amount']);
        $this->assertSame(60000.0, $presentation['total_external_refunded_amount']);
        $this->assertSame(100000.0, $presentation['net_paid_amount']);
        $this->assertCount(2, $presentation['refund_items']);

        $html = view('reports.refund-receipt', [
            'order' => $order,
            'student' => $student,
            'receipt' => $presentation,
            'generatedAt' => now()->timezone('Asia/Jakarta'),
        ])->render();

        $this->assertStringContainsString('REFUND SEBAGIAN', $html);
        $this->assertStringContainsString('Saldo BimbelKu', $html);
        $this->assertStringContainsString('Transfer Bank BCA (****7890)', $html);
        $this->assertStringNotContainsString('1234567890', $html);
        $this->assertStringNotContainsString('rf-failed-ignore', $html);
        $this->assertStringContainsString('TRF-MANUAL-8899', $html);
        $this->assertStringContainsString('02 Dec 2026, 16:15 WIB', $html);
        $this->assertStringContainsString('Sisa nilai transaksi aktif', $html);
    }

    public function test_code_from_payload_never_shadows_specific_channel_with_generic_type_across_all_families(): void
    {
        $payloads = [
            'virtual account nested channel_code' => [
                ['payment_method' => ['type' => 'VIRTUAL_ACCOUNT', 'virtual_account' => ['channel_code' => 'PERMATA']]],
                'PERMATA',
                'Xendit (Virtual Account Permata)',
            ],
            'virtual account bank_code' => [
                ['payment_method' => ['type' => 'VIRTUAL_ACCOUNT', 'virtual_account' => ['bank_code' => 'BRI']]],
                'BRI',
                'Xendit (Virtual Account BRI)',
            ],
            'direct debit mandiri' => [
                ['payment_method' => ['type' => 'DIRECT_DEBIT', 'direct_debit' => ['channel_code' => 'DD_MANDIRI']]],
                'DD_MANDIRI',
                'Xendit (Direct Debit Mandiri)',
            ],
            'direct debit bri' => [
                ['data' => ['payment_method' => ['type' => 'DIRECT_DEBIT', 'direct_debit' => ['channel_code' => 'BRI_DIRECT_DEBIT']]]],
                'BRI_DIRECT_DEBIT',
                'Xendit (Direct Debit BRI)',
            ],
            'over the counter alfamart' => [
                ['payment_method' => ['type' => 'OVER_THE_COUNTER', 'over_the_counter' => ['channel_code' => 'ALFAMART']]],
                'ALFAMART',
                'Xendit (Alfamart)',
            ],
            'over the counter indomaret' => [
                ['payment_method' => ['type' => 'OTC', 'over_the_counter' => ['channel_code' => 'INDOMARET']]],
                'INDOMARET',
                'Xendit (Indomaret)',
            ],
            'ewallet ovo' => [
                ['payment_method' => ['type' => 'EWALLET', 'ewallet' => ['channel_code' => 'OVO']]],
                'OVO',
                'Xendit (OVO)',
            ],
            'qris' => [
                ['payment_method' => ['type' => 'QR_CODE', 'qr_code' => ['channel_code' => 'QRIS']]],
                'QRIS',
                'Xendit (QRIS)',
            ],
            'cards' => [
                ['payment_method' => ['type' => 'CARD', 'card' => ['channel_code' => 'VISA']]],
                'VISA',
                'Xendit (Kartu Kredit/Debit)',
            ],
            'paylater kredivo' => [
                ['payment_method' => ['type' => 'PAYLATER', 'paylater' => ['channel_code' => 'KREDIVO']]],
                'KREDIVO',
                'Xendit (Kredivo)',
            ],
            'generic type only returns null' => [
                ['payment_method' => ['type' => 'DIRECT_DEBIT']],
                null,
                XenditPaymentChannel::FALLBACK,
            ],
        ];

        foreach ($payloads as $name => [$payload, $expectedCode, $expectedLabel]) {
            $code = XenditPaymentChannel::codeFromPayload($payload);
            $this->assertSame($expectedCode, $code, $name);
            $this->assertSame($expectedLabel, XenditPaymentChannel::label($code), $name);
        }
    }

    public function test_monotonic_channel_persistence_never_overwrites_specific_channel_and_heals_generic_on_partially_refunded(): void
    {
        config([
            'xendit.enabled' => true,
            'xendit.secret_key' => 'xnd_development_test',
            'xendit.webhook_token' => 'test-webhook-token',
            'xendit.base_url' => 'https://api.xendit.co',
        ]);

        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);

        // 1. Existing specific channel must never be overwritten by a generic-only webhook or null.
        $specificOrder = $this->createPackageOrder($student, [
            'order_id' => 'ORD-MONO-001',
            'status' => 'partially_refunded',
            'payment_provider' => 'xendit',
            'gateway_channel_code' => 'PERMATA_VIRTUAL_ACCOUNT',
            'gateway_session_id' => 'ps-mono-001',
            'gateway_reference_id' => 'ORD-MONO-001',
            'gateway_payment_id' => 'py-mono-001',
            'xendit_payment_request_id' => 'pr-mono-001',
        ]);
        PaymentGatewayEvent::create([
            'provider' => 'xendit',
            'event_id' => 'xendit:mono-generic-event',
            'event_type' => 'payment.capture',
            'order_id' => $specificOrder->id,
            'status' => 'processed',
            'payload' => ['payment_method' => ['type' => 'VIRTUAL_ACCOUNT']],
        ]);

        app(\App\Services\GatewayPaymentSettlementService::class)->settle($specificOrder, [
            'payment_session_id' => 'ps-mono-001',
            'reference_id' => 'ORD-MONO-001',
            'status' => 'COMPLETED',
            'amount' => 90000,
            'payment_method' => ['type' => 'VIRTUAL_ACCOUNT'],
        ]);

        $this->assertSame('PERMATA_VIRTUAL_ACCOUNT', $specificOrder->fresh()->gateway_channel_code);
        $this->assertSame('PERMATA_VIRTUAL_ACCOUNT', XenditPaymentChannel::resolveForOrder($specificOrder->fresh()));

        // 2. A generic stored value on a partially_refunded order heals via sync + /v3/payments fallback.
        $genericOrder = $this->createPackageOrder($student, [
            'order_id' => 'ORD-MONO-002',
            'status' => 'partially_refunded',
            'payment_provider' => 'xendit',
            'gateway_channel_code' => 'DIRECT_DEBIT',
            'gateway_session_id' => 'ps-mono-002',
            'gateway_reference_id' => 'ORD-MONO-002',
            'gateway_payment_id' => 'py-mono-002',
            'gateway_payment_request_id' => 'pr-mono-002',
            'xendit_payment_request_id' => null,
        ]);

        Http::fake([
            'api.xendit.co/v3/payment_requests/pr-mono-002' => Http::response([
                'id' => 'pr-mono-002',
                'payment_method' => ['type' => 'DIRECT_DEBIT'],
            ], 200),
            'api.xendit.co/v3/payments/py-mono-002' => Http::response([
                'payment_id' => 'py-mono-002',
                'payment_request_id' => 'pr-mono-002',
                'payment_method' => [
                    'type' => 'DIRECT_DEBIT',
                    'direct_debit' => ['channel_code' => 'DD_MANDIRI'],
                ],
                'status' => 'SUCCEEDED',
            ], 200),
        ]);

        Sanctum::actingAs($student);
        $this->postJson("/api/orders/{$genericOrder->id}/payment-status-sync")->assertOk();

        $this->assertSame('DD_MANDIRI', $genericOrder->fresh()->gateway_channel_code);
        $row = collect($this->getJson('/api/orders')->assertOk()->json('data'))->firstWhere('id', $genericOrder->id);
        $this->assertSame('Xendit (Direct Debit Mandiri)', $row['payment_channel_label']);
    }

    public function test_refund_receipt_returns_uniform_404_for_ineligible_demo_foreign_and_non_numeric_orders(): void
    {
        $owner = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $attacker = User::factory()->create(['role' => 'student', 'status' => 'active']);

        $paidOrder = $this->createPackageOrder($attacker, ['order_id' => 'ORD-PAID-ONLY', 'status' => 'paid']);
        $refundPendingOrder = $this->createPackageOrder($attacker, ['order_id' => 'ORD-REFPEND-ONLY', 'status' => 'refund_pending']);
        $this->createOrderRefund($refundPendingOrder, $attacker, [
            'amount' => 90000,
            'status' => 'pending',
        ]);

        $refundedWithoutPaidRow = $this->createPackageOrder($attacker, ['order_id' => 'ORD-NO-PAID-REFUND', 'status' => 'refunded']);
        $this->createOrderRefund($refundedWithoutPaidRow, $attacker, [
            'amount' => 90000,
            'status' => 'failed',
        ]);

        $demoOrder = $this->createPackageOrder($attacker, ['order_id' => 'DEMO-RENEW-OLD-002', 'status' => 'refunded']);
        $this->createOrderRefund($demoOrder, $attacker, ['amount' => 90000, 'status' => 'paid']);

        $foreignRefunded = $this->createPackageOrder($owner, ['order_id' => 'ORD-FOREIGN-REF', 'status' => 'refunded']);
        $this->createOrderRefund($foreignRefunded, $owner, ['amount' => 90000, 'status' => 'paid']);

        Sanctum::actingAs($attacker);

        foreach ([
            "/api/student/orders/{$paidOrder->id}/refund-receipt",
            "/api/student/orders/{$refundPendingOrder->id}/refund-receipt",
            "/api/student/orders/{$refundedWithoutPaidRow->id}/refund-receipt",
            "/api/student/orders/{$demoOrder->id}/refund-receipt",
            "/api/student/orders/{$foreignRefunded->id}/refund-receipt",
            '/api/student/orders/999999/refund-receipt',
        ] as $uri) {
            $this->getJson($uri)
                ->assertNotFound()
                ->assertExactJson(['message' => 'Data tidak ditemukan.']);
        }
        $this->getJson('/api/student/orders/abc/refund-receipt')->assertNotFound();
    }

    public function test_refund_receipt_returns_401_for_guest_and_403_for_teacher_and_admin(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);

        $order = $this->createPackageOrder($student, ['status' => 'refunded']);
        $this->createOrderRefund($order, $student, ['amount' => 90000, 'status' => 'paid']);

        $this->getJson("/api/student/orders/{$order->id}/refund-receipt")->assertUnauthorized();

        Sanctum::actingAs($teacher);
        $this->getJson("/api/student/orders/{$order->id}/refund-receipt")->assertForbidden();

        Sanctum::actingAs($admin);
        $this->getJson("/api/student/orders/{$order->id}/refund-receipt")->assertForbidden();
    }

    public function test_concurrent_refund_receipt_generation_returns_429(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $order = $this->createPackageOrder($student, ['status' => 'refunded']);
        $this->createOrderRefund($order, $student, ['amount' => 90000, 'status' => 'paid']);

        Sanctum::actingAs($student);

        $lock = Cache::lock('student-refund-receipt:'.$student->id, 15);
        $this->assertTrue($lock->get());

        try {
            $this->getJson("/api/student/orders/{$order->id}/refund-receipt")
                ->assertStatus(429)
                ->assertJsonPath('error_code', 'student_refund_receipt_in_progress');
        } finally {
            $lock->release();
        }

        $this->get("/api/student/orders/{$order->id}/refund-receipt")->assertOk();
    }

    private function createOrderRefund(Order $order, User $student, array $overrides = []): Refund
    {
        $refund = new Refund;
        $refund->forceFill(array_merge([
            'order_id' => $order->id,
            'user_id' => $student->id,
            'amount' => $order->amount,
            'wallet_refund_amount' => 0,
            'external_refund_amount' => $order->amount,
            'destination_method' => 'bimbelku_balance',
            'reason' => 'Pengembalian dana uji',
            'status' => 'paid',
            'processed_at' => now(),
        ], $overrides));
        $refund->save();

        return $refund;
    }

    private function invokeRefundPresentation(Order $order, \Illuminate\Support\Collection $paidRefunds, ?string $channelCode = null): array
    {
        $controller = app(\App\Http\Controllers\Api\OrderController::class);
        $method = new \ReflectionMethod($controller, 'buildRefundReceiptPresentation');
        $method->setAccessible(true);

        return $method->invoke($controller, $order, $paidRefunds, $channelCode);
    }

    private function createPackageOrder(User $student, array $overrides = []): Order
    {
        $plan = PackagePlan::firstOrCreate(
            ['slug' => 'receipt-test'],
            [
                'name' => 'Paket Reguler',
                'session_count' => 1,
                'validity_days' => 30,
                'maximum_subjects' => 1,
                'is_active' => true,
            ]
        );
        $package = LearningPackage::create([
            'student_id' => $student->id,
            'package_plan_id' => $plan->id,
            'package_code' => 'PKG-RCPT-'.Str::uuid(),
            'education_level' => 'SMP',
            'learning_mode' => 'online',
            'duration_hours' => 2,
            'total_sessions' => 1,
            'subtotal_amount' => 100000,
            'total_amount' => 90000,
            'status' => 'awaiting_payment',
            'payment_due_at' => now()->addHour(),
        ]);

        $order = new Order;
        $order->forceFill(array_merge([
            'user_id' => $student->id,
            'learning_package_id' => $package->id,
            'order_id' => 'ORD-TEST-'.Str::upper(Str::random(6)),
            'amount' => 90000,
            'subtotal_amount' => 100000,
            'discount_amount' => 10000,
            'status' => 'paid',
            'payment_provider' => 'xendit',
            'wallet_applied_amount' => 0,
            'wallet_reserved_amount' => 0,
            'external_received_amount' => 90000,
            'class_details_snapshot' => [
                'subject' => 'Matematika',
                'method' => 'online',
                'teacher_name' => 'Tutor Budi',
                'duration_hours' => 2,
            ],
        ], $overrides));
        $order->save();

        return $order;
    }
}
