<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<style>
  @page { margin: 28px 30px 42px 30px; }
  body { font-family: DejaVu Sans, sans-serif; color: #0f172a; font-size: 10px; line-height: 1.45; margin: 0; }
  .muted { color: #64748b; }
  .header-table { width: 100%; border-collapse: collapse; border-bottom: 2px solid #0f172a; padding-bottom: 12px; margin-bottom: 16px; }
  .header-table td { vertical-align: top; padding-bottom: 12px; }
  .brand-title { font-size: 20px; font-weight: bold; color: #0f172a; margin: 0; letter-spacing: -0.3px; }
  .doc-title { font-size: 13px; font-weight: bold; color: #1e293b; margin: 4px 0 2px; }
  .doc-subtitle { font-size: 8.5px; color: #475569; margin: 0; }
  .status-cell { text-align: right; }
  .status-badge { display: inline-block; padding: 6px 12px; border-radius: 6px; font-size: 10px; font-weight: bold; letter-spacing: 0.6px; text-transform: uppercase; border: 1.5px solid #047857; background: #ecfdf5; color: #065f46; }
  .status-refund-pending { border-color: #b45309; background: #fffbeb; color: #92400e; }
  .status-refunded { border-color: #6d28d9; background: #f5f3ff; color: #5b21b6; }
  .notice-box { margin: 0 0 14px; padding: 9px 12px; border-radius: 6px; border: 1px solid #f59e0b; background: #fffbeb; color: #78350f; font-size: 9px; font-weight: bold; }
  .notice-box.refunded { border-color: #8b5cf6; background: #f5f3ff; color: #4c1d95; }
  .meta-box { width: 100%; border-collapse: collapse; margin-bottom: 16px; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; }
  .meta-box td { width: 50%; padding: 8px 12px; vertical-align: top; border-bottom: 1px solid #e2e8f0; }
  .meta-box tr:last-child td { border-bottom: none; }
  .meta-label { display: block; font-size: 8px; text-transform: uppercase; letter-spacing: 0.4px; color: #64748b; font-weight: bold; margin-bottom: 2px; }
  .meta-value { display: block; font-size: 10px; font-weight: bold; color: #0f172a; word-break: break-word; }
  .section-title { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px; color: #475569; margin: 0 0 6px; }
  table.detail { width: 100%; border-collapse: collapse; margin-bottom: 16px; border: 1px solid #cbd5e1; }
  table.detail th { background: #0f172a; color: #ffffff; text-align: left; padding: 8px 10px; font-size: 9px; font-weight: bold; }
  table.detail td { padding: 8px 10px; border-top: 1px solid #e2e8f0; vertical-align: top; }
  table.detail th.amount, table.detail td.amount { text-align: right; white-space: nowrap; }
  .summary-table { width: 100%; border-collapse: collapse; margin-bottom: 18px; border: 1px solid #cbd5e1; }
  .summary-table td { padding: 7px 10px; border-bottom: 1px solid #e2e8f0; font-size: 9.5px; }
  .summary-table tr:last-child td { border-bottom: none; }
  .summary-table td.amount { text-align: right; font-weight: bold; white-space: nowrap; }
  .summary-total td { background: #f1f5f9; font-weight: bold; font-size: 10.5px; color: #0f172a; }
  .footer { position: fixed; bottom: -22px; left: 0; right: 0; border-top: 1px solid #cbd5e1; padding-top: 6px; font-size: 8px; color: #64748b; }
  .footer-table { width: 100%; border-collapse: collapse; }
  .footer-right { text-align: right; }
</style>
</head>
<body>
@php
  $tone = $receipt['receipt_status_tone'] ?? 'paid';
  $badgeClass = $tone === 'refund_pending'
    ? 'status-badge status-refund-pending'
    : ($tone === 'refunded' ? 'status-badge status-refunded' : 'status-badge');
  $kindLabel = $receipt['order_kind'] === 'cheap_class' ? 'Kelas Bersama' : 'Paket Belajar';
  $printedWib = $generatedAt->timezone('Asia/Jakarta')->format('d M Y, H:i').' WIB';
@endphp

<table class="header-table">
  <tr>
    <td>
      <p class="brand-title">BimbelKu</p>
      <p class="doc-title">Kuitansi Pembayaran</p>
      <p class="doc-subtitle">Bukti Pembayaran Internal (Bukan Faktur Pajak)</p>
    </td>
    <td class="status-cell">
      <span class="{{ $badgeClass }}">{{ $receipt['receipt_status_label'] }}</span>
    </td>
  </tr>
</table>

@if ($tone === 'refund_pending')
  <div class="notice-box">
    Status transaksi saat ini sedang dalam proses pengembalian dana (refund). Kuitansi ini mencatat pembayaran awal yang pernah diterima sistem.
  </div>
@elseif ($tone === 'refunded')
  <div class="notice-box refunded">
    Transaksi ini telah selesai dikembalikan (refund). Kuitansi ini merupakan arsip bukti pembayaran awal dan bukan bukti tagihan aktif.
  </div>
@endif

<table class="meta-box">
  <tr>
    <td>
      <span class="meta-label">Nomor Pesanan</span>
      <span class="meta-value">{{ $receipt['order_code'] }}</span>
    </td>
    <td>
      <span class="meta-label">Waktu Pembayaran</span>
      <span class="meta-value">{{ $receipt['paid_at_wib_label'] ?? '-' }}</span>
    </td>
  </tr>
  <tr>
    <td>
      <span class="meta-label">Nama Murid</span>
      <span class="meta-value">{{ $student?->name ?? 'Murid BimbelKu' }}</span>
      @if ($student?->email)
        <span class="muted" style="font-size: 8.5px;">{{ $student->email }}</span>
      @endif
    </td>
    <td>
      <span class="meta-label">Metode pembayaran</span>
      <span class="meta-value">{{ $receipt['payment_channel_label'] }}</span>
    </td>
  </tr>
  <tr>
    <td colspan="2">
      <span class="meta-label">Referensi Pembayaran / Xendit</span>
      <span class="meta-value">{{ $receipt['payment_reference'] ?? 'Pembayaran internal BimbelKu' }}</span>
    </td>
  </tr>
</table>

<p class="section-title">Detail Layanan Belajar</p>
<table class="detail">
  <thead>
    <tr>
      <th style="width: 28%;">Jenis / Paket</th>
      <th style="width: 32%;">Mata Pelajaran</th>
      <th style="width: 20%;">Mode Belajar</th>
      <th class="amount" style="width: 20%;">Total Tagihan</th>
    </tr>
  </thead>
  <tbody>
    <tr>
      <td>
        <strong>{{ $kindLabel }}</strong>
        @if ($receipt['package_name'])
          <br><span class="muted">{{ $receipt['package_name'] }}</span>
        @endif
      </td>
      <td>
        <strong>{{ $receipt['subject'] }}</strong>
        @if ($receipt['tutor_name'] && $receipt['tutor_name'] !== '-')
          <br><span class="muted">Tutor: {{ $receipt['tutor_name'] }}</span>
        @endif
      </td>
      <td>{{ $receipt['learning_mode'] }}</td>
      <td class="amount">Rp {{ number_format((float) $receipt['amount'], 0, ',', '.') }}</td>
    </tr>
  </tbody>
</table>

<p class="section-title">Rincian Pembayaran</p>
<table class="summary-table">
  @if ((float) $receipt['discount_amount'] > 0)
    <tr>
      <td>Subtotal sebelum promo</td>
      <td class="amount">Rp {{ number_format((float) $receipt['subtotal_amount'], 0, ',', '.') }}</td>
    </tr>
    <tr>
      <td>Diskon promo</td>
      <td class="amount">- Rp {{ number_format((float) $receipt['discount_amount'], 0, ',', '.') }}</td>
    </tr>
  @endif
  <tr class="summary-total">
    <td>Total tagihan</td>
    <td class="amount">Rp {{ number_format((float) $receipt['amount'], 0, ',', '.') }}</td>
  </tr>
  <tr>
    <td>Pembayaran via Saldo BimbelKu</td>
    <td class="amount">Rp {{ number_format((float) $receipt['wallet_applied_amount'], 0, ',', '.') }}</td>
  </tr>
  <tr>
    <td>{{ ($receipt['payment_provider'] ?? null) === 'xendit' ? 'Pembayaran Xendit' : (in_array(($receipt['payment_provider'] ?? null), ['manual_transfer', 'wallet_plus_manual_transfer'], true) ? 'Pembayaran via Transfer Manual' : 'Pembayaran via Xendit') }}</td>
    <td class="amount">Rp {{ number_format((float) $receipt['settled_external_amount'], 0, ',', '.') }}</td>
  </tr>
</table>

<div class="footer">
  <table class="footer-table">
    <tr>
      <td>Dokumen ini diterbitkan secara otomatis oleh sistem BimbelKu sebagai bukti pembayaran internal (bukan faktur pajak).</td>
      <td class="footer-right">Dicetak: {{ $printedWib }}</td>
    </tr>
  </table>
</div>
</body>
</html>
