import { notify } from "@/lib/notify";
import http, { getApiError } from "@/lib/http";
import { useCallback, useEffect, useMemo, useState } from "react";
import AdminLayout from "../../components/AdminLayout";
import {
  AlertTriangle,
  Check,
  CheckCircle2,
  Clock3,
  Copy,
  DollarSign,
  Loader2,
  PieChart,
  RefreshCw,
  RotateCcw,
  Search,
  TrendingUp,
  Wallet,
  X,
} from "lucide-react";
import { useConfirmDialog } from "@/components/ConfirmDialogProvider";
import { ResponsiveSelect } from "@/components/ResponsiveSelect";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { formatWibDateTime } from "@/lib/date";
import { formatPayoutStatusLabel } from "@/lib/statusLabels";

function Frame({ embedded, children }: { embedded: boolean; children: React.ReactNode }) {
  return embedded ? (
    <>{children}</>
  ) : (
    <AdminLayout
      title="Pencairan tutor"
      subtitle="Pemantauan pencairan otomatis dan kendala yang perlu ditindaklanjuti"
    >
      {children}
    </AdminLayout>
  );
}

const rupiah = (value: number) =>
  new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(value || 0);

const dateTime = (value?: string | null) =>
  formatWibDateTime(value, { dateStyle: "medium", timeStyle: "short", fallback: "-" });

type Payout = {
  id?: number;
  payoutCode?: string;
  queueKey?: string;
  name: string;
  email?: string | null;
  period: string;
  netAmount: number;
  requestedAmount?: number;
  taxAmount?: number;
  status: string;
  statusKey?: string;
  gatewayStatus?: string | null;
  gatewayFailureCode?: string | null;
  gatewayPayoutId?: string | null;
  gatewayReferenceId?: string | null;
  destinationChannel?: string | null;
  maskedAccountNumber?: string | null;
  destinationSummary?: string | null;
  gatewayLastCheckedAt?: string | null;
  createdAt?: string;
  transferDate?: string;
};

type Data = {
  pending: Payout[];
  history: Payout[];
  stats: {
    ready_amount: number;
    requested_amount: number;
    paid_7days: number;
    paid_count_7days: number;
    admin_fee_percent: number;
  };
};

