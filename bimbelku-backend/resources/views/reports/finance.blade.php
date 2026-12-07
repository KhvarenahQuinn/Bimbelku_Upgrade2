<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<style>
  @page { margin: 24px 26px 34px 26px; }
  body { font-family: DejaVu Sans, sans-serif; color: #172033; font-size: 8.5px; line-height: 1.35; margin: 0; }
  .muted { color: #64748b; }
  .header-table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
  .header-table td { vertical-align: top; }
  .header-left { width: 56%; padding-right: 12px; }
  .header-right { width: 44%; }
  .header-left h1 { font-size: 18px; margin: 0 0 4px; color: #0f172a; letter-spacing: -0.2px; }
  .header-subtitle { font-size: 9px; color: #475569; margin: 0; }
  .meta-box { border: 1px solid #cbd5e1; background: #f8fafc; border-radius: 6px; padding: 7px 10px; }
  .meta-table { width: 100%; border-collapse: collapse; font-size: 8px; }
  .meta-table td { padding: 1.5px 0; vertical-align: top; }
  .meta-label { width: 82px; color: #64748b; font-weight: bold; }
  .meta-value { color: #0f172a; font-weight: bold; }
  .warn-bar { width: 100%; border-collapse: collapse; margin: 0 0 8px; background: #fffbeb; border: 1px solid #fcd34d; border-radius: 6px; }
  .warn-bar td { padding: 6px 10px; font-size: 8px; color: #92400e; font-weight: bold; }
  .section-title { font-size: 8.5px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.4px; color: #475569; margin: 0 0 5px; }
  .summary { width: 100%; margin: 0 0 10px; border-collapse: separate; border-spacing: 5px 0; }
  .summary td { width: 20%; border: 1px solid #dbe4ef; background: #f8fafc; border-radius: 6px; padding: 7px 8px; vertical-align: top; }
  .summary .kpi-label { font-size: 7.5px; text-transform: uppercase; color: #475569; font-weight: bold; }
  .summary strong { display: block; margin-top: 4px; font-size: 10.5px; color: #0f172a; }
  .filter-bar { width: 100%; border-collapse: collapse; margin: 0 0 8px; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 6px; }
  .filter-bar td { padding: 6px 10px; font-size: 8.5px; color: #1e3a8a; }
  .filter-bar .filter-title { font-weight: bold; text-transform: uppercase; font-size: 8px; letter-spacing: 0.3px; }
  .filter-bar .filter-metrics { text-align: right; }
  .filter-bar strong { color: #0f172a; }
  table.data { width: 100%; border-collapse: collapse; table-layout: fixed; }
  table.data thead { display: table-header-group; }
  table.data tr { page-break-inside: avoid; }
  table.data th { background: #0f172a; color: #ffffff; text-align: left; padding: 6px 6px; font-size: 8px; font-weight: bold; overflow-wrap: break-word; word-wrap: break-word; }
  table.data td { border-bottom: 1px solid #e2e8f0; vertical-align: top; padding: 6px 6px; overflow-wrap: break-word; word-wrap: break-word; }
  table.data tbody tr:nth-child(even) { background: #fafbfd; }
  table.data th.amount, table.data td.amount { text-align: right; }
  .badge { display: inline-block; margin-top: 3px; padding: 1px 5px; border-radius: 4px; background: #f1f5f9; color: #334155; font-size: 7px; font-weight: bold; }
  .entry { display: block; margin-bottom: 2px; line-height: 1.3; }
  .mono { font-size: 7.5px; color: #475569; }
  .empty-state { color: #94a3b8; font-style: italic; }
  footer { position: fixed; bottom: -22px; left: 0; right: 0; border-top: 1px solid #e2e8f0; padding-top: 4px; color: #64748b; font-size: 7.5px; }
  .footer-table { width: 100%; border-collapse: collapse; }
  .footer-right { text-align: right; font-weight: bold; color: #334155; }
  .page-number::after { content: counter(page); }
</style>
</head>
<body>
@php
  $generatedWib = $generatedAt->timezone('Asia/Jakarta')->format('d M Y H:i');
  $periodLabel = $filterLabels['period'] ?? 'Semua periode';
  $eventLabel = $filterLabels['event_type'] ?? 'Semua jenis transaksi';
  $accountLabel = $filterLabels['account_code'] ?? 'Semua akun buku besar';
  $keywordLabel = $filterLabels['q'] ?? null;
  $amountRangeLabel = $filterLabels['amount_range'] ?? null;
  $sideLabel = $filterLabels['side'] ?? null;
  $sortLabel = $filterLabels['sort'] ?? 'Terbaru';
  $filteredCount = (int) ($filteredSummary['count'] ?? $rows->count());
  $filteredTotal = (float) ($filteredSummary['total_amount'] ?? $rows->sum('total_debit'));
  $filteredDebit = (float) ($filteredSummary['total_debit'] ?? $filteredTotal);
  $filteredCredit = (float) ($filteredSummary['total_credit'] ?? $filteredDebit);
  $filteredBalanced = (bool) ($filteredSummary['is_balanced'] ?? (abs($filteredDebit - $filteredCredit) < 0.01));
  $globalBalanced = (bool) ($ledgerBalance['is_balanced'] ?? true);
  $maxRowsLimit = (int) ($maxExportRows ?? 2000);
  $truncated = (bool) ($isTruncated ?? ($filteredCount > $maxRowsLimit));
  $hasTutorReceivable = (float) ($summary['tutor_receivable_balance'] ?? 0) > 0;
@endphp

<table class="header-table">
  <tr>
    <td class="header-left">
      <h1>Laporan keuangan BimbelKu</h1>
      <p class="header-subtitle">Catatan permanen transaksi keuangan · Maksimal 2.000 jurnal per ekspor · {{ $globalBalanced ? 'Buku besar seimbang (Debit = Kredit)' : 'Buku besar perlu pemeriksaan' }}</p>
    </td>
    <td class="header-right">
      <div class="meta-box">
        <table class="meta-table">
          <tr><td class="meta-label">Dibuat</td><td class="meta-value">{{ $generatedWib }} WIB</td></tr>
          <tr><td class="meta-label">Periode</td><td class="meta-value">{{ $periodLabel }}</td></tr>
          <tr><td class="meta-label">Jenis</td><td class="meta-value">{{ $eventLabel }}</td></tr>
          <tr><td class="meta-label">Akun</td><td class="meta-value">{{ $accountLabel }}</td></tr>
          @if ($keywordLabel)
            <tr><td class="meta-label">Kata kunci</td><td class="meta-value">{{ $keywordLabel }}</td></tr>
          @endif
          @if ($amountRangeLabel)
            <tr><td class="meta-label">Rentang nominal</td><td class="meta-value">{{ $amountRangeLabel }}</td></tr>
          @endif
          @if ($sideLabel)
            <tr><td class="meta-label">Sisi entri</td><td class="meta-value">{{ $sideLabel }}</td></tr>
          @endif
          <tr><td class="meta-label">Urutan</td><td class="meta-value">{{ $sortLabel }}</td></tr>
        </table>
      </div>
    </td>
  </tr>
</table>

<p class="section-title">Ringkasan periode (semua akun)</p>
<table class="summary">
  <tr>
    <td><span class="kpi-label">Pembayaran diterima</span><strong>Rp {{ number_format($summary['payments_received'], 0, ',', '.') }}</strong></td>
    <td><span class="kpi-label">Pendapatan platform</span><strong>Rp {{ number_format($summary['platform_revenue'], 0, ',', '.') }}</strong></td>
    <td><span class="kpi-label">Refund selesai</span><strong>Rp {{ number_format($summary['refunds_completed'], 0, ',', '.') }}</strong></td>
    <td><span class="kpi-label">Pencairan tutor</span><strong>Rp {{ number_format($summary['payouts_completed'], 0, ',', '.') }}</strong></td>
    <td><span class="kpi-label">Hak tutor tersisa</span><strong>Rp {{ number_format($summary['tutor_payable_balance'], 0, ',', '.') }}</strong></td>
    @if ($hasTutorReceivable)
      <td><span class="kpi-label">Piutang clawback tutor</span><strong>Rp {{ number_format($summary['tutor_receivable_balance'], 0, ',', '.') }}</strong></td>
    @endif
  </tr>
</table>

@if ($truncated)
<table class="warn-bar">
  <tr>
    <td>Peringatan batas ekspor: dokumen ini menampilkan {{ number_format($maxRowsLimit, 0, ',', '.') }} jurnal pertama dari total {{ number_format($filteredCount, 0, ',', '.') }} jurnal terfilter. Angka pada ringkasan di atas mencakup seluruh jurnal terfilter.</td>
  </tr>
</table>
@endif

<table class="filter-bar">
  <tr>
    <td class="filter-title">Ringkasan hasil filter <span style="font-weight: normal; text-transform: none;">(akumulasi sisi jurnal double-entry, bukan omzet bersih)</span></td>
    <td class="filter-metrics">
      Jumlah jurnal: <strong>{{ number_format($filteredCount, 0, ',', '.') }} jurnal</strong>
      &nbsp;&nbsp;|&nbsp;&nbsp;
      Total nominal terfilter: <strong>Rp {{ number_format($filteredTotal, 0, ',', '.') }}</strong>
      &nbsp;&nbsp;|&nbsp;&nbsp;
      Total Debit / Kredit: <strong>Rp {{ number_format($filteredDebit, 0, ',', '.') }} / Rp {{ number_format($filteredCredit, 0, ',', '.') }} ({{ $filteredBalanced ? 'Seimbang' : 'Tidak seimbang' }})</strong>
    </td>
  </tr>
</table>

<table class="data">
  <colgroup>
    <col style="width: 11%;">
    <col style="width: 16%;">
    <col style="width: 15%;">
    <col style="width: 15%;">
    <col style="width: 20%;">
    <col style="width: 15%;">
    <col style="width: 8%;">
  </colgroup>
  <thead>
    <tr>
      <th style="width: 11%;">Waktu</th>
      <th style="width: 16%;">Jenis &amp; referensi</th>
      <th style="width: 15%;">Pengguna</th>
      <th style="width: 15%;">Referensi Xendit</th>
      <th style="width: 20%;">Keterangan &amp; UUID</th>
      <th style="width: 15%;">Entri buku besar</th>
      <th class="amount" style="width: 8%;">Nominal</th>
    </tr>
  </thead>
  <tbody>
  @forelse ($rows as $row)
    @php
      $eventDisplay = $row->event_type_label ?? \App\Http\Controllers\Api\AdminFinanceReportController::eventTypeLabel((string) $row->event_type);
      $referenceDisplay = $row->reference_label ?: ($row->reference_id ? (class_basename($row->reference_type ?? '') ?: 'Referensi').' #'.$row->reference_id : 'Tanpa referensi');
    @endphp
    <tr>
      <td>{{ $row->occurred_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</td>
      <td>
        <strong>{{ $eventDisplay }}</strong><br>
        <span class="muted">{{ $referenceDisplay }}</span>
        @if ($row->payment_channel)
          <br><span class="badge">{{ $row->payment_channel }}</span>
        @endif
      </td>
      <td>
        @if ($row->user_name)
          <strong>{{ $row->user_name }}</strong>
          @if ($row->user_email)
            <br><span class="muted">{{ $row->user_email }}</span>
          @endif
        @else
          <span class="empty-state">Sistem</span>
        @endif
      </td>
      <td>
        @forelse ($row->external_references ?? [] as $reference)
          <span class="entry"><span class="muted">{{ $reference['label'] }}:</span> <span class="mono">{{ $reference['value'] }}</span></span>
        @empty
          <span class="empty-state">Tidak ada referensi</span>
        @endforelse
      </td>
      <td>
        {{ $row->description }}<br>
        <span class="mono">{{ $row->uuid }}</span>
      </td>
      <td>
        @foreach ($row->entries as $entry)
          @php
            $accountDisplay = $entry->account_label ?? \App\Http\Controllers\Api\AdminFinanceReportController::accountCodeLabel((string) $entry->account_code);
            $sideDisplay = $entry->side === 'debit' ? 'Debit' : 'Kredit';
          @endphp
          <span class="entry"><strong>{{ $accountDisplay }}</strong> · {{ $sideDisplay }} · Rp {{ number_format((float) $entry->amount, 0, ',', '.') }}</span>
        @endforeach
      </td>
      <td class="amount"><strong>Rp {{ number_format((float) $row->total_debit, 0, ',', '.') }}</strong></td>
    </tr>
  @empty
    <tr><td colspan="7" class="empty-state" style="text-align: center; padding: 14px;">Tidak ada transaksi untuk filter ini.</td></tr>
  @endforelse
  </tbody>
</table>

<footer>
  <table class="footer-table">
    <tr>
      <td>Laporan keuangan BimbelKu · Catatan jurnal permanen</td>
      <td class="footer-right">Halaman <span class="page-number"></span></td>
    </tr>
  </table>
</footer>
</body>
</html>
