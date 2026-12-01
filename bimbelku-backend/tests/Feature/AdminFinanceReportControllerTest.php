<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingParticipant;
use App\Models\BookingRequest;
use App\Models\FinancialJournal;
use App\Models\Order;
use App\Models\User;
use App\Services\FinancialLedgerService;
use App\Services\PartialPackageRefundService;
use App\Services\RefundSettlementService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminFinanceReportControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_platform_revenue_net_zero_after_tutor_share_refund(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);

        $order = Order::create([
            'user_id' => $student->id,
            'order_id' => 'INV-TEST-001',
            'amount' => 50000,
            'status' => 'paid',
            'payment_provider' => 'bimbelku_wallet',
            'external_received_amount' => 50000,
            'wallet_applied_amount' => 0,
        ]);

        $request = BookingRequest::create([
            'student_id' => $student->id,
            'matched_teacher_id' => $teacher->id,
            'subject_name' => 'Matematika',
            'education_level' => 'SMP',
            'grade' => 'Kelas 8',
            'learning_mode' => 'online',
            'class_type' => 'private',
            'scheduled_date' => today()->subDay(),
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'duration_hours' => 1,
            'status' => 'confirmed',
            'hourly_rate' => 50000,
            'total_amount' => 50000,
        ]);

        $booking = Booking::create([
            'booking_request_id' => $request->id,
            'student_id' => $student->id,
            'teacher_id' => $teacher->id,
            'order_id' => $order->id,
            'start_at' => now()->subDay()->setTime(10, 0),
            'end_at' => now()->subDay()->setTime(11, 0),
            'duration_hours' => 1,
            'learning_mode' => 'online',
            'class_type' => 'private',
            'hourly_rate' => 50000,
            'total_amount' => 50000,
            'gross_amount' => 50000,
            'teacher_net_amount' => 40000,
            'commission_percent' => 20,
            'teacher_paid_amount' => 0,
            'payout_status' => 'unpaid',
            'status' => 'confirmed',
        ]);

        $participant = BookingParticipant::create([
            'booking_id' => $booking->id,
            'student_id' => $student->id,
            'amount' => 50000,
            'status' => 'approved',
        ]);

        app(FinancialLedgerService::class)->recordBookingSettled($booking);

        $refund = app(PartialPackageRefundService::class)->queueSessionRefund(
            $booking->fresh(),
            $participant->fresh(),
            50000,
            'tutor_share',
            'booking_case',
            1,
            'Tutor tidak hadir',
            'admin',
            $admin->id,
            null,
            'Pengujian keputusan admin atas sesi yang tidak terlaksana.',
        );

        app(RefundSettlementService::class)->settle($refund->fresh(), 'bimbelku_balance', $admin->id);

        $journal = FinancialJournal::query()
            ->where('event_type', 'refund_session_adjusted')
            ->with('entries')
            ->firstOrFail();

        $this->assertSame(3, $journal->entries->count());

        Sanctum::actingAs($admin);
        $response = $this->getJson('/api/admin/finance/report')
            ->assertOk();

        $summary = $response->json('summary');

        $this->assertArrayHasKey('platform_revenue', $summary);
        $this->assertSame(0, $summary['platform_revenue'], 'Net platform_revenue should be 0 after tutor_share refund cancels the commission');
    }

    public function test_platform_revenue_negative_after_platform_borne_refund(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);

        $order = Order::create([
            'user_id' => $student->id,
            'order_id' => 'INV-TEST-002',
            'amount' => 50000,
            'status' => 'paid',
            'payment_provider' => 'bimbelku_wallet',
            'external_received_amount' => 50000,
            'wallet_applied_amount' => 0,
        ]);

        $request = BookingRequest::create([
            'student_id' => $student->id,
            'matched_teacher_id' => $teacher->id,
            'subject_name' => 'Matematika',
            'education_level' => 'SMP',
            'grade' => 'Kelas 8',
            'learning_mode' => 'online',
            'class_type' => 'private',
            'scheduled_date' => today()->subDay(),
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'duration_hours' => 1,
            'status' => 'confirmed',
            'hourly_rate' => 50000,
            'total_amount' => 50000,
        ]);

        $booking = Booking::create([
            'booking_request_id' => $request->id,
            'student_id' => $student->id,
            'teacher_id' => $teacher->id,
            'order_id' => $order->id,
            'start_at' => now()->subDay()->setTime(10, 0),
            'end_at' => now()->subDay()->setTime(11, 0),
            'duration_hours' => 1,
            'learning_mode' => 'online',
            'class_type' => 'private',
            'hourly_rate' => 50000,
            'total_amount' => 50000,
            'gross_amount' => 50000,
            'teacher_net_amount' => 40000,
            'commission_percent' => 20,
            'teacher_paid_amount' => 0,
            'payout_status' => 'unpaid',
            'status' => 'confirmed',
        ]);

        $participant = BookingParticipant::create([
            'booking_id' => $booking->id,
            'student_id' => $student->id,
            'amount' => 50000,
            'status' => 'approved',
        ]);

        app(FinancialLedgerService::class)->recordBookingSettled($booking);

        $refund = app(PartialPackageRefundService::class)->queueSessionRefund(
            $booking->fresh(),
            $participant->fresh(),
            50000,
            'platform',
            'booking_case',
            2,
            'Platform error',
            'admin',
            $admin->id,
            null,
            'Platform borne refund',
        );

        app(RefundSettlementService::class)->settle($refund->fresh(), 'bimbelku_balance', $admin->id);

        $journal = FinancialJournal::query()
            ->where('event_type', 'refund_session_adjusted')
            ->with('entries')
            ->firstOrFail();

        $this->assertSame(2, $journal->entries->count());

        $platformRevenueEntry = $journal->entries
            ->where('account_code', 'platform_revenue')
            ->first();
        $this->assertNotNull($platformRevenueEntry);
        $this->assertSame('debit', $platformRevenueEntry->side);
        $this->assertSame(50000.0, (float) $platformRevenueEntry->amount);

        Sanctum::actingAs($admin);
        $response = $this->getJson('/api/admin/finance/report')
            ->assertOk();

        $summary = $response->json('summary');

        $this->assertArrayHasKey('platform_revenue', $summary);
        $this->assertSame(-40000, $summary['platform_revenue'], 'Net platform_revenue should be -40000 after platform-borne refund (gross 50000 debited, commission 10000 credited at settlement)');
    }

    public function test_finance_report_exports_valid_multi_sheet_xlsx_with_filtered_summary_and_entries(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active', 'name' => 'Siti Aisyah', 'email' => 'siti@example.test']);

        $order = Order::create([
            'user_id' => $student->id,
            'order_id' => 'INV-XLSX-001',
            'amount' => 120000,
            'status' => 'paid',
            'payment_provider' => 'xendit',
            'gateway_reference_id' => 'pr-xendit-001',
            'external_received_amount' => 120000,
            'wallet_applied_amount' => 0,
        ]);

        $request = BookingRequest::create([
            'student_id' => $student->id,
            'matched_teacher_id' => $teacher->id,
            'subject_name' => 'Fisika',
            'education_level' => 'SMA',
            'grade' => 'Kelas 11',
            'learning_mode' => 'online',
            'class_type' => 'private',
            'scheduled_date' => today()->subDay(),
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
            'duration_hours' => 1,
            'status' => 'confirmed',
            'hourly_rate' => 120000,
            'total_amount' => 120000,
        ]);

        $booking = Booking::create([
            'booking_request_id' => $request->id,
            'student_id' => $student->id,
            'teacher_id' => $teacher->id,
            'order_id' => $order->id,
            'start_at' => now()->subDay()->setTime(14, 0),
            'end_at' => now()->subDay()->setTime(15, 0),
            'duration_hours' => 1,
            'learning_mode' => 'online',
            'class_type' => 'private',
            'hourly_rate' => 120000,
            'total_amount' => 120000,
            'gross_amount' => 120000,
            'teacher_net_amount' => 96000,
            'commission_percent' => 20,
            'teacher_paid_amount' => 0,
            'payout_status' => 'unpaid',
            'status' => 'confirmed',
        ]);

        app(FinancialLedgerService::class)->recordBookingSettled($booking);

        Sanctum::actingAs($admin);

        $indexResponse = $this->getJson('/api/admin/finance/report?event_type=booking_settled')
            ->assertOk()
            ->assertJsonPath('filtered_summary.count', 1)
            ->assertJsonPath('filtered_summary.total_amount', 120000)
            ->assertJsonPath('data.0.event_type_label', 'Penyelesaian sesi')
            ->assertJsonPath('event_type_labels.booking_settled', 'Penyelesaian sesi')
            ->assertJsonPath('account_code_labels.customer_funds', 'Dana transaksi murid');

        $this->assertGreaterThanOrEqual(1, $indexResponse->json('filtered_summary.count'));

        // Verify both legacy .xlsx and IDM-safe /excel alias return valid OOXML workbooks.
        $this->get('/api/admin/finance/report/excel?event_type=booking_settled')
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertHeader('x-content-type-options', 'nosniff');

        $xlsxResponse = $this->get('/api/admin/finance/report.xlsx?event_type=booking_settled');
        $xlsxResponse->assertOk();
        $xlsxResponse->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $xlsxResponse->assertHeader('x-content-type-options', 'nosniff');
        $this->assertMatchesRegularExpression(
            '/laporan-keuangan-bimbelku-\d{8}-\d{6}\.xlsx/',
            (string) $xlsxResponse->headers->get('content-disposition')
        );

        $tmpFile = tempnam(sys_get_temp_dir(), 'test_xlsx_');
        $this->assertNotFalse($tmpFile);
        file_put_contents($tmpFile, $xlsxResponse->getContent());

        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($tmpFile) === true);

            $requiredParts = [
                '[Content_Types].xml',
                '_rels/.rels',
                'xl/workbook.xml',
                'xl/_rels/workbook.xml.rels',
                'xl/styles.xml',
                'xl/worksheets/sheet1.xml',
                'xl/worksheets/sheet2.xml',
            ];
            foreach ($requiredParts as $part) {
                $this->assertNotFalse($zip->locateName($part), "Missing OOXML part: {$part}");
            }

            // Every .xml and .rels entry in the archive must parse cleanly as XML.
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = (string) $zip->getNameIndex($i);
                if (str_ends_with($entryName, '.xml') || str_ends_with($entryName, '.rels')) {
                    $dom = new \DOMDocument;
                    $xmlContent = (string) $zip->getFromIndex($i);
                    $this->assertTrue(@$dom->loadXML($xmlContent), "Invalid XML in archive entry: {$entryName}");
                }
            }

            $contentTypesXml = (string) $zip->getFromName('[Content_Types].xml');
            $workbookXml = (string) $zip->getFromName('xl/workbook.xml');
            $stylesXml = (string) $zip->getFromName('xl/styles.xml');
            $sheet1Xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
            $sheet2Xml = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
            $zip->close();

            $this->assertStringContainsString('Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"', $contentTypesXml);
            $this->assertStringNotContainsString('spreadsheetml.relationships+xml', $contentTypesXml);
            $this->assertStringContainsString('xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"', $workbookXml);
            $this->assertStringContainsString('name="Ringkasan"', $workbookXml);
            $this->assertStringContainsString('name="Jurnal keuangan"', $workbookXml);
            $this->assertStringNotContainsString('<numFmts', $stylesXml);
            $this->assertStringNotContainsString('numFmtId="164"', $stylesXml);
            $this->assertStringNotContainsString('numFmtId="165"', $stylesXml);
            $this->assertStringNotContainsString('&quot;Rp &quot;', $stylesXml);
            $this->assertStringContainsString('numFmtId="3"', $stylesXml);
            $this->assertStringContainsString('applyNumberFormat="1"', $stylesXml);
            $this->assertStringContainsString('<fills count="7"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF0F172A"/>', $stylesXml);
            $this->assertStringContainsString('<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>', $stylesXml);
            $this->assertStringContainsString('<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>', $stylesXml);
            $this->assertStringContainsString('FF0F172A', $stylesXml);
            $this->assertStringContainsString('FFE0F2FE', $stylesXml);
            $this->assertStringContainsString('FFF8FAFC', $stylesXml);

            $stylesDom = new \DOMDocument;
            $this->assertTrue($stylesDom->loadXML($stylesXml));
            foreach ($stylesDom->getElementsByTagName('border') as $borderNode) {
                $childNames = [];
                foreach ($borderNode->childNodes as $child) {
                    if ($child instanceof \DOMElement) {
                        $childNames[] = $child->nodeName;
                    }
                }
                $this->assertSame(['left', 'right', 'top', 'bottom', 'diagonal'], $childNames);
            }
            $cellXfsNode = $stylesDom->getElementsByTagName('cellXfs')->item(0);
            $this->assertNotNull($cellXfsNode);
            foreach ($cellXfsNode->getElementsByTagName('xf') as $xfNode) {
                $this->assertNotSame('1', $xfNode->getAttribute('fillId'), 'fillId="1" is reserved for gray125');
            }

            // Sheet 1: clean sheetViews, title banner, structured sections, merges, metadata, filtered summary, and 5 period KPIs
            $this->assertStringContainsString('<sheetViews><sheetView workbookViewId="0"/></sheetViews>', $sheet1Xml);
            $this->assertStringNotContainsString('<pane', $sheet1Xml);
            $this->assertStringNotContainsString('state="frozen"', $sheet1Xml);
            $this->assertStringNotContainsString('<autoFilter', $sheet1Xml);
            $this->assertStringContainsString('Laporan keuangan BimbelKu', $sheet1Xml);
            $this->assertStringContainsString('Informasi ekspor', $sheet1Xml);
            $this->assertStringContainsString('Ringkasan hasil filter', $sheet1Xml);
            $this->assertStringContainsString('Ringkasan periode (semua akun)', $sheet1Xml);
            $this->assertStringContainsString('<mergeCell ref="A1:B1"/>', $sheet1Xml);
            $this->assertStringContainsString('<mergeCell ref="A2:B2"/>', $sheet1Xml);
            $this->assertStringContainsString('Penyelesaian sesi', $sheet1Xml);
            $this->assertStringContainsString('Jumlah jurnal', $sheet1Xml);
            $this->assertStringContainsString('Total nominal terfilter (Rp)', $sheet1Xml);
            $this->assertStringContainsString('<v>120000</v>', $sheet1Xml);
            foreach (['Pembayaran diterima (Rp)', 'Pendapatan platform (Rp)', 'Refund selesai (Rp)', 'Pencairan tutor (Rp)', 'Hak tutor tersisa (Rp)'] as $kpiLabel) {
                $this->assertStringContainsString($kpiLabel, $sheet1Xml);
            }
            $this->assertStringContainsString('<v>24000</v>', $sheet1Xml);

            // Sheet 2: valid ECMA-376 element order, clean sheetViews, no pane/autoFilter, title banner, all 16 headers + translated labels
            $orderPositions = [
                strpos($sheet2Xml, '<sheetViews>'),
                strpos($sheet2Xml, '<cols>'),
                strpos($sheet2Xml, '<sheetData>'),
                strpos($sheet2Xml, '<mergeCells '),
            ];
            foreach ($orderPositions as $pos) {
                $this->assertNotFalse($pos);
            }
            for ($i = 1; $i < count($orderPositions); $i++) {
                $this->assertGreaterThan($orderPositions[$i - 1], $orderPositions[$i]);
            }

            $this->assertStringContainsString('<sheetViews><sheetView workbookViewId="0"/></sheetViews>', $sheet2Xml);
            $this->assertStringNotContainsString('<pane', $sheet2Xml);
            $this->assertStringNotContainsString('state="frozen"', $sheet2Xml);
            $this->assertStringNotContainsString('<autoFilter', $sheet2Xml);
            $this->assertStringContainsString('Jurnal keuangan BimbelKu', $sheet2Xml);
            $this->assertStringContainsString('<mergeCell ref="A1:P1"/>', $sheet2Xml);
            foreach ([
                'No',
                'Waktu',
                'Kode jenis',
                'Jenis transaksi',
                'Referensi',
                'Kanal pembayaran',
                'Pengguna',
                'Email pengguna',
                'Referensi Xendit',
                'Keterangan',
                'UUID',
                'Akun debit',
                'Nominal debit (Rp)',
                'Akun kredit',
                'Nominal kredit (Rp)',
                'Entri buku besar',
            ] as $header) {
                $this->assertStringContainsString($header, $sheet2Xml);
            }
            $this->assertStringContainsString('Penyelesaian sesi', $sheet2Xml);
            $this->assertStringContainsString('Dana transaksi murid', $sheet2Xml);
            $this->assertStringContainsString('Hak tutor tersisa', $sheet2Xml);
            $this->assertStringContainsString('Pendapatan platform', $sheet2Xml);
            $this->assertStringContainsString('Siti Aisyah', $sheet2Xml);
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    public function test_finance_report_pdf_returns_valid_pdf_with_translated_labels(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);

        $request = BookingRequest::create([
            'student_id' => $student->id,
            'matched_teacher_id' => $teacher->id,
            'subject_name' => 'Kimia',
            'education_level' => 'SMA',
            'grade' => 'Kelas 12',
            'learning_mode' => 'online',
            'class_type' => 'private',
            'scheduled_date' => today()->subDay(),
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'duration_hours' => 1,
            'status' => 'confirmed',
            'hourly_rate' => 100000,
            'total_amount' => 100000,
        ]);

        $booking = Booking::create([
            'booking_request_id' => $request->id,
            'student_id' => $student->id,
            'teacher_id' => $teacher->id,
            'start_at' => now()->subDay()->setTime(9, 0),
            'end_at' => now()->subDay()->setTime(10, 0),
            'duration_hours' => 1,
            'learning_mode' => 'online',
            'class_type' => 'private',
            'hourly_rate' => 100000,
            'total_amount' => 100000,
            'gross_amount' => 100000,
            'teacher_net_amount' => 80000,
            'commission_percent' => 20,
            'teacher_paid_amount' => 0,
            'payout_status' => 'unpaid',
            'status' => 'confirmed',
        ]);

        app(FinancialLedgerService::class)->recordBookingSettled($booking);

        Sanctum::actingAs($admin);
        $pdf = $this->get('/api/admin/finance/report.pdf');
        $pdf->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('x-content-type-options', 'nosniff');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        // Also assert rendered Blade HTML carries redesigned Indonesian labels and empty-state text.
        $orphanJournal = FinancialJournal::query()->where('event_type', 'booking_settled')->with('entries')->firstOrFail();
        $orphanJournal->setAttribute('event_type_label', 'Penyelesaian sesi');
        $orphanJournal->setAttribute('reference_label', 'Sesi #'.$booking->id);
        $orphanJournal->setAttribute('user_name', null);
        $orphanJournal->setAttribute('external_references', []);
        foreach ($orphanJournal->entries as $entry) {
            $entry->setAttribute('account_label', $entry->account_code === 'customer_funds' ? 'Dana transaksi murid' : 'Hak tutor tersisa');
        }

        $html = view('reports.finance', [
            'rows' => collect([$orphanJournal]),
            'summary' => [
                'payments_received' => 0,
                'platform_revenue' => 20000,
                'refunds_completed' => 0,
                'payouts_completed' => 0,
                'tutor_payable_balance' => 80000,
            ],
            'filteredSummary' => ['count' => 1, 'total_amount' => 100000],
            'filters' => [],
            'filterLabels' => [
                'period' => 'Semua periode',
                'event_type' => 'Semua jenis transaksi',
                'account_code' => 'Semua akun buku besar',
            ],
            'generatedAt' => now()->timezone('Asia/Jakarta'),
        ])->render();

        $this->assertStringContainsString('Ringkasan periode (semua akun)', $html);
        $this->assertStringContainsString('Ringkasan hasil filter', $html);
        $this->assertStringContainsString('Pendapatan platform', $html);
        $this->assertStringContainsString('Penyelesaian sesi', $html);
        $this->assertStringContainsString('Dana transaksi murid', $html);
        $this->assertStringContainsString('Sistem', $html);
        $this->assertStringContainsString('Tidak ada referensi', $html);
        $this->assertStringNotContainsString('append-only', $html);
        $this->assertStringNotContainsString('Pendapatan admin', $html);
        $this->assertStringNotContainsString('<script type="text/php">', $html);
    }

    public function test_finance_report_export_rejects_concurrent_exports_for_same_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        Sanctum::actingAs($admin);

        $lock = Cache::lock("finance-export:admin:{$admin->id}", 60);
        $this->assertTrue($lock->get());

        try {
            $this->getJson('/api/admin/finance/report.pdf')
                ->assertStatus(429)
                ->assertJsonPath('error_code', 'admin_finance_export_in_progress');

            $this->getJson('/api/admin/finance/report.xlsx')
                ->assertStatus(429)
                ->assertJsonPath('error_code', 'admin_finance_export_in_progress');
        } finally {
            $lock->release();
        }
    }
}
