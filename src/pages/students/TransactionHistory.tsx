import { useEffect, useMemo, useState } from "react";
import { useNavigate } from "react-router-dom";
import {
  AlertCircle,
  Building2,
  CalendarDays,
  CheckCircle2,
  ChevronDown,
  ChevronUp,
  Clock3,
  Copy,
  CreditCard,
  Download,
  FileText,
  Loader2,
  Receipt,
  RefreshCw,
  RotateCcw,
  ShieldCheck,
  WalletCards,
  WifiOff,
  X,
  XCircle,
} from "lucide-react";
import axios from "axios";
import StudentLayout from "@/components/StudentLayout";
import ProtectedImage from "@/components/ProtectedImage";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { formatWibDate, formatWibDateTime } from "@/lib/date";
import http, { getApiError } from "@/lib/http";
import { notify } from "@/lib/notify";

type ErrorType = "network" | "unauthorized" | "forbidden" | "not_found" | "generic" | null;

interface RefundItem {
  id: number;
  status: string;
  amount: number;
  reason: string;
  proof_url?: string;
  processed_at?: string;
  destination_method?: "bank_transfer" | "bimbelku_balance" | "xendit_original" | null;
  destination_bank_name?: string | null;
  destination_account_name?: string | null;
  destination_account_number?: string | null;
  destination_selected_at?: string | null;
  wallet_funded_amount?: number;
  external_funded_amount?: number;
  wallet_settled_amount?: number;
  external_settled_amount?: number;
  supports_auto_refund?: boolean;
  supports_partial_auto_refund?: boolean;
  is_partial_refund?: boolean;
  eligible_for_original_refund?: boolean;
  refund_policy_note?: string | null;
  gateway_status?: string | null;
  gateway_refund_id?: string | null;
  gateway_failure_code?: string | null;
  gateway_failure_message?: string | null;
  gateway_submitted_at?: string | null;
  gateway_processed_at?: string | null;
  last_reconciled_at?: string | null;
  stage?: string | null;
  stage_label?: string | null;
  status_message?: string | null;
  can_switch_to_balance?: boolean;
  is_in_flight?: boolean;
  is_terminal_failure?: boolean;
  timeline?: RefundTimelineStep[];
  created_at?: string;
  updated_at?: string;
}

interface RefundTimelineStep {
  key: string;
  label: string;
  state: "done" | "current" | "pending" | "failed";
  at?: string | null;
  description: string;
}

interface OrderItem {
  id: number;
  order_id: string;
  amount: number;
  status: string;
  created_at: string;
  verified_at?: string;
  gateway_paid_at?: string | null;
  paid_at?: string | null;
  subject: string;
  tutor_name: string;
  type: string;
  learning_mode?: string | null;
  schedule?: string;
  payment_proof_url?: string;
  payment_rejection_reason?: string;
  payment_due_at?: string | null;
  gateway_expires_at?: string | null;
  gateway_session_id?: string | null;
  gateway_payment_id?: string | null;
  gateway_payment_request_id?: string | null;
  duration_hours?: number;
  total_learning_hours?: number;
  order_kind: "cheap_class" | "package" | "booking";
  package_name?: string | null;
  renewal_of_id?: number | null;
  subtotal_amount?: number;
  discount_amount?: number;
  wallet_reserved_amount?: number;
  wallet_applied_amount?: number;
  external_payment_amount?: number;
  external_received_amount?: number;
  settled_external_amount?: number;
  payment_provider?: string | null;
  gateway_channel_code?: string | null;
  payment_channel_label?: string | null;
  supports_auto_refund?: boolean;
  supports_partial_auto_refund?: boolean;
  refund_policy_note?: string | null;
  payment_reference?: string | null;
  xendit_reference?: string | null;
  receipt_eligible?: boolean;
  refund_receipt_eligible?: boolean;
  refund_summary?: {
    refund_status_label?: string;
    refund_status_tone?: "full" | "partial";
    original_payment_channel_label?: string | null;
    original_amount?: number;
    total_refunded_amount?: number;
    total_wallet_refunded_amount?: number;
    total_external_refunded_amount?: number;
    external_destination_label?: string | null;
    net_paid_amount?: number;
    destination_label?: string;
    refund_reference?: string;
    refund_reason?: string;
    completed_at_wib_label?: string;
  } | null;
  enrollment_status?: string | null;
  cheap_class_status?: string | null;
  cheap_class_cancellation_reason?: string | null;
  refund?: RefundItem;
}


interface WalletData {
  balance: number;
  reserved_balance: number;
  total_credit: number;
  currency: string;
  withdrawable: boolean;
  usage: string;
  transactions: Array<{
    id: number;
    type: string;
    direction: "credit" | "debit";
    amount: number;
    balance_after: number;
    description: string;
    order?: { id: number; order_id: string; status: string } | null;
    created_at: string;
  }>;
}

const statusInfo: Record<string, { label: string; className: string; icon: typeof Clock3 }> = {
  pending: { label: "Belum dibayar", className: "bg-orange-50 text-orange-700", icon: Clock3 },
  submitted: { label: "Diperiksa admin", className: "bg-sky-50 text-sky-700", icon: RefreshCw },
  paid: { label: "Diterima", className: "bg-emerald-50 text-emerald-700", icon: CheckCircle2 },
  rejected: { label: "Bukti ditolak", className: "bg-rose-50 text-rose-700", icon: XCircle },
  cancelled: { label: "Dibatalkan", className: "bg-slate-100 text-slate-600", icon: XCircle },
  expired: { label: "Kedaluwarsa", className: "bg-slate-100 text-slate-600", icon: Clock3 },
  refund_pending: { label: "Refund diproses", className: "bg-amber-50 text-amber-700", icon: RotateCcw },
  partially_refunded: { label: "Refund sebagian", className: "bg-violet-50 text-violet-700", icon: CheckCircle2 },
  refunded: { label: "Refund selesai", className: "bg-violet-50 text-violet-700", icon: CheckCircle2 },
};

const isPlaceholderTutor = (name?: string | null) => {
  const normalized = (name || "").trim().toLowerCase();
  return !normalized || [
    "-",
    "tutor diumumkan setelah kelas dikonfirmasi",
    "dicari setelah pembayaran",
    "tutor ditentukan setelah pembayaran",
  ].includes(normalized);
};

const formatTutorDisplay = (name?: string | null) => (isPlaceholderTutor(name) ? "Belum ditentukan" : name!.trim());

const rupiah = (value: number) => new Intl.NumberFormat("id-ID", { style: "currency", currency: "IDR", maximumFractionDigits: 0 }).format(value || 0);
const refundStage = (refund: RefundItem) => {
  if (refund.stage_label) return refund.stage_label;
  const gw = (refund.gateway_status || "").toUpperCase();
  if (refund.status === "paid" || gw === "SUCCEEDED" || gw === "COMPLETED") return "Berhasil";
  if (refund.status === "failed" || refund.is_terminal_failure || ["FAILED", "REJECTED", "CANCELLED", "EXPIRED"].includes(gw)) return "Gagal";
  if (!refund.destination_selected_at) return "Memenuhi syarat";
  if (gw === "SUBMITTING") return "Sedang disiapkan";
  if (refund.gateway_submitted_at && ["REQUESTED", "PENDING", "PROCESSING", "ACCEPTED", "REQUIRES_ACTION"].includes(gw)) return "Sedang diproses";
  if (refund.gateway_submitted_at) return "Dikirim";
  return "Dipilih murid";
};

const timelineTone: Record<RefundTimelineStep["state"], { dot: string; line: string; title: string }> = {
  done: { dot: "bg-emerald-500 text-white", line: "bg-emerald-200", title: "text-slate-900" },
  current: { dot: "bg-violet-600 text-white", line: "bg-violet-200", title: "text-violet-900" },
  pending: { dot: "bg-slate-200 text-slate-500", line: "bg-slate-200", title: "text-slate-400" },
  failed: { dot: "bg-rose-600 text-white", line: "bg-rose-200", title: "text-rose-800" },
};

function RefundTimeline({ steps }: { steps: RefundTimelineStep[] }) {
  return (
    <ol className="mt-4 space-y-0">
      {steps.map((step, index) => {
        const tone = timelineTone[step.state] || timelineTone.pending;
        const isLast = index === steps.length - 1;
        return (
          <li key={step.key} className="flex gap-3">
            <div className="flex flex-col items-center">
              <span className={`grid h-6 w-6 shrink-0 place-items-center rounded-full text-[11px] font-black ${tone.dot}`}>
                {step.state === "done" ? <CheckCircle2 size={13} /> : step.state === "failed" ? <XCircle size={13} /> : index + 1}
              </span>
              {!isLast && <span className={`w-0.5 flex-1 ${tone.line}`} aria-hidden="true" />}
            </div>
            <div className={`min-w-0 ${isLast ? "pb-0" : "pb-4"}`}>
              <p className={`text-xs font-black ${tone.title}`}>{step.label}</p>
              <p className="mt-0.5 text-[11px] leading-4 text-slate-500">{step.description}</p>
              {step.at && <p className="mt-0.5 text-[10px] font-bold text-slate-400">{dateTime(step.at)}</p>}
            </div>
          </li>
        );
      })}
    </ol>
  );
}

