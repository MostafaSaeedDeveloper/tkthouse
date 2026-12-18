<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\TicketIndexRequest;
use App\Http\Resources\Api\V1\TicketResource;
use App\Models\Event;
use App\Models\IssuedTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * My Tickets (read-only). Same ownership rule as the website ticket pages: IssuedTicket::ownedByCustomer — tickets of the
 * customer's own paid (or partly refunded) orders, plus tickets issued to their verified e-mail as a holder. The QR payload
 * is only returned by show(), only for an owned ticket, and only while the website would display the QR.
 */
class TicketController extends Controller
{
    private const RELATIONS = ['order.customer', 'dashboardTicket', 'orderItem.event'];

    public function index(TicketIndexRequest $request): JsonResponse
    {
        $when = $request->validated('when') ?? 'upcoming';
        $query = IssuedTicket::query()->ownedByCustomer($request->user())->with(self::RELATIONS);

        // "Past" = events an admin marked as ended; the date alone decides nothing (same as the website).
        if ($when === 'upcoming') {
            $query->whereHas('orderItem.event', fn ($e) => $e->where('status', '!=', Event::ENDED));
        } elseif ($when === 'past') {
            $query->where(fn ($q) => $q->whereHas('orderItem.event', fn ($e) => $e->where('status', Event::ENDED))->orWhereDoesntHave('orderItem.event'));
        }

        $tickets = $query->orderByDesc('id')->get();

        return TicketResource::collection($tickets)->additional(['meta' => ['total' => $tickets->count(), 'when' => $when]])
            ->response()->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        $ticket = IssuedTicket::query()->ownedByCustomer($request->user())->where('uuid', $uuid)->with(self::RELATIONS)->firstOrFail();

        return TicketResource::make($ticket)->withQr()->response()->header('Cache-Control', 'no-store, private');
    }
}
