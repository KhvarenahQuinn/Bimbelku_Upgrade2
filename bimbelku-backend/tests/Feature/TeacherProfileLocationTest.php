<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherProfileLocationTest extends TestCase
{
    use RefreshDatabase;

    private function createApprovedTeacher(): array
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
        ]);

        $teacher = User::factory()->create([
            'name' => 'Rina Kartika, S.Pd.',
            'role' => 'teacher',
            'status' => 'active',
            'phone' => '081234567890',
        ]);

        $verifiedAt = now()->subDays(5)->startOfSecond();
        $directoryApprovedAt = now()->subDays(3)->startOfSecond();

        $profile = TeacherProfile::query()->create([
            'user_id' => $teacher->id,
            'title' => 'Tutor Matematika SMA',
            'location' => 'Surabaya',
            'whatsapp_number' => '081234567890',
            'latitude' => -7.2575000,
            'longitude' => 112.7521000,
            'max_travel_km' => 10,
            'is_accepting_requests' => true,
            'public_profile_enabled' => true,
        ]);

        $profile->forceFill([
            'verified_at' => $verifiedAt,
            'verified_by' => $admin->id,
            'verification_stage' => 'approved',
            'public_directory_approved_at' => $directoryApprovedAt,
        ])->save();

        $token = $teacher->createToken('teacher-test-token')->plainTextToken;

        return [$teacher, $profile->fresh(), $token, $verifiedAt, $directoryApprovedAt, $admin];
    }

    public function test_approved_teacher_updating_location_via_patch_stays_active_verified_and_authenticated(): void
    {
        [$teacher, $profile, $token, $verifiedAt, $directoryApprovedAt, $admin] = $this->createApprovedTeacher();

        $response = $this->withToken($token)->patchJson('/api/teacher/profile/location', [
            'latitude' => -7.2651234,
            'longitude' => 112.7489123,
            'maps_link' => 'https://www.google.com/maps?q=-7.2651234,112.7489123',
        ]);

        $response->assertOk()
            ->assertJsonPath('reverification_required', false)
            ->assertJsonPath('data.coordinates_changed', true)
            ->assertJsonPath('data.maps_link', 'https://www.google.com/maps?q=-7.2651234,112.7489123');

        $teacher->refresh();
        $profile->refresh();

        $this->assertSame('active', $teacher->status);
        $this->assertSame('Rina Kartika, S.Pd.', $teacher->name);
        $this->assertSame('https://www.google.com/maps?q=-7.2651234,112.7489123', $teacher->maps_link);
        $this->assertEqualsWithDelta(-7.2651234, (float) $profile->latitude, 0.000001);
        $this->assertEqualsWithDelta(112.7489123, (float) $profile->longitude, 0.000001);
        $this->assertTrue($profile->verified_at->equalTo($verifiedAt));
        $this->assertSame($admin->id, $profile->verified_by);
        $this->assertSame('approved', $profile->verification_stage);
        $this->assertTrue($profile->public_directory_approved_at->equalTo($directoryApprovedAt));
        $this->assertTrue((bool) $profile->is_accepting_requests);
        $this->assertSame(1, $teacher->tokens()->count());

        // Immediate follow-up authenticated request with the same Bearer token must succeed (no 401 redirect).
        $this->withToken($token)
            ->getJson('/api/teacher/profile')
            ->assertOk()
            ->assertJsonPath('user.status', 'active')
            ->assertJsonPath('user.maps_link', 'https://www.google.com/maps?q=-7.2651234,112.7489123');
    }

    public function test_location_endpoint_derives_google_maps_link_when_omitted_and_rejects_non_allowlisted_hosts(): void
    {
        [$teacher, , $token] = $this->createApprovedTeacher();

        $this->withToken($token)->patchJson('/api/teacher/profile/location', [
            'latitude' => -7.2580000,
            'longitude' => 112.7530000,
        ])->assertOk()
            ->assertJsonPath('data.maps_link', 'https://www.google.com/maps?q=-7.2580000,112.7530000');

        $this->withToken($token)->patchJson('/api/teacher/profile/location', [
            'latitude' => -7.2580000,
            'longitude' => 112.7530000,
            'maps_link' => 'https://evil.example.com/phish',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['maps_link']);

        $this->withToken($token)->patchJson('/api/teacher/profile/location', [
            'latitude' => -7.2580000,
            'longitude' => 112.7530000,
            'maps_link' => 'http://www.google.com/maps?q=-7.258,112.753',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['maps_link']);

        $this->assertSame('active', $teacher->fresh()->status);
    }

    public function test_location_endpoint_skips_coordinates_changed_on_sub_6_decimal_jitter(): void
    {
        [, , $token] = $this->createApprovedTeacher();

        $this->withToken($token)->patchJson('/api/teacher/profile/location', [
            'latitude' => -7.2575001,
            'longitude' => 112.7521001,
        ])->assertOk()
            ->assertJsonPath('data.coordinates_changed', false);
    }

    public function test_approved_teacher_with_comma_academic_title_updating_profile_fields_stays_active(): void
    {
        [$teacher, $profile, $token, $verifiedAt, , $admin] = $this->createApprovedTeacher();

        $this->withToken($token)->postJson('/api/teacher/profile', [
            'name' => 'Rina Kartika, S.Pd.',
            'title' => 'Tutor Matematika & Fisika SMA',
            'location' => 'Surabaya Timur',
            'address' => 'Jl. Dharmawangsa No. 12',
            'bio' => 'Mengajar matematika secara interaktif.',
            'whatsapp_number' => '081234567890',
            'latitude' => -7.2575000,
            'longitude' => 112.7521000,
            'max_travel_km' => 10,
            'is_accepting_requests' => true,
        ])->assertOk()
            ->assertJsonPath('reverification_required', false);

        $teacher->refresh();
        $profile->refresh();

        $this->assertSame('active', $teacher->status);
        $this->assertSame('Rina Kartika, S.Pd.', $teacher->name);
        $this->assertTrue($profile->verified_at->equalTo($verifiedAt));
        $this->assertSame($admin->id, $profile->verified_by);
        $this->assertSame(1, $teacher->tokens()->count());
    }

    public function test_approved_teacher_changing_identity_name_still_triggers_reverification(): void
    {
        [$teacher, $profile, $token] = $this->createApprovedTeacher();

        $this->withToken($token)->postJson('/api/teacher/profile', [
            'name' => 'Identitas Baru, M.Pd.',
            'whatsapp_number' => '081234567890',
        ])->assertOk()
            ->assertJsonPath('reverification_required', true);

        $teacher->refresh();
        $profile->refresh();

        $this->assertSame('pending', $teacher->status);
        $this->assertNull($profile->verified_at);
        $this->assertSame(0, $teacher->tokens()->count());
    }
}
