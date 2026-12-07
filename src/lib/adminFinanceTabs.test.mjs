import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";

test("all 4 Admin Finance tabs and expired student transaction details stay aligned with audit contract", async () => {
  const [payments, refunds, report, payouts, history, httpClient] = await Promise.all([
    readFile(new URL("../pages/admin/PaymentVerification.tsx", import.meta.url), "utf8"),
    readFile(new URL("../pages/admin/RefundManagement.tsx", import.meta.url), "utf8"),
    readFile(new URL("../components/FinancialTransactionsReport.tsx", import.meta.url), "utf8"),
    readFile(new URL("../pages/admin/FinanceReport.tsx", import.meta.url), "utf8"),
    readFile(new URL("../pages/students/TransactionHistory.tsx", import.meta.url), "utf8"),
    readFile(new URL("./http.ts", import.meta.url), "utf8"),
  ]);

  // 1. Tab Pembayaran & Kanal Xendit Aktif (t-20261207-09 + t-20261207-14)
  assert.match(payments, /partially_refunded/);
  assert.match(payments, /display_amount/);
  assert.match(payments, /payment_channel_label/);
  assert.match(payments, /gateway_session_id/);
  assert.match(payments, /Transfer manual & pembayaran otomatis Xendit/);
  assert.match(payments, /Default Merchant \(24 kanal publik\)/);
  assert.match(payments, /pilihan kanal pada halaman pembayaran Xendit tetap mengikuti pengaturan akun merchant Xendit/);
  assert.match(payments, /value: "failed", label: "Gagal"/);
  assert.match(payments, /hasChannelChanges/);
  assert.match(payments, /Simpan perubahan kanal Xendit aktif\?/);
  assert.match(payments, /\/admin\/finance\/payments\$\{query/);
  assert.match(payments, /sr-only/);

  // 2. Tab Refund (t-20261207-09 + t-20261207-14)
  assert.match(refunds, /Metode asal \/ transfer \(30 hari\)/);
  assert.match(refunds, /value="Sesuai sistem"/);
  assert.match(refunds, /item\.refund_code/);
  assert.match(refunds, /Filter tujuan refund/);
  assert.match(refunds, /is_partial_refund/);
  assert.match(refunds, /Sinkronkan status Xendit/);
  assert.match(refunds, /Coba ulang refund ke metode pembayaran asal\?/);
  assert.match(refunds, /Salin kode refund/);
  assert.match(refunds, /Salin ID Refund Xendit/);
  assert.doesNotMatch(refunds, /destination_method:\s*"bimbelku_balance",\s*notes:/);

  // 3. Tab Laporan (t-20261207-09 + t-20261207-14)
  assert.match(report, /akumulasi seluruh baris jurnal/);
  assert.match(report, /Seimbang · Debit = Kredit/);
  assert.match(report, /Salin UUID jurnal/);
  assert.match(report, /buildDefaultFilters/);
  assert.match(report, /Sisi entri/);
  assert.match(report, /Piutang clawback tutor/);
  assert.match(report, /Nominal minimum/);
  assert.match(report, /Nominal maksimum/);
  assert.match(report, /Nominal terbesar/);
  assert.match(report, /Nominal terkecil/);
  assert.doesNotMatch(report, /Nilai minimum/);
  assert.match(report, /disabled=\{exportingPdf \|\| exportingExcel \|\| hasUnappliedChanges\}/);
  assert.match(report, /ResponsiveSelect/);
  assert.match(report, /Tampilkan semua periode/);

  // 4. Tab Pencairan & http.ts force-fail idempotency (t-20261207-09 + t-20261207-14)
  assert.match(payouts, /payoutCode/);
  assert.match(payouts, /maskedAccountNumber/);
  assert.match(payouts, /Maksimal 25 data per halaman/);
  assert.doesNotMatch(payouts, /\.account_number/);
  assert.match(payouts, /paid_count_7days/);
  assert.match(payouts, /\/admin\/finance\/payouts\/\$\{forceFailing\.id\}\/force-fail/);
  assert.match(payouts, /Salin kode pencairan/);
  assert.match(payouts, /Salin referensi Xendit/);
  assert.match(payouts, /Atur ulang filter/);
  assert.match(httpClient, /\\\/admin\\\/finance\\\/payouts\\\/\\d\+\\\/force-fail\$/);

  // 5. Expired / Unpaid TransactionHistory detail modal scoped via isTerminalUnpaid
  assert.match(history, /const isTerminalUnpaid = \["expired", "cancelled", "failed"\]\.includes\(selectedOrder\.status\)/);
  assert.match(history, /Nomor Invoice/);
  assert.match(history, /Referensi Xendit/);
  assert.match(history, /Belum ada sesi pembayaran Xendit/);
  assert.match(history, /Tagihan eksternal \(kedaluwarsa\)/);
  assert.match(history, /Batas waktu pembayaran/);
  assert.match(history, /isReceiptEligible\(selectedOrder\)/);
});
