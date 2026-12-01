<?php

namespace App\Http\Middleware;

use App\Services\PersistentLoginService;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gerbang khusus lamaran ulang tutor yang ditolak.
 *
 * Sesi biasa sengaja TIDAK dipakai: `active.account` menolak akun yang tidak
 * `active`, sehingga akun `rejected` tidak boleh mendapat jalur umum. Middleware
 * ini hanya menerima token bearer berumur pendek dengan nama `reapply:` dan
 * ability `teacher:reapply`. Cookie sesi tidak pernah diterima agar token biasa
 * (atau cookie yang dicuri) tidak dapat dipakai mengunggah dokumen baru.
 */
class EnsureTeacherReapplicationSession
{
    public const TOKEN_NAME_PREFIX = 'reapply:';

    public const ABILITY = 'teacher:reapply';

    public function __construct(private readonly PersistentLoginService $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        if (! $token instanceof PersonalAccessToken) {
            return $this->deny();
        }

        // Transport harus header Authorization yang berisi token sungguhan.
        // AuthenticateFromSessionCookie menyalin cookie sesi menjadi bearer
        // memakai marker tetap, jadi permintaan yang hanya membawa cookie
        // browser selalu ditolak di sini.
        $bearerToken = trim((string) $request->bearerToken());
        if ($bearerToken === '' || hash_equals($this->sessions->marker(), $bearerToken)) {
            return $this->deny();
        }

        if (! str_starts_with((string) $token->name, self::TOKEN_NAME_PREFIX)) {
            return $this->deny();
        }

        if (! $token->can(self::ABILITY)) {
            return $this->deny();
        }

        if ($token->expires_at !== null && $token->expires_at->isPast()) {
            return $this->deny();
        }

        $user = $request->user();
        if ($user->role !== 'teacher' || $user->status !== 'rejected') {
            return $this->deny('Sesi lamaran ulang sudah tidak berlaku.');
        }

        return $next($request);
    }

    private function deny(string $message = 'Sesi lamaran ulang tidak ditemukan atau sudah kedaluwarsa.'): Response
    {
        return response()->json([
            'message' => $message,
            'error_code' => 'teacher_reapplication_session_invalid',
        ], 401);
    }
}
