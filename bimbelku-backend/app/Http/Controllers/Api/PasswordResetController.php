<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\ResetPasswordMail;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class PasswordResetController extends Controller
{
    private const COOLDOWN_SECONDS = 60;

    // 1. KIRIM LINK RESET (Forgot Password) — endpoint publik, wajib Turnstile.
    public function sendResetLink(Request $request)
    {
        $request->validate(['email' => 'required|email']);
        $email = mb_strtolower(trim((string) $request->email));

        return $this->issueResetLink(
            User::where('email', $email)->first(),
            $email,
            'Jika email terdaftar, link reset akan dikirim.'
        );
    }

    /**
     * Kirim link reset untuk pengguna yang sedang login.
     *
     * Endpoint ini tidak menerima email dari klien: tujuannya selalu
     * `$request->user()->email`, sehingga tidak ada permukaan enumerasi akun
     * dan rate limit terikat ke pengguna yang nyata. Turnstile tidak diperlukan
     * karena sesi Sanctum sudah membuktikan identitas pemilik email tersebut.
     */
    public function sendResetLinkForAuthenticatedUser(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->issueResetLink(
            $user,
            mb_strtolower(trim((string) $user->email)),
            'Link reset kata sandi telah dikirim ke email akun Anda. Buka tautan tersebut untuk membuat kata sandi baru.',
            surfaceDeliveryFailure: true
        );
    }

    /**
     * Terbitkan token reset dan kirim tautannya. Dipakai bersama oleh jalur
     * publik dan jalur terautentikasi agar token, cooldown, dan isi email tidak
     * pernah berbeda diam-diam.
     */
    private function issueResetLink(
        ?User $user,
        string $email,
        string $successMessage,
        bool $surfaceDeliveryFailure = false
    ): JsonResponse {
        $cooldownKey = 'password-reset-email:'.hash_hmac(
            'sha256',
            $email,
            (string) config('app.key')
        );

        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            $seconds = max(1, RateLimiter::availableIn($cooldownKey));

            return response()->json([
                'message' => 'Tunggu sebelum meminta link reset kembali.',
                'error_code' => 'password_reset_cooldown',
                'retry_after_seconds' => $seconds,
            ], 429, ['Retry-After' => (string) $seconds]);
        }

        // Berlaku juga untuk email yang tidak terdaftar agar respons tidak
        // membocorkan keberadaan akun melalui perilaku cooldown.
        RateLimiter::hit($cooldownKey, self::COOLDOWN_SECONDS);

        // Keamanan: jangan beri tahu klien publik apakah email terdaftar.
        if (! $user) {
            return response()->json(['message' => $successMessage]);
        }

        $token = Str::random(60);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            [
                'token' => Hash::make($token),
                'created_at' => Carbon::now(),
            ]
        );

        $url = rtrim((string) config('app.frontend_url', 'http://localhost:8080'), '/')
            .'/reset-password?'.http_build_query(['token' => $token, 'email' => $email]);

        try {
            Mail::to($email)->send(new ResetPasswordMail($url, $user->name));
        } catch (\Throwable $exception) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            // Lepaskan cooldown supaya pengguna bisa segera mencoba lagi.
            RateLimiter::clear($cooldownKey);
            report($exception);

            // Pemanggil terautentikasi adalah pemilik alamat email ini, jadi
            // kegagalan kirim aman diungkapkan agar tidak berujung pada toast
            // sukses palsu. Jalur publik tetap generik.
            if ($surfaceDeliveryFailure) {
                return response()->json([
                    'message' => 'Link reset kata sandi belum dapat dikirim. Silakan coba lagi sekarang.',
                    'error_code' => 'email_delivery_failed',
                    'retry_after_seconds' => 0,
                ], 503);
            }
        }

        return response()->json(['message' => $successMessage]);
    }

    // 2. PROSES UBAH PASSWORD (Reset Password)
    public function reset(Request $request)
    {
        $request->validate([
            'token' => 'required',
            'email' => 'required|email',
            'password' => 'required|min:8|confirmed', // butuh field password_confirmation di frontend
        ]);

        $email = mb_strtolower(trim((string) $request->email));
        $record = DB::table('password_reset_tokens')
            ->where('email', $email)
            ->first();

        if (! $record || ! Hash::check((string) $request->token, (string) $record->token)) {
            return response()->json(['message' => 'Token tidak valid atau email salah.'], 400);
        }

        // Cek Expired (60 menit)
        if (Carbon::parse($record->created_at)->addMinutes(60)->isPast()) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();

            return response()->json(['message' => 'Token sudah kadaluarsa.'], 400);
        }

        // Update Password User
        $user = User::where('email', $email)->first();
        if (! $user) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();

            return response()->json(['message' => 'Token tidak valid atau email salah.'], 400);
        }

        $user->password = Hash::make($request->password);
        $user->has_password = true;
        $user->password_updated_at = now();
        $user->save();
        $user->tokens()->delete();

        // Hapus Token setelah dipakai
        DB::table('password_reset_tokens')->where('email', $email)->delete();

        $redirectTo = ($user->role === 'admin' && $user->status === 'active')
            ? '/admin/login'
            : '/login';

        return response()->json([
            'message' => 'Password berhasil diubah. Silakan login.',
            'redirect_to' => $redirectTo,
        ]);
    }
}
