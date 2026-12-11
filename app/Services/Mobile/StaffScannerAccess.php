<?php

namespace App\Services\Mobile;

use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Who may use the staff scanner in the app, and for which events. The rule is the website scanner's own:
 *  - an ACTIVE account with the "scanner.access" permission (the website's scanner routes require exactly that), and
 *  - if the account manages events (user_managed_events), only those events; otherwise every event, as on the website.
 * Granting the permission is done in the dashboard (Scanners / roles); the app never decides it.
 *
 * Staff tokens are separate from customer tokens: they carry only the "staff-scanner" ability, so they can never call a
 * customer endpoint, and customer tokens can never call a staff endpoint.
 */
class StaffScannerAccess
{
    public const ABILITY = 'staff-scanner';

    public const NAME_PREFIX = 'staff-scanner:';

    public function allowed(?User $user): bool
    {
        return $user !== null && $user->is_active !== false && $user->can('scanner.access');
    }

    /** @return array{token: string, token_type: string, expires_at: string} */
    public function issue(User $user, ?string $deviceName): array
    {
        if (! $this->allowed($user)) {
            throw new \LogicException('Staff scanner tokens are for active scanner staff only.');
        }

        $expiresAt = now()->addHours(max(1, (int) config('mobile.staff_scanner.token_ttl_hours', 12)));
        $device = Str::limit(trim(strip_tags((string) $deviceName)) ?: 'Scanner device', 80, '');
        $token = $user->createToken(self::NAME_PREFIX.$device, [self::ABILITY], $expiresAt);

        return ['token' => $token->plainTextToken, 'token_type' => 'Bearer', 'expires_at' => $expiresAt->toIso8601String()];
    }

    /** Events this account may scan for: its managed events, or (none assigned) current and upcoming events. */
    public function events(User $user): Collection
    {
        $managed = $user->managedEvents()->get();
        if ($managed->isNotEmpty()) {
            return $managed->sortBy([['event_date', 'asc'], ['event_time', 'asc']])->values();
        }

        return Event::query()
            ->whereNull('archived_at')
            ->whereDate('event_date', '>=', now()->subDays(1)->toDateString())
            ->orderBy('event_date')->orderBy('event_time')
            ->limit(50)->get();
    }

    /** The events that bound ticket lookups: the managed ones, or none (= no limit), exactly as the website scanner. */
    public function lookupScope(User $user): Collection
    {
        return $user->managedEvents()->get();
    }

    public function mayScanFor(User $user, Event $event): bool
    {
        $managed = $this->lookupScope($user);

        return $managed->isEmpty() || $managed->contains('id', $event->id);
    }
}
