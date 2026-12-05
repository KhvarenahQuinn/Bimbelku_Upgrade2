<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthenticatedPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['app.frontend_url' => 'https://bimbelku.example']);
    }

    public function test_logged_in_student_and_tutor_receive_a_reset_link_at_their_session_email(): void
    {
        foreach ([
            ['role' => 'student', 'email' => 'murid-reset@example.com'],
            ['role' => 'teacher', 'email' => 'tutor-reset@example.com'],
        ] as $attributes) {
            $user = User::factory()->create($attributes + ['status' => 'active']);
            Sanctum::actingAs($user);

            $this->postJson('/api/user/password-reset-link')
                ->assertOk()
                ->assertJsonPath('message', 'Link reset kata sandi telah dikirim ke email akun Anda. Buka tautan tersebut untuk membuat kata sandi baru.');

            Mail::assertSent(ResetPasswordMail::class, function (ResetPasswordMail $mail) use ($user): bool {
                return $mail->hasTo($user->email)
                    && str_starts_with($mail->resetUrl, 'https://bimbelku.example/reset-password?');
            });

            $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        }
    }

    public function test_authenticated_endpoint_ignores_an_email_supplied_in_the_request_body(): void
    {
        $victim = User::factory()->create(['email' => 'korban@example.com', 'role' => 'student', 'status' => 'active']);
        $attacker = User::factory()->create(['email' => 'penyerang@example.com', 'role' => 'student', 'status' => 'active']);
        Sanctum::actingAs($attacker);

        $this->postJson('/api/user/password-reset-link', ['email' => $victim->email])
            ->assertOk();

        Mail::assertSent(ResetPasswordMail::class, function (ResetPasswordMail $mail) use ($attacker, $victim): bool {
            $this->assertTrue($mail->hasTo($attacker->email));
            $this->assertFalse($mail->hasTo($victim->email));

            return true;
        });
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $attacker->email]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $victim->email]);
    }

    public function test_authenticated_endpoint_requires_a_session(): void
    {
        Mail::fake();

        $this->postJson('/api/user/password-reset-link')
            ->assertUnauthorized();

        Mail::assertNothingSent();
    }

    public function test_authenticated_requests_are_rate_limited_per_account(): void
    {
        $user = User::factory()->create(['email' => 'cooldown-auth@example.com', 'role' => 'student', 'status' => 'active']);
        Sanctum::actingAs($user);

        $this->postJson('/api/user/password-reset-link')->assertOk();

        // Cooldown per email berlaku juga untuk jalur terautentikasi agar satu
        // akun tidak bisa membanjiri kotak masuknya sendiri.
        $this->postJson('/api/user/password-reset-link')
            ->assertStatus(429)
            ->assertJsonPath('error_code', 'password_reset_cooldown')
            ->assertJsonPath('retry_after_seconds', 60)
            ->assertHeader('Retry-After', '60');

        Mail::assertSentCount(1);
    }

    public function test_authenticated_endpoint_works_when_turnstile_is_enforced(): void
    {
        config()->set('turnstile.enabled', true);
        config()->set('turnstile.secret_key', 'test-secret');
        Http::fake();

        $user = User::factory()->create(['email' => 'tanpa-turnstile@example.com', 'role' => 'teacher', 'status' => 'active']);
        Sanctum::actingAs($user);

        $this->postJson('/api/user/password-reset-link')
            ->assertOk();

        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'siteverify'));
        Mail::assertSent(ResetPasswordMail::class);
    }

    public function test_public_forgot_password_still_requires_a_turnstile_token(): void
    {
        config()->set('turnstile.enabled', true);
        config()->set('turnstile.secret_key', 'test-secret');
        Http::fake();

        $user = User::factory()->create(['email' => 'publik-turnstile@example.com']);

        $this->postJson('/api/forgot-password', ['email' => $user->email])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'turnstile_failed');

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_public_forgot_password_accepts_a_verified_turnstile_token(): void
    {
        config()->set('turnstile.enabled', true);
        config()->set('turnstile.secret_key', 'test-secret');
        Http::fake([
            'challenges.cloudflare.com/turnstile/*' => Http::response(['success' => true]),
        ]);

        $user = User::factory()->create(['email' => 'publik-valid@example.com']);

        $this->postJson('/api/forgot-password', [
            'email' => $user->email,
            'cf-turnstile-response' => 'valid-token',
        ])->assertOk();

        Mail::assertSent(ResetPasswordMail::class);
    }

    public function test_authenticated_and_public_paths_share_the_same_email_cooldown(): void
    {
        $user = User::factory()->create(['email' => 'cooldown-shared@example.com', 'role' => 'student', 'status' => 'active']);

        // Jalur publik lebih dulu (Turnstile dimatikan khusus test ini agar
        // fokus pada cooldown, bukan verifikasi bot).
        config()->set('turnstile.enabled', false);
        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();

        Sanctum::actingAs($user);
        $this->postJson('/api/user/password-reset-link')
            ->assertStatus(429)
            ->assertJsonPath('error_code', 'password_reset_cooldown');

        Mail::assertSentCount(1);
        $this->assertSame(
            User::query()->whereKey($user->id)->value('email'),
            DB::table('password_reset_tokens')->value('email')
        );
    }
}