const dateTime = (value?: string | null) =>
  formatWibDateTime(value, { dateStyle: "medium", timeStyle: "short", fallback: "Belum tersedia" });

const orderKindLabel = (kind: OrderItem["order_kind"], renewalOfId?: number | null) => kind === "cheap_class"
  ? "Kelas Bersama"
  : renewalOfId
    ? "Perpanjangan Paket"
  : kind === "package"
    ? "Paket Baru"
    : "Privat lama";

const isReceiptEligible = (order: OrderItem) =>
  order.receipt_eligible ?? ["paid", "refund_pending", "partially_refunded", "refunded"].includes(order.status);

const isRefundReceiptEligible = (order: OrderItem) => {
  if (String(order.order_id || "").startsWith("DEMO-RENEW-OLD-")) return false;
  if (typeof order.refund_receipt_eligible === "boolean") return order.refund_receipt_eligible;
  return ["refunded", "partially_refunded"].includes(order.status);
};

const walletAmountFor = (order: OrderItem) =>
  Number(order.wallet_applied_amount || 0) + Number(order.wallet_reserved_amount || 0);

const externalAmountFor = (order: OrderItem) => {
  if (isReceiptEligible(order)) {
    if (typeof order.settled_external_amount === "number") return order.settled_external_amount;
    if (typeof order.external_received_amount === "number" && order.external_received_amount > 0) {
      return order.external_received_amount;
    }
    if (order.payment_provider !== "bimbelku_wallet" && Number(order.amount || 0) > 0) {
      return Math.max(0, Number(order.amount || 0) - Number(order.wallet_applied_amount || 0));
    }
    return 0;
  }
  return order.external_payment_amount ?? Math.max(0, Number(order.amount || 0) - walletAmountFor(order));
};

