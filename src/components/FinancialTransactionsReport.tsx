import { useCallback, useEffect, useMemo, useState } from "react";
import { AlertCircle, Check, Copy, FileSpreadsheet, FileText, Loader2, RefreshCw, RotateCcw, Search } from "lucide-react";
import http, { getApiError } from "@/lib/http";
import { formatWibDateTime, toJakartaDateInput } from "@/lib/date";
import { notify } from "@/lib/notify";
import { showFilePreview } from "@/lib/filePreview";

type Entry = {
  id: number;
  account_code: string;
  account_label?: string;
  side: "debit" | "credit";
  amount: string;
  currency: string;
};

type Row = {
  id: number;
  uuid: string;
  event_type: string;
  event_type_label?: string;
  reference_type?: string | null;
  reference_id?: number | null;
  reference_label?: string | null;
  user_name?: string | null;
  user_email?: string | null;
  external_references?: Array<{ label: string; value: string }>;
  payment_channel?: string | null;
  description: string;
  occurred_at: string;
  total_debit: string | number;
  entries: Entry[];
};

type Report = {
  summary: {
    payments_received: number;
    platform_revenue: number;
    refunds_completed: number;
    payouts_completed: number;
    tutor_payable_balance: number;
  };
  filtered_summary?: {
    count: number;
    total_amount: number;
    total_debit?: number;
    total_credit?: number;
    is_balanced?: boolean;
  };
  ledger_balance?: {
    total_debit: number;
    total_credit: number;
    is_balanced: boolean;
  };
  event_types: string[];
  account_codes: string[];
  event_type_labels?: Record<string, string>;
  account_code_labels?: Record<string, string>;
  data: Row[];
  meta: { current_page: number; last_page: number; per_page: number; total: number; from?: number | null; to?: number | null };
};

type Filters = {
  q: string;
  event_type: string;
  account_code: string;
  date_from: string;
  date_to: string;
  min_amount: string;
  max_amount: string;
  sort: string;
  per_page: string;
  page: number;
};

const EVENT_TYPE_LABELS: Record<string, string> = {
  wallet_credited: "Saldo BimbelKu masuk",
  wallet_debited: "Pemakaian Saldo BimbelKu",
  order_paid: "Pembayaran pesanan",
  payment_received: "Pembayaran diterima",
  external_payment_received: "Pembayaran transfer diterima",
  overpayment_wallet_credit: "Kelebihan bayar ke Saldo BimbelKu",
  expired_partial_wallet_credit: "Dana sebagian ke Saldo BimbelKu",
  booking_settled: "Penyelesaian sesi",
  refund_queued: "Refund dijadwalkan",
  refund_paid: "Refund dicairkan",
  refund_wallet_credited: "Refund ke Saldo BimbelKu",
  refund_session_adjusted: "Penyesuaian refund sesi",
  payout_completed: "Pencairan tutor selesai",
  payout_reversed: "Pencairan tutor dikembalikan",
};

const ACCOUNT_CODE_LABELS: Record<string, string> = {
  customer_funds: "Dana transaksi murid",
  customer_wallet_liability: "Liabilitas Saldo BimbelKu",
  customer_payment_deposits: "Titipan pembayaran murid",
  platform_cash: "Kas platform",
  platform_revenue: "Pendapatan platform",
  tutor_payable: "Hak tutor tersisa",
  tutor_receivable: "Piutang tutor",
  refunds_payable: "Kewajiban refund",
  tax_payable: "Utang pajak",
  gateway_clearing: "Dana transit Xendit",
};

const toSentenceLabel = (value: string) => {
  const cleaned = value.replaceAll("_", " ").trim();
  return cleaned ? cleaned.charAt(0).toUpperCase() + cleaned.slice(1) : value;
};

const formatEventType = (code: string, apiMap?: Record<string, string>) =>
  apiMap?.[code] || EVENT_TYPE_LABELS[code] || toSentenceLabel(code);

const formatAccountCode = (code: string, apiMap?: Record<string, string>) =>
  apiMap?.[code] || ACCOUNT_CODE_LABELS[code] || toSentenceLabel(code);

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

const money = (value: number | string) =>
  new Intl.NumberFormat("id-ID", { style: "currency", currency: "IDR", maximumFractionDigits: 0 }).format(Number(value || 0));

