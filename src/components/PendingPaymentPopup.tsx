import { notify } from "@/lib/notify";
import { useState, useEffect } from "react";
import { useNavigate, useLocation } from "react-router-dom";
import { X, Clock, CreditCard, Loader2, AlertTriangle, ChevronRight, Sparkles } from "lucide-react";
import { Button } from "@/components/ui/button";
import {
  AlertDialog,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog";
import { formatWibDateTime } from "@/lib/date";
import { setPendingPaymentWidgetVisible } from "@/lib/floatingLayer";
import http, { getCached } from "@/lib/http";
import { clearBrowserSession, hasActiveBrowserSession, SESSION_UPDATED_EVENT } from "@/lib/session";

export default function PendingPaymentPopup() {
  const navigate = useNavigate();
  const location = useLocation(); 
  
  const [order, setOrder] = useState<any>(null);
  const [timeLeft, setTimeLeft] = useState(0);
  const [isVisible, setIsVisible] = useState(false);
  const [paymentWindowSeconds, setPaymentWindowSeconds] = useState(60 * 60);
  
  // State untuk Loading & Modal Konfirmasi
  const [isCancelling, setIsCancelling] = useState(false);
  const [showConfirmCancel, setShowConfirmCancel] = useState(false);
  const orderKind = order?.order_kind as "cheap_class" | "package" | "booking" | undefined;
  const isCheapClassOrder = orderKind === "cheap_class";
  const returnPath = orderKind === "cheap_class"
    ? "/student/kelas-murah"
    : orderKind === "package"
      ? "/student/packages"
      : "/student/history";

  // 1. Cek Tagihan Aktif ke Backend (Dengan pengaman token)
  const checkActiveOrder = async () => {
    if (!hasActiveBrowserSession()) {
      setOrder(null);
      setIsVisible(false);
      return;
    }

    try {
        let storedUser: { role?: string } | null = null;
        try {
          storedUser = JSON.parse(localStorage.getItem("user") || "null");
        } catch {
          clearBrowserSession();
          setIsVisible(false);
          return;
        }

        if (storedUser?.role !== "student") {
            setIsVisible(false);
            return;
        }

        const response = await getCached<any>("/active-order", {
          maxAgeMs: 10_000,
          force: true,
        });
        if (!hasActiveBrowserSession()) return;
        if (response.data && response.data.order_id) {
            setOrder(response.data);
            setIsVisible(true);
        } else {
            setIsVisible(false);
        }
    } catch (error: any) {
        if (error.response?.status === 401) setIsVisible(false);
    }
};

  useEffect(() => {
    void checkActiveOrder();
    const handleDataChanged = () => void checkActiveOrder();
    const handleSessionUpdated = () => {
      if (hasActiveBrowserSession()) void checkActiveOrder();
      else {
        setOrder(null);
        setIsVisible(false);
      }
    };
    window.addEventListener(SESSION_UPDATED_EVENT, handleSessionUpdated);
    window.addEventListener("bimbelku:data-changed", handleDataChanged);
    // Cek berkala saat halaman aktif agar beban server tetap ringan
    const intervalCheck = setInterval(() => {
      if (document.visibilityState === "visible") void checkActiveOrder();
    }, 60000);
    return () => {
      clearInterval(intervalCheck);
      window.removeEventListener(SESSION_UPDATED_EVENT, handleSessionUpdated);
      window.removeEventListener("bimbelku:data-changed", handleDataChanged);
    };
  }, []);

  // 2. Penghitung mundur sesuai batas pembayaran dari server
  useEffect(() => {
    if (!order || !order.created_at) return;

    const orderTime = new Date(order.created_at).getTime();
    const deadline = order.payment_due_at
      ? new Date(order.payment_due_at).getTime()
      : orderTime + (60 * 60 * 1000);

    if (isNaN(orderTime) || isNaN(deadline)) {
        setIsVisible(false);
        return;
    }

    setPaymentWindowSeconds(Math.max(1, Math.floor((deadline - orderTime) / 1000)));

    const updateCountdown = () => {
      const now = new Date().getTime();
      const diff = Math.floor((deadline - now) / 1000);
      
      if (diff <= 0) {
        setIsVisible(false);
        setTimeLeft(0);
      } else {
        setTimeLeft(diff);
      }
    };

    updateCountdown();
    const timer = setInterval(updateCountdown, 1000);

    return () => clearInterval(timer);
  }, [order]);

  const formatTime = (s: number) => {
    if (isNaN(s)) return "00:00:00";
    const h = Math.floor(s / 3600).toString().padStart(2, '0');
    const m = Math.floor((s % 3600) / 60).toString().padStart(2, '0');
    const sec = (s % 60).toString().padStart(2, '0');
    return `${h}:${m}:${sec}`;
  };

  const handlePayNow = () => {
    if (!order) return;
    // Data yang dikirim disesuaikan dengan kebutuhan PaymentPage
    navigate("/payment", {
      state: {
        orderId: order.order_id,      // ID Database
        invoiceId: order.order_number, // String INV-xxx
        tutorName: order.tutor_name,
        subject: order.subject,
        type: order.type,
        price: Number(order.amount),
        createdAt: order.created_at,
        paymentDueAt: order.payment_due_at,
        durationHours: Number(order.duration_hours || 1),
        totalLearningHours: Number(order.total_learning_hours || 0),
        orderKind: order.order_kind,
        enrollmentStatus: order.enrollment_status,
        cheapClassStatus: order.cheap_class_status,
        cheapClassCancellationReason: order.cheap_class_cancellation_reason,
        canCancel: Boolean(order.can_cancel),
        canResubmit: Boolean(order.can_resubmit),
        willRefundIfAccepted: Boolean(order.will_refund_if_accepted),
        refundReasonIfAccepted: order.refund_reason_if_accepted ?? null,
        date: "Segera"
      }
    });
  };

  const processCancel = async () => {
    if (!order) return;
    
    setIsCancelling(true);
    try {
        await http.post(`/orders/${order.order_id}/cancel`);
        
        setIsVisible(false);
        setOrder(null);
        setShowConfirmCancel(false);
        sessionStorage.removeItem("bimbelku_payment_order");
        notify.success(isCheapClassOrder ? "Keikutsertaan Kelas Bersama berhasil dibatalkan." : "Pesanan berhasil dibatalkan.");
        
        // Jika sedang di halaman payment, tendang ke luar
        if (location.pathname === '/payment') {
            navigate(returnPath);
        }
    } catch (error) {
        notify.error("Gagal membatalkan pesanan.");
    } finally {
        setIsCancelling(false);
    }
  };

  // Render Guard: Jangan tampilkan widget jika...
  const widgetVisible = Boolean(
    isVisible
    && order
    && location.pathname !== '/payment'
    && location.pathname !== '/login'
    && !isNaN(timeLeft)
    && timeLeft > 0,
  );

  // Tombol WhatsApp mengambang memakai sudut yang sama; beri tahu komponen itu
  // agar tidak tertutup selama widget ini tampil.
  useEffect(() => {
    if (!widgetVisible) return;
    setPendingPaymentWidgetVisible(true);
    return () => setPendingPaymentWidgetVisible(false);
  }, [widgetVisible]);

  if (!widgetVisible && !showConfirmCancel && !isCancelling) return null;

  return (
    <>
      {/* === WIDGET STICKY (POJOK KANAN BAWAH) === */}
      {widgetVisible && (
        <div className="fixed bottom-[calc(4.75rem+env(safe-area-inset-bottom))] left-3 right-3 z-[60] min-w-0 overflow-visible animate-in slide-in-from-bottom-5 fade-in duration-500 sm:left-auto sm:right-4 sm:w-[min(340px,calc(100vw-2rem))] xl:bottom-6 xl:right-6">
          <div className="group relative max-h-[calc(100dvh-5.75rem-env(safe-area-inset-bottom))] min-w-0 w-full overflow-x-hidden overflow-y-auto rounded-[1.5rem] border border-slate-100 bg-white p-4 shadow-[0_20px_50px_rgba(0,0,0,0.1)] transition-all hover-scale-102 sm:rounded-[2rem] sm:p-5">
            
            {/* Progress Bar Sisa Waktu */}
            <div className="absolute top-0 left-0 h-1.5 bg-indigo-600 transition-all duration-1000" 
                 style={{ width: `${Math.min(100, (timeLeft / paymentWindowSeconds) * 100)}%` }} 
            />

            <div className="mb-4 flex min-w-0 items-start justify-between gap-3">
               <div className="flex min-w-0 items-center gap-2 rounded-full bg-indigo-50 px-3 py-1.5 text-xs font-black text-indigo-600">
                  <Clock size={14} />
                  <span className="min-w-0 font-mono tracking-tighter">{formatTime(timeLeft)}</span>
               </div>
               <button type="button" aria-label="Tutup pengingat tagihan" onClick={() => setIsVisible(false)} className="grid h-10 w-10 shrink-0 place-items-center hover:bg-slate-50 rounded-full text-slate-400 hover:text-slate-600 transition">
                  <X size={18} />
               </button>
            </div>

            <div className="mb-4 space-y-1 sm:mb-5">
               <div className="flex items-center gap-2 mb-2">
                  <Sparkles size={14} className="text-orange-400 fill-orange-400"/>
                  <span className="text-[10px] font-black text-orange-500 uppercase tracking-widest">Tagihan Menunggu</span>
               </div>
               <h4 className="line-clamp-2 break-words text-lg font-black leading-tight text-slate-900">{order.subject}</h4>
               <p className="break-words text-xs font-medium text-slate-500">Bersama <span className="font-bold text-indigo-600">{order.tutor_name}</span></p>
               {order.payment_due_at && (
                 <p className="text-[11px] font-semibold text-slate-500">
                   Batas bayar: {formatWibDateTime(order.payment_due_at, { dateStyle: "medium", timeStyle: "short" })}
                 </p>
               )}
               {order.duration_hours && (
                 <p className="text-xs font-bold text-slate-500">
                   {order.duration_hours} jam/pertemuan{order.total_learning_hours ? ` · ${order.total_learning_hours} jam belajar` : ""}
                 </p>
               )}
               <div className="mt-3 flex min-w-0 flex-col items-start gap-1 min-[360px]:flex-row min-[360px]:items-end min-[360px]:justify-between min-[360px]:gap-3">
                   <p className="max-w-full break-words text-xl font-black tracking-tighter text-slate-900">
                      Rp {new Intl.NumberFormat('id-ID').format(order.amount)}
                   </p>
                   <span className="max-w-full break-words text-[9px] font-bold uppercase tracking-tighter text-slate-400 min-[360px]:text-right">{order.type}</span>
               </div>
            </div>

            <div className="flex min-w-0 flex-col gap-2 min-[340px]:flex-row sm:gap-3">
               {(!isCheapClassOrder || order.can_cancel) && <button 
                 type="button"
                 onClick={() => setShowConfirmCancel(true)} 
                 className="min-h-11 min-w-0 flex-1 rounded-xl border border-slate-100 px-3 py-3 text-[10px] font-black uppercase tracking-wider text-slate-500 transition-all hover:border-rose-100 hover:bg-rose-50 hover:text-rose-500 sm:px-4 sm:tracking-widest"
               >
                 Batal
               </button>}
               <button 
                 type="button"
                 onClick={handlePayNow} 
                 className="flex min-h-11 min-w-0 flex-[2] items-center justify-center gap-1 rounded-xl bg-slate-900 px-3 py-3 text-[10px] font-black uppercase tracking-wider text-white shadow-lg shadow-slate-200 transition-all hover:bg-indigo-600 hover:shadow-indigo-200 sm:gap-2 sm:px-4 sm:tracking-widest"
               >
                 Bayar Sekarang <ChevronRight size={14}/>
               </button>
            </div>
          </div>
        </div>
      )}

      {/* === MODAL KONFIRMASI PEMBATALAN === */}
      <AlertDialog
        open={showConfirmCancel}
        onOpenChange={(nextOpen) => {
          if (!isCancelling) setShowConfirmCancel(nextOpen);
        }}
      >
        <AlertDialogContent
          className="max-h-[90dvh] w-[calc(100vw-1.5rem)] max-w-sm overflow-y-auto rounded-[1.75rem] border-0 bg-white p-5 shadow-2xl sm:rounded-[2.5rem] sm:p-8"
          onEscapeKeyDown={(event) => {
            if (isCancelling) event.preventDefault();
          }}
        >
          <AlertDialogHeader className="text-center sm:text-center">
            <div className="mx-auto mb-4 flex h-20 w-20 items-center justify-center rounded-full bg-rose-50 text-rose-500">
              <AlertTriangle size={40} />
            </div>
            <AlertDialogTitle className="text-center text-2xl font-black text-slate-900">
              {isCheapClassOrder ? "Batalkan Keikutsertaan?" : "Batalkan Pesanan?"}
            </AlertDialogTitle>
            <AlertDialogDescription className="mt-2 text-center text-sm leading-relaxed text-slate-500">
              {isCheapClassOrder ? (
                <>Kursi kelas <strong>{order?.subject}</strong> akan dilepas. Kamu masih dapat bergabung kembali jika pendaftaran masih dibuka dan kuota tersedia.</>
              ) : (
                <>Tagihan kelas <strong>{order?.subject}</strong> akan dibatalkan dan slot tutor akan dilepas. Tindakan ini tidak dapat diurungkan.</>
              )}
            </AlertDialogDescription>
          </AlertDialogHeader>

          <div className="mt-4 flex flex-col gap-3">
            <Button
              type="button"
              className="h-auto w-full rounded-2xl bg-rose-600 py-4 text-sm font-black uppercase tracking-widest text-white shadow-xl shadow-rose-200 hover:bg-rose-700"
              onClick={processCancel}
              disabled={isCancelling}
            >
              {isCancelling ? <Loader2 className="mr-2 animate-spin" size={18} /> : isCheapClassOrder ? "Ya, Lepas Kursi" : "Ya, Batalkan Pesanan"}
            </Button>
            <Button
              type="button"
              variant="ghost"
              className="h-auto w-full rounded-2xl py-3.5 font-bold text-slate-500 hover:text-slate-700"
              onClick={() => setShowConfirmCancel(false)}
              disabled={isCancelling}
            >
              Kembali
            </Button>
          </div>
        </AlertDialogContent>
      </AlertDialog>
    </>
  );
}
