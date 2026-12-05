import { forwardRef, useCallback, useEffect, useImperativeHandle, useRef, useState } from "react";

type TurnstileStatus = "idle" | "loading" | "ready" | "verified" | "expired" | "error" | "bypassed" | "stalled";

export interface TurnstileWidgetHandle {
  reset: () => void;
}

interface TurnstileWidgetProps {
  onTokenChange: (token: string) => void;
  onExpire?: () => void;
  onError?: (errorCode: string) => void;
  resetKey?: number;
  resetTrigger?: number;
  retryTrigger?: number;
  onStatusChange?: (status: TurnstileStatus) => void;
  action?: string;
}

declare global {
  interface Window {
    turnstile?: {
      render: (container: HTMLElement, options: {
        sitekey: string;
        action: string;
        theme: string;
        callback: (token: string) => void;
        "expired-callback": () => void;
        "error-callback": (errorCode: string) => void;
      }) => number;
      reset: (widgetId: number) => void;
      remove: (widgetId: number) => void;
    };
  }
}

export type { TurnstileStatus };

export const TURNSTILE_STALL_MESSAGE =
  "Verifikasi keamanan Cloudflare tidak dapat dimuat. Skripnya terblokir ekstensi peramban, pengaturan privasi, atau kebijakan CSP jaringan ini.";