const parseDownloadFilename = (disposition: unknown, fallback: string) => {
  if (typeof disposition !== "string") return fallback;
  const utf8Match = disposition.match(/filename\*=UTF-8''([^;]+)/i);
  if (utf8Match?.[1]) {
    try {
      return decodeURIComponent(utf8Match[1].trim().replace(/^["']|["']$/g, ""));
    } catch {
      return fallback;
    }
  }
  const plainMatch = disposition.match(/filename="?([^";]+)"?/i);
  return plainMatch?.[1]?.trim() || fallback;
};

const extractBlobErrorMessage = async (err: unknown, fallback: string) => {
  if (axios.isAxiosError(err) && err.response?.data instanceof Blob) {
    try {
      const parsed = JSON.parse(await err.response.data.text()) as { message?: unknown };
      if (typeof parsed?.message === "string" && parsed.message.trim()) {
        return parsed.message;
      }
    } catch {
      // Abaikan respons error non-JSON seperti 502 HTML.
    }
  }
  return getApiError(err, fallback);
};

export default function TransactionHistory() {
  const navigate = useNavigate();
  const [orders, setOrders] = useState<OrderItem[]>([]);
  const [wallet, setWallet] = useState<WalletData>({ balance: 0, reserved_balance: 0, total_credit: 0, currency: "IDR", withdrawable: false, usage: "learning_payments", transactions: [] });
  const [loading, setLoading] = useState(true);
  const [filter, setFilter] = useState("all");
  const [proof, setProof] = useState<string | null>(null);
  const [error, setError] = useState<ErrorType>(null);
  const [refundBank, setRefundBank] = useState<RefundItem | null>(null);
  const [refundBankName, setRefundBankName] = useState("");
  const [refundAccountName, setRefundAccountName] = useState("");
  const [refundAccountNumber, setRefundAccountNumber] = useState("");
  const [refundBankErrors, setRefundBankErrors] = useState<{
    bank_name?: string;
    account_name?: string;
    account_number?: string;
  }>({});
  const [refundSubmitting, setRefundSubmitting] = useState<number | null>(null);
  const [refundChoice, setRefundChoice] = useState<{ refund: RefundItem; method: "bimbelku_balance" | "xendit_original" } | null>(null);
  const [selectedOrder, setSelectedOrder] = useState<OrderItem | null>(null);
  const [downloadingPdfKey, setDownloadingPdfKey] = useState<string | null>(null);
  const [showAllMutations, setShowAllMutations] = useState(false);
  const [expandedRefundIds, setExpandedRefundIds] = useState<Set<number>>(() => new Set());

  useEffect(() => {
    void load();
    // Keep an open history page current so a refund that finishes on the
    // provider side appears without the student reloading the page.
    const refresh = () => {
      if (document.visibilityState === "visible") void load(true);
    };
    const timer = window.setInterval(refresh, 15_000);
    window.addEventListener("focus", refresh);
    document.addEventListener("visibilitychange", refresh);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener("focus", refresh);
      document.removeEventListener("visibilitychange", refresh);
    };
  }, []);

  const load = async (silent = false) => {
    if (!silent) setLoading(true);
    setError(null);
    try {
      const [ordersResponse, walletResponse] = await Promise.all([
        http.get("/orders"),
        http.get("/student/wallet"),
      ]);
      const rawOrders = ordersResponse?.data?.data;
      if (!ordersResponse?.data || typeof ordersResponse.data !== "object" || (rawOrders !== undefined && !Array.isArray(rawOrders))) {
        setOrders([]);
        setError("generic");
        return;
      }
      const rawWallet = walletResponse?.data;
      setOrders(Array.isArray(rawOrders) ? rawOrders : []);
      setWallet({
        balance: Number(rawWallet?.balance || 0),
        reserved_balance: Number(rawWallet?.reserved_balance || 0),
        total_credit: Number(rawWallet?.total_credit || 0),
        currency: typeof rawWallet?.currency === "string" && rawWallet.currency ? rawWallet.currency : "IDR",
        withdrawable: Boolean(rawWallet?.withdrawable),
        usage: typeof rawWallet?.usage === "string" ? rawWallet.usage : "learning_payments",
        transactions: Array.isArray(rawWallet?.transactions) ? rawWallet.transactions : [],
      });
    } catch (err: unknown) {
      if (axios.isAxiosError(err)) {
        if (!err.response) setError("network");
        else if (err.response.status === 401) setError("unauthorized");
        else if (err.response.status === 403) setError("forbidden");
        else if (err.response.status === 404) setError("not_found");
        else setError("generic");
      } else {
        setError("generic");
      }
    } finally {
      if (!silent) setLoading(false);
    }
  };

  const handleRetry = () => { setError(null); void load(); };

  const downloadOrderPdf = async (order: OrderItem, kind: "receipt" | "refund-receipt") => {
    const key = `${kind}-${order.id}`;
    if (downloadingPdfKey !== null) return;
    setDownloadingPdfKey(key);
    const isRefund = kind === "refund-receipt";
    try {
      const response = await http.get<Blob>(`/student/orders/${order.id}/${kind}`, {
        responseType: "blob",
        timeout: 60_000,
      });
      const rawBlob =
        response.data instanceof Blob
          ? response.data
          : new Blob([response.data], { type: "application/pdf" });
      if (rawBlob.size <= 4 || !(await rawBlob.slice(0, 5).text()).startsWith("%PDF-")) {
        throw new Error(
          isRefund
            ? "Berkas nota refund PDF tidak valid. Silakan coba lagi."
            : "Berkas kuitansi PDF tidak valid. Silakan coba lagi.",
        );
      }
      const pdfBlob =
        rawBlob.type === "application/pdf"
          ? rawBlob
          : new Blob([rawBlob], { type: "application/pdf" });
      const prefix = isRefund ? "Nota-Refund-BimbelKu" : "Kuitansi-BimbelKu";
      const fallbackName = `${prefix}-${String(order.order_id || order.id).replace(/[^A-Za-z0-9_-]/g, "")}.pdf`;
      const filename = parseDownloadFilename(response.headers?.["content-disposition"], fallbackName);
      const url = URL.createObjectURL(pdfBlob);
      const link = document.createElement("a");
      link.href = url;
      link.download = filename;
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.setTimeout(() => URL.revokeObjectURL(url), 1000);
      notify.success(
        isRefund
          ? "Nota pengembalian dana (PDF) berhasil diunduh."
          : "Kuitansi pembayaran (PDF) berhasil diunduh.",
      );
    } catch (err: unknown) {
      notify.error(
        err instanceof Error && err.message.startsWith("Berkas ")
          ? err.message
          : await extractBlobErrorMessage(
              err,
              isRefund ? "Nota refund PDF gagal diunduh." : "Kuitansi PDF gagal diunduh.",
            ),
      );
    } finally {
      setDownloadingPdfKey(null);
    }
  };

  const copyReference = async (value: string) => {
    try {
      await navigator.clipboard.writeText(value);
      notify.success("Referensi pembayaran berhasil disalin.");
    } catch {
      notify.error("Gagal menyalin referensi pembayaran.");
    }
  };

  const confirmRefundChoice = async () => {
    if (!refundChoice || refundSubmitting !== null) return;
    const switchAfterFailure = (refundChoice.refund.status === "failed" || refundChoice.refund.is_terminal_failure) && refundChoice.method === "bimbelku_balance";
    if (refundChoice.refund.status !== "pending" && !switchAfterFailure) return;
    setRefundSubmitting(refundChoice.refund.id);
    try {
      const response = await http.post(`/student/refunds/${refundChoice.refund.id}/destination`, {
        destination_method: refundChoice.method,
      });
      notify.success(response.data?.message || "Tujuan refund berhasil dikonfirmasi.");
      setRefundChoice(null);
      await load();
    } catch (err) {
      notify.error(getApiError(err, "Tujuan refund tidak dapat disimpan."));
    } finally {
      setRefundSubmitting(null);
    }
  };

  const openBankRefund = (refund: RefundItem) => {
    const externalRefund = refund.external_funded_amount ?? refund.amount;
    if (externalRefund <= 0.009) {
      notify.warning("Pembayaran ini seluruhnya berasal dari Saldo BimbelKu. Refund wajib kembali ke Saldo BimbelKu dan tidak dapat ditarik ke rekening/e-wallet.");
      return;
    }
    setRefundBank(refund);
    setRefundBankErrors({});
    setRefundBankName(refund.destination_bank_name || "");
    setRefundAccountName(refund.destination_account_name || "");
    setRefundAccountNumber(refund.destination_account_number || "");
  };

  const submitBankRefund = async () => {
    if (!refundBank || refundSubmitting !== null) return;
    const bankName = refundBankName.trim();
    const accountName = refundAccountName.trim();
    const accountNumber = refundAccountNumber.trim();
    const nextErrors: { bank_name?: string; account_name?: string; account_number?: string } = {};
    if (!bankName) nextErrors.bank_name = "Masukkan nama bank atau e-wallet tujuan.";
    if (!accountName) nextErrors.account_name = "Masukkan nama pemilik rekening atau e-wallet.";
    if (!/^\d{6,20}$/.test(accountNumber)) {
      nextErrors.account_number = "Nomor rekening / e-wallet harus 6–20 angka.";
    }
    if (Object.keys(nextErrors).length > 0) {
      setRefundBankErrors(nextErrors);
      notify.error("Periksa data tujuan refund yang belum lengkap.");
      return;
    }
    setRefundBankErrors({});
    setRefundSubmitting(refundBank.id);
    try {
      const response = await http.post(`/student/refunds/${refundBank.id}/destination`, {
        destination_method: "bank_transfer",
        bank_name: bankName,
        account_name: accountName,
        account_number: accountNumber,
      });
      notify.success(response.data?.message || "Tujuan refund berhasil disimpan.");
      setRefundBank(null);
      await load();
    } catch (err) {
      notify.error(getApiError(err, "Tujuan refund tidak dapat disimpan."));
    } finally {
      setRefundSubmitting(null);
    }
  };

  const deduplicatedWalletTransactions = useMemo(() => {
    const captureKeys = new Set<string>();
    for (const tx of wallet.transactions) {
      const isCapture = tx.type === "payment_capture" || tx.description.startsWith("Saldo BimbelKu diterapkan ke tagihan ");
      if (!isCapture) continue;
      const orderCode = tx.order?.order_id || tx.description.replace("Saldo BimbelKu diterapkan ke tagihan ", "").trim();
      if (orderCode) {
        captureKeys.add(`${orderCode}|${Number(tx.amount || 0).toFixed(2)}`);
      }
    }
    return wallet.transactions.filter((tx) => {
      const isReserve = tx.type === "payment_reserve" || tx.description.startsWith("Saldo dialokasikan untuk tagihan ");
      if (!isReserve) return true;
      const orderCode = tx.order?.order_id || tx.description.replace("Saldo dialokasikan untuk tagihan ", "").trim();
      if (!orderCode) return true;
      return !captureKeys.has(`${orderCode}|${Number(tx.amount || 0).toFixed(2)}`);
    });
  }, [wallet.transactions]);

  const WALLET_MUTATIONS_PREVIEW_COUNT = 4;
  const visibleWalletTransactions = showAllMutations
    ? deduplicatedWalletTransactions
    : deduplicatedWalletTransactions.slice(0, WALLET_MUTATIONS_PREVIEW_COUNT);

  const toggleRefundExpanded = (refundId: number) => {
    setExpandedRefundIds((prev) => {
      const next = new Set(prev);
      if (next.has(refundId)) next.delete(refundId);
      else next.add(refundId);
      return next;
    });
  };

  const filtered = useMemo(
    () => filter === "all"
      ? orders
      : orders.filter((order) => filter === "refund"
        ? String(order.status || "").includes("refund")
        : order.status === filter),
    [filter, orders],
  );

  return (
    <StudentLayout title="Riwayat Pembayaran">
      <div className="w-full space-y-6 pb-12">
        <section className="grid gap-4 rounded-[1.75rem] bg-gradient-to-br from-slate-950 to-indigo-950 p-5 text-white sm:rounded-[2rem] sm:p-7 lg:grid-cols-[1fr_20rem] lg:items-end">
          <div><p className="text-xs font-black uppercase tracking-[.2em] text-indigo-200">Keuangan murid</p><h1 className="mt-3 text-2xl font-black sm:text-3xl">Tagihan, transfer, refund, dan saldo</h1><p className="mt-2 text-sm text-indigo-100/70">Semua nominal dan status keputusan admin tercatat di sini.</p><Button onClick={() => void load()} variant="outline" className="mt-5 w-full rounded-xl border-white/20 bg-white/10 text-white hover:bg-white/20 hover:text-white sm:w-auto"><RefreshCw size={16} className="mr-2" />Muat ulang</Button></div>
          <div className="rounded-2xl border border-white/15 bg-white/10 p-5 backdrop-blur-sm"><div className="flex items-center gap-3"><span className="grid h-11 w-11 place-items-center rounded-2xl bg-white/10 text-indigo-200"><WalletCards size={20} /></span><div><p className="text-xs font-black uppercase tracking-wide text-indigo-200">Saldo BimbelKu</p><p className="mt-1 text-2xl font-black">{rupiah(wallet.balance)}</p></div></div>{wallet.reserved_balance > 0 && <p className="mt-3 rounded-xl bg-amber-300/10 px-3 py-2 text-xs font-bold text-amber-100">{rupiah(wallet.reserved_balance)} sedang ditahan untuk pembayaran yang diperiksa.</p>}<p className="mt-3 text-xs leading-5 text-indigo-100/70">Saldo kredit dari refund untuk Paket Belajar atau Kelas Bersama. Saldo tidak dapat ditarik tunai dan seluruh mutasinya tercatat otomatis.</p></div>
        </section>
        {deduplicatedWalletTransactions.length > 0 && (
          <section className="overflow-hidden rounded-[1.5rem] border border-indigo-100 bg-white" data-testid="wallet-mutations-section">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-indigo-100 bg-indigo-50/70 px-4 py-3 sm:px-5">
              <div>
                <p className="text-sm font-black text-indigo-950">Riwayat mutasi Saldo BimbelKu</p>
                <p className="mt-1 text-xs text-indigo-700">Setiap perubahan saldo dibuat oleh sistem dan tidak dapat diedit.</p>
              </div>
              {deduplicatedWalletTransactions.length > WALLET_MUTATIONS_PREVIEW_COUNT && (
                <button
                  type="button"
                  onClick={() => setShowAllMutations((prev) => !prev)}
                  className="inline-flex items-center gap-1.5 rounded-xl border border-indigo-200 bg-white px-3 py-1.5 text-xs font-black text-indigo-700 hover:bg-indigo-50"
                  data-testid="toggle-wallet-mutations"
                >
                  {showAllMutations ? (
                    <>
                      <ChevronUp size={14} />Tampilkan lebih ringkas
                    </>
                  ) : (
                    <>
                      <ChevronDown size={14} />Lihat semua mutasi ({deduplicatedWalletTransactions.length})
                    </>
                  )}
                </button>
              )}
            </div>
            <div className="divide-y divide-slate-100">
              {visibleWalletTransactions.map((transaction) => (
                <div key={transaction.id} className="flex flex-col justify-between gap-3 px-4 py-4 sm:flex-row sm:items-center sm:px-5">
                  <div>
                    <p className="text-sm font-black text-slate-800">{transaction.description}</p>
                    <p className="mt-1 text-xs text-slate-400">{formatWibDateTime(transaction.created_at, { dateStyle: "medium", timeStyle: "short" })}</p>
                  </div>
                  <div className="text-left sm:text-right">
                    <p className={`font-black ${transaction.direction === "debit" ? "text-rose-700" : "text-emerald-700"}`}>{transaction.direction === "debit" ? "−" : "+"}{rupiah(transaction.amount)}</p>
                    <p className="mt-1 text-[11px] text-slate-500">Saldo tersedia setelah mutasi {rupiah(transaction.balance_after)}</p>
                    {transaction.order?.order_id && <p className="mt-1 text-[10px] font-bold text-slate-400">{transaction.order.order_id}</p>}
                  </div>
                </div>
              ))}
            </div>
          </section>
        )}
        <div className="flex gap-2 overflow-x-auto rounded-2xl border border-slate-100 bg-white p-2">
          {[["all", "Semua"], ["pending", "Belum dibayar"], ["submitted", "Diperiksa"], ["paid", "Diterima"], ["rejected", "Ditolak"], ["refund", "Refund"]].map(([value, label]) => <button type="button" key={value} onClick={() => setFilter(value)} className={`shrink-0 whitespace-nowrap rounded-xl px-4 py-2 text-xs font-black ${filter === value ? "bg-indigo-600 text-white" : "text-slate-500 hover:bg-slate-50"}`}>{label}</button>)}
        </div>
        {loading ? (
          <div className="grid min-h-64 place-items-center"><Loader2 className="animate-spin text-indigo-600" /></div>
        ) : error ? (
          <ErrorState type={error} onRetry={handleRetry} />
        ) : filtered.length === 0 ? (
          <div className="rounded-[2rem] border-2 border-dashed border-slate-200 bg-white py-20 text-center"><Receipt className="mx-auto h-10 w-10 text-slate-300" /><p className="mt-3 font-black text-slate-700">Belum ada transaksi</p></div>
        ) : (
          <div className="space-y-4">
            {filtered.map((order) => {
              const status = statusInfo[order.status] || statusInfo.pending;
              const Icon = status.icon;
              const refund = order.refund;
              // Only real refund records belong in the history. Cancelled or
              // rejected attempts must not resurface refund destination cards.
              const showRefund = Boolean(refund) && !["cancelled", "rejected"].includes(refund!.status);
              const isSettledRefund = refund?.status === "paid";
              const isRefundExpanded = Boolean(refund) && (!isSettledRefund || expandedRefundIds.has(refund!.id));
              const walletRefundAmount = isSettledRefund
                ? (refund?.wallet_settled_amount ?? refund?.wallet_funded_amount ?? 0)
                : (refund?.wallet_funded_amount ?? 0);
              const externalRefundAmount = isSettledRefund
                ? (refund?.external_settled_amount ?? refund?.external_funded_amount ?? 0)
                : (refund?.external_funded_amount ?? refund?.amount ?? 0);
              const tenderExternalAmount = refund?.external_funded_amount ?? refund?.amount ?? 0;
              const canBankRefund = tenderExternalAmount > 0.009;
              const isXenditOrder = ["xendit", "wallet_plus_xendit"].includes(order.payment_provider || "");
              const refundSupportsAuto = (refund?.supports_auto_refund ?? order.supports_auto_refund) !== false;
              const eligibleOriginalRefund = refund?.eligible_for_original_refund
                ?? (refundSupportsAuto && (!refund?.is_partial_refund || (refund?.supports_partial_auto_refund ?? order.supports_partial_auto_refund) !== false));
              const refundPolicyNote = refund?.refund_policy_note ?? order.refund_policy_note;
              const canReturnToXenditOrigin = canBankRefund && (!isXenditOrder || eligibleOriginalRefund);
              const isTerminalRefundFailure = Boolean(refund && (refund.is_terminal_failure || refund.status === "failed") && !refund.is_in_flight);
              const canShowFallbackSwitch = Boolean(refund?.can_switch_to_balance && isTerminalRefundFailure);
              return <article key={order.id} className="rounded-[1.5rem] border border-slate-100 bg-white p-4 shadow-sm sm:rounded-[2rem] sm:p-5">
                <div className="flex flex-col justify-between gap-5 md:flex-row md:items-center">
                  <div className="flex min-w-0 gap-4"><div className="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-indigo-50 text-indigo-600"><Receipt /></div><div className="min-w-0"><div className="flex flex-wrap items-center gap-2"><p className="text-[11px] font-bold uppercase tracking-widest text-slate-400">{order.order_id}</p><span className="rounded-full bg-slate-100 px-2 py-1 text-[9px] font-black uppercase tracking-wide text-slate-600">{orderKindLabel(order.order_kind, order.renewal_of_id)}</span></div><h2 className="mt-1 truncate text-lg font-black text-slate-900">{order.subject}</h2><p className="mt-1 text-sm text-slate-500">{isPlaceholderTutor(order.tutor_name) ? order.type : `${order.tutor_name} · ${order.type}`}</p></div></div>
                  <div className="flex flex-wrap items-center justify-between gap-3 md:justify-end"><div><p className="text-left text-xl font-black text-slate-900 md:text-right">{rupiah(order.amount)}</p><p className="mt-1 flex items-center gap-1 text-[11px] text-slate-400 md:justify-end"><CalendarDays size={12} />{formatWibDate(order.created_at, { day: "numeric", month: "short", year: "numeric" })}</p></div><span className={`inline-flex items-center gap-1 rounded-full px-3 py-1.5 text-xs font-bold ${status.className}`}><Icon size={14} />{status.label}</span></div>
                </div>
                {Boolean(walletAmountFor(order)) && (
                  <div className="mt-4 grid grid-cols-2 gap-2 rounded-xl border border-indigo-100 bg-indigo-50 p-3 text-xs">
                    <div>
                      <p className="font-bold text-indigo-500">Saldo BimbelKu</p>
                      <p className="mt-1 font-black text-indigo-800">{rupiah(walletAmountFor(order))}</p>
                    </div>
                    <div>
                      <p className="font-bold text-slate-500">{isReceiptEligible(order) ? "Xendit / Eksternal" : "Transfer eksternal"}</p>
                      <p className="mt-1 font-black text-slate-800">{rupiah(externalAmountFor(order))}</p>
                    </div>
                  </div>
                )}
                {order.payment_rejection_reason && <div className="mt-4 rounded-xl border border-rose-100 bg-rose-50 p-3 text-xs leading-5 text-rose-700">Alasan admin: {order.payment_rejection_reason}</div>}
                {showRefund && order.refund && (
                  <div className="mt-4 rounded-2xl border border-violet-100 bg-violet-50 p-4 text-sm text-violet-950">
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                      <div>
                        <p className="font-black">Refund · {rupiah(order.refund.amount)}</p>
                        <p className="mt-1 text-xs leading-5 text-violet-700">{order.refund.reason}</p>
                      </div>
                      <span className={`w-fit rounded-full px-3 py-1 text-[10px] font-black uppercase tracking-wide shadow-sm ${isTerminalRefundFailure ? "bg-rose-100 text-rose-800" : "bg-white text-violet-700"}`}>
                        {refundStage(order.refund)}
                      </span>
                    </div>

                    {order.refund.status_message && (
                      <p className="mt-3 rounded-xl border border-violet-200 bg-white/80 p-3 text-xs font-semibold leading-5 text-violet-900">{order.refund.status_message}</p>
                    )}

                    {isXenditOrder && !eligibleOriginalRefund && refundPolicyNote && (
                      <p className="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs font-semibold leading-5 text-amber-900" data-testid={`refund-policy-note-${order.id}`}>
                        {refundPolicyNote}
                      </p>
                    )}

                    {isRefundExpanded && (
                      <>
                        {order.refund.timeline?.length ? (
                          <RefundTimeline
                            steps={order.refund.timeline.map((step, index) => (
                              index === 0
                              && (order.status === "refund_pending" || order.refund?.status === "pending")
                              && !order.refund?.destination_method
                              && !order.refund?.destination_selected_at
                                ? {
                                    ...step,
                                    description: "Tiket refund dibuat · Menunggu pilihan tujuan pengembalian dana dari murid",
                                  }
                                : step
                            ))}
                          />
                        ) : (
                          <dl className="mt-3 grid gap-2 rounded-xl border border-violet-200 bg-white/80 p-3 text-xs sm:grid-cols-3">
                            <div><dt className="font-bold text-slate-400">Diajukan</dt><dd className="mt-1 font-black text-slate-700">{dateTime(order.refund.created_at)}</dd></div>
                            <div><dt className="font-bold text-slate-400">Dikirim</dt><dd className="mt-1 font-black text-slate-700">{dateTime(order.refund.gateway_submitted_at)}</dd></div>
                            <div><dt className="font-bold text-slate-400">Diperbarui</dt><dd className="mt-1 font-black text-slate-700">{dateTime(order.refund.last_reconciled_at || order.refund.gateway_processed_at || order.refund.updated_at)}</dd></div>
                          </dl>
                        )}
                        <p className="mt-2 text-[10px] font-bold text-slate-400">Terakhir diperiksa {dateTime(order.refund.last_reconciled_at || order.refund.updated_at)}</p>
                      </>
                    )}

                    {canShowFallbackSwitch && (
                      <div className="mt-3 rounded-xl border border-rose-200 bg-rose-50 p-3">
                        <p className="text-xs font-bold leading-5 text-rose-700">{order.refund.gateway_failure_message || "Pengembalian dana otomatis gagal. Pindahkan ke Saldo BimbelKu agar dana tetap kembali."}</p>
                        <Button
                          type="button"
                          size="sm"
                          onClick={() => setRefundChoice({ refund: order.refund!, method: "bimbelku_balance" })}
                          disabled={refundSubmitting === order.refund.id}
                          className="mt-2 min-h-11 w-full rounded-xl bg-rose-600 text-left hover:bg-rose-700 sm:w-auto"
                        >
                          {refundSubmitting === order.refund.id ? <Loader2 size={16} className="mr-2 shrink-0 animate-spin" /> : <WalletCards size={16} className="mr-2 shrink-0" />}
                          Pindahkan ke Saldo BimbelKu
                        </Button>
                        <p className="mt-2 rounded-lg bg-white/80 px-2 py-1.5 text-[11px] font-medium leading-4 text-slate-600">
                          Saldo BimbelKu dapat langsung digunakan untuk pembelian paket les berikutnya, namun tidak dapat ditarik kembali (non-cashable) ke rekening bank/e-wallet.
                        </p>
                      </div>
                    )}

                    {walletRefundAmount > 0 && (
                      <div className="mt-3 rounded-xl border border-indigo-100 bg-indigo-50/80 p-3 text-xs leading-5 text-indigo-950">
                        <p className="font-black">{isSettledRefund ? "Rincian penyelesaian refund" : "Sumber pembayaran refund"}</p>
                        {isSettledRefund ? (
                          <p className="mt-1">
                            {walletRefundAmount > 0 && externalRefundAmount > 0
                              ? `${rupiah(walletRefundAmount)} dikembalikan ke Saldo BimbelKu · ${rupiah(externalRefundAmount)} ke metode asal / rekening.`
                              : `${rupiah(walletRefundAmount)} dikembalikan ke Saldo BimbelKu.`}
                          </p>
                        ) : canBankRefund ? (
                          <p className="mt-1">{rupiah(walletRefundAmount)} berasal dari Saldo BimbelKu dan <strong>selalu kembali ke saldo</strong>. Hanya {rupiah(externalRefundAmount)} yang berasal dari pembayaran eksternal dan mengikuti jalur pengembalian kanal pembayaran.</p>
                        ) : (
                          <p className="mt-1">Seluruh {rupiah(walletRefundAmount)} berasal dari Saldo BimbelKu, jadi refund wajib kembali ke Saldo BimbelKu dan tidak dapat dicairkan ke rekening/e-wallet.</p>
                        )}
                      </div>
                    )}

                    {order.refund.status === "pending" && !order.refund.destination_selected_at && (
                      <div className="mt-4 rounded-xl border border-violet-200 bg-white p-3">
                        <p className="font-black text-slate-900">Mau menerima refund ke mana?</p>
                        <p className="mt-1 text-xs leading-5 text-slate-500">Pilih dulu lalu konfirmasi. Saldo BimbelKu tidak dapat ditarik tunai. Bagian pembayaran yang berasal dari saldo selalu kembali ke saldo.</p>
                        <div className="mt-3 grid gap-2 sm:grid-cols-2">
                          <div className="min-w-0">
                            <Button
                              type="button"
                              onClick={() => setRefundChoice({ refund: order.refund!, method: "bimbelku_balance" })}
                              disabled={refundSubmitting === order.refund.id}
                              className="min-h-12 w-full justify-start rounded-xl bg-indigo-600 px-3 text-left hover:bg-indigo-700"
                            >
                              {refundSubmitting === order.refund.id ? <Loader2 size={16} className="mr-2 shrink-0 animate-spin" /> : <WalletCards size={16} className="mr-2 shrink-0" />}
                              <span><span className="block font-black">Saldo BimbelKu</span><span className="block text-[10px] font-medium text-indigo-100">Lebih cepat · untuk bayar belajar · tidak bisa ditarik</span></span>
                            </Button>
                            <p className="mt-1.5 rounded-lg bg-indigo-50 px-2 py-1.5 text-[11px] font-medium leading-4 text-indigo-900">
                              Saldo BimbelKu dapat langsung digunakan untuk pembelian paket les berikutnya, namun tidak dapat ditarik kembali (non-cashable) ke rekening bank/e-wallet.
                            </p>
                          </div>
                          <Button
                            type="button"
                            variant="outline"
                            onClick={() => isXenditOrder ? setRefundChoice({ refund: order.refund!, method: "xendit_original" }) : openBankRefund(order.refund!)}
                            disabled={!canReturnToXenditOrigin}
                            className="min-h-12 justify-start rounded-xl border-violet-200 bg-white px-3 text-left text-violet-900 disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-400"
                          >
                            <Building2 size={16} className="mr-2 shrink-0" />
                            <span>
                              <span className="block font-black">{isXenditOrder ? "Metode pembayaran asal" : "Rekening / e-wallet"}</span>
                              <span className="block text-[10px] font-medium">
                                {!canBankRefund
                                  ? "Tidak tersedia untuk pembayaran 100% saldo"
                                  : isXenditOrder
                                    ? (eligibleOriginalRefund
                                        ? `${rupiah(tenderExternalAmount)} kembali lewat penyedia pembayaran`
                                        : (order.refund.is_partial_refund && refundSupportsAuto
                                            ? "Kanal ini hanya mendukung auto-refund penuh"
                                            : "Kanal ini tidak mendukung auto-refund penyedia"))
                                    : `Admin transfer ${rupiah(tenderExternalAmount)} ke data yang kamu isi`}
                              </span>
                            </span>
                          </Button>
                        </div>
                      </div>
                    )}

                    {order.refund.destination_selected_at && !isTerminalRefundFailure && isRefundExpanded && (
                      <div className="mt-3 rounded-xl border border-violet-200 bg-white/80 p-3">
                        <div className="flex items-start gap-2">
                          <ShieldCheck size={17} className="mt-0.5 shrink-0 text-violet-600" />
                          <div className="min-w-0">
                            <p className="text-xs font-black text-slate-900">Tujuan refund tersimpan</p>
                            {order.refund.destination_method === "bimbelku_balance" ? (
                              <p className="mt-1 text-xs leading-5 text-slate-600">Saldo BimbelKu · dapat dipakai untuk Paket Belajar/Kelas Bersama dan tidak dapat ditarik kembali (non-cashable) ke rekening bank/e-wallet.</p>
                            ) : order.refund.destination_method === "xendit_original" ? (
                              <p className="mt-1 text-xs leading-5 text-slate-600">Dana eksternal akan dikembalikan otomatis ke metode pembayaran asal. Bagian Saldo BimbelKu otomatis kembali ke saldo.</p>
                            ) : (
                              <><p className="mt-1 break-words text-xs leading-5 text-slate-600">{order.refund.destination_bank_name} · {order.refund.destination_account_number} · a.n. {order.refund.destination_account_name}</p>{walletRefundAmount > 0 && <p className="mt-1 text-xs leading-5 text-indigo-700">{rupiah(walletRefundAmount)} kembali ke Saldo BimbelKu · admin mentransfer {rupiah(externalRefundAmount)}.</p>}</>
                            )}
                          </div>
                        </div>
                      </div>
                    )}

                    {isSettledRefund && (
                      <button
                        type="button"
                        onClick={() => toggleRefundExpanded(order.refund!.id)}
                        className="mt-3 inline-flex items-center gap-1.5 rounded-xl border border-violet-200 bg-white px-3 py-1.5 text-xs font-black text-violet-800 hover:bg-violet-100/60"
                        data-testid={`toggle-refund-timeline-${order.id}`}
                      >
                        {isRefundExpanded ? (
                          <>
                            <ChevronUp size={14} />Sembunyikan linimasa refund
                          </>
                        ) : (
                          <>
                            <ChevronDown size={14} />Lihat linimasa refund
                          </>
                        )}
                      </button>
                    )}
                  </div>
                )}
                <div className="mt-4 flex flex-wrap gap-2">
                  {["pending", "rejected"].includes(order.status) && (
                    <Button
                      size="sm"
                      className="min-h-11 flex-1 rounded-xl bg-orange-500 hover:bg-orange-600 sm:flex-none"
                      onClick={() => navigate("/payment", { state: {
                        orderId: order.id,
                        invoiceId: order.order_id,
                        tutorName: order.tutor_name,
                        subject: order.subject,
                        type: order.type,
                        price: Number(order.amount),
                        date: order.schedule,
                        paymentDueAt: order.payment_due_at,
                        rejectionReason: order.payment_rejection_reason,
                        durationHours: Number(order.duration_hours || 1),
                        totalLearningHours: Number(order.total_learning_hours || 0),
                        orderKind: order.order_kind,
                        packageName: order.package_name || undefined,
                        subtotalAmount: Number(order.subtotal_amount || order.amount),
                        discountAmount: Number(order.discount_amount || 0),
                        enrollmentStatus: order.enrollment_status,
                        cheapClassStatus: order.cheap_class_status,
                        cheapClassCancellationReason: order.cheap_class_cancellation_reason,
                      } })}
                    >
                      <CreditCard size={15} className="mr-2" />{order.status === "rejected" ? "Unggah ulang bukti" : "Bayar sekarang"}
                    </Button>
                  )}
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="rounded-xl"
                    onClick={() => setSelectedOrder(order)}
                  >
                    <FileText size={15} className="mr-2" />Detail transaksi
                  </Button>
                  {isReceiptEligible(order) && (
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      className="rounded-xl border-indigo-200 text-indigo-700 hover:bg-indigo-50 hover:text-indigo-800"
                      disabled={downloadingPdfKey !== null}
                      onClick={() => void downloadOrderPdf(order, "receipt")}
                    >
                      {downloadingPdfKey === `receipt-${order.id}` ? <Loader2 size={15} className="mr-2 animate-spin" /> : <Download size={15} className="mr-2" />}
                      Unduh Kuitansi (PDF)
                    </Button>
                  )}
                  {isRefundReceiptEligible(order) && (
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      className="rounded-xl border-violet-200 text-violet-700 hover:bg-violet-50 hover:text-violet-800"
                      disabled={downloadingPdfKey !== null}
                      onClick={() => void downloadOrderPdf(order, "refund-receipt")}
                    >
                      {downloadingPdfKey === `refund-receipt-${order.id}` ? <Loader2 size={15} className="mr-2 animate-spin" /> : <Download size={15} className="mr-2" />}
                      Unduh Nota Refund (PDF)
                    </Button>
                  )}
                  {order.payment_proof_url && (
                    <Button
                      variant="outline"
                      size="sm"
                      className="rounded-xl"
                      onClick={() => setProof(order.payment_proof_url!)}
                    >
                      <CreditCard size={15} className="mr-2" />Bukti pembayaran
                    </Button>
                  )}
                  {order.refund?.proof_url && (
                    <Button
                      variant="outline"
                      size="sm"
                      className="rounded-xl"
                      onClick={() => setProof(order.refund!.proof_url!)}
                    >
                      <RotateCcw size={15} className="mr-2" />Bukti refund
                    </Button>
                  )}
                </div>
              </article>;
            })}
          </div>
        )}
      </div>
      <Dialog open={Boolean(selectedOrder)} onOpenChange={(open) => { if (!open && downloadingPdfKey === null) setSelectedOrder(null); }}>
        <DialogContent
          hideCloseButton
          className="max-h-[92dvh] w-full max-w-lg gap-0 overflow-y-auto rounded-[1.5rem] border-0 bg-white p-5 shadow-2xl sm:rounded-[2rem] sm:p-6"
          onPointerDownOutside={(event) => {
            if (downloadingPdfKey !== null || (event.detail?.originalEvent?.target as HTMLElement | null)?.closest?.("a[download]")) {
              event.preventDefault();
            }
          }}
          onInteractOutside={(event) => {
            if (downloadingPdfKey !== null || (event.detail?.originalEvent?.target as HTMLElement | null)?.closest?.("a[download]")) {
              event.preventDefault();
            }
          }}
          onFocusOutside={(event) => {
            if (downloadingPdfKey !== null) event.preventDefault();
          }}
        >
          {selectedOrder && (() => {
            const isTerminalUnpaid = ["expired", "cancelled", "failed"].includes(selectedOrder.status);
            const paymentDeadline = selectedOrder.payment_due_at || selectedOrder.gateway_expires_at || null;
            const xenditRef = selectedOrder.xendit_reference
              || selectedOrder.gateway_payment_id
              || selectedOrder.gateway_payment_request_id
              || selectedOrder.gateway_session_id
              || (selectedOrder.payment_reference && selectedOrder.payment_reference !== selectedOrder.order_id
                ? selectedOrder.payment_reference
                : null);

            return (
            <>
              <div className="flex items-start justify-between gap-4">
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-widest text-slate-400">{selectedOrder.order_id}</p>
                  <DialogTitle asChild>
                    <h2 className="mt-1 px-0 text-left text-xl font-black text-slate-950">Detail transaksi</h2>
                  </DialogTitle>
                  <DialogDescription className="sr-only">
                    {isTerminalUnpaid
                      ? "Rincian tagihan dan referensi transaksi."
                      : "Rincian pembayaran, referensi, dan unduhan kuitansi transaksi."}
                  </DialogDescription>
                </div>
                <button type="button" aria-label="Tutup" onClick={() => setSelectedOrder(null)} className="grid h-10 w-10 shrink-0 place-items-center rounded-xl text-slate-500 hover:bg-slate-100"><X size={18} /></button>
              </div>

              <div className="mt-4 flex flex-wrap items-center gap-2">
                <span className={`inline-flex items-center gap-1 rounded-full px-3 py-1 text-xs font-bold ${(statusInfo[selectedOrder.status] || statusInfo.pending).className}`}>
                  {(statusInfo[selectedOrder.status] || statusInfo.pending).label}
                </span>
                <span className="rounded-full bg-slate-100 px-2.5 py-1 text-[11px] font-bold text-slate-600">
                  {orderKindLabel(selectedOrder.order_kind, selectedOrder.renewal_of_id)}
                </span>
              </div>

              <dl className="mt-5 grid gap-3 rounded-2xl border border-slate-100 bg-slate-50 p-4 text-xs sm:grid-cols-2">
                <div>
                  <dt className="font-bold text-slate-400">Paket / Program</dt>
                  <dd className="mt-1 font-black text-slate-900">{selectedOrder.package_name || orderKindLabel(selectedOrder.order_kind, selectedOrder.renewal_of_id)}</dd>
                </div>
                <div>
                  <dt className="font-bold text-slate-400">Mata pelajaran</dt>
                  <dd className="mt-1 font-black text-slate-900">{selectedOrder.subject}</dd>
                </div>
                <div>
                  <dt className="font-bold text-slate-400">Mode belajar</dt>
                  <dd className="mt-1 font-black text-slate-900">{selectedOrder.learning_mode || selectedOrder.type.split(" · ")[0] || "Online"}</dd>
                </div>
                <div>
                  <dt className="font-bold text-slate-400">Tutor</dt>
                  <dd className="mt-1 font-black text-slate-900">
                    {isTerminalUnpaid && isPlaceholderTutor(selectedOrder.tutor_name)
                      ? (selectedOrder.status === "expired"
                        ? "Tidak dilanjutkan (transaksi kedaluwarsa)"
                        : "Tidak dilanjutkan (pencarian tutor dimulai setelah pembayaran)")
                      : formatTutorDisplay(selectedOrder.tutor_name)}
                  </dd>
                </div>
                <div>
                  <dt className="font-bold text-slate-400">Metode pembayaran</dt>
                  <dd className="mt-1 font-black text-slate-900">
                    {isTerminalUnpaid && ["xendit", "wallet_plus_xendit"].includes(selectedOrder.payment_provider || "") && !selectedOrder.gateway_channel_code
                      ? (selectedOrder.status === "expired"
                        ? "Xendit (Belum dipilih sebelum kedaluwarsa)"
                        : "Xendit (Belum dipilih)")
                      : (selectedOrder.payment_channel_label || "Pembayaran BimbelKu")}
                  </dd>
                </div>
                <div>
                  <dt className="font-bold text-slate-400">Waktu pembayaran</dt>
                  <dd className="mt-1 font-black text-slate-900">
                    {isTerminalUnpaid
                      ? (selectedOrder.status === "expired"
                        ? "Tidak dibayar (kedaluwarsa)"
                        : selectedOrder.status === "cancelled"
                          ? "Tidak dibayar (dibatalkan)"
                          : "Pembayaran gagal")
                      : dateTime(selectedOrder.paid_at || selectedOrder.gateway_paid_at || selectedOrder.verified_at)}
                  </dd>
                </div>
                {isTerminalUnpaid && paymentDeadline && (
                  <div className="sm:col-span-2">
                    <dt className="font-bold text-slate-400">Batas waktu pembayaran</dt>
                    <dd className="mt-1 font-black text-slate-900">{dateTime(paymentDeadline)}</dd>
                  </div>
                )}
              </dl>

              {["xendit", "wallet_plus_xendit"].includes(selectedOrder.payment_provider || "")
                && selectedOrder.supports_auto_refund === false
                && selectedOrder.refund_policy_note
                && (isReceiptEligible(selectedOrder) || Boolean(selectedOrder.gateway_channel_code) || Boolean(selectedOrder.refund)) && (
                  <div className="mt-4 rounded-2xl border border-amber-200 bg-amber-50 p-3.5 text-xs leading-5 text-amber-950" data-testid="detail-modal-refund-policy-note">
                    <p className="font-black text-amber-900">Kebijakan pengembalian dana kanal ini</p>
                    <p className="mt-1">{selectedOrder.refund_policy_note}</p>
                  </div>
                )}

              {selectedOrder.refund_summary && (
                <div className="mt-4 rounded-2xl border border-violet-200 bg-violet-50/70 p-4 text-xs" data-testid="detail-modal-refund-summary">
                  <div className="flex items-center justify-between gap-2">
                    <p className="font-black uppercase tracking-wider text-violet-700">Rincian Pengembalian Dana</p>
                    <span className="rounded-full bg-white px-2.5 py-0.5 text-[10px] font-black uppercase text-violet-800 shadow-sm">
                      {selectedOrder.refund_summary.refund_status_label || "REFUND SELESAI"}
                    </span>
                  </div>
                  <div className="mt-3 space-y-2 text-slate-700">
                    {selectedOrder.refund_summary.original_payment_channel_label && (
                      <div className="flex justify-between gap-4">
                        <span>Metode pembayaran awal</span>
                        <span className="text-right font-bold text-slate-900">{selectedOrder.refund_summary.original_payment_channel_label}</span>
                      </div>
                    )}
                    {selectedOrder.refund_summary.destination_label && (
                      <div className="flex justify-between gap-4">
                        <span>Tujuan pengembalian dana</span>
                        <span className="text-right font-bold text-slate-900">{selectedOrder.refund_summary.destination_label}</span>
                      </div>
                    )}
                    {selectedOrder.refund_summary.completed_at_wib_label && (
                      <div className="flex justify-between gap-4">
                        <span>Waktu refund selesai</span>
                        <span className="text-right font-bold text-slate-900">{selectedOrder.refund_summary.completed_at_wib_label}</span>
                      </div>
                    )}
                    {Number(selectedOrder.refund_summary.total_wallet_refunded_amount || 0) > 0 && (
                      <div className="flex justify-between gap-4">
                        <span>Dikembalikan ke Saldo BimbelKu</span>
                        <span className="font-bold text-indigo-700">{rupiah(Number(selectedOrder.refund_summary.total_wallet_refunded_amount))}</span>
                      </div>
                    )}
                    {Number(selectedOrder.refund_summary.total_external_refunded_amount || 0) > 0 && (
                      <div className="flex justify-between gap-4">
                        <span>Dikembalikan ke {selectedOrder.refund_summary.external_destination_label || "metode pembayaran asal / rekening"}</span>
                        <span className="font-bold text-slate-900">{rupiah(Number(selectedOrder.refund_summary.total_external_refunded_amount))}</span>
                      </div>
                    )}
                    <div className="flex justify-between gap-4 border-t border-violet-200 pt-2 text-sm font-black text-violet-950">
                      <span>Total dana dikembalikan</span>
                      <span>{rupiah(Number(selectedOrder.refund_summary.total_refunded_amount || 0))}</span>
                    </div>
                  </div>
                </div>
              )}

              <div className="mt-4 rounded-2xl border border-slate-200 p-4 text-xs">
                <p className="font-black uppercase tracking-wider text-slate-400">Rincian pembayaran</p>
                <div className="mt-3 space-y-2">
                  {Number(selectedOrder.discount_amount || 0) > 0 && (
                    <>
                      <div className="flex justify-between gap-4 text-slate-600">
                        <span>Subtotal</span>
                        <span className="font-bold text-slate-900">{rupiah(Number(selectedOrder.subtotal_amount || selectedOrder.amount))}</span>
                      </div>
                      <div className="flex justify-between gap-4 text-emerald-700">
                        <span>Diskon promo</span>
                        <span className="font-bold">- {rupiah(Number(selectedOrder.discount_amount || 0))}</span>
                      </div>
                    </>
                  )}
                  <div className="flex justify-between gap-4 text-slate-600">
                    <span>Saldo BimbelKu</span>
                    <span className="font-bold text-indigo-700">{rupiah(walletAmountFor(selectedOrder))}</span>
                  </div>
                  <div className="flex justify-between gap-4 text-slate-600">
                    <span>
                      {isReceiptEligible(selectedOrder)
                        ? (["xendit", "wallet_plus_xendit"].includes(selectedOrder.payment_provider || "")
                          ? "Pembayaran Xendit"
                          : externalAmountFor(selectedOrder) > 0
                            ? "Transfer / kanal pembayaran"
                            : "Tidak ada")
                        : isTerminalUnpaid
                          ? (selectedOrder.status === "expired"
                            ? "Tagihan eksternal (kedaluwarsa)"
                            : selectedOrder.status === "cancelled"
                              ? "Tagihan eksternal (dibatalkan)"
                              : "Tagihan eksternal (gagal)")
                          : "Sisa tagihan eksternal"}
                    </span>
                    <span className="font-bold text-slate-900">{rupiah(externalAmountFor(selectedOrder))}</span>
                  </div>
                  <div className="flex justify-between gap-4 border-t border-slate-100 pt-2 text-sm font-black text-slate-950">
                    <span>Total transaksi</span>
                    <span>{rupiah(selectedOrder.amount)}</span>
                  </div>
                </div>
                {isTerminalUnpaid && (
                  <p className="mt-3 rounded-xl bg-slate-50 px-3 py-2 text-[11px] leading-5 text-slate-600">
                    {selectedOrder.status === "expired"
                      ? "Tagihan ini sudah kedaluwarsa dan tidak perlu maupun tidak dapat dibayar lagi. Buat pesanan baru jika masih membutuhkan kelas."
                      : selectedOrder.status === "cancelled"
                        ? "Tagihan ini sudah dibatalkan dan tidak memerlukan pembayaran."
                        : "Pembayaran tagihan ini gagal diproses dan tidak aktif."}
                  </p>
                )}
              </div>

              {isTerminalUnpaid ? (
                <div className="mt-4 space-y-2.5">
                  <div className="flex items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs">
                    <div className="min-w-0">
                      <p className="font-bold text-slate-400">Nomor Invoice</p>
                      <p className="mt-0.5 truncate font-mono font-bold text-slate-800">{selectedOrder.order_id}</p>
                    </div>
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      className="shrink-0 rounded-xl"
                      onClick={() => void copyReference(selectedOrder.order_id)}
                    >
                      <Copy size={14} className="mr-1.5" />Salin
                    </Button>
                  </div>
                  <div className="flex items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs">
                    <div className="min-w-0">
                      <p className="font-bold text-slate-400">Referensi Xendit</p>
                      <p className="mt-0.5 truncate font-mono font-bold text-slate-800">
                        {xenditRef || "Belum ada sesi pembayaran Xendit"}
                      </p>
                    </div>
                    {xenditRef && (
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="shrink-0 rounded-xl"
                        onClick={() => void copyReference(xenditRef)}
                      >
                        <Copy size={14} className="mr-1.5" />Salin
                      </Button>
                    )}
                  </div>
                </div>
              ) : (
                selectedOrder.payment_reference && (
                  <div className="mt-4 flex items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs">
                    <div className="min-w-0">
                      <p className="font-bold text-slate-400">Referensi pembayaran / Xendit</p>
                      <p className="mt-0.5 truncate font-mono font-bold text-slate-800">{selectedOrder.payment_reference}</p>
                    </div>
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      className="shrink-0 rounded-xl"
                      onClick={() => void copyReference(selectedOrder.payment_reference!)}
                    >
                      <Copy size={14} className="mr-1.5" />Salin
                    </Button>
                  </div>
                )
              )}

              <div className="mt-5 flex flex-col gap-2 sm:flex-row sm:flex-wrap">
                {isReceiptEligible(selectedOrder) && (
                  <Button
                    type="button"
                    className="min-h-11 w-full rounded-xl bg-indigo-600 hover:bg-indigo-700 sm:min-w-[11.5rem] sm:flex-1"
                    disabled={downloadingPdfKey !== null}
                    onClick={() => void downloadOrderPdf(selectedOrder, "receipt")}
                  >
                    {downloadingPdfKey === `receipt-${selectedOrder.id}` ? <Loader2 size={16} className="mr-2 shrink-0 animate-spin" /> : <Download size={16} className="mr-2 shrink-0" />}
                    Unduh Kuitansi (PDF)
                  </Button>
                )}
                {isRefundReceiptEligible(selectedOrder) && (
                  <Button
                    type="button"
                    variant="outline"
                    className="min-h-11 w-full rounded-xl border-violet-200 bg-violet-50 text-violet-800 hover:bg-violet-100 hover:text-violet-900 sm:min-w-[12.5rem] sm:flex-1"
                    disabled={downloadingPdfKey !== null}
                    onClick={() => void downloadOrderPdf(selectedOrder, "refund-receipt")}
                  >
                    {downloadingPdfKey === `refund-receipt-${selectedOrder.id}` ? <Loader2 size={16} className="mr-2 shrink-0 animate-spin" /> : <Download size={16} className="mr-2 shrink-0" />}
                    Unduh Nota Refund (PDF)
                  </Button>
                )}
                <Button type="button" variant="outline" className="min-h-11 w-full rounded-xl sm:min-w-[6rem] sm:flex-1" onClick={() => setSelectedOrder(null)}>
                  Tutup
                </Button>
              </div>
            </>
            );
          })()}
        </DialogContent>
      </Dialog>

      <Dialog open={Boolean(refundChoice)} onOpenChange={(open) => { if (!open && refundSubmitting === null) setRefundChoice(null); }}>
        <DialogContent
          hideCloseButton
          className="max-h-[92dvh] w-full max-w-md gap-0 overflow-y-auto rounded-[1.5rem] border-0 bg-white p-5 shadow-2xl sm:p-6"
          onEscapeKeyDown={(event) => { if (refundSubmitting !== null) event.preventDefault(); }}
          onPointerDownOutside={(event) => { if (refundSubmitting !== null) event.preventDefault(); }}
          onInteractOutside={(event) => { if (refundSubmitting !== null) event.preventDefault(); }}
        >
          {refundChoice && (
            <>
              <DialogTitle asChild>
                <h2 className="px-0 text-left text-xl font-black text-slate-950">Konfirmasi tujuan refund</h2>
              </DialogTitle>
              <DialogDescription asChild>
                <p className="mt-3 text-sm leading-6 text-slate-600">
                  {refundChoice.method === "bimbelku_balance"
                    ? `Refund ${rupiah(refundChoice.refund.amount)} akan masuk ke Saldo BimbelKu dan dapat langsung dipakai untuk paket les berikutnya. Saldo tidak dapat ditarik kembali (non-cashable) ke rekening bank/e-wallet.`
                    : `Bagian pembayaran eksternal akan dikembalikan ke metode pembayaran asal. Bagian yang dibayar dari Saldo BimbelKu tetap kembali ke saldo.`}
                </p>
              </DialogDescription>
              <p className="mt-3 rounded-xl bg-amber-50 p-3 text-xs font-semibold leading-5 text-amber-900">
                Pastikan pilihanmu benar. Setelah pengembalian mulai diproses, tujuan tidak dapat diubah.
              </p>
              <div className="mt-5 flex flex-col gap-2 sm:flex-row">
                <Button type="button" variant="outline" className="min-h-12 flex-1 rounded-xl" onClick={() => setRefundChoice(null)} disabled={refundSubmitting !== null}>
                  Kembali
                </Button>
                <Button type="button" className="min-h-12 flex-1 rounded-xl bg-indigo-600" onClick={() => void confirmRefundChoice()} disabled={refundSubmitting !== null}>
                  {refundSubmitting !== null && <Loader2 size={16} className="mr-2 animate-spin" />}
                  Konfirmasi tujuan
                </Button>
              </div>
            </>
          )}
        </DialogContent>
      </Dialog>

      <Dialog open={Boolean(refundBank)} onOpenChange={(open) => { if (!open && refundSubmitting === null) setRefundBank(null); }}>
        <DialogContent
          layer="detail"
          hideCloseButton
          className="max-h-[92dvh] w-full max-w-lg gap-0 overflow-y-auto rounded-[1.5rem] border-0 bg-white p-4 shadow-2xl sm:rounded-[2rem] sm:p-6"
          onEscapeKeyDown={(event) => { if (refundSubmitting !== null) event.preventDefault(); }}
          onPointerDownOutside={(event) => { if (refundSubmitting !== null) event.preventDefault(); }}
          onInteractOutside={(event) => { if (refundSubmitting !== null) event.preventDefault(); }}
        >
          {refundBank && (
            <>
              <div className="flex items-start justify-between gap-4">
                <div>
                  <DialogTitle asChild>
                    <h2 className="px-0 text-left text-lg font-black text-slate-950">Tujuan refund rekening/e-wallet</h2>
                  </DialogTitle>
                  <DialogDescription asChild>
                    <p className="mt-1 text-xs leading-5 text-slate-500">
                      Pastikan data milik kamu benar. Admin hanya mentransfer bagian pembayaran eksternal; bagian yang berasal dari Saldo BimbelKu otomatis kembali ke saldo.
                    </p>
                  </DialogDescription>
                </div>
                <button type="button" aria-label="Tutup" disabled={refundSubmitting !== null} onClick={() => setRefundBank(null)} className="grid h-10 w-10 shrink-0 place-items-center rounded-xl text-slate-500 hover:bg-slate-100 disabled:opacity-40"><X size={18} /></button>
              </div>
              {(refundBank.wallet_funded_amount || 0) > 0 && (
                <div className="mt-4 rounded-xl border border-indigo-100 bg-indigo-50 p-3 text-xs leading-5 text-indigo-900">
                  {rupiah(refundBank.wallet_funded_amount || 0)} kembali otomatis ke Saldo BimbelKu. Admin hanya mentransfer {rupiah(refundBank.external_funded_amount ?? refundBank.amount)} ke rekening/e-wallet ini.
                </div>
              )}
              <form
                onSubmit={(event) => {
                  event.preventDefault();
                  void submitBankRefund();
                }}
                noValidate
                className="mt-5 space-y-4"
              >
                <div>
                  <Label htmlFor="refund-bank-name" className="text-xs font-black text-slate-700">Bank atau e-wallet</Label>
                  <Input
                    id="refund-bank-name"
                    required
                    value={refundBankName}
                    onChange={(event) => {
                      setRefundBankName(event.target.value);
                      if (refundBankErrors.bank_name) setRefundBankErrors((cur) => ({ ...cur, bank_name: undefined }));
                    }}
                    placeholder="Contoh: BCA, BRI, DANA"
                    aria-invalid={Boolean(refundBankErrors.bank_name)}
                    aria-describedby={refundBankErrors.bank_name ? "refund-bank-name-error" : undefined}
                    className="mt-2 h-11 rounded-xl"
                    maxLength={100}
                  />
                  {refundBankErrors.bank_name && <p id="refund-bank-name-error" role="alert" className="mt-1.5 text-xs font-semibold text-rose-600">{refundBankErrors.bank_name}</p>}
                </div>
                <div>
                  <Label htmlFor="refund-account-name" className="text-xs font-black text-slate-700">Nama pemilik</Label>
                  <Input
                    id="refund-account-name"
                    required
                    value={refundAccountName}
                    onChange={(event) => {
                      setRefundAccountName(event.target.value);
                      if (refundBankErrors.account_name) setRefundBankErrors((cur) => ({ ...cur, account_name: undefined }));
                    }}
                    placeholder="Nama sesuai rekening/e-wallet"
                    aria-invalid={Boolean(refundBankErrors.account_name)}
                    aria-describedby={refundBankErrors.account_name ? "refund-account-name-error" : undefined}
                    className="mt-2 h-11 rounded-xl"
                    maxLength={150}
                  />
                  {refundBankErrors.account_name && <p id="refund-account-name-error" role="alert" className="mt-1.5 text-xs font-semibold text-rose-600">{refundBankErrors.account_name}</p>}
                </div>
                <div>
                  <Label htmlFor="refund-account-number" className="text-xs font-black text-slate-700">Nomor rekening / e-wallet</Label>
                  <Input
                    id="refund-account-number"
                    required
                    inputMode="numeric"
                    value={refundAccountNumber}
                    onChange={(event) => {
                      setRefundAccountNumber(event.target.value.replace(/\D/g, ""));
                      if (refundBankErrors.account_number) setRefundBankErrors((cur) => ({ ...cur, account_number: undefined }));
                    }}
                    placeholder="Hanya angka"
                    aria-invalid={Boolean(refundBankErrors.account_number)}
                    aria-describedby={refundBankErrors.account_number ? "refund-account-number-error" : undefined}
                    className="mt-2 h-11 rounded-xl"
                    maxLength={20}
                  />
                  {refundBankErrors.account_number && <p id="refund-account-number-error" role="alert" className="mt-1.5 text-xs font-semibold text-rose-600">{refundBankErrors.account_number}</p>}
                </div>
                <div className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-800">Tujuan dapat diubah sebelum refund dikirim ke penyedia pembayaran. Setelah dikirim, tujuan terkunci. Jika pengembalian ke metode asal gagal, kamu tetap dapat memilih Saldo BimbelKu.</div>
                <Button type="submit" className="min-h-12 w-full rounded-xl bg-slate-950" disabled={refundSubmitting === refundBank.id}>
                  {refundSubmitting === refundBank.id && <Loader2 size={16} className="mr-2 animate-spin" />}Simpan tujuan refund
                </Button>
              </form>
            </>
          )}
        </DialogContent>
      </Dialog>

      <Dialog open={Boolean(proof)} onOpenChange={(open) => { if (!open) setProof(null); }}>
        <DialogContent layer="detail" hideCloseButton aria-label="Bukti transaksi" className="max-h-[calc(100dvh-1.5rem)] w-full max-w-xl gap-0 overflow-y-auto rounded-[2rem] border-0 bg-white p-3 shadow-2xl">
          <DialogTitle className="sr-only">Bukti transaksi</DialogTitle>
          <DialogDescription className="sr-only">Pratinjau gambar bukti pembayaran atau pengembalian dana.</DialogDescription>
          {proof && (
            <>
              <ProtectedImage source={proof} alt="Bukti transaksi" className="max-h-[78dvh] w-full rounded-2xl object-contain" />
              <Button type="button" variant="ghost" className="mt-2 w-full rounded-xl" onClick={() => setProof(null)}>Tutup</Button>
            </>
          )}
        </DialogContent>
      </Dialog>
    </StudentLayout>
  );
}

function ErrorState({ type, onRetry }: { type: ErrorType; onRetry: () => void }) {
  const config = {
    network: { icon: WifiOff, color: "text-slate-500", bg: "bg-slate-50", border: "border-slate-200", title: "Tidak ada koneksi", desc: "Periksa koneksi internet kamu, lalu coba lagi." },
    unauthorized: { icon: AlertCircle, color: "text-orange-600", bg: "bg-orange-50", border: "border-orange-200", title: "Sesi berakhir", desc: "Silakan masuk kembali ke akun kamu." },
    forbidden: { icon: AlertCircle, color: "text-amber-600", bg: "bg-amber-50", border: "border-amber-200", title: "Akses ditolak", desc: "Kamu tidak memiliki izin untuk halaman ini." },
    not_found: { icon: AlertCircle, color: "text-slate-500", bg: "bg-slate-50", border: "border-slate-200", title: "Tidak ditemukan", desc: "Data yang kamu cari tidak tersedia." },
    generic: { icon: AlertCircle, color: "text-rose-600", bg: "bg-rose-50", border: "border-rose-200", title: "Terjadi kesalahan", desc: "Gagal memuat data. Silakan coba lagi." },
  };
  if (!type) return null;
  const { icon: Icon, color, bg, border, title, desc } = config[type];
  return (
    <div className={`flex flex-col items-center justify-center gap-4 rounded-3xl border-2 ${border} ${bg} px-6 py-16 text-center`}>
      <Icon size={40} className={color} />
      <div>
        <p className={`text-lg font-black ${color}`}>{title}</p>
        <p className="mt-1 text-sm text-slate-500">{desc}</p>
      </div>
      <button onClick={onRetry} className="inline-flex items-center gap-2 rounded-xl bg-white px-5 py-2.5 text-sm font-black text-slate-700 shadow-sm border border-slate-200 hover:bg-slate-50 transition">
        <RefreshCw size={15} /> Coba lagi
      </button>
    </div>
  );
}
