<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\StayActivity;
use App\Models\StayPeriod;
use App\Models\StayReservation;
use App\Models\StayUnit;
use App\Models\StayUnitType;
use App\Models\User;
use App\Services\Accommodation\StayCutover;
use App\Services\Accommodation\StayInventory;
use App\Services\Accommodation\StayOperations;
use App\Services\Accommodation\StaySetup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Accommodation admin: listing setup (periods, unit types, units, rates, readiness, sales switch), bookings, the reservation
 * view (the ONLY place arrival / departure is recorded) and the After Hours review & cutover. Separate from the ticket scanner,
 * which is not touched. Every action is a POST behind its own permission; GET pages never change state.
 */
class AccommodationController extends Controller
{
    public function __construct(private readonly StaySetup $setup, private readonly StayCutover $cutover, private readonly StayOperations $ops) {}

    /* ------------------------------------------------------------------ scoping */

    /** Staff limited to specific events (user_managed_events) see those listings and the listings linked to them. */
    private function visibleListings(?User $user)
    {
        $q = Event::query()->where('event_type', Event::TYPE_ACCOMMODATION);
        $ids = $user?->managedEvents?->pluck('id')->all() ?? [];
        if ($ids !== []) {
            $q->where(fn ($w) => $w->whereIn('id', $ids)->orWhereIn('source_event_id', $ids));
        }

        return $q;
    }

    private function authorizeListing(Request $request, Event $event): void
    {
        abort_unless($event->isAccommodation(), 404);
        abort_unless($this->visibleListings($request->user())->whereKey($event->id)->exists(), 404);
    }

    private function back(string $anchor = ''): \Illuminate\Http\RedirectResponse
    {
        return redirect()->to(url()->previous().$anchor);
    }

    /* ------------------------------------------------------------------ listings */

    public function index(Request $request)
    {
        $listings = $this->visibleListings($request->user())->with('sourceEvent')->latest('id')->get();
        $stats = StayReservation::query()->whereIn('event_id', $listings->pluck('id'))
            ->selectRaw('event_id, status, count(*) as n, sum(price) as amount')->groupBy('event_id', 'status')->get()->groupBy('event_id');
        $units = StayUnit::query()->whereIn('event_id', $listings->pluck('id'))->where('is_active', true)
            ->selectRaw('event_id, count(*) as n')->groupBy('event_id')->pluck('n', 'event_id');

        return view('admin.accommodation.index', compact('listings', 'stats', 'units'));
    }

    /* ------------------------------------------------------------------ setup */

