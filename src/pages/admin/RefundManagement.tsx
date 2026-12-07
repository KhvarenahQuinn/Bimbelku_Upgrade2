import { notify } from "@/lib/notify";
import { useCallback, useEffect, useMemo, useState } from "react";
import {
  ArrowDownToLine,
  Check,
  CheckCircle2,
  Clock3,
  Copy,
  CreditCard,
  FileText,
  Landmark,
  Loader2,
  RefreshCw,
  RotateCcw,
  Search,
  WalletCards,
  X,
  XCircle,
} from "lucide-react";
import AdminLayout from "@/components/AdminLayout";
import { useConfirmDialog } from "@/components/ConfirmDialogProvider";
import { Button } from "@/components/ui/button";
import { ResponsiveSelect } from "@/components/ResponsiveSelect";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { openProtectedFile } from "@/components/ProtectedImage";
import { formatWibDateTime } from "@/lib/date";
import http, { getApiError } from "@/lib/http";
import { formatRefundStatusLabel } from "@/lib/statusLabels";
import { validateUpload } from "@/lib/validation";

type RefundItem = {
  id: number;
  refund_code?: string | null;
  order_id?: string | null;
  payment_channel_label?: string | null;
  is_partial_refund?: boolean;
  student?: { id: number; name: string; email: string } | null;
  subject?: string | null;
  amount: number;
  wallet_funded_amount: number;
  external_funded_amount: number;
  reason: string;
  status: string;
  needs_action?: boolean;
  action_label?: string | null;
  destination_method?: "bank_transfer" | "bimbelku_balance" | "xendit_original" | null;
  payment_provider?: string | null;
  gateway_status?: string | null;
  gateway_failure_code?: string | null;
  gateway_failure_message?: string | null;
  gateway_refund_id?: string | null;
  gateway_submitted_at?: string | null;
  gateway_processed_at?: string | null;
  last_reconciled_at?: string | null;
  stage?: string | null;
  stage_label?: string | null;
  status_message?: string | null;
  destination_selected_at?: string | null;
  destination_selection_version?: number;
  bank_destination: {
    bank_name?: string | null;
    account_name?: string | null;
    account_number?: string | null;
    is_complete: boolean;
  };
  wallet_balance_after?: number | null;
  proof_url?: string | null;
  notes?: string | null;
  processor?: { id: number; name: string } | null;
  source_type?: string | null;
  booking_id?: number | null;
  cheap_class_enrollment_id?: number | null;
  is_under_quota_cancellation?: boolean;
  cost_bearer?: "tutor_share" | "platform" | null;
  decided_by?: string | null;
  decision_notes?: string | null;
  processed_at?: string | null;
  created_at: string;
  updated_at?: string | null;
};

type RefundResponse = {
  summary: {
    pending_count: number;
    pending_amount: number;
    failed_count?: number;
    bank_paid_30_days: number;
    wallet_credited_30_days: number;
    wallet_liability: number;
  };
  pending: RefundItem[];
  history: RefundItem[];
};

const rupiah = (value: number) => new Intl.NumberFormat("id-ID", {
  style: "currency",
  currency: "IDR",
  maximumFractionDigits: 0,
}).format(value || 0);

const dateTime = (value?: string | null) => formatWibDateTime(value, { dateStyle: "medium", timeStyle: "short", fallback: "-" });

const GATEWAY_STATUS_LABELS: Record<string, string> = {
  PENDING: "Menunggu Xendit",
  SUBMITTING: "Sedang dikirim ke Xendit",
  SUCCEEDED: "Berhasil",
  FAILED: "Gagal diproses",
  REJECTED: "Ditolak Xendit",
  CANCELLED: "Dibatalkan",
};

const formatGatewayStatus = (status?: string | null) =>
  status ? GATEWAY_STATUS_LABELS[status.toUpperCase()] || formatRefundStatusLabel(status, "Dalam proses") : null;

