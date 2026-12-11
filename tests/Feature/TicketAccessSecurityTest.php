<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAdminPanelAccess;
use App\Mail\TicketAccessLinksMail;
use App\Models\IssuedTicket;
use App\Models\ScanLog;
use App\Models\Ticket;
use App\Models\TicketDownloadGrant;
use App\Models\User;
use App\Services\Auth\GuestOrderAccess;
use App\Services\Tickets\TicketAccess;
use App\Support\QrImage;
use App\Support\TicketLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Permission;
use Tests\Support\BuildsMobileApiFixtures;
use Tests\TestCase;

/**
 * Evidence for findings S1–S3 (docs/mobile/12-security-findings.md). Each section names the finding it proves.
 * Synthetic data only; no external service is ever called (Http::preventStrayRequests).
 */
class TicketAccessSecurityTest extends TestCase
{
    use BuildsMobileApiFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
    }

    private function issue(?User $owner = null, int $people = 1): IssuedTicket
    {
        $owner ??= $this->customer();
        $order = $this->makePendingOrder($owner, null, $people);
        $order->forceFill(['status' => 'paid', 'paid_at' => now(), 'owner_unverified' => false])->save(); // real issuance

        return $order->fresh()->issuedTickets()->orderBy('id')->firstOrFail();
    }

    private function dashboard(IssuedTicket $issued): Ticket
    {
        return Ticket::query()->where('ticket_number', $issued->ticket_number)->firstOrFail();
    }

    private function assertNoStore($response): void
    {
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
    }

    private function scanner(): User
    {
        $this->withoutMiddleware(EnsureAdminPanelAccess::class);
        Permission::findOrCreate('scanner.access', 'web');

        return tap(User::factory()->create())->givePermissionTo('scanner.access');
    }

    /* ================================================================== S2 — who may download a ticket */

    public function test_s2_owner_downloads_with_no_store_and_others_cannot(): void
    {
        $owner = $this->customer();
        $issued = $this->issue($owner);

        $response = $this->actingAs($owner)->get(route('front.tickets.download', $issued))->assertOk();
        $this->assertNoStore($response);
        $this->assertNoStore($this->actingAs($owner)->get(route('front.tickets.show', $issued))->assertOk());

        $this->actingAs($this->customer())->get(route('front.tickets.download', $issued))->assertForbidden(); // another customer
        $this->actingAs($this->customer())->get(route('front.tickets.show', $issued))->assertForbidden();
    }

    public function test_s2_anonymous_visitor_cannot_use_the_account_routes(): void
    {
        $issued = $this->issue();
        $response = $this->get(route('front.tickets.download', $issued));
        $this->assertNotSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertTrue($response->isRedirect() || $response->status() === 403);
    }

    public function test_s2_legacy_number_links_never_return_a_pdf(): void
    {
        $issued = $this->issue();
        $number = $issued->ticket_number;

        foreach ([
            '/t/'.$number,                                        // WhatsApp text link sent before this release
            '/t/'.$number.'?k=anything',                          // tagged variant of an earlier branch
            '/t/'.($number + 1),                                  // sequential guess
            '/tickets/public/'.$number.'/download',               // unsigned
        ] as $url) {
            $response = $this->get($url)->assertOk();
            $this->assertNotSame('application/pdf', $response->headers->get('Content-Type'), $url);
            $this->assertNoStore($response);
            $response->assertSee('data-ticket-access="legacy"', false);
            $response->assertDontSee('googletagmanager', false)->assertDontSee('fbevents', false); // no URL to analytics/ads
        }

        // A signed URL issued before this release (WhatsApp document / guest confirmation) also no longer serves a PDF.
        $signed = \Illuminate\Support\Facades\URL::temporarySignedRoute('front.tickets.public-download', now()->addDays(7), ['ticketNumber' => $number]);
        $this->assertNotSame('application/pdf', $this->get($signed)->assertOk()->headers->get('Content-Type'));
    }

    public function test_s2_a_grant_downloads_one_ticket_with_no_store_and_is_stored_hashed(): void
    {
        $ticket = $this->dashboard($this->issue());
        [$grant, $token] = app(TicketAccess::class)->issue($ticket, 'checkout');

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token, '256-bit base64url token');
        $this->assertSame(hash('sha256', $token), $grant->token_hash);
        $this->assertDatabaseMissing('ticket_download_grants', ['token_hash' => $token]); // the token itself is never stored
        $this->assertStringNotContainsString($ticket->ticket_number, $token);

        $response = $this->get(route('front.tickets.grant-download', ['token' => $token]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertNoStore($response);
        $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        $this->assertSame(1, $grant->fresh()->uses);
    }

    public function test_s2_guessed_expired_revoked_and_used_up_grants_are_refused(): void
    {
        $ticket = $this->dashboard($this->issue());
        $access = app(TicketAccess::class);
        $refused = fn (string $token) => $this->assertNotSame('application/pdf', $this->get('/tickets/download/'.$token)->assertStatus(410)->headers->get('Content-Type'));

        $refused(str_repeat('A', 43));                                      // guessed
        $this->get('/tickets/download/'.str_repeat('B', 43))->assertDontSee('googletagmanager', false)->assertDontSee('fbevents', false);
        $this->get('/tickets/download/'.$ticket->ticket_number)->assertNotFound(); // a number is not a token

        [$expired, $t1] = $access->issue($ticket, 'checkout');
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        $refused($t1);

        [, $t2] = $access->issue($ticket, 'checkout');
        $this->assertSame(2, $access->revokeAll($ticket)); // the expired one and the live one
        $refused($t2);

        [, $t3] = $access->issue($ticket, 'whatsapp_fetch');                // 3 uses
        foreach (range(1, 3) as $i) {
            $this->get('/tickets/download/'.$t3)->assertOk();
        }
        $refused($t3);
    }

    public function test_s2_grants_stop_working_when_the_ticket_is_refunded_canceled_or_deleted(): void
    {
        $owner = $this->customer();
        $order = $this->makePendingOrder($owner, null, 3);
        $order->forceFill(['status' => 'paid', 'paid_at' => now(), 'owner_unverified' => false])->save();
        [$a, $b, $c] = Ticket::query()->where('order_id', $order->id)->orderBy('id')->get()->all();
        $access = app(TicketAccess::class);
        $urls = [$access->url($a, 'whatsapp'), $access->url($b, 'whatsapp'), $access->url($c, 'whatsapp')];

        $a->forceFill(['status' => 'canceled', 'cancellation_source' => Ticket::SOURCE_REFUND])->save();
        $b->forceFill(['status' => 'canceled'])->save();
        $c->delete();

        foreach ($urls as $url) {
            $this->get($url)->assertStatus(410);
        }
    }

    public function test_s2_recovery_for_a_ticket_mails_only_the_addresses_on_file(): void
    {
        $issued = $this->issue();
        $ticket = $this->dashboard($issued);
        $buyer = $ticket->order->customer->email;

        $this->post(route('front.tickets.access.ticket', ['ticketNumber' => $ticket->ticket_number]))->assertOk()->assertSee('data-ticket-access="sent"', false);

        Mail::assertSent(TicketAccessLinksMail::class, 2);
        Mail::assertSent(TicketAccessLinksMail::class, fn ($m) => $m->hasTo($ticket->holder_email));
        Mail::assertSent(TicketAccessLinksMail::class, fn ($m) => $m->hasTo($buyer));

        // The mailed link works and is a grant, not a number.
        $mail = Mail::sent(TicketAccessLinksMail::class)->first();
        $this->assertCount(1, $mail->links);
        $this->assertStringContainsString('/tickets/download/', $mail->links[0]['url']);
        $this->get($mail->links[0]['url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_s2_recovery_answers_the_same_for_unknown_numbers_and_is_rate_limited(): void
    {
        $ticket = $this->dashboard($this->issue());

        $unknown = $this->post(route('front.tickets.access.ticket', ['ticketNumber' => '99999999999']))->assertOk();
        $known = $this->post(route('front.tickets.access.ticket', ['ticketNumber' => $ticket->ticket_number]))->assertOk();
        $this->assertSame(strip_tags((string) $unknown->getContent()) !== '', true);
        $unknown->assertSee('data-ticket-access="sent"', false);
        $known->assertSee('data-ticket-access="sent"', false);
        Mail::assertSent(TicketAccessLinksMail::class, 2); // only the real ticket's two addresses

        // Per-ticket daily limit: 3 sends, then silently nothing (same page).
        $this->post(route('front.tickets.access.ticket', ['ticketNumber' => $ticket->ticket_number]))->assertOk();
        $this->post(route('front.tickets.access.ticket', ['ticketNumber' => $ticket->ticket_number]))->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->post(route('front.tickets.access.ticket', ['ticketNumber' => $ticket->ticket_number]))->assertOk()->assertSee('data-ticket-access="sent"', false);
        Mail::assertSent(TicketAccessLinksMail::class, 6);
    }

    public function test_s2_recovery_by_email_sends_only_to_that_address_and_only_its_tickets(): void
    {
        $mine = $this->dashboard($this->issue());
        $other = $this->dashboard($this->issue());
        Ticket::query()->whereKey($other->id)->update(['holder_email' => 'someone-else@example.test']);

        $this->post(route('front.tickets.access.email'), ['email' => strtoupper($mine->holder_email)])->assertOk()->assertSee('data-ticket-access="sent"', false);
        $this->post(route('front.tickets.access.email'), ['email' => 'nobody@example.test'])->assertOk()->assertSee('data-ticket-access="sent"', false);

        Mail::assertSent(TicketAccessLinksMail::class, 1);
        $mail = Mail::sent(TicketAccessLinksMail::class)->first();
        $this->assertTrue($mail->hasTo($mine->holder_email));
        $this->assertSame([$mine->ticket_number], array_column($mail->links, 'number'));
    }

    public function test_s2_guest_checkout_browser_gets_working_grants_and_refresh_reuses_them(): void
    {
        $owner = $this->customer();
        $order = $this->makePendingOrder($owner, null, 2);
        $order->forceFill(['status' => 'paid', 'paid_at' => now(), 'owner_unverified' => true])->save();
        $this->withSession(['checkout.my_orders' => [$order->id]]);

        $page = $this->get(route('front.checkout.confirmation', $order->order_number))->assertOk();
        preg_match_all('#/tickets/download/[A-Za-z0-9_-]{43}#', (string) $page->getContent(), $m);
        $this->assertCount(2, array_unique($m[0]));
        $this->assertStringNotContainsString('/tickets/public/', (string) $page->getContent());

        $this->get(route('front.checkout.confirmation', $order->order_number))->assertOk();
        $this->assertSame(2, TicketDownloadGrant::query()->count(), 'a refresh reuses the grants');

        $this->get($m[0][0])->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Another browser has no access to the confirmation page at all.
        $this->flushSession();
        $this->get(route('front.checkout.confirmation', $order->order_number))->assertNotFound();
    }

    public function test_s2_whatsapp_uses_grants_and_never_number_links(): void
    {
        $ticket = $this->dashboard($this->issue()); // issued while WhatsApp is off (the test default)
        config(['notifications.whatsapp_enabled' => true, 'services.ultramsg.instance_id' => 'inst', 'services.ultramsg.token' => 'tok', 'services.ultramsg.base_url' => 'https://ultramsg.test']);
        $sent = [];
        Http::fake(['ultramsg.test/*' => function (HttpRequest $request) use (&$sent) {
            $sent[] = $request->data();

            // Every document attempt fails, so the text fallback (with the customer's link) is sent.
            return isset($request->data()['document']) ? Http::response(['error' => 'unreachable'], 500) : Http::response(['sent' => 'true']);
        }]);

        app(\App\Services\UltramsgWhatsappService::class)->sendTicket($ticket, '+201000000001');

        $docs = array_values(array_filter($sent, fn ($d) => isset($d['document'])));
        $this->assertStringContainsString('/tickets/download/', $docs[0]['document']);
        $this->assertSame(3, count($docs)); // grant URL, inline data URI, inline base64
        $text = collect($sent)->firstWhere('body')['body'] ?? '';
        $this->assertMatchesRegularExpression('#/tickets/download/[A-Za-z0-9_-]{43}#', $text);
        $this->assertStringNotContainsString('/t/'.$ticket->ticket_number, $text);
        $this->assertSame(['whatsapp', 'whatsapp_fetch'], TicketDownloadGrant::query()->orderBy('purpose')->pluck('purpose')->all());
    }

    public function test_s2_mobile_api_pdf_is_owner_only_and_no_store(): void
    {
        [$owner, $token] = $this->customerWithToken();
        $issued = $this->issue($owner);
        $response = $this->bearer($token)->get('/api/v1/me/tickets/'.$issued->uuid.'/pdf')->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        [, $otherToken] = $this->customerWithToken();
        $this->assertContains($this->bearer($otherToken)->get('/api/v1/me/tickets/'.$issued->uuid.'/pdf')->status(), [403, 404]);
    }

    public function test_s2_emergency_switch_pauses_grant_downloads_without_reopening_number_links(): void
    {
        $owner = $this->customer();
        $issued = $this->issue($owner);
        [, $token] = app(TicketAccess::class)->issue($this->dashboard($issued), 'checkout');

        config(['tickets.grant_downloads_enabled' => false]);
        $paused = $this->get('/tickets/download/'.$token)->assertStatus(503);
        $this->assertNotSame('application/pdf', $paused->headers->get('Content-Type'));
        $paused->assertSee('data-ticket-access="paused"', false);
        $this->assertNotSame('application/pdf', $this->get('/t/'.$issued->ticket_number)->headers->get('Content-Type'));
        $this->actingAs($owner)->get(route('front.tickets.download', $issued))->assertOk(); // the owner still downloads
        $this->assertSame(0, TicketDownloadGrant::query()->value('uses'), 'a paused request does not use up the grant');

        auth()->logout();
        config(['tickets.grant_downloads_enabled' => true]);
        $this->assertSame('application/pdf', $this->get('/tickets/download/'.$token)->assertOk()->headers->get('Content-Type'));
    }

    public function test_s2_recovery_mail_can_use_the_queue_when_configured(): void
    {
        $issued = $this->issue();
        config(['tickets.access_mail_delivery' => 'queue']);

        $this->post('/tickets/access/'.$issued->ticket_number)->assertOk();
        Mail::assertQueued(TicketAccessLinksMail::class);
    }

    public function test_s2_revoke_command(): void
    {
        $ticket = $this->dashboard($this->issue());
        $url = app(TicketAccess::class)->url($ticket, 'whatsapp');

        $this->artisan('tickets:revoke-links', ['ticket_number' => $ticket->ticket_number])->assertSuccessful();
        $this->get($url)->assertStatus(410);
    }

    /* ================================================================== S3 — QR codes are drawn here */

    public function test_s3_no_code_path_references_the_external_renderer(): void
    {
        $hits = [];
        foreach (['app', 'resources/views', 'config'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), 'qrserver.com')) {
                    $hits[] = $file->getPathname();
                }
            }
        }
        $this->assertSame([], $hits);
    }

    public function test_s3_every_qr_is_a_local_image_that_decodes_to_the_unchanged_payload(): void
    {
        $owner = $this->customer();
        $issued = $this->issue($owner);
        $payload = $issued->qrPayload();

        $src = $issued->qrUrl();
        $this->assertStringStartsWith('data:image/png;base64,', $src);
        $decoded = (new \chillerlan\QRCode\QRCode)->readFromBlob(base64_decode(substr($src, strlen('data:image/png;base64,'))));
        $this->assertSame($payload, (string) $decoded, 'scanners read exactly the same value as before');

        // Customer page, account list, PDFs (web, grant, mobile) and e-mails render without any outbound request.
        $this->actingAs($owner)->get(route('front.tickets.show', $issued))->assertOk()->assertSee('data:image/png;base64,', false);
        $this->actingAs($owner)->get(route('front.tickets.download', $issued))->assertOk();
        $this->get(app(TicketAccess::class)->url($this->dashboard($issued), 'checkout'))->assertOk();
        (new \App\Mail\OrderTicketsIssuedMail($issued->order))->render();
        Http::assertNothingSent();
    }

    public function test_s3_admin_ticket_page_and_pdf_render_locally(): void
    {
        $ticket = $this->dashboard($this->issue());
        $this->withoutMiddleware(EnsureAdminPanelAccess::class);
        Permission::findOrCreate('tickets.view', 'web');
        $admin = tap(User::factory()->create())->givePermissionTo('tickets.view');

        $this->actingAs($admin)->get(route('admin.tickets.show', $ticket))->assertOk()->assertSee('data:image/png;base64,', false);
        $this->actingAs($admin)->get(route('admin.tickets.download', $ticket))->assertOk();
        $this->assertSame(QrImage::src('X'), QrImage::pngDataUri('X'));
        Http::assertNothingSent();
    }

    /* ================================================================== S1 — identifiers and the scanner */

    public function test_s1_secure_payloads_are_random_unique_and_never_look_like_numbers(): void
    {
        config(['tickets.secure_qr_payload' => true]);
        $owner = $this->customer();
        $order = $this->makePendingOrder($owner, null, 5);
        $order->forceFill(['status' => 'paid', 'paid_at' => now(), 'owner_unverified' => false])->save();

        $payloads = Ticket::query()->where('order_id', $order->id)->pluck('qr_payload')->all();
        $this->assertCount(5, array_unique($payloads));
        foreach ($payloads as $p) {
            $this->assertTrue(TicketLinks::isSecurePayload($p));
            $this->assertDoesNotMatchRegularExpression('/\d/', $p);
        }
        $this->assertTrue(TicketLinks::isSecurePayload(TicketLinks::newUniqueSecurePayload()));
    }

    public function test_s1_scanner_accepts_legacy_and_new_tickets_and_rejects_duplicates_refunds_and_guesses(): void
    {
        $legacy = $this->dashboard($this->issue());                 // issued before the switch: payload = number
        config(['tickets.secure_qr_payload' => true]);
        $new = $this->dashboard($this->issue());
        $scanner = $this->scanner();
        $lookup = fn ($code) => $this->actingAs($scanner)->postJson(route('admin.tickets.scanner.lookup'), ['code' => $code]);
        $checkIn = fn (Ticket $t) => $this->actingAs($scanner)->post(route('admin.tickets.scanner.status', $t), ['status' => 'checked_in']);

        $lookup($legacy->ticket_number)->assertOk();                 // legacy QR (number) unchanged
        $lookup($legacy->qr_payload)->assertOk();
        $lookup($new->qr_payload)->assertOk();                       // new QR
        $lookup('TKH-'.str_repeat('Q', 26))->assertNotFound();       // guessed secure payload
        $lookup((string) ($new->ticket_number + 1000))->assertNotFound(); // guessed number with no ticket

        config(['tickets.scanner_require_secure_payload' => true]);
        $lookup($new->ticket_number)->assertNotFound();              // strict: a QR forged from the number is refused
        $lookup($legacy->ticket_number)->assertOk();                 // strict leaves legacy tickets scannable

        $checkIn($new)->assertSessionHas('success');
        $checkIn($new)->assertSessionHas('error');                   // duplicate scan
        $this->assertSame(1, ScanLog::query()->where('ticket_id', $new->id)->where('action', 'status_update_rejected_duplicate')->count());

        $legacy->forceFill(['status' => 'canceled', 'cancellation_source' => Ticket::SOURCE_REFUND])->save();
        $lookup($legacy->ticket_number)->assertStatus(409)->assertJson(['ok' => false]);
        $checkIn($legacy)->assertSessionHas('error');
        $this->assertSame('canceled', $legacy->fresh()->status);
    }

    public function test_s1_failed_or_canceled_payment_issues_no_tickets(): void
    {
        $owner = $this->customer();
        foreach (['payment_failed', 'canceled', 'expired'] as $status) {
            $order = $this->makePendingOrder($owner, null, 2);
            $order->forceFill(['status' => $status])->save();
            $this->assertSame(0, $order->fresh()->issuedTickets()->count(), $status);
            $this->assertSame(0, Ticket::query()->where('order_id', $order->id)->count(), $status);
        }
    }
}
