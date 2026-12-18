<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Event extends Model
{
    use HasFactory, LogsActivity;

    protected $fillable = [
        'name',
        'slug',
        'event_date',
        'end_date',
        'event_time',
        'location',
        'map_url',
        'map_embed',
        'description',
        'house_rules',
        'cover_image',
        'event_banner',
        'venue_map',
        'status',
        'requires_booking_approval',
        'timezone',
        'booking_terms',
    ];

    /** event_type, source_event_id, setup_key and stay_sales_paused_at are set only by guarded services (never mass-assigned). */
    public const TYPE_STANDARD = 'standard';
    public const TYPE_ACCOMMODATION = 'accommodation';

    /** archived_at / archived_by / status_before_archive are set only by EventLifecycle (never mass-assigned from a form). */

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'end_date' => 'date',
            'requires_booking_approval' => 'boolean',
            'archived_at' => 'datetime',
            'stay_sales_paused_at' => 'datetime',
        ];
    }

    public const ARCHIVED = 'archived';

    /** Setting an event to Sold Out by hand is how it is ended: it moves to Previous events at once. The calendar never decides. */
    public const ENDED = 'sold_out';

    /** Name for admin dropdowns: archived events stay selectable (historical filters/reports) but are marked. */
    public function filterLabel(): string
    {
        return $this->name.match ($this->status) {
            self::ARCHIVED => ' (Archived)',
            'inactive' => ' (Inactive)',
            default => '',
        };
    }

    /** Rows created before the column existed read as standard too (default + null-safe). */
    public function isAccommodation(): bool
    {
        return ($this->event_type ?? self::TYPE_STANDARD) === self::TYPE_ACCOMMODATION;
    }

    public function scopeStandard($query)
    {
        return $query->where(fn ($q) => $q->where('event_type', self::TYPE_STANDARD)->orWhereNull('event_type'));
    }

    public function scopeAccommodation($query)
    {
        return $query->where('event_type', self::TYPE_ACCOMMODATION);
    }

    public function sourceEvent()
    {
        return $this->belongsTo(self::class, 'source_event_id');
    }

    /** Accommodation listings linked to this (standard) event. */
    public function linkedStays()
    {
        return $this->hasMany(self::class, 'source_event_id')->where('event_type', self::TYPE_ACCOMMODATION);
    }

    public function stayUnitTypes()
    {
        return $this->hasMany(StayUnitType::class)->orderBy('sort_order')->orderBy('id');
    }

    public function stayUnits()
    {
        return $this->hasMany(StayUnit::class)->orderBy('sort_order')->orderBy('id');
    }

    public function stayPeriods()
    {
        return $this->hasMany(StayPeriod::class)->orderBy('sort_order')->orderBy('id');
    }

    public function stayRates()
    {
        return $this->hasMany(StayRate::class);
    }

    public function stayReservations()
    {
        return $this->hasMany(StayReservation::class);
    }

    public function stayTimezone(): string
    {
        return $this->timezone ?: 'Africa/Cairo';
    }

    /** Public, on sale and not paused: new stay checkouts are accepted. */
    public function staySalesOpen(): bool
    {
        return $this->isAccommodation() && $this->status === 'active' && $this->stay_sales_paused_at === null;
    }

    public function hasEnded(): bool
    {
        return $this->status === self::ENDED;
    }

    public function isArchived(): bool
    {
        return $this->status === self::ARCHIVED;
    }

    protected static function booted(): void
    {
        static::saving(function (self $event) {
            if (empty($event->slug)) {
                $event->slug = static::generateUniqueSlug($event->name, $event->id);
            }
        });
    }

    private static function generateUniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $baseSlug = Str::slug($name);
        $baseSlug = $baseSlug !== '' ? $baseSlug : 'event';
        $slug = $baseSlug;
        $counter = 2;

        while (static::query()
            ->where('slug', $slug)
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = $baseSlug.'-'.$counter;
            $counter++;
        }

        return $slug;
    }

    public function getFormattedDateRangeAttribute(): string
    {
        if ($this->end_date && $this->end_date->ne($this->event_date)) {
            if ($this->event_date->format('F Y') === $this->end_date->format('F Y')) {
                return $this->event_date->format('j') . ' - ' . $this->end_date->format('j F Y');
            }
            return $this->event_date->format('j F Y') . ' - ' . $this->end_date->format('j F Y');
        }
        return $this->event_date->format('j, F Y');
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function tickets()
    {
        // Active tickets first, sold-out last; inside a group the admin's own order (sort_order) decides.
        return $this->hasMany(EventTicket::class)
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'sold_out' THEN 3 WHEN 'hidden' THEN 2 ELSE 1 END")
            ->orderBy('sort_order')->orderBy('id');
    }

    /**
     * True when every sellable ticket type is sold out (at least one, none still active). Display only: the event's own status is not
     * touched, so an Active event stays Active and bookable while its badge reads "Sold out".
     */
    public function allTicketsSoldOut(): bool
    {
        $statuses = $this->relationLoaded('tickets')
            ? $this->tickets->pluck('status')
            : $this->tickets()->reorder()->pluck('status');

        return $statuses->contains('sold_out') && ! $statuses->contains('active');
    }

    public function fees()
    {
        return $this->hasMany(EventFee::class);
    }

    public function images()
    {
        return $this->hasMany(EventImage::class);
    }

    public function lineups()
    {
        return $this->hasMany(EventLineup::class)->orderBy('sort_order');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty();
    }

    public function getCoverImageUrlAttribute(): ?string
    {
        return $this->resolveImageUrl($this->cover_image);
    }

    public function getEventBannerUrlAttribute(): ?string
    {
        return $this->resolveImageUrl($this->event_banner);
    }

    public function getVenueMapUrlAttribute(): ?string
    {
        return $this->resolveImageUrl($this->venue_map);
    }

    private function resolveImageUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        if (Str::startsWith($path, ['http://', 'https://'])) {
            return $path;
        }

        if (Str::startsWith($path, 'uploads/')) {
            return asset($path);
        }

        return asset('storage/'.$path);
    }
}
