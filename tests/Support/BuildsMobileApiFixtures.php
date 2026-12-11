<?php

namespace Tests\Support;

use App\Models\Event;
use App\Models\IssuedTicket;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Mobile\MobileTokenIssuer;
use Illuminate\Support\Str;

/** Synthetic fixtures for mobile API tests (in-memory test database only; no real customer data, no gateways). */
trait BuildsMobileApiFixtures
{
    use BuildsOrders;

    protected function customer(array $attributes = []): User
    {
        return User::factory()->create(array_merge(['email_verified_at' => now()], $attributes));
    }

    /** @return array{0: User, 1: string} the user and a plain bearer token, issued the way the API issues them */
    protected function customerWithToken(array $attributes = []): array
    {
        $user = $this->customer($attributes);

        return [$user, app(MobileTokenIssuer::class)->issue($user, 'Test phone')['token']];
    }

    protected function bearer(string $token): static
    {
        // Each real request starts with a fresh guard; in one test the app (and its resolved guards) is reused.
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    /**
     * A paid order with issued tickets. Marking an order paid lets OrderObserver run the real TicketIssuanceService (mail is faked
     * by the tests); for other statuses (e.g. partially_refunded) the same rows are created here, idempotently.
     */
    protected function paidOrderWithTickets(User $user, ?Event $event = null, int $people = 2, array $orderOverrides = []): Order
    {
        $order = $this->makePendingOrder($user, $event ?? $this->makeEvent(), $people);
        $order->forceFill(array_merge(['status' => 'paid', 'paid_at' => now(), 'owner_unverified' => false], $orderOverrides))->save();

        foreach ($order->items()->get() as $item) {
            $number = sprintf('%06d%03d%02d', $order->id, $item->id, 1);
            IssuedTicket::firstOrCreate(['ticket_number' => $number], [
                'order_id' => $order->id, 'order_item_id' => $item->id, 'uuid' => (string) Str::uuid(),
                'holder_name' => $item->holder_name, 'holder_email' => $item->holder_email, 'holder_phone' => $item->holder_phone,
                'ticket_name' => $item->ticket_name, 'ticket_price' => $item->ticket_price, 'seat_index' => 1,
            ]);
            Ticket::firstOrCreate(['ticket_number' => $number], [
                'order_id' => $order->id, 'order_item_id' => $item->id, 'event_id' => $item->event_id, 'name' => $item->ticket_name,
                'price' => $item->ticket_price, 'status' => 'not_checked_in', 'qr_payload' => $number,
                'holder_name' => $item->holder_name, 'holder_email' => $item->holder_email, 'issued_at' => now(),
            ]);
        }

        return $order->fresh();
    }
}
