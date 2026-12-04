<?php

namespace Tests\Feature;

use App\Models\CurriculumSubject;
use App\Models\LearningTimeSlot;
use App\Models\TeacherAvailability;
use App\Models\TeacherProfile;
use App\Models\TeacherSubject;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\CurriculumCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PublicScheduleRecommendationTest extends TestCase
{
    use RefreshDatabase;

    private const EARTH_RADIUS_KM = 6371.0;

    private const STUDENT_LAT = -7.819678;

    private const STUDENT_LNG = 110.342169;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'Asia/Jakarta'));

        foreach ([15, 16, 17, 18] as $hour) {
            LearningTimeSlot::query()->updateOrCreate(
                ['start_time' => sprintf('%02d:00:00', $hour)],
                [
                    'label' => sprintf('%02d.00 WIB', $hour),
                    'sort_order' => $hour,
                    'is_active' => true,
                ]
            );
        }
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

    private function createSubject(): CurriculumSubject
    {
        $this->seed(CurriculumCatalogSeeder::class);

        return CurriculumSubject::query()
            ->where('normalized_name', 'matematika')
            ->firstOrFail();
    }

    private function createMatchingTeacher(
        CurriculumSubject $subject,
        float $lat,
        float $lng,
        int $maxTravelKm = 12,
        array $days = ['Senin'],
        bool $isOffline = true,
        bool $isOnline = true
    ): User {
        $teacher = User::factory()->create([
            'name' => 'Rina Kartika Rahasia',
            'email' => 'rina.secret.'.uniqid().'@example.test',
            'phone' => '081234567899',
            'role' => 'teacher',
            'status' => 'active',
        ]);

        $profile = TeacherProfile::query()->create([
            'user_id' => $teacher->id,
            'location' => 'Jl. Rahasia Tutor No. 99',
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
            'curriculum_subject_id' => $subject->id,
            'name' => $subject->name,
            'levels' => ['SMA'],
            'is_active' => true,
            'is_online' => $isOnline,
            'is_offline' => $isOffline,
            'is_private_active' => true,
        ]);

        foreach ($days as $day) {
            TeacherAvailability::query()->create([
                'user_id' => $teacher->id,
                'day' => $day,
                'slots' => [],
                'start_time' => '15:00:00',
                'end_time' => '19:00:00',
                'is_active' => true,
            ]);
        }

        return $teacher;
    }

    public function test_guest_public_schedule_recommendations_returns_exact_pii_free_contract(): void
    {
        $subject = $this->createSubject();
        [$tutorLat, $tutorLng] = $this->pointDueNorthKm(self::STUDENT_LAT, self::STUDENT_LNG, 5.0);
        $teacher = $this->createMatchingTeacher($subject, $tutorLat, $tutorLng, 12, ['Senin']);

        // 2026-08-17 is Monday (Senin).
        $query = http_build_query([
            'curriculum_subject_id' => $subject->id,
            'education_level' => 'SMA',
            'learning_mode' => 'offline',
            'duration_hours' => 1,
            'schedule_start_date' => '2026-08-17',
            'weekdays' => [1],
            'session_count' => 1,
            'latitude' => self::STUDENT_LAT,
            'longitude' => self::STUDENT_LNG,
        ]);

        $response = $this->getJson('/api/public/schedule-recommendations?'.$query);

        $response
            ->assertOk()
            ->assertJsonStructure([
                'max_radius_km',
                'nearby_tutor_count',
                'slots' => [
                    '*' => ['time', 'availability', 'candidate_count', 'schedules'],
                ],
                'nearest_available_date',
            ])
            ->assertJsonPath('max_radius_km', 12)
            ->assertJsonPath('nearby_tutor_count', 1)
            ->assertJsonPath('nearest_available_date', null);

        $this->assertNotEmpty($response->json('slots'));

        $rawBody = $response->getContent();
        $this->assertStringNotContainsString($teacher->name, $rawBody);
        $this->assertStringNotContainsString($teacher->email, $rawBody);
        $this->assertStringNotContainsString('081234567899', $rawBody);
        $this->assertStringNotContainsString('Jl. Rahasia Tutor', $rawBody);
        $this->assertStringNotContainsString((string) $tutorLat, $rawBody);
        $this->assertStringNotContainsString((string) $tutorLng, $rawBody);
        $this->assertStringNotContainsString('teacher_id', $rawBody);
    }

    public function test_authenticated_student_get_schedule_recommendations_matches_public_contract(): void
    {
        $subject = $this->createSubject();
        [$tutorLat, $tutorLng] = $this->pointDueNorthKm(self::STUDENT_LAT, self::STUDENT_LNG, 4.0);
        $this->createMatchingTeacher($subject, $tutorLat, $tutorLng, 12, ['Senin']);

        $student = User::factory()->create([
            'role' => 'student',
            'status' => 'active',
            'latitude' => self::STUDENT_LAT,
            'longitude' => self::STUDENT_LNG,
        ]);
        Sanctum::actingAs($student);

        $query = http_build_query([
            'curriculum_subject_id' => $subject->id,
            'education_level' => 'SMA',
            'learning_mode' => 'offline',
            'schedule_start_date' => '2026-08-17',
        ]);

        $response = $this->getJson('/api/student/schedule-recommendations?'.$query);

        $response
            ->assertOk()
            ->assertJsonPath('max_radius_km', 12)
            ->assertJsonPath('nearby_tutor_count', 1)
            ->assertJsonPath('nearest_available_date', null);

        $this->assertNotEmpty($response->json('slots'));
        $this->assertStringNotContainsString('Rina Kartika Rahasia', $response->getContent());
    }

    public function test_offline_12km_radius_boundary_and_nearest_available_date(): void
    {
        $subject = $this->createSubject();
        // Place tutor at 11.5 km (inside 12 km platform ceiling, beyond old 10 km assumption)
        // available only on Wednesday (Rabu = 2026-08-19).
        [$tutorLat, $tutorLng] = $this->pointDueNorthKm(self::STUDENT_LAT, self::STUDENT_LNG, 11.50);
        $this->createMatchingTeacher($subject, $tutorLat, $tutorLng, 12, ['Rabu']);

        // 1. Inside 12 km on Wednesday -> nearby_tutor_count = 1, slots non-empty, nearest_available_date = null.
        $insideMatchQuery = http_build_query([
            'curriculum_subject_id' => $subject->id,
            'education_level' => 'SMA',
            'learning_mode' => 'offline',
            'schedule_start_date' => '2026-08-19',
            'latitude' => self::STUDENT_LAT,
            'longitude' => self::STUDENT_LNG,
        ]);

        $this->getJson('/api/public/schedule-recommendations?'.$insideMatchQuery)
            ->assertOk()
            ->assertJsonPath('max_radius_km', 12)
            ->assertJsonPath('nearby_tutor_count', 1)
            ->assertJsonPath('nearest_available_date', null);

        // 2. Inside 12 km on Monday (tutor unavailable on Monday) -> nearby_tutor_count = 1, slots empty, nearest_available_date = 2026-08-19.
        $insideUnavailableDayQuery = http_build_query([
            'curriculum_subject_id' => $subject->id,
            'education_level' => 'SMA',
            'learning_mode' => 'offline',
            'schedule_start_date' => '2026-08-17',
            'latitude' => self::STUDENT_LAT,
            'longitude' => self::STUDENT_LNG,
        ]);

        $this->getJson('/api/public/schedule-recommendations?'.$insideUnavailableDayQuery)
            ->assertOk()
            ->assertJsonPath('max_radius_km', 12)
            ->assertJsonPath('nearby_tutor_count', 1)
            ->assertJsonPath('slots', [])
            ->assertJsonPath('nearest_available_date', '2026-08-19');

        // 3. Outside 12 km (student shifted 1.5 km south -> total distance ~13.0 km > 12 km) -> nearby_tutor_count = 0, slots empty, nearest_available_date = null.
        [$farStudentLat, $farStudentLng] = $this->pointDueNorthKm(self::STUDENT_LAT, self::STUDENT_LNG, -1.50);
        $outsideQuery = http_build_query([
            'curriculum_subject_id' => $subject->id,
            'education_level' => 'SMA',
            'learning_mode' => 'offline',
            'schedule_start_date' => '2026-08-19',
            'latitude' => $farStudentLat,
            'longitude' => $farStudentLng,
        ]);

        $this->getJson('/api/public/schedule-recommendations?'.$outsideQuery)
            ->assertOk()
            ->assertJsonPath('max_radius_km', 12)
            ->assertJsonPath('nearby_tutor_count', 0)
            ->assertJsonPath('slots', [])
            ->assertJsonPath('nearest_available_date', null);
    }

    public function test_online_mode_counts_all_active_subject_matching_tutors_without_coordinates(): void
    {
        $subject = $this->createSubject();
        // Place tutor 50 km away; online mode ignores distance and coordinates.
        [$farLat, $farLng] = $this->pointDueNorthKm(self::STUDENT_LAT, self::STUDENT_LNG, 50.0);
        $this->createMatchingTeacher($subject, $farLat, $farLng, 5, ['Senin'], isOffline: false, isOnline: true);

        $query = http_build_query([
            'curriculum_subject_id' => $subject->id,
            'education_level' => 'SMA',
            'learning_mode' => 'online',
            'schedule_start_date' => '2026-08-17',
        ]);

        $response = $this->getJson('/api/public/schedule-recommendations?'.$query);

        $response
            ->assertOk()
            ->assertJsonPath('max_radius_km', 12)
            ->assertJsonPath('nearby_tutor_count', 1)
            ->assertJsonPath('nearest_available_date', null);

        $this->assertNotEmpty($response->json('slots'));
    }

    public function test_saturday_afternoon_slots_beyond_24h_lead_time_are_returned_while_morning_slots_are_excluded(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-04 14:20:00', 'Asia/Jakarta'));

        foreach (range(8, 20) as $hour) {
            LearningTimeSlot::query()->updateOrCreate(
                ['start_time' => sprintf('%02d:00:00', $hour)],
                [
                    'label' => sprintf('%02d.00 WIB', $hour),
                    'sort_order' => $hour,
                    'is_active' => true,
                ]
            );
        }

        $subject = $this->createSubject();
        [$tutorLat, $tutorLng] = $this->pointDueNorthKm(self::STUDENT_LAT, self::STUDENT_LNG, 5.0);

        // Online-capable tutor available all day Saturday (08:00-21:00).
        $onlineTutor = $this->createMatchingTeacher($subject, $tutorLat, $tutorLng, 12, [], isOffline: false, isOnline: true);
        TeacherAvailability::query()->create([
            'user_id' => $onlineTutor->id,
            'day' => 'Sabtu',
            'slots' => [['start_time' => '08:00', 'end_time' => '21:00']],
            'start_time' => '08:00:00',
            'end_time' => '21:00:00',
            'is_active' => true,
        ]);

        // Offline-only tutor available all day Saturday; must be excluded in online mode.
        $offlineOnlyTutor = $this->createMatchingTeacher($subject, $tutorLat, $tutorLng, 12, [], isOffline: true, isOnline: false);
        TeacherAvailability::query()->create([
            'user_id' => $offlineOnlyTutor->id,
            'day' => 'Sabtu',
            'slots' => [['start_time' => '08:00', 'end_time' => '21:00']],
            'start_time' => '08:00:00',
            'end_time' => '21:00:00',
            'is_active' => true,
        ]);

        $query = http_build_query([
            'curriculum_subject_id' => $subject->id,
            'education_level' => 'SMA',
            'learning_mode' => 'online',
            'duration_hours' => 1,
            'schedule_start_date' => '2026-12-05',
            'current_time' => '17:00',
            'session_count' => 1,
        ]);

        $guestResponse = $this->getJson('/api/public/schedule-recommendations?'.$query);
        $guestResponse
            ->assertOk()
            ->assertJsonPath('weekdays', [6])
            ->assertJsonPath('nearby_tutor_count', 1)
            ->assertJsonPath('nearest_available_date', null);

        $guestSlotTimes = collect($guestResponse->json('slots'))->pluck('time')->all();
        $this->assertContains('17:00', $guestSlotTimes);
        foreach ($guestSlotTimes as $time) {
            $this->assertGreaterThanOrEqual('15:00', $time, "Morning slot {$time} (< 24h) must be excluded");
        }

        $student = User::factory()->create([
            'role' => 'student',
            'status' => 'active',
        ]);
        Sanctum::actingAs($student);

        $studentResponse = $this->getJson('/api/student/schedule-recommendations?'.$query);
        $studentResponse
            ->assertOk()
            ->assertJsonPath('weekdays', [6])
            ->assertJsonPath('nearby_tutor_count', 1)
            ->assertJsonPath('nearest_available_date', null);

        $studentSlotTimes = collect($studentResponse->json('slots'))->pluck('time')->all();
        $this->assertContains('17:00', $studentSlotTimes);
        foreach ($studentSlotTimes as $time) {
            $this->assertGreaterThanOrEqual('15:00', $time, "Morning slot {$time} (< 24h) must be excluded");
        }
    }

    public function test_public_schedule_recommendations_is_rate_limited(): void
    {
        $subject = $this->createSubject();
        RateLimiter::clear('public-schedule-recommendations:ip:127.0.0.1');

        $url = '/api/public/schedule-recommendations?'.http_build_query([
            'curriculum_subject_id' => $subject->id,
            'education_level' => 'SMA',
            'learning_mode' => 'online',
            'schedule_start_date' => '2026-08-17',
        ]);

        for ($attempt = 1; $attempt <= 30; $attempt++) {
            $response = $this->getJson($url);
            $response->assertOk();
            if ($attempt === 1) {
                $response->assertHeader('X-RateLimit-Limit', '30');
            }
        }

        $this->getJson($url)
            ->assertStatus(429)
            ->assertJsonPath('error_code', 'public_schedule_recommendations_rate_limited');
    }
}
