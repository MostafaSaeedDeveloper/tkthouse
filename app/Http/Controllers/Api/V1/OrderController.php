<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\OrderIndexRequest;
use App\Http\Resources\Api\V1\OrderResource;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * My Orders (read-only). Ownership is Order::ownedByCustomer — the exact rule of the website portal: orders bound to the
 * account (not placed before the mailbox was proven) plus legacy orders on the verified e-mail. Somebody else's order is a 404.
 *
 * Unlike the website page this endpoint never writes: it does not run the pending-payment expiry sweep; overdue unpaid
 * orders are flagged with payment_overdue instead.
 */
class OrderController extends Controller
{
    public function index(OrderIndexRequest $request): JsonResponse
    {
        $filter = $request->validated('status') ?? 'all';
        $search = trim((string) $request->validated('q', ''));
        $perPage = (int) ($request->validated('per_page') ?? config('mobile.per_page', 12));

        $query = Order::query()->ownedByCustomer($request->user())->with(['items.event', 'paymentAttempts', 'issuedTickets']);

        // Same filter definitions as the website "My Orders" tabs (CustomerDashboardController::orders).
        match ($filter) {
            'paid' => $query->where('status', 'paid'),
            'pending' => $query->whereIn('status', ['pending_payment', 'pending_approval', 'on_hold'])
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_attempts')->whereColumn('payment_attempts.order_id', 'orders.id')->where('payment_attempts.status', 'failed')
                    ->whereNotExists(fn ($open) => $open->selectRaw('1')->from('payment_attempts as pa2')->whereColumn('pa2.order_id', 'orders.id')->where('pa2.status', 'initiated'))),
            'failed' => $query->where('status', 'pending_payment')
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('payment_attempts')->whereColumn('payment_attempts.order_id', 'orders.id')->where('payment_attempts.status', 'failed'))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_attempts as pa3')->whereColumn('pa3.order_id', 'orders.id')->where('pa3.status', 'initiated')),
            'canceled' => $query->whereIn('status', ['canceled', 'cancelled', 'rejected', 'expired']),
            'refunded' => $query->whereIn('status', ['refunded', 'partially_refunded']),
            default => null,
        };

        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
            $query->where(fn ($q) => $q->where('order_number', 'like', $like)
                ->orWhereHas('items', fn ($i) => $i->where('ticket_name', 'like', $like)->orWhereHas('event', fn ($e) => $e->where('name', 'like', $like))));
        }

        $orders = $query->latest()->orderByDesc('id')->paginate($perPage)->withQueryString();

        return OrderResource::collection($orders)->response()->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $orderNumber): JsonResponse
    {
        $order = Order::query()->ownedByCustomer($request->user())->where('order_number', $orderNumber)
            ->with(['items.event', 'customer', 'paymentAttempts', 'issuedTickets.dashboardTicket', 'issuedTickets.orderItem.event', 'issuedTickets.order.customer'])
            ->firstOrFail();

        return OrderResource::make($order)->detailed()->response()->header('Cache-Control', 'no-store');
    }
}
