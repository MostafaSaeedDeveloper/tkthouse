<?php

namespace App\Services\Account;

use App\Models\AccountDeletionRequest;
use App\Models\PaymentRefund;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Works out everything a deletion request touches: the customer's records, what will be erased, anonymised or kept,
 * and what currently BLOCKS completion (tickets for events that have not happened yet, unfinished orders, refunds in
 * progress). Read-only. Plain queries (no models) so nothing here can trigger business logic.
 */
class AccountDeletionAnalyzer
{
    /** Orders that can still change state (payment, approval). */
    public const OPEN_ORDER_STATUSES = ['pending_payment', 'pending_approval', 'on_hold'];

    /** Orders whose tickets are valid for entry. */
    public const VALID_ORDER_STATUSES = ['paid', 'partially_refunded'];

    /**
     * @return array{
     *   user: ?object, emails: list<string>, customer_ids: list<int>, order_ids: list<int>, attempt_ids: list<int>,
     *   ticket_ids: list<int>, issued_ticket_ids: list<int>, item_ids: list<int>,
     *   holder_elsewhere: array{tickets: list<int>, issued: list<int>, items: list<int>}
     * }
     */
    public function scope(AccountDeletionRequest $request): array
    {
        $user = $request->user_id ? DB::table('users')->where('id', $request->user_id)->first() : null;
        $emails = collect([$user?->email, $request->email])
            ->filter(fn ($e) => is_string($e) && str_contains($e, '@') && ! str_ends_with(mb_strtolower($e), '@deleted.invalid'))
            ->map(fn ($e) => mb_strtolower(trim($e)))->unique()->values();

        $customerIds = $emails->isEmpty() ? collect() : DB::table('customers')->whereIn(DB::raw('LOWER(email)'), $emails->all())->pluck('id');

        $orderIds = DB::table('orders')
            ->where(function ($q) use ($user, $customerIds) {
                $q->whereRaw('1 = 0');
                if ($user) {
                    $q->orWhere('user_id', $user->id);
                }
                if ($customerIds->isNotEmpty()) {
                    $q->orWhereIn('customer_id', $customerIds->all());
                }
            })->pluck('id'); // includes soft-deleted orders: their data is the customer's too

        $itemIds = DB::table('order_items')->whereIn('order_id', $orderIds->all())->pluck('id');
        $ticketIds = DB::table('tickets')->whereIn('order_id', $orderIds->all())->pluck('id');
        $issuedIds = DB::table('issued_tickets')->whereIn('order_id', $orderIds->all())->pluck('id');
        $attemptIds = DB::table('payment_attempts')->whereIn('order_id', $orderIds->all())->pluck('id');

        // The customer as a ticket HOLDER on someone else's order (a friend bought them a ticket).
        $elsewhere = fn (string $table) => $emails->isEmpty() ? collect() : DB::table($table)
            ->whereIn(DB::raw('LOWER(holder_email)'), $emails->all())
            ->whereNotIn('order_id', $orderIds->all())->pluck('id');

        return [
            'user' => $user,
            'emails' => $emails->all(),
            'customer_ids' => $customerIds->map(fn ($i) => (int) $i)->all(),
            'order_ids' => $orderIds->map(fn ($i) => (int) $i)->all(),
            'item_ids' => $itemIds->map(fn ($i) => (int) $i)->all(),
            'ticket_ids' => $ticketIds->map(fn ($i) => (int) $i)->all(),
            'issued_ticket_ids' => $issuedIds->map(fn ($i) => (int) $i)->all(),
            'attempt_ids' => $attemptIds->map(fn ($i) => (int) $i)->all(),
            'holder_elsewhere' => [
                'tickets' => $elsewhere('tickets')->map(fn ($i) => (int) $i)->all(),
                'issued' => $elsewhere('issued_tickets')->map(fn ($i) => (int) $i)->all(),
                'items' => $elsewhere('order_items')->map(fn ($i) => (int) $i)->all(),
            ],
        ];
    }

