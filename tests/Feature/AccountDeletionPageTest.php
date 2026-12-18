<?php

namespace Tests\Feature;

use App\Mail\AccountDeletionCodeMail;
use App\Mail\LoginOtpMail;
use App\Models\AccountDeletionRequest;
use App\Models\MobileDevice;
use App\Services\Mobile\MobileTokenIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\Support\BuildsMobileApiFixtures;
use Tests\TestCase;

/** The public account-deletion page required by Google Play (/account/delete). */
class AccountDeletionPageTest extends TestCase
{
    use BuildsMobileApiFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    /** Like a real browser: keep the session cookie between requests (the code is bound to that session). */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        $cookie = $response->getCookie(config('session.cookie'));
        if ($cookie !== null) {
            $this->withCookie(config('session.cookie'), $cookie->getValue());
        }

        return $response;
    }

    public function test_page_is_public_and_names_the_app_and_what_is_kept(): void
    {
        $this->get('/account/delete')->assertOk()
            ->assertSee('Delete your TKT House account')
            ->assertSee('TKT House app')
            ->assertSee('What we keep, and why')
            ->assertSee('Send code');
    }

    public function test_full_flow_records_the_request_and_signs_the_app_out(): void
    {
        [$user, $token] = $this->customerWithToken(['email' => 'leaving@example.test']);
        MobileDevice::query()->create(['user_id' => $user->id, 'token_hash' => MobileDevice::hashToken(str_repeat('b', 40)), 'token' => str_repeat('b', 40), 'platform' => 'ios']);
        $order = $this->paidOrderWithTickets($user, people: 1);

        $this->post('/account/delete', ['email' => ' Leaving@Example.test ', 'reason' => 'moving away'])->assertRedirect('/account/delete');
        $code = null;
        Mail::assertSent(AccountDeletionCodeMail::class, function (AccountDeletionCodeMail $mail) use (&$code) {
            $code = $mail->otpCode;

            return $mail->hasTo('leaving@example.test');
        });
        Mail::assertNotSent(LoginOtpMail::class);
        $this->get('/account/delete')->assertSee('Enter the 6-digit code');

        // The tick box is required, and nothing is recorded without it.
        $this->post('/account/delete/confirm', ['code' => $code])->assertSessionHasErrors('confirm');
        $this->assertSame(0, AccountDeletionRequest::query()->count());

        $this->post('/account/delete/confirm', ['code' => $code, 'confirm' => '1'])->assertRedirect('/account/delete');
        $this->get('/account/delete')->assertSee('Your request was received');

        $request = AccountDeletionRequest::query()->sole();
        $this->assertSame([$user->id, 'web', 'pending', 'moving away'], [$request->user_id, $request->source, $request->status->value, $request->reason]);
        $this->assertSame(0, $user->tokens()->where('name', 'like', MobileTokenIssuer::NAME_PREFIX.'%')->count());
        $this->assertNotNull(MobileDevice::query()->first()->invalidated_at);
        $this->assertNotNull($order->fresh(), 'financial records are never erased automatically');
        $this->bearer($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_a_wrong_code_records_nothing_and_the_code_is_single_use(): void
    {
        $this->customer(['email' => 'stay@example.test']);
        $this->post('/account/delete', ['email' => 'stay@example.test']);
        $code = null;
        Mail::assertSent(AccountDeletionCodeMail::class, function (AccountDeletionCodeMail $mail) use (&$code) {
            $code = $mail->otpCode;

            return true;
        });

        $this->post('/account/delete/confirm', ['code' => $code === '000000' ? '111111' : '000000', 'confirm' => '1'])->assertSessionHasErrors('code');
        $this->assertSame(0, AccountDeletionRequest::query()->count());

        $this->post('/account/delete/confirm', ['code' => $code, 'confirm' => '1']);
        $this->assertSame(1, AccountDeletionRequest::query()->count());

        // Starting again with the same, already used code does nothing.
        $this->post('/account/delete', ['email' => 'stay@example.test']);
        $this->travel(31)->seconds();
        $this->post('/account/delete/confirm', ['code' => $code, 'confirm' => '1'])->assertSessionHasErrors('code');
    }

    public function test_unknown_and_staff_emails_get_the_same_answer_and_no_mail(): void
    {
        Role::findOrCreate('admin');
        $this->customer(['email' => 'staff@example.test'])->assignRole('admin');

        $unknown = $this->post('/account/delete', ['email' => 'nobody@example.test'])->assertRedirect('/account/delete');
        $this->post('/account/delete/restart');
        $this->travel(31)->seconds();
        $staff = $this->post('/account/delete', ['email' => 'staff@example.test'])->assertRedirect('/account/delete');

        $this->assertSame($unknown->getSession()->get('status'), $staff->getSession()->get('status'));
        Mail::assertNothingSent();
        $this->post('/account/delete/confirm', ['code' => '123456', 'confirm' => '1'])->assertSessionHasErrors('code');
        $this->assertSame(0, AccountDeletionRequest::query()->count());
    }

    public function test_the_code_only_works_in_the_browser_that_asked_for_it(): void
    {
        $this->customer(['email' => 'owner@example.test']);
        $this->post('/account/delete', ['email' => 'owner@example.test']);
        $code = null;
        Mail::assertSent(AccountDeletionCodeMail::class, function (AccountDeletionCodeMail $mail) use (&$code) {
            $code = $mail->otpCode;

            return true;
        });

        // Another browser (its own session) that knows the e-mail and the code cannot confirm.
        $this->defaultCookies = [];
        $this->post('/account/delete', ['email' => 'owner@example.test']); // within the cooldown: no new code is sent
        Mail::assertSentCount(1);
        $this->get('/account/delete')->assertSee('owner@example.test');
        $this->post('/account/delete/confirm', ['code' => $code, 'confirm' => '1'])->assertSessionHasErrors('code');
        $this->assertSame(0, AccountDeletionRequest::query()->count());
    }

    public function test_confirm_without_a_started_request_goes_back_to_the_start(): void
    {
        $this->post('/account/delete/confirm', ['code' => '123456', 'confirm' => '1'])->assertRedirect('/account/delete');
        $this->assertSame(0, AccountDeletionRequest::query()->count());
    }

    public function test_page_explains_the_process_and_makes_no_timeframe_promise_unless_configured(): void
    {
        config(['account_deletion.public_timeframe_days' => null]);
        $this->get('/account/delete')->assertOk()
            ->assertSee('does not delete your account immediately')
            ->assertSee('Tickets and orders in progress')
            ->assertSee('We do not cancel tickets or refunds')
            ->assertDontSee('We aim to complete requests within')
            ->assertDontSee('stop working once your account is deleted');

        config(['account_deletion.public_timeframe_days' => 30]);
        $this->get('/account/delete')->assertSee('We aim to complete requests within 30 days.');
    }

    public function test_arabic_page_and_request_locale(): void
    {
        $user = $this->customer(['email' => 'arabic@example.test']);
        $this->get('/account/delete?lang=ar')->assertOk()->assertSee('حذف حسابك في TKT House')->assertSee('dir="rtl"', false)->assertSee('English');

        $this->post('/account/delete', ['email' => 'arabic@example.test', 'lang' => 'ar'])->assertRedirect('/account/delete?lang=ar');
        $code = null;
        Mail::assertSent(AccountDeletionCodeMail::class, function (AccountDeletionCodeMail $mail) use (&$code) {
            $code = $mail->otpCode;

            return true;
        });
        $this->post('/account/delete/confirm', ['code' => $code, 'confirm' => '1'])->assertRedirect('/account/delete?lang=ar');
        $this->get('/account/delete?lang=ar')->assertSee('استلمنا طلبك')->assertSee('DEL-');

        $request = AccountDeletionRequest::query()->sole();
        $this->assertSame(['ar', 'web', 'email_code'], [$request->locale, $request->platform, $request->verification]);
        Mail::assertQueued(\App\Mail\AccountDeletionMail::class, fn ($m) => $m->kind === 'received' && $m->locale === 'ar' && $m->hasTo($user->email));
    }

    public function test_asking_again_shows_the_open_requests_status_not_a_new_request(): void
    {
        $user = $this->customer(['email' => 'held@example.test']);
        $deletion = app(\App\Services\Account\AccountDeletionService::class)->request($user, 'app')[0];
        foreach (['account-deletions.view', 'account-deletions.process'] as $name) {
            \Spatie\Permission\Models\Permission::findOrCreate($name, 'web');
        }
        $admin = \App\Models\User::factory()->create();
        $admin->givePermissionTo(['account-deletions.view', 'account-deletions.process']);
        $flow = app(\App\Services\Account\AccountDeletionWorkflow::class);
        $flow->putOnHold($flow->startReview($deletion, $admin), $admin, 'The customer still has tickets for an event on Friday.', now()->addWeek());

        $this->post('/account/delete', ['email' => 'held@example.test']);
        $code = null;
        Mail::assertSent(AccountDeletionCodeMail::class, function (AccountDeletionCodeMail $mail) use (&$code) {
            $code = $mail->otpCode;

            return $mail->hasTo('held@example.test');
        });
        $this->post('/account/delete/confirm', ['code' => $code, 'confirm' => '1'])->assertRedirect('/account/delete');
        $this->get('/account/delete')->assertSee('It is on hold until something is resolved first')->assertSee($deletion->reference())
            ->assertDontSee('Your request was received');
        $this->assertSame(1, AccountDeletionRequest::query()->count());

    }
}
