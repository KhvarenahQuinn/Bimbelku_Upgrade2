<?php

/**
 * Fixture akun tutor ditolak untuk suite E2E Playwright
 * (e2e/teacher-reapplication.spec.ts).
 *
 * Pemakaian:
 *   php e2e/fixtures/teacher-reapplication-fixture.php seed
 *   php e2e/fixtures/teacher-reapplication-fixture.php cleanup
 *
 * Skrip ini idempoten: setiap `seed` menghapus sisa akun uji lebih dulu, lalu
 * membuat ulang dua akun beserta profil, mapel, dan satu baris audit penolakan.
 * `cleanup` menghapus akun, profil, mapel, notifikasi, token, baris
 * admin_activity_logs milik akun uji, dan berkas dokumen yang diunggah.
 *
 * Tidak ada nilai rahasia yang dicetak. Kata sandi diambil dari environment
 * E2E_REAPPLY_PASSWORD agar suite E2E dan fixture selalu memakai nilai sama.
 */

use App\Models\AdminActivityLog;
use App\Models\CurriculumSubject;
use App\Models\Notification;
use App\Models\TeacherProfile;
use App\Models\TeacherSubject;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;

$root = dirname(__DIR__, 2);
require $root.'/bimbelku-backend/vendor/autoload.php';
$app = require $root.'/bimbelku-backend/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1] ?? 'seed';
$password = (string) (getenv('E2E_REAPPLY_PASSWORD') ?: 'E2eReapplyPass123!');

/** @var array<int,array<string,mixed>> */
$accounts = [
    [
        'email' => 'e2e.reapply.cooldown@bimbelku.test',
        'name' => 'Tutor E2E Cooldown',
        'phone' => '081200000001',
        'rejected_hours_ago' => 1,
        'notes' => 'Foto ijazah kurang jelas',
        'slug' => 'cooldown',
    ],
    [
        'email' => 'e2e.reapply.ready@bimbelku.test',
        'name' => 'Tutor E2E Siap',
        'phone' => '081200000002',
        'rejected_hours_ago' => 25,
        'notes' => 'Mohon perbarui dokumen kualifikasi',
        'slug' => 'ready',
    ],
];

/**
 * Path dokumen awal yang dibuat fixture. Disimpan deterministik per akun karena
 * lamaran ulang mengganti path pada profil: berkas lama sengaja dipertahankan
 * produksi, jadi pembersihan harus tahu nama lamanya.
 *
 * @return array<string,string>
 */
$fixtureDocumentPaths = static function (string $slug): array {
    return [
        'identity_document' => 'teacher_identity/e2e-old-'.$slug.'-ktp.pdf',
        'live_selfie' => 'teacher_selfies/e2e-old-'.$slug.'-selfie.jpg',
        'qualification_document' => 'teacher_qualifications/e2e-old-'.$slug.'-ijazah.pdf',
    ];
};

$deleteUploadedFiles = static function (TeacherProfile $profile): void {
    foreach (['cv_file', 'identity_document', 'live_selfie', 'qualification_document', 'certification_document'] as $field) {
        $path = $profile->{$field};
        if (is_string($path) && $path !== '' && Storage::disk('local')->exists($path)) {
            Storage::disk('local')->delete($path);
        }
    }
};

$cleanup = static function (array $accounts) use ($deleteUploadedFiles, $fixtureDocumentPaths): int {
    $removed = 0;

    foreach ($accounts as $account) {
        $users = User::withTrashed()->where('email', $account['email'])->get();

        // Berkas lama yang sudah tidak dirujuk profil (karena diganti saat
        // lamaran ulang) tetap harus dibersihkan lewat path deterministiknya.
        foreach ($fixtureDocumentPaths((string) $account['slug']) as $path) {
            if (Storage::disk('local')->exists($path)) {
                Storage::disk('local')->delete($path);
            }
        }

        foreach ($users as $user) {
            $profiles = TeacherProfile::query()->where('user_id', $user->id)->get();

            foreach ($profiles as $profile) {
                $deleteUploadedFiles($profile);
                TeacherSubject::query()->where('teacher_profile_id', $profile->id)->delete();
                $profile->delete();
            }

            AdminActivityLog::query()
                ->where('target_type', 'User')
                ->where('target_id', $user->id)
                ->delete();

            Notification::query()->where('user_id', $user->id)->delete();
            Notification::query()
                ->where('unique_key', 'like', 'teacher-reapplication-admin:'.$user->id.':%')
                ->delete();

            PersonalAccessToken::query()
                ->where('tokenable_type', $user->getMorphClass())
                ->where('tokenable_id', $user->id)
                ->delete();

            $user->forceDelete();
            $removed++;
        }
    }

    return $removed;
};