const TurnstileWidget = forwardRef<TurnstileWidgetHandle, TurnstileWidgetProps>(function TurnstileWidget(
  { onTokenChange, onExpire, onError, resetKey, resetTrigger, retryTrigger, onStatusChange, action = "register" },
  ref,
) {
  const effectiveResetKey = resetKey ?? resetTrigger ?? 0;
  const containerRef = useRef<HTMLDivElement>(null);
  const widgetIdRef = useRef<number | null>(null);
  const scriptLoadedRef = useRef(false);
  const scriptLoadTimeoutRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const retryTimeoutRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const renderAttemptedRef = useRef(false);
  const scriptReadyRef = useRef(false);
  const renderWidgetRef = useRef<() => void>(() => {});
  const mountedRef = useRef(false);
  const [token, setToken] = useState<string>("");
  const [status, setStatus] = useState<TurnstileStatus>("idle");
  const [errorMessage, setErrorMessage] = useState<string>("");

  /**
   * Semua callback induk disimpan di ref. Parent yang re-render (mis. saat
   * status/token berubah) tidak boleh mengubah identitas callback yang dipakai
   * Cloudflare, karena itu memicu render ulang widget tanpa henti.
   */
  const callbacksRef = useRef({ onTokenChange, onExpire, onError, onStatusChange });
  useEffect(() => {
    callbacksRef.current = { onTokenChange, onExpire, onError, onStatusChange };
  });

  const handleVerified = useCallback((verifiedToken: string) => {
    // Token disinkronkan ke induk lewat effect `[token]` agar tidak dobel.
    setToken(verifiedToken);
    setStatus("verified");
    setErrorMessage("");
  }, []);

  const handleExpired = useCallback(() => {
    setToken("");
    callbacksRef.current.onTokenChange("");
    callbacksRef.current.onExpire?.();
    setStatus("expired");
    setErrorMessage("Verifikasi keamanan kedaluwarsa. Selesaikan ulang verifikasi sebelum mengirim.");
  }, []);

  const handleWidgetError = useCallback((errorCode: string) => {
    setToken("");
    callbacksRef.current.onTokenChange("");
    callbacksRef.current.onError?.(errorCode);
    setStatus("error");
    setErrorMessage(`Verifikasi keamanan gagal (kode: ${errorCode}). Pastikan hostname terdaftar di Cloudflare Turnstile atau muat ulang.`);
  }, []);

  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
    };
  }, []);

  const resetHandlerRef = useRef<() => void>(() => {});

  // Reset widget when resetKey/resetTrigger increments (e.g., after backend submission error).
  // Guard against initial 0 so mount never triggers a redundant double-reset.
  useEffect(() => {
    if (!effectiveResetKey) return;
    resetHandlerRef.current();
  }, [effectiveResetKey]);

  // Status keluar ke form induk agar tombol kirim bisa menjelaskan kegagalan,
  // bukan menyuruh pengguna menyelesaikan tantangan yang tidak pernah muncul.
  useEffect(() => {
    callbacksRef.current.onStatusChange?.(status);
  }, [status]);

  /**
   * Cloudflare bisa memuat skripnya tanpa pernah memasang iframe tantangan:
   * kunci situs tidak cocok dengan hostname, CSP memblokir frame, atau ekstensi
   * memblokirnya. Tanpa pengawasan, status tetap "ready" dan tombol kirim
   * terkunci selamanya tanpa penjelasan. Deteksi iframe yang tidak pernah lahir.
   */
  useEffect(() => {
    if (status !== "ready") return;
    const detectStall = () => {
      const container = containerRef.current;
      if (!container) return;
      if (container.querySelector("iframe") === null) {
        setStatus("stalled");
        setErrorMessage(TURNSTILE_STALL_MESSAGE);
      }
    };
    const first = setTimeout(detectStall, 8_000);
    const second = setTimeout(detectStall, 15_000);
    return () => {
      clearTimeout(first);
      clearTimeout(second);
    };
  }, [status]);

  // Load Turnstile script with timeout fallback
  useEffect(() => {
    // If script already loaded and widget rendered, ensure ready state
    if (scriptLoadedRef.current && window.turnstile) {
      scriptReadyRef.current = true;
      setStatus("ready");
      renderWidgetRef.current?.();
      return;
    }

    const siteKey = import.meta.env.VITE_TURNSTILE_SITE_KEY?.trim();
    if (!siteKey) {
      scriptReadyRef.current = false;
      setStatus("bypassed");
      return; // Bypass mode for local dev
    }

    // Check if turnstile is already available globally (e.g., from another tab switch)
    if (window.turnstile) {
      scriptLoadedRef.current = true;
      scriptReadyRef.current = true;
      setStatus("ready");
      renderWidgetRef.current?.();
      return;
    }

    // Check if script tag already exists in document.head
    const existingScript = document.querySelector<HTMLScriptElement>('script[src*="challenges.cloudflare.com/turnstile"]');
    if (existingScript) {
      scriptLoadedRef.current = true;
      scriptReadyRef.current = true;
      setStatus("loading");

      const handleExistingLoad = () => {
        existingScript.removeEventListener("load", handleExistingLoad);
        existingScript.removeEventListener("error", handleExistingError);
        if (!mountedRef.current) return;
        scriptReadyRef.current = true;
        renderWidgetRef.current?.();
        setStatus("ready");
      };
      const handleExistingError = () => {
        existingScript.removeEventListener("load", handleExistingLoad);
        existingScript.removeEventListener("error", handleExistingError);
        setStatus("error");
        setErrorMessage("Gagal memuat skrip verifikasi. Periksa koneksi internet Anda.");
      };
      existingScript.addEventListener("load", handleExistingLoad);
      existingScript.addEventListener("error", handleExistingError);
      return;
    }

    setStatus("loading");

    const script = document.createElement("script");
    script.src = "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";
    script.async = true;
    script.defer = true;

    const handleLoad = () => {
      if (scriptLoadTimeoutRef.current) {
        clearTimeout(scriptLoadTimeoutRef.current);
        scriptLoadTimeoutRef.current = null;
      }
      script.removeEventListener("load", handleLoad);
      script.removeEventListener("error", handleError);
      // Skrip bisa selesai dimuat setelah komponen unmount; jangan render ke
      // container yang sudah lepas dari DOM.
      if (!mountedRef.current) return;
      scriptLoadedRef.current = true;
      scriptReadyRef.current = true;
      try {
        renderWidgetRef.current?.();
      } catch {
        setStatus("error");
        setErrorMessage("Gagal memuat verifikasi keamanan. Silakan coba lagi.");
      }
      setStatus("ready");
    };

    const handleError = () => {
      if (scriptLoadTimeoutRef.current) {
        clearTimeout(scriptLoadTimeoutRef.current);
        scriptLoadTimeoutRef.current = null;
      }
      script.removeEventListener("load", handleLoad);
      script.removeEventListener("error", handleError);
      setStatus("error");
      setErrorMessage("Gagal memuat skrip verifikasi. Periksa koneksi internet Anda.");
    };

    script.addEventListener("load", handleLoad);
    script.addEventListener("error", handleError);

    // Timeout fallback (8 seconds)
    scriptLoadTimeoutRef.current = setTimeout(() => {
      if (!scriptLoadedRef.current) {
        handleError();
      }
    }, 8_000);

    document.head.appendChild(script);

    return () => {
      if (scriptLoadTimeoutRef.current) {
        clearTimeout(scriptLoadTimeoutRef.current);
        scriptLoadTimeoutRef.current = null;
      }
      script.removeEventListener("load", handleLoad);
      script.removeEventListener("error", handleError);
      // Do NOT remove the global script tag from document.head to avoid "Turnstile already has been loaded"
    };
  }, []);

  const siteKey = import.meta.env.VITE_TURNSTILE_SITE_KEY?.trim();
  const theme = "light";

  renderWidgetRef.current = () => {
    if (!mountedRef.current || !scriptReadyRef.current || !containerRef.current || !window.turnstile || !siteKey) return;
    // Prevent "Turnstile has already been rendered in this container" without resetting a freshly mounted widget.
    if (widgetIdRef.current !== null) {
      return;
    }
    if (renderAttemptedRef.current) return;

    renderAttemptedRef.current = true;
    widgetIdRef.current = window.turnstile.render(containerRef.current, {
      sitekey: siteKey,
      action,
      theme,
      callback: handleVerified,
      "expired-callback": handleExpired,
      "error-callback": handleWidgetError,
    });
  };

  // Render once per configuration. Script readiness is signaled without restarting this effect.
  useEffect(() => {
    renderWidgetRef.current();

    return () => {
      if (retryTimeoutRef.current) {
        clearTimeout(retryTimeoutRef.current);
        retryTimeoutRef.current = null;
      }
      if (widgetIdRef.current !== null && window.turnstile) {
        window.turnstile.remove(widgetIdRef.current);
        widgetIdRef.current = null;
        renderAttemptedRef.current = false;
      }
    };
  }, [siteKey, action, theme]);

  // Sync token to parent - only depends on token, not on callback identities
  useEffect(() => {
    callbacksRef.current.onTokenChange(token);
  }, [token]);

  const handleRetry = useCallback(() => {
    if (retryTimeoutRef.current) {
      clearTimeout(retryTimeoutRef.current);
      retryTimeoutRef.current = null;
    }
    if (widgetIdRef.current !== null && window.turnstile) {
      try {
        window.turnstile.remove(widgetIdRef.current);
      } catch {
        // Ignore stale widget removal errors before remounting.
      }
      widgetIdRef.current = null;
    }
    renderAttemptedRef.current = false;
    scriptLoadedRef.current = false;
    scriptReadyRef.current = false;
    // Do NOT remove the global script tag
    setToken("");
    callbacksRef.current.onTokenChange("");
    setStatus("idle");
    setErrorMessage("");
    retryTimeoutRef.current = setTimeout(() => {
      retryTimeoutRef.current = null;
      const siteKeyRetry = import.meta.env.VITE_TURNSTILE_SITE_KEY?.trim();
      if (!siteKeyRetry) {
        setStatus("bypassed");
        return;
      }
      if (!window.turnstile) {
        // If turnstile not loaded, reload script
        const script = document.createElement("script");
        script.src = "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";
        script.async = true;
        script.defer = true;

        const handleRetryLoad = () => {
          script.removeEventListener("load", handleRetryLoad);
          script.removeEventListener("error", handleRetryError);
          if (!mountedRef.current) return;
          scriptLoadedRef.current = true;
          scriptReadyRef.current = true;
          renderWidgetRef.current();
          setStatus("ready");
        };

        const handleRetryError = () => {
          script.removeEventListener("load", handleRetryLoad);
          script.removeEventListener("error", handleRetryError);
          setStatus("error");
          setErrorMessage("Gagal memuat skrip verifikasi. Periksa koneksi internet Anda.");
        };

        script.addEventListener("load", handleRetryLoad);
        script.addEventListener("error", handleRetryError);

        document.head.appendChild(script);
      } else {
        // Turnstile already loaded, just re-render
        scriptLoadedRef.current = true;
        scriptReadyRef.current = true;
        renderWidgetRef.current();
        setStatus("ready");
      }
    }, 0);
  }, []);

  const performReset = useCallback(() => {
    setToken("");
    callbacksRef.current.onTokenChange("");
    setErrorMessage("");
    const activeSiteKey = import.meta.env.VITE_TURNSTILE_SITE_KEY?.trim();
    if (!activeSiteKey) {
      setStatus("bypassed");
      return;
    }
    if (widgetIdRef.current !== null && window.turnstile) {
      try {
        window.turnstile.reset(widgetIdRef.current);
        scriptReadyRef.current = true;
        setStatus("ready");
        return;
      } catch {
        // Fall through to full widget remount fallback if turnstile.reset() fails.
      }
    }
    handleRetry();
  }, [handleRetry]);

  resetHandlerRef.current = performReset;

  useImperativeHandle(ref, () => ({
    reset: performReset,
  }), [performReset]);

  // Form induk bisa meminta percobaan ulang (mis. tombol pada kartu galat).
  const retryHandlerRef = useRef(handleRetry);
  retryHandlerRef.current = handleRetry;
  useEffect(() => {
    if (!retryTrigger) return;
    retryHandlerRef.current();
  }, [retryTrigger]);

  // Keep the Turnstile host stable so Cloudflare's challenge state is not remounted.
  return (
    <div className="flex w-full max-w-full flex-col items-center">
      {status === "bypassed" && (
        <p className="text-xs text-slate-500 text-center">Mode pengembangan: verifikasi dilewati</p>
      )}
      <div
        ref={containerRef}
        className={`cf-turnstile max-w-full ${status === "idle" ? "hidden" : "flex justify-center"}`}
        data-sitekey={siteKey}
      />
      {status === "loading" && (
        <div className="flex items-center justify-center gap-2 py-4 text-sm text-slate-500" role="status">
          <svg className="animate-spin h-5 w-5 text-orange-500" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle>
            <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
          </svg>
          <span>Memuat verifikasi keamanan…</span>
        </div>
      )}
      {(status === "error" || status === "expired" || status === "stalled") && (
        <div role="alert" className="w-full rounded-xl border border-red-200 bg-red-50 p-4 text-center">
          <p className="text-sm font-semibold text-red-700">{errorMessage || "Verifikasi keamanan Cloudflare gagal atau kedaluwarsa. Silakan coba lagi."}</p>
          {status === "stalled" && (
            <p className="mt-2 text-xs font-semibold leading-5 text-red-700/80">Muat ulang verifikasi di bawah. Bila tetap gagal, matikan pemblokir iklan untuk situs ini atau coba peramban lain.</p>
          )}
          <button
            type="button"
            onClick={status === "stalled" ? handleRetry : performReset}
            className="mt-3 min-h-11 rounded-lg px-2 text-sm font-bold text-orange-600 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-orange-500 focus-visible:ring-offset-2"
          >
            Muat Ulang Verifikasi
          </button>
        </div>
      )}
      {status === "ready" && effectiveResetKey > 0 && (
        <p className="mt-2 text-xs font-medium text-amber-700 text-center" role="status">
          Memuat ulang verifikasi keamanan… Tunggu hingga selesai sebelum mengirim ulang.
        </p>
      )}
      {status === "verified" && (
        <p className="mt-2 text-xs text-emerald-600 text-center" role="status">Verifikasi keamanan berhasil.</p>
      )}
    </div>
  );
});

export default TurnstileWidget;