export default function RefundManagement({ embedded = false }: { embedded?: boolean }) {
  const confirm = useConfirmDialog();
  const [data, setData] = useState<RefundResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [tab, setTab] = useState<"pending" | "history">("pending");
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState("");
  const [debouncedSearch, setDebouncedSearch] = useState("");
  const [destinationFilter, setDestinationFilter] = useState("all");
  const [selected, setSelected] = useState<RefundItem | null>(null);
  const [proof, setProof] = useState<File | null>(null);
  const [notes, setNotes] = useState("");
  const [processingId, setProcessingId] = useState<number | null>(null);
  const [syncingXendit, setSyncingXendit] = useState(false);
  const [copiedRef, setCopiedRef] = useState<string | null>(null);

  const processing = processingId !== null;

  const copyReference = async (value: string) => {
    try {
      await navigator.clipboard.writeText(value);
      setCopiedRef(value);
      window.setTimeout(() => setCopiedRef((cur) => (cur === value ? null : cur)), 1500);
    } catch {
      notify.error("Gagal menyalin referensi.");
    }
  };

  const closeProcess = () => {
    setSelected(null);
    setProof(null);
    setNotes("");
  };

  useEffect(() => {
    const timer = window.setTimeout(() => setDebouncedSearch(search.trim()), 350);
    return () => window.clearTimeout(timer);
  }, [search]);

  const automaticAction = async (item: RefundItem, action: "reconcile" | "retry") => {
    if (action === "retry") {
      const code = item.refund_code || `Refund #${item.id}`;
      const approved = await confirm({
        title: "Coba ulang refund ke metode pembayaran asal?",
        description: `${code} sebesar ${rupiah(item.amount)} akan dikirim ulang ke metode pembayaran asal (${item.payment_channel_label || "Xendit"}) dengan referensi yang sama.`,
        confirmText: "Coba ulang refund",
        tone: "warning",
      });
      if (!approved) return;
    }
    setProcessingId(item.id);
    try {
      const response = await http.post(`/admin/refunds/${item.id}/${action}`, {}, {
        headers: action === "retry" ? { "Idempotency-Key": `refund-retry-${item.id}-${Date.now()}` } : undefined,
      });
      notify.success(response.data?.message || "Status refund diperbarui.");
      await load(true);
      window.dispatchEvent(new Event("bimbelku:data-changed"));
    } catch (error) {
      notify.error(getApiError(error, "Status refund belum dapat diperbarui."));
    } finally {
      setProcessingId(null);
    }
  };

  const settleFailedToWallet = async (item: RefundItem) => {
    const code = item.refund_code || `Refund #${item.id}`;
    const approved = await confirm({
      title: "Pindahkan refund gagal ke Saldo BimbelKu?",
      description: `${code} sebesar ${rupiah(item.amount)} akan dikreditkan ke Saldo BimbelKu murid dan refund ditandai selesai. Kredit bersifat idempotent, klik ulang tidak akan menggandakan saldo.`,
      confirmText: "Masukkan ke saldo",
      tone: "warning",
    });
    if (!approved) return;
    setProcessingId(item.id);
    try {
      const response = await http.post(`/admin/refunds/${item.id}/complete`, { destination_method: "bimbelku_balance" }, {
        headers: { "Idempotency-Key": `refund-wallet-${item.id}-${Date.now()}` },
      });
      notify.success(response.data?.message || "Refund dipindahkan ke Saldo BimbelKu.");
      closeProcess();
      await load();
      window.dispatchEvent(new Event("bimbelku:data-changed"));
    } catch (error) {
      notify.error(getApiError(error, "Refund gagal belum dapat dipindahkan ke saldo."));
      await load(true);
    } finally {
      setProcessingId(null);
    }
  };

  const load = useCallback(async (silent = false, reconcile = false) => {
    if (!silent) setLoading(true);
    try {
      const params = new URLSearchParams();
      if (debouncedSearch) params.set("search", debouncedSearch);
      if (destinationFilter !== "all") params.set("destination", destinationFilter);
      if (reconcile) params.set("reconcile", "1");
      const query = params.toString();
      const response = await http.get<RefundResponse>(`/admin/finance/refunds${query ? `?${query}` : ""}`);
      setData(response.data);
    } catch (error) {
      if (!silent) notify.error(getApiError(error, "Data refund tidak dapat dimuat."));
    } finally {
      if (!silent) setLoading(false);
    }
  }, [debouncedSearch, destinationFilter]);

  const syncXenditStatus = async () => {
    setSyncingXendit(true);
    try {
      await load(true, true);
      notify.success("Status refund Xendit berhasil disinkronkan.");
      window.dispatchEvent(new Event("bimbelku:data-changed"));
    } finally {
      setSyncingXendit(false);
    }
  };

  useEffect(() => {
    const refresh = () => {
      if (document.visibilityState === "visible") void load(true);
    };

    void load();
    const timer = window.setInterval(refresh, 15_000);
    window.addEventListener("focus", refresh);
    document.addEventListener("visibilitychange", refresh);
    window.addEventListener("bimbelku:data-changed", refresh);

    return () => {
      window.clearInterval(timer);
      window.removeEventListener("focus", refresh);
      document.removeEventListener("visibilitychange", refresh);
      window.removeEventListener("bimbelku:data-changed", refresh);
    };
  }, [load]);

  const filteredRows = useMemo(() => {
    const source = tab === "pending" ? data?.pending || [] : data?.history || [];
    const needle = search.trim().toLowerCase();
    return source.filter((item) => {
      const matchesSearch = !needle || [item.refund_code, item.order_id, item.gateway_refund_id, item.payment_channel_label, item.student?.name, item.student?.email, item.subject, item.reason]
        .filter(Boolean)
        .some((value) => String(value).toLowerCase().includes(needle));
      const isSelected = Boolean(item.destination_method && item.destination_selected_at);
      const matchesDestination = destinationFilter === "all"
        || (destinationFilter === "unselected" && !isSelected)
        || (destinationFilter !== "unselected" && isSelected && item.destination_method === destinationFilter);
      return matchesSearch && matchesDestination;
    });
  }, [data, destinationFilter, search, tab]);
  const pendingActionCount = data?.pending.filter((item) => item.needs_action).length || 0;

  useEffect(() => setPage(1), [destinationFilter, search, tab]);
  const lastPage = Math.max(1, Math.ceil(filteredRows.length / 25));
  const rows = filteredRows.slice((page - 1) * 25, page * 25);

  const openProcess = (item: RefundItem) => {
    if (!item.destination_method || !item.destination_selected_at) {
      notify.warning("Murid belum memilih tujuan refund.");
      return;
    }
    setSelected(item);
    setProof(null);
    setNotes("");
  };

  const chooseProof = (event: React.ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0];
    if (!file) return;
    const error = validateUpload(file, {
      label: "Bukti refund",
      maxSizeMb: 5,
      extensions: ["jpg", "jpeg", "png", "webp"],
    });
    if (error) {
      notify.error(error);
      event.target.value = "";
      return;
    }
    setProof(file);
  };

  const complete = async () => {
    if (!selected?.destination_method || !selected.destination_selection_version) {
      notify.warning("Pilihan tujuan refund perlu dimuat ulang sebelum diproses.");
      await load(true);
      return;
    }
    const bankTransfer = selected.destination_method === "bank_transfer";
    const xenditRefund = selected.destination_method === "xendit_original";
    if (bankTransfer && !selected.bank_destination.is_complete) {
      notify.error("Tujuan rekening/e-wallet refund belum lengkap.");
      return;
    }
    if (bankTransfer && selected.external_funded_amount > 0.009 && !proof) {
      notify.error("Bukti transfer bagian refund rekening/e-wallet wajib diunggah.");
      return;
    }

    const approved = await confirm({
      title: xenditRefund ? "Kembalikan ke metode pembayaran asal?" : bankTransfer ? "Catat transfer refund?" : "Masukkan refund ke Saldo BimbelKu?",
      description: xenditRefund
        ? `${rupiah(selected.external_funded_amount)} akan dikembalikan ke metode pembayaran asal. Status akhir diperbarui oleh sistem.`
        : bankTransfer
        ? selected.wallet_funded_amount > 0.009
          ? `Pastikan ${rupiah(selected.external_funded_amount)} sudah ditransfer ke rekening/e-wallet. ${rupiah(selected.wallet_funded_amount)} yang semula dibayar dari Saldo BimbelKu akan otomatis kembali ke saldo murid.`
          : `Pastikan ${rupiah(selected.external_funded_amount)} sudah ditransfer ke rekening/e-wallet yang dipilih murid.`
        : `${rupiah(selected.amount)} akan masuk ke Saldo BimbelKu sesuai pilihan murid dan tercatat sebagai mutasi permanen.`,
      confirmText: xenditRefund ? "Proses refund" : bankTransfer ? "Sudah ditransfer" : "Masukkan ke saldo",
      tone: "warning",
    });
    if (!approved) return;

    const form = new FormData();
    form.append("destination_selection_version", String(selected.destination_selection_version));
    if (proof) form.append("proof", proof);
    if (notes.trim()) form.append("notes", notes.trim());

    setProcessingId(selected.id);
    try {
      const response = await http.post(`/admin/refunds/${selected.id}/complete`, form);
      notify.success(response.data?.message || "Refund berhasil diselesaikan.");
      closeProcess();
      await load();
      window.dispatchEvent(new Event("bimbelku:data-changed"));
    } catch (error) {
      notify.error(getApiError(error, "Refund tidak dapat diproses."));
      await load(true);
    } finally {
      setProcessingId(null);
    }
  };

  const failedCount = data?.summary.failed_count || 0;

  return (
    <FinanceSectionFrame embedded={embedded} title="Refund" subtitle="Refund otomatis dipantau sistem. Admin menangani refund yang gagal atau diproses manual.">
      <div className="space-y-6 pb-16">
        <section className="grid gap-3 sm:grid-cols-2 xl:grid-cols-6">
          <Metric icon={Clock3} label="Perlu diproses" value={String(data?.summary.pending_count || 0)} detail={failedCount > 0 ? `${rupiah(data?.summary.pending_amount || 0)} · termasuk ${failedCount} gagal` : rupiah(data?.summary.pending_amount || 0)} tone="amber" />
          <Metric icon={XCircle} label="Gagal" value={String(failedCount)} detail="Perlu coba ulang atau pindahkan ke saldo" tone="rose" />
          <Metric icon={Landmark} label="Metode asal / transfer (30 hari)" value={rupiah(data?.summary.bank_paid_30_days || 0)} detail="Auto-refund metode asal & transfer rekening" tone="emerald" />
          <Metric icon={WalletCards} label="Masuk saldo 30 hari" value={rupiah(data?.summary.wallet_credited_30_days || 0)} detail="Termasuk pengembalian bagian saldo dari refund campuran" tone="indigo" />
          <Metric icon={CreditCard} label="Total Saldo BimbelKu murid" value={rupiah(data?.summary.wallet_liability || 0)} detail="Saldo tersedia + saldo tertahan" tone="slate" />
          <Metric icon={CheckCircle2} label="Aturan nominal" value="Sesuai sistem" detail="Penuh atau proporsional sisa sesi sesuai kasus" tone="rose" />
        </section>

        <section className="overflow-hidden rounded-[1.75rem] border border-slate-200 bg-white shadow-sm">
          <div className="flex flex-col gap-4 border-b border-slate-100 p-4 sm:p-5 lg:flex-row lg:flex-wrap lg:items-center lg:justify-between">
            <div className="flex w-fit shrink-0 rounded-xl bg-slate-100 p-1">
              <button type="button" onClick={() => setTab("pending")} className={`flex min-h-11 items-center gap-2 whitespace-nowrap rounded-lg px-4 text-sm font-black ${tab === "pending" ? "bg-white text-slate-950 shadow-sm" : "text-slate-600"}`}>Perlu diproses ({data?.pending.length || 0}){pendingActionCount > 0 && <span className="inline-flex items-center gap-1 rounded-full bg-rose-100 px-2 py-0.5 text-[10px] font-black text-rose-700" aria-label={`${pendingActionCount} refund perlu tindakan`}><span className="h-2 w-2 rounded-full bg-rose-600" />{pendingActionCount}</span>}</button>
              <button type="button" onClick={() => setTab("history")} className={`min-h-11 whitespace-nowrap rounded-lg px-4 text-sm font-black ${tab === "history" ? "bg-white text-slate-950 shadow-sm" : "text-slate-600"}`}>Riwayat</button>
            </div>
            <div className="flex min-w-0 flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
              <label className="relative min-w-0 sm:w-64 sm:shrink-0">
                <span className="sr-only">Cari refund berdasarkan kode RFD, Invoice, ID Xendit, atau murid</span>
                <Search className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-500" size={16} />
                <Input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Cari RFD, Invoice, ID Xendit, atau murid" className="min-h-11 h-11 rounded-xl pl-9 pr-11 text-sm" />
                {search !== "" && (
                  <button type="button" onClick={() => setSearch("")} aria-label="Hapus pencarian refund" className="absolute right-0 top-1/2 grid h-11 w-11 -translate-y-1/2 place-items-center rounded-xl text-slate-500 hover:text-slate-900">
                    <X size={15} />
                  </button>
                )}
              </label>
              <ResponsiveSelect
                value={destinationFilter}
                ariaLabel="Filter tujuan refund"
                className="min-h-11 h-11 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-700 sm:w-52 sm:shrink-0"
                options={[
                  { value: "all", label: "Semua tujuan" },
                  { value: "xendit_original", label: "Metode pembayaran asal" },
                  { value: "bimbelku_balance", label: "Saldo BimbelKu" },
                  { value: "bank_transfer", label: "Rekening/e-wallet" },
                  { value: "unselected", label: "Belum dipilih" },
                ]}
                onValueChange={setDestinationFilter}
              />
              <Button type="button" variant="outline" onClick={() => void syncXenditStatus()} disabled={syncingXendit || loading} className="min-h-11 h-11 shrink-0 whitespace-nowrap rounded-xl border-sky-200 bg-sky-50/70 text-sky-900 hover:bg-sky-100">
                <RefreshCw size={16} className={syncingXendit ? "animate-spin" : ""} />
                Sinkronkan status Xendit
              </Button>
              <Button type="button" variant="outline" onClick={() => void load()} disabled={loading} className="min-h-11 h-11 shrink-0 whitespace-nowrap rounded-xl">
                <RefreshCw size={16} className={loading ? "animate-spin" : ""} />
                Muat ulang
              </Button>
            </div>
          </div>

          {loading ? (
            <div className="grid min-h-72 place-items-center"><Loader2 className="animate-spin text-indigo-600" /></div>
          ) : rows.length === 0 ? (
            <div className="grid min-h-72 place-items-center p-8 text-center">
              <div>
                <CheckCircle2 className="mx-auto text-emerald-500" size={40} />
                <p className="mt-3 font-black text-slate-800">Belum ada data refund.</p>
                {(search !== "" || destinationFilter !== "all") && (
                  <Button type="button" variant="outline" onClick={() => { setSearch(""); setDestinationFilter("all"); }} className="mt-4 min-h-11 rounded-xl">
                    <RotateCcw size={15} />
                    Atur ulang filter
                  </Button>
                )}
              </div>
            </div>
          ) : (
            <div className="divide-y divide-slate-100">
              {rows.map((item) => (
                <article key={item.id} className={`grid gap-4 p-4 sm:p-5 xl:grid-cols-[1fr_.9fr_.8fr_auto] xl:items-center ${tab === "pending" && item.needs_action ? "border-l-4 border-l-rose-500 bg-rose-50/30" : ""}`}>
                  <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <p className="font-black text-slate-950">{item.student?.name || "Murid"}</p>
                      {item.refund_code && (
                        <span className="inline-flex items-center gap-1 rounded-full bg-indigo-50 pl-2.5 pr-1 py-0.5 font-mono text-[11px] font-black text-indigo-800">
                          {item.refund_code}
                          <button type="button" onClick={() => void copyReference(item.refund_code!)} aria-label={`Salin kode refund ${item.refund_code}`} title="Salin kode refund" className="grid min-h-11 min-w-11 -my-2 place-items-center rounded-full text-indigo-700 hover:text-indigo-950">
                            {copiedRef === item.refund_code ? <Check size={13} className="text-emerald-600" /> : <Copy size={13} />}
                          </button>
                        </span>
                      )}
                      <span className="rounded-full bg-slate-100 px-2.5 py-1 text-[11px] font-black text-slate-700">{item.order_id || `Refund #${item.id}`}</span>
                      {tab === "pending" && item.needs_action && <span className="inline-flex items-center gap-1.5 rounded-full bg-rose-100 px-2.5 py-1 text-[11px] font-black text-rose-700"><span className="h-2 w-2 rounded-full bg-rose-600" />{item.action_label || "Perlu tindakan"}</span>}
                    </div>
                    <p className="mt-1 truncate text-sm font-semibold text-slate-700">{item.subject || "Pesanan belajar"}{item.payment_channel_label ? ` · ${item.payment_channel_label}` : ""}</p>
                    <p className="mt-2 text-xs leading-5 text-slate-600">{item.reason}</p>
                    <div className="mt-2 flex flex-wrap gap-1.5 text-[11px] font-black">
                      {item.is_under_quota_cancellation ? (
                        <span className="rounded-full bg-slate-100 px-2 py-1 text-slate-700">Kuota minimum tidak terpenuhi · ditanggung platform</span>
                      ) : (
                        <span className="rounded-full bg-amber-50 px-2 py-1 text-amber-800">{item.cost_bearer === "platform" ? "Ditanggung platform" : "Potong hak tutor"}</span>
                      )}
                      {item.decided_by === "admin" && <span className="rounded-full bg-slate-100 px-2 py-1 text-slate-700">Diputuskan admin</span>}
                      {item.source_type === "tutor_exit" && <span className="rounded-full bg-sky-50 px-2 py-1 text-sky-700">Sisa paket · tutor berhenti</span>}
                      {item.source_type === "lapsed_session" && <span className="rounded-full bg-indigo-50 px-2 py-1 text-indigo-700">Kendala sesi tidak terlaksana</span>}
                    </div>
                    {item.decision_notes && <p className="mt-1 text-[11px] leading-5 text-slate-600">Catatan keputusan: {item.decision_notes}</p>}
                  </div>
                  <div>
                    <p className="text-xs font-black uppercase tracking-wide text-slate-600">{item.is_partial_refund ? "Nominal sebagian (sisa sesi)" : "Nominal penuh"}</p>
                    <p className="mt-1 text-lg font-black text-rose-700">{rupiah(item.amount)}</p>
                    {item.wallet_funded_amount > 0 && <p className="mt-1 text-xs leading-5 text-indigo-700">Asal pembayaran: {rupiah(item.wallet_funded_amount)} saldo + {rupiah(item.external_funded_amount)} pembayaran eksternal.</p>}
                    <p className="mt-1 text-xs text-slate-600">Dibuat {dateTime(item.created_at)}</p>
                  </div>
                  <div>
                    <p className="text-xs font-black uppercase tracking-wide text-slate-600">Pilihan murid</p>
                    {!item.destination_method || !item.destination_selected_at ? (
                      <><p className="mt-1 text-sm font-black text-amber-700">Belum dipilih</p><p className="mt-1 text-xs text-slate-600">Admin menunggu murid memilih tujuan refund.</p></>
                    ) : item.destination_method === "bimbelku_balance" ? (
                      <><p className="mt-1 text-sm font-black text-indigo-700">Saldo BimbelKu</p><p className="mt-1 text-xs text-slate-600">Tidak dapat ditarik tunai.</p></>
                    ) : item.destination_method === "xendit_original" ? (
                      <>
                        <p className="mt-1 text-sm font-black text-sky-700">Metode pembayaran asal</p>
                        <p className="mt-1 text-xs text-slate-600">Diproses otomatis oleh sistem{item.gateway_status ? ` · ${formatGatewayStatus(item.gateway_status)}` : ""}.{item.gateway_status && <span className="ml-1 inline-block rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-slate-700">{item.gateway_status}</span>}</p>
                        <div className="mt-1 flex items-center gap-1.5 text-[11px] text-slate-600">
                          <span className="min-w-0 break-all">ID Refund Xendit: <span className="font-mono">{item.gateway_refund_id || "Belum tersedia"}</span></span>
                          {item.gateway_refund_id && (
                            <button type="button" onClick={() => void copyReference(item.gateway_refund_id!)} aria-label={`Salin ID Refund Xendit ${item.refund_code || item.id}`} title="Salin ID Refund Xendit" className="grid min-h-11 min-w-11 shrink-0 place-items-center rounded-xl border border-slate-200 text-slate-600 hover:border-orange-300 hover:text-orange-600">
                              {copiedRef === item.gateway_refund_id ? <Check size={14} className="text-emerald-600" /> : <Copy size={14} />}
                            </button>
                          )}
                        </div>
                        <p className="mt-1 text-[11px] text-slate-600">Dikirim {dateTime(item.gateway_submitted_at)} · diperiksa {dateTime(item.last_reconciled_at)}</p>
                        {item.status_message && <p className={`mt-1 text-xs leading-5 ${["failed", "needs_review"].includes(item.stage || "") ? "font-bold text-rose-700" : "text-slate-600"}`}>{item.status_message}</p>}
                      </>
                    ) : (
                      <><p className="mt-1 text-sm font-bold text-slate-800">{item.bank_destination.bank_name || "Rekening/e-wallet"}</p><p className="mt-1 break-all text-xs text-slate-600">{item.bank_destination.account_name || "-"} · {item.bank_destination.account_number || "-"}</p>{item.wallet_funded_amount > 0 && <p className="mt-1 text-xs font-bold leading-5 text-indigo-700">Admin transfer {rupiah(item.external_funded_amount)} · {rupiah(item.wallet_funded_amount)} otomatis kembali ke saldo.</p>}</>
                    )}
                    {tab === "history" && <><p className="mt-2 text-xs text-slate-600">{item.processor?.name || "Admin"} · {dateTime(item.processed_at)}</p>{item.destination_method === "bimbelku_balance" && item.wallet_balance_after !== null && item.wallet_balance_after !== undefined && <p className="mt-1 text-xs font-bold text-indigo-700">Saldo setelah refund: {rupiah(item.wallet_balance_after)}</p>}</>}
                  </div>
                  <div className="flex flex-wrap gap-2 xl:justify-end">
                    {tab === "pending" && item.status === "failed" && (
                      <Button disabled={processing} onClick={() => void settleFailedToWallet(item)} className="min-h-11 rounded-xl bg-indigo-700 hover:bg-indigo-800">
                        {processingId === item.id ? <Loader2 size={15} className="animate-spin" /> : <WalletCards size={15} />}
                        Pindahkan ke saldo
                      </Button>
                    )}
                    {tab === "pending" ? item.destination_method === "xendit_original" ? (
                      !["CHANNEL_AUTO_REFUND_UNSUPPORTED", "PARTIAL_AUTO_REFUND_UNSUPPORTED"].includes((item.gateway_failure_code || "").toUpperCase()) && (
                        <Button disabled={processing} onClick={() => void automaticAction(item, ["FAILED", "REJECTED", "SUBMITTING"].includes(item.gateway_status || "") ? "retry" : "reconcile")} className={`min-h-11 rounded-xl ${["FAILED", "REJECTED"].includes(item.gateway_status || "") ? "bg-rose-700 hover:bg-rose-800" : "bg-sky-700 hover:bg-sky-800"}`}>
                          <RefreshCw size={15} className={processingId === item.id ? "animate-spin" : ""} />
                          {["FAILED", "REJECTED", "SUBMITTING"].includes(item.gateway_status || "") ? "Coba ulang" : "Periksa status"}
                        </Button>
                      )
                    ) : (
                      <Button disabled={processing || !item.destination_method || !item.destination_selected_at} onClick={() => openProcess(item)} className="min-h-11 rounded-xl bg-slate-950 disabled:bg-slate-300">
                        <ArrowDownToLine size={15} />
                        {item.destination_method && item.destination_selected_at ? "Proses refund manual" : "Menunggu murid"}
                      </Button>
                    ) : (
                      <>
                        {item.proof_url && <Button variant="outline" className="min-h-11 rounded-xl" onClick={() => void openProtectedFile(item.proof_url!, `bukti-refund-${item.id}`).catch(() => notify.error("Bukti refund tidak dapat dibuka."))}><FileText size={15} />Bukti</Button>}
                        <span className={`inline-flex min-h-11 items-center gap-1.5 rounded-xl px-3 text-xs font-black ${item.destination_method === "bimbelku_balance" ? "bg-indigo-50 text-indigo-700" : "bg-emerald-50 text-emerald-700"}`}>
                          <CheckCircle2 size={14} />
                          {item.destination_method === "bimbelku_balance" ? "Masuk saldo" : "Refund selesai"}
                        </span>
                      </>
                    )}
                  </div>
                </article>
              ))}
            </div>
          )}
          {!loading && filteredRows.length > 0 && <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 px-4 py-3 text-sm"><span className="text-slate-600">Maksimal 25 data per halaman · total {filteredRows.length}</span><div className="flex items-center gap-2"><button type="button" disabled={page <= 1} onClick={() => setPage((value) => Math.max(1, value - 1))} className="min-h-11 rounded-xl border border-slate-200 px-4 font-bold text-slate-700 disabled:opacity-40">Sebelumnya</button><span className="font-black text-slate-900">{page} / {lastPage}</span><button type="button" disabled={page >= lastPage} onClick={() => setPage((value) => Math.min(lastPage, value + 1))} className="min-h-11 rounded-xl border border-slate-200 px-4 font-bold text-slate-700 disabled:opacity-40">Berikutnya</button></div></div>}
        </section>
      </div>

      <Dialog open={Boolean(selected)} onOpenChange={(open) => { if (!open) closeProcess(); }}>
        <DialogContent layer="detail" hideCloseButton className="max-h-[92dvh] w-full max-w-2xl gap-0 overflow-y-auto rounded-[1.75rem] border-0 bg-white p-5 shadow-2xl sm:p-6">
          {selected && (
            <>
              <div className="grid grid-cols-[2.75rem_minmax(0,1fr)_2.75rem] items-start gap-2">
                <span aria-hidden="true" className="h-11 w-11" />
                <div className="min-w-0 text-center">
                  <DialogTitle asChild><p className="break-words px-0 text-lg font-black text-slate-950">Selesaikan refund {selected.refund_code || selected.order_id || `#${selected.id}`}</p></DialogTitle>
                  <DialogDescription asChild><p className="mt-1 text-sm text-slate-600">{selected.order_id ? `${selected.order_id} · ` : ""}Nominal terkunci: <strong>{rupiah(selected.amount)}</strong></p></DialogDescription>
                </div>
                <button type="button" aria-label="Tutup dialog refund" onClick={closeProcess} className="grid min-h-11 min-w-11 place-items-center rounded-xl hover:bg-slate-100"><X size={18} /></button>
              </div>

              <div className={`mt-5 rounded-2xl border p-4 ${selected.destination_method === "bimbelku_balance" ? "border-indigo-200 bg-indigo-50" : "border-emerald-200 bg-emerald-50"}`}>
                <div className="flex gap-3">
                  {selected.destination_method === "bimbelku_balance" ? <WalletCards className="shrink-0 text-indigo-700" /> : <Landmark className="shrink-0 text-emerald-700" />}
                  <div><p className="font-black text-slate-950">Tujuan refund: {selected.destination_method === "bimbelku_balance" ? "Saldo BimbelKu" : selected.destination_method === "xendit_original" ? "Metode pembayaran asal" : "Rekening/e-wallet"}</p><p className="mt-1 text-xs leading-5 text-slate-700">Tujuan refund mengikuti pilihan murid. Bagian yang dibayar dari Saldo BimbelKu otomatis kembali ke saldo.</p></div>
                </div>
              </div>

              {selected.destination_method === "bank_transfer" && (
                <div className="mt-5 rounded-2xl bg-slate-50 p-4">
                  <p className="text-xs font-black uppercase tracking-wide text-slate-600">Tujuan transfer refund</p>
                  <p className="mt-2 text-lg font-black text-emerald-700">{rupiah(selected.external_funded_amount)}</p>
                  {selected.wallet_funded_amount > 0 && <p className="mt-1 text-xs leading-5 text-indigo-700">{rupiah(selected.wallet_funded_amount)} otomatis kembali ke Saldo BimbelKu. Jangan ikut ditransfer ke rekening.</p>}
                  <p className="mt-3 font-black text-slate-900">{selected.bank_destination.bank_name || "Belum lengkap"}</p>
                  <p className="mt-1 break-all text-sm text-slate-700">{selected.bank_destination.account_name || "-"} · {selected.bank_destination.account_number || "-"}</p>
                  <div className="mt-4">
                    <Label htmlFor="refund-transfer-proof" className="block text-xs font-black text-slate-700">Bukti transfer {rupiah(selected.external_funded_amount)}</Label>
                    <input id="refund-transfer-proof" type="file" accept=".jpg,.jpeg,.png,.webp" onChange={chooseProof} className="mt-2 block w-full rounded-xl text-sm text-slate-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-300 file:mr-3 file:min-h-11 file:rounded-lg file:border-0 file:bg-white file:px-3 file:py-2 file:text-xs file:font-black file:text-indigo-700" />
                  </div>
                </div>
              )}

              <div className="mt-5">
                <Label htmlFor="refund-admin-notes" className="block text-xs font-black text-slate-700">Catatan admin</Label>
                <textarea id="refund-admin-notes" value={notes} onChange={(event) => setNotes(event.target.value)} maxLength={1000} className="mt-2 min-h-24 w-full rounded-xl border border-slate-200 p-3 text-sm outline-none focus:border-indigo-400 focus:ring-2 focus:ring-indigo-100" placeholder="Opsional: nomor referensi transfer atau catatan pemeriksaan" />
              </div>
              <div className="mt-5 flex justify-end gap-2"><Button variant="outline" onClick={closeProcess} className="min-h-11 rounded-xl">Batal</Button><Button onClick={() => void complete()} disabled={processing} className="min-h-11 rounded-xl bg-slate-950">{processing && <Loader2 size={15} className="animate-spin" />}{selected.destination_method === "bimbelku_balance" ? "Masukkan ke saldo" : selected.destination_method === "xendit_original" ? "Proses refund" : `Catat transfer ${rupiah(selected.external_funded_amount)}`}</Button></div>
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

function Metric({ icon: Icon, label, value, detail, tone }: { icon: typeof CreditCard; label: string; value: string; detail: string; tone: "amber" | "emerald" | "indigo" | "slate" | "rose" }) {
  const styles = { amber: "bg-amber-50 text-amber-700", emerald: "bg-emerald-50 text-emerald-700", indigo: "bg-indigo-50 text-indigo-700", slate: "bg-slate-100 text-slate-700", rose: "bg-rose-50 text-rose-700" }[tone];
  return <article className="rounded-[1.5rem] border border-slate-100 bg-white p-5 shadow-sm"><span className={`grid h-11 w-11 place-items-center rounded-2xl ${styles}`}><Icon size={20} /></span><p className="mt-4 text-xs font-black uppercase tracking-wide text-slate-600">{label}</p><p className="mt-1 break-words text-xl font-black text-slate-950">{value}</p><p className="mt-1 text-xs leading-5 text-slate-600">{detail}</p></article>;
}