if ($mode === 'cleanup') {
    $removed = DB::transaction(fn () => $cleanup($accounts));
    echo json_encode(['cleaned' => $removed, 'accounts' => array_column($accounts, 'email')], JSON_PRETTY_PRINT).PHP_EOL;
    exit(0);
}

if ($mode !== 'seed') {
    fwrite(STDERR, "Mode tidak dikenal: {$mode}. Gunakan seed|cleanup.".PHP_EOL);
    exit(1);
}

$seeded = DB::transaction(function () use ($accounts, $password, $cleanup, $fixtureDocumentPaths) {
    // Idempoten: sisa run sebelumnya dibersihkan lebih dulu.
    $cleanup($accounts);

    $subject = CurriculumSubject::query()->firstOrCreate(
        ['normalized_name' => 'matematika'],
        [
            'name' => 'Matematika',
            'group_name' => 'Wajib',
            'education_levels' => ['SMP', 'SMA'],
            'is_active' => true,
        ]
    );
    if (! (bool) $subject->is_active) {
        $subject->forceFill(['is_active' => true])->save();
    }

    $admin = User::query()
        ->where('role', 'admin')
        ->where('status', 'active')
        ->orderBy('id')
        ->first();

    $result = [];

    foreach ($accounts as $account) {
        $user = User::create([
            'name' => $account['name'],
            'email' => $account['email'],
            'phone' => $account['phone'],
            'password' => $password,
            'has_password' => true,
            'password_updated_at' => now(),
            'role' => 'teacher',
            'status' => 'rejected',
            'email_verified_at' => now(),
            'email_verification_required_at' => null,
            'terms_accepted_at' => now(),
            'privacy_accepted_at' => now(),
            'policy_version' => config('app.policy_version'),
        ]);

        // Kolom status verifikasi dan penghitung ditulis lewat forceFill karena
        // bukan bagian dari $fillable produksi.
        $user->forceFill([
            'teacher_submission_count' => 1,
            'teacher_rejection_streak' => 1,
            'last_teacher_rejection_at' => now()->subHours((int) $account['rejected_hours_ago']),
            'teacher_resubmitted_at' => null,
        ])->save();

        $documentPaths = $fixtureDocumentPaths((string) $account['slug']);
        foreach ($documentPaths as $path) {
            Storage::disk('local')->put(
                $path,
                str_ends_with($path, '.pdf')
                    ? "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"
                    : "e2e-previous-document-{$account['slug']}"
            );
        }

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'expertise' => $subject->name,
            'public_degree' => 'S.Pd.',
            'teaching_method' => 'hybrid',
            'whatsapp_number' => $account['phone'],
            'identity_document' => $documentPaths['identity_document'],
            'live_selfie' => $documentPaths['live_selfie'],
            'qualification_document' => $documentPaths['qualification_document'],
            'is_accepting_requests' => false,
        ]);

        $profile->forceFill([
            'verification_stage' => 'rejected',
            'verification_notes' => $account['notes'],
            'verified_at' => null,
            'verified_by' => $admin?->id,
        ])->save();

        TeacherSubject::create([
            'teacher_profile_id' => $profile->id,
            'name' => $subject->name,
            'curriculum_subject_id' => $subject->id,
            'levels' => ['SMP'],
            'is_active' => true,
            'is_online' => true,
            'is_offline' => true,
            'is_private_active' => true,
            'is_group_active' => false,
        ]);

        AdminActivityLog::create([
            'actor_id' => $admin?->id,
            'actor_name' => $admin?->name ?? 'Admin E2E',
            'module' => 'tutors',
            'action' => 'tutor.rejected',
            'summary' => 'Menolak verifikasi tutor '.$user->name.'.',
            'target_type' => 'User',
            'target_id' => $user->id,
            'metadata' => [
                'before' => ['status' => 'pending'],
                'after' => ['status' => 'rejected', 'notes' => $account['notes']],
            ],
            'ip_address' => '127.0.0.1',
            'outcome' => 'success',
            'created_at' => now()->subHours((int) $account['rejected_hours_ago']),
        ]);

        $result[] = [
            'email' => $user->email,
            'user_id' => $user->id,
            'name' => $user->name,
            'phone' => $account['phone'],
            'notes' => $account['notes'],
            'rejected_hours_ago' => (int) $account['rejected_hours_ago'],
        ];
    }

    return $result;
});

echo json_encode(['seeded' => $seeded], JSON_PRETTY_PRINT).PHP_EOL;
