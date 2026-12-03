import { notify } from "@/lib/notify";
import { FormEvent, useId, useState } from "react";
import { Eye, EyeOff, KeyRound, Loader2, ShieldCheck } from "lucide-react";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { formatAccountDate } from "@/lib/date";
import http, { getApiError } from "@/lib/http";

interface ChangePasswordDialogProps {
  hasPassword?: boolean;
  passwordUpdatedAt?: string | null;
  onUpdated?: (timestamp: string | null) => void;
}

const emptyForm = {
  current_password: "",
  password: "",
  password_confirmation: "",
};

export default function ChangePasswordDialog({
  hasPassword = true,
  passwordUpdatedAt,
  onUpdated,
}: ChangePasswordDialogProps) {
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [showCurrent, setShowCurrent] = useState(false);
  const [showNew, setShowNew] = useState(false);
  const [saving, setSaving] = useState(false);
  const [errors, setErrors] = useState<Partial<Record<keyof typeof emptyForm, string>>>({});

  const reset = () => {
    setForm(emptyForm);
    setErrors({});
    setShowCurrent(false);
    setShowNew(false);
  };

  const changeOpen = (nextOpen: boolean) => {
    setOpen(nextOpen);
    if (!nextOpen) reset();
  };

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    if (hasPassword && !form.current_password) {
      const msg = "Masukkan kata sandi saat ini terlebih dahulu.";
      setErrors({ current_password: msg });
      notify.error(msg);
      return;
    }
    if (form.password.length < 8) {
      const msg = "Kata sandi baru minimal 8 karakter.";
      setErrors({ password: msg });
      notify.error(msg);
      return;
    }
    if (hasPassword && form.password === form.current_password) {
      const msg = "Kata sandi baru harus berbeda dari kata sandi saat ini.";
      setErrors({ password: msg });
      notify.error(msg);
      return;
    }
    if (form.password !== form.password_confirmation) {
      const msg = "Konfirmasi kata sandi baru belum sama.";
      setErrors({ password_confirmation: msg });
      notify.error(msg);
      return;
    }
    setErrors({});

    setSaving(true);
    try {
      const response = hasPassword
        ? await http.put("/user/password", form)
        : await http.post("/user/set-initial-password", {
            new_password: form.password,
            new_password_confirmation: form.password_confirmation,
          });
      notify.success(response.data.message);
      onUpdated?.(response.data.password_updated_at || null);
      changeOpen(false);
    } catch (error) {
      notify.error(getApiError(
        error,
        hasPassword ? "Kata sandi gagal diperbarui." : "Kata sandi gagal dibuat.",
      ));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={changeOpen}>
      <DialogTrigger asChild>
        <Button type="button" className="h-11 w-full shrink-0 rounded-xl bg-slate-900 px-5 font-bold hover:bg-indigo-700 sm:w-auto">
          <KeyRound className="mr-2" size={17} />
          {hasPassword ? "Ubah Kata Sandi" : "Buat Kata Sandi"}
        </Button>
      </DialogTrigger>
      <DialogContent className="max-h-[90dvh] w-[calc(100vw-1.5rem)] max-w-md overflow-y-auto rounded-3xl border-0 p-5 sm:p-7">
        <DialogHeader>
          <div className="mb-3 grid h-12 w-12 place-items-center rounded-2xl bg-indigo-50 text-indigo-600">
            <ShieldCheck size={23} />
          </div>
          <DialogTitle className="text-2xl font-black text-slate-900">
            {hasPassword ? "Ubah kata sandi" : "Buat Kata Sandi Akun"}
          </DialogTitle>
          <DialogDescription className="leading-6">
            {hasPassword
              ? "Kata sandi disimpan melalui proses terpisah. Sesi lain akan ditutup setelah perubahan berhasil."
              : "Akun yang masuk lewat Google belum memiliki kata sandi lokal. Buat sekarang agar bisa masuk dengan email dan mengatur PIN pembayaran."}
          </DialogDescription>
        </DialogHeader>

        <form onSubmit={submit} noValidate className="mt-2 space-y-5">
          {hasPassword && (
            <PasswordField
              label="Kata sandi saat ini"
              value={form.current_password}
              visible={showCurrent}
              onVisibleChange={setShowCurrent}
              onChange={(value) => {
                setForm((current) => ({ ...current, current_password: value }));
                if (errors.current_password) setErrors((current) => ({ ...current, current_password: undefined }));
              }}
              error={errors.current_password}
              autoComplete="current-password"
            />
          )}
          <PasswordField
            label="Kata sandi baru"
            value={form.password}
            visible={showNew}
            onVisibleChange={setShowNew}
            onChange={(value) => {
              setForm((current) => ({ ...current, password: value }));
              if (errors.password) setErrors((current) => ({ ...current, password: undefined }));
            }}
            error={errors.password}
            autoComplete="new-password"
          />
          <div>
            <Label htmlFor="change-password-confirmation" className="mb-2 block font-bold text-slate-700">Konfirmasi kata sandi baru</Label>
            <Input
              id="change-password-confirmation"
              required
              minLength={8}
              type={showNew ? "text" : "password"}
              autoComplete="new-password"
              aria-invalid={Boolean(errors.password_confirmation)}
              aria-describedby={errors.password_confirmation ? "change-password-confirmation-error" : undefined}
              value={form.password_confirmation}
              onChange={(event) => {
                setForm((current) => ({
                  ...current,
                  password_confirmation: event.target.value,
                }));
                if (errors.password_confirmation) {
                  setErrors((current) => ({ ...current, password_confirmation: undefined }));
                }
              }}
              className={`h-12 rounded-xl ${errors.password_confirmation ? "border-red-500" : ""}`}
            />
            {errors.password_confirmation && (
              <p id="change-password-confirmation-error" role="alert" className="mt-1.5 text-xs font-semibold text-red-700">
                {errors.password_confirmation}
              </p>
            )}
          </div>
          <DialogFooter className="gap-2 pt-2 flex-col-reverse sm:flex-row [&>button]:w-full sm:[&>button]:w-auto">
            <Button type="button" variant="outline" onClick={() => changeOpen(false)} className="h-11 rounded-xl">
              Batal
            </Button>
            <Button disabled={saving} className="h-11 rounded-xl bg-indigo-600 font-bold hover:bg-indigo-700">
              {saving && <Loader2 className="mr-2 animate-spin" size={17} />}
              {hasPassword ? "Perbarui Kata Sandi" : "Buat Kata Sandi"}
            </Button>
          </DialogFooter>
        </form>

        {hasPassword && passwordUpdatedAt && (
          <p className="text-xs text-slate-400">
            Pembaruan terakhir: {formatAccountDate(passwordUpdatedAt)}
          </p>
        )}
      </DialogContent>
    </Dialog>
  );
}

