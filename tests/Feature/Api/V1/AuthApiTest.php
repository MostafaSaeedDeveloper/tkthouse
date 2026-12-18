<?php

namespace Tests\Feature\Api\V1;

use App\Mail\LoginOtpMail;
use App\Mail\RegisterOtpMail;
use App\Models\User;
use App\Notifications\CustomerResetPasswordNotification;
use App\Services\Mobile\MobileTokenIssuer;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\BuildsMobileApiFixtures;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use BuildsMobileApiFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
    }

    private function staff(string $role = 'admin', array $attributes = []): User
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = $this->customer($attributes);
        $user->assignRole($role);

        return $user;
    }

    /* ------------------------------------------------------------ password sign-in */

    public function test_customer_signs_in_with_email_and_gets_a_hashed_customer_token(): void
    {
        $user = $this->customer(['email' => 'ana@example.test', 'password' => Hash::make('secret-pass')]);

        $response = $this->postJson('/api/v1/auth/login', ['login' => 'ana@example.test', 'password' => 'secret-pass', 'device_name' => 'Pixel 9'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token', 'token_type', 'expires_at', 'user' => ['id', 'name', 'email']]])
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.email', 'ana@example.test')
            ->assertJsonMissingPath('data.user.password')
            ->assertJsonMissingPath('data.user.roles')
            ->assertHeader('Cache-Control', 'no-store, private');

        $plain = $response->json('data.token');
        $this->assertMatchesRegularExpression('/^\d+\|tkt_/', $plain);

        $stored = PersonalAccessToken::query()->sole();
        $this->assertSame($user->id, (int) $stored->tokenable_id);
        $this->assertSame(['customer'], $stored->abilities);
        $this->assertSame('mobile:Pixel 9', $stored->name);
        $this->assertNotNull($stored->expires_at);
        // Only the SHA-256 of the secret part is stored, never the token itself.
        $this->assertNotSame($plain, $stored->token);
        $this->assertSame(hash('sha256', explode('|', $plain, 2)[1]), $stored->token);

        $this->bearer($plain)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_customer_signs_in_with_username(): void
    {
        $this->customer(['username' => 'ana_k', 'password' => Hash::make('secret-pass')]);

        $this->postJson('/api/v1/auth/login', ['login' => 'ana_k', 'password' => 'secret-pass'])->assertOk();
    }

    public function test_wrong_password_inactive_and_unknown_accounts_get_the_same_answer(): void
    {
        $this->customer(['email' => 'ana@example.test', 'password' => Hash::make('secret-pass')]);
        $inactive = $this->customer(['email' => 'off@example.test', 'password' => Hash::make('secret-pass')]);
        $inactive->forceFill(['is_active' => false])->save();

        foreach ([['ana@example.test', 'wrong'], ['off@example.test', 'secret-pass'], ['nobody@example.test', 'secret-pass']] as [$login, $password]) {
            $this->postJson('/api/v1/auth/login', ['login' => $login, 'password' => $password])
                ->assertStatus(422)->assertJsonPath('code', 'invalid_credentials')->assertJsonPath('errors.login.0', 'Invalid credentials.');
        }

        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_staff_accounts_never_receive_a_customer_token(): void
    {
        foreach (['admin', 'scanner'] as $role) {
            $this->staff($role, ['email' => "{$role}@example.test", 'password' => Hash::make('secret-pass')]);

            $this->postJson('/api/v1/auth/login', ['login' => "{$role}@example.test", 'password' => 'secret-pass'])
                ->assertForbidden()->assertJsonPath('code', 'account_not_permitted');
        }

        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_login_is_throttled_per_account_and_ip(): void
    {
        $this->customer(['email' => 'ana@example.test', 'password' => Hash::make('secret-pass')]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['login' => 'ana@example.test', 'password' => 'wrong'])->assertStatus(422);
        }

        // Even the right password is refused while locked out.
        $this->postJson('/api/v1/auth/login', ['login' => 'ana@example.test', 'password' => 'secret-pass'])
            ->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->assertHeader('Retry-After');
    }

    public function test_login_validation_errors_use_the_api_error_shape(): void
    {
        $this->postJson('/api/v1/auth/login', [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['message', 'code', 'errors' => ['login', 'password']]);
    }

    /* ------------------------------------------------------------ token lifecycle */

    public function test_logout_revokes_only_the_current_device_token(): void
    {
        $user = $this->customer();
        $phone = app(MobileTokenIssuer::class)->issue($user, 'Phone')['token'];
        $tablet = app(MobileTokenIssuer::class)->issue($user, 'Tablet')['token'];

        $this->bearer($phone)->postJson('/api/v1/auth/logout')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->bearer($phone)->getJson('/api/v1/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $this->app['auth']->forgetGuards();
        $this->bearer($tablet)->getJson('/api/v1/me')->assertOk();
    }

    public function test_logout_all_and_token_management_are_limited_to_own_app_tokens(): void
    {
        [$user, $token] = $this->customerWithToken();
        $other = app(MobileTokenIssuer::class)->issue($user, 'Old phone');
        $stranger = $this->customer();
        $strangerToken = app(MobileTokenIssuer::class)->issue($stranger, 'Stranger');
        $strangerTokenId = (int) explode('|', $strangerToken['token'])[0];

        $list = $this->bearer($token)->getJson('/api/v1/auth/tokens')->assertOk();
        $this->assertCount(2, $list->json('data'));
        $this->assertSame(1, collect($list->json('data'))->where('current', true)->count());
        $this->assertEqualsCanonicalizing(['Test phone', 'Old phone'], collect($list->json('data'))->pluck('device_name')->all());

        // Somebody else's token is "not found", never revocable.
        $this->bearer($token)->deleteJson('/api/v1/auth/tokens/'.$strangerTokenId)->assertNotFound();
        $this->assertNotNull(PersonalAccessToken::find($strangerTokenId));

        $otherId = (int) explode('|', $other['token'])[0];
        $this->bearer($token)->deleteJson('/api/v1/auth/tokens/'.$otherId)->assertOk();
        $this->assertNull(PersonalAccessToken::find($otherId));

        $this->bearer($token)->postJson('/api/v1/auth/logout-all')->assertOk()->assertJsonPath('data.revoked', 1);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(1, $stranger->tokens()->count());
    }

    public function test_protected_endpoints_require_a_valid_token(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $this->get('/api/v1/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated'); // JSON even without Accept header
        $this->bearer('1|not-a-real-token')->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_expired_tokens_are_rejected(): void
    {
        [, $token] = $this->customerWithToken();
        PersonalAccessToken::query()->update(['expires_at' => now()->subMinute()]);

        $this->bearer($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_tokens_without_the_customer_ability_are_rejected(): void
    {
        $user = $this->customer();
        $token = $user->createToken('mobile:other', ['something-else'])->plainTextToken;

        $this->bearer($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_a_web_session_never_authenticates_the_api(): void
    {
        $user = $this->customer();

        $this->actingAs($user, 'web')->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_promoting_or_disabling_an_account_revokes_its_app_token(): void
    {
        [$user, $token] = $this->customerWithToken();
        $this->seed(RolesAndPermissionsSeeder::class);
        $user->assignRole('support');

        $this->bearer($token)->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('code', 'account_not_permitted');
        $this->assertSame(0, $user->tokens()->count());

        [$other, $otherToken] = $this->customerWithToken();
        $other->forceFill(['is_active' => false])->save();
        $this->app['auth']->forgetGuards();

        $this->bearer($otherToken)->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('code', 'account_disabled');
        $this->assertSame(0, $other->tokens()->count());
    }

    /* ------------------------------------------------------------ e-mail code sign-in */

    private function requestCode(string $email): array
    {
        $response = $this->postJson('/api/v1/auth/otp/request', ['email' => $email])->assertOk();
        $code = null;
        Mail::assertSent(LoginOtpMail::class, function (LoginOtpMail $mail) use (&$code) {
            $code = $mail->otpCode;

            return true;
        });

        return [$response->json('data.challenge_id'), $code];
    }

    public function test_customer_signs_in_with_an_emailed_code_bound_to_the_challenge(): void
    {
        $user = $this->customer(['email' => 'ana@example.test', 'email_verified_at' => null]);
        [$challenge, $code] = $this->requestCode('ana@example.test');
        $this->assertNotNull($code);
        $this->assertSame(48, strlen($challenge));

        // The same code from another app instance (other challenge) is refused.
        $this->postJson('/api/v1/auth/otp/verify', ['email' => 'ana@example.test', 'code' => $code, 'challenge_id' => str_repeat('a', 48)])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_code');

        $this->postJson('/api/v1/auth/otp/verify', ['email' => 'ana@example.test', 'code' => $code, 'challenge_id' => $challenge, 'device_name' => 'iPhone'])
            ->assertOk()->assertJsonPath('data.user.id', $user->id)->assertJsonPath('data.user.email_verified', true);

        $this->assertNotNull($user->fresh()->email_verified_at);

        // Single use.
        $this->postJson('/api/v1/auth/otp/verify', ['email' => 'ana@example.test', 'code' => $code, 'challenge_id' => $challenge])->assertStatus(422);
    }

    public function test_code_request_does_not_reveal_whether_an_account_exists(): void
    {
        $response = $this->postJson('/api/v1/auth/otp/request', ['email' => 'nobody@example.test'])->assertOk();

        $this->assertSame('If this email can receive a code, it is on its way.', $response->json('message'));
        $this->assertNotNull($response->json('data.challenge_id'));
        Mail::assertNothingSent();
    }

    public function test_staff_cannot_sign_in_with_a_code(): void
    {
        $this->staff('admin', ['email' => 'boss@example.test']);
        [$challenge, $code] = $this->requestCode('boss@example.test');

        $this->postJson('/api/v1/auth/otp/verify', ['email' => 'boss@example.test', 'code' => $code, 'challenge_id' => $challenge])
            ->assertForbidden()->assertJsonPath('code', 'account_not_permitted');
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    /* ------------------------------------------------------------ registration */

    public function test_registration_creates_a_verified_customer_after_the_code(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Nour Test', 'email' => 'Nour@Example.test', 'phone' => '+201000000123',
            'password' => 'long-password', 'password_confirmation' => 'long-password',
        ])->assertStatus(202);

        $challenge = $response->json('data.challenge_id');
        $this->assertDatabaseMissing('users', ['email' => 'nour@example.test']); // nothing is created before the code

        $code = null;
        Mail::assertSent(RegisterOtpMail::class, function (RegisterOtpMail $mail) use (&$code) {
            $code = $mail->otpCode;

            return $mail->hasTo('nour@example.test');
        });

        $this->postJson('/api/v1/auth/register/verify', ['challenge_id' => $challenge, 'code' => $code === '000000' ? '111111' : '000000'])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_code');

        $this->postJson('/api/v1/auth/register/verify', ['challenge_id' => $challenge, 'code' => $code, 'device_name' => 'Pixel'])
            ->assertCreated()->assertJsonPath('data.user.email', 'nour@example.test')->assertJsonPath('data.user.has_password', true);

        $user = User::query()->where('email', 'nour@example.test')->sole();
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check('long-password', $user->password));
        $this->assertSame('nour', $user->username);
        $this->assertFalse($user->roles()->exists());
    }

    public function test_registration_rejects_taken_emails_and_locks_after_repeated_wrong_codes(): void
    {
        $this->customer(['email' => 'taken@example.test']);
        $this->postJson('/api/v1/auth/register', [
            'name' => 'X', 'email' => 'taken@example.test', 'phone' => '1', 'password' => 'long-password', 'password_confirmation' => 'long-password',
        ])->assertStatus(422)->assertJsonValidationErrors('email');

        $challenge = $this->postJson('/api/v1/auth/register', [
            'name' => 'Y', 'email' => 'new@example.test', 'phone' => '1', 'password' => 'long-password', 'password_confirmation' => 'long-password',
        ])->assertStatus(202)->json('data.challenge_id');

        $code = null;
        Mail::assertSent(RegisterOtpMail::class, function (RegisterOtpMail $mail) use (&$code) {
            $code = $mail->otpCode;

            return true;
        });
        $wrong = $code === '999999' ? '888888' : '999999';

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/register/verify', ['challenge_id' => $challenge, 'code' => $wrong])->assertStatus(422);
        }

        // Even the right code no longer works.
        $this->postJson('/api/v1/auth/register/verify', ['challenge_id' => $challenge, 'code' => $code])->assertStatus(410)->assertJsonPath('code', 'registration_expired');
        $this->assertDatabaseMissing('users', ['email' => 'new@example.test']);
    }

    /* ------------------------------------------------------------ password recovery */

    public function test_password_recovery_reuses_the_website_reset_email_and_skips_staff(): void
    {
        $customer = $this->customer(['email' => 'ana@example.test']);
        $staff = $this->staff('admin', ['email' => 'boss@example.test']);

        foreach (['ana@example.test', 'boss@example.test', 'nobody@example.test'] as $email) {
            $this->postJson('/api/v1/auth/password/forgot', ['email' => $email])
                ->assertOk()->assertJsonPath('message', 'If an account exists for this email, a password reset link is on its way.');
        }

        Notification::assertSentTo($customer, CustomerResetPasswordNotification::class);
        Notification::assertNotSentTo($staff, CustomerResetPasswordNotification::class);
    }
}
