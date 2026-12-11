<?php

namespace Tests\Feature\Api\V1;

use App\Mail\LoginOtpMail;
use App\Models\AccountDeletionRequest;
use App\Models\MobileDevice;
use App\Services\Mobile\MobileTokenIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BuildsMobileApiFixtures;
use Tests\TestCase;

class AccountApiTest extends TestCase
{
    use BuildsMobileApiFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests(); // the ticket QR is rendered locally (no qrserver call through the HTTP client)
    }

    public function test_profile_update_changes_only_name_and_phone(): void
    {
        [$user, $token] = $this->customerWithToken(['email' => 'mona@example.test']);

        $this->bearer($token)->patchJson('/api/v1/me', ['name' => '  Mona A ', 'phone' => '+201000000001', 'email' => 'evil@example.test'])
            ->assertOk()->assertJsonPath('data.name', 'Mona A')->assertJsonPath('data.phone', '+201000000001')
            ->assertJsonPath('data.email', 'mona@example.test');

        $this->bearer($token)->patchJson('/api/v1/me', ['name' => ''])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame('mona@example.test', $user->fresh()->email);
    }

    public function test_email_change_needs_the_current_password_and_a_code(): void
    {
        [$user, $token] = $this->customerWithToken(['email' => 'old@example.test', 'password' => Hash::make('secret-pass-1')]);

        $this->bearer($token)->postJson('/api/v1/me/email', ['email' => 'new@example.test'])->assertStatus(422)->assertJsonPath('code', 'password_required');
        $this->bearer($token)->postJson('/api/v1/me/email', ['email' => 'new@example.test', 'current_password' => 'wrong'])->assertStatus(422);
        $this->assertSame('old@example.test', $user->fresh()->email);

        $this->bearer($token)->postJson('/api/v1/me/email', ['email' => 'new@example.test', 'current_password' => 'secret-pass-1'])->assertOk();
        $code = null;
        Mail::assertSent(LoginOtpMail::class, function (LoginOtpMail $mail) use (&$code) {
            $code = $mail->otpCode;

            return $mail->hasTo('new@example.test');
        });
        $this->assertSame('old@example.test', $user->fresh()->email, 'nothing changes before the code');

        $this->bearer($token)->postJson('/api/v1/me/email/confirm', ['code' => '000000' === $code ? '111111' : '000000'])->assertStatus(422);
        $this->bearer($token)->postJson('/api/v1/me/email/confirm', ['code' => $code])->assertOk()->assertJsonPath('data.email', 'new@example.test');
    }

    public function test_passwordless_accounts_need_a_recent_email_code_sign_in(): void
    {
        $user = $this->customer(['passwordless_since' => now()]);
        $passwordToken = app(MobileTokenIssuer::class)->issue($user, 'phone')['token'];
        $codeToken = app(MobileTokenIssuer::class)->issue($user, 'phone', viaEmailCode: true)['token'];

        $this->bearer($passwordToken)->postJson('/api/v1/me/email', ['email' => 'x@example.test'])->assertStatus(403)->assertJsonPath('code', 'reauth_required');
        $this->bearer($passwordToken)->postJson('/api/v1/me/password', ['password' => 'abcd1234', 'password_confirmation' => 'abcd1234'])->assertStatus(403);

        $this->travel(31)->minutes();
        $this->bearer($codeToken)->postJson('/api/v1/me/password', ['password' => 'abcd1234', 'password_confirmation' => 'abcd1234'])->assertStatus(403);
        $this->travelBack();

        $this->bearer($codeToken)->postJson('/api/v1/me/password', ['password' => 'abcd1234', 'password_confirmation' => 'nope'])->assertStatus(422);
        $this->bearer($codeToken)->postJson('/api/v1/me/password', ['password' => 'abcd1234', 'password_confirmation' => 'abcd1234'])->assertOk();
        $this->assertNull($user->fresh()->passwordless_since);
        $this->assertTrue(Hash::check('abcd1234', $user->fresh()->password));

        $this->bearer($codeToken)->postJson('/api/v1/me/password', ['password' => 'abcd1234', 'password_confirmation' => 'abcd1234'])->assertStatus(409);
    }

    public function test_otp_sign_in_issues_a_token_that_counts_as_a_fresh_email_code(): void
    {
        $user = $this->customer(['passwordless_since' => now()]);
        $issued = app(MobileTokenIssuer::class)->issue($user, 'phone', viaEmailCode: true);
        $this->assertTrue($user->tokens()->latest('id')->first()->can(MobileTokenIssuer::EMAIL_CODE_ABILITY));
        $this->assertTrue($user->tokens()->latest('id')->first()->can(MobileTokenIssuer::ABILITY));
        $this->assertNotEmpty($issued['token']);
    }

    public function test_deletion_request_is_recorded_once_and_signs_out_everywhere(): void
    {
        [$user, $token] = $this->customerWithToken();
        app(MobileTokenIssuer::class)->issue($user, 'tablet');
        MobileDevice::query()->create(['user_id' => $user->id, 'token_hash' => MobileDevice::hashToken(str_repeat('a', 40)), 'token' => str_repeat('a', 40), 'platform' => 'android']);
        $order = $this->paidOrderWithTickets($user);

        $this->bearer($token)->postJson('/api/v1/me/deletion-request', [])->assertStatus(422)->assertJsonValidationErrors('confirm');
        $this->bearer($token)->postJson('/api/v1/me/deletion-request', ['confirm' => true, 'reason' => 'no longer needed'])
            ->assertStatus(202)->assertJsonPath('data.status', 'pending');

        $this->assertSame(1, AccountDeletionRequest::query()->where('user_id', $user->id)->count());
        $this->assertSame(0, $user->tokens()->count());
        $this->assertNotNull(MobileDevice::query()->first()->invalidated_at);
        $this->assertNotNull($order->fresh(), 'financial records are never erased automatically');
        $this->bearer($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_ticket_pdf_is_only_for_the_owner_and_renders_the_qr_locally(): void
    {
        [$owner, $token] = $this->customerWithToken();
        [, $otherToken] = $this->customerWithToken();
        $ticket = $this->paidOrderWithTickets($owner, people: 1)->issuedTickets()->first();

        $this->getJson('/api/v1/me/tickets/'.$ticket->uuid.'/pdf')->assertUnauthorized();
        $this->bearer($otherToken)->getJson('/api/v1/me/tickets/'.$ticket->uuid.'/pdf')->assertNotFound();

        $response = $this->bearer($token)->get('/api/v1/me/tickets/'.$ticket->uuid.'/pdf')->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_invoice_is_only_for_paid_orders_of_the_owner(): void
    {
        [$owner, $token] = $this->customerWithToken();
        [, $otherToken] = $this->customerWithToken();
        $paid = $this->paidOrderWithTickets($owner, people: 1);
        $pending = $this->makePendingOrder($owner);

        $this->bearer($otherToken)->get('/api/v1/me/orders/'.$paid->order_number.'/invoice')->assertNotFound();
        $this->bearer($token)->getJson('/api/v1/me/orders/'.$pending->order_number.'/invoice')->assertStatus(409);
        $response = $this->bearer($token)->get('/api/v1/me/orders/'.$paid->order_number.'/invoice')->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }
}
