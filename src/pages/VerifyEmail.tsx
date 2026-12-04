import { FormEvent, useEffect, useState } from 'react';
import { ArrowLeft, CheckCircle2, Loader2, Mail, ShieldCheck } from 'lucide-react';
import { Link, useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { notify } from '@/lib/notify';
import { getApiError } from '@/lib/http';
import { API_BASE_URL } from '@/lib/apiBase';

export default function VerifyEmail() {
  const location = useLocation();
  const navigate = useNavigate();
  const [params] = useSearchParams();
  const state = location.state as { email?: string; resendAfterSeconds?: number; redirect?: string | null; orderCode?: string } | null;
  const requestedRedirect = params.get('redirect') || state?.redirect || null;
  const safeRedirect = requestedRedirect?.startsWith('/') && !requestedRedirect.startsWith('//')
    ? requestedRedirect
    : null;
  const pendingOrderCode = (() => {
    const fromQuery = params.get('order_code')?.trim();
    if (fromQuery) return fromQuery;
    const fromState = typeof state?.orderCode === 'string' ? state.orderCode.trim() : '';
    if (fromState) return fromState;
    const redirectMatch = safeRedirect?.match(/^\/pesanan\/([^/?#]+)/);
    if (redirectMatch?.[1]) {
      try {
        return decodeURIComponent(redirectMatch[1]);
      } catch {
        return redirectMatch[1];
      }
    }
    try {
      return (
        sessionStorage.getItem('pending_guest_order_code')?.trim() ||
        localStorage.getItem('pending_guest_order_code')?.trim() ||
        ''
      );
    } catch {
      return '';
    }
  })();
  const initialEmail = params.get('email') || state?.email || '';
  const buildLoginHref = (targetRedirect: string | null) => {
    const query = new URLSearchParams();
    if (targetRedirect) query.set('redirect', targetRedirect);
    if (initialEmail) query.set('email', initialEmail);
    const qs = query.toString();
    return qs ? `/login?${qs}` : '/login';
  };
  const loginHref = buildLoginHref(safeRedirect || (pendingOrderCode ? `/pesanan/${encodeURIComponent(pendingOrderCode)}` : null));
  const verifyReason = params.get('reason') || null;
  const [email] = useState(initialEmail);
  const [code, setCode] = useState('');
  const [loading, setLoading] = useState(false);
  const [resending, setResending] = useState(false);
  const [cooldown, setCooldown] = useState(Math.max(0, Number(state?.resendAfterSeconds || 0)));

  useEffect(() => {
    if (cooldown <= 0) return;
    const timer = window.setInterval(() => setCooldown((value) => Math.max(0, value - 1)), 1000);
    return () => window.clearInterval(timer);
  }, [cooldown]);

  const verify = async (event: FormEvent) => {
    event.preventDefault();
    if (!/^\d{6}$/.test(code)) {
      notify.error('Masukkan kode OTP 6 angka.');
      return;
    }
    setLoading(true);
    try {
      const axios = (await import('axios')).default;
      const response = await axios.post(`${API_BASE_URL}/email/verification/verify`, {
        email,
        code,
        ...(pendingOrderCode ? { order_code: pendingOrderCode } : {}),
      });
      const claimedCode = typeof response.data?.claimed_guest_order?.code === 'string'
        ? response.data.claimed_guest_order.code
        : null;
      if (claimedCode) {
        try {
          sessionStorage.removeItem('pending_guest_order_code');
          localStorage.removeItem('pending_guest_order_code');
        } catch {
          // Abaikan kegagalan pembersihan storage.
        }
      }
      const nextRedirect = claimedCode
        ? `/pesanan/${encodeURIComponent(claimedCode)}`
        : (safeRedirect || (pendingOrderCode ? `/pesanan/${encodeURIComponent(pendingOrderCode)}` : null));
      notify.success(response.data.message);
      navigate(buildLoginHref(nextRedirect), {
        replace: true,
        state: email ? { email } : undefined,
      });
    } catch (error) {
      notify.error(getApiError(error, 'Kode OTP tidak dapat diverifikasi.'));
    } finally {
      setLoading(false);
    }
  };

  const resend = async () => {
    if (!email || cooldown > 0) return;
    setResending(true);
    try {
      const axios = (await import('axios')).default;
      const response = await axios.post(`${API_BASE_URL}/email/verification/resend`, { email });
      setCooldown(Number(response.data.resend_after_seconds || 60));
      notify.success(response.data.message);
    } catch (error) {
      notify.error(getApiError(error, 'Kode belum dapat dikirim ulang.'));
    } finally {
      setResending(false);
    }
  };

  return (
    <main className={'min-h-screen bg-orange-50/50 px-4 py-8'}>
      <section className={'mx-auto w-full max-w-md rounded-3xl border border-orange-100 bg-white p-6 shadow-xl sm:p-9'}>
        <Link to={loginHref} className={'inline-flex items-center gap-2 text-sm font-bold text-slate-600'}>
          <ArrowLeft size={17} /> Kembali ke login
        </Link>
        <div className={'mt-7 flex h-16 w-16 items-center justify-center rounded-2xl bg-orange-100 text-orange-600'}>
          <Mail size={30} />
        </div>
        <h1 className={'mt-5 text-2xl font-black text-slate-900'}>Verifikasi email</h1>
        <p className={'mt-2 text-sm leading-6 text-slate-600'}>
          Masukkan kode 6 angka yang dikirim ke email. Kode berlaku selama 10 menit.
        </p>
        {verifyReason === 'email_changed' && (
          <p role={'status'} className={'mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs font-semibold leading-5 text-amber-900'}>
            Email akun ini baru diubah oleh admin dan semua sesi lama sudah dihentikan. Verifikasi email baru dengan kode OTP di bawah; login Google tidak melewati langkah ini.
          </p>
        )}
        {pendingOrderCode && (
          <p role={'status'} className={'mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs font-semibold leading-5 text-amber-950'}>
            Setelah verifikasi email berhasil, draf pesanan <code className="rounded bg-white/80 px-1 py-0.5 font-mono font-bold">{pendingOrderCode}</code> akan otomatis terhubung ke akun Anda.
          </p>
        )}
        <form onSubmit={verify} className={'mt-6 space-y-4'}>
          <div className="space-y-2">
            <label htmlFor="verify-email-address" className="block text-xs font-bold text-slate-700">Alamat email (tidak dapat diubah)</label>
            <Input id="verify-email-address" type={'email'} required value={email} readOnly
              className={'h-12 rounded-xl bg-slate-50 cursor-not-allowed'} placeholder={'Alamat email'} autoComplete={'email'} />
          </div>
          <div className="space-y-2">
            <label htmlFor="verify-otp-code" className="block text-xs font-bold text-slate-700">Kode OTP 6 angka</label>
            <Input id="verify-otp-code" required inputMode={'numeric'} autoComplete={'one-time-code'} maxLength={6}
              value={code} onChange={(event) => setCode(event.target.value.replace(/\D/g, '').slice(0, 6))}
              className={'h-14 rounded-xl text-center text-2xl font-black tracking-[.45em]'}
              placeholder={'000000'} />
          </div>
          <Button disabled={loading || code.length !== 6} className={'h-12 w-full rounded-xl bg-orange-600 font-black hover:bg-orange-700'}>
            {loading ? <Loader2 className={'mr-2 animate-spin'} size={18} /> : <CheckCircle2 className={'mr-2'} size={18} />}
            Verifikasi sekarang
          </Button>
        </form>
        <button type={'button'} disabled={resending || cooldown > 0 || !email} onClick={() => void resend()}
          className={'mt-4 inline-flex min-h-11 w-full items-center justify-center rounded-xl text-sm font-bold text-orange-700 disabled:text-slate-400'}>
          {resending ? 'Mengirim...' : cooldown > 0 ? `Kirim ulang dalam ${cooldown} detik` : 'Kirim ulang kode'}
        </button>
        <p className={'mt-6 flex gap-2 rounded-xl bg-slate-50 p-3 text-xs leading-5 text-slate-500'}>
          <ShieldCheck className={'shrink-0 text-emerald-600'} size={17} />
          Jangan berikan kode OTP kepada siapa pun, termasuk pihak yang mengaku sebagai admin.
        </p>
      </section>
    </main>
  );
}