function PasswordField({
  label,
  value,
  visible,
  onVisibleChange,
  onChange,
  error,
  autoComplete,
}: {
  label: string;
  value: string;
  visible: boolean;
  onVisibleChange: (value: boolean) => void;
  onChange: (value: string) => void;
  error?: string;
  autoComplete: string;
}) {
  const inputId = useId();
  const errorId = `${inputId}-error`;
  return (
    <div>
      <Label htmlFor={inputId} className="mb-2 block font-bold text-slate-700">{label}</Label>
      <div className="relative">
        <Input
          id={inputId}
          required
          type={visible ? "text" : "password"}
          autoComplete={autoComplete}
          aria-invalid={Boolean(error)}
          aria-describedby={error ? errorId : undefined}
          value={value}
          onChange={(event) => onChange(event.target.value)}
          className={`h-12 rounded-xl pr-12 ${error ? "border-red-500" : ""}`}
        />
        <button
          type="button"
          onClick={() => onVisibleChange(!visible)}
          className="absolute inset-y-0 right-0 grid min-h-11 min-w-11 place-items-center rounded-r-xl text-slate-400 hover:text-indigo-600"
          aria-controls={inputId}
          aria-label={visible ? `Sembunyikan ${label.toLowerCase()}` : `Tampilkan ${label.toLowerCase()}`}
        >
          {visible ? <EyeOff size={18} /> : <Eye size={18} />}
        </button>
      </div>
      {error && (
        <p id={errorId} role="alert" className="mt-1.5 text-xs font-semibold text-red-700">
          {error}
        </p>
      )}
    </div>
  );
}