    /**
     * What stops the deletion from being completed NOW. Each blocker is a documented operational dependency; the
     * request is put on hold with a follow-up date instead of being marked completed.
     *
     * @return list<array{code: string, label: string, count: int, until: ?string}>
     */
    public function blockers(array $scope): array
    {
        $today = now()->toDateString();
        $blockers = [];

        // Valid tickets for events that have not ended (bought by the customer, or held by them on someone else's order).
        $upcoming = $this->upcomingTicketEvents($scope, $today);
        if ($upcoming->isNotEmpty()) {
            $blockers[] = [
                'code' => 'upcoming_tickets',
                'label' => 'Valid tickets for events that have not happened yet. Their holder details are needed at the door until the event is over.',
                'count' => (int) $upcoming->sum('tickets'),
                'until' => (string) $upcoming->max('ends_on'),
            ];
        }

        $openOrders = DB::table('orders')->whereIn('id', $scope['order_ids'])->whereNull('deleted_at')
            ->whereIn('status', self::OPEN_ORDER_STATUSES)->count();
        if ($openOrders > 0) {
            $blockers[] = ['code' => 'open_orders', 'label' => 'Orders still awaiting payment or approval. They must be paid, canceled or expire first.', 'count' => $openOrders, 'until' => null];
        }

        $openRefunds = DB::table('payment_refunds')->whereIn('order_id', $scope['order_ids'])
            ->where(fn ($q) => $q->whereIn('status', PaymentRefund::IN_FLIGHT)->orWhere('awaiting_approval', true))->count();
        if ($openRefunds > 0) {
            $blockers[] = ['code' => 'open_refunds', 'label' => 'Refunds that are still being processed. They must finish so the customer gets their money.', 'count' => $openRefunds, 'until' => null];
        }

        return $blockers;
    }

    /** @return Collection<int, object{event_id: int, ends_on: string, tickets: int}> */
    private function upcomingTicketEvents(array $scope, string $today): Collection
    {
        $ends = DB::raw('COALESCE(events.end_date, events.event_date)');

        $dashboard = DB::table('tickets')
            ->join('events', 'events.id', '=', 'tickets.event_id')
            ->leftJoin('orders', 'orders.id', '=', 'tickets.order_id')
            ->where(fn ($q) => $q->whereIn('tickets.id', $scope['ticket_ids'])->orWhereIn('tickets.id', $scope['holder_elsewhere']['tickets']))
            ->whereNull('tickets.deleted_at')
            ->where('tickets.status', '!=', 'canceled')
            ->where(fn ($q) => $q->whereNull('tickets.order_id')->orWhereIn('orders.status', self::VALID_ORDER_STATUSES))
            ->where($ends, '>=', $today)
            ->groupBy('tickets.event_id')
            ->selectRaw('tickets.event_id as event_id, MAX(COALESCE(events.end_date, events.event_date)) as ends_on, COUNT(*) as tickets')
            ->get();

        $issued = DB::table('issued_tickets')
            ->join('order_items', 'order_items.id', '=', 'issued_tickets.order_item_id')
            ->join('events', 'events.id', '=', 'order_items.event_id')
            ->join('orders', 'orders.id', '=', 'issued_tickets.order_id')
            ->where(fn ($q) => $q->whereIn('issued_tickets.id', $scope['issued_ticket_ids'])->orWhereIn('issued_tickets.id', $scope['holder_elsewhere']['issued']))
            ->whereIn('orders.status', self::VALID_ORDER_STATUSES)
            ->whereNull('orders.deleted_at')
            ->where($ends, '>=', $today)
            ->groupBy('order_items.event_id')
            ->selectRaw('order_items.event_id as event_id, MAX(COALESCE(events.end_date, events.event_date)) as ends_on, COUNT(*) as tickets')
            ->get();

        // The two ticket tables describe the same seats in different flows: count per event, taking the larger.
        return $dashboard->concat($issued)->groupBy('event_id')->map(fn (Collection $rows, $eventId) => (object) [
            'event_id' => (int) $eventId,
            'ends_on' => (string) $rows->max('ends_on'),
            'tickets' => (int) $rows->max('tickets'),
        ])->values();
    }

