<?php

namespace Tests\Feature;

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
use Tests\TestCase;

class OfflineMatchingBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private const EARTH_RADIUS_KM = 6371.0;

    private const MIDPOINT_STUDENT_LAT = -7.819678;

    private const MIDPOINT_STUDENT_LNG = 110.342169;

    private const RINA_LAT = -7.815825;

    private const RINA_LNG = 110.343608;

    private const BUDI_LAT = -7.700766;

    private const BUDI_LNG = 110.442186;

    protected function setUp(): void
    {
        parent::setUp();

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

    private function pointDueNorthKm(float $lat, float $lng, float $distanceKm): array
    {
        $deltaLatDeg = rad2deg($distanceKm / self::EARTH_RADIUS_KM);

        return [round($lat + $deltaLatDeg, 7), $lng];
    }

    private function haversineRoundedKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);
        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lonDelta / 2) ** 2;

        return round(self::EARTH_RADIUS_KM * 2 * atan2(sqrt($a), sqrt(1 - $a)), 2);
    }

    private function createOfflineTeacher(string $name, float $lat, float $lng, int $maxTravelKm = 12): User
    {
        $teacher = User::factory()->create([
            'name' => $name,
            'role' => 'teacher',
            'status' => 'active',
        ]);

        $profile = TeacherProfile::query()->create([
            'user_id' => $teacher->id,
            'location' => 'Kabupaten Bantul',
            'latitude' => $lat,
            'longitude' => $lng,
            'max_travel_km' => $maxTravelKm,
            'is_accepting_requests' => true,
        ]);
        $profile->forceFill([
            'verified_at' => now()->subDay(),
            'verification_stage' => 'approved',
        ])->save();

        TeacherSubject::query()->create([
            'teacher_profile_id' => $profile->id,
            'name' => 'Matematika',
            'levels' => ['SMA'],
            'is_active' => true,
            'is_online' => true,
            'is_offline' => true,
            'is_private_active' => true,
        ]);

        TeacherAvailability::query()->create([
            'user_id' => $teacher->id,
            'day' => 'Senin',
            'slots' => [],
            'start_time' => '14:00:00',
            'end_time' => '18:00:00',
            'is_active' => true,
        ]);

        return $teacher;
    }

    private function createMidpointOfflineRequest(User $student, int $searchRadiusKm = 12): BookingRequest
    {
        return BookingRequest::query()->create([
            'student_id' => $student->id,
            'subject_name' => 'Matematika',
            'education_level' => 'SMA',
            'grade' => 'Kelas 12',
            'learning_mode' => 'offline',
            'class_type' => 'private',
            'scheduled_date' => '2026-08-17',
            'start_time' => '15:00:00',
            'end_time' => '16:00:00',
            'duration_hours' => 1,
            'address' => 'Titik tengah Bantul - Yogyakarta',
            'latitude' => self::MIDPOINT_STUDENT_LAT,
            'longitude' => self::MIDPOINT_STUDENT_LNG,
            'status' => 'matching',
            'search_radius_km' => $searchRadiusKm,
            'search_started_at' => now(),
            'search_expires_at' => now()->addHours(1),
        ]);
    }

    public function test_midpoint_student_matches_rina_and_excludes_budi(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'Asia/Jakarta'));

        $student = User::factory()->create([
            'name' => 'Murid Titik Tengah',
            'role' => 'student',
            'status' => 'active',
            'latitude' => self::MIDPOINT_STUDENT_LAT,
            'longitude' => self::MIDPOINT_STUDENT_LNG,
        ]);

        $rina = $this->createOfflineTeacher('Rina Kartika, S.Pd.', self::RINA_LAT, self::RINA_LNG, 12);
        $budi = $this->createOfflineTeacher('Budi Santoso', self::BUDI_LAT, self::BUDI_LNG, 12);

        $this->assertEqualsWithDelta(
            0.46,
            $this->haversineRoundedKm(self::MIDPOINT_STUDENT_LAT, self::MIDPOINT_STUDENT_LNG, self::RINA_LAT, self::RINA_LNG),
            0.02
        );
        $this->assertEqualsWithDelta(
            17.21,
            $this->haversineRoundedKm(self::MIDPOINT_STUDENT_LAT, self::MIDPOINT_STUDENT_LNG, self::BUDI_LAT, self::BUDI_LNG),
            0.05
        );

        $request = $this->createMidpointOfflineRequest($student, 12);
        $offer = app(TeacherMatchingService::class)->dispatchNextOffer($request);

        $this->assertNotNull($offer);
        $this->assertSame($rina->id, $offer->teacher_id);
        $this->assertDatabaseMissing('teacher_offers', [
            'booking_request_id' => $request->id,
            'teacher_id' => $budi->id,
        ]);
    }

    public function test_offline_matching_exact_12km_boundary_and_rounding_permutations(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'Asia/Jakarta'));
        $matching = app(TeacherMatchingService::class);

        $cases = [
            // [label, exactKm, shouldMatch]
            ['11.50 km (dekat 12 km)', 11.50, true],
            ['11.99 km', 11.99, true],
            ['12.00 km exact (12 km pas)', 12.00, true],
            // TeacherMatchingService::distanceKm() rounds to 2 decimals before checking `>`:
            // 12.004 rounds to 12.00 (matched), while 12.006 (past 12.005 cliff after 7-dec storage) rounds to 12.01 (excluded).
            ['12.004 km (rounds to 12.00)', 12.004, true],
            ['12.006 km (rounds to 12.01)', 12.006, false],
            ['12.05 km (12 km lebih dikit)', 12.05, false],
        ];

        foreach ($cases as [$label, $km, $shouldMatch]) {
            TeacherOffer::query()->delete();
            BookingRequest::query()->delete();
            TeacherAvailability::query()->delete();
            TeacherSubject::query()->delete();
            TeacherProfile::query()->delete();

            $student = User::factory()->create([
                'role' => 'student',
                'status' => 'active',
                'latitude' => self::MIDPOINT_STUDENT_LAT,
                'longitude' => self::MIDPOINT_STUDENT_LNG,
            ]);

            [$lat, $lng] = $this->pointDueNorthKm(self::MIDPOINT_STUDENT_LAT, self::MIDPOINT_STUDENT_LNG, $km);
            $teacher = $this->createOfflineTeacher("Tutor {$label}", $lat, $lng, 12);
            $request = $this->createMidpointOfflineRequest($student, 12);

            $offer = $matching->dispatchNextOffer($request);

            if ($shouldMatch) {
                $this->assertNotNull($offer, "Expected tutor at {$label} to be MATCHED.");
                $this->assertSame($teacher->id, $offer->teacher_id, "Expected offer for {$label}.");
            } else {
                $this->assertNull($offer, "Expected tutor at {$label} to be EXCLUDED.");
                $this->assertDatabaseMissing('teacher_offers', [
                    'booking_request_id' => $request->id,
                    'teacher_id' => $teacher->id,
                ]);
            }
        }
    }

    public function test_offline_matching_respects_min_of_platform_12km_and_tutor_max_travel_km(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'Asia/Jakarta'));
        $matching = app(TeacherMatchingService::class);

        $student = User::factory()->create([
            'role' => 'student',
            'status' => 'active',
            'latitude' => self::MIDPOINT_STUDENT_LAT,
            'longitude' => self::MIDPOINT_STUDENT_LNG,
        ]);

        // Tutor A is 9.5 km away but limits travel to 8 km -> must be excluded.
        [$nearLat, $nearLng] = $this->pointDueNorthKm(self::MIDPOINT_STUDENT_LAT, self::MIDPOINT_STUDENT_LNG, 9.50);
        $shortRangeTutor = $this->createOfflineTeacher('Tutor Radius 8km', $nearLat, $nearLng, 8);

        // Tutor B is 11.5 km away with 12 km max_travel_km -> must be matched (no stale 10 km ceiling).
        [$farLat, $farLng] = $this->pointDueNorthKm(self::MIDPOINT_STUDENT_LAT, self::MIDPOINT_STUDENT_LNG, 11.50);
        $fullRangeTutor = $this->createOfflineTeacher('Tutor Radius 12km', $farLat, $farLng, 12);

        $request = $this->createMidpointOfflineRequest($student, 12);
        $offer = $matching->dispatchNextOffer($request);

        $this->assertNotNull($offer);
        $this->assertSame($fullRangeTutor->id, $offer->teacher_id);
        $this->assertDatabaseMissing('teacher_offers', [
            'booking_request_id' => $request->id,
            'teacher_id' => $shortRangeTutor->id,
        ]);
    }
}