export default function FinanceReport({ embedded = false }: { embedded?: boolean }) {
  const confirm = useConfirmDialog();
  const [data, setData] = useState<Data | null>(null);
  const [loading, setLoading] = useState(true);
  const [checkingId, setCheckingId] = useState<number | null>(null);
  const [forceFailing, setForceFailing] = useState<Payout | null>(null);
  const [forceFailReason, setForceFailReason] = useState("");
  const [submittingForceFail, setSubmittingForceFail] = useState(false);
  const [tab, setTab] = useState<"processing" | "history">("processing");
  const [search, setSearch] = useState("");
  const [debouncedSearch, setDebouncedSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState("all");
  const [page, setPage] = useState(1);
  const [copiedRef, setCopiedRef] = useState<string | null>(null);

  useEffect(() => {
    const timer = window.setTimeout(() => setDebouncedSearch(search.trim()), 350);
    return () => window.clearTimeout(timer);
  }, [search]);

  const copyReference = async (value: string) => {
    try {
      await navigator.clipboard.writeText(value);
      setCopiedRef(value);
      window.setTimeout(() => setCopiedRef((cur) => (cur === value ? null : cur)), 1500);
    } catch {
      notify.error("Gagal menyalin referensi.");
    }
  };

  const load = useCallback(
    async (silent = false) => {
      if (!silent) setLoading(true);
      try {
        const params = new URLSearchParams();
        if (debouncedSearch) params.set("search", debouncedSearch);
        if (statusFilter !== "all") params.set("status", statusFilter);
        const query = params.toString();
        const response = await http.get<Data>(`/admin/finance${query ? `?${query}` : ""}`);
        setData(response.data);
      } catch (error) {
        if (!silent) notify.error(getApiError(error, "Data pencairan tidak dapat dimuat."));
      } finally {
        if (!silent) setLoading(false);
      }
    },
    [debouncedSearch, statusFilter],
  );

  const checkStatus = async (item: Payout) => {
    if (!item.id) return;
    setCheckingId(item.id);
    try {
      const response = await http.post(`/admin/finance/payouts/${item.id}/reconcile`, {});
      notify.success(response.data?.message || "Status pencairan diperbarui.");
      await load(true);
      window.dispatchEvent(new Event("bimbelku:data-changed"));
    } catch (error) {
      notify.error(getApiError(error, "Status pencairan belum dapat diperiksa."));
    } finally {
      setCheckingId(null);
    }
  };

  const closeForceFail = () => {
    setForceFailing(null);
    setForceFailReason("");
  };

  const submitForceFail = async () => {
    if (!forceFailing?.id) return;
    const trimmed = forceFailReason.trim();
    if (trimmed.length < 10) {
      notify.error("Catatan alasan minimal 10 karakter.");
      return;
    }
    const code = forceFailing.payoutCode || `Payout #${forceFailing.id}`;
    const approved = await confirm({
      title: `Tandai gagal ${code}?`,
      description: `Pencairan ${code} untuk ${forceFailing.name} sebesar ${rupiah(forceFailing.netAmount)} akan ditandai gagal dan saldo tutor dilepas agar tutor dapat mengajukan ulang.`,
      confirmText: "Ya, tandai gagal",
      tone: "danger",
    });
    if (!approved) return;

    setSubmittingForceFail(true);
    try {
      const response = await http.post(`/admin/finance/payouts/${forceFailing.id}/force-fail`, {
        reason: trimmed,
      });
      notify.success(response.data?.message || "Pencairan ditandai gagal.");
      closeForceFail();
      await load(true);
      window.dispatchEvent(new Event("bimbelku:data-changed"));
    } catch (error) {
      notify.error(getApiError(error, "Pencairan belum dapat ditandai gagal."));
    } finally {
      setSubmittingForceFail(false);
    }
  };

  useEffect(() => {
    void load();
    const onRefresh = () => {
      if (document.visibilityState === "visible") void load(true);
    };
    const timer = window.setInterval(onRefresh, 30_000);
    window.addEventListener("bimbelku:data-changed", onRefresh);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener("bimbelku:data-changed", onRefresh);
    };
  }, [load]);

  const filteredRows = useMemo(() => {
    const source = tab === "processing" ? data?.pending || [] : data?.history || [];
    const needle = search.trim().toLowerCase();
    return source.filter((item) => {
      const matchesSearch =
        !needle ||
        [
          item.payoutCode,
          item.name,
          item.email,
          item.period,
          item.gatewayPayoutId,
          item.gatewayReferenceId,
          item.destinationSummary,
        ]
          .filter(Boolean)
          .some((value) => String(value).toLowerCase().includes(needle));
      const matchesStatus = statusFilter === "all" || item.statusKey === statusFilter;
      return matchesSearch && matchesStatus;
    });
  }, [data, search, statusFilter, tab]);

  useEffect(() => setPage(1), [search, statusFilter, tab]);
  const lastPage = Math.max(1, Math.ceil(filteredRows.length / 25));
  const rows = filteredRows.slice((page - 1) * 25, page * 25);

  if (loading && !data) {
    return (
      <div className="grid min-h-72 place-items-center rounded-3xl bg-white">
        <Loader2 className="animate-spin text-orange-600" />
      </div>
    );
  }

  return (
    <Frame embedded={embedded}>
      <div className="space-y-6 pb-16">
        <section className="rounded-[1.75rem] border border-emerald-100 bg-emerald-50 p-5 text-emerald-950">
          <div className="flex items-start gap-3">
            <CheckCircle2 className="mt-0.5 shrink-0 text-emerald-600" />
            <div>
              <h2 className="font-black">Pencairan berjalan otomatis</h2>
              <p className="mt-1 text-sm leading-6 text-emerald-900">
                Tutor mengajukan nominal pencairan sendiri. Jika transfer gagal, dana kembali ke saldo tutor secara otomatis. Tindakan admin hanya diperlukan saat ada sengketa atau kendala rekening.
              </p>
            </div>
          </div>
        </section>

        <section className="grid grid-cols-2 gap-3 xl:grid-cols-4">
          <Metric icon={Wallet} label="Saldo tutor tersedia" value={rupiah(data?.stats.ready_amount || 0)} tone="slate" />
          <Metric icon={Clock3} label="Sedang dikirim" value={rupiah(data?.stats.requested_amount || 0)} tone="indigo" />
          <Metric
            icon={TrendingUp}
            label="Berhasil 7 hari"
            value={rupiah(data?.stats.paid_7days || 0)}
            detail={`${data?.stats.paid_count_7days || 0} pencairan selesai`}
            tone="emerald"
          />
          <Metric icon={PieChart} label="Komisi platform" value={`${data?.stats.admin_fee_percent ?? 20}%`} tone="orange" />
        </section>

        <section className="overflow-hidden rounded-[1.75rem] border border-slate-200 bg-white shadow-sm">
          <header className="flex flex-col gap-3 border-b border-slate-100 p-4 sm:p-5 lg:flex-row lg:flex-wrap lg:items-center lg:justify-between">
            <div className="flex w-fit shrink-0 rounded-xl bg-slate-100 p-1">
              <button
                type="button"
                onClick={() => setTab("processing")}
                className={`min-h-11 whitespace-nowrap rounded-lg px-4 text-sm font-black ${tab === "processing" ? "bg-white text-slate-950 shadow-sm" : "text-slate-600"}`}
              >
                Sedang diproses ({data?.pending.length || 0})
              </button>
              <button
                type="button"
                onClick={() => setTab("history")}
                className={`min-h-11 whitespace-nowrap rounded-lg px-4 text-sm font-black ${tab === "history" ? "bg-white text-slate-950 shadow-sm" : "text-slate-600"}`}
              >
                Riwayat
              </button>
            </div>
            <div className="flex min-w-0 flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
              <label className="relative min-w-0 sm:w-72 sm:shrink-0">
                <span className="sr-only">Cari pencairan berdasarkan nama tutor, email, kode WD, atau ID Xendit</span>
                <Search className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-500" size={16} />
                <Input
                  value={search}
                  onChange={(event) => setSearch(event.target.value)}
                  placeholder="Cari nama/email tutor, WD-..., atau ID Xendit"
                  className="min-h-11 h-11 rounded-xl pl-9 pr-11 text-sm"
                />
                {search !== "" && (
                  <button
                    type="button"
                    onClick={() => setSearch("")}
                    aria-label="Hapus pencarian pencairan"
                    className="absolute right-0 top-1/2 grid h-11 w-11 -translate-y-1/2 place-items-center rounded-xl text-slate-500 hover:text-slate-900"
                  >
                    <X size={15} />
                  </button>
                )}
              </label>
              <ResponsiveSelect
                value={statusFilter}
                ariaLabel="Filter status pencairan"
                className="min-h-11 h-11 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-700 sm:w-52 sm:shrink-0"
                options={[
                  { value: "all", label: "Semua status" },
                  { value: "processing", label: "Sedang diproses" },
                  { value: "on_hold", label: "Menunggu dokumen Xendit" },
                  { value: "completed", label: "Berhasil" },
                  { value: "failed", label: "Gagal" },
                  { value: "reversed", label: "Dikembalikan bank" },
                ]}
                onValueChange={setStatusFilter}
              />
              <Button
                type="button"
                variant="outline"
                disabled={loading}
                onClick={() => void load(false)}
                className="min-h-11 h-11 shrink-0 whitespace-nowrap rounded-xl"
              >
                <RefreshCw size={15} className={loading ? "animate-spin" : ""} />
                Muat ulang
              </Button>
            </div>
          </header>

          <div className="divide-y divide-slate-100">
            {rows.length ? (
              rows.map((item, index) => {
                const xenditRef = item.gatewayPayoutId || item.gatewayReferenceId;
                const canForceFail =
                  tab === "processing" &&
                  Boolean(item.id) &&
                  ["processing", "on_hold"].includes(item.statusKey || "");

                return (
                  <article
                    key={item.id || item.queueKey || index}
                    className="grid gap-3 p-4 sm:grid-cols-[1fr_auto_auto] sm:items-center sm:p-5"
                  >
                    <div className="min-w-0">
                      <div className="flex flex-wrap items-center gap-2">
                        <p className="font-black text-slate-900">{item.name}</p>
                        {item.payoutCode && (
                          <span className="inline-flex items-center gap-1 rounded-full bg-slate-100 pl-2.5 pr-1 py-0.5 font-mono text-[11px] font-black text-slate-700">
                            {item.payoutCode}
                            <button
                              type="button"
                              onClick={() => void copyReference(item.payoutCode!)}
                              aria-label={`Salin kode pencairan ${item.payoutCode}`}
                              title="Salin kode pencairan"
                              className="grid min-h-11 min-w-11 -my-2 place-items-center rounded-full text-slate-600 hover:text-slate-950"
                            >
                              {copiedRef === item.payoutCode ? (
                                <Check size={13} className="text-emerald-600" />
                              ) : (
                                <Copy size={13} />
                              )}
                            </button>
                          </span>
                        )}
                      </div>
                      <p className="mt-1 text-xs text-slate-600">
                        {item.period} · {dateTime(item.createdAt)}
                        {item.email ? ` · ${item.email}` : ""}
                      </p>
                      {(item.destinationSummary || item.destinationChannel || item.maskedAccountNumber) && (
                        <p className="mt-1 text-xs font-bold text-slate-700">
                          Tujuan:{" "}
                          {item.destinationSummary ||
                            [item.destinationChannel, item.maskedAccountNumber].filter(Boolean).join(" · ")}
                        </p>
                      )}
                      {xenditRef && (
                        <div className="mt-1 flex items-center gap-1.5 font-mono text-xs text-slate-600">
                          <span className="min-w-0 break-all">Ref Xendit: {xenditRef}</span>
                          <button
                            type="button"
                            onClick={() => void copyReference(xenditRef)}
                            aria-label={`Salin referensi Xendit ${item.payoutCode || item.id}`}
                            title="Salin referensi Xendit"
                            className="grid min-h-11 min-w-11 shrink-0 place-items-center rounded-xl border border-slate-200 text-slate-600 hover:border-orange-300 hover:text-orange-600"
                          >
                            {copiedRef === xenditRef ? (
                              <Check size={14} className="text-emerald-600" />
                            ) : (
                              <Copy size={14} />
                            )}
                          </button>
                        </div>
                      )}
                      {tab === "processing" && item.id && (
                        <p className="mt-1 text-xs text-slate-600">
                          Terakhir diperiksa: {dateTime(item.gatewayLastCheckedAt)}
                        </p>
                      )}
                    </div>

                    <div className="sm:text-right">
                      <p className="text-xs font-bold text-slate-600">Dikirim</p>
                      <p className="mt-1 font-black text-slate-900 tabular-nums">{rupiah(item.netAmount)}</p>
                      {(item.taxAmount || 0) > 0 && (
                        <p className="text-xs font-semibold text-rose-700">Pajak -{rupiah(item.taxAmount || 0)}</p>
                      )}
                    </div>

                    <div className="flex flex-wrap items-center gap-2 sm:justify-end">
                      <Status value={item.status} gateway={item.gatewayStatus} />
                      {tab === "processing" && (
                        <Button
                          type="button"
                          variant="outline"
                          disabled={!item.id || checkingId === item.id}
                          onClick={() => void checkStatus(item)}
                          className="min-h-11 rounded-xl"
                        >
                          <RefreshCw size={15} className={checkingId === item.id ? "animate-spin" : ""} />
                          Periksa status
                        </Button>
                      )}
                      {canForceFail && (
                        <Button
                          type="button"
                          variant="outline"
                          disabled={checkingId === item.id || submittingForceFail}
                          onClick={() => {
                            setForceFailing(item);
                            setForceFailReason("");
                          }}
                          className="min-h-11 rounded-xl border-amber-300 bg-amber-50/70 text-amber-900 hover:bg-amber-100"
                        >
                          <AlertTriangle size={15} />
                          Tandai gagal
                        </Button>
                      )}
                    </div>
                  </article>
                );
              })
            ) : (
              <div className="p-12 text-center">
                <CheckCircle2 className="mx-auto text-emerald-500" size={38} />
                <p className="mt-3 text-sm font-black text-slate-800">Belum ada data pencairan.</p>
                <p className="mt-1 text-xs text-slate-600">Ubah kata kunci pencarian, filter status, atau muat ulang data.</p>
                {(search !== "" || statusFilter !== "all") && (
                  <Button
                    type="button"
                    variant="outline"
                    onClick={() => {
                      setSearch("");
                      setStatusFilter("all");
                    }}
                    className="mt-4 min-h-11 rounded-xl"
                  >
                    <RotateCcw size={15} />
                    Atur ulang filter
                  </Button>
                )}
              </div>
            )}
          </div>

          {filteredRows.length > 0 && (
            <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 px-4 py-3 text-sm">
              <span className="text-slate-600">Maksimal 25 data per halaman · total {filteredRows.length}</span>
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  disabled={page <= 1}
                  onClick={() => setPage((value) => Math.max(1, value - 1))}
                  className="min-h-11 rounded-xl border border-slate-200 px-4 font-bold text-slate-700 disabled:opacity-40"
                >
                  Sebelumnya
                </button>
                <span className="font-black text-slate-900">
                  {page} / {lastPage}
                </span>
                <button
                  type="button"
                  disabled={page >= lastPage}
                  onClick={() => setPage((value) => Math.min(lastPage, value + 1))}
                  className="min-h-11 rounded-xl border border-slate-200 px-4 font-bold text-slate-700 disabled:opacity-40"
                >
                  Berikutnya
                </button>
              </div>
            </div>
          )}
        </section>
      </div>

      <Dialog open={Boolean(forceFailing)} onOpenChange={(open) => { if (!open) closeForceFail(); }}>
        <DialogContent
          hideCloseButton
          className="w-full max-w-lg gap-0 rounded-[1.75rem] border-0 bg-white p-5 shadow-2xl sm:p-6"
        >
          {forceFailing && (
            <>
              <div className="flex items-start justify-between gap-3">
                <div>
                  <DialogTitle asChild>
                    <p className="text-left text-lg font-black text-slate-950">
                      Tandai gagal {forceFailing.payoutCode || `Payout #${forceFailing.id}`}
                    </p>
                  </DialogTitle>
                  <DialogDescription asChild>
                    <p className="mt-1 text-sm text-slate-600">
                      {forceFailing.name} · <strong>{rupiah(forceFailing.netAmount)}</strong>
                    </p>
                  </DialogDescription>
                </div>
                <button
                  type="button"
                  aria-label="Tutup dialog tandai gagal pencairan"
                  onClick={closeForceFail}
                  className="grid min-h-11 min-w-11 place-items-center rounded-xl hover:bg-slate-100"
                >
                  <X size={18} />
                </button>
              </div>

              <div className="mt-4 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-xs leading-5 text-amber-950">
                <p className="font-black">Perhatian sebelum melepas pencairan</p>
                <p className="mt-1">
                  Gunakan aksi ini hanya jika pencairan berstatus ditahan (<em>on hold</em>) atau belum terkirim ke Xendit. Setelah ditandai gagal, saldo tutor akan dilepas agar tutor dapat mengajukan ulang.
                </p>
              </div>

              <div className="mt-4">
                <Label htmlFor="payout-force-fail-reason" className="block text-sm font-black text-slate-800">
                  Alasan penandaan gagal (minimal 10 karakter)
                </Label>
                <textarea
                  id="payout-force-fail-reason"
                  value={forceFailReason}
                  onChange={(event) => setForceFailReason(event.target.value)}
                  maxLength={500}
                  className="mt-2 min-h-28 w-full rounded-xl border border-slate-200 p-3.5 text-sm outline-none focus:border-amber-400 focus:ring-2 focus:ring-amber-100"
                  placeholder="Contoh: pencairan ditahan sebelum pengiriman Xendit dan dikonfirmasi batal..."
                />
              </div>

              <div className="mt-5 flex justify-end gap-2">
                <Button type="button" variant="outline" onClick={closeForceFail} className="min-h-11 rounded-xl">
                  Batal
                </Button>
                <Button
                  type="button"
                  disabled={submittingForceFail || forceFailReason.trim().length < 10}
                  onClick={() => void submitForceFail()}
                  className="min-h-11 rounded-xl bg-rose-600 text-white hover:bg-rose-700"
                >
                  {submittingForceFail ? <Loader2 size={15} className="animate-spin" /> : <AlertTriangle size={15} />}
                  Tandai gagal
                </Button>
              </div>
            </>
          )}
        </DialogContent>
      </Dialog>
    </Frame>
  );
}

