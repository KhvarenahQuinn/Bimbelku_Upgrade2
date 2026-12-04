<?php

namespace Tests\Feature;

use App\Jobs\SendTeacherOfferEmailJob;
use App\Mail\TeacherOfferMail;
use App\Models\BookingRequest;
use App\Models\Setting;
use App\Models\TeacherAvailability;
use App\Models\TeacherOffer;
use App\Models\TeacherProfile;
use App\Models\TeacherSubject;
use App\Models\User;
use App\Services\TeacherMatchingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TeacherOfferEmailNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::query()->updateOrCreate(
            ['key' => 'teacher_response_online_minutes'],
            ['value' => '60']
        );
        Setting::query()->updateOrCreate(
            ['key' => 'teacher_response_offline_minutes'],
            ['value' => '60']
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_kill_switch_disabled_by_default_sends_zero_emails(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'Asia/Jakarta'));

        $this->assertFalse(config('services.tutor_offer_email.enabled'));

        $student = $this->makeStudent();
        $this->makeEligibleTeacher(online: false, offline: true, verified: true);
        $bookingRequest = $this->makeRequest($student, 'offline');

        $offer = app(TeacherMatchingService::class)->dispatchNextOffer($bookingRequest);

        $this->assertNotNull($offer);
        Mail::assertNothingSent();

        // Even if a job was already queued before the kill switch was flipped off,
        // worker-side handle() must still abort silently.
        (new SendTeacherOfferEmailJob($offer->id, $offer->offered_at->timestamp, $offer->expires_at->timestamp))->handle();
        Mail::assertNothingSent();
    }

    public function test_enabled_kill_switch_sends_pii_safe_wib_email_to_verified_tutor(): void
    {
        Mail::fake();
        config(['services.tutor_offer_email.enabled' => true]);
        Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'Asia/Jakarta'));

        $student = $this->makeStudent();
        $teacher = $this->makeEligibleTeacher(online: false, offline: true, verified: true);
        $bookingRequest = $this->makeRequest($student, 'offline');

        $offer = app(TeacherMatchingService::class)->dispatchNextOffer($bookingRequest);

        $this->assertNotNull($offer);
        Mail::assertSent(TeacherOfferMail::class, 1);

        Mail::assertSent(TeacherOfferMail::class, function (TeacherOfferMail $mail) use ($teacher, $student, $bookingRequest) {
            $html = $mail->render();
            $text = view('emails.teacher_offer_text', $mail->content()->with)->render();

            $this->assertTrue($mail->hasTo($teacher->email));
            $this->assertStringContainsString('Matematika', $html);
            $this->assertStringContainsString('SMA', $html);
            $this->assertStringContainsString('Kelas 12', $html);
            $this->assertStringContainsString('Offline', $html);
            $this->assertStringContainsString('WIB', $html);
            $this->assertStringContainsString('15:00', $html);
            $this->assertStringContainsString('/guru/permintaan', $html);

            // Strict PII redaction assertions across both HTML and plain-text views.
            foreach ([$html, $text] as $body) {
                $this->assertStringNotContainsString($student->phone, $body);
                $this->assertStringNotContainsString($student->email, $body);
                $this->assertStringNotContainsString($student->name, $body);
                $this->assertStringNotContainsString($bookingRequest->address, $body);
                $this->assertStringNotContainsString($bookingRequest->maps_link, $body);
                $this->assertStringNotContainsString('-7.79558', $body);
                $this->assertStringNotContainsString('110.36949', $body);
            }

            return true;
        });

        $offer->refresh();
        $this->assertNotNull($offer->email_claimed_at);
        $this->assertNotNull($offer->email_sent_at);
    }

    public function test_unverified_tutor_email_is_skipped(): void
    {
        Mail::fake();
        config(['services.tutor_offer_email.enabled' => true]);
        Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'Asia/Jakarta'));

        $student = $this->makeStudent();
        $this->makeEligibleTeacher(online: true, offline: false, verified: false);
        $bookingRequest = $this->makeRequest($student, 'online');

        $offer = app(TeacherMatchingService::class)->dispatchNextOffer($bookingRequest);

        $this->assertNotNull($offer);
        Mail::assertNothingSent();
        $this->assertNull($offer->fresh()->email_sent_at);
    }

    public function test_stale_offers_send_zero_emails_and_job_is_idempotent(): void
    {
        Mail::fake();
        config(['services.tutor_offer_email.enabled' => true]);
        Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'Asia/Jakarta'));

        $student = $this->makeStudent();
        $teacher = $this->makeEligibleTeacher(online: true, offline: false, verified: true);
        $bookingRequest = $this->makeRequest($student, 'online');

        foreach (['accepted', 'declined', 'rejected', 'expired'] as $terminalStatus) {
            $staleOffer = TeacherOffer::create([
                'booking_request_id' => $bookingRequest->id,
                'teacher_id' => $teacher->id,
                'status' => $terminalStatus,
                'offered_at' => now(),
                'expires_at' => now()->addMinutes(30),
            ]);

            $job = new SendTeacherOfferEmailJob(
                $staleOffer->id,
                $staleOffer->offered_at->timestamp,
                $staleOffer->expires_at->timestamp,
            );
            $this->assertSame($staleOffer->expires_at->timestamp, Carbon::instance($job->retryUntil())->timestamp);
            $job->handle();

            $staleOffer->delete();
        }

        // Pending offer whose expires_at is already in the past must also be skipped.
        $pastOffer = TeacherOffer::create([
            'booking_request_id' => $bookingRequest->id,
            'teacher_id' => $teacher->id,
            'status' => 'pending',
            'offered_at' => now()->subMinutes(40),
            'expires_at' => now()->subMinute(),
        ]);
        (new SendTeacherOfferEmailJob($pastOffer->id, $pastOffer->offered_at->timestamp, $pastOffer->expires_at->timestamp))->handle();
        $pastOffer->delete();

        Mail::assertNothingSent();

        // Active pending offer: first execution sends 1 email, duplicate execution is idempotent.
        $activeOffer = TeacherOffer::create([
            'booking_request_id' => $bookingRequest->id,
            'teacher_id' => $teacher->id,
            'status' => 'pending',
            'offered_at' => now(),
            'expires_at' => now()->addMinutes(30),
        ]);

        $waveOneOfferedAt = $activeOffer->offered_at->timestamp;
        $waveOneJob = new SendTeacherOfferEmailJob($activeOffer->id, $waveOneOfferedAt, $activeOffer->expires_at->timestamp);
        $waveOneJob->handle();
        $waveOneJob->handle();

        Mail::assertSent(TeacherOfferMail::class, 1);

        // Simulate a retry wave reusing the same TeacherOffer row: stale wave-1 job
        // must be rejected, while wave-2 job sends a fresh email.
        Carbon::setTestNow(now()->addMinutes(40));
        $activeOffer->update([
            'status' => 'pending',
            'offered_at' => now(),
            'expires_at' => now()->addMinutes(30),
            'email_claimed_at' => null,
            'email_sent_at' => null,
        ]);

        $waveOneJob->handle();
        Mail::assertSent(TeacherOfferMail::class, 1);

        $waveTwoJob = new SendTeacherOfferEmailJob(
            $activeOffer->id,
            $activeOffer->fresh()->offered_at->timestamp,
            $activeOffer->fresh()->expires_at->timestamp,
        );
        $waveTwoJob->handle();
        Mail::assertSent(TeacherOfferMail::class, 2);
    }

    private function makeStudent(): User
    {
        return User::factory()->create([
            'name' => 'Siswa Rahasia PII',
            'email' => 'siswa.rahasia.pii@example.test',
            'phone' => '081299887766',
            'role' => 'student',
            'status' => 'active',
        ]);
    }

    private function makeEligibleTeacher(bool $online, bool $offline, bool $verified): User
    {
        $teacher = User::factory()->create([
            'role' => 'teacher',
            'status' => 'active',
            'email_verified_at' => $verified ? now()->subDay() : null,
        ]);

        $profile = tap(TeacherProfile::create([
            'user_id' => $teacher->id,
            'latitude' => -7.795580,
            'longitude' => 110.369490,
            'max_travel_km' => 12,
            'is_accepting_requests' => true,
        ]), fn ($profile) => $profile->forceFill(['verified_at' => now()->subDay()])->save());

        TeacherSubject::create([
            'teacher_profile_id' => $profile->id,
            'name' => 'Matematika',
            'levels' => ['SMA'],
            'is_active' => true,
            'is_online' => $online,
            'is_offline' => $offline,
            'is_private_active' => true,
        ]);

        TeacherAvailability::create([
            'user_id' => $teacher->id,
            'day' => 'Senin',
            'slots' => [],
            'start_time' => '14:00:00',
            'end_time' => '18:00:00',
            'is_active' => true,
        ]);

        return $teacher;
    }

    private function makeRequest(User $student, string $mode): BookingRequest
    {
        return BookingRequest::create([
            'student_id' => $student->id,
            'subject_name' => 'Matematika',
            'education_level' => 'SMA',
            'grade' => 'Kelas 12',
            'learning_mode' => $mode,
            'class_type' => 'private',
            'scheduled_date' => '2026-08-17',
            'start_time' => '15:00:00',
            'end_time' => '16:00:00',
            'duration_hours' => 1,
            'address' => $mode === 'offline' ? 'Jl. Malioboro No. 99B RT 04 RW 02, Yogyakarta' : null,
            'maps_link' => $mode === 'offline' ? 'https://maps.google.com/?q=-7.79558,110.36949' : null,
            'latitude' => $mode === 'offline' ? -7.795580 : null,
            'longitude' => $mode === 'offline' ? 110.369490 : null,
            'status' => 'matching',
            'search_radius_km' => $mode === 'offline' ? 3 : null,
            'search_started_at' => now(),
            'search_expires_at' => now()->addHours(48),
        ]);
    }
}
