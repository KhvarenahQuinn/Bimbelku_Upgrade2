import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";

test("all 4 Admin Finance tabs and expired student transaction details stay aligned with audit contract", async () => {
  const [payments, refunds, report, payouts, history] = await Promise.all([
    readFile(new URL("../pages/admin/PaymentVerification.tsx", import.meta.url), "utf8"),
    readFile(new URL("../pages/admin/RefundManagement.tsx", import.meta.url), "utf8"),
    readFile(new URL("../components/FinancialTransactionsReport.tsx", import.meta.url), "utf8"),
    readFile(new URL("../pages/admin/FinanceReport.tsx", import.meta.url), "utf8"),
    readFile(new URL("../pages/students/TransactionHistory.tsx", import.meta.url), "utf8"),
  ]);

  // 1. Tab Pembayaran & Kanal Xendit Aktif polish
  assert.match(payments, /partially_refunded/);
  assert.match(payments, /display_amount/);
  assert.match(payments, /payment_channel_label/);
  assert.match(payments, /gateway_session_id/);
  assert.match(payments, /Transfer manual & pembayaran otomatis Xendit/);
  assert.match(payments, /Default Merchant \(24 kanal publik\)/);
  assert.match(payments, /pilihan kanal pada halaman pembayaran Xendit tetap mengikuti pengaturan akun merchant Xendit/);

  // 2. Tab Refund
  assert.match(refunds, /Metode asal \/ transfer \(30 hari\)/);
  assert.match(refunds, /value="Sesuai sistem"/);
  assert.match(refunds, /item\.refund_code/);
  assert.match(refunds, /Filter tujuan refund/);
  assert.match(refunds, /is_partial_refund/);

  // 3. Tab Laporan & Copy UUID
  assert.match(report, /akumulasi seluruh baris jurnal/);
  assert.match(report, /Seimbang · Debit = Kredit/);
  assert.match(report, /Salin UUID jurnal/);

  // 4. Tab Pencairan (search, pagination, WD-..., masked account, never raw account_number)
  assert.match(payouts, /payoutCode/);
  assert.match(payouts, /maskedAccountNumber/);
  assert.match(payouts, /Maksimal 25 data per halaman/);
  assert.doesNotMatch(payouts, /\.account_number/);

  // 5. Expired / Unpaid TransactionHistory detail modal scoped via isTerminalUnpaid
  assert.match(history, /const isTerminalUnpaid = \["expired", "cancelled", "failed"\]\.includes\(selectedOrder\.status\)/);
  assert.match(history, /Nomor Invoice/);
  assert.match(history, /Referensi Xendit/);
  assert.match(history, /Belum ada sesi pembayaran Xendit/);
  assert.match(history, /Tagihan eksternal \(kedaluwarsa\)/);
  assert.match(history, /Batas waktu pembayaran/);
  assert.match(history, /isReceiptEligible\(selectedOrder\)/);
});