function Metric({
  icon: Icon,
  label,
  value,
  detail,
  tone,
}: {
  icon: typeof DollarSign;
  label: string;
  value: string;
  detail?: string;
  tone: string;
}) {
  const styles: Record<string, string> = {
    slate: "bg-slate-950 text-white",
    indigo: "bg-indigo-50 text-indigo-950",
    emerald: "bg-emerald-50 text-emerald-950",
    orange: "bg-orange-50 text-orange-950",
  };
  const labelTone = tone === "slate" ? "text-slate-300" : "text-slate-700";
  return (
    <article className={`rounded-2xl p-4 ${styles[tone]}`}>
      <Icon size={18} className="opacity-80" />
      <p className={`mt-3 text-xs font-black uppercase tracking-wider ${labelTone}`}>{label}</p>
      <p className="mt-1 text-lg font-black tabular-nums sm:text-2xl">{value}</p>
      {detail && <p className={`mt-1 text-xs font-semibold ${labelTone}`}>{detail}</p>}
    </article>
  );
}

const PAYOUT_GATEWAY_LABELS: Record<string, string> = {
  ACCEPTED: "Sedang diproses",
  PENDING: "Sedang diproses",
  SUCCEEDED: "Berhasil",
  FAILED: "Gagal",
  REVERSED: "Dikembalikan bank",
};
const RAW_PAYOUT_ENUMS = new Set([
  "pending",
  "held",
  "eligible",
  "processing",
  "paid",
  "disbursed",
  "cancelled",
  "rejected",
  "none",
]);

