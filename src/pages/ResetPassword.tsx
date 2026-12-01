import { notify } from "@/lib/notify";
import { API_BASE_URL } from "@/lib/apiBase";
import { useState, useEffect } from "react";
import { Link, useNavigate, useSearchParams } from "react-router-dom";
import PasswordInput from "@/components/PasswordInput";
import { ArrowLeft, AlertCircle, Loader2, Lock, CheckCircle2 } from "lucide-react";

const resolveLoginRedirect = (value: unknown): "/admin/login" | "/login" =>
  value === "/admin/login" ? "/admin/login" : "/login";

const ResetPassword = () => {
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();

  const [password, setPassword] = useState("");
  const [passwordConfirmation, setPasswordConfirmation] = useState("");
  const [isLoading, setIsLoading] = useState(false);
  const [redirectTo, setRedirectTo] = useState<"/admin/login" | "/login" | null>(null);

  // Ambil token & email dari URL
  const token = searchParams.get("token");
  const email = searchParams.get("email");
  const hasValidParams = Boolean(token && email);

  useEffect(() => {
    if (!redirectTo) return;

    const timer = window.setTimeout(() => {
      navigate(redirectTo, { replace: true });
    }, 2500);

    return () => window.clearTimeout(timer);
  }, [navigate, redirectTo]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!hasValidParams) return;
    if (password !== passwordConfirmation) {
      notify.error("Konfirmasi password tidak cocok!");
      return;
    }

    setIsLoading(true);
    try {
      const { default: axios } = await import("axios");
      const response = await axios.post<{ message?: string; redirect_to?: string }>(
        `${API_BASE_URL}/reset-password`,
        {
          token,
          email,
          password,
          password_confirmation: passwordConfirmation,
        },
      );
      const target = resolveLoginRedirect(response.data?.redirect_to);
      notify.success("Password berhasil diubah! Silakan login.");
      setRedirectTo(target);
    } catch (error: any) {
      notify.error(error.response?.data?.message || "Gagal mereset password.");
    } finally {
      setIsLoading(false);
    }
  };

  if (!hasValidParams) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-slate-50 p-4">
        <div className="bg-white p-8 rounded-2xl shadow-xl border border-slate-100 w-full max-w-md text-center">
          <div className="w-16 h-16 bg-rose-50 text-rose-600 rounded-full flex items-center justify-center mx-auto mb-4">
            <AlertCircle size={32} />
          </div>
          <h1 className="text-2xl font-black text-slate-800">Tautan Tidak Valid</h1>
          <p className="text-slate-500 text-sm mt-2">
            Link reset password tidak valid atau tidak lengkap.
          </p>
          <div className="mt-6 space-y-3">
            <Link
              to="/forgot-password"
              className="w-full py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 transition-all flex justify-center items-center"
            >
              Minta Tautan Baru
            </Link>
            <Link
              to="/login"
              className="w-full py-3 border border-slate-200 text-slate-700 rounded-xl font-bold hover:bg-slate-50 transition-all flex justify-center items-center"
            >
              Kembali ke Login
            </Link>
          </div>
        </div>
      </div>
    );
  }

  if (redirectTo) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-slate-50 p-4">
        <div className="bg-white p-8 rounded-2xl shadow-xl border border-slate-100 w-full max-w-md text-center">
          <div className="w-16 h-16 bg-emerald-50 text-emerald-600 rounded-full flex items-center justify-center mx-auto mb-4">
            <CheckCircle2 size={32} />
          </div>
          <h1 className="text-2xl font-black text-slate-800">Password Berhasil Diubah</h1>
          <p className="text-slate-500 text-sm mt-2">
            Anda akan diarahkan secara otomatis dalam beberapa detik.
          </p>
          <Link
            to={redirectTo}
            replace
            className="mt-6 w-full py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 transition-all flex justify-center items-center"
          >
            {redirectTo === "/admin/login" ? "Kembali ke Login Admin" : "Kembali ke Login"}
          </Link>
        </div>
      </div>
    );
  }

  return (
    <div className="min-h-screen flex items-center justify-center bg-slate-50 p-4">
      <div className="bg-white p-8 rounded-2xl shadow-xl border border-slate-100 w-full max-w-md">
        <Link to="/login" className="flex items-center gap-1 text-slate-400 text-sm hover:text-slate-600 mb-6 font-bold">
          <ArrowLeft size={16} /> Kembali ke Login
        </Link>

        <div className="text-center mb-8">
          <div className="w-16 h-16 bg-indigo-50 text-indigo-600 rounded-full flex items-center justify-center mx-auto mb-4">
            <Lock size={32} />
          </div>
          <h1 className="text-2xl font-black text-slate-800">Buat Password Baru</h1>
          <p className="text-slate-500 text-sm mt-2">
            Silakan masukkan password baru untuk akun {email}
          </p>
        </div>

        <form onSubmit={handleSubmit} className="space-y-5">
          <div>
            <label className="block text-sm font-bold text-slate-700 mb-2">Password Baru</label>
            <PasswordInput
              label="password baru"
              required
              minLength={8}
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              className="h-auto rounded-xl py-3 font-medium"
              placeholder="Minimal 8 karakter"
            />
          </div>
          <div>
            <label className="block text-sm font-bold text-slate-700 mb-2">Konfirmasi Password</label>
            <PasswordInput
              label="konfirmasi password"
              required
              minLength={8}
              value={passwordConfirmation}
              onChange={(e) => setPasswordConfirmation(e.target.value)}
              className="h-auto rounded-xl py-3 font-medium"
              placeholder="Ulangi password baru"
            />
          </div>
          <button
            type="submit"
            disabled={isLoading}
            className="w-full py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 transition-all flex justify-center items-center gap-2"
          >
            {isLoading ? <Loader2 className="animate-spin" /> : <><CheckCircle2 size={18}/> Simpan Password</>}
          </button>
        </form>
      </div>
    </div>
  );
};

export default ResetPassword;