const dateTime = (value: string) => formatWibDateTime(value);

const start = new Date();
start.setDate(1);
const initial: Filters = {
  q: "",
  event_type: "",
  account_code: "",
  date_from: toJakartaDateInput(start),
  date_to: toJakartaDateInput(new Date()),
  min_amount: "",
  max_amount: "",
  sort: "newest",
  per_page: "25",
  page: 1,
};

const FILTER_COMPARE_KEYS: Array<Exclude<keyof Filters, "page">> = [
  "q",
  "event_type",
  "account_code",
  "date_from",
  "date_to",
  "min_amount",
  "max_amount",
  "sort",
  "per_page",
];

export default function FinancialTransactionsReport() {
  const [filters, setFilters] = useState<Filters>(initial);
  const [applied, setApplied] = useState<Filters>(initial);
  const [data, setData] = useState<Report | null>(null);
  const [loading, setLoading] = useState(true);
  const [exportingPdf, setExportingPdf] = useState(false);
  const [exportingExcel, setExportingExcel] = useState(false);

  const paramsFor = (value: Filters) => {
    const params = new URLSearchParams();
    Object.entries(value).forEach(([key, item]) => {
      if (item !== "") params.set(key, String(item));
    });
    return params;
  };

  const hasUnappliedChanges = useMemo(
    () => FILTER_COMPARE_KEYS.some((key) => filters[key] !== applied[key]),
    [filters, applied],
  );

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const response = await http.get<Report>("/admin/finance/report?" + paramsFor(applied).toString());
      setData(response.data);
    } catch (error) {
      notify.error(getApiError(error, "Laporan keuangan gagal dimuat."));
    } finally {
      setLoading(false);
    }
  }, [applied]);

  useEffect(() => {
    void load();
  }, [load]);

  const exportPdf = async () => {
    setExportingPdf(true);
    try {
      const params = paramsFor(applied);
      params.delete("page");
      params.delete("per_page");
      const response = await http.get<Blob>("/admin/finance/report.pdf?" + params.toString(), {
        responseType: "blob",
        timeout: 120_000,
      });
      const rawBlob =
        response.data instanceof Blob
          ? response.data
          : new Blob([response.data], { type: "application/pdf" });
      const contentType = String(response.headers?.["content-type"] || "").toLowerCase();
      if (
        (response.status === 200 || response.status === 204) &&
        rawBlob.size === 0 &&
        !contentType.includes("text/html") &&
        !contentType.includes("application/json")
      ) {
        notify.success("PDF laporan keuangan sedang diunduh melalui browser.");
        return;
      }
      if (rawBlob.size === 0 || !(await rawBlob.slice(0, 32).text()).trimStart().startsWith("%PDF-")) {
        throw new Error("Berkas PDF tidak valid. Muat ulang halaman lalu coba lagi.");
      }
      const pdf =
        rawBlob.type === "application/pdf"
          ? rawBlob
          : new Blob([rawBlob], { type: "application/pdf" });
      const url = URL.createObjectURL(pdf);
      showFilePreview({
        url,
        blob: pdf,
        filename: parseDownloadFilename(response.headers?.["content-disposition"], "laporan-keuangan-bimbelku.pdf"),
        contentType: "application/pdf",
        release: () => URL.revokeObjectURL(url),
      });
    } catch (error) {
      notify.error(
        error instanceof Error && error.message.startsWith("Berkas PDF")
          ? error.message
          : getApiError(error, "PDF laporan gagal dibuat."),
      );
    } finally {
      setExportingPdf(false);
    }
  };

  const exportExcel = async () => {
    setExportingExcel(true);
    try {
      const params = paramsFor(applied);
      params.delete("page");
      params.delete("per_page");
      const response = await http.get<Blob>("/admin/finance/report/excel?" + params.toString(), {
        responseType: "blob",
        timeout: 120_000,
      });
      const xlsxMime = "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet";
      const rawBlob =
        response.data instanceof Blob
          ? response.data
          : new Blob([response.data], { type: xlsxMime });
      const contentType = String(response.headers?.["content-type"] || "").toLowerCase();
      if (
        (response.status === 200 || response.status === 204) &&
        rawBlob.size === 0 &&
        !contentType.includes("text/html") &&
        !contentType.includes("application/json")
      ) {
        notify.success("Berkas Excel laporan keuangan sedang diunduh melalui browser.");
        return;
      }
      const headerBytes = new Uint8Array(await rawBlob.slice(0, 4).arrayBuffer());
      const isZipArchive = headerBytes.length >= 2 && headerBytes[0] === 0x50 && headerBytes[1] === 0x4b;
      if (rawBlob.size === 0 || !isZipArchive) {
        throw new Error("Berkas Excel (.xlsx) tidak valid. Muat ulang halaman lalu coba lagi.");
      }

      const xlsxBlob = rawBlob.type === xlsxMime ? rawBlob : new Blob([rawBlob], { type: xlsxMime });
      const filename = parseDownloadFilename(response.headers?.["content-disposition"], "laporan-keuangan-bimbelku.xlsx");
      const url = URL.createObjectURL(xlsxBlob);
      const link = document.createElement("a");
      link.href = url;
      link.download = filename;
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.setTimeout(() => URL.revokeObjectURL(url), 1000);
      notify.success("Berkas Excel laporan keuangan berhasil diunduh.");
    } catch (error) {
      notify.error(
        error instanceof Error && error.message.startsWith("Berkas Excel")
          ? error.message
          : getApiError(error, "Berkas Excel laporan gagal dibuat."),
      );
    } finally {
      setExportingExcel(false);
    }
  };

  const resetFilters = () => {
    setFilters(initial);
    setApplied(initial);
  };

  const set = (key: keyof Filters, value: string | number) => setFilters((current) => ({ ...current, [key]: value }));
  const summary = data?.summary;
  const filteredCount = data?.filtered_summary?.count ?? data?.meta.total ?? 0;
  const filteredTotalAmount = data?.filtered_summary?.total_amount ?? 0;
  const eventLabels = data?.event_type_labels;
  const accountLabels = data?.account_code_labels;

  return (
    <div className="space-y-5">
      <div className="space-y-2">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <p className="text-xs font-black uppercase tracking-wider text-slate-500">Ringkasan periode (semua akun)</p>
          <p className="text-xs text-slate-400">Mengikuti rentang tanggal yang dipilih · hak tutor tersisa dihitung sejak awal</p>
        </div>
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
          {[
            ["Pembayaran diterima", summary?.payments_received, "bg-emerald-50 text-emerald-800"],
            ["Pendapatan platform", summary?.platform_revenue, "bg-indigo-50 text-indigo-800"],
            ["Refund selesai", summary?.refunds_completed, "bg-rose-50 text-rose-800"],
            ["Pencairan tutor", summary?.payouts_completed, "bg-orange-50 text-orange-800"],
            ["Hak tutor tersisa", summary?.tutor_payable_balance, "bg-slate-100 text-slate-800"],
          ].map(([label, value, tone]) => (
            <div key={String(label)} className={"rounded-2xl p-4 " + tone}>
              <p className="text-xs font-black uppercase tracking-wide opacity-70">{label}</p>
              <p className="mt-2 text-xl font-black tabular-nums">{money(Number(value || 0))}</p>
            </div>
          ))}
        </div>
      </div>

      <form
        onSubmit={(event) => {
          event.preventDefault();
          setApplied({ ...filters, page: 1 });
        }}
        className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4"
      >
        <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-4">
          <div className="xl:col-span-2">
            <label htmlFor="finance-filter-search" className="text-xs font-black text-slate-600">Cari transaksi, Invoice, atau UUID</label>
            <div className="relative mt-1">
              <Search className="absolute left-3 top-3.5 text-slate-400" size={17} />
              <input
                id="finance-filter-search"
                value={filters.q}
                onChange={(event) => set("q", event.target.value)}
                className="form-field h-11 pl-10 pr-3 text-sm"
                placeholder="Cari transaksi, Invoice, UUID, atau ID Xendit…"
              />
            </div>
          </div>
          <Filter label="Jenis transaksi" htmlFor="finance-filter-event-type">
            <select
              id="finance-filter-event-type"
              value={filters.event_type}
              onChange={(event) => set("event_type", event.target.value)}
              className="form-field h-11 bg-white px-3 text-sm text-slate-800"
            >
              <option value="">Semua jenis</option>
              {data?.event_types.map((item) => (
                <option key={item} value={item}>
                  {formatEventType(item, eventLabels)}
                </option>
              ))}
            </select>
          </Filter>
          <Filter label="Akun buku besar" htmlFor="finance-filter-account-code">
            <select
              id="finance-filter-account-code"
              value={filters.account_code}
              onChange={(event) => set("account_code", event.target.value)}
              className="form-field h-11 bg-white px-3 text-sm text-slate-800"
            >
              <option value="">Semua akun</option>
              {data?.account_codes.map((item) => (
                <option key={item} value={item}>
                  {formatAccountCode(item, accountLabels)}
                </option>
              ))}
            </select>
          </Filter>
          <Filter label="Dari tanggal" htmlFor="finance-filter-date-from">
            <input
              id="finance-filter-date-from"
              type="date"
              value={filters.date_from}
              onChange={(event) => set("date_from", event.target.value)}
              className="form-field h-11 bg-white px-3 text-sm text-slate-800"
            />
          </Filter>
          <Filter label="Sampai tanggal" htmlFor="finance-filter-date-to">
            <input
              id="finance-filter-date-to"
              type="date"
              value={filters.date_to}
              onChange={(event) => set("date_to", event.target.value)}
              className="form-field h-11 bg-white px-3 text-sm text-slate-800"
            />
          </Filter>
          <Filter label="Nilai minimum" htmlFor="finance-filter-min-amount">
            <input
              id="finance-filter-min-amount"
              type="number"
              min="0"
              value={filters.min_amount}
              onChange={(event) => set("min_amount", event.target.value)}
              className="form-field h-11 bg-white px-3 text-sm text-slate-800"
              placeholder="Rp 0"
            />
          </Filter>
          <Filter label="Nilai maksimum" htmlFor="finance-filter-max-amount">
            <input
              id="finance-filter-max-amount"
              type="number"
              min="0"
              value={filters.max_amount}
              onChange={(event) => set("max_amount", event.target.value)}
              className="form-field h-11 bg-white px-3 text-sm text-slate-800"
              placeholder="Tanpa batas"
            />
          </Filter>
          <Filter label="Urutan" htmlFor="finance-filter-sort">
            <select
              id="finance-filter-sort"
              value={filters.sort}
              onChange={(event) => set("sort", event.target.value)}
              className="form-field h-11 bg-white px-3 text-sm text-slate-800"
            >
              <option value="newest">Terbaru</option>
              <option value="oldest">Terlama</option>
              <option value="amount_desc">Nilai terbesar</option>
              <option value="amount_asc">Nilai terkecil</option>
            </select>
          </Filter>
          <Filter label="Jumlah baris" htmlFor="finance-filter-per-page">
            <select
              id="finance-filter-per-page"
              value={filters.per_page}
              onChange={(event) => set("per_page", event.target.value)}
              className="form-field h-11 bg-white px-3 text-sm text-slate-800"
            >
              <option value="25">25 baris</option>
              <option value="50">50 baris</option>
              <option value="100">100 baris</option>
            </select>
          </Filter>
          <div className="flex flex-wrap items-end gap-2 md:col-span-2">
            <button
              type="submit"
              className="inline-flex h-11 flex-1 items-center justify-center gap-2 rounded-xl bg-slate-950 px-4 text-sm font-black text-white transition hover:bg-slate-800"
            >
              <RefreshCw size={16} />
              Terapkan
            </button>
            <button
              type="button"
              onClick={resetFilters}
              className="inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-slate-200 bg-slate-50 px-3.5 text-sm font-bold text-slate-700 transition hover:bg-slate-100"
            >
              <RotateCcw size={15} />
              Atur ulang
            </button>
            <button
              type="button"
              onClick={() => void exportPdf()}
              disabled={exportingPdf || exportingExcel}
              className="inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-slate-300 bg-white px-4 text-sm font-black text-slate-700 transition hover:bg-slate-50 disabled:opacity-50"
            >
              {exportingPdf ? <Loader2 className="animate-spin" size={16} /> : <FileText size={16} />}
              Lihat PDF
            </button>
            <button
              type="button"
              onClick={() => void exportExcel()}
              disabled={exportingExcel || exportingPdf}
              className="inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-emerald-300 bg-emerald-50 px-4 text-sm font-black text-emerald-800 transition hover:bg-emerald-100 disabled:opacity-50"
            >
              {exportingExcel ? <Loader2 className="animate-spin" size={16} /> : <FileSpreadsheet size={16} />}
              Ekspor Excel
            </button>
          </div>
        </div>

        {hasUnappliedChanges && (
          <div
            role="status"
            className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs font-semibold text-amber-900"
          >
            <span className="inline-flex items-center gap-2">
              <AlertCircle size={15} className="shrink-0 text-amber-600" />
              Perubahan filter belum diterapkan. Klik <strong>Terapkan</strong> agar tabel, ringkasan, PDF, dan Excel memakai filter terbaru.
            </span>
          </div>
        )}
      </form>

      <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-blue-200 bg-blue-50/70 px-4 py-3 text-sm">
        <div>
          <span className="text-xs font-black uppercase tracking-wide text-blue-900">Ringkasan hasil filter</span>
          <p className="mt-0.5 text-[11px] text-blue-800/80">Total nominal terfilter adalah akumulasi seluruh baris jurnal <em>double-entry</em> yang cocok (bukan omzet bersih).</p>
        </div>
        <div className="flex flex-wrap items-center gap-4 text-xs sm:text-sm">
          <span className="text-slate-700">
            Jumlah jurnal: <strong className="font-black text-slate-950 tabular-nums">{new Intl.NumberFormat("id-ID").format(filteredCount)} jurnal</strong>
          </span>
          <span className="text-slate-700">
            Total nominal terfilter: <strong className="font-black text-slate-950 tabular-nums">{money(filteredTotalAmount)}</strong>
          </span>
          <span className="text-slate-700">
            Debit / Kredit: <strong className="font-black text-slate-950 tabular-nums">{money(data?.filtered_summary?.total_debit ?? filteredTotalAmount)} / {money(data?.filtered_summary?.total_credit ?? filteredTotalAmount)}</strong>
          </span>
          <span className={`inline-flex rounded-full px-2.5 py-0.5 text-[11px] font-black ${(data?.filtered_summary?.is_balanced ?? true) && (data?.ledger_balance?.is_balanced ?? true) ? "bg-emerald-100 text-emerald-800" : "bg-rose-100 text-rose-800"}`}>
            {(data?.filtered_summary?.is_balanced ?? true) && (data?.ledger_balance?.is_balanced ?? true) ? "Seimbang · Debit = Kredit" : "Perlu audit saldo"}
          </span>
        </div>
      </div>

      <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white">
        <div className="overflow-x-auto">
          <table className="w-full min-w-[1240px] text-left text-sm">
            <thead className="bg-slate-950 text-xs uppercase tracking-wide text-white">
              <tr>
                <th className="px-4 py-3">Waktu</th>
                <th className="px-4 py-3">Jenis &amp; referensi</th>
                <th className="px-4 py-3">Pengguna</th>
                <th className="px-4 py-3">Referensi Xendit</th>
                <th className="px-4 py-3">Keterangan &amp; UUID</th>
                <th className="px-4 py-3">Entri buku besar</th>
                <th className="px-4 py-3 text-right">Nominal</th>
              </tr>
            </thead>
            <tbody>
              {loading ? (
                <tr>
                  <td colSpan={7} className="p-12 text-center">
                    <Loader2 className="mx-auto animate-spin text-orange-600" />
                  </td>
                </tr>
              ) : data?.data.length ? (
                data.data.map((row) => (
                  <tr key={row.id} className="border-b border-slate-100 align-top">
                    <td className="whitespace-nowrap px-4 py-4 text-xs font-semibold text-slate-600">{dateTime(row.occurred_at)}</td>
                    <td className="px-4 py-4">
                      <p className="font-black text-slate-900">{row.event_type_label || formatEventType(row.event_type, eventLabels)}</p>
                      <p className="mt-1 text-xs text-slate-500">{row.reference_label || `#${row.reference_id || "-"}`}</p>
                      {row.payment_channel && (
                        <span className="mt-2 inline-flex rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-black text-slate-600">
                          {row.payment_channel}
                        </span>
                      )}
                    </td>
                    <td className="px-4 py-4">
                      {row.user_name ? (
                        <>
                          <p className="font-bold text-slate-900">{row.user_name}</p>
                          <p className="mt-1 break-all text-xs text-slate-500">{row.user_email || "Email tidak tersedia"}</p>
                        </>
                      ) : (
                        <span className="text-xs italic text-slate-400">Sistem</span>
                      )}
                    </td>
                    <td className="max-w-[260px] px-4 py-4">
                      {row.external_references?.length ? (
                        row.external_references.map((reference) => (
                          <ExternalReference key={`${reference.label}-${reference.value}`} label={reference.label} value={reference.value} />
                        ))
                      ) : (
                        <span className="text-xs italic text-slate-400">Tidak ada referensi</span>
                      )}
                    </td>
                    <td className="max-w-sm px-4 py-4">
                      <p className="font-semibold text-slate-700">{row.description}</p>
                      <UuidWithCopy value={row.uuid} />
                    </td>
                    <td className="px-4 py-4">
                      {row.entries.map((entry) => (
                        <p key={entry.id} className="mb-1 text-xs">
                          <span className="font-black text-slate-700">{entry.account_label || formatAccountCode(entry.account_code, accountLabels)}</span> ·{" "}
                          {entry.side === "debit" ? "Debit" : "Kredit"} · <span className="tabular-nums">{money(entry.amount)}</span>
                        </p>
                      ))}
                    </td>
                    <td className="whitespace-nowrap px-4 py-4 text-right font-black text-slate-900 tabular-nums">{money(row.total_debit)}</td>
                  </tr>
                ))
              ) : (
                <tr>
                  <td colSpan={7} className="p-12 text-center text-slate-500">
                    Tidak ada transaksi untuk filter ini.
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 p-4 text-sm">
          <p className="text-slate-500">
            Menampilkan {data?.meta.from || 0} - {data?.meta.to || 0} dari {data?.meta.total || 0} jurnal
          </p>
          <div className="flex items-center gap-2">
            <button
              disabled={!data || data.meta.current_page <= 1}
              onClick={() => setApplied((current) => ({ ...current, page: current.page - 1 }))}
              className="rounded-lg border px-3 py-2 font-bold disabled:opacity-40"
            >
              Sebelumnya
            </button>
            <span className="font-black">
              Halaman {data?.meta.current_page || 1} / {data?.meta.last_page || 1}
            </span>
            <button
              disabled={!data || data.meta.current_page >= data.meta.last_page}
              onClick={() => setApplied((current) => ({ ...current, page: current.page + 1 }))}
              className="rounded-lg border px-3 py-2 font-bold disabled:opacity-40"
            >
              Berikutnya
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}

function ExternalReference({ label, value }: { label: string; value: string }) {
  const [copied, setCopied] = useState(false);

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(value);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 1500);
    } catch {
      notify.error("Gagal menyalin. Silakan salin secara manual.");
    }
  };

  return (
    <p className="mb-1 flex items-start gap-1 font-mono text-xs leading-5 text-slate-700">
      <span className="font-sans font-bold text-slate-500">{label}: </span>
      <span className="min-w-0 break-all">{value}</span>
      <button
        type="button"
        onClick={copy}
        aria-label={`Salin ${label}`}
        title={`Salin ${label}`}
        className="shrink-0 rounded-md border border-slate-200 bg-white p-0.5 text-slate-400 transition hover:border-orange-300 hover:text-orange-600"
      >
        {copied ? <Check size={12} className="text-emerald-600" /> : <Copy size={12} />}
      </button>
    </p>
  );
}

function UuidWithCopy({ value }: { value: string }) {
  const [copied, setCopied] = useState(false);

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(value);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 1500);
    } catch {
      notify.error("Gagal menyalin UUID.");
    }
  };

  return (
    <div className="mt-1 flex items-center gap-1.5">
      <p className="min-w-0 truncate font-mono text-[10px] text-slate-400">{value}</p>
      <button
        type="button"
        onClick={() => void copy()}
        aria-label="Salin UUID jurnal"
        title="Salin UUID jurnal"
        className="shrink-0 rounded-md border border-slate-200 bg-white p-0.5 text-slate-400 transition hover:border-orange-300 hover:text-orange-600"
      >
        {copied ? <Check size={11} className="text-emerald-600" /> : <Copy size={11} />}
      </button>
    </div>
  );
}

function Filter({ label, htmlFor, children }: { label: string; htmlFor: string; children: React.ReactNode }) {
  return (
    <div>
      <label htmlFor={htmlFor} className="text-xs font-black text-slate-600">{label}</label>
      <div className="mt-1">{children}</div>
    </div>
  );
}
