<?php

namespace Tests\Feature;

use App\Models\AdminActivityLog;
use App\Models\CurriculumSubject;
use App\Models\Notification;
use App\Models\TeacherProfile;
use App\Models\TeacherSubject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Alur lamaran ulang tutor yang ditolak (Item #6).
 *
 * Fokus pengujian: tidak ada jalur yang dapat menimpa akun rejected tanpa bukti
 * kepemilikan, batas 3 pengiriman dan cooldown ditegakkan di dalam lock, dan
 * riwayat penolakan tetap utuh di admin_activity_logs.
 */
class TeacherReapplicationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'TutorPassword123!';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config()->set('bimbelku.primary_admin_email', '');
        config()->set('bimbelku.teacher_max_submissions', 3);
        config()->set('bimbelku.teacher_reapplication_cooldown_hours', 24);
        config()->set('bimbelku.teacher_reapplication_min_gap_minutes', 30);
        config()->set('bimbelku.teacher_reapplication_token_minutes', 30);
    }

    // ---------------------------------------------------------------------
    // Pendaftaran publik dan login
    // ---------------------------------------------------------------------

    public function test_public_registration_cannot_take_over_a_rejected_account(): void
    {
        $user = $this->rejectedTutor();
        $originalHash = $user->password;

        $this->postJson('/api/register', $this->registrationPayload($user->email))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $user->refresh();
        $this->assertSame('rejected', $user->status);
        $this->assertSame($originalHash, $user->password);
        $this->assertSame(1, (int) $user->teacher_submission_count);
    }

    public function test_rejected_teacher_login_reports_reapplication_options_without_leaking_on_bad_password(): void
    {
        $user = $this->rejectedTutor();

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertStatus(401)->assertJsonMissingPath('error_code');

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertStatus(403)
            ->assertJsonPath('error_code', 'teacher_rejected')
            ->assertJsonPath('can_reapply', true)
            ->assertJsonPath('submissions_remaining', 2);

        // Login yang gagal tidak boleh mengubah status penolakan menjadi pending.
        $this->assertSame('rejected', $user->fresh()->status);
    }

    // ---------------------------------------------------------------------
    // Pembukaan sesi lamaran
    // ---------------------------------------------------------------------

    public function test_start_requires_correct_password_and_issues_scoped_bearer_token(): void
    {
        $user = $this->rejectedTutor();

        $this->postJson('/api/teacher/reapplication/start', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertStatus(401)->assertJsonPath('message', 'Email atau password salah.');

        $this->assertSame(0, $user->tokens()->count());

        $response = $this->postJson('/api/teacher/reapplication/start', [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertOk();

        $token = $user->tokens()->sole();
        $this->assertStringStartsWith('reapply:', $token->name);
        $this->assertTrue($token->can('teacher:reapply'));
        $this->assertTrue($token->expires_at->lessThanOrEqualTo(now()->addMinutes(30)));
        $this->assertNotEmpty($response->json('reapplication_token'));
        $this->assertCount(0, $response->headers->getCookies());
        $this->assertSame('rejected', $user->fresh()->status);
        $this->assertSame(1, $response->json('reapplication.submission_count'));
        $this->assertSame(2, $response->json('reapplication.submissions_remaining'));
    }

    public function test_start_rejects_ineligible_accounts(): void
    {
        $student = User::factory()->create([
            'role' => 'student',
            'status' => 'active',
            'password' => Hash::make(self::PASSWORD),
        ]);
        $this->postJson('/api/teacher/reapplication/start', [
            'email' => $student->email,
            'password' => self::PASSWORD,
        ])->assertStatus(422)->assertJsonPath('error_code', 'reapplication_unavailable');

        $active = $this->activeTutor();
        $this->postJson('/api/teacher/reapplication/start', [
            'email' => $active->email,
            'password' => self::PASSWORD,
        ])->assertStatus(422)->assertJsonPath('error_code', 'reapplication_unavailable');

        $banned = $this->rejectedTutor(['status' => 'banned']);
        $this->postJson('/api/teacher/reapplication/start', [
            'email' => $banned->email,
            'password' => self::PASSWORD,
        ])->assertStatus(403)->assertJsonPath('error_code', 'account_banned');

        $this->assertSame(0, $banned->tokens()->count());
    }

    public function test_starting_again_revokes_the_previous_reapplication_token(): void
    {
        $user = $this->rejectedTutor();
        $this->startReapplication($user);

        $this->postJson('/api/teacher/reapplication/start', [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertOk();

        $this->assertSame(1, $user->tokens()->count());
    }

    // ---------------------------------------------------------------------
    // Lingkup token
    // ---------------------------------------------------------------------

    public function test_reapplication_token_cannot_reach_regular_or_admin_endpoints(): void
    {
        $user = $this->rejectedTutor();
        $token = $this->startReapplication($user);
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->getJson('/api/user', $headers)->assertStatus(401);
        $this->getJson('/api/teacher/profile', $headers)->assertStatus(401);
        // `active.account` menolak token tutor yang statusnya bukan active.
        $this->getJson('/api/admin/pending-teachers', $headers)->assertStatus(401);
    }

    public function test_normal_session_and_cookie_are_rejected_on_reapplication_endpoints(): void
    {
        $user = $this->rejectedTutor();
        Sanctum::actingAs($user);

        $this->getJson('/api/teacher/reapplication')->assertStatus(401);
    }

    public function test_expired_or_misnamed_tokens_are_rejected(): void
    {
        $user = $this->rejectedTutor();

        $expired = $user->createToken('reapply:documents', ['teacher:reapply'], now()->subMinute());
        $this->getJson('/api/teacher/reapplication', ['Authorization' => 'Bearer '.$expired->plainTextToken])
            ->assertStatus(401);

        $wrongName = $user->createToken('auth:password:standard', ['teacher:reapply'], now()->addMinutes(30));
        $this->getJson('/api/teacher/reapplication', ['Authorization' => 'Bearer '.$wrongName->plainTextToken])
            ->assertStatus(401);
    }

    // ---------------------------------------------------------------------
    // Gerbang batas dan cooldown
    // ---------------------------------------------------------------------

    public function test_cooldown_blocks_resubmission_for_24_hours(): void
    {
        $user = $this->rejectedTutor(['last_teacher_rejection_at' => now()->subHour()]);
        $token = $this->startReapplication($user);

        $response = $this->submitReapplication($user, $token)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'reapplication_cooldown');

        $retryAfter = (int) $response->json('retry_after_seconds');
        $this->assertGreaterThan(22 * 3600, $retryAfter);
        $this->assertLessThanOrEqual(23 * 3600, $retryAfter);
        $this->assertSame('rejected', $user->fresh()->status);
    }

    public function test_minimum_gap_blocks_rapid_resubmission(): void
    {
        $user = $this->rejectedTutor([
            'last_teacher_rejection_at' => now()->subDays(2),
            'teacher_resubmitted_at' => now()->subMinutes(5),
        ]);
        $token = $this->startReapplication($user);

        $this->submitReapplication($user, $token)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'reapplication_too_soon');
    }

    public function test_submission_cap_hard_stops_the_fourth_attempt(): void
    {
        $user = $this->rejectedTutor([
            'last_teacher_rejection_at' => now()->subDays(3),
            'teacher_submission_count' => 3,
        ]);
        $token = $this->startReapplication($user);

        $this->submitReapplication($user, $token)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'reapplication_exhausted');

        $this->assertSame('rejected', $user->fresh()->status);
        $this->assertSame(0, AdminActivityLog::query()->where('action', 'tutor.reapplication_submitted')->count());
        $this->assertSame(0, Notification::query()->where('title', 'Lamaran ulang tutor')->count());
    }

    public function test_submission_requires_step_up_password(): void
    {
        $user = $this->rejectedTutor();
        $token = $this->startReapplication($user);

        $this->submitReapplication($user, $token, ['password' => 'not-the-password'])
            ->assertStatus(401)
            ->assertJsonPath('error_code', 'reapplication_password_mismatch');

        $this->assertSame('rejected', $user->fresh()->status);
        $this->assertSame(0, AdminActivityLog::query()->where('action', 'tutor.reapplication_submitted')->count());
    }

    public function test_all_three_mandatory_documents_are_required(): void
    {
        $user = $this->rejectedTutor();
        $token = $this->startReapplication($user);
        $payload = $this->submissionPayload();

        unset($payload['live_selfie']);

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->post('/api/teacher/reapplication', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('live_selfie');
    }

    // ---------------------------------------------------------------------
    // Pengiriman yang sah
    // ---------------------------------------------------------------------

    public function test_valid_resubmission_resets_stage_and_preserves_audit_history(): void
    {
        $user = $this->rejectedTutor();
        $profile = $user->teacherProfile;
        $oldDocuments = [
            'identity_document' => $profile->identity_document,
            'live_selfie' => $profile->live_selfie,
            'qualification_document' => $profile->qualification_document,
        ];
        foreach ($oldDocuments as $path) {
            Storage::disk('local')->put($path, 'previous');
        }

        // Baris audit penolakan yang sudah ada sebelum lamaran ulang.
        $rejectionLog = AdminActivityLog::create([
            'actor_id' => null,
            'actor_name' => 'Admin Uji',
            'module' => 'tutors',
            'action' => 'tutor.rejected',
            'summary' => 'Menolak verifikasi tutor '.$user->name.'.',
            'target_type' => 'User',
            'target_id' => $user->id,
            'metadata' => ['before' => ['status' => 'pending'], 'after' => ['status' => 'rejected', 'notes' => 'Dokumen tidak terbaca.']],
            'outcome' => 'success',
            'created_at' => now()->subDays(3),
        ]);

        $token = $this->startReapplication($user);

        $this->submitReapplication($user, $token)->assertCreated();

        $user->refresh();
        $profile->refresh();

        $this->assertSame('pending', $user->status);
        $this->assertSame(2, (int) $user->teacher_submission_count);
        $this->assertNotNull($user->teacher_resubmitted_at);
        $this->assertSame('submitted', $profile->verification_stage);
        $this->assertNull($profile->verification_notes);
        $this->assertNull($profile->verified_at);
        $this->assertFalse((bool) $profile->is_accepting_requests);
        $this->assertNotSame($oldDocuments['identity_document'], $profile->identity_document);
        $this->assertNotSame($oldDocuments['live_selfie'], $profile->live_selfie);
        $this->assertNotSame($oldDocuments['qualification_document'], $profile->qualification_document);

        // Dokumen lama tetap tersimpan agar pengajuan pertama tetap dapat diperiksa.
        foreach ($oldDocuments as $path) {
            Storage::disk('local')->assertExists($path);
        }

        $submission = AdminActivityLog::query()->where('action', 'tutor.reapplication_submitted')->sole();
        $this->assertSame($user->id, (int) $submission->target_id);
        $this->assertSame('Dokumen identitas buram.', $submission->metadata['before']['verification_notes']);
        $this->assertSame($oldDocuments['identity_document'], $submission->metadata['before']['documents']['identity_document']);
        $this->assertSame(2, $submission->metadata['submission_count']);

        // Baris audit lama tidak boleh berubah atau terhapus.
        $rejectionLog->refresh();
        $this->assertSame('tutor.rejected', $rejectionLog->action);
        $this->assertSame('Dokumen tidak terbaca.', $rejectionLog->metadata['after']['notes']);

        // Sesi lamaran selesai bersama pengiriman.
        $this->assertSame(0, $user->tokens()->count());
        // TestCase memakai proses PHP yang sama; guard Sanctum menyimpan user
        // yang sudah terautentikasi di memori, jadi guard dibersihkan dulu agar
        // permintaan berikutnya menyerupai request HTTP baru.
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->getJson('/api/teacher/reapplication', ['Authorization' => 'Bearer '.$token])->assertStatus(401);

        // Admin mendapat satu entri antrean baru, tutor mendapat konfirmasi.
        $this->assertSame(1, Notification::query()->where('title', 'Lamaran ulang terkirim')->where('user_id', $user->id)->count());
    }

    public function test_resubmission_updates_subject_and_notifies_admins(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $otherSubject = CurriculumSubject::create([
            'name' => 'Fisika',
            'normalized_name' => 'fisika',
            'group_name' => 'Wajib',
            'education_levels' => ['SMA'],
            'is_active' => true,
        ]);
        $user = $this->rejectedTutor();
        $token = $this->startReapplication($user);

        $this->submitReapplication($user, $token, [
            'expertise' => $otherSubject->name,
            'levels' => ['SMA'],
            'teaching_method' => 'online',
        ])->assertCreated();

        $subject = TeacherSubject::query()->where('teacher_profile_id', $user->teacherProfile->id)->sole();
        $this->assertSame('Fisika', $subject->name);
        $this->assertSame(['SMA'], $subject->levels);
        $this->assertTrue((bool) $subject->is_online);
        $this->assertFalse((bool) $subject->is_offline);

        $this->assertSame(
            1,
            Notification::query()->where('user_id', $admin->id)->where('title', 'Lamaran ulang tutor')->count()
        );
    }

    public function test_second_rejection_accumulates_history_and_resets_cooldown(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $user = $this->rejectedTutor(['last_teacher_rejection_at' => now()->subDays(3)]);
        $token = $this->startReapplication($user);
        $this->submitReapplication($user, $token)->assertCreated();

        // Admin menolak lagi melalui pipeline normal.
        $profile = $user->teacherProfile;
        $profile->forceFill(['verification_stage' => 'whatsapp_passed'])->save();
        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/verify-teacher', [
            'user_id' => $user->id,
            'status' => 'rejected',
            'notes' => 'Hasil tes WhatsApp belum memenuhi standar.',
        ])->assertOk();

        $user->refresh();
        $this->assertSame('rejected', $user->status);
        $this->assertSame(2, (int) $user->teacher_rejection_streak);
        $this->assertNotNull($user->last_teacher_rejection_at);
        $this->assertSame(2, (int) $user->teacher_submission_count);

        $history = $this->getJson('/api/admin/history-teachers')->assertOk()->json();
        $entry = collect($history)->firstWhere('id', $user->id);
        $this->assertSame(2, $entry['submission_count']);
        $this->assertSame(2, $entry['rejection_count']);
        $this->assertFalse($entry['can_reapply']);
        $this->assertNotNull($entry['reapply_available_at']);
        $this->assertSame('Hasil tes WhatsApp belum memenuhi standar.', $entry['rejection_reason']);
        $this->assertSame(
            ['tutor.rejected', 'tutor.reapplication_submitted'],
            array_slice(array_column($entry['reapplication_history'], 'action'), 0, 2)
        );
    }

    public function test_pending_reapplication_keeps_rejection_reason_visible_in_admin_queue(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $user = $this->rejectedTutor();
        // Penolakan selalu meninggalkan baris audit; alasan itulah yang dibaca
        // kembali admin setelah kolom verification_notes dibersihkan.
        AdminActivityLog::create([
            'actor_id' => $admin->id,
            'actor_name' => $admin->name,
            'module' => 'tutors',
            'action' => 'tutor.rejected',
            'summary' => 'Menolak verifikasi tutor '.$user->name.'.',
            'target_type' => 'User',
            'target_id' => $user->id,
            'metadata' => ['before' => ['status' => 'pending'], 'after' => ['status' => 'rejected', 'notes' => 'Dokumen identitas buram.']],
            'outcome' => 'success',
            'created_at' => now()->subDays(3),
        ]);
        $token = $this->startReapplication($user);
        $this->submitReapplication($user, $token)->assertCreated();

        Sanctum::actingAs($admin);

        $entry = collect($this->getJson('/api/admin/pending-teachers')->assertOk()->json())
            ->firstWhere('id', $user->id);

        $this->assertSame('submitted', $entry['verification_stage']);
        $this->assertNull($entry['verification_notes']);
        $this->assertSame('Dokumen identitas buram.', $entry['rejection_reason']);
    }

    // ---------------------------------------------------------------------
    // Helper
    // ---------------------------------------------------------------------

    private function rejectedTutor(array $overrides = []): User
    {
        $subject = CurriculumSubject::query()->firstOrCreate(
            ['normalized_name' => 'matematika'],
            [
                'name' => 'Matematika',
                'group_name' => 'Wajib',
                'education_levels' => ['SMP', 'SMA'],
                'is_active' => true,
            ]
        );

        $user = User::factory()->create(array_merge([
            'role' => 'teacher',
            'status' => 'rejected',
            'password' => Hash::make(self::PASSWORD),
            'email_verified_at' => now(),
            'teacher_rejection_streak' => 1,
            'last_teacher_rejection_at' => now()->subDays(3),
            'teacher_submission_count' => 1,
        ], $overrides));

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'expertise' => $subject->name,
            'public_degree' => 'S.Pd.',
            'teaching_method' => 'hybrid',
            'whatsapp_number' => '081234567890',
            'identity_document' => 'teacher_identity/old-identity.pdf',
            'live_selfie' => 'teacher_selfies/old-selfie.jpg',
            'qualification_document' => 'teacher_qualifications/old-degree.pdf',
            'is_accepting_requests' => false,
        ]);

        // verification_stage/verification_notes bukan kolom fillable; produksi
        // menulisnya lewat forceFill() di AdminController.
        $profile->forceFill([
            'verification_stage' => 'rejected',
            'verification_notes' => 'Dokumen identitas buram.',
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

        return $user->fresh();
    }

    private function activeTutor(): User
    {
        $user = User::factory()->create([
            'role' => 'teacher',
            'status' => 'active',
            'password' => Hash::make(self::PASSWORD),
        ]);
        TeacherProfile::create([
            'user_id' => $user->id,
            'expertise' => 'Matematika',
            'public_degree' => 'S.Pd.',
            'teaching_method' => 'hybrid',
        ])->forceFill([
            'verified_at' => now(),
            'verification_stage' => 'approved',
        ])->save();

        return $user->fresh();
    }

    private function startReapplication(User $user): string
    {
        $response = $this->postJson('/api/teacher/reapplication/start', [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertOk();

        return (string) $response->json('reapplication_token');
    }

    private function submissionPayload(array $overrides = []): array
    {
        return array_merge([
            'password' => self::PASSWORD,
            'expertise' => 'Matematika',
            'public_degree' => 'S.Pd.',
            'levels' => ['SMP'],
            'teaching_method' => 'hybrid',
            'linkedin' => 'https://linkedin.com/in/tutor-uji',
            'address' => 'Jl. Uji No. 1',
            'bio' => 'Tutor matematika dengan pengalaman lima tahun.',
            'identity_document' => $this->fakePdf('ktp.pdf'),
            'live_selfie' => $this->fakeJpeg('selfie.jpg'),
            'qualification_document' => $this->fakePdf('ijazah.pdf'),
        ], $overrides);
    }

    /**
     * UploadSecurityService memeriksa isi berkas sungguhan (magic bytes, MIME,
     * dan PDF aktif), jadi fixture harus berupa PDF/JPEG yang benar-benar valid.
     */
    private function fakePdf(string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'reapply-pdf').'.pdf';
        file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 0/Kids[]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    private function fakeJpeg(string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'reapply-jpg').'.jpg';
        $image = imagecreatetruecolor(240, 240);
        imagefill($image, 0, 0, imagecolorallocate($image, 120, 160, 200));
        imagejpeg($image, $path, 85);
        imagedestroy($image);

        return new UploadedFile($path, $name, 'image/jpeg', null, true);
    }

    private function submitReapplication(User $user, string $token, array $overrides = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->post('/api/teacher/reapplication', $this->submissionPayload($overrides));
    }

    private function registrationPayload(string $email): array
    {
        return [
            'name' => 'Tutor Baru',
            'email' => $email,
            'phone' => '081234567891',
            'password' => 'AnotherPassword123!',
            'password_confirmation' => 'AnotherPassword123!',
            'role' => 'teacher',
            'terms_accepted' => '1',
            'privacy_accepted' => '1',
            'expertise' => 'Matematika',
            'public_degree' => 'S.Pd.',
            'levels' => ['SMP'],
            'teaching_method' => 'hybrid',
        ];
    }
}
