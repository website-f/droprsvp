<?php

namespace App\Http\Controllers\Host;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Order;
use App\Models\Payout;
use App\Support\CountryRates;
use App\Support\Csv;
use App\Support\Dates;
use App\Support\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The organizer's invoice hub — distinct from the buyer's "my invoices" (which
 * lists their own purchases). Here an organizer sees the invoices for the money
 * flowing to them: payout invoices, and per-event the attendees' order invoices.
 */
class InvoiceController extends Controller
{
    /** Payout invoices + a paginated list of the organizer's events. */
    public function index(Request $request)
    {
        $userId = $request->user()->id;

        $payouts = Payout::where('user_id', $userId)->latest()->get()->map(fn (Payout $p) => [
            'reference' => $p->reference,
            'amount' => (float) $p->amount,
            'currency' => $p->currency,
            'status' => $p->status,
            'requested_at' => Dates::display($p->requested_at, 'j M Y'),
            'paid_at' => Dates::display($p->paid_at, 'j M Y'),
        ]);

        $events = Event::whereIn('user_id', $request->user()->manageableOwnerIds())
            ->withCount(['orders as invoices_count' => fn ($q) => $q->whereIn('status', ['paid', 'refunded'])])
            ->withSum(['orders as revenue' => fn ($q) => $q->where('status', 'paid')], \DB::raw('total - fees - refunded_amount'))
            ->orderByRaw('starts_at is null, starts_at desc')
            ->paginate(12)
            ->withQueryString()
            ->through(fn (Event $e) => [
                'slug' => $e->slug,
                'title' => $e->title,
                'status' => $e->status,
                'when' => $e->starts_at?->setTimezone($e->timezone)->format('j M Y'),
                'invoices' => (int) $e->invoices_count,
                'revenue' => round((float) ($e->revenue ?? 0), 2),
                'currency' => CountryRates::forEvent($e)['currency'],
            ]);

        return inertia('host/invoices/index', [
            'payouts' => $payouts,
            'events' => $events,
        ]);
    }

