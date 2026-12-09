<?php

namespace Tests\Feature\Api\V1;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\BuildsMobileApiFixtures;
use Tests\TestCase;

/** The mobile API must not change how the website behaves. */
class WebsiteIsolationTest extends TestCase
{
    use BuildsMobileApiFixtures, RefreshDatabase;

    public function test_website_errors_are_still_rendered_by_the_website(): void
    {
        $response = $this->get('/events/no-such-event')->assertNotFound();
        $this->assertStringNotContainsString('"code":"not_found"', (string) $response->getContent());
    }

    public function test_api_errors_are_json_even_without_an_accept_header(): void
    {
        $this->get('/api/v1/events/no-such-event')->assertNotFound()->assertHeader('Content-Type', 'application/json')->assertJsonPath('code', 'not_found');
        $this->get('/api/v1/nothing-here')->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->post('/api/v1/events')->assertStatus(405)->assertJsonPath('code', 'method_not_allowed');
    }

    public function test_no_sanctum_spa_cookie_route_is_added_to_the_website(): void
    {
        $this->assertFalse(Route::has('sanctum.csrf-cookie'));
        $this->get('/sanctum/csrf-cookie')->assertNotFound();
    }

    public function test_api_routes_carry_no_session_or_csrf_middleware(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/')) {
                continue;
            }
            $middleware = $route->gatherMiddleware();
            $this->assertNotContains('web', $middleware, $route->uri());
            $this->assertNotContains(\Illuminate\Session\Middleware\StartSession::class, $middleware, $route->uri());
        }
    }

    public function test_website_customer_login_still_uses_the_session(): void
    {
        $user = $this->customer(['email' => 'web@example.test', 'password' => bcrypt('secret-pass')]);

        $this->post('/account/login', ['login' => 'web@example.test', 'password' => 'secret-pass'])->assertRedirect();
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertSame(0, $user->tokens()->count()); // website sign-in never mints API tokens
    }

    public function test_public_website_pages_still_render(): void
    {
        $event = $this->makeEvent();
        $this->makeTicket($event);

        // The event page itself (/events/{slug}) is covered by the existing website tests; on main it leaves an output
        // buffer open (PHPUnit "risky"), a pre-existing quirk documented in docs/mobile/01-current-system-audit.md.
        $this->get('/')->assertOk()->assertSee($event->name);
        $this->get('/events')->assertOk()->assertSee($event->name);
        $this->get('/account/login')->assertOk();
    }
}
