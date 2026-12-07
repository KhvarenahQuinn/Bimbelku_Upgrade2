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
  .status-badge { display: inline-block; padding: 6px 12px; border-radius: 6px; font-size: 10px; font-weight: bold; letter-spacing: 0.6px; text-transform: uppercase; border: 1.5px solid #6d28d9; background: #f5f3ff; color: #5b21b6; }
  .status-partial { border-color: #b45309; background: #fffbeb; color: #92400e; }
  .notice-box { margin: 0 0 14px; padding: 9px 12px; border-radius: 6px; border: 1px solid #8b5cf6; background: #f5f3ff; color: #4c1d95; font-size: 9px; font-weight: bold; }
  .notice-box.partial { border-color: #f59e0b; background: #fffbeb; color: #78350f; }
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
  .summary-total td { background: #f5f3ff; font-weight: bold; font-size: 10.5px; color: #4c1d95; }
  .footer { position: fixed; bottom: -22px; left: 0; right: 0; border-top: 1px solid #cbd5e1; padding-top: 6px; font-size: 8px; color: #64748b; }
  .footer-table { width: 100%; border-collapse: collapse; }
  .footer-right { text-align: right; }
</style>
</head>
<body>
@php
  $tone = $receipt['refund_status_tone'] ?? 'full';
  $badgeClass = $tone === 'partial' ? 'status-badge status-partial' : 'status-badge';
  $kindLabel = ($receipt['order_kind'] ?? 'package') === 'cheap_class' ? 'Kelas Bersama' : 'Paket Belajar';
  $printedWib = $generatedAt->timezone('Asia/Jakarta')->format('d M Y, H:i').' WIB';
  $refundItems = $receipt['refund_items'] ?? [];
@endphp

<table class="header-table">
  <tr>
    <td>
      <p class="brand-title">BimbelKu</p>
      <p class="doc-title">Nota Pengembalian Dana</p>
      <p class="doc-subtitle">Bukti Refund Internal (Bukan Faktur Pajak)</p>
    </td>
    <td class="status-cell">
      <span class="{{ $badgeClass }}">{{ $receipt['refund_status_label'] }}</span>
    </td>
  </tr>
</table>

@if ($tone === 'partial')
  <div class="notice-box partial">
    Sebagian dana dari transaksi ini telah dikembalikan kepada murid. Sisa nilai layanan belajar tetap aktif sesuai status paket/sesi yang berjalan.
  </div>
@else
  <div class="notice-box">
    Pengembalian dana untuk transaksi ini telah selesai diproses oleh sistem BimbelKu.
  </div>
@endif

<table class="meta-box">
  <tr>
    <td>
      <span class="meta-label">Nomor Pesanan</span>
      <span class="meta-value">{{ $receipt['order_code'] }}</span>
    </td>
    <td>
      <span class="meta-label">Waktu Refund Selesai</span>
      <span class="meta-value">{{ $receipt['completed_at_wib_label'] ?? '-' }}</span>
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
      <span class="meta-label">Tujuan Pengembalian Dana</span>
      <span class="meta-value">{{ $receipt['destination_label'] }}</span>
    </td>
  </tr>
  <tr>
    <td>
      <span class="meta-label">Metode Pembayaran Awal</span>
      <span class="meta-value">{{ $receipt['original_payment_channel_label'] ?? ($receipt['payment_channel_label'] ?? '-') }}</span>
    </td>
    <td>
      <span class="meta-label">Waktu Pembayaran Awal</span>
      <span class="meta-value">{{ $receipt['paid_at_wib_label'] ?? '-' }}</span>
    </td>
  </tr>
  <tr>
    <td>
      <span class="meta-label">Referensi Refund</span>
      <span class="meta-value">{{ $receipt['refund_reference'] ?? '-' }}</span>
    </td>
    <td>
      <span class="meta-label">Alasan Pengembalian</span>
      <span class="meta-value">{{ $receipt['refund_reason'] ?? 'Pengembalian dana transaksi' }}</span>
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
      <th class="amount" style="width: 20%;">Nominal Dibayar Awal</th>
    </tr>
  </thead>
  <tbody>
    <tr>
      <td>
        <strong>{{ $kindLabel }}</strong>
        @if (!empty($receipt['package_name']))
          <br><span class="muted">{{ $receipt['package_name'] }}</span>
        @endif
      </td>
      <td>
        <strong>{{ $receipt['subject'] }}</strong>
        @if (!empty($receipt['tutor_name']) && $receipt['tutor_name'] !== '-')
          <br><span class="muted">Tutor: {{ $receipt['tutor_name'] }}</span>
        @endif
      </td>
      <td>{{ $receipt['learning_mode'] }}</td>
      <td class="amount">Rp {{ number_format((float) $receipt['original_amount'], 0, ',', '.') }}</td>
    </tr>
  </tbody>
</table>

<p class="section-title">Rincian Pengembalian Dana</p>
<table class="summary-table">
  <tr>
    <td>Nominal pembayaran awal</td>
    <td class="amount">Rp {{ number_format((float) $receipt['original_amount'], 0, ',', '.') }}</td>
  </tr>
  <tr class="summary-total">
    <td>Total dana dikembalikan</td>
    <td class="amount">Rp {{ number_format((float) $receipt['total_refunded_amount'], 0, ',', '.') }}</td>
  </tr>
  @if ((float) ($receipt['total_wallet_refunded_amount'] ?? 0) > 0)
    <tr>
      <td>Dikembalikan ke Saldo BimbelKu</td>
      <td class="amount">Rp {{ number_format((float) $receipt['total_wallet_refunded_amount'], 0, ',', '.') }}</td>
    </tr>
  @endif
  @if ((float) ($receipt['total_external_refunded_amount'] ?? 0) > 0)
    <tr>
      <td>Dikembalikan ke {{ $receipt['external_destination_label'] ?? 'metode pembayaran asal / rekening' }}</td>
      <td class="amount">Rp {{ number_format((float) $receipt['total_external_refunded_amount'], 0, ',', '.') }}</td>
    </tr>
  @endif
  @if ($tone === 'partial' || (float) ($receipt['net_paid_amount'] ?? 0) > 0)
    <tr>
      <td>Sisa nilai transaksi aktif</td>
      <td class="amount">Rp {{ number_format((float) ($receipt['net_paid_amount'] ?? 0), 0, ',', '.') }}</td>
    </tr>
  @endif
</table>

@if (count($refundItems) > 1)
  <p class="section-title">Riwayat Pengembalian Dana</p>
  <table class="detail">
    <thead>
      <tr>
        <th style="width: 24%;">Referensi</th>
        <th style="width: 34%;">Tujuan</th>
        <th style="width: 22%;">Waktu Selesai</th>
        <th class="amount" style="width: 20%;">Nominal Refund</th>
      </tr>
    </thead>
    <tbody>
      @foreach ($refundItems as $item)
        <tr>
          <td>
            <strong>{{ $item['reference'] }}</strong>
            <br><span class="muted">{{ $item['refund_code'] }}</span>
          </td>
          <td>{{ $item['destination_label'] }}</td>
          <td>{{ $item['completed_at_wib_label'] }}</td>
          <td class="amount">Rp {{ number_format((float) $item['amount'], 0, ',', '.') }}</td>
        </tr>
      @endforeach
    </tbody>
  </table>
@endif

<div class="footer">
  <table class="footer-table">
    <tr>
      <td>Dokumen ini diterbitkan secara otomatis oleh sistem BimbelKu sebagai bukti pengembalian dana internal (bukan faktur pajak).</td>
      <td class="footer-right">Dicetak: {{ $printedWib }}</td>
    </tr>
  </table>
</div>
</body>
</html>
