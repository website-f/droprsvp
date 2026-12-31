<?php

namespace App\Support;

use App\Models\Event;
use App\Models\Order;
use App\Models\Payout;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Has the organizer been paid for this event yet?
 *
 * Payouts are made per organizer, not per event — an organizer withdraws a
 * sum from their balance. To answer per event, an organizer's payouts are
 * applied to their events oldest first (by when the event ended), the same
 * order their takings become available to withdraw (PayoutService). So with
 * RM500 paid out and events owed RM300 then RM400, the first reads "Paid" and
 * the second "Part paid (RM200 of RM400)".
 *
 * An event's share is what the organizer is owed from it: paid orders'
 * total − platform fee − refunds, exactly as PayoutService counts it.
 *
 * Each currency has its own pot: a payout in ringgit pays for ringgit sales,
 * never for an event that sold in Singapore dollars.
 */
final class EventPayoutStatus
{
    /**
     * @param  iterable<int, Event>  $events  needs id + user_id
     * @return array<int, array{owed: float, paid: float, status: string}> keyed by event id
     *                                                                     status: paid | requested | partial | unpaid | none
     */
    public static function for(iterable $events): array
    {
        $organizerIds = collect($events)->pluck('user_id')->filter()->unique()->values();

        if ($organizerIds->isEmpty()) {
            return [];
        }

        // Every event of these organizers, oldest-ending first.
        $all = DB::table('events')
            ->whereIn('user_id', $organizerIds)
            ->whereNull('deleted_at')
            ->where('visibility', '!=', Event::TEST)
            ->orderByRaw('coalesce(ends_at, starts_at, created_at)')
            ->orderBy('id')
            ->get(['id', 'user_id']);

        $owed = Order::whereIn('event_id', $all->pluck('id'))
            ->where('status', 'paid')
            ->groupBy('event_id', 'currency')
            ->selectRaw('event_id, currency, sum(total - fees - refunded_amount) as owed')
            ->get()
            ->groupBy('event_id');

        $payouts = Payout::whereIn('user_id', $organizerIds)
            ->whereIn('status', ['paid', 'pending', 'processing'])
            ->groupBy('user_id', 'status', 'currency')
            ->selectRaw('user_id, status, currency, sum(amount) as total')
            ->get()
            ->groupBy('user_id');

        $out = [];

        foreach ($all->groupBy('user_id') as $userId => $organizerEvents) {
            $rows = $payouts->get($userId, collect());
            $sum = fn (Collection $of) => $of->groupBy('currency')->map(fn ($r) => (float) $r->sum('total'))->all();
            $paidLeft = $sum($rows->where('status', 'paid'));
            $requestedLeft = $sum($rows->whereIn('status', ['pending', 'processing']));

            foreach ($organizerEvents as $e) {
                $due = $fromPaid = $fromRequested = 0.0;

                foreach ($owed->get($e->id, []) as $line) {
                    $share = round(max(0.0, (float) $line->owed), 2);
                    $paid = min($share, $paidLeft[$line->currency] ?? 0.0);
                    $requested = min($share - $paid, $requestedLeft[$line->currency] ?? 0.0);
                    $paidLeft[$line->currency] = ($paidLeft[$line->currency] ?? 0.0) - $paid;
                    $requestedLeft[$line->currency] = ($requestedLeft[$line->currency] ?? 0.0) - $requested;
                    $due += $share;
                    $fromPaid += $paid;
                    $fromRequested += $requested;
                }

                if ($due <= 0) {
                    $out[$e->id] = ['owed' => 0.0, 'paid' => 0.0, 'status' => 'none'];

                    continue;
                }

                $status = match (true) {
                    $fromPaid >= $due - 0.005 => 'paid',
                    $fromPaid + $fromRequested >= $due - 0.005 => 'requested',
                    $fromPaid > 0 => 'partial',
                    default => 'unpaid',
                };

                $out[$e->id] = ['owed' => round($due, 2), 'paid' => round($fromPaid, 2), 'status' => $status];
            }
        }

        return $out;
    }

    /** Human label for a status. */
    public static function label(string $status): string
    {
        return match ($status) {
            'paid' => 'Paid out',
            'requested' => 'Payout in progress',
            'partial' => 'Part paid',
            'unpaid' => 'Not paid yet',
            default => '—',
        };
    }

    /** @param  Collection<int, mixed>|array<int, mixed>  $events */
    public static function forOne(mixed $event): array
    {
        return self::for([$event])[$event->id] ?? ['owed' => 0.0, 'paid' => 0.0, 'status' => 'none'];
    }
}
