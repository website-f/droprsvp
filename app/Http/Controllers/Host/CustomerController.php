<?php

namespace App\Http\Controllers\Host;

use App\Http\Controllers\Controller;
use App\Models\EmailConsent;
use App\Models\Event;
use App\Models\Order;
use App\Services\PayoutService;
use App\Support\AttendeeDirectory;
use App\Support\Cities;
use App\Support\CountryRates;
use App\Support\Csv;
use App\Support\CustomFields;
use App\Support\Dates;
use App\Support\Edm\Consent;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Everyone who has bought from this organizer, across all their events — one
 * row per person (by email), with what they bought and when. The per-event
 * attendee list answers "who is coming to this"; this answers "who are my
 * customers", and exports them.
 *
 * Built as one grouped query over paid orders, so a list of thousands pages
 * and exports without loading every order into PHP.
 */
class CustomerController extends Controller
{
    private const SORTS = [
        'recent' => 'last_at',
        'spent' => 'spent',
        'orders' => 'orders',
        'name' => 'name',
    ];

    public function index(Request $request)
    {
        $events = $this->events($request);
        [$event, $q, $sort] = $this->filters($request, $events);

        $rows = DB::query()
            ->fromSub($this->grouped($events->pluck('id')->all(), $event?->id, $q), 'c')
            ->when($sort === 'name', fn ($w) => $w->orderBy('name'), fn ($w) => $w->orderByDesc(self::SORTS[$sort]))
            ->orderBy('email')
            ->paginate(25)
            ->withQueryString();

        $titles = $events->pluck('title', 'id');
        $subscribed = $this->subscribed($request, collect($rows->items())->pluck('email')->all());

        $totals = DB::query()->fromSub($this->grouped($events->pluck('id')->all(), $event?->id, $q), 't')
            ->selectRaw('COUNT(*) as people, COALESCE(SUM(orders), 0) as orders, COALESCE(SUM(tickets), 0) as tickets, COALESCE(SUM(spent), 0) as spent')
            ->first();

        return inertia('host/customers', [
            'customers' => [
                'data' => collect($rows->items())->map(fn ($r) => $this->row($r, $titles->all(), $subscribed))->all(),
                'links' => $rows->linkCollection(),
                'from' => $rows->firstItem(),
                'to' => $rows->lastItem(),
                'total' => $rows->total(),
            ],
            'totals' => [
                'people' => (int) $totals->people,
                'orders' => (int) $totals->orders,
                'tickets' => (int) $totals->tickets,
                'spent' => round((float) $totals->spent, 2),
            ],
            'currency' => $this->currency($request, $event),
            'filters' => ['q' => $q, 'event' => $event?->slug ?? '', 'sort' => $sort],
            'events' => $events->map(fn ($e) => ['value' => $e->slug, 'label' => $e->title])->values(),
        ]);
    }

    /** What "spent" is in: the chosen event's currency, else the organizer's own. */
    private function currency(Request $request, ?Event $event): string
    {
        return $event ? CountryRates::forEvent($event)['currency'] : app(PayoutService::class)->currencyFor($request->user());
    }

