<?php

namespace Tests\Feature;

use App\Models\BookingRequest;
use App\Models\CurriculumChapter;
use App\Models\CurriculumSubject;
use App\Models\LearningPackage;
use App\Models\LearningTimeSlot;
use App\Models\Order;
use App\Models\PackagePlan;
use App\Models\PaymentSetting;
use App\Models\Setting;
use App\Models\TeacherAvailability;
use App\Models\TeacherOffer;
use App\Models\TeacherProfile;
use App\Models\TeacherSubject;
use App\Models\User;
use App\Services\PackageCheckoutService;
use Carbon\Carbon;
use Database\Seeders\CurriculumCatalogSeeder;
use Database\Seeders\StageFiveExperienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OfflinePackageMatchingEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private const EARTH_RADIUS_KM = 6371.0;

    private const TUTOR_LAT = -7.8158250;

    private const TUTOR_LNG = 110.3436080;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurriculumCatalogSeeder::class);
        $this->seed(StageFiveExperienceSeeder::class);

        PaymentSetting::query()->updateOrCreate(['singleton_key' => 1], [
            'merchant_name' => 'BimbelKu Official',
            'bank_name' => 'Bank Pengujian',
            'account_number' => '1234567890',
            'account_name' => 'BimbelKu',
        ]);

        LearningTimeSlot::query()->updateOrCreate(
            ['start_time' => '15:00:00'],
            ['is_active' => true]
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

    /**
     * @return array{0: float, 1: float}
     */
    private function pointDueNorthKm(float $lat, float $lng, float $distanceKm): array
    {
        $deltaLatDeg = rad2deg($distanceKm / self::EARTH_RADIUS_KM);

        return [round($lat + $deltaLatDeg, 7), round($lng, 7)];
    }

    private function createVerifiedOfflineTutor(int $maxTravelKm = 10): array
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
        ]);

        // Leave users.latitude/longitude null so tests prove matching uses teacher_profiles,
        // updated via PATCH /api/teacher/profile/location.
        $teacher = User::factory()->create([
            'name' => 'Rina Kartika, S.Pd.',
            'email' => 'rina.e2e@bimbelku.test',
            'role' => 'teacher',
            'status' => 'active',
            'phone' => '081234567890',
            'latitude' => null,
            'longitude' => null,
        ]);

        $profile = TeacherProfile::query()->create([
            'user_id' => $teacher->id,
            'title' => 'Tutor Matematika Offline',
            'location' => 'Kabupaten Bantul',
            'whatsapp_number' => '081234567890',
            'latitude' => -7.2575000,
            'longitude' => 112.7521000,
            'max_travel_km' => $maxTravelKm,
            'is_accepting_requests' => true,
            'public_profile_enabled' => true,
        ]);
        $profile->forceFill([
            'verified_at' => now()->subDays(5),
            'verified_by' => $admin->id,
            'verification_stage' => 'approved',
        ])->save();

        $subject = CurriculumSubject::query()->where('normalized_name', 'matematika')->firstOrFail();

        TeacherSubject::query()->create([
            'teacher_profile_id' => $profile->id,
            'name' => $subject->name,
            'curriculum_subject_id' => $subject->id,
            'levels' => ['SD', 'SMP', 'SMA', 'Umum'],
            'is_online' => true,
            'is_offline' => true,
            'is_private_active' => true,
            'is_active' => true,
        ]);

        foreach (['Senin', 'Selasa', 'Rabu'] as $day) {
            TeacherAvailability::query()->create([
                'user_id' => $teacher->id,
                'day' => $day,
                'slots' => [],
                'start_time' => '13:00:00',
                'end_time' => '18:00:00',
                'is_active' => true,
            ]);
        }

        Sanctum::actingAs($teacher);
        $this->patchJson('/api/teacher/profile/location', [
            'latitude' => self::TUTOR_LAT,
            'longitude' => self::TUTOR_LNG,
            'maps_link' => sprintf('https://www.google.com/maps?q=%s,%s', self::TUTOR_LAT, self::TUTOR_LNG),
        ])->assertOk();
        auth()->forgetGuards();

        return [$teacher->fresh(), $profile->fresh(), $subject, $admin];
    }

    public function test_cross_city_offline_purchase_within_12km_propagates_coordinates_and_surfaces_offer_and_notification(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-19 09:00:00', 'Asia/Jakarta'));

        [$teacher, $profile, $subject, $admin] = $this->createVerifiedOfflineTutor(maxTravelKm: 10);
        $plan = PackagePlan::query()->where('slug', 'bulanan-dasar')->firstOrFail();
        $chapter = CurriculumChapter::query()
            ->where('curriculum_subject_id', $subject->id)
            ->where('education_level', 'SMP')
            ->where('grade', 'Kelas 7')
            ->where('is_active', true)
            ->firstOrFail();

        // Student profile sits 25 km away, while checkout specifies an override pin 6.5 km
        // away across the Kota Yogyakarta / Bantul border (beyond initial 3 km radius, <= 10 km).
        [$profileLat, $profileLng] = $this->pointDueNorthKm(self::TUTOR_LAT, self::TUTOR_LNG, 25.0);
        [$orderLat, $orderLng] = $this->pointDueNorthKm(self::TUTOR_LAT, self::TUTOR_LNG, 6.5);

        $student = User::factory()->create([
            'name' => 'Siswa Kota Yogya',
            'role' => 'student',
            'status' => 'active',
            'email_verified_at' => now()->subDay(),
            'address' => 'Jl. Kaliurang Km 14, Sleman',
            'latitude' => $profileLat,
            'longitude' => $profileLng,
        ]);

        Sanctum::actingAs($student);
        $createResponse = $this->withHeaders([
            'Idempotency-Key' => 'e2e-offline-cross-city-1',
        ])->postJson('/api/student/packages', [
            'package_plan_id' => $plan->id,
            'education_level' => 'SMP',
            'grade' => 'Kelas 7',
            'learning_mode' => 'offline',
            'address' => 'Jl. Malioboro No. 10, Kota Yogyakarta',
            'latitude' => $orderLat,
            'longitude' => $orderLng,
            'location_consent' => true,
            'duration_hours' => 1,
            'participant_count' => 1,
            'subjects' => [[
                'curriculum_subject_id' => $subject->id,
                'curriculum_chapter_ids' => [$chapter->id],
                'learning_goal' => 'Fokus soal cerita dan persamaan linear.',
                'weekdays' => [1],
                'schedules' => [
                    '2026-09-28 15:00:00',
                    '2026-10-05 15:00:00',
                    '2026-10-12 15:00:00',
                    '2026-10-19 15:00:00',
                ],
            ]],
        ]);
        $this->assertSame(201, $createResponse->status(), $createResponse->getContent());

        $packageId = (int) $createResponse->json('data.id');
        $orderId = (int) $createResponse->json('order.order_id');
        $package = LearningPackage::query()->with('subjects.bookingRequest')->findOrFail($packageId);
        $bookingRequest = $package->subjects->first()->bookingRequest;

        $this->assertNotNull($bookingRequest);
        $this->assertEqualsWithDelta($orderLat, (float) $bookingRequest->latitude, 0.00001);
        $this->assertEqualsWithDelta($orderLng, (float) $bookingRequest->longitude, 0.00001);
        $this->assertSame('Jl. Malioboro No. 10, Kota Yogyakarta', $bookingRequest->address);

        $order = Order::query()->findOrFail($orderId);
        $order->update(['status' => 'submitted']);

        $resultingStatus = app(PackageCheckoutService::class)->activatePaidPackage($order->fresh(), $admin);
        $this->assertSame('teacher_pending', $resultingStatus);

        $bookingRequest->refresh();
        $this->assertSame('teacher_pending', $bookingRequest->status);
        $this->assertSame(8, (int) $bookingRequest->search_radius_km);
        $this->assertEqualsWithDelta($orderLat, (float) $bookingRequest->latitude, 0.00001);
        $this->assertEqualsWithDelta($orderLng, (float) $bookingRequest->longitude, 0.00001);

        $offer = TeacherOffer::query()
            ->where('booking_request_id', $bookingRequest->id)
            ->where('teacher_id', $teacher->id)
            ->firstOrFail();
        $this->assertSame('pending', $offer->status);
        $this->assertTrue($offer->expires_at->isFuture());
        $this->assertEqualsWithDelta(6.5, (float) $offer->distance_km, 0.2);

        auth()->forgetGuards();
        Sanctum::actingAs($teacher);

        $this->getJson('/api/teacher/offers')
            ->assertOk()
            ->assertJsonPath('active_count', 1)
            ->assertJsonPath('data.0.id', $offer->id)
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.booking_request.learning_mode', 'offline')
            ->assertJsonPath('data.0.booking_request.address', null);

        $notifications = $this->getJson('/api/notifications')->assertOk();
        $this->assertGreaterThanOrEqual(1, (int) $notifications->json('unread_count'));
        $offerNotice = collect($notifications->json('notifications'))
            ->firstWhere('target_url', '/guru/permintaan');
        $this->assertNotNull($offerNotice);
        $this->assertFalse((bool) $offerNotice['is_read']);
        $this->assertNotEmpty(
            collect($notifications->json('attention_notifications'))
                ->where('target_url', '/guru/permintaan')
                ->all()
        );

        $this->getJson('/api/teacher/dashboard-v2')
            ->assertOk()
            ->assertJsonPath('priorities.pending_offers', 1);

        // Accepting the multi-session offer must reveal the confirmed address in accepted history
        // and propagate the confirmed order coordinates to sessions 2..4.
        $this->postJson("/api/teacher/offers/{$offer->id}/accept")->assertOk();
        $this->getJson('/api/teacher/offers?scope=history&status=accepted')
            ->assertOk()
            ->assertJsonPath('data.0.booking_request.address', 'Jl. Malioboro No. 10, Kota Yogyakarta');

        $allSessionRequests = BookingRequest::query()
            ->where('package_subject_id', $bookingRequest->package_subject_id)
            ->orderBy('id')
            ->get();
        $this->assertCount(4, $allSessionRequests);
        foreach ($allSessionRequests as $sessionRequest) {
            $this->assertEqualsWithDelta($orderLat, (float) $sessionRequest->latitude, 0.00001);
            $this->assertEqualsWithDelta($orderLng, (float) $sessionRequest->longitude, 0.00001);
            $this->assertSame('Jl. Malioboro No. 10, Kota Yogyakarta', $sessionRequest->address);
        }
    }

    public function test_offline_order_falls_back_to_profile_coordinates_and_reschedule_emits_fresh_unread_notification(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-19 09:00:00', 'Asia/Jakarta'));

        [$teacher, , $subject, $admin] = $this->createVerifiedOfflineTutor(maxTravelKm: 12);
        $plan = PackagePlan::query()->where('slug', 'coba-belajar')->firstOrFail();
        $chapter = CurriculumChapter::query()
            ->where('curriculum_subject_id', $subject->id)
            ->where('education_level', 'SMP')
            ->where('grade', 'Kelas 7')
            ->where('is_active', true)
            ->firstOrFail();

        [$studentLat, $studentLng] = $this->pointDueNorthKm(self::TUTOR_LAT, self::TUTOR_LNG, 4.4);
        $student = User::factory()->create([
            'name' => 'Siswa Profil Offline',
            'role' => 'student',
            'status' => 'active',
            'email_verified_at' => now()->subDay(),
            'address' => 'Jl. Parangtritis Km 4, Bantul',
            'maps_link' => sprintf('https://www.google.com/maps?q=%s,%s', $studentLat, $studentLng),
            'latitude' => $studentLat,
            'longitude' => $studentLng,
        ]);

        Sanctum::actingAs($student);
        $createResponse = $this->withHeaders([
            'Idempotency-Key' => 'e2e-offline-fallback-2',
        ])->postJson('/api/student/packages', [
            'package_plan_id' => $plan->id,
            'education_level' => 'SMP',
            'grade' => 'Kelas 7',
            'learning_mode' => 'offline',
            'location_consent' => true,
            'duration_hours' => 1,
            'participant_count' => 1,
            'subjects' => [[
                'curriculum_subject_id' => $subject->id,
                'curriculum_chapter_ids' => [$chapter->id],
                'learning_goal' => 'Pemahaman konsep bangun datar.',
                'weekdays' => [1],
                'schedules' => ['2026-09-28 15:00:00'],
            ]],
        ]);
        $this->assertSame(201, $createResponse->status(), $createResponse->getContent());

        $package = LearningPackage::query()->with('subjects.bookingRequest')->findOrFail($createResponse->json('data.id'));
        $subjectRow = $package->subjects->first();
        $bookingRequest = $subjectRow->bookingRequest;

        $this->assertEqualsWithDelta($studentLat, (float) $bookingRequest->latitude, 0.00001);
        $this->assertEqualsWithDelta($studentLng, (float) $bookingRequest->longitude, 0.00001);
        $this->assertSame('Jl. Parangtritis Km 4, Bantul', $bookingRequest->address);

        $order = Order::query()->findOrFail($createResponse->json('order.order_id'));
        $order->update(['status' => 'submitted']);
        $this->assertSame('teacher_pending', app(PackageCheckoutService::class)->activatePaidPackage($order->fresh(), $admin));

        $firstOffer = TeacherOffer::query()
            ->where('booking_request_id', $bookingRequest->id)
            ->where('teacher_id', $teacher->id)
            ->firstOrFail();

        // Tutor reads all notifications once, which previously blocked future notifications for reused offer IDs.
        auth()->forgetGuards();
        Sanctum::actingAs($teacher);
        $this->postJson('/api/notifications/read-all')->assertOk();
        $this->getJson('/api/notifications')->assertOk()->assertJsonPath('unread_count', 0);

        // Offer times out and student reschedules, reusing the same TeacherOffer row for a fresh wave.
        Carbon::setTestNow(Carbon::parse('2026-09-19 10:30:00', 'Asia/Jakarta'));
        $this->artisan('bookings:expire')->assertExitCode(0);

        auth()->forgetGuards();
        Sanctum::actingAs($student);
        $this->postJson("/api/student/packages/{$package->id}/reschedule", [
            'subjects' => [[
                'package_subject_id' => $subjectRow->id,
                'schedules' => ['2026-10-05 15:00:00'],
            ]],
        ])->assertOk();

        $reusedOffer = TeacherOffer::query()
            ->where('booking_request_id', $bookingRequest->id)
            ->where('teacher_id', $teacher->id)
            ->firstOrFail();
        $this->assertSame($firstOffer->id, $reusedOffer->id);
        $this->assertSame('pending', $reusedOffer->status);

        auth()->forgetGuards();
        Sanctum::actingAs($teacher);
        $notificationsAfterReschedule = $this->getJson('/api/notifications')->assertOk();
        $this->assertGreaterThanOrEqual(1, (int) $notificationsAfterReschedule->json('unread_count'));
        $this->assertNotEmpty(
            collect($notificationsAfterReschedule->json('attention_notifications'))
                ->where('target_url', '/guru/permintaan')
                ->all()
        );
    }

    public function test_guest_offline_order_claim_and_payment_confirmation_dispatches_offer_within_12km(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-19 09:00:00', 'Asia/Jakarta'));

        [$teacher, , $subject, $admin] = $this->createVerifiedOfflineTutor(maxTravelKm: 12);
        $plan = PackagePlan::query()->where('slug', 'coba-belajar')->firstOrFail();
        $chapter = CurriculumChapter::query()
            ->where('curriculum_subject_id', $subject->id)
            ->where('education_level', 'SMP')
            ->where('grade', 'Kelas 7')
            ->where('is_active', true)
            ->firstOrFail();

        [$guestLat, $guestLng] = $this->pointDueNorthKm(self::TUTOR_LAT, self::TUTOR_LNG, 9.4);

        $draft = $this->postJson('/api/guest/packages', [
            'name' => 'Tamu Yogya Offline',
            'email' => 'tamu.offline@gmail.com',
            'phone' => '081234567891',
            'package_plan_id' => $plan->id,
            'education_level' => 'SMP',
            'grade' => 'Kelas 7',
            'learning_mode' => 'offline',
            'address' => 'Jl. Gejayan No. 5, Sleman',
            'latitude' => $guestLat,
            'longitude' => $guestLng,
            'location_consent' => true,
            'duration_hours' => 1,
            'participant_count' => 1,
            'subjects' => [[
                'curriculum_subject_id' => $subject->id,
                'curriculum_chapter_ids' => [$chapter->id],
                'learning_goal' => 'Persiapan ujian tengah semester.',
                'weekdays' => [1],
                'schedules' => ['2026-09-28 15:00:00'],
            ]],
        ]);
        $this->assertSame(201, $draft->status(), $draft->getContent());

        $student = User::factory()->create([
            'name' => 'Tamu Yogya Offline',
            'email' => 'tamu.offline@gmail.com',
            'role' => 'student',
            'status' => 'active',
            'email_verified_at' => now()->subMinute(),
            'latitude' => null,
            'longitude' => null,
        ]);

        Sanctum::actingAs($student);
        $claimResponse = $this->postJson('/api/guest/packages/'.$draft->json('code').'/claim')->assertOk();

        $package = LearningPackage::query()->with('subjects.bookingRequest')->findOrFail($claimResponse->json('data.id'));
        $bookingRequest = $package->subjects->first()->bookingRequest;
        $this->assertEqualsWithDelta($guestLat, (float) $bookingRequest->latitude, 0.00001);
        $this->assertEqualsWithDelta($guestLng, (float) $bookingRequest->longitude, 0.00001);

        $order = Order::query()->findOrFail($claimResponse->json('order.order_id'));
        $order->update(['status' => 'submitted']);
        $this->assertSame('teacher_pending', app(PackageCheckoutService::class)->activatePaidPackage($order->fresh(), $admin));

        $bookingRequest->refresh();
        $this->assertSame(12, (int) $bookingRequest->search_radius_km);

        auth()->forgetGuards();
        Sanctum::actingAs($teacher);
        $this->getJson('/api/teacher/offers')
            ->assertOk()
            ->assertJsonPath('active_count', 1)
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.booking_request.learning_mode', 'offline');
    }
}
