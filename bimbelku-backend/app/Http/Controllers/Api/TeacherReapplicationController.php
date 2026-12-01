<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureTeacherReapplicationSession;
use App\Models\CurriculumSubject;
use App\Models\Notification;
use App\Models\TeacherProfile;
use App\Models\TeacherSubject;
use App\Models\User;
use App\Services\AdminActivityLogService;
use App\Services\PersistentLoginService;
use App\Services\UploadSecurityService;
use App\Support\EducationCatalog;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Lamaran ulang tutor yang sudah ditolak (users.status = 'rejected').
 *
 * Aturan keamanan yang dijaga di sini:
 * - Tidak ada jalur publik yang dapat menimpa akun rejected. Kepemilikan akun
 *   dibuktikan dengan kata sandi, dan pengiriman dokumen meminta kata sandi
 *   sekali lagi (step-up) agar token curian saja tidak cukup.
 * - Token yang diterbitkan hanya bisa dipakai pada tiga route di bawah
 *   (`teacher:reapply`), bearer-only, dan berumur pendek. Status akun tidak
 *   pernah menjadi `active` dari jalur ini.
 * - Batas 3 pengiriman total, jeda 24 jam setelah penolakan, dan jarak minimal
 *   antar pengiriman diperiksa ulang di dalam row lock agar permintaan paralel
 *   tidak dapat melewati batas.
 * - Riwayat penolakan hanya ditambah (append) ke admin_activity_logs. Kolom
 *   verification_notes dibersihkan setelah alasannya disalin ke log, dan berkas
 *   dokumen lama tidak pernah dihapus.
 */
class TeacherReapplicationController extends Controller
{
    private const DOCUMENT_FIELDS = [
        'cv_file' => 'cv_files',
        'identity_document' => 'teacher_identity',
        'live_selfie' => 'teacher_selfies',
        'qualification_document' => 'teacher_qualifications',
        'certification_document' => 'teacher_certifications',
    ];

    private const MANDATORY_DOCUMENTS = ['identity_document', 'live_selfie', 'qualification_document'];

    public function start(
        Request $request,
        PersistentLoginService $sessions,
        AdminActivityLogService $activity
    ) {
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ], [
            'email.required' => 'Masukkan email akun tutor Anda.',
            'password.required' => 'Masukkan kata sandi akun tutor Anda.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $request->input('email')))])
            ->first();

        // Pesan identik dengan login(): endpoint ini tidak boleh menjadi alat
        // menebak email terdaftar atau peran akun.
        if (! $user || ! Hash::check((string) $request->input('password'), $user->password)) {
            return response()->json(['message' => 'Email atau password salah.'], 401);
        }

        if ($user->role !== 'teacher') {
            return response()->json([
                'message' => 'Lamaran ulang hanya tersedia untuk akun tutor.',
                'error_code' => 'reapplication_unavailable',
            ], 422);
        }

        if ($user->status === 'banned') {
            return response()->json([
                'message' => 'Akun Anda diblokir. Hubungi admin melalui WhatsApp untuk peninjauan.',
                'error_code' => 'account_banned',
            ], 403);
        }

        if ($user->status !== 'rejected') {
            return response()->json([
                'message' => 'Akun ini tidak sedang dalam status ditolak, sehingga tidak memerlukan lamaran ulang.',
                'error_code' => 'reapplication_unavailable',
            ], 422);
        }

        // Satu sesi lamaran aktif per akun. Token lama dicabut agar percobaan
        // berulang tidak menumpuk token yang masih hidup.
        $this->revokeReapplicationTokens($user);

        $expiresAt = now()->addMinutes((int) config('bimbelku.teacher_reapplication_token_minutes', 30));
        $accessToken = $user->createToken(
            EnsureTeacherReapplicationSession::TOKEN_NAME_PREFIX.'documents',
            [EnsureTeacherReapplicationSession::ABILITY],
            $expiresAt
        );

        $activity->record(
            $request,
            $user,
            'tutors',
            'tutor.reapplication_started',
            'Tutor '.$user->name.' membuka sesi lamaran ulang.',
            'User',
            $user->id,
            ['submission_count' => (int) $user->teacher_submission_count],
        );

        return response()->json([
            'message' => 'Identitas akun terverifikasi. Lengkapi dokumen dan data kelas untuk mengajukan ulang.',
            // Bearer-only: cookie browser sengaja tidak dipasang supaya token
            // ini tidak pernah ikut pada permintaan lain.
            'reapplication_token' => $accessToken->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toIso8601String(),
            'reapplication' => $this->state($user->fresh('teacherProfile')),
        ]);
    }