    /** The same list (with the same filters) as a CSV, streamed row by row. */
    public function export(Request $request): StreamedResponse
    {
        $events = $this->events($request);
        [$event, $q] = $this->filters($request, $events);
        $titles = $events->pluck('title', 'id')->all();
        $ids = $events->pluck('id')->all();
        $organizerIds = $request->user()->manageableOwnerIds();

        $name = 'customers'.($event ? '-'.$event->slug : '').'-'.now()->format('Y-m-d').'.csv';

        $currency = CountryRates::symbol($this->currency($request, $event));

        return response()->streamDownload(function () use ($ids, $event, $q, $titles, $organizerIds, $currency) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Excel reads UTF-8 names correctly with a BOM
            fputcsv($out, ['Name', 'Email', 'Phone', 'City', 'Gender', 'Age', 'Orders', 'Tickets', "Total spent ({$currency})", 'Events', 'First purchase', 'Last purchase', 'Gets your emails']);

            // A page at a time, so thousands of customers never sit in memory at once.
            DB::query()->fromSub($this->grouped($ids, $event?->id, $q), 'c')
                ->orderBy('email')
                ->chunk(500, function ($chunk) use ($out, $titles, $organizerIds) {
                    $subscribed = EmailConsent::whereIn('organizer_id', $organizerIds)
                        ->where('status', 'subscribed')
                        ->whereIn('email', $chunk->pluck('email')->all())
                        ->pluck('email')->flip()->all();

                    foreach ($chunk as $r) {
                        $row = $this->row($r, $titles, $subscribed);
                        fputcsv($out, Csv::row([
                            $row['name'], $row['email'], $row['phone'], $row['city'],
                            AttendeeDirectory::genderLabel($r->gender), $this->age($r->birth_year, $r->age_band),
                            $row['orders'], $row['tickets'], number_format($row['spent'], 2, '.', ''),
                            implode('; ', $row['events']), $row['first_at'], $row['last_at'],
                            $row['subscribed'] ? 'Yes' : 'No',
                        ]));
                    }
                });

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Everything one customer told this organizer, loaded when the organizer
     * opens them from the list: their profile from checkout, whether they
     * agreed to hear from this organizer, and every order with each ticket's
     * attendee and booking-question answers.
     *
     * Keyed by the email the list groups on. Only this organizer's (and their
     * team's) events are searched, so another organizer's buyer is a 404 —
     * the same answer as an address that never bought anything.
     */
    public function show(Request $request): JsonResponse
    {
        $email = Str::lower(trim(mb_substr((string) $request->query('email', ''), 0, 255)));
        abort_if($email === '', 404);

        $ownerIds = $request->user()->manageableOwnerIds();
        $events = Event::whereIn('user_id', $ownerIds)->get(['id', 'slug', 'title', 'timezone', 'custom_fields'])->keyBy('id');

        $orders = Order::whereIn('event_id', $events->keys()->all() ?: [0])
            ->whereIn('status', ['paid', 'refunded'])
            ->whereRaw('LOWER(buyer_email) = ?', [$email])
            ->with([
                'items:id,order_id,name,quantity',
                'tickets' => fn ($q) => $q->select(['id', 'order_id', 'ticket_type_id', 'attendee_name', 'attendee_email', 'status', 'custom_answers'])->orderBy('id'),
                'tickets.ticketType:id,name',
                'discountCode:id,code',
            ])
            ->latest('paid_at')->latest('id')
            ->get();

        abort_if($orders->isEmpty(), 404);

        // The newest answer wins: someone who moved city or corrected their
        // birth year on a later booking is shown as they are now.
        $latest = fn (string $column) => $orders->first(fn (Order $o) => filled($o->{$column}))?->{$column};
        $birthYear = $latest('buyer_birth_year') ? (int) $latest('buyer_birth_year') : null;
        $city = $latest('buyer_city');

        $consent = EmailConsent::whereIn('organizer_id', $ownerIds)
            ->whereIn('scope', array_map(fn ($id) => Consent::scope($id), $ownerIds))
            ->where('email', $email)
            ->orderByRaw("status = 'subscribed' desc")
            ->first();

        $fields = [];

        return response()->json([
            'customer' => [
                'name' => $latest('buyer_name') ?: '—',
                'email' => $email,
                'phone' => $latest('buyer_phone'),
                'city' => $city,
                'state' => Cities::stateForCity($city),
                'gender' => AttendeeDirectory::genderLabel($latest('buyer_gender')),
                'birth_year' => $birthYear,
                'age' => $birthYear ? (int) now()->format('Y') - $birthYear : null,
                'age_band' => $latest('buyer_age_band'),
                'source' => AttendeeDirectory::sourceLabel($latest('buyer_source')),
                'consent' => $consent ? [
                    'subscribed' => $consent->status === 'subscribed',
                    'since' => Dates::display($consent->status === 'subscribed' ? $consent->consented_at : $consent->unsubscribed_at, 'j M Y'),
                ] : null,
            ],
            'orders' => $orders->map(function (Order $o) use ($events, &$fields) {
                $event = $events->get($o->event_id);
                $fields[$o->event_id] ??= CustomFields::forEvent($event);

                return [
                    'reference' => $o->reference,
                    'event' => $event->title,
                    'event_slug' => $event->slug,
                    'date' => $o->paid_at?->setTimezone($event->timezone ?: config('app.timezone'))->format('j M Y, g:i A'),
                    'status' => $o->status,
                    'tickets' => $o->tickets->count() ?: (int) $o->items->sum('quantity'),
                    'items' => $o->items->map(fn ($i) => ['name' => $i->name, 'quantity' => (int) $i->quantity])->values(),
                    'total' => (float) $o->total,
                    'discount' => (float) $o->discount,
                    'code' => $o->discountCode?->code,
                    'refunded' => (float) $o->refunded_amount,
                    'currency' => $o->currency ?: 'MYR',
                    'notes' => $o->notes,
                    'attendees' => $o->tickets->map(function ($t) use ($o, $event, $fields) {
                        $answers = CustomFields::readable($event, $t->custom_answers, $fields[$o->event_id]);

                        return [
                            'name' => $t->attendee_name ?: ($o->buyer_name ?: 'Guest'),
                            'email' => $t->attendee_email,
                            'type' => $t->ticketType?->name,
                            'status' => $t->status,
                            // Every question the event asks, answered or not — as on the attendee profile.
                            'answers' => array_map(fn (array $f) => ['label' => $f['label'], 'answer' => $answers[$f['label']] ?? null], $fields[$o->event_id]),
                        ];
                    })->values(),
                ];
            })->values(),
        ]);
    }

    /** "27" from a birth year, else the age band they picked, for the export. */
    private function age(mixed $birthYear, ?string $band): ?string
    {
        return $birthYear ? (string) ((int) now()->format('Y') - (int) $birthYear) : $band;
    }

    /** One row per buyer email over the organizer's paid orders. */
    private function grouped(array $eventIds, ?int $eventId, string $q): QueryBuilder
    {
        // Tickets per order, joined in (an aggregate over a correlated
        // subquery is not something every database accepts).
        $tickets = DB::table('order_items')->groupBy('order_id')->selectRaw('order_id, SUM(quantity) as qty');

        return DB::table('orders')
            ->leftJoinSub($tickets, 'oi', 'oi.order_id', '=', 'orders.id')
            ->whereIn('event_id', $eventId ? [$eventId] : ($eventIds ?: [0]))
            ->where('status', 'paid')
            ->whereNotNull('buyer_email')
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s
                ->where('buyer_name', 'like', "%{$q}%")
                ->orWhere('buyer_email', 'like', "%{$q}%")
                ->orWhere('buyer_phone', 'like', "%{$q}%")))
            ->groupBy(DB::raw('LOWER(buyer_email)'))
            ->selectRaw('LOWER(buyer_email) as email')
            ->selectRaw('MAX(buyer_name) as name')
            ->selectRaw('MAX(buyer_phone) as phone')
            ->selectRaw('MAX(buyer_city) as city')
            ->selectRaw('MAX(buyer_gender) as gender')
            ->selectRaw('MAX(buyer_birth_year) as birth_year')
            ->selectRaw('MAX(buyer_age_band) as age_band')
            ->selectRaw('COUNT(*) as orders')
            ->selectRaw('SUM(COALESCE(oi.qty, 0)) as tickets')
            ->selectRaw('SUM(total - refunded_amount) as spent')
            ->selectRaw('MIN(paid_at) as first_at')
            ->selectRaw('MAX(paid_at) as last_at')
            ->selectRaw('GROUP_CONCAT(DISTINCT event_id) as event_ids');
    }

