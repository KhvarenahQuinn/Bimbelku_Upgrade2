<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PasswordResetEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('turnstile.enabled', false);
        config()->set('turnstile.secret_key', null);
    }

    public function test_reset_email_contains_canonical_frontend_link_and_both_bodies(): void
    {
        Mail::fake();
        config(['app.frontend_url' => 'https://bimbelku.example']);
        $user = User::factory()->create(['email' => 'murid@example.com']);

        $this->postJson('/api/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('message', 'Jika email terdaftar, link reset akan dikirim.');

        Mail::assertSent(ResetPasswordMail::class, function (ResetPasswordMail $mail) use ($user): bool {
            $this->assertTrue($mail->hasTo($user->email));
            $this->assertStringStartsWith(
                'https://bimbelku.example/reset-password?',
                $mail->resetUrl
            );
            $mail->assertSeeInHtml('Reset Password');
            $mail->assertSeeInHtml($mail->resetUrl);
            $mail->assertSeeInText($mail->resetUrl);

            $query = (string) parse_url($mail->resetUrl, PHP_URL_QUERY);
            parse_str($query, $parameters);
            $this->assertSame($user->email, $parameters['email'] ?? null);
            $this->assertNotEmpty($parameters['token'] ?? null);

            $record = DB::table('password_reset_tokens')
                ->where('email', $user->email)
                ->first();
            $this->assertNotNull($record);
            $this->assertTrue(Hash::check((string) $parameters['token'], $record->token));
            $this->assertNotSame((string) $parameters['token'], $record->token);

            return true;
        });
    }

    public function test_reset_email_has_a_sixty_second_server_cooldown(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'cooldown@example.com']);

        $this->postJson('/api/forgot-password', ['email' => $user->email])
            ->assertOk();
        $firstTokenHash = DB::table('password_reset_tokens')
            ->where('email', $user->email)
            ->value('token');

        $this->postJson('/api/forgot-password', ['email' => $user->email])
            ->assertStatus(429)
            ->assertJsonPath('error_code', 'password_reset_cooldown')
            ->assertJsonPath('retry_after_seconds', 60)
            ->assertHeader('Retry-After', '60');

        Mail::assertSentCount(1);
        $this->assertSame(
            $firstTokenHash,
            DB::table('password_reset_tokens')->where('email', $user->email)->value('token')
        );

        $this->travel(61)->seconds();

        $this->postJson('/api/forgot-password', ['email' => $user->email])
            ->assertOk();

        Mail::assertSentCount(2);
        $this->assertNotSame(
            $firstTokenHash,
            DB::table('password_reset_tokens')->where('email', $user->email)->value('token')
        );
    }

    public function test_unknown_email_gets_the_same_generic_response_and_cooldown(): void
    {
        Mail::fake();
        $email = 'tidak-ada@example.com';

        $this->postJson('/api/forgot-password', ['email' => $email])
            ->assertOk()
            ->assertJsonPath('message', 'Jika email terdaftar, link reset akan dikirim.');

        $this->postJson('/api/forgot-password', ['email' => $email])
            ->assertStatus(429)
            ->assertJsonPath('error_code', 'password_reset_cooldown');

        Mail::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $email]);
    }

    public function test_valid_token_resets_the_password_and_revokes_sessions(): void
    {
        $user = User::factory()->create([
            'email' => 'reset-ok@example.com',
            'password' => Hash::make('old-password'),
            'has_password' => true,
        ]);
        $user->createToken('device');
        $token = 'valid-reset-token';
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make($token),
            'created_at' => now(),
        ]);

        $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertOk()
            ->assertJsonPath('redirect_to', '/login');

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('new-password-123', $fresh->password));
        $this->assertTrue((bool) $fresh->has_password);
        $this->assertNotNull($fresh->password_updated_at);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_active_admin_reset_returns_admin_login_redirect_and_revokes_sessions(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin-reset@example.com',
            'role' => 'admin',
            'status' => 'active',
            'password' => Hash::make('old-password'),
            'has_password' => true,
        ]);
        $admin->createToken('device');
        $token = 'valid-admin-reset-token';
        DB::table('password_reset_tokens')->insert([
            'email' => $admin->email,
            'token' => Hash::make($token),
            'created_at' => now(),
        ]);

        $this->postJson('/api/reset-password', [
            'email' => $admin->email,
            'token' => $token,
            'password' => 'new-admin-password-123',
            'password_confirmation' => 'new-admin-password-123',
        ])->assertOk()
            ->assertJsonPath('redirect_to', '/admin/login');

        $fresh = $admin->fresh();
        $this->assertTrue(Hash::check('new-admin-password-123', $fresh->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $admin->email]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_inactive_admin_reset_does_not_leak_admin_login_redirect(): void
    {
        $admin = User::factory()->create([
            'email' => 'blocked-admin@example.com',
            'role' => 'admin',
            'status' => 'blocked',
            'password' => Hash::make('old-password'),
            'has_password' => true,
        ]);
        $token = 'blocked-admin-reset-token';
        DB::table('password_reset_tokens')->insert([
            'email' => $admin->email,
            'token' => Hash::make($token),
            'created_at' => now(),
        ]);

        $this->postJson('/api/reset-password', [
            'email' => $admin->email,
            'token' => $token,
            'password' => 'new-admin-password-123',
            'password_confirmation' => 'new-admin-password-123',
        ])->assertOk()
            ->assertJsonPath('redirect_to', '/login');
    }

    public function test_soft_deleted_user_token_is_rejected_without_redirect_to_and_cleaned_up(): void
    {
        $admin = User::factory()->create([
            'email' => 'deleted-admin@example.com',
            'role' => 'admin',
            'status' => 'active',
            'password' => Hash::make('old-password'),
        ]);
        $token = 'deleted-admin-reset-token';
        DB::table('password_reset_tokens')->insert([
            'email' => $admin->email,
            'token' => Hash::make($token),
            'created_at' => now(),
        ]);
        $admin->delete();

        $this->postJson('/api/reset-password', [
            'email' => $admin->email,
            'token' => $token,
            'password' => 'new-admin-password-123',
            'password_confirmation' => 'new-admin-password-123',
        ])->assertStatus(400)
            ->assertJsonPath('message', 'Token tidak valid atau email salah.')
            ->assertJsonMissingPath('redirect_to');

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $admin->email]);
    }

    public function test_reset_password_rejects_wrong_or_expired_tokens(): void
    {
        $user = User::factory()->create([
            'email' => 'reset-bad@example.com',
            'password' => Hash::make('old-password'),
        ]);
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make('valid-token'),
            'created_at' => now()->subMinutes(61),
        ]);

        $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'token' => 'wrong-token',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertStatus(400)
            ->assertJsonMissingPath('redirect_to');

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));

        $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'token' => 'valid-token',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertStatus(400)
            ->assertJsonMissingPath('redirect_to');

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }
}
