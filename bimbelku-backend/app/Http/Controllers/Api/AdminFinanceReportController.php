<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\CustomerWallet;
use App\Models\CustomerWalletTransaction;
use App\Models\FinancialJournal;
use App\Models\FinancialLedgerEntry;
use App\Models\Order;
use App\Models\PaymentSubmission;
use App\Models\Payout;
use App\Models\Refund;
use App\Models\User;
use App\Support\SimpleXlsxExporter;
use App\Support\XenditPaymentChannel;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class AdminFinanceReportController extends Controller
{
    private const MAX_EXPORT_ROWS = 2000;

    private const ACTIVE_EVENT_TYPES = [
        'payment_received',
        'external_payment_received',
        'overpayment_wallet_credit',
        'expired_partial_wallet_credit',
        'booking_settled',
        'refund_queued',
        'refund_paid',
        'refund_wallet_credited',
        'refund_session_adjusted',
        'payout_completed',
        'payout_reversed',
    ];

    private const ACTIVE_ACCOUNT_CODES = [
        'customer_funds',
        'customer_wallet_liability',
        'customer_payment_deposits',
        'platform_cash',
        'platform_revenue',
        'tutor_payable',
        'tutor_receivable',
        'refunds_payable',
        'tax_payable',
    ];

    private const SORT_LABELS = [
        'newest' => 'Terbaru',
        'oldest' => 'Terlama',
        'amount_desc' => 'Nominal terbesar',
        'amount_asc' => 'Nominal terkecil',
    ];

    private const EVENT_TYPE_LABELS = [
        'wallet_credited' => 'Saldo BimbelKu masuk',
        'wallet_debited' => 'Pemakaian Saldo BimbelKu',
        'order_paid' => 'Pembayaran pesanan',
        'payment_received' => 'Pembayaran diterima',
        'external_payment_received' => 'Pembayaran transfer diterima',
        'overpayment_wallet_credit' => 'Kelebihan bayar ke Saldo BimbelKu',
        'expired_partial_wallet_credit' => 'Dana sebagian ke Saldo BimbelKu',
        'booking_settled' => 'Penyelesaian sesi',
        'refund_queued' => 'Refund dijadwalkan',
        'refund_paid' => 'Refund dicairkan',
        'refund_wallet_credited' => 'Refund ke Saldo BimbelKu',
        'refund_session_adjusted' => 'Penyesuaian refund sesi',
        'payout_completed' => 'Pencairan tutor selesai',
        'payout_reversed' => 'Pencairan tutor dikembalikan',
    ];

    private const ACCOUNT_CODE_LABELS = [
        'customer_funds' => 'Dana transaksi murid',
        'customer_wallet_liability' => 'Liabilitas Saldo BimbelKu',
        'customer_payment_deposits' => 'Titipan pembayaran murid',
        'platform_cash' => 'Kas platform',
        'platform_revenue' => 'Pendapatan platform',
        'tutor_payable' => 'Hak tutor tersisa',
        'tutor_receivable' => 'Piutang tutor',
        'refunds_payable' => 'Kewajiban refund',
        'tax_payable' => 'Utang pajak',
        'gateway_clearing' => 'Dana transit Xendit',
    ];

    private const INDONESIAN_MONTHS = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'Apr',
        5 => 'Mei',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Agu',
        9 => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];

    public static function eventTypeLabel(?string $eventType): string
    {
        $key = trim((string) $eventType);
        if ($key === '') {
            return 'Semua jenis transaksi';
        }

        return self::EVENT_TYPE_LABELS[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    public static function accountCodeLabel(?string $accountCode): string
    {
        $key = trim((string) $accountCode);
        if ($key === '') {
            return 'Semua akun buku besar';
        }

        return self::ACCOUNT_CODE_LABELS[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    public function index(Request $request)
    {
        $filters = $this->filters($request);
        $perPage = (int) ($filters['per_page'] ?? 25);
        $rows = $this->query($filters)
            ->with(['entries:id,financial_journal_id,account_code,side,amount,currency'])
            ->paginate($perPage)
            ->withQueryString();
        $this->decorateRows($rows->getCollection());

        $dbEventTypes = FinancialJournal::query()->distinct()->pluck('event_type')->map(fn ($v) => (string) $v)->all();
        $eventTypes = collect(self::ACTIVE_EVENT_TYPES)
            ->merge($dbEventTypes)
            ->filter(fn (string $code) => $code !== '')
            ->unique()
            ->values();
        $dbAccountCodes = FinancialLedgerEntry::query()->distinct()->pluck('account_code')->map(fn ($v) => (string) $v)->all();
        $accountCodes = collect(self::ACTIVE_ACCOUNT_CODES)
            ->merge($dbAccountCodes)
            ->filter(fn (string $code) => $code !== '')
            ->unique()
            ->values();

        $eventTypeLabels = self::EVENT_TYPE_LABELS;
        foreach ($eventTypes as $code) {
            $eventTypeLabels[(string) $code] = self::eventTypeLabel((string) $code);
        }

        $accountCodeLabels = self::ACCOUNT_CODE_LABELS;
        foreach ($accountCodes as $code) {
            $accountCodeLabels[(string) $code] = self::accountCodeLabel((string) $code);
        }

        return response()->json([
            'summary' => $this->summary($filters),
            'filtered_summary' => $this->filteredSummary($filters),
            'ledger_balance' => $this->ledgerBalance(),
            'filters' => $filters,
            'event_types' => $eventTypes,
            'account_codes' => $accountCodes,
            'event_type_labels' => $eventTypeLabels,
            'account_code_labels' => $accountCodeLabels,
            'data' => $rows->items(),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
                'from' => $rows->firstItem(),
                'to' => $rows->lastItem(),
            ],
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    public function pdf(Request $request)
    {
        return $this->withExportLock($request, fn () => $this->renderPdf($request));
    }

    private function renderPdf(Request $request)
    {
        $filters = $this->filters($request);
        $rows = $this->query($filters)
            ->with(['entries:id,financial_journal_id,account_code,side,amount,currency'])
            ->limit(self::MAX_EXPORT_ROWS)
            ->get();
        $this->decorateRows($rows);

        $summary = $this->summary($filters);
        $filteredSummary = $this->filteredSummary($filters);
        $ledgerBalance = $this->ledgerBalance();
        $generatedAt = now()->timezone('Asia/Jakarta');

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $dompdf = new Dompdf($options);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->loadHtml(view('reports.finance', [
            'rows' => $rows,
            'summary' => $summary,
            'filteredSummary' => $filteredSummary,
            'ledgerBalance' => $ledgerBalance,
            'filters' => $filters,
            'filterLabels' => $this->filterLabels($filters),
            'generatedAt' => $generatedAt,
            'isTruncated' => $filteredSummary['count'] > self::MAX_EXPORT_ROWS,
            'maxExportRows' => self::MAX_EXPORT_ROWS,
        ])->render());
        $dompdf->render();

        $filename = 'laporan-keuangan-bimbelku-'.$generatedAt->format('Ymd-His').'.pdf';

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function excel(Request $request)
    {
        return $this->withExportLock($request, fn () => $this->renderExcel($request));
    }

    private function renderExcel(Request $request)
    {
        $filters = $this->filters($request);
        $rows = $this->query($filters)
            ->with(['entries:id,financial_journal_id,account_code,side,amount,currency'])
            ->limit(self::MAX_EXPORT_ROWS)
            ->get();
        $this->decorateRows($rows);

        $summary = $this->summary($filters);
        $filteredSummary = $this->filteredSummary($filters);
        $ledgerBalance = $this->ledgerBalance();
        $filterLabels = $this->filterLabels($filters);
        $generatedAt = now()->timezone('Asia/Jakarta');
        $isTruncated = $filteredSummary['count'] > self::MAX_EXPORT_ROWS;

        $subtitleParts = [
            'Dibuat '.$generatedAt->format('d M Y H:i').' WIB',
            'Periode: '.$filterLabels['period'],
            'Jenis: '.$filterLabels['event_type'],
            'Akun: '.$filterLabels['account_code'],
        ];
        if ($filterLabels['q'] !== null) {
            $subtitleParts[] = 'Kata kunci: '.$filterLabels['q'];
        }
        if ($filterLabels['amount_range'] !== null) {
            $subtitleParts[] = 'Nominal: '.$filterLabels['amount_range'];
        }
        if ($filterLabels['side'] !== null) {
            $subtitleParts[] = 'Sisi: '.$filterLabels['side'];
        }
        if ($filterLabels['sort'] !== self::SORT_LABELS['newest']) {
            $subtitleParts[] = 'Urutan: '.$filterLabels['sort'];
        }
        $subtitle = implode(' | ', $subtitleParts);

        $labelCell = fn (string $label): array => [
            'value' => $label,
            'style' => SimpleXlsxExporter::STYLE_LABEL,
        ];
        $textValueCell = fn (string $value): array => [
            'value' => $value,
            'style' => SimpleXlsxExporter::STYLE_VALUE_TEXT,
        ];
        $countValueCell = fn (int $value): array => [
            'value' => $value,
            'style' => SimpleXlsxExporter::STYLE_VALUE_COUNT,
        ];
        $currencyValueCell = fn (float|int $value): array => [
            'value' => $this->numericValue($value),
            'style' => SimpleXlsxExporter::STYLE_VALUE_CURRENCY,
        ];

        $summaryRows = [
            ['section' => 'Informasi ekspor'],
            ['height' => 21, 'cells' => [$labelCell('Waktu dibuat'), $textValueCell($generatedAt->format('d M Y H:i').' WIB')]],
            ['height' => 21, 'cells' => [$labelCell('Periode'), $textValueCell($filterLabels['period'])]],
            ['height' => 21, 'cells' => [$labelCell('Jenis transaksi'), $textValueCell($filterLabels['event_type'])]],
            ['height' => 21, 'cells' => [$labelCell('Akun buku besar'), $textValueCell($filterLabels['account_code'])]],
        ];
        if ($filterLabels['q'] !== null) {
            $summaryRows[] = ['height' => 21, 'cells' => [$labelCell('Kata kunci'), $textValueCell($filterLabels['q'])]];
        }
        if ($filterLabels['amount_range'] !== null) {
            $summaryRows[] = ['height' => 21, 'cells' => [$labelCell('Rentang nominal'), $textValueCell($filterLabels['amount_range'])]];
        }
        if ($filterLabels['side'] !== null) {
            $summaryRows[] = ['height' => 21, 'cells' => [$labelCell('Sisi entri'), $textValueCell($filterLabels['side'])]];
        }
        $summaryRows[] = ['height' => 21, 'cells' => [$labelCell('Urutan'), $textValueCell($filterLabels['sort'])]];
        if ($isTruncated) {
            $summaryRows[] = [
                'height' => 24,
                'cells' => [
                    $labelCell('Peringatan batas ekspor'),
                    $textValueCell(sprintf(
                        'Menampilkan %s baris pertama dari %s jurnal terfilter (batas maksimal %s baris per ekspor); total ringkasan mencakup seluruh jurnal terfilter.',
                        number_format(self::MAX_EXPORT_ROWS, 0, ',', '.'),
                        number_format((int) $filteredSummary['count'], 0, ',', '.'),
                        number_format(self::MAX_EXPORT_ROWS, 0, ',', '.')
                    )),
                ],
            ];
        }
        $summaryRows = array_merge($summaryRows, [
            ['section' => 'Ringkasan hasil filter'],
            ['height' => 21, 'cells' => [$labelCell('Jumlah jurnal'), $countValueCell((int) $filteredSummary['count'])]],
            ['height' => 21, 'cells' => [$labelCell('Total nominal terfilter (Rp)'), $currencyValueCell($filteredSummary['total_amount'])]],
            ['height' => 21, 'cells' => [$labelCell('Total debit terfilter (Rp)'), $currencyValueCell($filteredSummary['total_debit'])]],
            ['height' => 21, 'cells' => [$labelCell('Total kredit terfilter (Rp)'), $currencyValueCell($filteredSummary['total_credit'])]],
            ['height' => 21, 'cells' => [$labelCell('Keseimbangan jurnal terfilter'), $textValueCell($filteredSummary['is_balanced'] ? 'Seimbang (Debit = Kredit)' : 'Tidak seimbang')]],
            ['height' => 21, 'cells' => [$labelCell('Keterangan nominal terfilter'), $textValueCell('Akumulasi seluruh baris jurnal double-entry terfilter, bukan omzet bersih')]],
            ['height' => 21, 'cells' => [$labelCell('Audit buku besar keseluruhan'), $textValueCell($ledgerBalance['is_balanced'] ? 'Seimbang (Total Debit == Total Kredit)' : 'Perlu audit')]],
            ['section' => 'Ringkasan periode (semua akun)'],
            ['height' => 21, 'cells' => [$labelCell('Pembayaran diterima (Rp)'), $currencyValueCell($summary['payments_received'])]],
            ['height' => 21, 'cells' => [$labelCell('Pendapatan platform (Rp)'), $currencyValueCell($summary['platform_revenue'])]],
            ['height' => 21, 'cells' => [$labelCell('Refund selesai (Rp)'), $currencyValueCell($summary['refunds_completed'])]],
            ['height' => 21, 'cells' => [$labelCell('Pencairan tutor (Rp)'), $currencyValueCell($summary['payouts_completed'])]],
            ['height' => 21, 'cells' => [$labelCell('Hak tutor tersisa (Rp)'), $currencyValueCell($summary['tutor_payable_balance'])]],
        ]);
        if (($summary['tutor_receivable_balance'] ?? 0) > 0) {
            $summaryRows[] = ['height' => 21, 'cells' => [$labelCell('Piutang clawback tutor (Rp)'), $currencyValueCell($summary['tutor_receivable_balance'])]];
        }

        $journalHeaders = [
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
        ];

        $journalRows = [];
        foreach ($rows->values() as $idx => $row) {
            $debitEntries = $row->entries->where('side', 'debit');
            $creditEntries = $row->entries->where('side', 'credit');

            $debitAccounts = $debitEntries
                ->map(fn ($entry) => (string) ($entry->account_label ?? self::accountCodeLabel((string) $entry->account_code)))
                ->unique()
                ->implode(', ');

            $creditAccounts = $creditEntries
                ->map(fn ($entry) => (string) ($entry->account_label ?? self::accountCodeLabel((string) $entry->account_code)))
                ->unique()
                ->implode(', ');

            $totalDebit = round((float) ($row->total_debit ?? $debitEntries->sum('amount')), 2);
            $totalCredit = round((float) $creditEntries->sum('amount'), 2);

            $fullEntries = $row->entries
                ->map(function ($entry): string {
                    $side = $entry->side === 'debit' ? 'Debit' : 'Kredit';
                    $label = (string) ($entry->account_label ?? self::accountCodeLabel((string) $entry->account_code));
                    $formatted = number_format((float) $entry->amount, 0, ',', '.');

                    return "{$side} · {$label} ({$entry->account_code}): Rp {$formatted}";
                })
                ->implode(' | ');

            $xenditRefs = ! empty($row->external_references)
                ? implode('; ', array_map(
                    fn (array $ref): string => $ref['label'].': '.$ref['value'],
                    $row->external_references
                ))
                : 'Tidak ada referensi';

            $referenceText = $row->reference_label
                ?: ($row->reference_id
                    ? (class_basename((string) $row->reference_type) ?: 'Referensi').' #'.$row->reference_id
                    : 'Tanpa referensi');

            $journalRows[] = [
                $idx + 1,
                $row->occurred_at ? $row->occurred_at->timezone('Asia/Jakarta')->format('d/m/Y H:i').' WIB' : '-',
                (string) $row->event_type,
                (string) ($row->event_type_label ?? self::eventTypeLabel((string) $row->event_type)),
                (string) $referenceText,
                (string) ($row->payment_channel ?: 'Internal'),
                (string) ($row->user_name ?: 'Sistem'),
                (string) ($row->user_email ?: '-'),
                $xenditRefs,
                (string) $row->description,
                (string) $row->uuid,
                $debitAccounts !== '' ? $debitAccounts : '-',
                $this->numericValue($totalDebit),
                $creditAccounts !== '' ? $creditAccounts : '-',
                $this->numericValue($totalCredit),
                $fullEntries !== '' ? $fullEntries : '-',
            ];
        }

        $xlsx = SimpleXlsxExporter::build([
            [
                'name' => 'Ringkasan',
                'title' => 'Laporan keuangan BimbelKu',
                'subtitle' => $subtitle,
                'headers' => [],
                'col_widths' => [1 => 36, 2 => 34],
                'rows' => $summaryRows,
            ],
            [
                'name' => 'Jurnal keuangan',
                'title' => 'Jurnal keuangan BimbelKu',
                'subtitle' => $subtitle,
                'headers' => $journalHeaders,
                'zebra' => true,
                'wrap_cols' => [9, 10, 16],
                'currency_cols' => [13, 15],
                'rows' => $journalRows,
            ],
        ]);

        $filename = 'laporan-keuangan-bimbelku-'.$generatedAt->format('Ymd-His').'.xlsx';

        return response($xlsx, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function withExportLock(Request $request, callable $callback)
    {
        $userId = $request->user()?->getAuthIdentifier() ?? $request->ip();
        $lock = Cache::lock("finance-export:admin:{$userId}", 60);

        if (! $lock->get()) {
            return response()->json([
                'message' => 'Ekspor laporan keuangan masih diproses. Tunggu beberapa detik lalu coba lagi.',
                'error_code' => 'admin_finance_export_in_progress',
            ], 429);
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * Tambahkan identitas pengguna, label bahasa Indonesia, dan referensi
     * eksternal Xendit pada setiap baris jurnal. Nilai ini tidak disimpan di
     * tabel jurnal agar hash ledger tetap stabil; pencocokan dilakukan saat
     * laporan dibaca.
     */
    private function decorateRows(Collection $rows): void
    {
        $ids = [];
        foreach ($rows as $row) {
            $type = class_basename((string) $row->reference_type);
            if ($row->reference_id) {
                $ids[$type][] = (int) $row->reference_id;
            }
        }

        $orders = $this->loadReferenceMap(Order::class, $ids['Order'] ?? [], ['user:id,name,email']);
        $refunds = $this->loadReferenceMap(Refund::class, $ids['Refund'] ?? [], ['user:id,name,email', 'order:id,order_id,payment_provider,gateway_channel_code']);
        $payouts = $this->loadReferenceMap(Payout::class, $ids['Payout'] ?? [], ['user:id,name,email']);
        $bookings = $this->loadReferenceMap(Booking::class, $ids['Booking'] ?? [], ['student:id,name,email']);
        $submissions = $this->loadReferenceMap(PaymentSubmission::class, $ids['PaymentSubmission'] ?? [], ['order:id,order_id,user_id,payment_provider,gateway_channel_code', 'order.user:id,name,email']);
        $wallets = $this->loadReferenceMap(CustomerWallet::class, $ids['CustomerWallet'] ?? [], ['user:id,name,email']);

        // Pemulihan read-time untuk jurnal refund lama yang baris `refunds`-nya terhapus
        // sebelum migrasi restrictOnDelete: baca pengguna & kanal dari mutasi wallet.
        $missingRefundIds = collect($ids['Refund'] ?? [])
            ->filter(fn (int $refundId) => ! $refunds->has($refundId))
            ->unique()
            ->values()
            ->all();
        $orphanRefundWallets = collect();
        if ($missingRefundIds !== []) {
            $eventKeys = array_map(fn (int $refundId) => "refund:{$refundId}:wallet_credit", $missingRefundIds);
            $refIdStrings = array_map(static fn (int $refundId): string => (string) $refundId, $missingRefundIds);
            $orphanRefundWallets = CustomerWalletTransaction::query()
                ->with('user:id,name,email')
                ->where(function (Builder $q) use ($refIdStrings, $eventKeys) {
                    $q->where(function (Builder $byRef) use ($refIdStrings) {
                        $byRef->where('reference_type', 'refund')
                            ->whereIn('reference_id', $refIdStrings);
                    })->orWhereIn('event_key', $eventKeys);
                })
                ->get()
                ->mapWithKeys(function (CustomerWalletTransaction $txn): array {
                    $rid = null;
                    if ($txn->reference_type === 'refund' && is_numeric($txn->reference_id)) {
                        $rid = (int) $txn->reference_id;
                    } elseif (preg_match('/^refund:(\d+):/', (string) $txn->event_key, $matches)) {
                        $rid = (int) $matches[1];
                    }

                    return $rid ? [$rid => $txn] : [];
                });
        }

        foreach ($rows as $row) {
            $type = class_basename((string) $row->reference_type);
            $id = (int) ($row->reference_id ?? 0);
            $user = null;
            $references = [];
            $label = null;
            $channel = null;

            if ($type === 'Order' && ($order = $orders->get($id))) {
                $user = $order->user;
                $label = 'Pesanan '.($order->order_id ?: '#'.$order->id);
                $channel = $this->paymentChannel($order->payment_provider, $order->gateway_channel_code);
                $references = array_values(array_filter([
                    $this->externalReference('Payment Request', $order->xendit_payment_request_id ?? $order->gateway_payment_request_id),
                    $this->externalReference('Payment ID', $order->gateway_payment_id),
                    $this->externalReference('Session ID', $order->gateway_session_id),
                    $this->externalReference('Xendit Ref', $order->gateway_reference_id),
                    $this->externalReference('Provider Ref', $order->provider_reference),
                ]));
            } elseif ($type === 'Refund' && ($refund = $refunds->get($id))) {
                $user = $refund->user;
                $label = 'Refund '.($refund->refund_code ?: '#'.$refund->id);
                $channel = $refund->destination_method === 'bimbelku_balance'
                    ? 'Saldo BimbelKu'
                    : ($refund->destination_method === 'xendit_original'
                        ? ($refund->order?->gateway_channel_code
                            ? XenditPaymentChannel::label($refund->order->gateway_channel_code)
                            : 'Xendit')
                        : null);
                $references = array_values(array_filter([
                    $this->externalReference('Refund ID', $refund->gateway_refund_id),
                    $this->externalReference('Xendit Ref', $refund->gateway_reference_id),
                ]));
            } elseif ($type === 'Refund' && $id > 0) {
                $orphan = $orphanRefundWallets->get($id);
                $user = $orphan?->user;
                $label = 'Refund #'.$id;
                $channel = ($orphan || in_array((string) $row->event_type, ['refund_wallet_credited'], true))
                    ? 'Saldo BimbelKu'
                    : null;
            } elseif ($type === 'Payout' && ($payout = $payouts->get($id))) {
                $user = $payout->user;
                $label = 'Pencairan #'.$payout->id;
                $channel = 'Xendit';
                $references = array_values(array_filter([
                    $this->externalReference('Disbursement ID', $payout->gateway_payout_id),
                    $this->externalReference('Xendit Ref', $payout->gateway_reference_id),
                ]));
            } elseif ($type === 'Booking' && ($booking = $bookings->get($id))) {
                $user = $booking->student;
                $label = 'Sesi #'.$booking->id;
            } elseif ($type === 'PaymentSubmission' && ($submission = $submissions->get($id))) {
                $user = $submission->order?->user;
                $label = 'Bukti transfer #'.$submission->id;
                $channel = $this->paymentChannel($submission->order?->payment_provider, $submission->order?->gateway_channel_code);
            } elseif ($type === 'CustomerWallet' && ($wallet = $wallets->get($id))) {
                $user = $wallet->user;
                $label = 'Saldo BimbelKu #'.$wallet->id;
                $channel = 'Saldo BimbelKu';
            } elseif ($row->reference_id) {
                $label = ($type ?: 'Referensi').' #'.$row->reference_id;
            }

            $row->setAttribute('event_type_label', self::eventTypeLabel((string) $row->event_type));
            $row->setAttribute('reference_label', $label);
            $row->setAttribute('user_name', $user?->name);
            $row->setAttribute('user_email', $user?->email);
            $row->setAttribute('external_references', $references);
            $row->setAttribute('payment_channel', $channel);

            if ($row->relationLoaded('entries')) {
                foreach ($row->entries as $entry) {
                    $entry->setAttribute('account_label', self::accountCodeLabel((string) $entry->account_code));
                }
            }
        }
    }

    private function loadReferenceMap(string $model, array $ids, array $with = []): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return $model::query()
            ->with($with)
            ->whereIn('id', array_values(array_unique($ids)))
            ->get()
            ->keyBy('id');
    }

    private function externalReference(string $label, mixed $value): ?array
    {
        return filled($value) ? ['label' => $label, 'value' => (string) $value] : null;
    }

    private function paymentChannel(?string $provider, ?string $channelCode = null): ?string
    {
        $specific = XenditPaymentChannel::isSpecific($channelCode) ? XenditPaymentChannel::label($channelCode) : null;

        return match ($provider) {
            'bimbelku_wallet' => 'Saldo BimbelKu',
            'xendit' => $specific ?? 'Xendit',
            'wallet_plus_xendit' => $specific ? 'Saldo BimbelKu + '.$specific : 'Saldo BimbelKu + Xendit',
            'manual_transfer', 'wallet_plus_manual_transfer' => 'Transfer manual',
            default => null,
        };
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'event_type' => ['nullable', 'string', 'max:80'],
            'account_code' => ['nullable', 'string', 'max:60'],
            'side' => ['nullable', Rule::in(['debit', 'credit'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => [
                'nullable',
                'date_format:Y-m-d',
                Rule::when(filled($request->input('date_from')), ['after_or_equal:date_from']),
            ],
            'q' => ['nullable', 'string', 'max:120'],
            'min_amount' => ['nullable', 'numeric', 'min:0'],
            'max_amount' => [
                'nullable',
                'numeric',
                'min:0',
                Rule::when(filled($request->input('min_amount')), ['gte:min_amount']),
            ],
            'sort' => ['nullable', Rule::in(['newest', 'oldest', 'amount_desc', 'amount_asc'])],
            'per_page' => ['nullable', Rule::in([25, 50, 100])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
    }

    private function jakartaDayStart(string $ymd): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $ymd, 'Asia/Jakarta')
            ->startOfDay()
            ->setTimezone(config('app.timezone', 'Asia/Jakarta'));
    }

    private function jakartaDayEnd(string $ymd): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $ymd, 'Asia/Jakarta')
            ->endOfDay()
            ->setTimezone(config('app.timezone', 'Asia/Jakarta'));
    }

    private function filteredBaseQuery(array $filters): Builder
    {
        $query = FinancialJournal::query();
        if (filled($filters['event_type'] ?? null)) {
            $query->where('event_type', $filters['event_type']);
        }
        if (filled($filters['date_from'] ?? null)) {
            $query->where('occurred_at', '>=', $this->jakartaDayStart((string) $filters['date_from']));
        }
        if (filled($filters['date_to'] ?? null)) {
            $query->where('occurred_at', '<=', $this->jakartaDayEnd((string) $filters['date_to']));
        }
        $needle = trim((string) ($filters['q'] ?? ''));
        if ($needle !== '') {
            $payoutIdMatch = preg_match('/^WD-0*(\d+)$/i', $needle, $wdMatches) === 1
                ? (int) $wdMatches[1]
                : null;
            $matchingUserIds = User::query()
                ->where(function (Builder $users) use ($needle) {
                    $users->where('name', 'like', '%'.$needle.'%')
                        ->orWhere('email', 'like', '%'.$needle.'%');
                })
                ->select('id');

            $query->where(function (Builder $items) use ($needle, $payoutIdMatch, $matchingUserIds) {
                $items->where('description', 'like', '%'.$needle.'%')
                    ->orWhere('event_key', 'like', '%'.$needle.'%')
                    ->orWhere('uuid', 'like', '%'.$needle.'%')
                    ->orWhere(function (Builder $orderJournals) use ($needle, $matchingUserIds) {
                        $orderJournals->where('reference_type', Order::class)
                            ->whereIn('reference_id', Order::query()
                                ->where(function (Builder $orders) use ($needle, $matchingUserIds) {
                                    $orders->where('order_id', 'like', '%'.$needle.'%')
                                        ->orWhere('provider_reference', 'like', '%'.$needle.'%')
                                        ->orWhere('gateway_reference_id', 'like', '%'.$needle.'%')
                                        ->orWhere('xendit_payment_request_id', 'like', '%'.$needle.'%')
                                        ->orWhere('gateway_payment_request_id', 'like', '%'.$needle.'%')
                                        ->orWhere('gateway_payment_id', 'like', '%'.$needle.'%')
                                        ->orWhere('gateway_session_id', 'like', '%'.$needle.'%')
                                        ->orWhereIn('user_id', $matchingUserIds);
                                })
                                ->select('id'));
                    })
                    ->orWhere(function (Builder $refundJournals) use ($needle, $matchingUserIds) {
                        $refundJournals->where('reference_type', Refund::class)
                            ->whereIn('reference_id', Refund::query()
                                ->where(function (Builder $refunds) use ($needle, $matchingUserIds) {
                                    $refunds->where('refund_code', 'like', '%'.$needle.'%')
                                        ->orWhere('gateway_refund_id', 'like', '%'.$needle.'%')
                                        ->orWhere('gateway_reference_id', 'like', '%'.$needle.'%')
                                        ->orWhereIn('user_id', $matchingUserIds)
                                        ->orWhereHas('order', fn (Builder $orders) => $orders
                                            ->where('order_id', 'like', '%'.$needle.'%'));
                                })
                                ->select('id'));
                    })
                    ->orWhere(function (Builder $payoutJournals) use ($needle, $payoutIdMatch, $matchingUserIds) {
                        $payoutJournals->where('reference_type', Payout::class)
                            ->where(function (Builder $payoutMatch) use ($needle, $payoutIdMatch, $matchingUserIds) {
                                $payoutMatch->whereIn('reference_id', Payout::query()
                                    ->where(function (Builder $payouts) use ($needle, $matchingUserIds) {
                                        $payouts->where('gateway_payout_id', 'like', '%'.$needle.'%')
                                            ->orWhere('gateway_reference_id', 'like', '%'.$needle.'%')
                                            ->orWhereIn('user_id', $matchingUserIds);
                                    })
                                    ->select('id'));
                                if ($payoutIdMatch !== null) {
                                    $payoutMatch->orWhere('reference_id', $payoutIdMatch);
                                }
                            });
                    })
                    ->orWhere(function (Builder $bookingJournals) use ($matchingUserIds) {
                        $bookingJournals->where('reference_type', Booking::class)
                            ->whereIn('reference_id', Booking::query()
                                ->whereIn('student_id', $matchingUserIds)
                                ->select('id'));
                    })
                    ->orWhere(function (Builder $submissionJournals) use ($needle, $matchingUserIds) {
                        $submissionJournals->where('reference_type', PaymentSubmission::class)
                            ->whereIn('reference_id', PaymentSubmission::query()
                                ->whereHas('order', fn (Builder $orders) => $orders
                                    ->where('order_id', 'like', '%'.$needle.'%')
                                    ->orWhereIn('user_id', $matchingUserIds))
                                ->select('id'));
                    })
                    ->orWhere(function (Builder $walletJournals) use ($matchingUserIds) {
                        $walletJournals->where('reference_type', CustomerWallet::class)
                            ->whereIn('reference_id', CustomerWallet::query()
                                ->whereIn('user_id', $matchingUserIds)
                                ->select('id'));
                    });
            });
        }
        if (filled($filters['account_code'] ?? null) || filled($filters['side'] ?? null)) {
            $query->whereHas('entries', function (Builder $entries) use ($filters) {
                if (filled($filters['account_code'] ?? null)) {
                    $entries->where('account_code', $filters['account_code']);
                }
                if (filled($filters['side'] ?? null)) {
                    $entries->where('side', $filters['side']);
                }
            });
        }
        if (isset($filters['min_amount'])) {
            $query->whereRaw(
                '(SELECT COALESCE(SUM(fle.amount), 0) FROM financial_ledger_entries fle WHERE fle.financial_journal_id = financial_journals.id AND fle.side = ?) >= (? + 0)',
                ['debit', round((float) $filters['min_amount'], 2)]
            );
        }
        if (isset($filters['max_amount'])) {
            $query->whereRaw(
                '(SELECT COALESCE(SUM(fle.amount), 0) FROM financial_ledger_entries fle WHERE fle.financial_journal_id = financial_journals.id AND fle.side = ?) <= (? + 0)',
                ['debit', round((float) $filters['max_amount'], 2)]
            );
        }

        return $query;
    }

    private function query(array $filters): Builder
    {
        $query = $this->filteredBaseQuery($filters)
            ->withSum(['entries as total_debit' => fn ($entry) => $entry->where('side', 'debit')], 'amount');

        return match ($filters['sort'] ?? 'newest') {
            'oldest' => $query->oldest('occurred_at')->oldest('id'),
            'amount_desc' => $query->orderByDesc('total_debit')->orderByDesc('id'),
            'amount_asc' => $query->orderBy('total_debit')->orderBy('id'),
            default => $query->latest('occurred_at')->latest('id'),
        };
    }

    /**
     * @return array{count: int, total_amount: float, total_debit: float, total_credit: float, is_balanced: bool}
     */
    private function filteredSummary(array $filters): array
    {
        $base = $this->filteredBaseQuery($filters);
        $count = (int) (clone $base)->count();
        $journalIds = (clone $base)->select('financial_journals.id');
        $totalDebit = round((float) FinancialLedgerEntry::query()
            ->where('side', 'debit')
            ->whereIn('financial_journal_id', $journalIds)
            ->sum('amount'), 2);
        $totalCredit = round((float) FinancialLedgerEntry::query()
            ->where('side', 'credit')
            ->whereIn('financial_journal_id', (clone $base)->select('financial_journals.id'))
            ->sum('amount'), 2);

        return [
            'count' => $count,
            'total_amount' => $totalDebit,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'is_balanced' => abs($totalDebit - $totalCredit) < 0.01,
        ];
    }

    /**
     * @return array{total_debit: float, total_credit: float, is_balanced: bool}
     */
    private function ledgerBalance(): array
    {
        $totalDebit = round((float) FinancialLedgerEntry::query()->where('side', 'debit')->sum('amount'), 2);
        $totalCredit = round((float) FinancialLedgerEntry::query()->where('side', 'credit')->sum('amount'), 2);

        return [
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'is_balanced' => abs($totalDebit - $totalCredit) < 0.01,
        ];
    }

    /**
     * @return array{period: string, event_type: string, account_code: string, q: ?string, amount_range: ?string, side: ?string, sort: string}
     */
    private function filterLabels(array $filters): array
    {
        $from = filled($filters['date_from'] ?? null) ? $this->formatDateId((string) $filters['date_from']) : null;
        $to = filled($filters['date_to'] ?? null) ? $this->formatDateId((string) $filters['date_to']) : null;

        if ($from && $to) {
            $period = "{$from} s.d. {$to}";
        } elseif ($from) {
            $period = "Mulai {$from} s.d. hari ini";
        } elseif ($to) {
            $period = "Awal data s.d. {$to}";
        } else {
            $period = 'Semua periode';
        }

        $q = trim((string) ($filters['q'] ?? ''));
        $minAmount = isset($filters['min_amount']) ? (float) $filters['min_amount'] : null;
        $maxAmount = isset($filters['max_amount']) ? (float) $filters['max_amount'] : null;
        if ($minAmount !== null && $maxAmount !== null) {
            $amountRange = 'Rp '.number_format($minAmount, 0, ',', '.').' s.d. Rp '.number_format($maxAmount, 0, ',', '.');
        } elseif ($minAmount !== null) {
            $amountRange = 'Minimal Rp '.number_format($minAmount, 0, ',', '.');
        } elseif ($maxAmount !== null) {
            $amountRange = 'Maksimal Rp '.number_format($maxAmount, 0, ',', '.');
        } else {
            $amountRange = null;
        }

        $side = match ($filters['side'] ?? null) {
            'debit' => 'Debit',
            'credit' => 'Kredit',
            default => null,
        };
        $sortKey = (string) ($filters['sort'] ?? 'newest');

        return [
            'period' => $period,
            'event_type' => filled($filters['event_type'] ?? null)
                ? self::eventTypeLabel((string) $filters['event_type'])
                : 'Semua jenis transaksi',
            'account_code' => filled($filters['account_code'] ?? null)
                ? self::accountCodeLabel((string) $filters['account_code'])
                : 'Semua akun buku besar',
            'q' => $q !== '' ? $q : null,
            'amount_range' => $amountRange,
            'side' => $side,
            'sort' => self::SORT_LABELS[$sortKey] ?? self::SORT_LABELS['newest'],
        ];
    }

    private function formatDateId(string $ymd): string
    {
        $date = Carbon::createFromFormat('Y-m-d', $ymd, 'Asia/Jakarta');
        $month = self::INDONESIAN_MONTHS[(int) $date->month] ?? $date->format('M');

        return $date->format('d').' '.$month.' '.$date->format('Y');
    }

    private function numericValue(float|int $amount): int|float
    {
        $rounded = round((float) $amount, 2);

        return abs($rounded - round($rounded)) < 0.00001 ? (int) round($rounded) : $rounded;
    }

    private function summary(array $filters): array
    {
        $dateFrom = filled($filters['date_from'] ?? null)
            ? $this->jakartaDayStart((string) $filters['date_from'])
            : null;
        $dateTo = filled($filters['date_to'] ?? null)
            ? $this->jakartaDayEnd((string) $filters['date_to'])
            : null;

        $sum = function (array $events, string $account, string $side) use ($dateFrom, $dateTo): float {
            return round((float) FinancialLedgerEntry::query()
                ->join('financial_journals', 'financial_journals.id', '=', 'financial_ledger_entries.financial_journal_id')
                ->whereIn('financial_journals.event_type', $events)
                ->where('financial_ledger_entries.account_code', $account)
                ->where('financial_ledger_entries.side', $side)
                ->when($dateFrom !== null, fn ($q) => $q->where('financial_journals.occurred_at', '>=', $dateFrom))
                ->when($dateTo !== null, fn ($q) => $q->where('financial_journals.occurred_at', '<=', $dateTo))
                ->sum('financial_ledger_entries.amount'), 2);
        };
        $netAccount = function (array $events, string $account) use ($dateFrom, $dateTo): float {
            $credit = round((float) FinancialLedgerEntry::query()
                ->join('financial_journals', 'financial_journals.id', '=', 'financial_ledger_entries.financial_journal_id')
                ->whereIn('financial_journals.event_type', $events)
                ->where('financial_ledger_entries.account_code', $account)
                ->where('financial_ledger_entries.side', 'credit')
                ->when($dateFrom !== null, fn ($q) => $q->where('financial_journals.occurred_at', '>=', $dateFrom))
                ->when($dateTo !== null, fn ($q) => $q->where('financial_journals.occurred_at', '<=', $dateTo))
                ->sum('financial_ledger_entries.amount'), 2);

            $debit = round((float) FinancialLedgerEntry::query()
                ->join('financial_journals', 'financial_journals.id', '=', 'financial_ledger_entries.financial_journal_id')
                ->whereIn('financial_journals.event_type', $events)
                ->where('financial_ledger_entries.account_code', $account)
                ->where('financial_ledger_entries.side', 'debit')
                ->when($dateFrom !== null, fn ($q) => $q->where('financial_journals.occurred_at', '>=', $dateFrom))
                ->when($dateTo !== null, fn ($q) => $q->where('financial_journals.occurred_at', '<=', $dateTo))
                ->sum('financial_ledger_entries.amount'), 2);

            return round($credit - $debit, 2);
        };
        $allAccount = function (string $account, string $side, bool $respectRange = true) use ($dateFrom, $dateTo): float {
            return round((float) FinancialLedgerEntry::query()
                ->join('financial_journals', 'financial_journals.id', '=', 'financial_ledger_entries.financial_journal_id')
                ->where('financial_ledger_entries.account_code', $account)
                ->where('financial_ledger_entries.side', $side)
                ->when($respectRange && $dateFrom !== null, fn ($q) => $q->where('financial_journals.occurred_at', '>=', $dateFrom))
                ->when($respectRange && $dateTo !== null, fn ($q) => $q->where('financial_journals.occurred_at', '<=', $dateTo))
                ->sum('financial_ledger_entries.amount'), 2);
        };

        // Saldo adalah akumulasi sejak awal, bukan delta periode berjalan.
        $tutorCredits = $allAccount('tutor_payable', 'credit', false);
        $tutorDebits = $allAccount('tutor_payable', 'debit', false);
        // Clawback account: the tutor was already paid when a session refund
        // was decided, so the platform books a receivable instead of pushing
        // tutor_payable negative.
        $tutorReceivableDebits = $allAccount('tutor_receivable', 'debit', false);
        $tutorReceivableCredits = $allAccount('tutor_receivable', 'credit', false);

        return [
            'payments_received' => $sum(['payment_received'], 'customer_funds', 'credit'),
            'platform_revenue' => $netAccount(['booking_settled', 'refund_session_adjusted'], 'platform_revenue'),
            'refunds_completed' => $sum(['refund_paid', 'refund_wallet_credited'], 'refunds_payable', 'debit'),
            // Payout yang dibalik bank mengembalikan hak tutor, jadi harus
            // mengurangi total pencairan yang benar-benar keluar.
            'payouts_completed' => round(
                $sum(['payout_completed'], 'tutor_payable', 'debit')
                - $sum(['payout_reversed'], 'tutor_payable', 'credit'),
                2
            ),
            'tutor_payable_balance' => round($tutorCredits - $tutorDebits, 2),
            'tutor_receivable_balance' => round($tutorReceivableDebits - $tutorReceivableCredits, 2),
        ];
    }
}