function Status({ value, gateway }: { value: string; gateway?: string | null }) {
  const gatewayCode = gateway ? gateway.toUpperCase() : "";
  const fallbackLabel = gatewayCode ? PAYOUT_GATEWAY_LABELS[gatewayCode] || "Sedang diproses" : "-";
  const normalized = value ? value.trim().toLowerCase() : "";
  const label = value
    ? RAW_PAYOUT_ENUMS.has(normalized)
      ? formatPayoutStatusLabel(normalized)
      : value
    : fallbackLabel;
  const ok = label === "Berhasil" || label === "Sudah dicairkan";
  const processing =
    label === "Sedang diproses" || label === "Menunggu pencairan" || label === "Sedang dicairkan";
  const hold = label === "Menunggu dokumen Xendit" || label === "Ditahan";
  const reversed = label === "Dikembalikan bank";
  const tone = ok
    ? "bg-emerald-50 text-emerald-800"
    : processing
      ? "bg-amber-50 text-amber-800"
      : hold
        ? "bg-sky-50 text-sky-800"
        : reversed
          ? "bg-slate-100 text-slate-700"
          : "bg-rose-50 text-rose-800";
  return (
    <span className={`inline-flex min-h-9 w-fit items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-black ${tone}`}>
      {ok ? <CheckCircle2 size={13} /> : processing ? <Clock3 size={13} /> : <AlertTriangle size={13} />}
      <span>{label}</span>
      {gateway && (
        <span className="rounded bg-white/80 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-slate-700">
          {gateway}
        </span>
      )}
    </span>
  );
}