    /** @return array<string, mixed> */
    private function row(object $r, array $titles, array $subscribed): array
    {
        $eventIds = array_filter(explode(',', (string) $r->event_ids));

        return [
            'name' => $r->name ?: '—',
            'email' => $r->email,
            'phone' => $r->phone,
            'city' => $r->city,
            'orders' => (int) $r->orders,
            'tickets' => (int) $r->tickets,
            'spent' => round((float) $r->spent, 2),
            'events' => array_values(array_filter(array_map(fn ($id) => $titles[(int) $id] ?? null, $eventIds))),
            'first_at' => Dates::display($r->first_at ? Carbon::parse($r->first_at) : null, 'j M Y'),
            'last_at' => Dates::display($r->last_at ? Carbon::parse($r->last_at) : null, 'j M Y'),
            'subscribed' => isset($subscribed[$r->email]),
        ];
    }

    /** Emails (of the given ones) that agreed to hear from this organizer. */
    private function subscribed(Request $request, array $emails): array
    {
        return EmailConsent::whereIn('organizer_id', $request->user()->manageableOwnerIds())
            ->where('status', 'subscribed')
            ->whereIn('email', $emails)
            ->pluck('email')->flip()->all();
    }

    private function events(Request $request)
    {
        return Event::whereIn('user_id', $request->user()->manageableOwnerIds())
            ->latest('starts_at')
            ->get(['id', 'slug', 'title']);
    }

    /** @return array{0: ?Event, 1: string, 2: string} */
    private function filters(Request $request, $events): array
    {
        $event = $request->filled('event') ? $events->firstWhere('slug', (string) $request->query('event')) : null;
        $q = trim(mb_substr((string) $request->query('q', ''), 0, 100));
        $sort = array_key_exists((string) $request->query('sort'), self::SORTS) ? (string) $request->query('sort') : 'recent';

        return [$event, $q, $sort];
    }
}
