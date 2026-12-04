import { notify } from "@/lib/notify";
import { API_BASE_URL } from "@/lib/apiBase";
import axios from "axios";
import { FormEvent, lazy, Suspense, useEffect, useMemo, useRef, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import {
  AlertTriangle,
  ArrowLeft,
  ArrowRight,
  Check,
  Clock,
  Eye,
  EyeOff,
  FileBadge,
  FileCheck2,
  Loader2,
  Lock,
  Mail,
  ShieldCheck,
  Truck,
  Upload,
} from "lucide-react";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import AuthExperience from "@/components/AuthExperience";
import PasswordInput from "@/components/PasswordInput";
import TurnstileWidget, { type TurnstileStatus } from "@/components/TurnstileWidget";
import type { SubjectOption } from "@/components/SubjectCombobox";
import { EDUCATION_LEVELS } from "@/lib/educationCatalog";
import { getApiError, getApiValidationErrors, getCached } from "@/lib/http";
import { isTurnstileEnabled } from "@/lib/turnstile";
import { validateUpload } from "@/lib/validation";

const SubjectCombobox = lazy(() => import("@/components/SubjectCombobox"));

/**
 * Instans axios khusus: token lamaran ulang tidak boleh bercampur dengan token
 * sesi biasa yang dipasang interceptor `http`, dan kegagalan 401 di sini tidak
 * boleh memicu logout global.
 */
const reapplicationApi = axios.create({
  baseURL: API_BASE_URL,
  timeout: 30000,
  withCredentials: false,
  headers: { Accept: "application/json" },
});

const TOKEN_STORAGE_KEY = "teacher_reapply_token";

type ReapplicationState = {
  status: string;
  submission_count: number;
  submissions_remaining: number;
  max_submissions: number;
  rejection_count: number;
  rejected_at: string | null;
  retry_at: string | null;
  cooldown_hours: number;
  min_gap_minutes: number;
  reason: string | null;
  can_resubmit: boolean;
  blocked_reason: string | null;
  blocked_message: string | null;
};

type Identity = { name: string; email: string; phone: string | null; application_code: string };

type Draft = {
  expertise: string | null;
  levels: string[];
  public_degree: string | null;
  linkedin: string | null;
  teaching_method: string | null;
  address: string | null;
  bio: string | null;
};

type DocumentNames = Record<string, string | null>;

type ShowPayload = {
  reapplication: ReapplicationState;
  identity: Identity;
  draft: Draft;
  documents: DocumentNames;
};

type FileKey = "identity_document" | "live_selfie" | "qualification_document" | "certification_document" | "cv_file";

const DOCUMENT_RULES: Record<FileKey, { label: string; required: boolean; extensions: string[]; hint: string }> = {
  identity_document: { label: "Kartu identitas (KTP/SIM/paspor)", required: true, extensions: ["jpg", "jpeg", "png", "webp", "pdf"], hint: "Pastikan semua sudut kartu terlihat jelas." },
  live_selfie: { label: "Foto wajah langsung", required: true, extensions: ["jpg", "jpeg", "png", "webp"], hint: "Ambil foto wajah terbaru tanpa filter, pencahayaan cukup." },
  qualification_document: { label: "Ijazah atau dokumen kualifikasi", required: true, extensions: ["jpg", "jpeg", "png", "webp", "pdf"], hint: "Ijazah, transkrip, atau bukti kualifikasi lain." },
  certification_document: { label: "Sertifikat pendukung", required: false, extensions: ["jpg", "jpeg", "png", "webp", "pdf"], hint: "Opsional, misalnya sertifikat pelatihan." },
  cv_file: { label: "CV atau ringkasan pengalaman", required: false, extensions: ["pdf"], hint: "Opsional, format PDF." },
};

const formatDateTime = (value: string | null): string => {
  if (!value) return "";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "";
  return date.toLocaleString("id-ID", { dateStyle: "long", timeStyle: "short", timeZone: "Asia/Jakarta" });
};

const fieldError = (errors: Record<string, string>, key: string) => errors[key];

export default function TeacherReapplication() {
  const [searchParams] = useSearchParams();
  const [step, setStep] = useState<1 | 2 | 3>(1);
  const [email, setEmail] = useState(searchParams.get("email") || "");
  const [password, setPassword] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [submitPassword, setSubmitPassword] = useState("");
  const [confirmation, setConfirmation] = useState(false);
  const [token, setToken] = useState("");
  const [payload, setPayload] = useState<ShowPayload | null>(null);
  const [form, setForm] = useState({ expertise: "", public_degree: "", linkedin: "", teaching_method: "hybrid", address: "", bio: "" });
  const [levels, setLevels] = useState<string[]>([]);
  const [files, setFiles] = useState<Partial<Record<FileKey, File>>>({});
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [summaryError, setSummaryError] = useState("");
  const [loading, setLoading] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [submitted, setSubmitted] = useState<number | null>(null);
  const [turnstileToken, setTurnstileToken] = useState("");
  const [turnstileStatus, setTurnstileStatus] = useState<TurnstileStatus>("idle");
  const [turnstileRetry, setTurnstileRetry] = useState(0);
  const [turnstileResetKey, setTurnstileResetKey] = useState(0);
  const [subjects, setSubjects] = useState<SubjectOption[]>([]);
  const submittingRef = useRef(false);
  const turnstileEnabled = isTurnstileEnabled();
  const turnstileFailed = turnstileStatus === "error" || turnstileStatus === "expired" || turnstileStatus === "stalled";

  const state = payload?.reapplication ?? null;
  const blocked = state !== null && !state.can_resubmit;

  useEffect(() => {
    void getCached<{ subject_options?: SubjectOption[] }>("/learning-catalog", { maxAgeMs: 600_000 })
      .then((response) => {
        const available = (response.data?.subject_options || []).filter((subject) => subject.is_active !== false);
        if (available.length) setSubjects(available);
      })
      .catch(() => undefined);
  }, []);

  // Token hanya bertahan di tab ini dan dibuang ketika tab ditutup.
  useEffect(() => {
    const stored = sessionStorage.getItem(TOKEN_STORAGE_KEY);
    if (!stored) return;
    setToken(stored);
    void loadCurrentState(stored);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const loadCurrentState = async (activeToken: string) => {
    setLoading(true);
    try {
      const response = await reapplicationApi.get<ShowPayload>("/teacher/reapplication", {
        headers: { Authorization: `Bearer ${activeToken}` },
      });
      applyPayload(response.data);
      setStep(2);
    } catch (error) {
      // Sesi lamaran berakhir (kedaluwarsa atau sudah dipakai): kembali ke langkah verifikasi.
      sessionStorage.removeItem(TOKEN_STORAGE_KEY);
      setToken("");
      setStep(1);
      setSummaryError(getApiError(error, "Sesi lamaran ulang tidak berlaku lagi. Masuk kembali dengan kata sandi akun Anda."));
    } finally {
      setLoading(false);
    }
  };

  const applyPayload = (data: ShowPayload) => {
    setPayload(data);
    setForm({
      expertise: data.draft.expertise || "",
      public_degree: data.draft.public_degree || "",
      linkedin: data.draft.linkedin || "",
      teaching_method: data.draft.teaching_method || "hybrid",
      address: data.draft.address || "",
      bio: data.draft.bio || "",
    });
    setLevels(Array.isArray(data.draft.levels) ? data.draft.levels : []);
  };

  const startReapplication = async (event: FormEvent) => {
    event.preventDefault();
    if (loading) return;
    if (!email.trim()) {
      setErrors({ email: "Masukkan email akun tutor Anda." });
      return;
    }
    if (!password) {
      setErrors({ password: "Masukkan kata sandi akun tutor Anda." });
      return;
    }
    if (turnstileEnabled && !turnstileToken.trim()) {
      const message = turnstileFailed
        ? "Verifikasi keamanan Cloudflare gagal dimuat. Muat ulang verifikasi, lalu coba lagi."
        : "Selesaikan verifikasi keamanan Cloudflare terlebih dahulu.";
      setErrors({ turnstile: message });
      setSummaryError(message);
      return;
    }

    setErrors({});
    setSummaryError("");
    setLoading(true);
    try {
      const response = await reapplicationApi.post("/teacher/reapplication/start", {
        email: email.trim(),
        password,
        "cf-turnstile-response": turnstileToken,
        turnstile_token: turnstileToken,
      });
      const issued = String(response.data?.reapplication_token || "");
      sessionStorage.setItem(TOKEN_STORAGE_KEY, issued);
      setToken(issued);
      setPassword("");
      await loadCurrentState(issued);
    } catch (error) {
      if (turnstileEnabled) {
        setTurnstileToken("");
        setTurnstileResetKey((value) => value + 1);
      }
      const message = getApiError(error, "Lamaran ulang tidak dapat dibuka. Periksa email dan kata sandi Anda.");
      setErrors(getApiValidationErrors(error));
      setSummaryError(message);
      notify.error(message);
    } finally {
      setLoading(false);
    }
  };

  const setFile = (key: FileKey, file: File | null) => {
    setFiles((current) => ({ ...current, [key]: file ?? undefined }));
    setErrors((current) => ({ ...current, [key]: "" }));
  };

  const toggleLevel = (level: string) => {
    if (!availableLevels.includes(level)) return;
    setLevels((current) => current.includes(level) ? current.filter((item) => item !== level) : [...current, level]);
    setErrors((current) => ({ ...current, levels: "" }));
  };

  const selectedSubject = useMemo(
    () => subjects.find((subject) => subject.name.toLowerCase() === form.expertise.trim().toLowerCase()),
    [subjects, form.expertise],
  );

  const availableLevels = selectedSubject?.education_levels?.length ? selectedSubject.education_levels : EDUCATION_LEVELS;

  const validateStepTwo = () => {
    const next: Record<string, string> = {};
    if (!form.expertise.trim()) next.expertise = "Pilih satu mata pelajaran utama.";
    if (!form.public_degree.trim()) next.public_degree = "Gelar atau pendidikan terakhir wajib diisi.";
    if (levels.length === 0) next.levels = "Pilih minimal satu jenjang yang dapat diajar.";
    Object.entries(DOCUMENT_RULES).forEach(([key, rule]) => {
      const file = files[key as FileKey];
      if (rule.required && !file) {
        next[key] = `${rule.label} wajib diunggah ulang.`;
        return;
      }
      const message = validateUpload(file, { label: rule.label, maxSizeMb: 5, extensions: rule.extensions });
      if (message) next[key] = message;
    });
    return next;
  };

  const goToReview = (event: FormEvent) => {
    event.preventDefault();
    const next = validateStepTwo();
    if (Object.keys(next).length) {
      setErrors(next);
      setSummaryError("Lengkapi isian yang ditandai sebelum melanjutkan.");
      document.getElementById(`reapply-row-${Object.keys(next)[0]?.replaceAll("_", "-")}`)?.focus();
      return;
    }
    setErrors({});
    setSummaryError("");
    setStep(3);
  };

  const submitReapplication = async (event: FormEvent) => {
    event.preventDefault();
    if (submittingRef.current) return;
    if (!submitPassword) {
      setErrors({ submit_password: "Masukkan kata sandi akun untuk mengirim dokumen." });
      return;
    }
    if (!confirmation) {
      setErrors({ confirmation: "Centang pernyataan sebelum mengirim." });
      return;
    }

    const body = new FormData();
    body.append("password", submitPassword);
    body.append("expertise", form.expertise.trim());
    body.append("public_degree", form.public_degree.trim());
    body.append("teaching_method", form.teaching_method);
    if (form.linkedin.trim()) body.append("linkedin", form.linkedin.trim());
    if (form.address.trim()) body.append("address", form.address.trim());
    if (form.bio.trim()) body.append("bio", form.bio.trim());
    levels.forEach((level, index) => body.append(`levels[${index}]`, level));
    Object.entries(files).forEach(([key, file]) => {
      if (file) body.append(key, file);
    });

    submittingRef.current = true;
    setSubmitting(true);
    setErrors({});
    setSummaryError("");
    try {
      const response = await reapplicationApi.post("/teacher/reapplication", body, {
        headers: { Authorization: `Bearer ${token}` },
      });
      const submission = Number(response.data?.reapplication?.submission_count || 0);
      setSubmitted(submission || null);
      sessionStorage.removeItem(TOKEN_STORAGE_KEY);
      setToken("");
      notify.success(response.data?.message || "Lamaran ulang terkirim.");
    } catch (error) {
      const response = (error as { response?: { data?: { error_code?: string } } })?.response?.data;
      if (response?.error_code === "teacher_reapplication_session_invalid") {
        sessionStorage.removeItem(TOKEN_STORAGE_KEY);
        setToken("");
        setStep(1);
      }
      const message = getApiError(error, "Lamaran ulang gagal dikirim. Periksa kembali data Anda.");
      setErrors(getApiValidationErrors(error));
      setSummaryError(message);
      notify.error(message);
    } finally {
      submittingRef.current = false;
      setSubmitting(false);
    }
  };

  const steps = ["Verifikasi akun", "Data & dokumen", "Kirim"];

  return (
    <AuthExperience mode="login" role="teacher">
      <section className="min-w-0">
        <p className="text-xs font-black uppercase tracking-[.2em] text-teal-700">Lamaran ulang tutor</p>
        <h1 className="mt-2 text-3xl font-black text-slate-900">Ajukan ulang verifikasi</h1>
        <p className="mt-2 text-sm leading-6 text-slate-500">
          Perbaiki dokumen dan data yang menyebabkan penolakan. Kepemilikan akun dibuktikan dengan kata sandi, dan semua dokumen wajib diunggah ulang.
        </p>

        {step === 1 && submitted === null && (
          <form onSubmit={startReapplication} noValidate className="auth-login-form mt-6 space-y-5">
            <div>
              <label htmlFor="reapply-email" className="block text-sm font-bold text-slate-700">
                Email akun tutor
              </label>
              <div className="auth-control mt-2" data-invalid={Boolean(errors.email)}>
                <span className="auth-control-icon" aria-hidden="true"><Mail size={19} /></span>
                <input
                  id="reapply-email"
                  name="email"
                  type="email"
                  autoComplete="email"
                  required
                  aria-invalid={Boolean(errors.email)}
                  aria-describedby={errors.email ? "reapply-email-error" : undefined}
                  value={email}
                  onChange={(event) => { setEmail(event.target.value); setErrors((current) => ({ ...current, email: "" })); }}
                  placeholder="nama@email.com"
                />
              </div>
              {errors.email && <span id="reapply-email-error" className="mt-1 block text-xs font-semibold text-red-700">{errors.email}</span>}
            </div>

            <div>
              <label htmlFor="reapply-password" className="block text-sm font-bold text-slate-700">
                Kata sandi akun
              </label>
              <div className="auth-control mt-2" data-invalid={Boolean(errors.password)}>
                <span className="auth-control-icon" aria-hidden="true"><Lock size={19} /></span>
                <input
                  id="reapply-password"
                  name="password"
                  type={showPassword ? "text" : "password"}
                  autoComplete="current-password"
                  required
                  aria-invalid={Boolean(errors.password)}
                  aria-describedby={errors.password ? "reapply-password-error" : undefined}
                  value={password}
                  onChange={(event) => { setPassword(event.target.value); setErrors((current) => ({ ...current, password: "" })); }}
                  placeholder="Kata sandi akun tutor"
                />
                <button
                  type="button"
                  onClick={() => setShowPassword((value) => !value)}
                  className="auth-control-action"
                  aria-controls="reapply-password"
                  aria-label={showPassword ? "Sembunyikan kata sandi" : "Tampilkan kata sandi"}
                >
                  {showPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                </button>
              </div>
              {errors.password && <span id="reapply-password-error" className="mt-1 block text-xs font-semibold text-red-700">{errors.password}</span>}
            </div>

            <TurnstileWidget
              onTokenChange={setTurnstileToken}
              onStatusChange={setTurnstileStatus}
              resetKey={turnstileResetKey}
              retryTrigger={turnstileRetry}
              action="teacher_reapply"
            />
            {turnstileEnabled && turnstileFailed && (
              <button type="button" onClick={() => setTurnstileRetry((value) => value + 1)} className="min-h-11 w-full rounded-xl border border-teal-200 bg-teal-50 px-4 text-sm font-bold text-teal-800 hover:bg-teal-100">
                Coba muat ulang verifikasi keamanan
              </button>
            )}
            {summaryError && <p role="alert" aria-live="assertive" className="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">{summaryError}</p>}

            <button disabled={loading || (turnstileEnabled && !turnstileToken.trim())} className="flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-[#14213D] px-5 text-sm font-extrabold text-white hover:bg-slate-800 disabled:opacity-50">
              {loading ? <Loader2 className="animate-spin" size={18} /> : <ArrowRight size={18} />}
              {loading ? "Memeriksa…" : "Verifikasi & lanjutkan"}
            </button>
            <p className="text-center text-xs leading-5 text-slate-500">
              Belum pernah mendaftar? <Link to="/jadi-tutor" className="font-bold text-teal-700">Daftar sebagai tutor baru</Link>.
            </p>
          </form>
        )}

        {step > 1 && (
          <ol className="mt-6 grid grid-cols-3 gap-2" aria-label={`Langkah lamaran ulang, langkah ${step} dari 3`}>
            {steps.map((label, index) => {
              const number = (index + 1) as 1 | 2 | 3;
              const complete = number < step;
              return (
                <li key={label} className="min-w-0">
                  <div className={`h-1.5 rounded-full ${number <= step ? "bg-teal-600" : "bg-slate-200"}`} />
                  <div className={`mt-2 flex items-center gap-2 text-[11px] font-black sm:text-xs ${number === step ? "text-teal-700" : complete ? "text-teal-700" : "text-slate-400"}`}>
                    <span className={`grid h-6 w-6 shrink-0 place-items-center rounded-full ${number <= step ? "bg-teal-100 text-teal-700" : "bg-slate-100"}`}>{complete ? <Check size={14} strokeWidth={3} /> : number}</span>
                    <span className="truncate">{label}</span>
                  </div>
                </li>
              );
            })}
          </ol>
        )}

        {submitted !== null && (
          <div className="mt-6 space-y-4 rounded-2xl border border-teal-200 bg-teal-50 p-5 text-sm leading-6 text-teal-950">
            <p className="text-lg font-black">Lamaran ulang ke-{submitted} terkirim.</p>
            <p>Admin akan memeriksa dokumen Anda dari tahap awal: pemeriksaan dokumen, penjadwalan tes, lalu hasil tes WhatsApp. Anda akan menerima notifikasi setelah ada keputusan.</p>
            <p>Status akun Anda kembali menjadi <strong>menunggu verifikasi</strong> sehingga belum dapat masuk ke dasbor tutor.</p>
            <Link to="/login" className="inline-flex min-h-11 items-center font-extrabold text-teal-800">Kembali ke halaman masuk</Link>
          </div>
        )}

        {step > 1 && state && submitted === null && (
          <div className="mt-5 space-y-4">
            <div className={`rounded-2xl border p-4 text-sm leading-6 ${blocked ? "border-amber-200 bg-amber-50 text-amber-950" : "border-red-200 bg-red-50 text-red-900"}`}>
              <div className="flex gap-3">
                <AlertTriangle className="mt-0.5 shrink-0" size={20} aria-hidden="true" />
                <div>
                  <p className="font-black">Alasan penolakan admin</p>
                  <p className="mt-1">{state.reason || "Alasan tidak tersedia. Hubungi admin melalui WhatsApp untuk rincian penolakan."}</p>
                  <p className="mt-2 text-xs font-semibold">
                    Pengiriman ke-{state.submission_count} dari maksimal {state.max_submissions}. Sisa kesempatan: {state.submissions_remaining}.
                  </p>
                </div>
              </div>
            </div>

            {blocked && (
              <div role="status" className="space-y-3 rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm leading-6 text-amber-950">
                <p className="font-black">Belum dapat mengirim lamaran ulang</p>
                <p>{state.blocked_message}</p>
                {state.retry_at && (
                  <p className="inline-flex items-center gap-2 rounded-xl bg-white px-3 py-2 font-bold text-amber-900">
                    <Clock size={16} aria-hidden="true" /> Dapat dicoba lagi: {formatDateTime(state.retry_at)} WIB
                  </p>
                )}
                {state.blocked_reason === "reapplication_exhausted" && (
                  <p>Batas pengiriman sudah tercapai sehingga akun ini tidak dapat mengirim dokumen lagi dari halaman ini. Hubungi admin melalui WhatsApp untuk peninjauan khusus.</p>
                )}
              </div>
            )}

            {summaryError && <p role="alert" aria-live="assertive" className="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">{summaryError}</p>}
          </div>
        )}

        {step === 2 && payload && !blocked && submitted === null && (
          <form onSubmit={goToReview} noValidate className="mt-5 space-y-5">
            <div className="rounded-2xl border border-slate-200 bg-white p-4 text-sm leading-6 text-slate-700">
              <p className="font-black text-slate-900">Data identitas terkunci</p>
              <dl className="mt-2 grid gap-1">
                <div className="flex flex-wrap gap-x-2"><dt className="font-semibold">Nama:</dt><dd>{payload.identity.name}</dd></div>
                <div className="flex flex-wrap gap-x-2"><dt className="font-semibold">Email:</dt><dd>{payload.identity.email}</dd></div>
                <div className="flex flex-wrap gap-x-2"><dt className="font-semibold">WhatsApp:</dt><dd>{payload.identity.phone || "—"}</dd></div>
                <div className="flex flex-wrap gap-x-2"><dt className="font-semibold">Kode pendaftaran:</dt><dd>{payload.identity.application_code}</dd></div>
              </dl>
              <p className="mt-2 text-xs text-slate-500">Perubahan nama, email, atau nomor WhatsApp hanya dapat dilakukan admin. Hubungi admin melalui WhatsApp bila ada yang perlu diperbaiki.</p>
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
              <div id="reapply-row-expertise" tabIndex={-1} className="outline-none">
                <Label htmlFor="reapply-expertise" className="font-bold text-slate-700">Satu mata pelajaran</Label>
                <Suspense fallback={<div className="mt-2 h-12 rounded-xl bg-slate-100" aria-hidden="true" />}>
                  <SubjectCombobox
                    id="reapply-expertise"
                    options={subjects}
                    value={form.expertise}
                    onChange={(value) => {
                      setForm((current) => ({ ...current, expertise: value }));
                      setLevels((current) => current.filter((level) => {
                        const subject = subjects.find((item) => item.name.toLowerCase() === value.trim().toLowerCase());
                        return !subject?.education_levels?.length || subject.education_levels.includes(level);
                      }));
                      setErrors((current) => ({ ...current, expertise: "" }));
                    }}
                    placeholder="Cari mapel utama"
                    className="mt-2 bg-white"
                  />
                </Suspense>
                {fieldError(errors, "expertise") && <p className="mt-1 text-xs font-semibold text-red-700">{errors.expertise}</p>}
              </div>
              <div id="reapply-row-teaching-method" tabIndex={-1} className="outline-none">
                <Label htmlFor="reapply-teaching-method" className="font-bold text-slate-700">Metode mengajar</Label>
                <Select value={form.teaching_method} onValueChange={(value) => setForm((current) => ({ ...current, teaching_method: value }))}>
                  <SelectTrigger id="reapply-teaching-method" className="mt-2 h-12 rounded-xl bg-white"><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="online">Online</SelectItem>
                    <SelectItem value="offline">Offline</SelectItem>
                    <SelectItem value="hybrid">Online & offline</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>

            <div id="reapply-row-public-degree" tabIndex={-1} className="outline-none">
              <Label htmlFor="reapply-public-degree" className="font-bold text-slate-700">Gelar atau pendidikan terakhir</Label>
              <Input
                id="reapply-public-degree"
                className="mt-2 h-12 rounded-xl bg-white"
                maxLength={120}
                value={form.public_degree}
                onChange={(event) => setForm((current) => ({ ...current, public_degree: event.target.value }))}
                placeholder="Contoh: S.Pd. / Mahasiswa S1 Pendidikan Matematika"
              />
              {fieldError(errors, "public_degree") && <p className="mt-1 text-xs font-semibold text-red-700">{errors.public_degree}</p>}
            </div>

            <fieldset id="reapply-row-levels" tabIndex={-1} className="outline-none">
              <legend className="text-sm font-bold text-slate-700">Jenjang yang dapat diajar</legend>
              <div className="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3">
                {availableLevels.map((level) => (
                  <button
                    type="button"
                    key={level}
                    onClick={() => toggleLevel(level)}
                    aria-pressed={levels.includes(level)}
                    className={`min-w-0 break-words rounded-xl border px-3 py-2 text-sm font-bold transition ${levels.includes(level) ? "border-teal-600 bg-teal-600 text-white" : "border-slate-200 bg-white text-slate-600"}`}
                  >
                    {level}
                  </button>
                ))}
              </div>
              {fieldError(errors, "levels") && <p className="mt-1 text-xs font-semibold text-red-700">{errors.levels}</p>}
            </fieldset>

            <div className="grid gap-4">
              <div id="reapply-row-linkedin" tabIndex={-1} className="outline-none">
                <Label htmlFor="reapply-linkedin" className="font-bold text-slate-700">LinkedIn atau portofolio</Label>
                <Input
                  id="reapply-linkedin"
                  type="url"
                  className="mt-2 h-12 rounded-xl bg-white"
                  value={form.linkedin}
                  onChange={(event) => setForm((current) => ({ ...current, linkedin: event.target.value }))}
                  placeholder="https://linkedin.com/in/…"
                />
                {fieldError(errors, "linkedin") && <p className="mt-1 text-xs font-semibold text-red-700">{errors.linkedin}</p>}
              </div>
              <div id="reapply-row-address" tabIndex={-1} className="outline-none">
                <Label htmlFor="reapply-address" className="font-bold text-slate-700">Alamat domisili</Label>
                <Textarea
                  id="reapply-address"
                  className="mt-2 min-h-20 rounded-xl bg-white"
                  value={form.address}
                  onChange={(event) => setForm((current) => ({ ...current, address: event.target.value }))}
                  placeholder="Opsional, membantu penugasan kelas tatap muka"
                />
              </div>
              <div id="reapply-row-bio" tabIndex={-1} className="outline-none">
                <Label htmlFor="reapply-bio" className="font-bold text-slate-700">Ringkasan pengalaman mengajar</Label>
                <Textarea
                  id="reapply-bio"
                  className="mt-2 min-h-20 rounded-xl bg-white"
                  maxLength={2000}
                  value={form.bio}
                  onChange={(event) => setForm((current) => ({ ...current, bio: event.target.value }))}
                  placeholder="Opsional, misalnya pengalaman, pendekatan mengajar, atau prestasi."
                />
              </div>
            </div>

            <div className="rounded-2xl border border-teal-200 bg-teal-50/60 p-4">
              <div className="flex gap-3 text-sm leading-6 text-teal-950">
                <ShieldCheck className="mt-0.5 shrink-0" size={20} aria-hidden="true" />
                <div>
                  <p className="font-black">Semua dokumen wajib diunggah ulang</p>
                  <p>Tidak ada dokumen lama yang dipertahankan, sehingga admin menilai satu set berkas yang utuh. Berkas lama tetap tersimpan sebagai riwayat audit.</p>
                </div>
              </div>
            </div>

            <div className="grid gap-3">
              {(Object.keys(DOCUMENT_RULES) as FileKey[]).map((key) => (
                <div key={key} id={`reapply-row-${key.replaceAll("_", "-")}`} tabIndex={-1} className="outline-none">
                  <FileField
                    label={DOCUMENT_RULES[key].label}
                    required={DOCUMENT_RULES[key].required}
                    accept={DOCUMENT_RULES[key].extensions.map((extension) => `.${extension}`).join(",")}
                    hint={DOCUMENT_RULES[key].hint}
                    currentName={payload.documents[key] || null}
                    file={files[key] || null}
                    onChange={(file) => setFile(key, file)}
                  />
                  {fieldError(errors, key) && <p className="mt-1 text-xs font-semibold text-red-700">{errors[key]}</p>}
                </div>
              ))}
              {errors.file && <p role="alert" className="text-xs font-semibold text-red-700">{errors.file}</p>}
            </div>

            <div className="flex gap-3 border-t border-slate-200 pt-5">
              <Button type="button" variant="outline" onClick={() => setStep(1)} className="h-12 rounded-2xl border-slate-300 font-black">
                <ArrowLeft size={18} className="mr-2" aria-hidden="true" /> Kembali
              </Button>
              <Button type="submit" className="h-12 min-w-0 flex-1 rounded-2xl bg-[#14213D] font-black hover:bg-slate-800">
                Lanjutkan <ArrowRight className="ml-2" size={18} aria-hidden="true" />
              </Button>
            </div>
          </form>
        )}

        {step === 3 && payload && !blocked && submitted === null && (
          <form onSubmit={submitReapplication} noValidate className="mt-5 space-y-5">
            <div className="rounded-2xl border border-slate-200 bg-white p-4 text-sm leading-6 text-slate-700">
              <p className="font-black text-slate-900">Ringkasan pengiriman ke-{state ? state.submission_count + 1 : ""}</p>
              <dl className="mt-2 grid gap-1">
                <div className="flex flex-wrap gap-x-2"><dt className="font-semibold">Mata pelajaran:</dt><dd>{form.expertise}</dd></div>
                <div className="flex flex-wrap gap-x-2"><dt className="font-semibold">Jenjang:</dt><dd>{levels.join(", ")}</dd></div>
                <div className="flex flex-wrap gap-x-2"><dt className="font-semibold">Gelar:</dt><dd>{form.public_degree}</dd></div>
                <div className="flex flex-wrap gap-x-2"><dt className="font-semibold">Metode:</dt><dd>{form.teaching_method === "online" ? "Online" : form.teaching_method === "offline" ? "Tatap muka" : "Online & tatap muka"}</dd></div>
                <div className="flex flex-wrap gap-x-2"><dt className="font-semibold">Dokumen:</dt><dd>{(Object.keys(DOCUMENT_RULES) as FileKey[]).filter((key) => files[key]).map((key) => DOCUMENT_RULES[key].label).join(", ") || "—"}</dd></div>
              </dl>
            </div>

            <div id="reapply-row-submit-password" tabIndex={-1} className="outline-none">
              <Label htmlFor="reapply-submit-password" className="font-bold text-slate-700">Kata sandi akun (konfirmasi)</Label>
              <div className="mt-2">
                <PasswordInput
                  id="reapply-submit-password"
                  name="password"
                  label="kata sandi akun"
                  autoComplete="current-password"
                  aria-invalid={Boolean(errors.submit_password)}
                  aria-describedby={errors.submit_password ? "reapply-submit-password-error" : undefined}
                  className={`h-12 rounded-xl bg-white ${errors.submit_password ? "border-red-500" : ""}`}
                  value={submitPassword}
                  onChange={(event) => { setSubmitPassword(event.target.value); setErrors((current) => ({ ...current, submit_password: "" })); }}
                  placeholder="Ketik ulang kata sandi akun"
                />
              </div>
              {fieldError(errors, "submit_password") && (
                <p id="reapply-submit-password-error" role="alert" className="mt-1 text-xs font-semibold text-red-700">
                  {errors.submit_password}
                </p>
              )}
              <p className="mt-1 text-xs text-slate-500">Kata sandi diminta sekali lagi agar sesi yang terbuka di perangkat lain tidak dapat mengirim dokumen atas nama Anda.</p>
            </div>

            <div>
              <label className="flex items-start gap-3 rounded-2xl border border-slate-200 bg-white p-4 text-sm leading-6 text-slate-700">
                <Checkbox checked={confirmation} onCheckedChange={(value) => { setConfirmation(value === true); setErrors((current) => ({ ...current, confirmation: "" })); }} aria-describedby="reapply-confirmation-help" />
                <span id="reapply-confirmation-help">Saya memahami pengiriman ini memakai kesempatan lamaran berikutnya, mengembalikan tahap verifikasi ke pemeriksaan dokumen, dan tidak menjamin akun disetujui.</span>
              </label>
              {fieldError(errors, "confirmation") && <p className="mt-1 text-xs font-semibold text-red-700">{errors.confirmation}</p>}
            </div>

            {summaryError && <p role="alert" aria-live="assertive" className="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">{summaryError}</p>}

            <div className="flex gap-3 border-t border-slate-200 pt-5">
              <Button type="button" variant="outline" onClick={() => setStep(2)} className="h-12 rounded-2xl border-slate-300 font-black">
                <ArrowLeft size={18} className="mr-2" aria-hidden="true" /> Kembali
              </Button>
              <Button disabled={submitting} type="submit" className="h-12 min-w-0 flex-1 rounded-2xl bg-[#14213D] font-black hover:bg-slate-800 disabled:opacity-50">
                {submitting ? <Loader2 className="mr-2 animate-spin" size={18} aria-hidden="true" /> : <Truck className="mr-2" size={18} aria-hidden="true" />}
                {submitting ? "Mengirim…" : "Kirim lamaran ulang"}
              </Button>
            </div>
          </form>
        )}

        {loading && step > 1 && (
          <p className="mt-4 inline-flex items-center gap-2 text-sm font-semibold text-slate-500" role="status">
            <Loader2 className="animate-spin" size={16} aria-hidden="true" /> Memuat status lamaran…
          </p>
        )}
      </section>
    </AuthExperience>
  );
}

function FileField({
  label,
  required,
  accept,
  hint,
  currentName,
  file,
  onChange,
}: {
  label: string;
  required: boolean;
  accept: string;
  hint: string;
  currentName: string | null;
  file: File | null;
  onChange: (file: File | null) => void;
}) {
  const inputId = `file-${label.toLowerCase().replace(/[^a-z0-9]+/g, "-")}`;

  return (
    <div className="rounded-2xl border border-slate-200 bg-white p-3">
      <Label htmlFor={inputId} className="flex flex-wrap items-center gap-2 text-sm font-bold text-slate-700">
        {required ? <FileCheck2 size={17} aria-hidden="true" /> : <FileBadge size={17} aria-hidden="true" />}
        {label}
        <span className={`rounded-full px-2 py-0.5 text-[10px] font-black uppercase ${required ? "bg-red-100 text-red-700" : "bg-slate-100 text-slate-500"}`}>
          {required ? "Wajib" : "Opsional"}
        </span>
      </Label>
      <p className="mt-1 text-xs leading-5 text-slate-500">{hint} Maksimal 5 MB.</p>
      {currentName && (
        <p className="mt-1 truncate text-xs text-slate-400" title={currentName}>Berkas saat ini: {currentName} — wajib diganti.</p>
      )}
      <div className="relative mt-2 flex flex-wrap items-center gap-2 rounded-xl focus-within:ring-2 focus-within:ring-teal-500 focus-within:ring-offset-2">
        <label htmlFor={inputId} className="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-xl border border-slate-300 bg-white px-3 text-sm font-bold text-slate-700 hover:border-teal-500">
          <Upload size={16} aria-hidden="true" /> Pilih berkas
        </label>
        <span className="min-w-0 flex-1 truncate text-xs text-slate-500">{file ? file.name : "Belum ada berkas dipilih"}</span>
        <input
          id={inputId}
          name={inputId}
          type="file"
          accept={accept}
          className="sr-only"
          onChange={(event) => onChange(event.target.files?.[0] ?? null)}
        />
      </div>
    </div>
  );
}
