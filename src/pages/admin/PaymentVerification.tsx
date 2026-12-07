import { notify } from "@/lib/notify";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  ArrowLeft,
  Check,
  CheckCircle2,
  Clock3,
  Copy,
  CreditCard,
  Eye,
  FileWarning,
  Loader2,
  RefreshCw,
  RotateCcw,
  Save,
  Search,
  SlidersHorizontal,
  X,
  XCircle,
} from "lucide-react";
import AdminLayout from "@/components/AdminLayout";
import ProtectedImage from "@/components/ProtectedImage";
import { ResponsiveSelect } from "@/components/ResponsiveSelect";
import { useConfirmDialog } from "@/components/ConfirmDialogProvider";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { ADMIN_PERMISSIONS, canAdmin, readStoredAdmin } from "@/lib/adminPermissions";
import { formatWibDateTime, parseJakartaDateTime } from "@/lib/date";
import http, { getApiError, getApiErrorDetails } from "@/lib/http";
import { formatStatusLabel } from "@/lib/statusLabels";

type Payment = {
  id: number;
  order_id: string;
  student?: { id: number; name: string; email: string } | null;
  title: string;
  subtotal_amount?: number;
  discount_amount?: number;
  amount: number;
  promotion?: { id?: number | null; title?: string | null; code?: string | null } | null;
  wallet_reserved_amount?: number;
  wallet_applied_amount?: number;
  external_payment_amount?: number;
  external_paid_amount?: number;
  display_amount?: number;
  external_received_amount?: number;
  payment_provider?: string | null;
  gateway_channel_code?: string | null;
  payment_channel_label?: string | null;
  gateway_session_id?: string | null;
  gateway_payment_request_id?: string | null;
  gateway_payment_id?: string | null;
  paid_at?: string | null;
  payment_outstanding_amount?: number;
  payment_surplus_amount?: number;
  payment_reconciliation_status?: "underpaid" | "exact" | "overpaid" | null;
  top_up_due_at?: string | null;
  status: string;
  payment_proof?: string | null;
  bank_name?: string | null;
  sender_name?: string | null;
  sender_account_number?: string | null;
  payment_rejection_reason?: string | null;
  payment_submitted_at?: string | null;
  class_start_at?: string | null;
  is_cheap_class?: boolean;
  cheap_class_status?: string | null;
  cheap_class_cancellation_reason?: string | null;
  enrollment_status?: string | null;
  can_resubmit?: boolean;
  can_resubmit_if_rejected?: boolean;
  will_refund_if_accepted?: boolean;
  refund_reason_if_accepted?: "class_cancelled" | "capacity_full" | null;
  verified_at?: string | null;
  verifier?: { id: number; name: string } | null;
  refund?: { status: string; amount: number; destination_method?: string | null } | null;
  updated_at?: string;
};

type XenditChannelItem = {
  code: string;
  label: string;
  public_label: string;
  category: string;
  supports_auto_refund: boolean;
  supports_partial_refund: boolean;
  is_sandbox_only: boolean;
  enabled: boolean;
  refund_capability: "full_and_partial" | "full_only" | "wallet_only";
  refund_capability_label: string;
};

type XenditChannelCategory = {
  key: string;
  label: string;
  channels: XenditChannelItem[];
};

type PaymentChannelsResponse = {
  source: "database" | "env" | "default";
  active_channels: string[];
  default_channels: string[];
  enforce_session_channels: boolean;
  categories: XenditChannelCategory[];
  checkout_policy: {
    auto_refund_summary?: string | null;
    wallet_refund_summary?: string | null;
    refund_policy_note?: string | null;
  };
};

type ResponseData = {
  summary: {
    pending_count: number;
    pending_amount: number;
    accepted_30_days: number;
    rejected_30_days: number;
    refund_pending_count: number;
  };
  pending: Payment[];
  history: Payment[];
  generated_at?: string;
};

const rupiah = (value: number) => new Intl.NumberFormat("id-ID", {
  style: "currency",
  currency: "IDR",
  maximumFractionDigits: 0,
}).format(value || 0);

const dateTime = (value?: string | null) => formatWibDateTime(value, { dateStyle: "medium", timeStyle: "short", fallback: "-" });


const waitingDuration = (value?: string | null) => {
  if (!value) return "Menunggu";
  const parsed = parseJakartaDateTime(value);
  if (!parsed) return "Menunggu";
  const minutes = Math.max(0, Math.floor((Date.now() - parsed.getTime()) / 60_000));
  if (minutes < 60) return `Menunggu ${minutes} menit`;
  const hours = Math.floor(minutes / 60);
  const remaining = minutes % 60;
  return remaining ? `Menunggu ${hours} jam ${remaining} menit` : `Menunggu ${hours} jam`;
};

const needsPriorityReview = (value?: string | null) => {
  if (!value) return false;
  const parsed = parseJakartaDateTime(value);
  if (!parsed) return false;
  const delta = parsed.getTime() - Date.now();
  return delta > -24 * 60 * 60_000 && delta <= 24 * 60 * 60_000;
};

const statusMap: Record<string, { label: string; className: string }> = {
  pending: { label: "Menunggu pembayaran", className: "bg-slate-100 text-slate-600" },
  waiting_verification: { label: "Menunggu pemeriksaan", className: "bg-amber-50 text-amber-700" },
  paid: { label: "Diterima", className: "bg-emerald-50 text-emerald-700" },
  partially_refunded: { label: "Refund sebagian", className: "bg-violet-50 text-violet-700" },
  partially_paid: { label: "Kurang bayar", className: "bg-amber-50 text-amber-700" },
  rejected: { label: "Ditolak", className: "bg-rose-50 text-rose-700" },
  refund_pending: { label: "Menunggu refund", className: "bg-amber-50 text-amber-700" },
  refunded: { label: "Refund selesai", className: "bg-indigo-50 text-indigo-700" },
  cancelled: { label: "Dibatalkan", className: "bg-slate-100 text-slate-600" },
  expired: { label: "Kedaluwarsa", className: "bg-slate-100 text-slate-600" },
  failed: { label: "Gagal", className: "bg-rose-50 text-rose-700" },
};

