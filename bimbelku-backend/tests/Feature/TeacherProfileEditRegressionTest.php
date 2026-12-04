<?php

namespace Tests\Feature;

use App\Models\HourlyRate;
use App\Models\TeacherAvailability;
use App\Models\TeacherProfile;
use App\Models\TeacherSubject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TeacherProfileEditRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function createVerifiedMerantauTutor(string $email = 'siti.aminah.test@bimbelku.com'): array
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
        ]);

        $tutor = User::factory()->create([
            'name' => 'Dr. Siti Aminah, S.Pd., M.Pd.',
            'email' => $email,
            'role' => 'teacher',
            'status' => 'active',
            'phone' => '081234567899',
            'address' => 'Jl. Raya Darmo No. 88, Wonokromo, Surabaya',
        ]);

        $verifiedAt = now()->subDays(10)->startOfSecond();
        $directoryApprovedAt = now()->subDays(8)->startOfSecond();

        $profile = TeacherProfile::query()->create([
            'user_id' => $tutor->id,
            'title' => 'Tutor Matematika & IPA',
            'location' => 'Kabupaten Bantul',
            'experience' => '6 tahun',
            'bio' => 'Pengajar matematika dan fisika untuk SMP & SMA.',
            'whatsapp_number' => '081234567899',
            'latitude' => -7.8158250,
            'longitude' => 110.3436080,
            'max_travel_km' => 10,
            'is_accepting_requests' => true,
            'public_profile_enabled' => true,
            'public_degree' => 'S3 Pendidikan Matematika',
        ]);

        $profile->forceFill([
            'verified_at' => $verifiedAt,
            'verified_by' => $admin->id,
            'verification_stage' => 'approved',
            'public_directory_approved_at' => $directoryApprovedAt,
        ])->save();

        $token = $tutor->createToken('verified-tutor-regression')->plainTextToken;

        return [$tutor, $profile->fresh(), $token, $verifiedAt, $directoryApprovedAt, $admin];
    }

    public function test_moving_map_pin_via_patch_stays_active_and_authenticated(): void
    {
        [$tutor, $profile, $token, $verifiedAt, $directoryApprovedAt, $admin] = $this->createVerifiedMerantauTutor();

        $this->withToken($token)
            ->patchJson('/api/teacher/profile/location', [
                'latitude' => -7.8211234,
                'longitude' => 110.3519876,
                'maps_link' => 'https://www.google.com/maps?q=-7.8211234,110.3519876',
            ])
            ->assertOk()
            ->assertJsonPath('reverification_required', false)
            ->assertJsonPath('data.coordinates_changed', true);

        $tutor->refresh();
        $profile->refresh();

        $this->assertSame('active', $tutor->status);
        $this->assertSame('Dr. Siti Aminah, S.Pd., M.Pd.', $tutor->name);
        $this->assertSame('Jl. Raya Darmo No. 88, Wonokromo, Surabaya', $tutor->address);
        $this->assertEqualsWithDelta(-7.8211234, (float) $profile->latitude, 0.000001);
        $this->assertEqualsWithDelta(110.3519876, (float) $profile->longitude, 0.000001);
        $this->assertTrue($profile->verified_at->equalTo($verifiedAt));
        $this->assertSame($admin->id, $profile->verified_by);
        $this->assertSame('approved', $profile->verification_stage);
        $this->assertTrue($profile->public_directory_approved_at->equalTo($directoryApprovedAt));
        $this->assertSame(1, $tutor->tokens()->count());

        $this->withToken($token)->getJson('/api/teacher/profile')->assertOk();
    }

    public function test_updating_osm_domicile_ktp_address_typo_and_operational_fields_stays_active_and_hides_ktp_address_publicly(): void
    {
        [$tutor, $profile, $token, $verifiedAt, , $admin] = $this->createVerifiedMerantauTutor();

        $this->withToken($token)
            ->postJson('/api/teacher/profile', [
                'name' => 'Dr. Siti Aminah, S.Pd., M.Pd.',
                'location' => 'Kota Yogyakarta',
                'address' => 'Jl. Raya Darmo No. 88, RT 02/RW 04, Wonokromo, Surabaya',
                'title' => 'Tutor Olimpiade Matematika & Fisika',
                'experience' => '7 tahun',
                'bio' => 'Mengajar tatap muka area Bantul & Yogyakarta serta online.',
                'whatsapp_number' => '081234567899',
                'latitude' => -7.7955800,
                'longitude' => 110.3694900,
                'max_travel_km' => 12,
                'is_accepting_requests' => true,
                'public_profile_enabled' => true,
                'public_degree' => 'Dr. Pendidikan Matematika',
            ])
            ->assertOk()
            ->assertJsonPath('reverification_required', false);

        $tutor->refresh();
        $profile->refresh();

        $this->assertSame('active', $tutor->status);
        $this->assertSame('Kota Yogyakarta', $profile->location);
        $this->assertSame('Jl. Raya Darmo No. 88, RT 02/RW 04, Wonokromo, Surabaya', $tutor->address);
        $this->assertSame('Tutor Olimpiade Matematika & Fisika', $profile->title);
        $this->assertSame('7 tahun', $profile->experience);
        $this->assertTrue($profile->verified_at->equalTo($verifiedAt));
        $this->assertSame($admin->id, $profile->verified_by);
        $this->assertSame(1, $tutor->tokens()->count());

        // Reloading /api/teacher/profile with comma/period academic title & re-saving stays active.
        $loaded = $this->withToken($token)->getJson('/api/teacher/profile')->assertOk();
        $loadedName = (string) $loaded->json('user.name');
        $this->assertSame('Dr. Siti Aminah, S.Pd., M.Pd.', $loadedName);

        $this->withToken($token)
            ->postJson('/api/teacher/profile', [
                'name' => $loadedName,
                'location' => 'Kabupaten Bantul',
                'address' => 'Jl. Raya Darmo No. 88, RT 02/RW 04, Wonokromo, Surabaya',
                'whatsapp_number' => '081234567899',
            ])
            ->assertOk()
            ->assertJsonPath('reverification_required', false);

        $this->assertSame('active', $tutor->fresh()->status);

        // Public teacher directory endpoint must NEVER leak private KTP address.
        $publicResponse = $this->getJson('/api/public/teachers');
        if ($publicResponse->status() === 200) {
            $this->assertStringNotContainsString('Jl. Raya Darmo', $publicResponse->getContent());
        }
    }

    public function test_changing_legal_name_triggers_reverification(): void
    {
        [$tutor, $profile, $token] = $this->createVerifiedMerantauTutor();

        $subject = TeacherSubject::query()->create([
            'teacher_profile_id' => $profile->id,
            'name' => 'Matematika',
            'levels' => ['SMP', 'SMA'],
            'is_online' => true,
            'is_offline' => true,
            'is_private_active' => true,
            'is_group_active' => true,
            'is_active' => true,
        ]);

        $rate = HourlyRate::query()->create([
            'subject_name' => 'Matematika',
            'education_level' => 'SMP',
            'class_type' => 'private',
            'learning_mode' => 'offline',
            'amount' => 85000,
            'is_active' => true,
        ]);

        $mondaySchedule = TeacherAvailability::query()->create([
            'user_id' => $tutor->id,
            'day' => 'Senin',
            'slots' => ['09:00', '10:00'],
            'is_active' => true,
        ]);

        $wednesdaySchedule = TeacherAvailability::query()->create([
            'user_id' => $tutor->id,
            'day' => 'Rabu',
            'slots' => ['14:00', '15:00'],
            'is_active' => true,
        ]);

        $this->withToken($token)
            ->postJson('/api/teacher/profile', [
                'name' => 'Dr. Siti Aminah Pratama, M.Pd.',
                'whatsapp_number' => '081234567899',
            ])
            ->assertOk()
            ->assertJsonPath('reverification_required', true);

        $tutor->refresh();
        $profile->refresh();

        $this->assertSame('pending', $tutor->status);
        $this->assertSame('Dr. Siti Aminah Pratama, M.Pd.', $tutor->name);
        $this->assertNull($profile->verified_at);
        $this->assertSame(0, $tutor->tokens()->count());

        // Existing operational profile data, coordinates, city, bio, subjects, rates, and weekly schedule must remain intact.
        $this->assertSame('Kabupaten Bantul', $profile->location);
        $this->assertEqualsWithDelta(-7.8158250, (float) $profile->latitude, 0.000001);
        $this->assertEqualsWithDelta(110.3436080, (float) $profile->longitude, 0.000001);
        $this->assertSame(10, $profile->max_travel_km);
        $this->assertSame('Tutor Matematika & IPA', $profile->title);
        $this->assertSame('6 tahun', $profile->experience);
        $this->assertSame('Pengajar matematika dan fisika untuk SMP & SMA.', $profile->bio);
        $this->assertSame('S3 Pendidikan Matematika', $profile->public_degree);
        $this->assertSame('Jl. Raya Darmo No. 88, Wonokromo, Surabaya', $tutor->address);

        $subject->refresh();
        $this->assertSame('Matematika', $subject->name);
        $this->assertSame(['SMP', 'SMA'], $subject->levels);
        $this->assertTrue($subject->is_online);
        $this->assertTrue($subject->is_offline);

        $rate->refresh();
        $this->assertEqualsWithDelta(85000.0, (float) $rate->amount, 0.01);

        $this->assertSame(2, TeacherAvailability::query()->where('user_id', $tutor->id)->count());
        $this->assertSame(['09:00', '10:00'], $mondaySchedule->fresh()->slots);
        $this->assertTrue((bool) $mondaySchedule->fresh()->is_active);
        $this->assertSame(['14:00', '15:00'], $wednesdaySchedule->fresh()->slots);
        $this->assertTrue((bool) $wednesdaySchedule->fresh()->is_active);
    }

    public function test_uploading_new_verification_document_triggers_reverification(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        [$tutor, $profile, $token] = $this->createVerifiedMerantauTutor('siti.aminah.doc.test@bimbelku.com');

        $this->withToken($token)
            ->post('/api/teacher/profile', [
                'name' => 'Dr. Siti Aminah, S.Pd., M.Pd.',
                'whatsapp_number' => '081234567899',
                'identity_document' => UploadedFile::fake()->image('ktp-baru.jpg', 600, 400),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('reverification_required', true);

        $this->assertSame('pending', $tutor->fresh()->status);
        $this->assertNull($profile->fresh()->verified_at);
        $this->assertSame(0, $tutor->tokens()->count());
    }
}
