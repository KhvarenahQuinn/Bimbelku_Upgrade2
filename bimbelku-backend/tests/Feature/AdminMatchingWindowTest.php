<?php

namespace Tests\Feature;

use App\Models\BookingRequest;
use App\Models\LearningPackage;
use App\Models\MatchingOperationLog;
use App\Models\PackagePlan;
use App\Models\PackageSession;
use App\Models\PackageSubject;
use App\Models\TeacherAvailability;
use App\Models\TeacherOffer;
use App\Models\TeacherProfile;
use App\Models\TeacherSubject;
use App\Models\User;
use App\Services\TeacherMatchingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminMatchingWindowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_admin_detail_uses_the_same_strict_sixty_minute_window_as_the_engine(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-30 10:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $this->makeEligibleTeacher();
        [$package, $subject, $request] = $this->makePackageSearch($student);
        $request->update([
            'search_started_at' => now()->subMinutes(30),
            // Legacy value that used to leak a 24-hour span into the admin view.
            'search_expires_at' => now()->addHours(24),
        ]);

        app(TeacherMatchingService::class)->dispatchNextOffer($request->fresh());

        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/tutor-searches/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.search_window_minutes', 60)
            ->assertJsonPath('data.search_age_seconds', 1800)
            ->assertJsonPath('data.search_expires_at', now()->subMinutes(30)->addHour()->toIso8601String())
            ->assertJsonPath('data.automatic_candidate_count', 1)
            ->assertJsonPath('data.available_candidate_count', 0)
            ->assertJsonPath('data.offer_history.0.id', TeacherOffer::query()->firstOrFail()->id)
            ->assertJsonPath('data.offer_history.0.status', 'pending');

        $this->assertSame('teacher_pending', $request->fresh()->status);
        $this->assertSame('teacher_pending', $subject->fresh()->status);
        $this->assertSame('teacher_pending', $package->fresh()->status);
    }

    public function test_admin_duration_is_capped_at_sixty_minutes_for_legacy_rows(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-30 10:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        [, , $request] = $this->makePackageSearch($student);
        $request->update([
            'search_started_at' => now()->subHours(2),
            'search_expires_at' => now()->addDay(),
        ]);

        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/tutor-searches/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.search_age_seconds', 3600)
            ->assertJsonPath('data.search_age_minutes', 60)
            ->assertJsonPath('data.search_expires_at', now()->subHour()->toIso8601String())
            ->assertJsonPath('data.available_candidate_count', 0)
            ->assertJsonPath('data.automatic_candidate_count', 0);
    }

    public function test_live_sixty_minute_window_is_not_flagged_before_it_expires(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-30 10:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $teacher = $this->makeEligibleTeacher();
        [$package, $subject, $request] = $this->makePackageSearch($student);

        // 56 minutes into the window: the previous wave has lapsed, but the
        // engine can still dispatch another wave for the remaining 4 minutes.
        $request->update([
            'status' => 'teacher_pending',
            'matched_teacher_id' => null,
            'search_started_at' => now()->subMinutes(56),
            'search_expires_at' => now()->addMinutes(4),
            'teacher_response_deadline' => now()->subMinute(),
        ]);
        $subject->update(['status' => 'teacher_pending']);
        $package->update(['status' => 'teacher_pending']);
        TeacherOffer::create([
            'booking_request_id' => $request->id,
            'teacher_id' => $teacher->id,
            'status' => 'pending',
            'offered_at' => now()->subMinutes(20),
            'expires_at' => now()->subMinute(),
        ]);

        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/tutor-searches/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.search_age_seconds', 3360)
            ->assertJsonPath('data.needs_attention', false)
            ->assertJsonPath('data.attention_reason', null);

        $this->getJson('/api/admin/tutor-searches?status=attention')
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('summary.attention', 0);

        // Once the strict window is truly over the same row becomes actionable.
        Carbon::setTestNow(now()->addMinutes(5));

        $this->getJson("/api/admin/tutor-searches/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.needs_attention', true)
            ->assertJsonPath('data.attention_reason', 'Batas jawaban tutor telah terlewati dan perlu disinkronkan.');

        $this->getJson('/api/admin/tutor-searches?status=attention')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('summary.attention', 1);
    }

    public function test_status_transitions_write_audit_logs_and_package_status_together(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-30 10:00:00', 'Asia/Jakarta'));
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $this->makeEligibleTeacher();
        [$package, $subject, $request] = $this->makePackageSearch($student);
        $request->update([
            'search_started_at' => now()->subMinutes(15),
            'search_expires_at' => now()->addDay(),
        ]);

        $matchingService = app(TeacherMatchingService::class);
        $offer = $matchingService->dispatchNextOffer($request->fresh());

        $this->assertNotNull($offer);
        $dispatched = MatchingOperationLog::query()
            ->where('booking_request_id', $request->id)
            ->where('action', 'offers_dispatched')
            ->firstOrFail();
        $this->assertSame('matching', $dispatched->before_state['status']);
        $this->assertSame('teacher_pending', $dispatched->after_state['status']);
        $this->assertSame('teacher_pending', $dispatched->after_state['package_status']);
        $this->assertSame(1, $dispatched->metadata['offer_count']);

        Carbon::setTestNow(now()->addMinutes(46));
        $matchingService->expireOfferAndContinue($offer);

        $this->assertSame('expired', $offer->fresh()->status);
        $this->assertSame('no_teacher', $request->fresh()->status);
        $this->assertSame('no_teacher', $subject->fresh()->status);
        $this->assertSame('no_teacher', $package->fresh()->status);

        $expired = MatchingOperationLog::query()
            ->where('booking_request_id', $request->id)
            ->where('action', 'offer_expired')
            ->firstOrFail();
        $this->assertSame('teacher_pending', $expired->before_state['status']);
        $this->assertSame('matching', $expired->after_state['status']);

        $this->assertDatabaseHas('matching_operation_logs', [
            'booking_request_id' => $request->id,
            'action' => 'matching_exhausted',
        ]);
    }

    public function test_structural_declines_are_excluded_from_manual_eligible_count_and_attention_copy_distinguishes_sent_offers(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-30 10:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $teacher = $this->makeEligibleTeacher();
        [, , $request] = $this->makePackageSearch($student);
        $request->update([
            'status' => 'no_teacher',
            'search_started_at' => now()->subMinutes(10),
        ]);

        Sanctum::actingAs($admin);

        // Zero offers sent (online, active search window) -> "Belum ada tutor online yang cocok..."
        $this->getJson("/api/admin/tutor-searches/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.manual_candidate_count', 1)
            ->assertJsonPath('data.attention_reason', 'Belum ada tutor online yang cocok pada jadwal dan kebutuhan ini.');

        // Offer rejected for structural reason ('schedule') -> excluded from manual_candidate_count (0)
        // and online attention copy never tells admin to expand radius or click unavailable cancel button.
        TeacherOffer::create([
            'booking_request_id' => $request->id,
            'teacher_id' => $teacher->id,
            'status' => 'rejected',
            'offered_at' => now()->subMinutes(8),
            'expires_at' => now()->addMinutes(12),
            'responded_at' => now()->subMinutes(5),
            'rejection_reason' => 'schedule',
        ]);

        $this->getJson("/api/admin/tutor-searches/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.automatic_candidate_count', 1)
            ->assertJsonPath('data.manual_candidate_count', 0)
            ->assertJsonPath(
                'data.attention_reason',
                'Semua penawaran otomatis ditolak atau kedaluwarsa. Admin dapat meninjau riwayat penawaran atau menetapkan tutor manual jika ada kandidat yang layak.'
            );

        $this->getJson("/api/admin/tutor-searches/{$request->id}/candidates")
            ->assertOk()
            ->assertJsonPath('count', 0);

        // Non-structural decline ('personal') remains eligible for manual assignment with consent.
        $personalTeacher = $this->makeEligibleTeacher();
        TeacherOffer::create([
            'booking_request_id' => $request->id,
            'teacher_id' => $personalTeacher->id,
            'status' => 'rejected',
            'offered_at' => now()->subMinutes(6),
            'expires_at' => now()->addMinutes(14),
            'responded_at' => now()->subMinutes(4),
            'rejection_reason' => 'personal',
        ]);

        $this->getJson("/api/admin/tutor-searches/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.manual_candidate_count', 1);
    }

    public function test_operation_log_timestamps_use_jakarta_timezone_and_admin_perspective_copy(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-30 16:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        [, , $request] = $this->makePackageSearch($student);
        $request->update([
            'status' => 'no_teacher',
            'search_started_at' => Carbon::parse('2026-09-30 14:26:00', 'Asia/Jakarta'),
            'search_expires_at' => Carbon::parse('2026-09-30 15:26:00', 'Asia/Jakarta'),
        ]);

        // New log created via Eloquent automatically uses Asia/Jakarta now().
        $newLog = MatchingOperationLog::create([
            'booking_request_id' => $request->id,
            'actor_id' => null,
            'action' => 'offers_dispatched',
            'reason' => 'Mesin pencocokan mengirim penawaran otomatis ke 1 tutor.',
            'metadata' => ['offer_count' => 1],
        ]);

        // Simulate legacy UTC-written rows when search started at 14:26:00 WIB:
        // 07:27:00 UTC (14:27 WIB) and 08:27:00 UTC (15:27 WIB, 5h59m before 14:26).
        $legacyEarlyId = \Illuminate\Support\Facades\DB::table('matching_operation_logs')->insertGetId([
            'booking_request_id' => $request->id,
            'actor_id' => null,
            'action' => 'waiting_for_availability',
            'reason' => 'Belum ada kandidat tutor yang tersedia.',
            'created_at' => '2026-09-30 07:27:00',
        ]);
        $legacyExhaustedId = \Illuminate\Support\Facades\DB::table('matching_operation_logs')->insertGetId([
            'booking_request_id' => $request->id,
            'actor_id' => null,
            'action' => 'matching_exhausted',
            'reason' => 'Batas waktu pencarian tutor telah berakhir. Kamu dapat mengubah jadwal, mencoba pencarian sesuai opsi yang tersedia, atau membatalkan pesanan.',
            'created_at' => '2026-09-30 08:27:00',
        ]);

        Sanctum::actingAs($admin);

        $response = $this->getJson("/api/admin/tutor-searches/{$request->id}")
            ->assertOk();

        $history = collect($response->json('data.operation_history'));
        $serializedNew = $history->firstWhere('id', $newLog->id);
        $serializedEarly = $history->firstWhere('id', $legacyEarlyId);
        $serializedExhausted = $history->firstWhere('id', $legacyExhaustedId);

        $this->assertSame('2026-09-30T16:00:00+07:00', $serializedNew['created_at']);
        $this->assertSame('2026-09-30T14:27:00+07:00', $serializedEarly['created_at']);
        $this->assertSame('2026-09-30T15:27:00+07:00', $serializedExhausted['created_at']);
        $this->assertStringNotContainsString('Kamu', (string) $serializedExhausted['reason']);
        $this->assertStringContainsString('Batas waktu pencarian tutor telah berakhir', (string) $serializedExhausted['reason']);
    }

    public function test_consecutive_identical_waiting_logs_are_deduplicated_and_attention_copy_is_contextual(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-30 10:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        [, , $onlineRequest] = $this->makePackageSearch($student);
        $onlineRequest->update([
            'search_started_at' => now(),
            'search_expires_at' => now()->addHour(),
        ]);

        $matchingService = app(TeacherMatchingService::class);
        $matchingService->dispatchNextOffer($onlineRequest->fresh());
        Carbon::setTestNow(now()->addMinutes(31));
        $matchingService->dispatchNextOffer($onlineRequest->fresh());

        $this->assertSame(
            1,
            $onlineRequest->matchingOperationLogs()->where('action', 'waiting_for_availability')->count()
        );

        // Offline search starts at 3 km -> auto-expands to 5 km (logged),
        // then manual/same-state sweep without radius change does not duplicate.
        [, , $offlineRequest] = $this->makePackageSearch($student);
        $offlineRequest->update([
            'learning_mode' => 'offline',
            'search_radius_km' => 12,
            'search_started_at' => now()->subMinutes(40),
            'search_expires_at' => now()->addMinutes(20),
            'scheduled_date' => '2026-10-01',
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
        ]);
        $matchingService->dispatchNextOffer($offlineRequest->fresh());
        Carbon::setTestNow(now()->addMinutes(31));
        $offlineRequest->update(['next_matching_at' => now()->subMinute()]);
        $matchingService->dispatchNextOffer($offlineRequest->fresh());

        $this->assertSame(
            1,
            $offlineRequest->matchingOperationLogs()->where('action', 'waiting_for_availability')->count()
        );

        Sanctum::actingAs($admin);

        // Online expired search window (before scheduled time) does NOT mention radius expansion or cancel.
        $onlineRequest->update([
            'status' => 'no_teacher',
            'search_started_at' => now()->subHours(2),
            'search_expires_at' => now()->subHour(),
            'scheduled_date' => now()->addDay()->toDateString(),
        ]);
        $onlineAttention = (string) $this->getJson("/api/admin/tutor-searches/{$onlineRequest->id}")
            ->assertOk()
            ->json('data.attention_reason');
        $this->assertStringContainsString('Batas pencarian otomatis berakhir', $onlineAttention);
        $this->assertStringNotContainsString('memperluas', $onlineAttention);
        $this->assertStringNotContainsString('membatalkan', $onlineAttention);

        // Offline search with next radius (3 km -> 5 km) and expired window mentions expanding radius.
        $offlineRequest->update([
            'status' => 'no_teacher',
            'search_radius_km' => 3,
            'search_started_at' => now()->subHours(2),
            'search_expires_at' => now()->subHour(),
            'scheduled_date' => now()->addDay()->toDateString(),
        ]);
        $offlineAttention = (string) $this->getJson("/api/admin/tutor-searches/{$offlineRequest->id}")
            ->assertOk()
            ->json('data.attention_reason');
        $this->assertStringContainsString('memperluas radius pencarian', $offlineAttention);
    }

    private function makeEligibleTeacher(): User
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $profile = tap(TeacherProfile::create([
            'user_id' => $teacher->id,
            'is_accepting_requests' => true,
        ]), fn ($profile) => $profile->forceFill(['verified_at' => now()->subDay()])->save());
        TeacherSubject::create([
            'teacher_profile_id' => $profile->id,
            'name' => 'Matematika',
            'levels' => ['SMA'],
            'is_active' => true,
            'is_online' => true,
            'is_offline' => false,
            'is_private_active' => true,
        ]);
        TeacherAvailability::create([
            'user_id' => $teacher->id,
            'day' => 'Rabu',
            'start_time' => '14:00:00',
            'end_time' => '16:00:00',
            'is_active' => true,
        ]);

        return $teacher;
    }

    private function makePackageSearch(User $student): array
    {
        $plan = PackagePlan::create([
            'name' => 'Paket Uji Jendela Pencarian',
            'slug' => 'uji-jendela-pencarian-'.uniqid(),
            'session_count' => 1,
            'validity_days' => 30,
            'maximum_subjects' => 1,
            'is_active' => false,
        ]);
        $package = LearningPackage::create([
            'student_id' => $student->id,
            'package_plan_id' => $plan->id,
            'package_code' => 'PKG-WINDOW-'.uniqid(),
            'education_level' => 'SMA',
            'grade' => 'Kelas 12',
            'learning_mode' => 'online',
            'duration_hours' => 1,
            'status' => 'matching',
            'total_sessions' => 1,
            'used_sessions' => 0,
            'subtotal_amount' => 50000,
            'discount_amount' => 0,
            'total_amount' => 50000,
        ]);
        $subject = PackageSubject::create([
            'learning_package_id' => $package->id,
            'subject_name' => 'Matematika',
            'allocated_sessions' => 1,
            'unit_price' => 50000,
            'subtotal_amount' => 50000,
            'status' => 'matching',
        ]);
        $start = Carbon::parse('2026-09-30 14:00:00', 'Asia/Jakarta');
        PackageSession::create([
            'package_subject_id' => $subject->id,
            'sequence' => 1,
            'scheduled_start_at' => $start,
            'scheduled_end_at' => $start->copy()->addHour(),
            'status' => 'planned',
        ]);
        $request = BookingRequest::create([
            'student_id' => $student->id,
            'package_subject_id' => $subject->id,
            'subject_name' => 'Matematika',
            'education_level' => 'SMA',
            'grade' => 'Kelas 12',
            'learning_mode' => 'online',
            'class_type' => 'private',
            'scheduled_date' => '2026-09-30',
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
            'duration_hours' => 1,
            'status' => 'matching',
            'search_started_at' => now(),
            'search_expires_at' => now()->addHour(),
        ]);

        return [$package, $subject, $request];
    }
}
