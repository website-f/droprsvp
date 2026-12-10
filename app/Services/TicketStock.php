<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Order;
use App\Models\TicketType;
use App\Support\CheckoutFunnel;
use Illuminate\Support\Facades\DB;

/**
 * Keeps an event's "tickets left" true.
 *
 * Starting a checkout holds the tickets (ticket_types.sold goes up) so two
 * people can't buy the last one. A buyer who walks away leaves that hold
 * behind, and only the scheduled `orders:release-stale` gave it back — every
 * 10 minutes, for orders older than 30. When that job stalled, or between its
 * runs, abandoned checkouts kept a ticket type showing SOLD OUT with plenty
 * of real tickets unsold; on a free event, where people pick a quantity and
 * leave all the time, it happened easily ("12 tickets, 8 taken, sold out").
 *
 * reconcile() fixes an event on the spot, without waiting for the job:
 *  1. abandoned checkouts past the hold window are released (as the job does);
 *  2. each ticket type's counter is recounted from what really holds tickets
 *     — the live tickets issued, and checkouts still inside their window — so
 *     a counter that drifted for any reason is put right too.
 */
class TicketStock
{
    public function __construct(private readonly CheckoutService $checkout) {}

    public function reconcile(Event $event): void
    {
        // 1. Release this event's stale holds.
        Order::where('event_id', $event->id)
            ->where('status', 'pending')
            ->where('created_at', '<', now()->subMinutes(CheckoutFunnel::HOLD_MINUTES))
            ->get()
            ->each(fn (Order $order) => $this->checkout->release($order));

        // 2. Recount, per type: the tickets actually issued and live (the
        //    ground truth for every sale, however old), plus the tickets in
        //    checkouts still inside their hold window.
        $issued = DB::table('tickets')
            ->where('event_id', $event->id)
            ->whereIn('status', ['valid', 'checked_in'])
            ->whereNotNull('ticket_type_id')
            ->groupBy('ticket_type_id')
            ->selectRaw('ticket_type_id as id, count(*) as qty')
            ->pluck('qty', 'id');
        $pending = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)
            ->where('orders.status', 'pending')
            ->whereNotNull('order_items.ticket_type_id')
            ->groupBy('order_items.ticket_type_id')
            ->selectRaw('order_items.ticket_type_id as id, sum(order_items.quantity) as qty')
            ->pluck('qty', 'id');
        $held = collect($issued->keys())->merge($pending->keys())->unique()
            ->mapWithKeys(fn ($id) => [$id => (int) ($issued[$id] ?? 0) + (int) ($pending[$id] ?? 0)]);

        DB::transaction(function () use ($event, $held) {
            TicketType::where('event_id', $event->id)->lockForUpdate()->get()
                ->each(function (TicketType $tt) use ($held) {
                    $actual = (int) ($held[$tt->id] ?? 0);
                    if ($tt->sold !== $actual) {
                        $tt->forceFill(['sold' => $actual])->save();
                    }
                });
        });
    }
}