    /** All attendee (order) invoices for one of the organizer's events. */
    public function event(Request $request, Event $event)
    {
        $this->authorize('update', $event);

        $orders = $event->orders()
            ->whereIn('status', ['paid', 'refunded'])
            ->withCount('tickets')
            // WHICH ticket was bought, not just how many. An event with a
            // "Session A" and a "Session B" showed an amount and a count here,
            // so there was no way to tell from the revenue page which session
            // the money was for. Eager-loaded: one query for the page, not one
            // per invoice.
            ->with('items:id,order_id,name,quantity,unit_price')
            ->latest('paid_at')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Order $o) => [
                'reference' => $o->reference,
                'buyer' => $o->buyer_name ?: 'Guest',
                'email' => $o->buyer_email,
                'tickets' => $o->tickets_count,
                // The name is the snapshot taken at purchase, so renaming a
                // ticket type later never rewrites what an old invoice says.
                'types' => $o->items->map(fn ($i) => [
                    'name' => $i->name,
                    'quantity' => (int) $i->quantity,
                    'unit_price' => (float) $i->unit_price,
                ])->values(),
                'total' => (float) $o->total,
                'currency' => $o->currency,
                'status' => $o->status,
                'date' => $o->paid_at?->setTimezone($event->timezone)->format('j M Y, g:i A'),
            ]);

        // Revenue split by ticket type, so the page answers "which session sold?"
        // at a glance rather than only per invoice. Refunds are netted off the
        // order, not the line, so this is gross per type — labelled as such.
        $byType = $event->orders()
            ->where('orders.status', 'paid')
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->groupBy('order_items.name')
            ->orderByDesc('gross')
            ->get([
                'order_items.name',
                \DB::raw('SUM(order_items.quantity) as sold'),
                \DB::raw('SUM(order_items.line_total) as gross'),
            ])
            ->map(fn ($row) => [
                'name' => $row->name,
                'sold' => (int) $row->sold,
                'gross' => round((float) $row->gross, 2),
            ]);

        $gross = (float) $event->orders()->where('status', 'paid')->sum(\DB::raw('total - fees - refunded_amount'));

        return inertia('host/invoices/event', [
            'event' => ['slug' => $event->slug, 'title' => $event->title, 'gross' => round($gross, 2), 'currency' => CountryRates::forEvent($event)['currency']],
            'orders' => $orders,
            'byType' => $byType,
        ]);
    }

    /**
     * Every event as a CSV row for the organizer's books: what buyers paid,
     * what went back, the platform's commission and the organizer's share.
     *
     * The same arithmetic as the page and the Finance page (PayoutService):
     * net = total − fees − refunded_amount over PAID orders. Gross and refunds
     * also count fully refunded orders (their total is refunded in full and
     * their fee is zeroed), so a refund shows in both columns and nets to
     * nothing — Gross − Refunds − Fee = Net on every row.
     */
    public function exportIndex(Request $request): StreamedResponse
    {
        $ownerIds = $request->user()->manageableOwnerIds();
        $settled = fn ($q) => $q->whereIn('status', ['paid', 'refunded']);
        $paid = fn ($q) => $q->where('status', 'paid');

        return response()->streamDownload(function () use ($ownerIds, $settled, $paid) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Excel reads UTF-8 titles correctly with a BOM
            fputcsv($out, ['Event', 'Date', 'Status', 'Tickets sold', 'Gross sales', 'Refunds', 'Platform fee', 'Net to organizer', 'Currency']);

            Event::whereIn('user_id', $ownerIds)
                ->withCount(['tickets as sold' => fn ($q) => $q->whereIn('status', ['valid', 'checked_in'])])
                ->withSum(['orders as gross' => $settled], 'total')
                ->withSum(['orders as refunds' => $settled], 'refunded_amount')
                ->withSum(['orders as platform_fee' => $paid], 'fees')
                ->withSum(['orders as net' => $paid], \DB::raw('total - fees - refunded_amount'))
                ->orderByRaw('starts_at is null, starts_at desc')
                ->orderBy('id')
                ->chunk(200, function ($events) use ($out) {
                    foreach ($events as $e) {
                        fputcsv($out, Csv::row([
                            $e->title,
                            $e->starts_at?->setTimezone($e->timezone ?: config('app.timezone'))->format('Y-m-d'),
                            $e->status,
                            (int) $e->sold,
                            $this->amount($e->gross),
                            $this->amount($e->refunds),
                            $this->amount($e->platform_fee),
                            $this->amount($e->net),
                            CountryRates::forEvent($e)['currency'],
                        ]));
                    }
                });

            fclose($out);
        }, 'invoices-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * One event's attendee invoices as a CSV — one row per order, the same
     * orders the page lists (paid and refunded), with the money broken down
     * the way an accountant reconciles it.
     */
    public function exportEvent(Request $request, Event $event): StreamedResponse
    {
        $this->authorize('update', $event);

        return response()->streamDownload(function () use ($event) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Reference', 'Date', 'Buyer name', 'Email', 'Phone', 'Ticket types', 'Tickets',
                'Subtotal', 'Discount', 'Tax', 'Total', 'Refunded', 'Platform fee', 'Net to organizer',
                'Currency', 'Status', 'Payment method',
            ]);

            $event->orders()
                ->whereIn('status', ['paid', 'refunded'])
                ->withCount('tickets')
                ->with('items:id,order_id,name,quantity')
                ->orderBy('paid_at')
                ->orderBy('id')
                ->chunk(500, function ($orders) use ($out, $event) {
                    foreach ($orders as $o) {
                        fputcsv($out, Csv::row([
                            $o->reference,
                            $o->paid_at?->setTimezone($event->timezone ?: config('app.timezone'))->format('Y-m-d H:i'),
                            $o->buyer_name,
                            $o->buyer_email,
                            $o->buyer_phone,
                            $o->items->map(fn ($i) => $i->name.((int) $i->quantity > 1 ? ' x'.(int) $i->quantity : ''))->implode('; '),
                            (int) $o->tickets_count,
                            $this->amount($o->subtotal),
                            $this->amount($o->discount),
                            $this->amount($o->tax),
                            $this->amount($o->total),
                            $this->amount($o->refunded_amount),
                            $this->amount($o->fees),
                            // What this order settles to the organizer (PayoutService).
                            $this->amount($o->status === 'paid' ? (float) $o->total - (float) $o->fees - (float) $o->refunded_amount : 0),
                            $o->currency ?: 'MYR',
                            $o->status,
                            $this->paymentMethod($o),
                        ]));
                    }
                });

            fclose($out);
        }, 'invoices-'.$event->slug.'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function amount(mixed $value): string
    {
        return number_format(round((float) ($value ?? 0), 2), 2, '.', '');
    }

    /** "Online banking (FPX) - Maybank", "Card - Visa", "Free". */
    private function paymentMethod(Order $o): string
    {
        $described = PaymentMethod::describe($o->payment_method, $o->payment_brand);

        if ($described) {
            return $described['label'].($described['brand_label'] ? ' - '.$described['brand_label'] : '');
        }

        return (float) $o->total <= 0 ? 'Free' : ($o->gateway ? Str::headline($o->gateway) : '');
    }
}
