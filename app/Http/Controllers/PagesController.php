<?php

namespace App\Http\Controllers;

use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class PagesController extends Controller
{
    public function home(Request $request)
    {
        $filters = $request->validate([
            'event_name' => ['nullable', 'string', 'max:120'],
            'event_location' => ['nullable', 'string', 'max:120'],
            'event_date' => ['nullable', 'date'],
        ]);

        $eventName = trim((string) ($filters['event_name'] ?? ''));
        $eventLocation = trim((string) ($filters['event_location'] ?? ''));
        $eventDate = $filters['event_date'] ?? null;
        $hasHomeFilters = $eventName !== '' || $eventLocation !== '' || ! empty($eventDate);

        $applyHomeSearch = function ($query) use ($eventName, $eventLocation, $eventDate) {
            $query
                ->when($eventName !== '', function ($subQuery) use ($eventName) {
                    $subQuery->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($eventName).'%']);
                })
                ->when($eventLocation !== '', function ($subQuery) use ($eventLocation) {
                    $value = '%'.mb_strtolower($eventLocation).'%';
                    $subQuery->whereRaw('LOWER(location) LIKE ?', [$value]);
                })
                ->when($eventDate, function ($subQuery) use ($eventDate) {
                    $subQuery->whereDate('event_date', $eventDate);
                });
        };

        $upcomingEvents = Event::query()->standard()
            ->where('status', 'active')
            ->tap($applyHomeSearch)
            ->orderBy('event_date')
            ->orderBy('event_time')
            ->take(6)
            ->get();

        $featuredEvents = Event::query()->standard()
            ->where('status', 'active')
            ->orderBy('event_date')
            ->orderBy('event_time')
            ->take(3)
            ->get();

        $previousEvents = Event::query()->standard()
            ->where('status', Event::ENDED)
            ->tap($applyHomeSearch)
            ->orderByDesc('event_date')
            ->orderByDesc('event_time')
            ->take(6)
            ->get();

        $locations = Event::query()->standard()
            ->whereIn('status', ['active', 'sold_out'])
            ->whereNotNull('location')
            ->where('location', '!=', '')
            ->distinct()
            ->orderBy('location')
            ->pluck('location');

        return view('front.index', compact(
            'upcomingEvents',
            'featuredEvents',
            'previousEvents',
            'locations',
            'eventName',
            'eventLocation',
            'eventDate',
            'hasHomeFilters',
        ));
    }

    public function about()
    {
        return view('front.about');
    }

    public function events()
    {
        $filters = request()->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'when' => ['nullable', 'in:all,upcoming,previous'],
        ]);

        $search = trim((string) ($filters['q'] ?? ''));
        $when = $filters['when'] ?? 'all';

        $applySearch = function ($query) use ($search) {
            if ($search === '') {
                return;
            }

            $lowerSearch = mb_strtolower($search);
            $startsWith = $lowerSearch.'%';
            $contains = '%'.$lowerSearch.'%';

            $query->where(function ($subQuery) use ($contains) {
                $subQuery
                    ->whereRaw('LOWER(name) LIKE ?', [$contains])
                    ->orWhereRaw('LOWER(location) LIKE ?', [$contains]);
            })->orderByRaw(
                "CASE
                    WHEN LOWER(name) LIKE ? THEN 0
                    WHEN LOWER(name) LIKE ? THEN 1
                    WHEN LOWER(location) LIKE ? THEN 2
                    ELSE 3
                END",
                [$startsWith, $contains, $contains]
            );
        };

        $events = Event::query()->standard()
            ->where('status', 'active')
            ->when($when !== 'previous', $applySearch)
            ->when($when === 'previous', fn ($query) => $query->whereRaw('1 = 0'))
            ->orderBy('event_date')
            ->orderBy('event_time')
            ->paginate(12)
            ->withQueryString();

        $previousEvents = Event::query()->standard()
            ->where('status', Event::ENDED)
            ->when($when !== 'upcoming', $applySearch)
            ->when($when === 'upcoming', fn ($query) => $query->whereRaw('1 = 0'))
            ->orderByDesc('event_date')
            ->orderByDesc('event_time')
            ->paginate(12, ['*'], 'previous_page')
            ->withQueryString();

        return view('front.events.index', compact('events', 'previousEvents', 'search', 'when'));
    }

    public function eventShow(Event $event)
    {
        abort_if($event->isArchived(), 404); // archived events are not public
        if ($event->isAccommodation()) {
            return $this->stayShow($event);
        }
        $event->load([
            'tickets' => fn ($query) => $query->whereIn('status', ['active', 'sold_out'])->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")->orderBy('price'),
            'images',
            'lineups',
            'fees',
        ]);

        // "Book accommodation" appears only while a linked accommodation listing is actually bookable.
        $stayLink = $event->linkedStays()->get()->first(fn (Event $l) => $l->staySalesOpen() && $l->stayPeriods()->get()->contains(fn ($p) => $p->isOpenForSale()));

        return view('front.events.show', compact('event', 'stayLink'));
    }

    /** Accommodation listing: choose one published stay period, then units. Prices and stock shown here are re-checked at checkout. */
    private function stayShow(Event $event)
    {
        $event->load(['sourceEvent', 'fees']);
        $open = $event->staySalesOpen();
        $periods = $event->stayPeriods()->get()->filter(fn ($p) => $p->isOpenForSale())->values();
        $types = $event->stayUnitTypes()->where('status', 'on_sale')->get();
        $rates = $event->stayRates()->get();
        $inventory = app(\App\Services\Accommodation\StayInventory::class);

        $cells = [];
        foreach ($periods as $p) {
            $free = $inventory->availability($event, $p);
            foreach ($types as $t) {
                $rate = $rates->first(fn ($r) => (int) $r->stay_period_id === $p->id && (int) $r->stay_unit_type_id === $t->id);
                if ($rate && $rate->isSellable()) {
                    $cells[$p->id][$t->id] = ['price' => (float) $rate->amount, 'free' => (int) ($free[$t->id] ?? 0)];
                }
            }
        }
        // Only periods with at least one bookable type are offered; a type is shown if any offered period sells it.
        $periods = $periods->filter(fn ($p) => ! empty($cells[$p->id]))->values();
        $types = $types->filter(fn ($t) => $periods->contains(fn ($p) => isset($cells[$p->id][$t->id])))->values();
        $selected = $periods->firstWhere('id', (int) request('period'))
            ?? $periods->first(fn ($p) => collect($cells[$p->id])->contains(fn ($c) => $c['free'] > 0)) ?? $periods->first();

        return view('front.stays.show', compact('event', 'open', 'periods', 'types', 'cells', 'selected'));
    }

    public function contact()
    {
        return view('front.contact');
    }

    public function submitContact(Request $request)
    {
        $data = $request->validate([
            'author' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:40'],
            'email' => ['required', 'email', 'max:180'],
            'subject' => ['nullable', 'string', 'max:180'],
            'comment' => ['required', 'string', 'max:3000'],
        ]);

        $recaptcha = app(\App\Services\RecaptchaService::class);
        if ($recaptcha->enabled() && ! $recaptcha->verify($request->input('g-recaptcha-response'), $request->ip())) {
            return back()->withInput()->withErrors(['recaptcha' => 'Please confirm you are not a robot.']);
        }

        $subject = ($data['subject'] ?? null) ?: 'Website Contact Form Message';

        Mail::raw(
            "New contact message from tkthouse.com\n\n"
            . "Name: {$data['author']}\n"
            . "Phone: {$data['phone']}\n"
            . "Email: {$data['email']}\n"
            . "Subject: {$subject}\n\n"
            . "Message:\n{$data['comment']}\n",
            function ($message) use ($data, $subject) {
                $message->to('support@tkthouse.com')
                    ->replyTo($data['email'], $data['author'])
                    ->subject('[TKT House Contact] '.$subject);
            }
        );

        return redirect()->route('front.contact')->with('success', 'Your message has been sent successfully.');
    }

    public function terms()
    {
        return view('front.terms');
    }

    public function privacy()
    {
        return view('front.privacy');
    }

    public function cookie()
    {
        return view('front.cookie');
    }
}
