<?php

namespace App\Models;

use App\Support\Dates;
use App\Support\Regions;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class Event extends Model
{
    use SoftDeletes;

    /**
     * Visibility of a payment test (Admin → Payment tests): a published event
     * that sells for real, but that only superadmins can open. Every query
     * leaves these out — listings, dashboards, payouts, pickers — unless it
     * asks for them with withTests().
     */
    public const TEST = 'test';

    /** The global scope that leaves payment tests out. */
    public const HIDE_TESTS = 'hide_tests';

    protected static function booted(): void
    {
        static::addGlobalScope(self::HIDE_TESTS, fn (Builder $q) => $q->where($q->qualifyColumn('visibility'), '!=', self::TEST));
    }

    public function scopeWithTests(Builder $q): Builder
    {
        return $q->withoutGlobalScope(self::HIDE_TESTS);
    }

    public function isTest(): bool
    {
        return $this->visibility === self::TEST;
    }

    /** Ids of the payment-test events, as a subquery — for leaving their orders and tickets out of reports. */
    public static function testIds(): QueryBuilder
    {
        return DB::table('events')->select('id')->where('visibility', self::TEST);
    }

    /**
     * Any {event} in a URL finds a payment test only for a superadmin; for
     * everyone else the address does not exist.
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        if (Auth::user()?->hasRole('superadmin')) {
            $query = $query->withoutGlobalScope(self::HIDE_TESTS);
        }

        return parent::resolveRouteBindingQuery($query, $value, $field);
    }

    /**
     * May this visitor open the event's page and buy from it? Public and
     * unlisted events: anyone with the link. Private: its organizer. A
     * payment test: superadmins.
     */
    public function isOpenTo(?User $user): bool
    {
        if ($this->status !== 'published') {
            return false;
        }

        return match ($this->visibility) {
            'public', 'unlisted' => true,
            self::TEST => (bool) $user?->hasRole('superadmin'),
            default => $user !== null && $user->id === $this->user_id,
        };
    }

    protected $fillable = [
        'user_id', 'category_id', 'title', 'slug', 'subtitle', 'description', 'cover_image', 'banner_image', 'gallery',
        'custom_fields',
        'show_participants', 'show_reviews', 'daily_checkin', 'seating_enabled', 'ticketing_mode', 'auto_assign_tables',
        'table_choice', 'table_choice_limit', 'tables_per_ticket_type',
        'status', 'cancelled_reason', 'appeal_status', 'appeal_reason', 'appeal_attachments', 'appealed_at',
        'refund_policy', 'refund_policy_note',
        'visibility', 'timezone', 'region', 'is_online', 'venue_name', 'venue_address', 'city',
        'online_url', 'latitude', 'longitude', 'starts_at', 'ends_at', 'capacity', 'published_at', 'boosted_until',
    ];

    protected function casts(): array
    {
        return [
            'is_online' => 'boolean',
            'show_participants' => 'boolean',
            'show_reviews' => 'boolean',
            'daily_checkin' => 'boolean',
            'seating_enabled' => 'boolean',
            'auto_assign_tables' => 'boolean',
            'table_choice' => 'boolean',
            'table_choice_limit' => 'integer',
            'tables_per_ticket_type' => 'boolean',
            'appeal_attachments' => 'array',
            'appealed_at' => 'datetime',
            'gallery' => 'array',
            'custom_fields' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'published_at' => 'datetime',
            'boosted_until' => 'datetime',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
        ];
    }

    /** Currently within a paid boost window. */
    public function isBoosted(): bool
    {
        return $this->boosted_until !== null && $this->boosted_until->isFuture();
    }

    /** Human label for the event's refund policy. */
    public function refundPolicyLabel(): string
    {
        return match ($this->refund_policy) {
            'no_refunds' => 'No refunds',
            'anytime' => 'Refundable anytime',
            default => 'Refundable until the event starts',
        };
    }

    /** Whether a buyer may open a refund request under this event's policy right now. */
    public function allowsRefundRequest(): bool
    {
        if ($this->refund_policy === 'no_refunds') {
            return false;
        }
        if ($this->refund_policy === 'anytime') {
            return true;
        }

        // 'until_event' — allowed while the event hasn't started (date-less = allowed).
        return $this->starts_at === null || $this->starts_at->isFuture();
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /** Can this user manage the event — as its owner, a superadmin, or a team collaborator? */
    public function isManageableBy(User $user): bool
    {
        if ($user->id === $this->user_id || $user->hasRole('superadmin')) {
            return true;
        }

        return TeamMember::where('owner_id', $this->user_id)->where('member_id', $user->id)->exists();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(EventCategory::class, 'category_id');
    }

    public function ticketTypes(): HasMany
    {
        return $this->hasMany(TicketType::class);
    }

    public function discountCodes(): HasMany
    {
        return $this->hasMany(DiscountCode::class);
    }

    public function waitlistEntries(): HasMany
    {
        return $this->hasMany(WaitlistEntry::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(EventSession::class)->orderBy('starts_at');
    }

    public function seatingTables(): HasMany
    {
        return $this->hasMany(SeatingTable::class)->orderBy('sort_order');
    }

    public function seatSections(): HasMany
    {
        return $this->hasMany(SeatSection::class)->orderBy('sort_order');
    }

    public function props(): HasMany
    {
        return $this->hasMany(EventProp::class)->orderBy('sort_order');
    }

    public function seats(): HasMany
    {
        return $this->hasMany(Seat::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function dailyStats(): HasMany
    {
        return $this->hasMany(EventDailyStat::class);
    }

    /** Top-level discussion comments (replies hang off each). */
    public function comments(): HasMany
    {
        return $this->hasMany(EventComment::class)->whereNull('parent_id')->latest();
    }

    /** Ratings & reviews (any signed-in user, except the organizer). */
    public function reviews(): HasMany
    {
        return $this->hasMany(EventReview::class)->latest();
    }

    public function photos(): HasMany
    {
        return $this->hasMany(EventPhoto::class)->latest();
    }

    public function seo(): MorphOne
    {
        return $this->morphOne(SeoMeta::class, 'seoable');
    }

    /**
     * Events of one region (the one being browsed, by default) — what every
     * public listing shows: an /en-sg/ visitor sees Singapore's events.
     */
    public function scopeInRegion(Builder $q, ?string $region = null): Builder
    {
        // An online event can be joined from anywhere, so it is listed in
        // every region, not only the one its organizer picked.
        return $q->where(fn ($w) => $w->where('region', $region ?? Regions::current()['code'])->orWhere('is_online', true));
    }

    /** Public, published, currently-visible events. */
    public function scopePublished(Builder $q): Builder
    {
        return $q->where('status', 'published')->where('visibility', 'public');
    }

    /**
     * Events that have not finished yet — what public listings should show.
     *
     * Ended events stay in the database and keep their own page (links in the
     * wild, organizer history, attendee receipts); they just stop being
     * offered. Every listing used to roll its own date check, and each had a
     * flaw: search suggestions had none at all, so finished events were
     * offered as you typed; the rest compared the START time against midnight
     * UTC — 8am in Malaysia — so an event that ended at 3pm stayed listed
     * until the next morning, and a multi-day event still running was hidden
     * because it started before today.
     *
     * The one rule, judged in the display timezone (App\Support\Dates):
     *   * with an end time   — listed until it ends;
     *   * with a start only  — listed until the end of the day it starts;
     *   * with no dates      — always listed (it has not "ended").
     */
    public function scopeNotEnded(Builder $q): Builder
    {
        $now = now();
        $startOfToday = now()->setTimezone(Dates::tz())->startOfDay()->utc();

        return $q->where(fn (Builder $w) => $w
            ->where(fn (Builder $x) => $x->whereNotNull('ends_at')->where('ends_at', '>', $now))
            ->orWhere(fn (Builder $x) => $x->whereNull('ends_at')->where(fn (Builder $y) => $y
                ->whereNull('starts_at')
                ->orWhere('starts_at', '>=', $startOfToday))));
    }

    /** The same rule as scopeNotEnded(), for one already-loaded event. */
    /**
     * The next date this event happens on — what to show and act on.
     *
     * An event with several dates (every Sunday for a month) has its FIRST
     * date in starts_at, so once that had passed every page showed a date in
     * the past and the event looked over while most of it was still to come.
     * This is the earliest date that has not finished yet; when all are over,
     * the last one; with no dates of its own, the event's start.
     */
    public function nextSession(): ?EventSession
    {
        $sessions = $this->relationLoaded('sessions') ? $this->sessions : $this->sessions()->get();

        if ($sessions->count() < 2) {
            return null;
        }

        $now = now();

        return $sessions->sortBy('starts_at')->first(fn (EventSession $s) => ($s->ends_at ?? $s->starts_at?->copy()->addHours(3))?->gt($now))
            ?? $sessions->sortBy('starts_at')->last();
    }

    public function nextStartsAt(): ?CarbonInterface
    {
        return $this->nextSession()?->starts_at ?? $this->starts_at;
    }

    /**
     * The date to show for this event, in its own timezone.
     *
     * The next date of an event on several dates; otherwise its date — and
     * when that one date runs over several days (an exhibition, a festival, a
     * long block), the whole span: "Sun, 22 Nov – Sun, 13 Dec 2026". Showing
     * only the start made an event that was still on look as if it was over.
     */
    public function displayDate(bool $withTime = false): ?string
    {
        $tz = $this->timezone ?: config('app.display_timezone', 'Asia/Kuala_Lumpur');
        $next = $this->nextSession();
        $start = ($next?->starts_at ?? $this->starts_at)?->copy()->setTimezone($tz);

        if (! $start) {
            return null;
        }

        $end = ($next ? $next->ends_at : $this->ends_at)?->copy()->setTimezone($tz);
        $time = $withTime ? ' · '.$start->format('g:i A') : '';

        if ($end && ! $end->isSameDay($start) && $end->gt($start)) {
            $from = $start->format($start->year === $end->year ? 'D, j M' : 'D, j M Y');

            return $from.' – '.$end->format('D, j M Y').$time;
        }

        return $start->format('D, j M Y').$time;
    }

    /**
     * "Every Sunday", "Every 2 weeks", "Every month" when the dates repeat on a
     * pattern, "5 dates" when they do not; null for a one-date event. Weekdays
     * are judged in the event's own timezone.
     */
    public function repeatLabel(): ?string
    {
        $sessions = ($this->relationLoaded('sessions') ? $this->sessions : $this->sessions()->get())
            ->filter(fn (EventSession $s) => $s->starts_at)->sortBy('starts_at')->values();
        $tz = $this->timezone ?: config('app.display_timezone', 'Asia/Kuala_Lumpur');

        // By day: a morning and an evening sitting on one date is not a repeat.
        $local = $sessions->map(fn (EventSession $s) => $s->starts_at->copy()->setTimezone($tz))
            ->unique(fn ($d) => $d->toDateString())->values();

        if ($local->count() < 2) {
            return null;
        }

        $gaps = $local->slice(1)->values()->map(fn ($d, $i) => (int) round($local[$i]->copy()->startOfDay()->diffInDays($d->copy()->startOfDay())))->unique()->values();

        if ($gaps->count() === 1 && in_array($gaps[0], [1, 7, 14], true)) {
            return match ($gaps[0]) {
                1 => 'Every day',
                7 => 'Every '.$local[0]->format('l'),
                14 => 'Every other '.$local[0]->format('l'),
            };
        }

        if ($gaps->every(fn ($g) => $g >= 28 && $g <= 31) && $local->every(fn ($d) => $d->day === $local[0]->day)) {
            return 'Every month on the '.$local[0]->format('jS');
        }

        return $local->count().' dates';
    }

    /**
     * When an event with these dates is over — what goes in ends_at.
     *
     * An end time is optional, and MAX(ends_at) skips the blanks: a class every
     * Tuesday with no end times had no end at all, so it was judged by its
     * first Tuesday and closed with the rest still to come. With several
     * dates, one without an end lasts until the end of its own day (the same
     * rule notEnded() has for a single date). One date with no end stays null.
     *
     * @param  iterable<array{starts_at?: mixed, ends_at?: mixed}|EventSession>  $sessions  times in UTC
     */
    public static function lastEnd(iterable $sessions, ?string $timezone): ?CarbonInterface
    {
        $rows = collect($sessions)->filter(fn ($s) => filled($s['starts_at'] ?? null))->values();
        $tz = $timezone ?: Dates::tz();

        return $rows
            ->map(fn ($s) => match (true) {
                filled($s['ends_at'] ?? null) => CarbonImmutable::parse($s['ends_at'], 'UTC'),
                $rows->count() > 1 => CarbonImmutable::parse($s['starts_at'], 'UTC')->setTimezone($tz)->endOfDay()->startOfSecond()->utc(),
                default => null,
            })
            ->filter()->sort()->last();
    }

    /** "It took place on Tue, 5 Jan 2027 · 7:00 PM." or "It ran every Tuesday, 29 Dec 2026 to 5 Jan 2027." — null until it is over. */
    public function endedNote(): ?string
    {
        if (! $this->hasEnded() || ! $this->starts_at) {
            return null;
        }

        $repeat = $this->repeatLabel();
        if ($repeat === null) {
            return 'It took place on '.$this->displayDate(true).'.';
        }

        $tz = $this->timezone ?: Dates::tz();
        $dates = $this->sessions->filter(fn (EventSession $s) => $s->starts_at)->sortBy('starts_at');
        $day = fn (EventSession $s) => $s->starts_at->copy()->setTimezone($tz)->format('j M Y');

        return 'It ran '.(ctype_digit($repeat[0]) ? 'on '.$repeat : lcfirst($repeat)).', '.$day($dates->first()).' to '.$day($dates->last()).'.';
    }

    public function hasEnded(): bool
    {
        if ($this->ends_at) {
            return $this->ends_at->isPast();
        }

        return $this->starts_at !== null
            && $this->starts_at->lt(now()->setTimezone(Dates::tz())->startOfDay());
    }
}