    /** Numbers and lists for the admin detail page. */
    public function summary(AccountDeletionRequest $request): array
    {
        $scope = $this->scope($request);
        $orders = DB::table('orders')->whereIn('id', $scope['order_ids']);

        return [
            'scope' => $scope,
            'blockers' => $this->blockers($scope),
            'orders_total' => (clone $orders)->count(),
            'orders_paid' => (clone $orders)->whereIn('status', ['paid', 'partially_refunded', 'refunded'])->count(),
            'orders' => (clone $orders)->orderByDesc('id')->limit(50)
                ->get(['id', 'order_number', 'status', 'total_amount', 'created_at', 'deleted_at', 'invoice_number']),
            'tickets_total' => count($scope['ticket_ids']) + count($scope['issued_ticket_ids']),
            'holder_elsewhere' => count($scope['holder_elsewhere']['tickets']) + count($scope['holder_elsewhere']['issued']),
            'payments' => DB::table('payment_attempts')->whereIn('id', $scope['attempt_ids'])->orderByDesc('id')->limit(50)
                ->get(['id', 'order_id', 'provider', 'method_code', 'amount', 'currency', 'status', 'created_at']),
            'refunds' => DB::table('payment_refunds')->whereIn('order_id', $scope['order_ids'])->orderByDesc('id')->limit(50)
                ->get(['id', 'order_id', 'status', 'amount_minor', 'currency', 'awaiting_approval', 'created_at']),
            'devices' => $scope['user'] ? DB::table('mobile_devices')->where('user_id', $scope['user']->id)->whereNull('invalidated_at')->count() : 0,
            'app_tokens' => $scope['user'] ? DB::table('personal_access_tokens')->where('tokenable_type', \App\Models\User::class)->where('tokenable_id', $scope['user']->id)->count() : 0,
        ];
    }

    /**
     * The data matrix shown to staff and documented in docs/mobile/14: what happens to each kind of record.
     *
     * @return list<array{data: string, where: string, action: string, why: string}>
     */
    public static function matrix(): array
    {
        return [
            ['data' => 'Name, username, e-mail, phone, password, profile photo, last login IP', 'where' => 'users', 'action' => 'anonymise', 'why' => 'The row stays (orders point to it) but holds no personal data and can never sign in again.'],
            ['data' => 'App tokens, push devices, notification settings, push log, app idempotency keys', 'where' => 'personal_access_tokens, mobile_*', 'action' => 'delete', 'why' => 'Only needed while the account exists.'],
            ['data' => 'Web sessions, remember-me, password reset links', 'where' => 'sessions, users.remember_token, password_reset_tokens', 'action' => 'delete', 'why' => 'Signs the account out everywhere.'],
            ['data' => 'Buyer name, e-mail, phone, address', 'where' => 'customers', 'action' => 'anonymise', 'why' => 'Orders keep their buyer link for accounting, without contact details.'],
            ['data' => 'Ticket holder names, e-mails, phones, gender, social profile (on the customer\'s orders, and the customer as holder on other orders)', 'where' => 'order_items, tickets, issued_tickets', 'action' => 'anonymise', 'why' => 'Only after the events are over (otherwise the request is put on hold).'],
            ['data' => 'Order numbers, amounts, fees, discounts, statuses, dates, invoice numbers and snapshots', 'where' => 'orders', 'action' => 'retain', 'why' => 'Tax and accounting records. They carry no contact details after anonymisation.'],
            ['data' => 'Payment attempts, gateway references, refunds, webhook payloads, imported transactions', 'where' => 'payment_attempts, payment_refunds, webhook_events, external_transactions', 'action' => 'retain (redacted)', 'why' => 'Needed for reconciliation, refunds and disputes. Known names, e-mails and phones are removed from their text and JSON.'],
            ['data' => 'Ticket numbers, check-in and scan history', 'where' => 'tickets, issued_tickets, scan_logs', 'action' => 'retain (redacted)', 'why' => 'Door and fraud records; holder details removed.'],
            ['data' => 'Audit history (activity log, staff notifications, order assignment notes)', 'where' => 'activity_log, notifications, order_assignments', 'action' => 'retain (redacted)', 'why' => 'Accountability for staff actions; the customer\'s identifiers are removed.'],
            ['data' => 'The deletion request and its review history', 'where' => 'account_deletion_requests, account_deletion_request_events', 'action' => 'retain (minimised)', 'why' => 'Proof the request was handled. The e-mail is kept only masked plus a one-way hash.'],
        ];
    }
}
