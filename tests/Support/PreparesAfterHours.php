<?php

namespace Tests\Support;

use App\Models\Event;
use App\Models\StayPeriod;
use App\Models\StayRate;
use App\Models\StaySourceMapping;
use App\Models\StayUnitType;
use App\Models\User;
use App\Services\Accommodation\StayCutover;
use App\Services\Accommodation\StaySetup;
use Spatie\Permission\Models\Permission;

/** Shared steps for the After Hours FIXTURE (synthetic data; times, stock and rates are illustrative test values only). */
trait PreparesAfterHours
{
    protected function cutover(): StayCutover
    {
        return app(StayCutover::class);
    }

    protected function staffWith(array $perms, string $email = null): User
    {
        foreach ($perms as $p) {
            Permission::findOrCreate($p, 'web');
        }

        return tap(User::factory()->create($email ? ['email' => $email] : []), fn ($u) => $u->givePermissionTo($perms));
    }

    protected function listing(): Event
    {
        return Event::where('setup_key', config('accommodation.after_hours.setup_key'))->firstOrFail();
    }

    protected function prepareListing(): Event
    {
        $this->cutover()->prepare('after-hours', null, false);

        return $this->listing();
    }

    /** Organiser decisions as the setup screen would enter them: times, confirmed stock, units, rates. */
    protected function makeReady(Event $listing, User $actor, int $units = 10): void
    {
        foreach (StayPeriod::where('event_id', $listing->id)->get() as $p) {
            $p->update(['starts_at' => $p->start_date->format('Y-m-d').' 14:00:00', 'ends_at' => $p->end_date->format('Y-m-d').' 12:00:00', 'is_confirmed' => true, 'sales_status' => 'open']);
        }
        foreach (StayUnitType::where('event_id', $listing->id)->get() as $t) {
            $t->update(['status' => 'on_sale']);
            app(StaySetup::class)->generateUnits($t, $units, $actor);
            foreach (StayPeriod::where('event_id', $listing->id)->get() as $p) {
                StayRate::updateOrCreate(['stay_unit_type_id' => $t->id, 'stay_period_id' => $p->id], ['event_id' => $listing->id, 'amount' => 1000, 'currency' => 'EGP', 'is_enabled' => true, 'is_suggested' => false]);
            }
        }
    }

    /**
     * The reviewer's work: every proposed stay product granted the Full stay; every other product is admission; accept the
     * proposals and decide the remaining lines explicitly (import, with a recorded quantity where the system cannot prove it).
     */
    protected function reviewAll(Event $listing, User $actor): void
    {
        $cut = $this->cutover();
        $full = StayPeriod::where('event_id', $listing->id)->where('key', 'full-stay')->firstOrFail();
        StaySourceMapping::where('event_id', $listing->id)->whereNotNull('stay_unit_type_id')->where('status', 'proposed')->update(['stay_period_id' => $full->id]);
        $cut->confirmProposed($listing, $actor);
        $cut->markRemainingAsAdmission($listing, $actor);
        $cut->acceptProposals($listing, $actor);
        $rest = $cut->legacyItems($listing)->filter(fn ($r) => (! $r['decision'] || $r['decision']->decision === 'pending' || $r['stale']) && $r['category'] !== 'closed' && $r['state'] !== 'unclassified' && $r['applied'] === 0);
        $rows = $rest->mapWithKeys(fn ($r) => [$r['item']->id => array_filter([
            'decision' => 'import',
            'stay_unit_type_id' => $r['unit_type_id'] ?? StayUnitType::where('event_id', $listing->id)->value('id'),
            'stay_period_id' => $full->id,
            'quantity' => $r['entitled'] === null ? 1 : null, // the reviewer's recorded remaining quantity (test value)
            'reason' => 'Reviewed against the payment record (test).',
        ], fn ($v) => $v !== null)])->all();
        if ($rows) {
            $cut->saveDecisions($listing, $rows, $actor);
        }
    }
}