    public function show(Request $request)
    {
        $user = $request->user()->load('teacherProfile', 'subjects');
        $profile = $user->teacherProfile;
        $subject = $user->subjects->first();

        return response()->json([
            'reapplication' => $this->state($user),
            'identity' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'application_code' => 'TUTOR-'.$user->id,
            ],
            'draft' => [
                'expertise' => $profile?->expertise ?? $subject?->name,
                'levels' => $subject?->levels ?? [],
                'public_degree' => $profile?->public_degree,
                'linkedin' => $profile?->linkedin,
                'teaching_method' => $profile?->teaching_method,
                'address' => $user->address,
                'bio' => $profile?->bio,
            ],
            'documents' => [
                'cv_file' => $this->documentName($profile?->cv_file),
                'identity_document' => $this->documentName($profile?->identity_document),
                'live_selfie' => $this->documentName($profile?->live_selfie),
                'qualification_document' => $this->documentName($profile?->qualification_document),
                'certification_document' => $this->documentName($profile?->certification_document),
            ],
        ]);
    }

    public function store(
        Request $request,
        UploadSecurityService $uploads,
        AdminActivityLogService $activity
    ) {
        $request->merge([
            'expertise' => $request->filled('expertise') ? trim((string) $request->input('expertise')) : null,
            'public_degree' => $request->filled('public_degree') ? trim((string) $request->input('public_degree')) : null,
        ]);

        $validator = Validator::make($request->all(), [
            // Step-up: kata sandi diketik ulang pada pengiriman dokumen.
            'password' => ['required', 'string'],
            'expertise' => ['required', 'string', 'max:120'],
            'public_degree' => ['required', 'string', 'max:120'],
            'levels' => ['required', 'array', 'min:1'],
            'levels.*' => ['required', Rule::in(EducationCatalog::LEVELS)],
            'teaching_method' => ['required', Rule::in(['online', 'offline', 'hybrid'])],
            'linkedin' => ['nullable', 'url:http,https', 'max:500'],
            'address' => ['nullable', 'string', 'max:1500'],
            'bio' => ['nullable', 'string', 'max:2000'],
            'cv_file' => ['nullable', 'file', 'mimes:pdf', 'max:5120'],
            'identity_document' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'live_selfie' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'qualification_document' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'certification_document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ], [
            'identity_document.required' => 'Kartu identitas wajib diunggah ulang.',
            'live_selfie.required' => 'Foto wajah langsung wajib diunggah ulang.',
            'qualification_document.required' => 'Ijazah atau dokumen kualifikasi wajib diunggah ulang.',
            'public_degree.required' => 'Gelar atau pendidikan terakhir wajib diisi.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $catalogSubject = CurriculumSubject::query()
            ->where('is_active', true)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $request->input('expertise'))])
            ->first();

        if (! $catalogSubject) {
            return response()->json([
                'message' => 'Pilih mata pelajaran tutor dari katalog aktif.',
                'errors' => ['expertise' => ['Pilih mata pelajaran tutor dari katalog aktif.']],
            ], 422);
        }

        if (array_diff($request->input('levels', []), $catalogSubject->education_levels ?? [])) {
            return response()->json([
                'message' => 'Jenjang tutor tidak tersedia pada mata pelajaran tersebut.',
                'errors' => ['levels' => ['Jenjang tutor tidak tersedia pada mata pelajaran tersebut.']],
            ], 422);
        }

        $user = $request->user();
        $storedFiles = [];
        $submissionNumber = null;

        try {
            $result = DB::transaction(function () use ($request, $uploads, $activity, $catalogSubject, &$storedFiles, &$submissionNumber) {
                $locked = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                $profile = TeacherProfile::query()
                    ->where('user_id', $locked->id)
                    ->lockForUpdate()
                    ->first();

                abort_unless($locked->role === 'teacher' && $locked->status === 'rejected', 403, 'Lamaran ulang hanya tersedia untuk akun tutor yang ditolak.');
                abort_unless($profile !== null, 422, 'Profil tutor tidak ditemukan.');

                // Gate dicek ulang di dalam lock: dua permintaan paralel tidak
                // boleh sama-sama lolos dan melewati batas pengiriman.
                $block = $this->blockReason($locked);
                if ($block !== null) {
                    $retryAt = $this->retryAt($locked);
                    abort(response()->json([
                        'message' => $block['message'],
                        'error_code' => $block['code'],
                        'retry_after_seconds' => $retryAt === null ? null : max(0, (int) round($retryAt->getTimestamp() - now()->getTimestamp())),
                        'reapplication' => $this->state($locked),
                    ], 422));
                }

                if (! Hash::check((string) $request->input('password'), $locked->password)) {
                    abort(response()->json([
                        'message' => 'Kata sandi tidak cocok. Kata sandi diperlukan untuk mengirim dokumen baru.',
                        'error_code' => 'reapplication_password_mismatch',
                        'errors' => ['password' => ['Kata sandi tidak cocok.']],
                    ], 401));
                }

                $previousDocuments = [];
                foreach (array_keys(self::DOCUMENT_FIELDS) as $field) {
                    $previousDocuments[$field] = $profile->{$field};
                }
                // Alasan penolakan dibaca sebelum kolom dibersihkan. Nilainya
                // disalin ke log riwayat, bukan dihapus.
                $previousNotes = $profile->verification_notes;

                // Semua dokumen wajib diunggah ulang setiap pengiriman; tidak
                // ada keadaan setengah diperbarui.
                foreach (self::DOCUMENT_FIELDS as $field => $directory) {
                    if (! $request->hasFile($field)) {
                        continue;
                    }
                    $storedFiles[$field] = $uploads->store($request->file($field), $directory, 'local');
                }

                $profile->forceFill([
                    'expertise' => $catalogSubject->name,
                    'public_degree' => $request->input('public_degree'),
                    'linkedin' => $request->input('linkedin') ?: null,
                    'teaching_method' => $request->input('teaching_method'),
                    'bio' => $request->input('bio') ?: null,
                    'cv_file' => $storedFiles['cv_file'] ?? $profile->cv_file,
                    'identity_document' => $storedFiles['identity_document'],
                    'live_selfie' => $storedFiles['live_selfie'],
                    'qualification_document' => $storedFiles['qualification_document'],
                    'certification_document' => $storedFiles['certification_document'] ?? $profile->certification_document,
                    'verification_stage' => 'submitted',
                    'verification_notes' => null,
                    'verified_at' => null,
                    'verified_by' => null,
                    'documents_checked_at' => null,
                    'whatsapp_test_scheduled_at' => null,
                    'whatsapp_test_passed_at' => null,
                    'is_accepting_requests' => false,
                    'public_profile_enabled' => false,
                    'public_profile_consent_at' => null,
                ])->save();

                $subject = TeacherSubject::query()->where('teacher_profile_id', $profile->id)->first();
                abort_unless($subject !== null, 422, 'Mata pelajaran tutor tidak ditemukan.');

                $subject->forceFill([
                    'name' => $catalogSubject->name,
                    'curriculum_subject_id' => $catalogSubject->id,
                    'levels' => array_values(array_unique((array) $request->input('levels', []))),
                    'is_active' => true,
                    'is_online' => in_array($request->input('teaching_method'), ['online', 'hybrid'], true),
                    'is_offline' => in_array($request->input('teaching_method'), ['offline', 'hybrid'], true),
                ])->save();

                $submissionNumber = (int) $locked->teacher_submission_count + 1;

                $locked->forceFill([
                    'status' => 'pending',
                    'address' => $request->input('address') ?: $locked->address,
                    'teacher_submission_count' => $submissionNumber,
                    'teacher_resubmitted_at' => now(),
                ])->save();

                // Riwayat hanya ditambah. Nilai `before` memuat alasan penolakan
                // dan path dokumen lama, sehingga membersihkan verification_notes
                // tidak menghilangkan bukti apa pun.
                $activity->record(
                    $request,
                    $locked,
                    'tutors',
                    'tutor.reapplication_submitted',
                    'Tutor '.$locked->name.' mengirim lamaran ulang ke-'.$submissionNumber.'.',
                    'User',
                    $locked->id,
                    [
                        'before' => [
                            'status' => 'rejected',
                            'verification_stage' => 'rejected',
                            'verification_notes' => $previousNotes,
                            'documents' => $previousDocuments,
                            'rejection_streak' => (int) $locked->teacher_rejection_streak,
                        ],
                        'after' => [
                            'status' => 'pending',
                            'verification_stage' => 'submitted',
                            'documents' => array_filter($storedFiles),
                        ],
                        'submission_count' => $submissionNumber,
                    ],
                );

                Notification::updateOrCreate(
                    ['unique_key' => 'teacher-reapplication:'.$locked->id.':'.$submissionNumber],
                    [
                        'user_id' => $locked->id,
                        'title' => 'Lamaran ulang terkirim',
                        'message' => 'Lamaran ulang ke-'.$submissionNumber.' sudah masuk. Admin akan memeriksa dokumen dan menjadwalkan tes ulang melalui WhatsApp.',
                        'type' => 'info',
                        'target_url' => '/guru/saya',
                        'is_read' => false,
                    ]
                );

                User::query()
                    ->where('role', 'admin')
                    ->where('status', 'active')
                    ->pluck('id')
                    ->each(fn (int $adminId) => Notification::updateOrCreate(
                        ['unique_key' => 'teacher-reapplication-admin:'.$locked->id.':'.$submissionNumber.':'.$adminId],
                        [
                            'user_id' => $adminId,
                            'title' => 'Lamaran ulang tutor',
                            'message' => $locked->name.' mengirim dokumen baru (pengiriman ke-'.$submissionNumber.'). Tahap verifikasi kembali ke pemeriksaan dokumen.',
                            'type' => 'info',
                            'target_url' => '/admin/guru',
                            'is_read' => false,
                        ]
                    ));

                // Sesi lamaran selesai bersama pengiriman ini.
                $this->revokeReapplicationTokens($locked);

                return ['submission' => $submissionNumber];
            }, 3);
        } catch (\Throwable $exception) {
            foreach ($storedFiles as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }

        return response()->json([
            'message' => 'Lamaran ulang ke-'.$result['submission'].' terkirim. Admin akan memeriksa dokumen Anda dari tahap awal.',
            'reapplication_token' => null,
            'reapplication' => $this->state(User::query()->findOrFail($user->id)),
        ], 201);
    }

    /** Ringkasan status lamaran ulang untuk klien. */
    private function state(User $user): array
    {
        $max = (int) config('bimbelku.teacher_max_submissions', 3);
        $submissions = max(1, (int) ($user->teacher_submission_count ?? 1));
        $block = $this->blockReason($user);
        $retryAt = $this->retryAt($user);

        return [
            'status' => $user->status,
            'submission_count' => $submissions,
            'submissions_remaining' => max(0, $max - $submissions),
            'max_submissions' => $max,
            'rejection_count' => (int) ($user->teacher_rejection_streak ?? 0),
            'rejected_at' => $user->last_teacher_rejection_at?->toIso8601String(),
            'retry_at' => $retryAt?->toIso8601String(),
            'cooldown_hours' => (int) config('bimbelku.teacher_reapplication_cooldown_hours', 24),
            'min_gap_minutes' => (int) config('bimbelku.teacher_reapplication_min_gap_minutes', 30),
            'reason' => $user->teacherProfile?->verification_notes,
            'can_resubmit' => $block === null,
            'blocked_reason' => $block['code'] ?? null,
            'blocked_message' => $block['message'] ?? null,
        ];
    }

    /** @return array{code:string,message:string}|null */
    private function blockReason(User $user): ?array
    {
        if (! in_array($user->status, ['rejected'], true)) {
            return [
                'code' => 'reapplication_unavailable',
                'message' => 'Akun ini tidak sedang dalam status ditolak.',
            ];
        }

        $max = (int) config('bimbelku.teacher_max_submissions', 3);
        if ((int) ($user->teacher_submission_count ?? 1) >= $max) {
            return [
                'code' => 'reapplication_exhausted',
                'message' => 'Batas '.$max.' pengiriman sudah tercapai. Hubungi admin melalui WhatsApp untuk peninjauan khusus.',
            ];
        }

        $retryAt = $this->retryAt($user);
        if ($retryAt !== null && $retryAt->isFuture()) {
            $cooldownUntil = $this->cooldownUntil($user);
            $code = $cooldownUntil !== null && $cooldownUntil->equalTo($retryAt)
                ? 'reapplication_cooldown'
                : 'reapplication_too_soon';

            return [
                'code' => $code,
                'message' => $code === 'reapplication_cooldown'
                    ? 'Lamaran ulang baru dibuka '.$this->cooldownHoursLabel().' setelah penolakan. Coba lagi pada '.$retryAt->timezone('Asia/Jakarta')->translatedFormat('d M Y H:i').' WIB.'
                    : 'Terlalu cepat mengirim ulang. Tunggu beberapa saat sebelum mengirim lamaran berikutnya.',
            ];
        }

        return null;
    }

    private function retryAt(User $user): ?CarbonInterface
    {
        $candidates = array_filter([
            $this->cooldownUntil($user),
            $user->teacher_resubmitted_at?->copy()->addMinutes((int) config('bimbelku.teacher_reapplication_min_gap_minutes', 30)),
        ]);

        if ($candidates === []) {
            return null;
        }

        return max($candidates);
    }

    private function cooldownUntil(User $user): ?CarbonInterface
    {
        return $user->last_teacher_rejection_at?->copy()
            ->addHours((int) config('bimbelku.teacher_reapplication_cooldown_hours', 24));
    }

    private function cooldownHoursLabel(): string
    {
        return (int) config('bimbelku.teacher_reapplication_cooldown_hours', 24).' jam';
    }

    private function documentName(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        $name = basename(str_replace('\\', '/', $path));

        return $name !== '' ? $name : null;
    }

    private function revokeReapplicationTokens(User $user): void
    {
        PersonalAccessToken::query()
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getKey())
            ->where('name', 'like', EnsureTeacherReapplicationSession::TOKEN_NAME_PREFIX.'%')
            ->delete();
    }
}
