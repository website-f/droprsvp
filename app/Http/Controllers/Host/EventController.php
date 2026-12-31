<?php

namespace App\Http\Controllers\Host;

use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\DiscountCode;
use App\Models\Event;
use App\Models\EventCategory;
use App\Models\EventProp;
use App\Models\SeatSection;
use App\Models\SeatTemplate;
use App\Models\Setting;
use App\Models\User;
use App\Services\EventDuplicator;
use App\Support\Cities;
use App\Support\CountryRates;
use App\Support\CustomFields;
use App\Support\EventSlug;
use App\Support\HtmlSanitizer;
use App\Support\OrganizerCountry;
use App\Support\PlatformFee;
use App\Support\Regions;
use App\Support\Url;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EventController extends Controller
{
    /** The host's own events, plus any they collaborate on as a team member. */
    public function index(Request $request)
    {
        $user = $request->user();

        $events = Event::whereIn('user_id', $user->manageableOwnerIds())
            ->with(['user:id,name', 'sessions:id,event_id,starts_at,ends_at'])
            // PAID orders only. Counting every row included abandoned carts — an
            // order is created the moment someone opens checkout — so an event
            // with one sale reported "3 orders" and the organizer could not
            // reconcile it against a single ticket.
            ->withCount([
                'ticketTypes',
                'sessions',
                'orders as orders_count' => fn ($q) => $q->where('status', 'paid'),
            ])
            ->latest()
            ->get()
            ->map(function (Event $e) use ($user) {
                // Flag events shared with this user so the UI can label them.
                $e->setAttribute('mine', $e->user_id === $user->id);
                $e->setAttribute('owner_name', $e->user_id === $user->id ? null : $e->user?->name);
                // The public registration link, built server-side so it carries
                // the canonical host and trailing slash rather than whatever the
                // browser happens to be on.
                $e->setAttribute('public_url', Url::in($e->region ?: Url::LOCALE, 'e', $e->slug));
                // An event on several dates shows its next one, and the pattern.
                $e->setAttribute('next_starts_at', $e->nextStartsAt()?->toIso8601String());
                $e->setAttribute('repeat', $e->repeatLabel());
                unset($e->user);

                return $e;
            });

        return inertia('host/events/index', ['events' => $events]);
    }

    public function create(Request $request)
    {
        return inertia('host/events/form', [
            'event' => null,
            'categories' => EventCategory::orderBy('name')->get(['id', 'name']),
            'cities' => Cities::malaysia(),
            // Where the event happens: its region decides which region's pages
            // list it, and its timezone, currency and gateway. An organizer is
            // offered the country they registered in (OrganizerCountry).
            'regions' => $this->regionOptions(OrganizerCountry::regions($request->user())),
            'suggestedRegion' => $this->suggestedRegion($request),
            'seatTemplates' => SeatTemplate::where('user_id', $request->user()->id)
                ->orderByDesc('id')->get(['id', 'name', 'data']),
            'ticketingModes' => SettingsController::ticketingModes(),
            'isSuperadmin' => (bool) $request->user()->hasRole('superadmin'),
            // Drives the price hint + inline warning on paid ticket tiers.
            'platformFee' => PlatformFee::toArray($request->user()),
            // The fee and currency in each region, so prices are labelled in
            // the right currency as soon as the organizer picks the region.
            'feesByRegion' => $this->feesByRegion($request->user()),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->settleRegion($this->validated($request), $request);
        $data['ticketing_mode'] = $this->resolveMode($request, $data);
        $data = $this->sessionsToUtc($data);
        $this->assertTicketPricesCoverTheFee($data, $request->user(), CountryRates::countryOf($data['region'] ?? null));
        // Before the event row exists: a bad promo payload must not leave a
        // half-created event behind.
        $this->assertDiscountCodesAreValid($data['discounts'] ?? [], null);

        $event = new Event($this->eventAttributes($data));
        $event->user_id = $request->user()->id;
        // A second event with the same title gets its date: title-261204.
        $event->slug = EventSlug::unique($data['title'], $data['starts_at'] ?? collect($data['sessions'] ?? [])->min('starts_at'), $data['timezone'] ?? null);
        $event->save();

        $this->syncSessions($event, $data['sessions'] ?? []);
        $this->syncTicketTypes($event, $data['ticketTypes'] ?? []);
        $this->syncDiscountCodes($event, $data['discounts'] ?? []);
        $this->syncSeatSections($event, $data['ticketing_mode'] === 'reserved' ? ($data['sections'] ?? []) : []);
        $this->syncTables($event, $data['ticketing_mode'] === 'tables' ? ($data['tables'] ?? []) : []);
        $this->syncProps($event, $data['ticketing_mode'] === 'tables' ? ($data['props'] ?? []) : []);
        $this->flagPolicy($event);

        return redirect()->route('host.events.index')
            ->with('success', $event->status === 'published' ? 'Event published.' : 'Draft saved.');
    }

    public function edit(Request $request, Event $event)
    {
        $this->authorize('update', $event);

        $event->load(['sessions', 'ticketTypes' => fn ($q) => $q->whereNull('seat_section_id'), 'seatSections' => fn ($q) => $q->withCount('seats'), 'seatingTables' => fn ($q) => $q->orderBy('sort_order'), 'props', 'discountCodes' => fn ($q) => $q->orderBy('id')]);

        // Hand the datetime-local inputs the event's OWN local time. They are
        // stored in UTC (see sessionsToUtc) and the input has no timezone, so
        // without this an organizer in Kuala Lumpur would open their 3pm session
        // and find 7am in the box.
        // Promo windows the same way: the days as the organizer picked them.
        $event->discountCodes->each(function ($code) use ($event) {
            $code->starts_on = $code->startsOn($event->timezone);
            $code->ends_on = $code->endsOn($event->timezone);
        });

        $event->sessions->each(function ($session) use ($event) {
            $session->starts_at_local = $session->starts_at?->copy()->setTimezone($event->timezone)->format('Y-m-d\TH:i');
            $session->ends_at_local = $session->ends_at?->copy()->setTimezone($event->timezone)->format('Y-m-d\TH:i');
        });

        return inertia('host/events/form', [
            'event' => $event,
            'categories' => EventCategory::orderBy('name')->get(['id', 'name']),
            'cities' => Cities::malaysia(),
            // Where the event happens: its region decides which region's pages
            // list it, and its timezone.
            'regions' => $this->regionOptions(OrganizerCountry::regions($event->user, $request->user(), $event)),
            'suggestedRegion' => $this->suggestedRegion($request),
            'seatTemplates' => SeatTemplate::where('user_id', $request->user()->id)
                ->orderByDesc('id')->get(['id', 'name', 'data']),
            'ticketingModes' => SettingsController::ticketingModes(),
            'isSuperadmin' => (bool) $request->user()->hasRole('superadmin'),
            // Drives the price hint + inline warning on paid ticket tiers.
            'platformFee' => PlatformFee::toArray($event->user, CountryRates::countryOf($event->region)),
            'feesByRegion' => $this->feesByRegion($event->user),
        ]);
    }

    public function update(Request $request, Event $event)
    {
        $this->authorize('update', $event);

        $data = $this->settleRegion($this->validated($request, $event), $request, $event);
        $data = $this->sessionsToUtc($data);
        // The floor follows the EVENT's owner, not whoever is editing — an admin
        // editing on someone's behalf must not be measured against their own rate.
        $this->assertTicketPricesCoverTheFee($data, $event->user, CountryRates::countryOf($data['region'] ?? $event->region));
        $data['ticketing_mode'] = $this->resolveMode($request, $data);
        $this->assertDiscountCodesAreValid($data['discounts'] ?? [], $event);
        $wasDraft = $event->status !== 'published';
        $event->fill($this->eventAttributes($data))->save();

        // A duplicate kept its placeholder address (…-copy) while it was a
        // draft. Going live, it gets a real one — its title, and its date
        // when the title is already in use.
        if ($wasDraft && $event->status === 'published' && EventSlug::isCopy($event->slug)) {
            $event->forceFill(['slug' => EventSlug::unique($event->title, $event->starts_at, $event->timezone, $event->id)])->save();
        }

        $this->syncSessions($event, $data['sessions'] ?? []);
        $this->syncTicketTypes($event, $data['ticketTypes'] ?? []);
        $this->syncDiscountCodes($event, $data['discounts'] ?? []);
        $this->syncSeatSections($event, $data['ticketing_mode'] === 'reserved' ? ($data['sections'] ?? []) : []);
        $this->syncTables($event, $data['ticketing_mode'] === 'tables' ? ($data['tables'] ?? []) : []);
        $this->syncProps($event, $data['ticketing_mode'] === 'tables' ? ($data['props'] ?? []) : []);
        $this->flagPolicy($event);

        return redirect()->route('host.events.index')
            ->with('success', $event->status === 'published' ? 'Event published.' : 'Draft saved.');
    }

    public function destroy(Request $request, Event $event)
    {
        $this->authorize('delete', $event);
        $event->delete();

        return redirect()->route('host.events.index')->with('success', 'Event deleted.');
    }

    /** Clone an event (ticket types, sessions, seating) into a fresh draft. */
    public function duplicate(Request $request, Event $event, EventDuplicator $duplicator)
    {
        $this->authorize('update', $event);

        $copy = $duplicator->duplicate($event);

        return redirect()->route('host.events.edit', $copy)->with('success', 'Event duplicated — edit the copy and publish when ready.');
    }

    /** Appeal an admin cancellation with a reason + proof attachments (organizer). */
    public function reappeal(Request $request, Event $event)
    {
        $this->authorize('update', $event);
        abort_unless($event->status === 'cancelled', 422);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
            'attachments' => ['required', 'array', 'min:1', 'max:6'],
            'attachments.*' => ['required', 'string', 'max:2048'],
        ]);

        $event->update([
            'appeal_status' => 'pending',
            'appeal_reason' => $data['reason'],
            'appeal_attachments' => array_values($data['attachments']),
            'appealed_at' => now(),
        ]);

        AppNotification::notifyMany(User::role('superadmin')->pluck('id'), [
            'type' => 'event',
            'title' => 'Event cancellation appeal',
            'body' => "{$request->user()->name} appealed the cancellation of “{$event->title}”.",
            'url' => route('admin.events.show', $event->slug, false),
            'level' => 'warning',
        ]);

        return back()->with('success', 'Appeal submitted — our team will review it.');
    }

    /**
     * Flag an event whose text matches a policy keyword and notify admins to review.
     * Keywords are a comma-separated superadmin setting (with a sensible default).
     */
    private function flagPolicy(Event $event): void
    {
        $keywords = array_filter(array_map('trim', explode(',', (string) Setting::get(
            'policy_keywords', 'weapon,firearm,drugs,gambling,counterfeit,scam,escort,nude'
        ))));
        if (empty($keywords)) {
            return;
        }

        $haystack = strtolower(trim(($event->title ?? '').' '.($event->subtitle ?? '').' '.strip_tags((string) $event->description)));
        $hit = collect($keywords)->first(fn ($k) => $k !== '' && str_contains($haystack, strtolower($k)));
        if (! $hit) {
            return;
        }

        AppNotification::notifyMany(User::role('superadmin')->pluck('id'), [
            'type' => 'policy',
            'title' => 'Event may need review',
            'body' => "“{$event->title}” matched a policy keyword (“{$hit}”). Please review.",
            'url' => route('admin.events.show', $event->slug, false),
            'level' => 'warning',
        ]);
    }

    // ---- helpers -----------------------------------------------------------

    /**
     * The event's ticketing mode, forced to 'general' when the chosen mode has been
     * disabled platform-wide (superadmins bypass the gate and may use any mode).
     */
    private function resolveMode(Request $request, array $data): string
    {
        // Fall back to the legacy seating_enabled flag when no explicit mode is sent.
        $mode = $data['ticketing_mode'] ?? (($data['seating_enabled'] ?? false) ? 'reserved' : 'general');
        if (! in_array($mode, ['general', 'reserved', 'tables'], true)) {
            $mode = 'general';
        }

        $allowed = SettingsController::ticketingModes();
        if (! $request->user()->hasRole('superadmin') && ! ($allowed[$mode] ?? false)) {
            $mode = 'general';
        }

        return $mode;
    }

    /** Upsert the event's banquet tables and drop any the host removed. */
    private function syncTables(Event $event, array $rows): void
    {
        $keep = [];
        foreach (array_values($rows) as $i => $row) {
            $attrs = [
                'name' => $row['name'],
                'shape' => in_array($row['shape'] ?? 'round', ['round', 'rect'], true) ? $row['shape'] : 'round',
                'capacity' => max(1, (int) $row['capacity']),
                'pos_x' => (int) ($row['pos_x'] ?? 0),
                'pos_y' => (int) ($row['pos_y'] ?? 0),
                'rotation' => max(0, min(359, (int) ($row['rotation'] ?? 0))),
                'sort_order' => $i,
            ];
            $model = ! empty($row['id']) ? $event->seatingTables()->whereKey($row['id'])->first() : null;
            $model ? $model->update($attrs) : $model = $event->seatingTables()->create($attrs);
            $keep[] = $model->id;
        }
        // Dropping a removed table unassigns its tickets via the seating_table_id FK.
        $event->seatingTables()->whereKeyNot($keep)->delete();
    }

    /** Upsert the event's floorplan props (stage, entrance…) and drop removed ones. */
    private function syncProps(Event $event, array $rows): void
    {
        $keep = [];
        foreach (array_values($rows) as $i => $row) {
            $kind = array_key_exists($row['kind'] ?? 'custom', EventProp::KINDS) ? $row['kind'] : 'custom';
            $attrs = [
                'kind' => $kind,
                'label' => $row['label'] ?? null,
                'color' => $row['color'] ?? null,
                'pos_x' => (int) ($row['pos_x'] ?? 20),
                'pos_y' => (int) ($row['pos_y'] ?? 20),
                'width' => max(30, (int) ($row['width'] ?? 160)),
                'height' => max(30, (int) ($row['height'] ?? 90)),
                'rotation' => max(0, min(359, (int) ($row['rotation'] ?? 0))),
                'sort_order' => $i,
            ];
            $model = ! empty($row['id']) ? $event->props()->whereKey($row['id'])->first() : null;
            $model ? $model->update($attrs) : $model = $event->props()->create($attrs);
            $keep[] = $model->id;
        }
        $event->props()->whereKeyNot($keep)->delete();
    }

    /**
     * Re-read the session datetimes as the EVENT's local time and store UTC.
     *
     * The form posts "2026-10-10T15:00" from a datetime-local input, which has
     * no timezone in it — it is whatever the organizer typed, in the timezone
     * they picked for the event. It used to be handed straight to the model,
     * where Laravel's datetime cast parsed it in config('app.timezone') = UTC.
     * So 3pm in Kuala Lumpur was stored as 3pm UTC, and every public display
     * (which converts UTC into the event's timezone) then showed it as 11pm.
     *
     * The edit form hid this: it sliced the ISO string and ignored the timezone
     * too, so it echoed back exactly what had been typed and the round trip
     * looked correct from the organizer's side.
     *
     * Everything downstream — sessions AND the event's own starts_at/ends_at,
     * which are the min/max of these — is derived after this runs, so there is
     * one conversion point rather than several.
     */
    private function sessionsToUtc(array $data): array
    {
        $timezone = $data['timezone'] ?? config('app.timezone');

        foreach ($data['sessions'] ?? [] as $i => $session) {
            foreach (['starts_at', 'ends_at'] as $field) {
                $local = $session[$field] ?? null;

                $data['sessions'][$i][$field] = $local
                    ? Carbon::parse($local, $timezone)->utc()->toDateTimeString()
                    : null;
            }
        }

        return $data;
    }

    private function validated(Request $request, ?Event $event = null): array
    {
        // A live event must say when it is. Drafts may be saved without a date
        // while the organizer is still working on them, but publishing — or
        // saving an event that is already published — needs at least one date
        // with a start: listings, reminders and expiry all run on it, and
        // organizers were publishing events with the date left blank.
        $needsDate = $request->boolean('publish') || $event?->status === 'published';

        return $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'subtitle' => ['nullable', 'string', 'max:200'],
            'category_id' => ['nullable', 'exists:event_categories,id'],
            'description' => ['nullable', 'string'],
            'cover_image' => ['nullable', 'string', 'max:2048'],
            'banner_image' => ['nullable', 'string', 'max:2048'],
            'gallery' => ['array', 'max:12'],
            'gallery.*' => ['string', 'max:2048'],
            'show_participants' => ['boolean'],
            'show_reviews' => ['boolean'],
            // Check people in once per day (multi-day events) instead of once.
            'daily_checkin' => ['boolean'],
            'refund_policy' => ['nullable', 'in:no_refunds,until_event,anytime'],
            'refund_policy_note' => ['nullable', 'string', 'max:500'],
            'seating_enabled' => ['boolean'],
            'ticketing_mode' => ['nullable', 'in:general,reserved,tables'],
            'auto_assign_tables' => ['boolean'],
            // Buyers pick their own table at checkout — every buyer, or only
            // the first N orders (blank limit = everyone).
            'table_choice' => ['boolean'],
            'table_choice_limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
            // Ticket types are separate sittings (Session A, Session B…) that
            // reuse the same tables, so seats are counted per type.
            'tables_per_ticket_type' => ['boolean'],
            'tables' => ['array'],
            'tables.*.id' => ['nullable', 'integer'],
            'tables.*.name' => ['required', 'string', 'max:80'],
            'tables.*.shape' => ['nullable', 'in:round,rect'],
            'tables.*.capacity' => ['required', 'integer', 'min:1', 'max:1000'],
            'tables.*.pos_x' => ['nullable', 'integer'],
            'tables.*.pos_y' => ['nullable', 'integer'],
            'tables.*.rotation' => ['nullable', 'integer', 'min:0', 'max:359'],
            'props' => ['array'],
            'props.*.id' => ['nullable', 'integer'],
            'props.*.kind' => ['required', 'string', 'max:24'],
            'props.*.label' => ['nullable', 'string', 'max:60'],
            'props.*.color' => ['nullable', 'string', 'max:20'],
            'props.*.pos_x' => ['nullable', 'integer'],
            'props.*.pos_y' => ['nullable', 'integer'],
            'props.*.width' => ['nullable', 'integer', 'min:30', 'max:2000'],
            'props.*.height' => ['nullable', 'integer', 'min:30', 'max:2000'],
            'props.*.rotation' => ['nullable', 'integer', 'min:0', 'max:359'],
            'sections' => ['array'],
            'sections.*.id' => ['nullable', 'integer'],
            'sections.*.name' => ['required', 'string', 'max:120'],
            'sections.*.color' => ['nullable', 'string', 'max:20'],
            'sections.*.kind' => ['required', 'in:seated,ga,stage'],
            'sections.*.price' => ['nullable', 'numeric', 'min:0'],
            'sections.*.rows' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sections.*.cols' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sections.*.capacity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'sections.*.x' => ['nullable', 'integer'],
            'sections.*.y' => ['nullable', 'integer'],
            'sections.*.width' => ['nullable', 'integer', 'min:20', 'max:2000'],
            'sections.*.height' => ['nullable', 'integer', 'min:20', 'max:2000'],
            'sections.*.row_label_start' => ['nullable', 'string', 'max:4'],
            'sections.*.curve' => ['nullable', 'integer', 'min:0', 'max:100'],
            'sections.*.rotation' => ['nullable', 'integer', 'min:0', 'max:359'],
            'visibility' => ['required', 'in:public,unlisted,private'],
            'timezone' => ['required', 'string', 'max:64'],
            'region' => ['nullable', 'string', Rule::in($this->regionCodes($request, $event))],
            'is_online' => ['boolean'],
            'venue_name' => ['nullable', 'string', 'max:180'],
            'venue_address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:80'],
            'online_url' => ['nullable', 'url', 'max:2048'],
            'capacity' => ['nullable', 'integer', 'min:0'],
            'publish' => ['boolean'],

            'sessions' => $needsDate ? ['required', 'array', 'min:1'] : ['array'],
            'sessions.*.id' => ['nullable', 'integer'],
            'sessions.*.title' => ['nullable', 'string', 'max:120'],
            'sessions.*.starts_at' => ['required', 'date'],
            'sessions.*.ends_at' => ['nullable', 'date', 'after_or_equal:sessions.*.starts_at'],
            'sessions.*.capacity' => ['nullable', 'integer', 'min:0'],

            // Promo codes, created alongside the event rather than only on the
            // separate screen — see syncDiscountCodes for why uniqueness is
            // checked there rather than with a Rule::unique here.
            'discounts' => ['array', 'max:50'],
            'discounts.*.id' => ['nullable', 'integer'],
            'discounts.*.code' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/'],
            'discounts.*.kind' => ['required', 'in:percent,fixed'],
            'discounts.*.value' => ['required', 'numeric', 'min:0.01'],
            'discounts.*.min_subtotal' => ['nullable', 'numeric', 'min:0'],
            'discounts.*.max_redemptions' => ['nullable', 'integer', 'min:1'],
            'discounts.*.starts_at' => ['nullable', 'date'],
            'discounts.*.ends_at' => ['nullable', 'date', 'after_or_equal:discounts.*.starts_at'],
            'discounts.*.is_active' => ['boolean'],
            'discounts.*.is_public' => ['boolean'],

            'ticketTypes' => ['array'],
            'ticketTypes.*.id' => ['nullable', 'integer'],
            'ticketTypes.*.name' => ['required', 'string', 'max:120'],
            'ticketTypes.*.description' => ['nullable', 'string', 'max:255'],
            'ticketTypes.*.kind' => ['required', 'in:paid,free,donation'],
            'ticketTypes.*.price' => ['required', 'numeric', 'min:0'],
            'ticketTypes.*.compare_at_price' => ['nullable', 'numeric', 'min:0'],
            // "Buy group_min or more and each costs group_price" — so a 3-pax
            // deal does not need a ticket type of its own for every session.
            'ticketTypes.*.group_min' => ['nullable', 'integer', 'min:2', 'max:1000'],
            'ticketTypes.*.group_price' => ['nullable', 'numeric', 'min:0'],
            'ticketTypes.*.quantity' => ['nullable', 'integer', 'min:0'],
            'ticketTypes.*.min_per_order' => ['required', 'integer', 'min:1'],
            'ticketTypes.*.max_per_order' => ['required', 'integer', 'min:1'],
            'ticketTypes.*.sales_start' => ['nullable', 'date'],
            'ticketTypes.*.sales_end' => ['nullable', 'date', 'after_or_equal:ticketTypes.*.sales_start'],
            'ticketTypes.*.is_active' => ['boolean'],
        ] + CustomFields::rules(), [
            'region.in' => 'Your account can’t create events in that country. Contact us if you need to.',
            'sessions.required' => 'Add the date and time of the event before publishing.',
            'sessions.min' => 'Add the date and time of the event before publishing.',
            'sessions.*.starts_at.required' => 'Pick when the event starts.',
            'sessions.*.ends_at.after_or_equal' => 'The event can’t end before it starts.',
        ]);
    }

    /**
     * A paid ticket may not be priced below the platform commission it carries.
     *
     * Buyers pay the ticket price and nothing else, so the commission comes out
     * of the organizer's takings — which means a ticket priced under it pays them
     * a NEGATIVE amount. On the default flat RM3 fee an RM2 ticket would settle
     * at minus one ringgit per sale.
     *
     * The floor is this organizer's own: an admin can put them on a custom rate,
     * and that moves the minimum with it. Free and donation tiers are exempt —
     * PlatformFee::on() charges nothing on a zero base.
     *
     * Kept out of validated() because it needs the event's owner, which the
     * rules array has no access to.
     */
    private function assertTicketPricesCoverTheFee(array $data, User $organizer, ?string $country = null): void
    {
        $minimum = PlatformFee::minimumTicketPrice($organizer, $country);
        $cur = CountryRates::symbol($country ? CountryRates::for($country)['currency'] : 'MYR');

        if ($minimum <= 0) {
            return;
        }

        $errors = [];

        foreach ($data['ticketTypes'] ?? [] as $i => $type) {
            if (($type['kind'] ?? null) !== 'paid') {
                continue;
            }

            $price = (float) ($type['price'] ?? 0);

            // The group price is a price a ticket sells at too, so the same floor applies.
            if (self::groupPriced($type) && (float) $type['group_price'] < $minimum) {
                $errors["ticketTypes.{$i}.group_price"] = sprintf(
                    'This is below the %1$s%2$s platform fee on your account. Make the group price %1$s%2$s or more.',
                    $cur,
                    number_format($minimum, 2),
                );
            }

            if ($price > 0 && $price < $minimum) {
                $errors["ticketTypes.{$i}.price"] = sprintf(
                    'This is below the %1$s%2$s platform fee on your account, so you would receive '
                    .'%1$s%3$s per sale. Price it at %1$s%2$s or more, or make it a free ticket.',
                    $cur,
                    number_format($minimum, 2),
                    number_format(PlatformFee::organizerNet($price, $organizer, $country), 2),
                );
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Whether a submitted ticket type carries a usable group price: paid, a
     * group of at least two, and cheaper per ticket than buying singly. Anything
     * else is saved as no group price at all rather than as a "discount" that
     * costs more.
     */
    private static function groupPriced(array $row): bool
    {
        return ($row['kind'] ?? null) === 'paid'
            && ! empty($row['group_min']) && (int) $row['group_min'] >= 2
            && isset($row['group_price']) && $row['group_price'] !== ''
            && (float) $row['group_price'] > 0
            && (float) $row['group_price'] < (float) ($row['price'] ?? 0);
    }

    /**
     * Regions for the event form, each with the timezones of its country so
     * the browser can suggest one from its own timezone.
     *
     * @param  list<array<string, mixed>>  $regions
     * @return list<array<string, mixed>>
     */
    private function regionOptions(array $regions): array
    {
        return array_map(fn (array $r) => [
            'code' => $r['code'], 'name' => $r['name'], 'flag' => $r['flag'], 'country' => $r['country'],
            'timezone' => $r['timezone'], 'area' => $r['area'], 'default' => $r['default'],
            'zones' => \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, $r['country']),
        ], $regions);
    }

    /** @return list<string> the regions this event may be saved in */
    private function regionCodes(Request $request, ?Event $event): array
    {
        return array_column(OrganizerCountry::regions($event?->user ?? $request->user(), $request->user(), $event), 'code');
    }

    /** @return array<string, array<string, mixed>> region code => PlatformFee::toArray() there */
    private function feesByRegion(User $organizer): array
    {
        return collect(Regions::enabled())
            ->mapWithKeys(fn (array $r) => [$r['code'] => PlatformFee::toArray($organizer, $r['country'])])
            ->all();
    }

    /** The region this organizer last ran an event in, if they can still use it. */
    private function suggestedRegion(Request $request): ?string
    {
        $last = Event::whereIn('user_id', $request->user()->manageableOwnerIds())->latest('id')->value('region');

        return in_array($last, $this->regionCodes($request, null), true) ? $last : null;
    }

    /**
     * Settle the region and the timezone together.
     *
     * A region the organizer picked is kept, and a timezone that is not one
     * of its country's is replaced by the region's own — an event "in
     * Singapore" keeps Singapore time. When no region is sent (an older form,
     * an edit that leaves it alone), the timezone says where the event is;
     * failing that it stays where it was, then the organizer's last region,
     * then the default. Always one the event's owner may use: a clock set to
     * Singapore does not move a Malaysian organizer's event there.
     */
    private function settleRegion(array $data, Request $request, ?Event $event = null): array
    {
        $picked = Regions::find($data['region'] ?? null);
        $timezone = $data['timezone'] ?? null;
        $fits = fn (?array $r) => $r && in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, $r['country']), true);
        $current = Regions::find($event?->region);
        $allowed = $this->regionCodes($request, $event);

        $region = $picked
            ?? ($fits($current) ? $current : null)
            ?? Regions::forTimezone($timezone)
            ?? $current
            ?? Regions::find($this->suggestedRegion($request))
            ?? Regions::default();

        $settled = $picked;
        if (! in_array($region['code'], $allowed, true)) {
            $region = $settled = $current ?? Regions::find($allowed[0] ?? null) ?? Regions::default();
        }

        $data['region'] = $region['code'];

        if ($settled && ! $fits($settled)) {
            $data['timezone'] = $settled['timezone'];
        }

        return $data;
    }

    /** Map validated input to the event's own columns (status derived from `publish`). */
    private function eventAttributes(array $data): array
    {
        return [
            'title' => $data['title'],
            'subtitle' => $data['subtitle'] ?? null,
            'category_id' => $data['category_id'] ?? null,
            // The description is authored in a rich editor, so it arrives as
            // HTML from an organizer — a less trusted author than the superadmin
            // writing CMS pages. Same sanitiser, applied here for the same
            // reason: strip scripts, inline handlers and javascript: URLs while
            // leaving the formatting they actually wrote. Colours that came in
            // with pasted text go too (see withoutColours).
            'description' => HtmlSanitizer::withoutColours(HtmlSanitizer::clean($data['description'] ?? null)) ?: null,
            'cover_image' => $data['cover_image'] ?? null,
            'banner_image' => $data['banner_image'] ?? null,
            'gallery' => $data['gallery'] ?? [],
            // Sanitised here so ids are minted once and kept: they are the keys
            // every answer already placed is stored under.
            'custom_fields' => CustomFields::sanitize($data['custom_fields'] ?? []),
            'show_participants' => $data['show_participants'] ?? true,
            'show_reviews' => $data['show_reviews'] ?? true,
            'daily_checkin' => $data['daily_checkin'] ?? false,
            'refund_policy' => $data['refund_policy'] ?? 'until_event',
            'refund_policy_note' => $data['refund_policy_note'] ?? null,
            // seating_enabled is derived from the mode so the existing reserved-seating
            // checkout/rendering keeps working unchanged.
            'ticketing_mode' => $data['ticketing_mode'] ?? 'general',
            'seating_enabled' => ($data['ticketing_mode'] ?? 'general') === 'reserved',
            'auto_assign_tables' => ($data['ticketing_mode'] ?? 'general') === 'tables' ? ($data['auto_assign_tables'] ?? false) : false,
            'table_choice' => ($data['ticketing_mode'] ?? 'general') === 'tables' && ($data['table_choice'] ?? false),
            'table_choice_limit' => ($data['ticketing_mode'] ?? 'general') === 'tables' && ($data['table_choice'] ?? false)
                ? ($data['table_choice_limit'] ?? null) : null,
            'tables_per_ticket_type' => ($data['ticketing_mode'] ?? 'general') === 'tables' && ($data['tables_per_ticket_type'] ?? false),
            'visibility' => $data['visibility'],
            'timezone' => $data['timezone'],
            'region' => $data['region'],
            'is_online' => $data['is_online'] ?? false,
            'venue_name' => $data['venue_name'] ?? null,
            'venue_address' => $data['venue_address'] ?? null,
            'city' => ($data['is_online'] ?? false) ? null : ($data['city'] ?? null),
            'online_url' => $data['online_url'] ?? null,
            'capacity' => $data['capacity'] ?? null,
            'status' => ($data['publish'] ?? false) ? 'published' : 'draft',
            'published_at' => ($data['publish'] ?? false) ? now() : null,
            'starts_at' => collect($data['sessions'] ?? [])->min('starts_at'),
            'ends_at' => Event::lastEnd($data['sessions'] ?? [], $data['timezone']),
        ];
    }

    /** Upsert the sessions in the payload and delete any the host removed. */
    private function syncSessions(Event $event, array $rows): void
    {
        $keep = [];
        foreach ($rows as $i => $row) {
            $attrs = [
                'title' => $row['title'] ?? null,
                'starts_at' => $row['starts_at'],
                'ends_at' => $row['ends_at'] ?? null,
                'capacity' => $row['capacity'] ?? null,
                'sort_order' => $i,
            ];
            $model = ! empty($row['id'])
                ? $event->sessions()->whereKey($row['id'])->first()
                : null;
            $model ? $model->update($attrs) : $model = $event->sessions()->create($attrs);
            $keep[] = $model->id;
        }
        $event->sessions()->whereKeyNot($keep)->delete();
    }

    /** Upsert ticket types and delete removed ones (safe pre-sales in P1). */
    private function syncTicketTypes(Event $event, array $rows): void
    {
        $keep = [];
        foreach ($rows as $i => $row) {
            $attrs = [
                'name' => $row['name'],
                'description' => $row['description'] ?? null,
                'kind' => $row['kind'],
                'price' => $row['kind'] === 'free' ? 0 : $row['price'],
                // Normal price only counts when it's higher than the selling price.
                'compare_at_price' => ($row['kind'] === 'paid' && ! empty($row['compare_at_price']) && (float) $row['compare_at_price'] > (float) $row['price'])
                    ? $row['compare_at_price'] : null,
                'group_min' => self::groupPriced($row) ? (int) $row['group_min'] : null,
                'group_price' => self::groupPriced($row) ? $row['group_price'] : null,
                'quantity' => $row['quantity'] ?? null,
                'min_per_order' => $row['min_per_order'],
                'max_per_order' => $row['max_per_order'],
                'sales_start' => $row['sales_start'] ?? null,
                'sales_end' => $row['sales_end'] ?? null,
                'is_active' => $row['is_active'] ?? true,
                'sort_order' => $i,
                // Priced in the event's country's currency (CountryRates).
                'currency' => CountryRates::forEvent($event)['currency'],
            ];
            $model = ! empty($row['id'])
                ? $event->ticketTypes()->whereKey($row['id'])->first()
                : null;
            $model ? $model->update($attrs) : $model = $event->ticketTypes()->create($attrs);
            $keep[] = $model->id;
        }
        // Only prune MANUAL ticket types — seat-section-backed ones are managed by syncSeatSections.
        $event->ticketTypes()->whereNull('seat_section_id')->whereKeyNot($keep)->delete();
    }

    /**
     * Check a whole promo-code payload BEFORE anything is written.
     *
     * Separate from syncDiscountCodes because the checks are cross-row: a
     * payload with EARLYBIRD twice passes every per-row rule and only collides
     * once the second one is inserted. Discovering that mid-write left the
     * first code already created against a half-saved event, which is exactly
     * the state a validation error is supposed to prevent.
     *
     * $event is null when the event is being created, in which case there are
     * no existing codes to clash with.
     */
    private function assertDiscountCodesAreValid(array $rows, ?Event $event): void
    {
        $seen = [];

        foreach (array_values($rows) as $i => $row) {
            $code = strtoupper(trim((string) ($row['code'] ?? '')));

            if (isset($seen[$code])) {
                throw ValidationException::withMessages([
                    "discounts.{$i}.code" => "“{$code}” is listed twice — each code may only appear once.",
                ]);
            }
            $seen[$code] = true;

            // A percentage over 100 would pay the buyer to attend.
            if (($row['kind'] ?? null) === 'percent' && (float) ($row['value'] ?? 0) > 100) {
                throw ValidationException::withMessages([
                    "discounts.{$i}.value" => 'A percentage discount can’t be more than 100%.',
                ]);
            }

            // Another code on this event already owns the string — including one
            // the organizer did not have open in the builder.
            $clash = $event?->discountCodes()
                ->where('code', $code)
                ->when(! empty($row['id']), fn ($q) => $q->whereKeyNot($row['id']))
                ->exists();

            if ($clash) {
                throw ValidationException::withMessages([
                    "discounts.{$i}.code" => "“{$code}” is already a code on this event.",
                ]);
            }
        }
    }

    /**
     * Write the event's promo codes from the builder. Validated already — see
     * assertDiscountCodesAreValid.
     *
     * A code that has already been redeemed is never silently dropped: removing
     * it from the builder deactivates it instead of deleting it, so the orders
     * that used it keep pointing at something and the organizer can still see
     * it in the promo-code report. Unused codes are deleted outright.
     */
    private function syncDiscountCodes(Event $event, array $rows): void
    {
        $keep = [];

        foreach (array_values($rows) as $row) {
            $attrs = [
                'code' => strtoupper(trim($row['code'])),
                'kind' => $row['kind'],
                'value' => $row['value'],
                'min_subtotal' => $row['min_subtotal'] ?? null,
                'max_redemptions' => $row['max_redemptions'] ?? null,
                // Whole days in the event's timezone: 12:00 AM on the first,
                // 11:59 PM on the last. See DiscountCode::startOfDayIn.
                'starts_at' => DiscountCode::startOfDayIn($row['starts_at'] ?? null, $event->timezone),
                'ends_at' => DiscountCode::endOfDayIn($row['ends_at'] ?? null, $event->timezone),
                'is_active' => $row['is_active'] ?? true,
                'is_public' => $row['is_public'] ?? false,
            ];

            $model = ! empty($row['id']) ? $event->discountCodes()->whereKey($row['id'])->first() : null;
            $model ? $model->update($attrs) : $model = $event->discountCodes()->create($attrs);
            $keep[] = $model->id;
        }

        foreach ($event->discountCodes()->whereKeyNot($keep)->get() as $code) {
            $code->redemptions > 0 ? $code->update(['is_active' => false, 'is_public' => false]) : $code->delete();
        }
    }

    /**
     * Upsert reserved-seating sections. Each section is backed by a ticket type
     * (so pricing/inventory/refunds reuse the existing machinery) and, when
     * "seated", owns a generated grid of individual seats.
     */
    private function syncSeatSections(Event $event, array $rows): void
    {
        $keep = [];
        foreach (array_values($rows) as $i => $row) {
            $kind = in_array($row['kind'] ?? 'seated', ['ga', 'stage'], true) ? $row['kind'] : 'seated';
            $price = $kind === 'stage' ? 0.0 : (float) ($row['price'] ?? 0);
            $rowsN = $kind === 'seated' ? max(1, (int) ($row['rows'] ?? 1)) : null;
            $colsN = $kind === 'seated' ? max(1, (int) ($row['cols'] ?? 1)) : null;
            $capacity = $kind === 'ga' ? max(1, (int) ($row['capacity'] ?? 1)) : null;
            $qty = $kind === 'seated' ? $rowsN * $colsN : $capacity;
            $start = strtoupper(substr((string) ($row['row_label_start'] ?? 'A'), 0, 1)) ?: 'A';

            $section = ! empty($row['id']) ? $event->seatSections()->whereKey($row['id'])->first() : null;
            $attrs = [
                'name' => $row['name'], 'color' => $row['color'] ?? '#6c63ff', 'kind' => $kind,
                'price' => $price, 'currency' => CountryRates::forEvent($event)['currency'],
                'rows' => $rowsN, 'cols' => $colsN, 'capacity' => $capacity, 'sort_order' => $i,
                'x' => (int) ($row['x'] ?? 20), 'y' => (int) ($row['y'] ?? 20),
                'width' => isset($row['width']) ? (int) $row['width'] : null,
                'height' => isset($row['height']) ? (int) $row['height'] : null,
                'row_label_start' => $start,
                'curve' => $kind === 'seated' ? max(0, min(100, (int) ($row['curve'] ?? 0))) : 0,
                'rotation' => max(0, min(359, (int) ($row['rotation'] ?? 0))),
            ];
            $section ? $section->update($attrs) : $section = $event->seatSections()->create($attrs);

            // A stage is a layout marker — no ticket type, no seats.
            if ($kind === 'stage') {
                $section->ticketType?->delete();
                $section->update(['ticket_type_id' => null]);
                $section->seats()->where('status', 'available')->delete();
                $keep[] = $section->id;

                continue;
            }

            $ttAttrs = [
                'seat_section_id' => $section->id, 'name' => $section->name,
                'kind' => $price > 0 ? 'paid' : 'free', 'price' => $price, 'currency' => CountryRates::forEvent($event)['currency'],
                'quantity' => $qty, 'min_per_order' => 1, 'max_per_order' => max(1, min(20, (int) $qty)),
                'is_active' => true, 'sort_order' => $i,
            ];
            if ($section->ticketType) {
                $section->ticketType->update($ttAttrs);
            } else {
                $tt = $event->ticketTypes()->create($ttAttrs);
                $section->update(['ticket_type_id' => $tt->id]);
            }

            if ($kind === 'seated') {
                $this->syncSeats($section->fresh(), $rowsN, $colsN, $start);
            } else {
                $section->seats()->where('status', 'available')->delete();
            }

            $keep[] = $section->id;
        }

        foreach ($event->seatSections()->whereKeyNot($keep)->get() as $stale) {
            $stale->ticketType?->delete();
            $stale->delete(); // cascades its seats
        }
    }

    /** Rebuild a seated section's grid, never touching seats that are held/sold. */
    private function syncSeats(SeatSection $section, int $rows, int $cols, string $start = 'A'): void
    {
        $offset = max(0, ord($start) - 65);
        $existing = $section->seats()->get()->keyBy('label');
        $keep = [];
        $order = 0;
        for ($r = 0; $r < $rows; $r++) {
            $rowLabel = $this->rowLabel($offset + $r);
            for ($c = 1; $c <= $cols; $c++) {
                $label = $rowLabel.$c;
                if ($seat = $existing->get($label)) {
                    $seat->update(['row_label' => $rowLabel, 'number' => $c, 'sort_order' => $order]);
                } else {
                    $section->seats()->create([
                        'event_id' => $section->event_id, 'row_label' => $rowLabel, 'number' => $c,
                        'label' => $label, 'status' => 'available', 'sort_order' => $order,
                    ]);
                }
                $keep[] = $label;
                $order++;
            }
        }
        $section->seats()->whereNotIn('label', $keep)->where('status', 'available')->delete();
    }

    /** 0→A, 25→Z, 26→AA … for row labels. */
    private function rowLabel(int $i): string
    {
        $label = '';
        $i++;
        while ($i > 0) {
            $i--;
            $label = chr(65 + ($i % 26)).$label;
            $i = intdiv($i, 26);
        }

        return $label;
    }
}