    public function setup(Request $request, Event $event)
    {
        $this->authorizeListing($request, $event);
        $event->load(['sourceEvent']);
        $periods = $event->stayPeriods()->get();
        $types = $event->stayUnitTypes()->with(['units' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')])->get();
        $rates = $event->stayRates()->get()->groupBy('stay_unit_type_id')->map(fn ($r) => $r->keyBy('stay_period_id'));
        $busyUnitIds = StayReservation::query()->where('event_id', $event->id)
            ->whereIn('status', [StayReservation::HELD, StayReservation::CONFIRMED, StayReservation::CHECKED_IN])
            ->whereNotNull('stay_unit_id')->pluck('stay_unit_id')->flip();
        $readiness = $this->setup->readiness($event);
        $preview = $this->setup->preview($event);
        $sourcePrices = \App\Models\StaySourceMapping::query()->where('event_id', $event->id)->with('sourceTicket')->get()
            ->filter(fn ($m) => $m->stay_unit_type_id && $m->sourceTicket)->groupBy('stay_unit_type_id');
        $activity = StayActivity::query()->where('event_id', $event->id)->whereNull('stay_reservation_id')->with('actor')->latest("id")->limit(8)->get();

        $legacyOpen = $event->setup_key ? $this->cutover->lockAndListSellableLegacyOffers($event, lock: false) : [];

        return view('admin.accommodation.setup', compact('event', 'periods', 'types', 'rates', 'busyUnitIds', 'readiness', 'preview', 'sourcePrices', 'activity', 'legacyOpen'));
    }

    public function savePeriods(Request $request, Event $event)
    {
        $this->authorizeListing($request, $event);
        $rows = array_values(array_filter((array) $request->input('periods', []), fn ($r) => is_array($r) && (trim((string) ($r['name'] ?? '')) !== '' || ! empty($r['id']))));
        $this->setup->savePeriods($event, $rows, $request->user());

        return $this->back('#periods')->with('success', 'Stay periods saved.');
    }

    public function applyTimes(Request $request, Event $event)
    {
        $this->authorizeListing($request, $event);
        $data = $request->validate([
            'arrival_time' => ['required', 'date_format:H:i'],
            'departure_time' => ['required', 'date_format:H:i'],
            'only_missing' => ['nullable', 'boolean'],
        ]);
        $n = $this->setup->applyCommonTimes($event, $data['arrival_time'], $data['departure_time'], $request->user(), $request->boolean('only_missing'));

        return $this->back('#periods')->with('success', "Times applied to {$n} period(s). Review each period, then confirm it.");
    }

    public function saveTypes(Request $request, Event $event)
    {
        $this->authorizeListing($request, $event);
        $rows = array_values(array_filter((array) $request->input('types', []), fn ($r) => is_array($r) && (trim((string) ($r['name'] ?? '')) !== '' || ! empty($r['id']))));
        $this->setup->saveUnitTypes($event, $rows, $request->user());

        return $this->back('#types')->with('success', 'Unit types saved.');
    }

    public function generateUnits(Request $request, Event $event, StayUnitType $type)
    {
        $this->authorizeListing($request, $event);
        abort_unless((int) $type->event_id === (int) $event->id, 404);
        $data = $request->validate(['count' => ['required', 'integer', 'min:0', 'max:1000'], 'prefix' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9-]+$/']]);
        $r = $this->setup->generateUnits($type, (int) $data['count'], $request->user(), $data['prefix'] ?? null);

        return $this->back('#types')->with('success', "{$type->name}: ".collect($r)->map(fn ($v, $k) => is_array($v) ? count($v)." {$k}" : "{$v} {$k}")->implode(', ').'.');
    }

    public function importUnits(Request $request, Event $event, StayUnitType $type)
    {
        $this->authorizeListing($request, $event);
        abort_unless((int) $type->event_id === (int) $event->id, 404);
        $data = $request->validate(['codes' => ['required', 'string', 'max:20000']]);
        $r = $this->setup->importUnitCodes($type, $data['codes'], $request->user());

        return $this->back('#types')->with('success', "{$type->name}: ".collect($r)->map(fn ($v, $k) => is_array($v) ? count($v)." {$k}" : "{$v} {$k}")->implode(', ').'.');
    }

    public function saveRates(Request $request, Event $event)
    {
        $this->authorizeListing($request, $event);
        $this->setup->saveRates($event, (array) $request->input('rates', []), $request->user());

        return $this->back('#rates')->with('success', 'Rates saved. Empty cells are not available (never free).');
    }

    public function sales(Request $request, Event $event)
    {
        $this->authorizeListing($request, $event);
        $action = $request->validate(['action' => ['required', 'in:open,pause,resume']])['action'];
        if ($action === 'open') {
            $this->setup->openSales($event, $request->user());
        } elseif ($action === 'pause') {
            $this->setup->pause($event, $request->user(), 'admin');
        } else {
            $this->setup->resume($event, $request->user());
        }

        return $this->back()->with('success', match ($action) {
            'open' => 'Sales are open. The booking page is live.',
            'pause' => 'New stay sales are paused. Confirmed bookings, history and vouchers are unchanged.',
            default => 'Stay sales resumed.',
        });
    }

    /* ------------------------------------------------------------------ bookings */

    private function bookingsQuery(Request $request, ?Event $event)
    {
        $listingIds = $event ? [$event->id] : $this->visibleListings($request->user())->pluck('id')->all();
        $q = StayReservation::query()->whereIn('event_id', $listingIds)->with(['event', 'order.customer', 'unitType', 'unit', 'period']);
        if ($p = $request->integer('period')) {
            $q->where('stay_period_id', $p);
        }
        if ($t = $request->integer('type')) {
            $q->where('stay_unit_type_id', $t);
        }
        if ($s = $request->input('status')) {
            $q->where('status', $s);
        }
        if ($src = $request->input('source')) {
            $q->where('source', $src);
        }
        if ($pay = $request->input('payment')) {
            $q->whereHas('order', fn ($o) => $o->where('status', $pay));
        }
        if ($d = $request->input('date')) {
            // stays that are in progress on that local date (half-open)
            $day = \Carbon\CarbonImmutable::parse($d, config('app.timezone'))->startOfDay();
            $q->where('starts_at', '<', $day->addDay())->where('ends_at', '>', $day);
        }
        if ($term = trim((string) $request->input('q'))) {
            $q->where(function ($w) use ($term) {
                $w->where('booking_reference', 'like', "%{$term}%")
                    ->orWhereHas('order', fn ($o) => $o->where('order_number', 'like', "%{$term}%")
                        ->orWhereHas('customer', fn ($c) => $c->where('first_name', 'like', "%{$term}%")->orWhere('last_name', 'like', "%{$term}%")
                            ->orWhere('email', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%")))
                    ->orWhereHas('unit', fn ($u) => $u->where('code', 'like', "%{$term}%"));
            });
        }

        return $q->orderBy('starts_at')->orderBy('id');
    }

    public function bookings(Request $request, ?Event $event = null)
    {
        if ($event) {
            $this->authorizeListing($request, $event);
        }
        $reservations = $this->bookingsQuery($request, $event)->paginate(50)->withQueryString();
        $listings = $this->visibleListings($request->user())->orderBy('name')->get();
        $periods = $event ? $event->stayPeriods()->get() : collect();
        $types = $event ? $event->stayUnitTypes()->get() : collect();
        $totals = $event ? $this->totals($event) : null;

        return view('admin.accommodation.bookings', compact('reservations', 'event', 'listings', 'periods', 'types', 'totals'));
    }

    /** Accommodation totals: units and stay revenue, separate from admission attendee counts (never double counted). */
    private function totals(Event $event): array
    {
        $rows = StayReservation::query()->where('event_id', $event->id)->get(['status', 'price', 'source', 'stay_period_id', 'stay_unit_type_id']);
        $committed = $rows->whereIn('status', StayReservation::COMMITTED);

        return [
            'units_booked' => $committed->count(),
            'checked_in' => $rows->where('status', StayReservation::CHECKED_IN)->count(),
            'checked_out' => $rows->where('status', StayReservation::CHECKED_OUT)->count(),
            'held' => $rows->where('status', StayReservation::HELD)->count(),
            'conflicts' => $rows->where('status', StayReservation::CONFLICT)->count(),
            // Imported historical stays were paid through the old After Hours products: their money is already in that event's revenue.
            'revenue_new' => (float) $committed->where('source', StayReservation::SOURCE_CHECKOUT)->sum('price'),
            'legacy_units' => $committed->where('source', StayReservation::SOURCE_LEGACY)->count(),
            'active_units' => StayUnit::query()->where('event_id', $event->id)->where('is_active', true)->count(),
        ];
    }

    public function export(Request $request, ?Event $event = null): StreamedResponse
    {
        if ($event) {
            $this->authorizeListing($request, $event);
        }
        $query = $this->bookingsQuery($request, $event);
        $name = 'stay-bookings-'.($event?->slug ?? 'all').'-'.now()->format('Ymd-His').'.csv';
        StayActivity::record('bookings_exported', ['event_id' => $event?->id, 'actor_user_id' => $request->user()->id, 'properties' => ['filters' => $request->except('_token')]]);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Booking reference', 'Listing', 'Order', 'Order status', 'Booking contact', 'Email', 'Phone', 'Unit type', 'Unit', 'Period', 'Arrival (local)', 'Departure (local)', 'Price', 'Currency', 'Stay status', 'Source', 'Checked in', 'Checked out']);
            $query->chunk(500, function ($rows) use ($out) {
                foreach ($rows as $r) {
                    $o = $r->order;
                    fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, [
                        $r->booking_reference, $r->event?->name, $o?->order_number, $o?->status, trim(($o?->customer?->first_name ?? '').' '.($o?->customer?->last_name ?? '')), $o?->customer?->email, $o?->customer?->phone,
                        $r->snap('unit_type_name', $r->unitType?->name), $r->unit?->code ?? '—', $r->snap('period_name', $r->period?->name),
                        $r->snap('local_check_in'), $r->snap('local_check_out'), number_format((float) $r->price, 2, '.', ''), $r->currency, $r->status, $r->source,
                        $r->checked_in_at?->format('Y-m-d H:i'), $r->checked_out_at?->format('Y-m-d H:i'),
                    ]));
                }
            });
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function reservation(Request $request, StayReservation $reservation)
    {
        $this->authorizeListing($request, $reservation->event);
        $reservation->load(['event', 'order.customer', 'orderItem', 'unitType', 'unit', 'period', 'activity.actor']);
        $freeUnits = collect();
        if (in_array($reservation->status, [StayReservation::CONFIRMED, StayReservation::CONFLICT, StayReservation::HELD], true)) {
            $inventory = app(StayInventory::class);
            $freeUnits = StayUnit::query()->where('event_id', $reservation->event_id)->where('stay_unit_type_id', $reservation->stay_unit_type_id)
                ->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get()
                ->reject(fn ($u) => $inventory->blockingQuery([$u->id], $reservation->starts_at, $reservation->ends_at, $reservation->id)->exists())->values();
        }
        $actions = collect(StayOperations::TRANSITIONS)->filter(fn ($t) => in_array($reservation->status, $t[0], true))->keys();

        return view('admin.accommodation.reservation', compact('reservation', 'freeUnits', 'actions'));
    }

    public function transition(Request $request, StayReservation $reservation)
    {
        $this->authorizeListing($request, $reservation->event);
        $data = $request->validate(['action' => ['required', 'in:check_in,check_out,cancel,no_show'], 'note' => ['nullable', 'string', 'max:500']]);
        // Cancelling is a booking decision (manage); handover / return / no-show are front-desk operations (operate).
        abort_unless($request->user()->can($data['action'] === 'cancel' ? 'accommodation.manage' : 'accommodation.operate'), 403);
        $this->ops->transition($reservation, $data['action'], $request->user(), $data['note'] ?? null);

        return redirect()->route('admin.accommodation.reservations.show', $reservation)->with('success', match ($data['action']) {
            'check_in' => 'Handover recorded.', 'check_out' => 'Return recorded.', 'cancel' => 'Booking cancelled. The unit is free again for that period.', default => 'Marked as no-show.',
        });
    }

    public function assign(Request $request, StayReservation $reservation)
    {
        $this->authorizeListing($request, $reservation->event);
        $data = $request->validate(['stay_unit_id' => ['required', 'integer']]);
        $this->ops->assignUnit($reservation, (int) $data['stay_unit_id'], $request->user());

        return redirect()->route('admin.accommodation.reservations.show', $reservation)->with('success', 'Unit assigned.');
    }

    /** Staff view of a voucher QR: READ-ONLY. Scanning it never changes anything; actions stay on the reservation page. */
    public function voucher(Request $request, string $token)
    {
        $reservation = StayReservation::query()->where('voucher_token', $token)->first();
        abort_unless($reservation && $this->visibleListings($request->user())->whereKey($reservation->event_id)->exists(), 404);

        return redirect()->route('admin.accommodation.reservations.show', $reservation);
    }

    /* ------------------------------------------------------------------ After Hours review & cutover */

    public function review(Request $request, Event $event)
    {
        $this->authorizeListing($request, $event);
        abort_unless($event->setup_key !== null, 404);
        $event->load('sourceEvent');
        $mappings = \App\Models\StaySourceMapping::query()->where('event_id', $event->id)->with(['sourceTicket', 'unitType', 'period'])->orderBy('id')->get();
        $items = $this->cutover->legacyItems($event);
        $totals = $this->cutover->auditTotals($event);
        $products = $event->sourceEvent ? $this->cutover->sourceProducts($event->sourceEvent)->keyBy('id') : collect();
        $checklist = $this->cutover->checklist($event);
        $readiness = $this->setup->readiness($event);
        $drift = $this->cutover->drift($event);
        $periods = $event->stayPeriods()->get();
        $types = $event->stayUnitTypes()->get();
        $preview = $event->sourceEvent ? $this->cutover->prepare(null, $event->source_event_id, true) : null;
        $driftedIds = $this->cutover->driftedMappingIds($event);
        $foreignMappings = $this->cutover->foreignMappings($event);
        $textGroups = $this->cutover->textGroups($items);

        return view('admin.accommodation.review', compact('event', 'mappings', 'items', 'totals', 'products', 'checklist', 'readiness', 'drift', 'periods', 'types', 'preview', 'driftedIds', 'foreignMappings', 'textGroups'));
    }

    public function reviewAction(Request $request, Event $event)
    {
        $this->authorizeListing($request, $event);
        abort_unless($event->setup_key !== null, 404);
        // Every action the page posts is listed here AND handled below (the two must agree); each has its own validation.
        $actions = ['mappings', 'confirm_proposed', 'admission_rest', 'release_foreign', 'text_group', 'decisions', 'accept_proposals', 'apply', 'activate', 'rollback', 'refresh'];
        $action = $request->validate(['action' => ['required', \Illuminate\Validation\Rule::in($actions)]])['action'];
        $user = $request->user();
        if (in_array($action, ['activate', 'rollback', 'release_foreign'], true)) { // these can change a product's sale status
            abort_unless($user->can('accommodation.cutover'), 403);
        }

        $message = match ($action) {
            'mappings' => (function () use ($event, $user, $request) {
                $data = $request->validate(['mappings' => ['required', 'array'], 'mappings.*' => ['array'], 'mappings.*.status' => ['nullable', 'in:proposed,confirmed,rejected'],
                    'mappings.*.stay_unit_type_id' => ['nullable', 'integer'], 'mappings.*.stay_period_id' => ['nullable', 'integer'], 'mappings.*.reason' => ['nullable', 'string', 'max:500'],
                    'mappings.*.acknowledge' => ['nullable', 'boolean'], 'mappings_reason' => ['nullable', 'string', 'max:500']]);
                // A row's own reason, else the form's shared "reason for these changes".
                $rows = collect($data['mappings'])->map(fn ($r) => array_merge($r, ['reason' => ($r['reason'] ?? null) ?: ($data['mappings_reason'] ?? null)]))->all();
                $this->cutover->saveMappings($event, $rows, $user);

                return 'Classification saved.';
            })(),
            'release_foreign' => $this->cutover->releaseForeignMappings($event, $user).' mapping(s) to another event\'s product released. That event\'s products keep (or get back) their own status.',
            'confirm_proposed' => $this->cutover->confirmProposed($event, $user).' proposed mapping(s) confirmed.',
            'admission_rest' => $this->cutover->markRemainingAsAdmission($event, $user).' product(s) classified as admission (not accommodation).',
            'text_group' => (function () use ($event, $user, $request) {
                $data = $request->validate(['text' => ['required', 'string', 'max:255'], 'items' => ['required', 'array', 'min:1'], 'items.*' => ['integer'],
                    'decision' => ['required', 'in:import,skip'], 'stay_unit_type_id' => ['nullable', 'integer'], 'stay_period_id' => ['nullable', 'integer'], 'reason' => ['required', 'string', 'max:500']]);

                return $this->cutover->decideTextGroup($event, $data['text'], $data['items'], \Illuminate\Support\Arr::only($data, ['decision', 'stay_unit_type_id', 'stay_period_id', 'reason']), $user).' unlinked line(s) decided.';
            })(),
            'decisions' => $this->cutover->saveDecisions($event, (array) $request->input('decisions', []), $user).' decision(s) saved.',
            'accept_proposals' => $this->cutover->acceptProposals($event, $user).' proposed decision(s) accepted. Lines marked “review” still need a decision.',
            'apply' => (function () use ($event, $user) {
                $r = $this->cutover->applyLegacy($event, $user);

                return "{$r['applied']} unit(s) attached to existing orders, {$r['already']} already attached".($r['conflicts'] ? '. Shortages: '.implode(' ', $r['conflicts']) : '.');
            })(),
            'activate' => (function () use ($event, $user, $request) {
                $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Tick the confirmation box to activate.']);
                $r = $this->cutover->activate($event, $user);

                return 'Activated. '.count($r['retired']).' mapped old offer(s) retired from new sales; everything else on the source event is unchanged.';
            })(),
            'rollback' => (function () use ($event, $user, $request) {
                $r = $this->cutover->rollback($event, $user, $request->boolean('reopen_legacy'));

                return 'New stay sales paused.'.($r['restored'] ? ' Old offers reopened: #'.implode(', #', $r['restored']).'. To sell stays again, run the activation (it retires them again).' : '')
                    .($r['restore_refused'] ? ' '.$r['restore_refused'] : '').' Stay data kept.';
            })(),
            'refresh' => (function () use ($event, $user) {
                $r = $this->cutover->prepare(null, $event->source_event_id, false, $user);

                return 'Re-checked the source: '.collect($r['totals'])->map(fn ($n, $k) => "$k $n")->implode(', ').'.';
            })(),
        };

        return redirect()->route('admin.accommodation.review', $event)->with('success', $message);
    }
}
