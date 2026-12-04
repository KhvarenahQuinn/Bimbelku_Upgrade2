<?php

namespace Tests\Feature;

use App\Models\CurriculumSubject;
use App\Models\PackagePlan;
use App\Models\PaymentSetting;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\CurriculumCatalogSeeder;
use Database\Seeders\StageFiveExperienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StudentRegistrationAndProfileSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_student_registration_persists_map_coordinates_and_normalized_education_level(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/register', [
            'name' => 'Raka Pratama',
            'email' => 'raka.coord@gmail.com',
            'phone' => '081234567891',
            'password' => 'Secret123!',
            'password_confirmation' => 'Secret123!',
            'role' => 'student',
            'date_of_birth' => '2004-06-15',
            'education_level' => 'SMA',
            'grade' => '11',
            'address' => 'Jl. Sudirman No. 12, Jakarta Selatan',
            'latitude' => -6.2087634,
            'longitude' => 106.845599,
            'location_consent' => true,
            'terms_accepted' => true,
            'privacy_accepted' => true,
        ]);

        $response->assertCreated();

        $user = User::query()->where('email', 'raka.coord@gmail.com')->firstOrFail();
        $this->assertSame('SMA', $user->student_education_level);
        $this->assertSame('Kelas 11', $user->grade);
        $this->assertSame('Jl. Sudirman No. 12, Jakarta Selatan', $user->address);
        $this->assertEqualsWithDelta(-6.2087634, (float) $user->latitude, 0.000001);
        $this->assertEqualsWithDelta(106.845599, (float) $user->longitude, 0.000001);
        $this->assertNotNull($user->location_consent_at);
        $this->assertStringContainsString('-6.2087634,106.845599', (string) $user->maps_link);

        Sanctum::actingAs($user);
        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('student_education_level', 'SMA')
            ->assertJsonPath('grade', 'Kelas 11')
            ->assertJsonPath('address', 'Jl. Sudirman No. 12, Jakarta Selatan');
    }

    public function test_student_registration_rejects_unpaired_coordinates_and_invalid_level_grade(): void
    {
        Mail::fake();

        $base = [
            'name' => 'Nadia Putri',
            'email' => 'nadia.invalid@gmail.com',
            'phone' => '081234567892',
            'password' => 'Secret123!',
            'password_confirmation' => 'Secret123!',
            'role' => 'student',
            'date_of_birth' => '2004-06-15',
            'terms_accepted' => true,
            'privacy_accepted' => true,
        ];

        $this->postJson('/api/register', array_merge($base, [
            'latitude' => -6.2,
        ]))->assertUnprocessable()->assertJsonValidationErrors('longitude');

        $this->postJson('/api/register', array_merge($base, [
            'education_level' => 'SD',
            'grade' => 'Kelas 12',
        ]))->assertUnprocessable()->assertJsonValidationErrors('grade');

        $this->postJson('/api/register', array_merge($base, [
            'education_level' => 'Mahasiswa',
            'grade' => null,
        ]))->assertCreated();

        $umumUser = User::query()->where('email', 'nadia.invalid@gmail.com')->firstOrFail();
        $this->assertSame('Umum', $umumUser->student_education_level);
        $this->assertNull($umumUser->grade);
    }

    public function test_authenticated_package_order_backfills_empty_profile_but_preserves_existing_profile(): void
    {
        $this->seed(CurriculumCatalogSeeder::class);
        $this->seed(StageFiveExperienceSeeder::class);
        PaymentSetting::query()->firstOrCreate([], [
            'payment_mode' => 'manual_transfer',
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder' => 'PT BimbelKu',
        ]);

        $plan = PackagePlan::query()->where('slug', 'coba-belajar')->firstOrFail();
        $subject = CurriculumSubject::query()->where('normalized_name', 'matematika')->firstOrFail();
        $schedule = now('Asia/Jakarta')->addDays(3)->setTime(16, 0)->format('Y-m-d H:i:s');
        $weekday = now('Asia/Jakarta')->addDays(3)->dayOfWeekIso;

        // 1. Student with empty profile education_level & empty location gets backfilled atomically
        $emptyStudent = User::factory()->create([
            'role' => 'student',
            'status' => 'active',
            'email_verified_at' => now(),
            'student_education_level' => null,
            'grade' => null,
            'address' => null,
            'latitude' => null,
            'longitude' => null,
        ]);

        Sanctum::actingAs($emptyStudent);
        $firstOrder = $this->withHeader('Idempotency-Key', 'sync-test-order-1')->postJson('/api/student/packages', [
            'package_plan_id' => $plan->id,
            'education_level' => 'SMP',
            'grade' => 'Kelas 8',
            'learning_mode' => 'offline',
            'duration_hours' => 1,
            'address' => 'Jl. Kemang Raya No. 7, Jakarta',
            'latitude' => -6.2607,
            'longitude' => 106.8131,
            'location_consent' => true,
            'subjects' => [[
                'curriculum_subject_id' => $subject->id,
                'learning_goal' => 'Aljabar dasar',
                'weekdays' => [$weekday],
                'schedules' => [$schedule],
            ]],
        ]);
        $this->assertSame(201, $firstOrder->status(), json_encode($firstOrder->json()));

        $emptyStudent->refresh();
        $this->assertSame('SMP', $emptyStudent->student_education_level);
        $this->assertSame('Kelas 8', $emptyStudent->grade);
        $this->assertSame('Jl. Kemang Raya No. 7, Jakarta', $emptyStudent->address);
        $this->assertEqualsWithDelta(-6.2607, (float) $emptyStudent->latitude, 0.0001);
        $this->assertEqualsWithDelta(106.8131, (float) $emptyStudent->longitude, 0.0001);
        $this->assertNotNull($emptyStudent->location_consent_at);

        // 2. Ordering for a sibling with different class & location must NOT overwrite existing profile
        $nextSchedule = now('Asia/Jakarta')->addDays(5)->setTime(16, 0)->format('Y-m-d H:i:s');
        $nextWeekday = now('Asia/Jakarta')->addDays(5)->dayOfWeekIso;

        $this->withHeader('Idempotency-Key', 'sync-test-order-2')->postJson('/api/student/packages', [
            'package_plan_id' => $plan->id,
            'education_level' => 'SD',
            'grade' => 'Kelas 5',
            'learning_mode' => 'offline',
            'duration_hours' => 1,
            'address' => 'Jl. Adik Berbeda No. 99, Bekasi',
            'latitude' => -6.2383,
            'longitude' => 106.9756,
            'location_consent' => true,
            'subjects' => [[
                'curriculum_subject_id' => $subject->id,
                'learning_goal' => 'Pecahan SD',
                'weekdays' => [$nextWeekday],
                'schedules' => [$nextSchedule],
            ]],
        ])->assertCreated();

        $emptyStudent->refresh();
        $this->assertSame('SMP', $emptyStudent->student_education_level);
        $this->assertSame('Kelas 8', $emptyStudent->grade);
        $this->assertSame('Jl. Kemang Raya No. 7, Jakarta', $emptyStudent->address);
        $this->assertEqualsWithDelta(-6.2607, (float) $emptyStudent->latitude, 0.0001);
        $this->assertEqualsWithDelta(106.8131, (float) $emptyStudent->longitude, 0.0001);
    }

    public function test_guest_draft_claim_backfills_empty_profile_and_preserves_existing_profile(): void
    {
        $this->seed(CurriculumCatalogSeeder::class);
        $this->seed(StageFiveExperienceSeeder::class);
        PaymentSetting::query()->firstOrCreate([], [
            'payment_mode' => 'manual_transfer',
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder' => 'PT BimbelKu',
        ]);

        $plan = PackagePlan::query()->where('slug', 'coba-belajar')->firstOrFail();
        $subject = CurriculumSubject::query()->where('normalized_name', 'matematika')->firstOrFail();
        $schedule = now('Asia/Jakarta')->addDays(4)->setTime(16, 0)->format('Y-m-d H:i:s');
        $weekday = now('Asia/Jakarta')->addDays(4)->dayOfWeekIso;

        // Case A: Student with empty profile claims offline guest order -> profile backfilled
        $emptyEmail = 'guest.backfill@gmail.com';
        $draftA = $this->postJson('/api/guest/packages', [
            'name' => 'Budi Santoso',
            'email' => $emptyEmail,
            'phone' => '081299988877',
            'package_plan_id' => $plan->id,
            'education_level' => 'SMA',
            'grade' => 'Kelas 10',
            'learning_mode' => 'offline',
            'duration_hours' => 1,
            'address' => 'Jl. Menteng No. 3, Jakarta Pusat',
            'latitude' => -6.1951,
            'longitude' => 106.8342,
            'location_consent' => true,
            'subjects' => [[
                'curriculum_subject_id' => $subject->id,
                'learning_goal' => 'Trigonometri',
                'weekdays' => [$weekday],
                'schedules' => [$schedule],
            ]],
        ])->assertCreated()->json('code');

        $studentA = User::factory()->create([
            'role' => 'student',
            'status' => 'active',
            'email' => $emptyEmail,
            'email_verified_at' => now(),
            'student_education_level' => null,
            'grade' => null,
            'address' => null,
            'latitude' => null,
            'longitude' => null,
        ]);

        Sanctum::actingAs($studentA);
        $this->postJson("/api/guest/packages/{$draftA}/claim")->assertOk();

        $studentA->refresh();
        $this->assertSame('SMA', $studentA->student_education_level);
        $this->assertSame('Kelas 10', $studentA->grade);
        $this->assertSame('Jl. Menteng No. 3, Jakarta Pusat', $studentA->address);
        $this->assertEqualsWithDelta(-6.1951, (float) $studentA->latitude, 0.0001);
        $this->assertEqualsWithDelta(106.8342, (float) $studentA->longitude, 0.0001);

        // Case B: Student with existing profile class + coords claims different offline guest order -> profile preserved
        auth()->forgetGuards();
        $existingEmail = 'guest.preserve@gmail.com';
        $draftB = $this->postJson('/api/guest/packages', [
            'name' => 'Siti Aminah',
            'email' => $existingEmail,
            'phone' => '081299988866',
            'package_plan_id' => $plan->id,
            'education_level' => 'SD',
            'grade' => 'Kelas 4',
            'learning_mode' => 'offline',
            'duration_hours' => 1,
            'address' => 'Jl. Lokasi Sementara No. 55, Depok',
            'latitude' => -6.4025,
            'longitude' => 106.7942,
            'location_consent' => true,
            'subjects' => [[
                'curriculum_subject_id' => $subject->id,
                'learning_goal' => 'Perkalian',
                'weekdays' => [$weekday],
                'schedules' => [$schedule],
            ]],
        ])->assertCreated()->json('code');

        $studentB = User::factory()->create([
            'role' => 'student',
            'status' => 'active',
            'email' => $existingEmail,
            'email_verified_at' => now(),
            'student_education_level' => 'SMP',
            'grade' => 'Kelas 9',
            'address' => 'Jl. Rumah Tetap No. 10, Jakarta Selatan',
            'latitude' => -6.2800,
            'longitude' => 106.8000,
        ]);

        Sanctum::actingAs($studentB);
        $this->postJson("/api/guest/packages/{$draftB}/claim")->assertOk();

        $studentB->refresh();
        $this->assertSame('SMP', $studentB->student_education_level);
        $this->assertSame('Kelas 9', $studentB->grade);
        $this->assertSame('Jl. Rumah Tetap No. 10, Jakarta Selatan', $studentB->address);
        $this->assertEqualsWithDelta(-6.2800, (float) $studentB->latitude, 0.0001);
        $this->assertEqualsWithDelta(106.8000, (float) $studentB->longitude, 0.0001);
    }
}