export default function PaymentVerification({ embedded = false }: { embedded?: boolean }) {
  const confirm = useConfirmDialog();
  const admin = useMemo(readStoredAdmin, []);
  const canManagePaymentChannels = canAdmin(admin, ADMIN_PERMISSIONS.FINANCE_PAYMENTS);
  const [section, setSection] = useState<"queue" | "channels">("queue");
  const [data, setData] = useState<ResponseData | null>(null);
  const [channelConfig, setChannelConfig] = useState<PaymentChannelsResponse | null>(null);
  const [selectedChannels, setSelectedChannels] = useState<string[]>([]);
  const [loadingChannels, setLoadingChannels] = useState(false);
  const [savingChannels, setSavingChannels] = useState(false);
  const [loading, setLoading] = useState(true);
  const [processingId, setProcessingId] = useState<number | null>(null);
  const [tab, setTab] = useState<"pending" | "history">("pending");
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState("");
  const [debouncedSearch, setDebouncedSearch] = useState("");
  const [status, setStatus] = useState("all");
  const [proof, setProof] = useState<Payment | null>(null);
  const [rejecting, setRejecting] = useState<Payment | null>(null);
  const [rejectReason, setRejectReason] = useState("");
  const [reconciling, setReconciling] = useState<Payment | null>(null);
  const [actualReceived, setActualReceived] = useState("");
  const [copiedRef, setCopiedRef] = useState<string | null>(null);
  const rejectTextareaRef = useRef<HTMLTextAreaElement | null>(null);
  const reconcileInputRef = useRef<HTMLInputElement | null>(null);

  const copyReference = async (value: string) => {
    try {
      await navigator.clipboard.writeText(value);
      setCopiedRef(value);
      window.setTimeout(() => setCopiedRef((cur) => (cur === value ? null : cur)), 1500);
    } catch {
      notify.error("Gagal menyalin referensi.");
    }
  };

  useEffect(() => {
    const timer = window.setTimeout(() => setDebouncedSearch(search.trim()), 350);
    return () => window.clearTimeout(timer);
  }, [search]);

  const load = useCallback(async (silent = false) => {
    if (!silent) setLoading(true);
    try {
      const params = new URLSearchParams();
      if (debouncedSearch) params.set("search", debouncedSearch);
      if (tab === "history" && status !== "all") params.set("status", status);
      const query = params.toString();
      const response = await http.get<ResponseData>(`/admin/finance/payments${query ? `?${query}` : ""}`);
      setData(response.data);
    } catch (error) {
      if (!silent) notify.error(getApiError(error, "Data pembayaran tidak dapat dimuat."));
    } finally {
      if (!silent) setLoading(false);
    }
  }, [debouncedSearch, status, tab]);

  useEffect(() => {
    void load();
    const refresh = window.setInterval(() => {
      if (document.visibilityState === "visible") void load(true);
    }, 30_000);
    const onDataChanged = () => void load(true);
    window.addEventListener("bimbelku:data-changed", onDataChanged);
    return () => {
      window.clearInterval(refresh);
      window.removeEventListener("bimbelku:data-changed", onDataChanged);
    };
  }, [load]);

  const loadChannels = useCallback(async () => {
    if (!canManagePaymentChannels) return;
    setLoadingChannels(true);
    try {
      const response = await http.get<PaymentChannelsResponse>("/admin/finance/payment-channels");
      setChannelConfig(response.data);
      setSelectedChannels(response.data.active_channels || []);
    } catch (error) {
      notify.error(getApiError(error, "Konfigurasi kanal Xendit tidak dapat dimuat."));
    } finally {
      setLoadingChannels(false);
    }
  }, [canManagePaymentChannels]);

  useEffect(() => {
    if (section === "channels" && canManagePaymentChannels && !channelConfig && !loadingChannels) {
      void loadChannels();
    }
  }, [section, canManagePaymentChannels, channelConfig, loadingChannels, loadChannels]);

  const toggleChannel = (code: string) => {
    setSelectedChannels((current) =>
      current.includes(code) ? current.filter((item) => item !== code) : [...current, code],
    );
  };

  const publicSelectedCount = useMemo(
    () => selectedChannels.filter((code) => code !== "NEXCASH").length,
    [selectedChannels],
  );

  const hasChannelChanges = useMemo(() => {
    if (!channelConfig) return false;
    const saved = [...(channelConfig.active_channels || [])].sort();
    const current = [...selectedChannels].sort();
    return saved.length !== current.length || saved.some((code, idx) => code !== current[idx]);
  }, [channelConfig, selectedChannels]);

  const saveChannels = async () => {
    if (!hasChannelChanges) return;
    if (publicSelectedCount === 0) {
      notify.error("Pilih minimal satu kanal pembayaran publik yang aktif.");
      return;
    }
    const approved = await confirm({
      title: "Simpan perubahan kanal Xendit aktif?",
      description: `${publicSelectedCount} kanal publik akan disimpan ke database dan langsung memperbarui ringkasan kebijakan pengembalian dana pada halaman checkout murid.`,
      confirmText: "Simpan perubahan",
      tone: "warning",
    });
    if (!approved) return;
    setSavingChannels(true);
    try {
      const response = await http.put<PaymentChannelsResponse & { message?: string }>("/admin/finance/payment-channels", {
        channels: selectedChannels,
      });
      setChannelConfig(response.data);
      setSelectedChannels(response.data.active_channels || []);
      notify.success(response.data.message || "Daftar kanal Xendit aktif berhasil disimpan.");
      window.dispatchEvent(new Event("bimbelku:data-changed"));
    } catch (error) {
      notify.error(getApiError(error, "Daftar kanal Xendit belum dapat disimpan."));
    } finally {
      setSavingChannels(false);
    }
  };

  const resetChannelsToDefault = async () => {
    const approved = await confirm({
      title: "Reset kanal Xendit ke default?",
      description: "Daftar kanal aktif di database akan dihapus sehingga kembali mengikuti pengaturan default server.",
      confirmText: "Reset ke Default",
      tone: "warning",
    });
    if (!approved) return;
    setSavingChannels(true);
    try {
      const response = await http.put<PaymentChannelsResponse & { message?: string }>("/admin/finance/payment-channels", {
        reset_to_default: true,
      });
      setChannelConfig(response.data);
      setSelectedChannels(response.data.active_channels || []);
      notify.success(response.data.message || "Kanal Xendit aktif dikembalikan ke pengaturan default.");
      window.dispatchEvent(new Event("bimbelku:data-changed"));
    } catch (error) {
      notify.error(getApiError(error, "Pengaturan kanal belum dapat direset."));
    } finally {
      setSavingChannels(false);
    }
  };

  const filteredRows = useMemo(() => {
    const source = tab === "pending" ? data?.pending || [] : data?.history || [];
    const needle = search.trim().toLowerCase();
    return source.filter((item) => {
      const matchesSearch = !needle || [
        item.order_id,
        item.student?.name,
        item.student?.email,
        item.title,
        item.sender_name,
        item.payment_channel_label,
        item.gateway_channel_code,
        item.gateway_session_id,
        item.gateway_payment_request_id,
        item.gateway_payment_id,
      ]
        .filter(Boolean)
        .some((value) => String(value).toLowerCase().includes(needle));
      const matchesStatus = tab === "pending" || status === "all" || item.status === status;
      return matchesSearch && matchesStatus;
    });
  }, [data, search, status, tab]);

  useEffect(() => setPage(1), [search, status, tab]);
  const lastPage = Math.max(1, Math.ceil(filteredRows.length / 25));
  const rows = filteredRows.slice((page - 1) * 25, page * 25);

  const verify = async (payment: Payment, nextStatus: "paid" | "rejected", reason?: string, actualAmount?: number) => {
    setProcessingId(payment.id);
    try {
      const response = await http.post("/admin/verify-payment", {
        order_id: payment.id,
        status: nextStatus,
        reason: nextStatus === "rejected" ? reason : null,
        actual_received_amount: nextStatus === "paid" ? actualAmount : null,
      });
      notify.success(response.data?.message || "Pembayaran berhasil diproses.");
      setProof(null);
      setRejecting(null);
      setRejectReason("");
      setReconciling(null);
      setActualReceived("");
      await load();
      window.dispatchEvent(new Event("bimbelku:data-changed"));
    } catch (error) {
      const details = getApiErrorDetails(error, "Pembayaran tidak dapat diproses.");
      notify.error(details.message);
      // Jika status order berubah dari tab lain / aksi murid, tutup modal & sinkronkan daftar admin
      // agar tombol lama tidak terus terlihat dan memicu aksi pada data stale.
      if (details.status === 409 || details.status === 422) {
        setProof(null);
        setRejecting(null);
        setReconciling(null);
        await load();
        window.dispatchEvent(new Event("bimbelku:data-changed"));
      }
    } finally {
      setProcessingId(null);
    }
  };

  const accept = (payment: Payment) => {
    setReconciling(payment);
    setActualReceived("");
  };

  const reconcile = async () => {
    if (!reconciling) return;
    const amount = Number(actualReceived.replace(/[^0-9]/g, ""));
    if (!Number.isFinite(amount) || amount <= 0) {
      notify.error("Masukkan nominal dana yang masuk di mutasi rekening.");
      return;
    }
    const required = reconciling.payment_outstanding_amount && reconciling.payment_outstanding_amount > 0
      ? reconciling.payment_outstanding_amount
      : (reconciling.external_payment_amount ?? reconciling.amount);
    const difference = amount - required;
    const approved = await confirm({
      title: difference < 0 ? "Catat kurang bayar?" : difference > 0 ? "Catat kelebihan bayar?" : "Konfirmasi pembayaran?",
      description: difference < 0
        ? `Dana masuk ${rupiah(amount)}. Masih kurang ${rupiah(Math.abs(difference))}; pesanan belum aktif dan murid akan diminta melunasi kekurangannya.`
        : difference > 0
          ? `Dana masuk ${rupiah(amount)}. Kelebihan ${rupiah(difference)} akan masuk ke Saldo BimbelKu dan pesanan diproses.`
          : `Dana masuk tepat ${rupiah(amount)}. Pesanan akan diproses setelah konfirmasi.`,
      confirmText: "Konfirmasi nominal",
      tone: "warning",
    });
    if (approved) await verify(reconciling, "paid", undefined, amount);
  };

  const reject = async () => {
    if (!rejecting || rejectReason.trim().length < 10) {
      notify.error("Alasan penolakan minimal 10 karakter.");
      return;
    }
    const approved = await confirm({
      title: "Tolak bukti pembayaran?",
      description: rejecting.will_refund_if_accepted
        ? rejecting.refund_reason_if_accepted === "capacity_full"
          ? "Peringatan: kuota peserta terverifikasi sudah penuh. Periksa ulang bukti sebelum menolak. Jika ditolak, pendaftaran melebihi kuota ini dibatalkan tanpa refund karena bukti transfer dianggap tidak valid."
          : "Kelas Bersama sudah dibatalkan. Jika bukti ditolak, pembatalan selesai tanpa refund dan murid tidak dapat mengunggah ulang bukti untuk kelas ini."
        : rejecting.is_cheap_class && !rejecting.can_resubmit_if_rejected
          ? "Jika bukti ditolak, kursi dibatalkan karena batas waktu pembayaran, pendaftaran, atau kuota kelas sudah ditutup."
          : "Murid akan menerima alasan ini dan dapat mengunggah ulang bukti sebelum tenggat.",
      confirmText: "Tolak bukti",
      tone: "danger",
    });
    if (approved) await verify(rejecting, "rejected", rejectReason.trim());
  };

  return (
    <FinanceSectionFrame embedded={embedded} title="Pembayaran murid" subtitle="Verifikasi dana masuk murid dan rekonsiliasi pembayaran">
      <div className="space-y-6 pb-16">
        {canManagePaymentChannels && (
          <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-2 shadow-sm">
            <div className="flex flex-wrap gap-2">
              <button
                type="button"
                onClick={() => setSection("queue")}
                className={`min-h-11 rounded-xl px-4 text-sm font-black transition ${section === "queue" ? "bg-slate-950 text-white shadow-sm" : "text-slate-700 hover:bg-slate-100"}`}
              >
                Antrean &amp; Riwayat Pembayaran
              </button>
              <button
                type="button"
                onClick={() => setSection("channels")}
                className={`inline-flex min-h-11 items-center gap-2 rounded-xl px-4 text-sm font-black transition ${section === "channels" ? "bg-slate-950 text-white shadow-sm" : "text-slate-700 hover:bg-slate-100"}`}
              >
                <SlidersHorizontal size={15} />
                Kanal Xendit Aktif
              </button>
            </div>
            {channelConfig && (
              <span className="px-2 text-xs font-bold text-slate-600">
                Sumber kebijakan checkout: <strong className="text-slate-900">{channelConfig.source === "database" ? "Pengaturan Admin (DB)" : channelConfig.source === "env" ? "Environment (.env)" : "Default Merchant (24 kanal publik)"}</strong>
              </span>
            )}
          </div>
        )}

        {section === "channels" && canManagePaymentChannels ? (
          <section className="space-y-5 rounded-[1.75rem] border border-slate-200 bg-white p-5 shadow-sm sm:p-6" data-testid="admin-xendit-channels-panel">
            <div className="flex flex-col gap-3 border-b border-slate-100 pb-4 lg:flex-row lg:items-center lg:justify-between">
              <div>
                <h2 className="text-lg font-black text-slate-950">Kanal Pembayaran Xendit Aktif (32 Kanal IDR)</h2>
                <p className="mt-1 text-sm text-slate-600">
                  Mengatur daftar kanal yang tampil pada ketentuan pengembalian dana di checkout murid; pilihan kanal pada halaman pembayaran Xendit tetap mengikuti pengaturan akun merchant Xendit.
                </p>
                <p className="mt-1 text-xs text-slate-600">
                  Kapabilitas auto-refund bersifat tetap (<em>read-only</em>). Kanal <strong>NexCash (Sandbox)</strong> tidak ditampilkan pada teks checkout publik dan <strong>GoPay (Recurring)</strong> digabung ke <strong>GoPay</strong>.
                </p>
              </div>
              <div className="flex flex-wrap gap-2">
                <Button type="button" variant="outline" onClick={() => void loadChannels()} disabled={loadingChannels || savingChannels} className="min-h-11 rounded-xl">
                  <RefreshCw size={15} className={loadingChannels ? "animate-spin" : ""} />
                  Muat ulang
                </Button>
                <Button type="button" variant="outline" onClick={() => void resetChannelsToDefault()} disabled={loadingChannels || savingChannels} className="min-h-11 rounded-xl border-amber-200 text-amber-800 hover:bg-amber-50">
                  <RotateCcw size={15} />
                  Reset ke Default
                </Button>
                <Button type="button" onClick={() => void saveChannels()} disabled={loadingChannels || savingChannels || publicSelectedCount === 0 || !hasChannelChanges} className="min-h-11 rounded-xl bg-slate-950 text-white hover:bg-slate-800">
                  {savingChannels ? <Loader2 size={15} className="animate-spin" /> : <Save size={15} />}
                  Simpan perubahan ({selectedChannels.length})
                </Button>
              </div>
            </div>

            {channelConfig?.checkout_policy && (
              <div className="rounded-2xl border border-amber-200 bg-amber-50/70 p-4 text-xs leading-5 text-slate-700">
                <p className="font-black text-slate-900">Pratinjau teks kebijakan refund pada checkout murid saat ini</p>
                {channelConfig.checkout_policy.auto_refund_summary && (
                  <p className="mt-1.5">
                    <strong className="text-emerald-800">Auto-refund ke metode asal (diproses otomatis sesuai SLA penyedia):</strong>{" "}
                    {channelConfig.checkout_policy.auto_refund_summary}
                  </p>
                )}
                {channelConfig.checkout_policy.wallet_refund_summary && (
                  <p className="mt-1">
                    <strong className="text-amber-900">Pengembalian dana via Saldo BimbelKu (instan):</strong>{" "}
                    {channelConfig.checkout_policy.wallet_refund_summary}
                  </p>
                )}
              </div>
            )}

            {loadingChannels && !channelConfig ? (
              <div className="grid min-h-64 place-items-center"><Loader2 className="animate-spin text-indigo-600" /></div>
            ) : (
              <div className="space-y-5">
                {(channelConfig?.categories || []).map((category) => (
                  <div key={category.key} className="rounded-2xl border border-slate-200 p-4">
                    <div className="mb-3 flex items-center justify-between gap-2">
                      <h3 className="text-sm font-black uppercase tracking-wide text-slate-700">{category.label}</h3>
                      <span className="text-xs font-bold text-slate-400">
                        {category.channels.filter((item) => selectedChannels.includes(item.code)).length} / {category.channels.length} aktif
                      </span>
                    </div>
                    <div className="grid gap-2.5 sm:grid-cols-2 xl:grid-cols-3">
                      {category.channels.map((channel) => {
                        const checked = selectedChannels.includes(channel.code);
                        const capabilityTone = channel.refund_capability === "full_and_partial"
                          ? "bg-emerald-50 text-emerald-800 border-emerald-200"
                          : channel.refund_capability === "full_only"
                            ? "bg-sky-50 text-sky-800 border-sky-200"
                            : "bg-amber-50 text-amber-800 border-amber-200";
                        return (
                          <label
                            key={channel.code}
                            className={`flex cursor-pointer items-start gap-3 rounded-xl border p-3 transition ${checked ? "border-slate-900 bg-slate-50/80" : "border-slate-200 bg-white hover:bg-slate-50/40"}`}
                          >
                            <input
                              type="checkbox"
                              checked={checked}
                              onChange={() => toggleChannel(channel.code)}
                              className="mt-1 h-4 w-4 rounded border-slate-300 text-slate-950 focus:ring-slate-500"
                            />
                            <div className="min-w-0 flex-1">
                              <div className="flex flex-wrap items-center gap-1.5">
                                <span className="text-sm font-bold text-slate-900">{channel.label}</span>
                                {channel.is_sandbox_only && (
                                  <span className="rounded-full bg-slate-200 px-2 py-0.5 text-[10px] font-black text-slate-700">Sandbox</span>
                                )}
                              </div>
                              <p className="mt-0.5 font-mono text-[11px] text-slate-400">{channel.code}</p>
                              <span className={`mt-1.5 inline-flex rounded-full border px-2 py-0.5 text-[10px] font-black ${capabilityTone}`}>
                                {channel.refund_capability_label}
                              </span>
                            </div>
                          </label>
                        );
                      })}
                    </div>
                  </div>
                ))}
              </div>
            )}
          </section>
        ) : (
          <>
        <section className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
          <SummaryCard icon={Clock3} label="Menunggu pemeriksaan" value={String(data?.summary.pending_count || 0)} detail={rupiah(data?.summary.pending_amount || 0)} tone="amber" />
          <SummaryCard icon={CheckCircle2} label="Diterima 30 hari" value={rupiah(data?.summary.accepted_30_days || 0)} detail="Transfer manual & pembayaran otomatis Xendit" tone="emerald" />
          <SummaryCard icon={XCircle} label="Ditolak 30 hari" value={String(data?.summary.rejected_30_days || 0)} detail="Bukti perlu diperbaiki murid" tone="rose" />
          <SummaryCard icon={FileWarning} label="Masuk antrean refund" value={String(data?.summary.refund_pending_count || 0)} detail="Diproses pada tab Refund" tone="indigo" />
        </section>

        <section className="overflow-hidden rounded-[1.75rem] border border-slate-200 bg-white shadow-sm">
          <div className="flex flex-col gap-4 border-b border-slate-100 p-4 sm:p-5 lg:flex-row lg:flex-wrap lg:items-center lg:justify-between">
            <div className="flex w-fit shrink-0 rounded-xl bg-slate-100 p-1">
              <button type="button" onClick={() => setTab("pending")} className={`min-h-11 whitespace-nowrap rounded-lg px-4 text-sm font-black ${tab === "pending" ? "bg-white text-slate-950 shadow-sm" : "text-slate-600"}`}>Perlu diperiksa ({data?.pending.length || 0})</button>
              <button type="button" onClick={() => setTab("history")} className={`min-h-11 whitespace-nowrap rounded-lg px-4 text-sm font-black ${tab === "history" ? "bg-white text-slate-950 shadow-sm" : "text-slate-600"}`}>Riwayat</button>
            </div>
            <div className="flex min-w-0 flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
              <label className="relative min-w-0 sm:w-72 sm:shrink-0">
                <span className="sr-only">Cari pembayaran berdasarkan Invoice, murid, kanal, atau ID Xendit</span>
                <Search className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-500" size={16} />
                <Input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Cari Invoice, murid, kanal, atau ID Xendit" className="min-h-11 h-11 rounded-xl pl-9 pr-11 text-sm" />
                {search !== "" && (
                  <button type="button" onClick={() => setSearch("")} aria-label="Hapus pencarian pembayaran" className="absolute right-0 top-1/2 grid h-11 w-11 -translate-y-1/2 place-items-center rounded-xl text-slate-500 hover:text-slate-900">
                    <X size={15} />
                  </button>
                )}
              </label>
              {tab === "history" && (
                <ResponsiveSelect
                  value={status}
                  ariaLabel="Filter status pembayaran"
                  className="min-h-11 h-11 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-700 sm:w-48 sm:shrink-0"
                  options={[
                    { value: "all", label: "Semua status" },
                    { value: "paid", label: "Diterima" },
                    { value: "partially_refunded", label: "Refund sebagian" },
                    { value: "partially_paid", label: "Kurang bayar" },
                    { value: "rejected", label: "Ditolak" },
                    { value: "refund_pending", label: "Menunggu refund" },
                    { value: "refunded", label: "Refund selesai" },
                    { value: "expired", label: "Kedaluwarsa" },
                    { value: "cancelled", label: "Dibatalkan" },
                    { value: "failed", label: "Gagal" },
                  ]}
                  onValueChange={setStatus}
                />
              )}
              <Button type="button" variant="outline" onClick={() => void load(false)} disabled={loading} className="min-h-11 h-11 shrink-0 whitespace-nowrap rounded-xl"><RefreshCw size={16} className={loading ? "animate-spin" : ""} />Muat ulang</Button>
            </div>
            <p className="text-xs font-semibold text-slate-600 xl:ml-auto">Antrean diperbarui otomatis setiap 30 detik.</p>
          </div>

          {loading ? (
            <div className="grid min-h-72 place-items-center"><Loader2 className="animate-spin text-indigo-600" /></div>
          ) : rows.length === 0 ? (
            <div className="grid min-h-72 place-items-center p-8 text-center">
              <div>
                <CheckCircle2 className="mx-auto text-emerald-500" size={40} />
                <p className="mt-3 font-black text-slate-800">Belum ada data pembayaran.</p>
                <p className="mt-1 text-sm text-slate-600">Ubah kata kunci pencarian, filter status, atau muat ulang.</p>
                {(search !== "" || status !== "all") && (
                  <Button type="button" variant="outline" onClick={() => { setSearch(""); setStatus("all"); }} className="mt-4 min-h-11 rounded-xl">
                    <RotateCcw size={15} />
                    Atur ulang filter
                  </Button>
                )}
              </div>
            </div>
          ) : (
            <div className="divide-y divide-slate-100">
              {rows.map((payment) => {
                const isGatewayOrWallet = ["xendit", "wallet_plus_xendit", "bimbelku_wallet"].includes(payment.payment_provider || "");
                const isTerminalUnpaid = ["expired", "cancelled", "failed"].includes(payment.status);
                const walletTotal = (payment.wallet_reserved_amount || 0) + (payment.wallet_applied_amount || 0);
                const shownAmount = tab === "history"
                  ? (payment.display_amount ?? payment.external_paid_amount ?? payment.amount)
                  : (payment.external_payment_amount ?? payment.amount);
                const amountLabel = tab === "history" && isTerminalUnpaid
                  ? (payment.status === "expired" ? "Tagihan kedaluwarsa" : payment.status === "cancelled" ? "Tagihan dibatalkan" : "Tagihan gagal")
                  : walletTotal > 0
                    ? "Pembayaran eksternal"
                    : "Nominal";
                const gatewayRefs = [
                  { label: "Payment", value: payment.gateway_payment_id },
                  { label: "Request", value: payment.gateway_payment_request_id },
                  { label: "Session", value: payment.gateway_session_id },
                ].filter((ref): ref is { label: string; value: string } => Boolean(ref.value));

                return (
                <article key={payment.id} className="grid gap-4 p-4 sm:p-5 lg:grid-cols-[minmax(16rem,1.25fr)_minmax(12rem,.9fr)_minmax(11rem,.8fr)_minmax(18rem,auto)] lg:items-start">
                  <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2"><p className="font-black text-slate-950">{payment.student?.name || "Murid"}</p><span className="rounded-full bg-slate-100 px-2.5 py-1 text-[11px] font-black text-slate-500">{payment.order_id}</span></div>
                    <p className="mt-1 truncate text-sm font-semibold text-slate-600">{payment.title}</p>
                    <p className="mt-1 text-xs text-slate-600">{tab === "history" && payment.paid_at ? `Dibayar ${dateTime(payment.paid_at)}` : `${tab === "pending" ? "Dikirim" : "Diperbarui"} ${dateTime(payment.payment_submitted_at || payment.updated_at)}`}</p>
                    {tab === "pending" && <><div className="mt-2 flex flex-wrap gap-2"><span className="rounded-full bg-amber-50 px-2.5 py-1 text-[11px] font-black text-amber-800">{waitingDuration(payment.payment_submitted_at || payment.updated_at)}</span>{payment.is_cheap_class && needsPriorityReview(payment.class_start_at) && <span className="rounded-full bg-rose-50 px-2.5 py-1 text-[11px] font-black text-rose-700">Prioritas · kelas segera dimulai</span>}{payment.will_refund_if_accepted && <span className="rounded-full bg-violet-50 px-2.5 py-1 text-[11px] font-black text-violet-700">{payment.refund_reason_if_accepted === "capacity_full" ? "Kuota penuh · diarahkan ke refund" : "Kelas batal · diarahkan ke refund"}</span>}</div>{payment.will_refund_if_accepted && <p className="mt-2 max-w-xl text-xs font-bold leading-5 text-violet-700">Tetap periksa bukti transfer. Terima hanya jika dana benar-benar masuk; dana otomatis diarahkan ke antrean refund.</p>}</>}
                  </div>
                  <div>
                    <p className="text-xs font-black uppercase tracking-wide text-slate-600">{isGatewayOrWallet ? "Sumber / Kanal" : "Pengirim"}</p>
                    {isGatewayOrWallet ? (
                      <>
                        <p className="mt-1 text-sm font-bold text-slate-800">{payment.payment_channel_label || "Xendit (Pembayaran Otomatis)"}</p>
                        {gatewayRefs.length > 0 ? (
                          <div className="mt-1.5 space-y-1">
                            {gatewayRefs.map((ref) => (
                              <div key={`${ref.label}-${ref.value}`} className="flex items-center gap-1.5 font-mono text-xs text-slate-700">
                                <span className="font-sans font-bold text-slate-600">{ref.label}:</span>
                                <span className="truncate max-w-[10.5rem]">{ref.value}</span>
                                <button type="button" onClick={() => void copyReference(ref.value)} aria-label={`Salin ${ref.label} ${payment.order_id}`} title={`Salin ${ref.label}`} className="grid min-h-11 min-w-11 shrink-0 place-items-center rounded-xl border border-slate-200 text-slate-600 hover:border-orange-300 hover:text-orange-600">
                                  {copiedRef === ref.value ? <Check size={14} className="text-emerald-600" /> : <Copy size={14} />}
                                </button>
                              </div>
                            ))}
                          </div>
                        ) : (
                          <p className="mt-1 text-xs text-slate-600">Pembayaran otomatis</p>
                        )}
                      </>
                    ) : (
                      <>
                        <p className="mt-1 text-sm font-bold text-slate-800">{payment.sender_name || "Belum tercatat"}</p>
                        <p className="mt-1 text-xs text-slate-600">{payment.bank_name || "-"} · {payment.sender_account_number || "-"}</p>
                      </>
                    )}
                  </div>
                  <div>
                    <p className="text-xs font-black uppercase tracking-wide text-slate-600">{amountLabel}</p>
                    <p className={`mt-1 text-lg font-black ${tab === "history" && isTerminalUnpaid ? "text-slate-700" : "text-emerald-700"}`}>{rupiah(shownAmount)}</p>
                    {Boolean(walletTotal) && <p className="mt-1 text-[11px] font-bold text-indigo-700">Saldo BimbelKu: {rupiah(walletTotal)} · total {rupiah(payment.amount)}</p>}
                    {Boolean(payment.discount_amount) && <div className="mt-2 rounded-xl border border-orange-100 bg-orange-50 p-2.5 text-[11px] font-bold leading-5 text-orange-900"><p>Harga normal: {rupiah(payment.subtotal_amount ?? payment.amount)}</p><p>Voucher {payment.promotion?.code || payment.promotion?.title || "promo"}: -{rupiah(payment.discount_amount || 0)}</p><p className="font-black text-slate-900">Total tagihan: {rupiah(payment.amount)}</p></div>}
                    {tab === "history" && <span className={`mt-2 inline-flex rounded-full px-3 py-1 text-xs font-black ${statusMap[payment.status]?.className || "bg-slate-100 text-slate-700"}`}>{statusMap[payment.status]?.label || formatStatusLabel(payment.status, "Status lainnya")}</span>}
                  </div>
                  <div className="flex min-w-0 flex-wrap items-center gap-2 lg:justify-end">
                    {payment.payment_proof && <Button type="button" variant="outline" onClick={() => setProof(payment)} className="min-h-11 shrink-0 whitespace-nowrap rounded-xl"><Eye size={15} />Bukti</Button>}
                    {tab === "pending" ? <div className="flex min-w-0 flex-wrap gap-2"><Button type="button" variant="outline" disabled={processingId === payment.id} onClick={() => { setRejecting(payment); setRejectReason(""); }} className="min-h-11 shrink-0 whitespace-nowrap rounded-xl border-rose-200 text-rose-700">Tolak</Button><Button type="button" onClick={() => void accept(payment)} disabled={processingId === payment.id} className="min-h-11 shrink-0 whitespace-nowrap rounded-xl bg-slate-950">{processingId === payment.id && <Loader2 size={15} className="animate-spin" />}Terima</Button></div> : <div className="min-w-0 text-left text-xs leading-5 text-slate-600 lg:text-right">{payment.verifier?.name ? `Diproses ${payment.verifier.name} · ${dateTime(payment.verified_at || payment.updated_at)}` : isGatewayOrWallet && !isTerminalUnpaid ? `Otomatis sistem · ${dateTime(payment.paid_at || payment.updated_at)}` : dateTime(payment.updated_at)}{payment.payment_rejection_reason && <p className="mt-1 text-rose-700">{payment.payment_rejection_reason}</p>}</div>}
                  </div>
                </article>
                );
              })}
            </div>
          )}
          {!loading && filteredRows.length > 0 && <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 px-4 py-3 text-sm"><span className="text-slate-600">Maksimal 25 data per halaman · total {filteredRows.length}</span><div className="flex items-center gap-2"><button type="button" disabled={page <= 1} onClick={() => setPage((value) => Math.max(1, value - 1))} className="min-h-11 rounded-xl border border-slate-200 px-4 font-bold text-slate-700 disabled:opacity-40">Sebelumnya</button><span className="font-black text-slate-900">{page} / {lastPage}</span><button type="button" disabled={page >= lastPage} onClick={() => setPage((value) => Math.min(lastPage, value + 1))} className="min-h-11 rounded-xl border border-slate-200 px-4 font-bold text-slate-700 disabled:opacity-40">Berikutnya</button></div></div>}
        </section>
          </>
        )}
      </div>

      {proof && <ProofModal payment={proof} disabled={processingId === proof.id} onClose={() => setProof(null)} onAccept={() => void accept(proof)} onReject={() => { setRejecting(proof); setRejectReason(""); setProof(null); }} pending={tab === "pending"} />}
      <Dialog open={Boolean(rejecting)} onOpenChange={(open) => { if (!open) setRejecting(null); }}>
        <DialogContent hideCloseButton onOpenAutoFocus={(event) => { event.preventDefault(); rejectTextareaRef.current?.focus(); }} className="w-full max-w-lg gap-0 rounded-[1.75rem] border-0 bg-white p-5 shadow-2xl sm:p-6">
          {rejecting && (
            <>
              <div className="grid grid-cols-[2.75rem_minmax(0,1fr)_2.75rem] items-start gap-2">
                <button type="button" aria-label="Kembali ke daftar pembayaran" onClick={() => setRejecting(null)} className="grid min-h-11 min-w-11 place-items-center rounded-xl hover:bg-slate-100"><ArrowLeft size={18} /></button>
                <div className="min-w-0 text-center">
                  <DialogTitle asChild><p className="px-0 text-lg font-black text-slate-950">Tolak bukti pembayaran</p></DialogTitle>
                  <DialogDescription asChild><p className="mt-1 break-words text-sm text-slate-600">{rejecting.will_refund_if_accepted ? (rejecting.refund_reason_if_accepted === "capacity_full" ? "Peringatan: kuota peserta sudah penuh. Periksa ulang bukti transfer; menolak bukti akan membatalkan pendaftaran melebihi kuota tanpa refund." : "Kelas sudah dibatalkan. Penolakan akan menyelesaikan pembatalan tanpa refund.") : rejecting.is_cheap_class && !rejecting.can_resubmit_if_rejected ? "Batas unggah ulang sudah habis. Menolak bukti akan membatalkan kursi." : "Tuliskan alasan yang dapat dipahami murid."}</p></DialogDescription>
                </div>
                <button type="button" aria-label="Tutup dialog tolak bukti" onClick={() => setRejecting(null)} className="grid min-h-11 min-w-11 place-items-center rounded-xl hover:bg-slate-100"><X size={18} /></button>
              </div>
              <Label htmlFor="payment-reject-reason" className="mt-5 block text-sm font-black text-slate-800">Alasan penolakan pembayaran</Label>
              <textarea ref={rejectTextareaRef} id="payment-reject-reason" value={rejectReason} onChange={(event) => setRejectReason(event.target.value)} maxLength={500} className="mt-2 min-h-32 w-full rounded-xl border border-slate-200 p-4 text-sm outline-none focus:border-indigo-400 focus:ring-2 focus:ring-indigo-100" placeholder="Contoh: nominal pada bukti tidak sesuai dengan tagihan..." />
              <div className="mt-5 flex justify-end gap-2"><Button variant="outline" onClick={() => setRejecting(null)} className="min-h-11 rounded-xl">Batal</Button><Button onClick={() => void reject()} disabled={processingId === rejecting.id} className="min-h-11 rounded-xl bg-rose-600 hover:bg-rose-700">Tolak bukti</Button></div>
            </>
          )}
        </DialogContent>
      </Dialog>
      <Dialog open={Boolean(reconciling)} onOpenChange={(open) => { if (!open) setReconciling(null); }}>
        <DialogContent hideCloseButton onOpenAutoFocus={(event) => { event.preventDefault(); reconcileInputRef.current?.focus(); }} className="w-full max-w-lg gap-0 rounded-[1.75rem] border-0 bg-white p-5 shadow-2xl sm:p-6">
          {reconciling && (
            <>
              <div className="flex items-start justify-between gap-3">
                <div>
                  <DialogTitle asChild><p className="px-0 text-left text-lg font-black text-slate-950">Rekonsiliasi pembayaran</p></DialogTitle>
                  <DialogDescription asChild><p className="mt-1 text-sm text-slate-600">{reconciling.order_id} · {reconciling.student?.name}</p></DialogDescription>
                </div>
                <button type="button" aria-label="Tutup dialog rekonsiliasi" onClick={() => setReconciling(null)} className="grid min-h-11 min-w-11 place-items-center rounded-xl hover:bg-slate-100"><X size={18} /></button>
              </div>
              <div className="mt-5 grid grid-cols-2 gap-3 rounded-2xl bg-slate-50 p-4 text-sm">
                <div><p className="text-xs font-bold text-slate-600">Total tagihan</p><p className="mt-1 font-black">{rupiah(reconciling.amount)}</p></div>
                <div><p className="text-xs font-bold text-slate-600">Nominal yang harus dibayar</p><p className="mt-1 font-black">{rupiah(reconciling.payment_outstanding_amount && reconciling.payment_outstanding_amount > 0 ? reconciling.payment_outstanding_amount : (reconciling.external_payment_amount ?? reconciling.amount))}</p></div>
                {Boolean(reconciling.external_received_amount) && <div className="col-span-2"><p className="text-xs font-bold text-slate-600">Sudah diterima sebelumnya</p><p className="mt-1 font-black text-indigo-700">{rupiah(reconciling.external_received_amount || 0)}</p></div>}
              </div>
              <div className="mt-5">
                <Label htmlFor="reconcile-actual-received" className="text-sm font-black text-slate-800">Nominal dana yang masuk</Label>
                <div className="mt-2 flex h-12 items-center rounded-xl border border-slate-200 px-4 focus-within:border-indigo-400 focus-within:ring-2 focus-within:ring-indigo-100">
                  <span className="mr-2 text-sm font-bold text-slate-600">Rp</span>
                  <input ref={reconcileInputRef} id="reconcile-actual-received" inputMode="numeric" value={actualReceived} onChange={(event) => setActualReceived(event.target.value.replace(/[^0-9]/g, ""))} className="min-w-0 flex-1 bg-transparent text-lg font-black outline-none" placeholder="0" />
                </div>
              </div>
              {actualReceived && (() => {
                const required = reconciling.payment_outstanding_amount && reconciling.payment_outstanding_amount > 0 ? reconciling.payment_outstanding_amount : (reconciling.external_payment_amount ?? reconciling.amount);
                const difference = Number(actualReceived) - required;
                return <div className={`mt-3 rounded-xl p-3 text-sm font-bold ${difference < 0 ? "bg-amber-50 text-amber-800" : difference > 0 ? "bg-indigo-50 text-indigo-800" : "bg-emerald-50 text-emerald-800"}`}>{difference < 0 ? `Kurang ${rupiah(Math.abs(difference))}` : difference > 0 ? `Lebih ${rupiah(difference)} · masuk Saldo BimbelKu` : "Nominal tepat"}</div>;
              })()}
              <div className="mt-5 flex justify-end gap-2"><Button variant="outline" onClick={() => setReconciling(null)} className="min-h-11 rounded-xl">Batal</Button><Button onClick={() => void reconcile()} disabled={processingId === reconciling.id} className="min-h-11 rounded-xl bg-slate-950">Konfirmasi nominal</Button></div>
            </>
          )}
        </DialogContent>
      </Dialog>
    </FinanceSectionFrame>
  );
}

function FinanceSectionFrame({ embedded, title, subtitle, children }: { embedded: boolean; title: string; subtitle: string; children: React.ReactNode }) {
  return embedded ? <>{children}</> : <AdminLayout title={title} subtitle={subtitle}>{children}</AdminLayout>;
}

function SummaryCard({ icon: Icon, label, value, detail, tone }: { icon: typeof CreditCard; label: string; value: string; detail: string; tone: "amber" | "emerald" | "rose" | "indigo" }) {
  const styles = { amber: "bg-amber-50 text-amber-700", emerald: "bg-emerald-50 text-emerald-700", rose: "bg-rose-50 text-rose-700", indigo: "bg-indigo-50 text-indigo-700" }[tone];
  return <article className="rounded-[1.5rem] border border-slate-100 bg-white p-5 shadow-sm"><span className={`grid h-11 w-11 place-items-center rounded-2xl ${styles}`}><Icon size={20} /></span><p className="mt-4 text-xs font-black uppercase tracking-wide text-slate-600">{label}</p><p className="mt-1 break-words text-2xl font-black text-slate-950">{value}</p><p className="mt-1 text-xs leading-5 text-slate-600">{detail}</p></article>;
}

function ProofModal({ payment, disabled, onClose, onAccept, onReject, pending }: { payment: Payment; disabled: boolean; onClose: () => void; onAccept: () => void; onReject: () => void; pending: boolean }) {
  return (
    <Dialog open onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent layer="detail" hideCloseButton className="max-h-[calc(100dvh-1.5rem)] w-full max-w-2xl gap-0 overflow-y-auto rounded-[1.75rem] border-0 bg-white p-0 shadow-2xl sm:max-h-[92dvh]">
        <div className="sticky top-0 z-10 grid grid-cols-[2.75rem_minmax(0,1fr)_2.75rem] items-start gap-2 border-b border-slate-100 bg-white/95 p-3 backdrop-blur sm:p-4">
          <button type="button" aria-label="Kembali ke daftar pembayaran" onClick={onClose} className="grid min-h-11 min-w-11 place-items-center rounded-xl hover:bg-slate-100"><ArrowLeft size={18} /></button>
          <div className="min-w-0 text-center">
            <DialogTitle asChild><p className="break-words px-0 font-black text-slate-950">Bukti transfer {payment.order_id}</p></DialogTitle>
            <DialogDescription asChild><p className="mt-1 break-words text-xs text-slate-600">{payment.student?.name} · transfer {rupiah(payment.external_payment_amount ?? payment.amount)}{(payment.wallet_reserved_amount || 0) + (payment.wallet_applied_amount || 0) ? ` · saldo ${rupiah((payment.wallet_reserved_amount || 0) + (payment.wallet_applied_amount || 0))}` : ""}</p></DialogDescription>
          </div>
          <button type="button" aria-label="Tutup pratinjau bukti" onClick={onClose} className="grid min-h-11 min-w-11 place-items-center rounded-xl hover:bg-slate-100"><X size={18} /></button>
        </div>
        <div className="p-4 sm:p-6">
          {payment.will_refund_if_accepted && <div className="mb-4 rounded-xl border border-violet-200 bg-violet-50 p-4 text-sm font-bold leading-6 text-violet-800">{payment.refund_reason_if_accepted === "capacity_full" ? "Kapasitas peserta terverifikasi sudah penuh. Jika bukti ini diterima, dana otomatis masuk antrean refund penuh dan peserta tidak ditambahkan." : "Kelas Bersama sudah dibatalkan. Jika bukti ini diterima, dana otomatis masuk antrean refund penuh. Jika ditolak, pembatalan selesai tanpa refund."}</div>}
          <div className="rounded-2xl bg-slate-100 p-2"><ProtectedImage source={payment.payment_proof || ""} alt={`Bukti pembayaran ${payment.order_id}`} className="mx-auto max-h-[60dvh] w-full rounded-xl object-contain" /></div>
          {pending && <div className="mt-5 grid gap-2 sm:grid-cols-2"><Button variant="outline" disabled={disabled} onClick={onReject} className="min-h-11 rounded-xl border-rose-200 text-rose-700">Tolak</Button><Button disabled={disabled} onClick={onAccept} className="min-h-11 rounded-xl bg-slate-950">Terima pembayaran</Button></div>}
        </div>
      </DialogContent>
    </Dialog>
  );
}
