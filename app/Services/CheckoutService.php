<?php

namespace App\Services;

use App\Mail\GuestAccountMail;
use App\Mail\OrderPlacedAdminMail;
use App\Mail\OrderPlacedOrganizerMail;
use App\Mail\OrderRefundedMail;
use App\Mail\TicketsIssued;
use App\Models\DiscountCode;
use App\Models\Event;
use App\Models\Order;
use App\Models\Seat;
use App\Models\SeatSection;
use App\Models\Setting;
use App\Models\TicketType;
use App\Models\User;
use App\Services\Payments\AirwallexGateway;
use App\Services\Payments\ConfirmsPayments;
use App\Services\Payments\Gateways;
use App\Services\Payments\PaymentGateway;
use App\Support\CountryRates;
use App\Support\PlatformFee;
use App\Support\Profile;
use App\Support\Tracking;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class CheckoutService
{
    /**
     * Reserve inventory and create a PENDING order for the selected tickets.
     *
     * @param  array<int,array{ticket_type_id:int,quantity:int}>  $items
     *
     * @throws ValidationException when a ticket is unavailable / limits are broken
     */
    public function start(Event $event, array $items, ?int $userId = null, array $seatIds = []): Order
    {
        $wanted = collect($items)
            ->map(fn ($i) => ['ticket_type_id' => (int) $i['ticket_type_id'], 'quantity' => (int) $i['quantity']])
            ->filter(fn ($i) => $i['quantity'] > 0)
            ->values();
        $seatIds = collect($seatIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        if ($wanted->isEmpty() && $seatIds->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'Select at least one ticket.']);
        }

        // Give back tickets held by abandoned checkouts before checking what
        // is left, so nobody is told "sold out" by a hold that has expired.
        app(TicketStock::class)->reconcile($event);

        return DB::transaction(function () use ($event, $wanted, $seatIds, $userId) {
            $subtotal = 0.0;
            $currency = config('services.chip.currency', 'MYR');
            $lines = [];
            $heldSeatIds = [];

            foreach ($wanted as $row) {
                /** @var TicketType|null $tt */
                $tt = TicketType::where('event_id', $event->id)
                    ->whereKey($row['ticket_type_id'])
                    ->lockForUpdate()
                    ->first();

                if (! $tt || ! $tt->isOnSale()) {
                    throw ValidationException::withMessages(['items' => 'A selected ticket is no longer on sale.']);
                }
                if ($row['quantity'] < $tt->min_per_order || $row['quantity'] > $tt->max_per_order) {
                    throw ValidationException::withMessages(['items' => "“{$tt->name}” allows {$tt->min_per_order}–{$tt->max_per_order} per order."]);
                }
                $remaining = $tt->remaining();
                if ($remaining !== null && $row['quantity'] > $remaining) {
                    throw ValidationException::withMessages(['items' => "Only {$remaining} left for “{$tt->name}”."]);
                }

                // Buying group_min or more at once earns the group price.
                $unit = $tt->unitPriceFor($row['quantity']);
                $lineTotal = $unit * $row['quantity'];
                $subtotal += $lineTotal;
                $currency = $tt->currency;

                // Reserve the stock now so concurrent buyers can't oversell.
                $tt->increment('sold', $row['quantity']);

                $lines[] = ['ticket_type_id' => $tt->id, 'name' => $tt->name, 'unit_price' => $unit, 'quantity' => $row['quantity'], 'line_total' => $lineTotal];
            }

            // Reserved seats — one order line per seat, priced by its section.
            if ($seatIds->isNotEmpty()) {
                $seats = Seat::whereIn('id', $seatIds->all())->where('event_id', $event->id)->lockForUpdate()->get();
                if ($seats->count() !== $seatIds->count()) {
                    throw ValidationException::withMessages(['seats' => 'Some of those seats no longer exist.']);
                }
                foreach ($seats->groupBy('seat_section_id') as $sectionId => $sectionSeats) {
                    /** @var SeatSection|null $section */
                    $section = SeatSection::whereKey($sectionId)->first();
                    $tt = $section?->ticket_type_id ? TicketType::whereKey($section->ticket_type_id)->lockForUpdate()->first() : null;
                    if (! $section || ! $tt || ! $tt->isOnSale()) {
                        throw ValidationException::withMessages(['seats' => 'A selected section is no longer on sale.']);
                    }
                    $count = $sectionSeats->count();
                    $remaining = $tt->remaining();
                    if ($remaining !== null && $count > $remaining) {
                        throw ValidationException::withMessages(['seats' => "Only {$remaining} left in “{$section->name}”."]);
                    }

                    $unit = $tt->kind === 'free' ? 0.0 : (float) $tt->price;
                    $currency = $tt->currency;
                    $tt->increment('sold', $count);

                    foreach ($sectionSeats as $seat) {
                        if ($seat->status !== 'available') {
                            throw ValidationException::withMessages(['seats' => "Seat {$seat->label} was just taken — please pick another."]);
                        }
                        $subtotal += $unit;
                        $lines[] = [
                            'ticket_type_id' => $tt->id, 'seat_section_id' => $section->id, 'seat_id' => $seat->id,
                            'seat_label' => $section->name.' · '.$seat->label,
                            'name' => "{$section->name} — {$seat->label}", 'unit_price' => $unit, 'quantity' => 1, 'line_total' => $unit,
                        ];
                        $heldSeatIds[] = $seat->id;
                    }
                }
            }

            // The platform commission, recorded on the order but NOT added to what
            // the buyer pays: a buyer pays the ticket price plus any tax and
            // nothing else. `fees` is the platform's cut of the organizer's
            // takings, and PayoutService settles `total - fees` so it is simply
            // never paid out to them.
            //
            // The rate is the organizer's own when an admin has put them on one,
            // else the global rate. A discount applied later re-prices via
            // reprice(); the fee is frozen on the order from here, so a later
            // rate change never moves an order that already exists.
            // Fee, tax, currency and gateway follow the event's country
            // (Settings → Country rates); Malaysia is the platform default.
            $rates = CountryRates::forEvent($event);
            $fees = $this->commission($event, $subtotal, $rates['country']);
            $tax = round($subtotal * $rates['tax_percent'] / 100, 2);

            $order = Order::create([
                'reference' => $this->uniqueReference(),
                'user_id' => $userId,
                'event_id' => $event->id,
                'status' => 'pending',
                'subtotal' => $subtotal,
                'fees' => $fees,
                'tax' => $tax,
                // Buyer-facing total: tickets + tax. The commission is deliberately
                // absent — it is deducted from the organizer, not added here.
                'total' => round($subtotal + $tax, 2),
                // The country's currency — what the event page showed and what
                // its gateway charges (CHIP: ringgit; Airwallex: local).
                'currency' => $rates['currency'] ?: $currency,
                'gateway' => $rates['gateway'],
            ]);
            $order->items()->createMany($lines);

            // Hold the specific seats for this order so nobody else can take them.
            if ($heldSeatIds) {
                Seat::whereIn('id', $heldSeatIds)->update(['status' => 'held', 'order_id' => $order->id]);
            }

            return $order;
        });
    }

    /**
     * Apply a discount code to a pending order, recomputing tax + total. Throws a
     * ValidationException (field: code) if the code is unknown or not redeemable.
     */
    public function applyDiscount(Order $order, string $code): void
    {
        abort_unless($order->status === 'pending', 410);

        $discount = DiscountCode::where('event_id', $order->event_id)
            ->whereRaw('LOWER(code) = ?', [mb_strtolower(trim($code))])
            ->first();

        $subtotal = (float) $order->subtotal;

        if (! $discount || ($reason = $discount->rejectionReason($subtotal)) !== null) {
            throw ValidationException::withMessages(['code' => $discount ? $reason : 'That code isn’t valid for this event.']);
        }

        $this->reprice($order, $discount->discountFor($subtotal), $discount->id);
    }

    /** Remove any applied discount from a pending order and restore full pricing. */
    public function clearDiscount(Order $order): void
    {
        abort_unless($order->status === 'pending', 410);
        $this->reprice($order, 0.0, null);
    }

    /** Recompute an order's tax + total from its subtotal minus a discount. */
    private function reprice(Order $order, float $discount, ?int $discountCodeId): void
    {
        $subtotal = (float) $order->subtotal;
        $discount = round(min($discount, $subtotal), 2);
        $taxable = max(0.0, $subtotal - $discount);

        // Commission + tax follow the discounted ticket spend, at the same rate
        // the order opened on (the event owner's, custom or global). The
        // commission still does not reach the buyer's total — see start().
        $rates = CountryRates::forEvent($order->event);
        $fees = $this->commission($order->event, $taxable, $rates['country']);
        $tax = round($taxable * $rates['tax_percent'] / 100, 2);

        $order->update([
            'discount' => $discount,
            'discount_code_id' => $discountCodeId,
            'fees' => $fees,
            'tax' => $tax,
            'total' => round($taxable + $tax, 2),
        ]);
    }

    /** The platform's cut of a sale. A payment test is nobody's takings, so it has none. */
    private function commission(?Event $event, float $base, string $country): float
    {
        return $event?->isTest() ? 0.0 : PlatformFee::on($base, $event?->user, $country);
    }

    /** Ask the order's gateway whether it is paid, and settle it if so. */
    public function reconcile(Order $order): bool
    {
        $gateway = app(Gateways::class)->forOrder($order);

        if (! $gateway instanceof ConfirmsPayments || ! $order->payment_ref || ! $gateway->isPaid($order)) {
            return false;
        }

        $settled = $gateway->settlement($order);
        $this->markPaid($order, $settled['payment_ref'] ?? $order->payment_ref, $settled['payment'] ?? []);

        return true;
    }

    /** Mark an order paid, issue its tickets, and email the buyer. Idempotent + race-safe. */
    public function markPaid(Order $order, ?string $paymentRef = null, array $payment = []): void
    {
        $newlyPaid = DB::transaction(function () use ($order, $paymentRef, $payment): bool {
            /** @var Order $locked */
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if (in_array($locked->status, ['paid', 'refunded'], true)) {
                // Already settled — don't double-issue. Refunded counts too: a
                // gateway repeats its webhooks, and a late one used to turn a
                // refunded order back into a paid one with fresh tickets.
                return false;
            }

            $locked->update([
                'status' => 'paid',
                'paid_at' => now(),
                'payment_ref' => $paymentRef ?: $locked->payment_ref,
                // How it was paid (bank, card scheme, wallet), for the finance
                // ledger. Only ever overwrite with something: a gateway that did
                // not tell us must not erase what we already recorded.
                'payment_method' => $payment['method'] ?? $locked->payment_method,
                'payment_brand' => $payment['brand'] ?? $locked->payment_brand,
            ]);

            // Count the redemption once the order actually settles.
            if ($locked->discount_code_id) {
                DiscountCode::whereKey($locked->discount_code_id)->lockForUpdate()->increment('redemptions');
            }

            // The buyer answered the organizer's questions once per ticket, and
            // stored them as a flat list in this exact iteration order — items in
            // order, then one entry per unit of quantity. `$slot` walks that list
            // in step so each answer set lands on the ticket it was filled in for.
            // Changing the order of this loop would silently shuffle the answers.
            $answers = $locked->custom_answers ?? [];
            $slot = 0;

            foreach ($locked->items as $item) {
                for ($i = 0; $i < $item->quantity; $i++) {
                    $locked->tickets()->create([
                        'ticket_type_id' => $item->ticket_type_id,
                        'seat_section_id' => $item->seat_section_id,
                        'event_id' => $locked->event_id,
                        'attendee_name' => $locked->buyer_name,
                        'attendee_email' => $locked->buyer_email,
                        'status' => 'valid',
                        'seat_label' => $item->seat_label,
                        // The table the buyer picked for this line, if they did.
                        'seating_table_id' => $item->seating_table_id,
                        'custom_answers' => $answers[$slot++] ?? null,
                    ]);
                }
            }

            // Confirm any held seats as sold.
            Seat::where('order_id', $locked->id)->where('status', 'held')->update(['status' => 'sold']);

            // Banquet events can auto-seat each new admission at a table with space.
            if ($locked->event?->auto_assign_tables) {
                app(TableAssignmentService::class)->assign($locked->event, $locked->tickets()->whereNull('seating_table_id')->get());
            }

            return true;
        });

        // The sale is NOT reported to GA from here. The confirmation page gets
        // first go (it is the buyer's own session); `analytics:sync-purchases`
        // reports whatever it did not. See GoogleAnalytics.

        // Email the tickets exactly once, after settlement (outside the transaction).
        if ($newlyPaid && $order->fresh()->buyer_email) {
            $this->provisionBuyerAccount($order->fresh());

            // Checkout asks the same demographics as the "about you" profile, so
            // carry them onto the account — whether it already existed (a signed-in
            // purchase) or was just provisioned above for a guest. Blanks only; a
            // profile the user maintained themselves is never overwritten.
            Profile::syncFromOrder($order->fresh()->load('user'));

            $order->load(['event', 'tickets', 'items', 'event.user']);
            // Sent after the HTTP response so slow SMTP never delays checkout.
            defer(function () use ($order) {
                try {
                    Mail::to($order->buyer_email)->send(new TicketsIssued($order));
                } catch (\Throwable $e) {
                    report($e);
                }

                // The internal copy. Previously nobody on the platform side was
                // told a sale had happened, so it was invisible until someone
                // opened the admin panel. Same inbox the contact form uses.
                $inbox = Setting::get('support_email') ?: config('mail.from.address');

                if ($inbox) {
                    try {
                        Mail::to($inbox)->send(new OrderPlacedAdminMail($order));
                    } catch (\Throwable $e) {
                        report($e); // a failed notification must never affect the buyer
                    }
                }

                // The organizer's own copy. The platform inbox knew about every
                // sale while the person running the event did not, and only
                // found out by opening their dashboard. Theirs is a notification
                // rather than a receipt, so the organizer_sales switch on
                // Settings → Notifications turns it off.
                $organizer = $order->event?->user;

                if ($organizer?->email
                    && ! $organizer->isDisabled()
                    && $organizer->wantsNotification('organizer_sales')
                    // No point telling someone they bought their own ticket.
                    && strcasecmp($organizer->email, (string) $order->buyer_email) !== 0) {
                    try {
                        Mail::to($organizer->email)->send(new OrderPlacedOrganizerMail($order));
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            });
        }
    }

    /**
     * Give a guest buyer a home for their tickets: link the order to an existing
     * account with the same email, or auto-create one with a temporary password
     * (emailed to them) so they can log in to re-download tickets and follow the
     * organizer. New accounts must set their own password on first login.
     */
    private function provisionBuyerAccount(Order $order): void
    {
        if ($order->user_id || ! $order->buyer_email) {
            return; // already tied to an account (logged-in purchase)
        }

        $existing = User::where('email', $order->buyer_email)->first();
        if ($existing) {
            // Matched an account that already belonged to someone. The order is
            // linked so their tickets appear in it, but `account_created` stays
            // false — knowing an email address must never sign you in as its
            // owner, and that flag is what gates the auto-login after checkout.
            $order->update(['user_id' => $existing->id]);

            return;
        }

        try {
            $temp = Str::password(10);
            $user = new User([
                'name' => $order->buyer_name ?: 'Guest',
                'email' => $order->buyer_email,
                'phone' => $order->buyer_phone,
            ]);
            $user->password = Hash::make($temp);
            $user->email_verified_at = now(); // they received mail at this address
            $user->must_set_password = true;
            $user->save();
            $user->assignRole(Role::firstOrCreate(['name' => 'buyer', 'guard_name' => 'web']));

            // Freshly minted for this checkout and nobody else's — the one case
            // where signing the buyer in afterwards is safe.
            $order->update([
                'user_id' => $user->id,
                'meta' => [...($order->meta ?? []), 'account_created' => true],
            ]);

            defer(fn () => Mail::to($user->email)->send(new GuestAccountMail($user, $temp)));
        } catch (\Throwable $e) {
            report($e); // never block a paid order over account creation
        }
    }

    /**
     * Refund a paid order: void its tickets and release the seats back to stock.
     * Idempotent; call the gateway refund BEFORE this. Returns true if it flipped.
     */
    /**
     * Record a refund on a paid order. $amount refunds a partial sum (order stays
     * paid, tickets remain valid); null — or an amount covering the remaining
     * balance — is a FULL refund (status → refunded, tickets released).
     *
     * When a $gateway is passed, its refund is triggered INSIDE the row lock so
     * concurrent refunds (double-click / two approvers) serialize and can never
     * double-charge — the second waiter sees the reduced remaining. The amount is
     * always capped at what's still refundable, so it can't over-refund a partial.
     * Passing no gateway settles the local records only (used by tests / free flows).
     *
     * @return array{ok: bool, full: bool, amount: float, reason: string}
     */
    public function refund(Order $order, ?float $amount = null, ?PaymentGateway $gateway = null): array
    {
        $result = DB::transaction(function () use ($order, $amount, $gateway): array {
            /** @var Order $locked */
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if ($locked->status !== 'paid') {
                return ['ok' => false, 'full' => false, 'amount' => 0.0, 'reason' => 'not_paid'];
            }

            // Everything the buyer paid is refundable: the total IS the ticket +
            // tax, because the platform commission never touched their card.
            $refundable = round((float) $locked->total, 2);
            $remaining = max(0.0, round($refundable - (float) $locked->refunded_amount, 2));
            $amt = $amount === null ? $remaining : round(min((float) $amount, $remaining), 2);
            if ($amt <= 0) {
                return ['ok' => false, 'full' => false, 'amount' => 0.0, 'reason' => 'nothing'];
            }

            // Move the money at the gateway before touching local records; a failure
            // rolls the whole transaction back (nothing recorded, nothing released).
            // An Airwallex order is refunded at Airwallex, whichever gateway
            // the caller was handed (the app default is CHIP).
            if ($gateway && $locked->gateway === 'airwallex' && ! $gateway instanceof AirwallexGateway) {
                $gateway = app(AirwallexGateway::class);
            }

            if ($gateway && ! $gateway->refund($locked, $amt)) {
                return ['ok' => false, 'full' => false, 'amount' => 0.0, 'reason' => 'gateway'];
            }

            $newRefunded = round((float) $locked->refunded_amount + $amt, 2);
            $full = $newRefunded >= $refundable - 0.001;

            // The commission is charged on a completed sale, so it follows the
            // refund down in proportion — and is gone entirely on a full one.
            // Without this the organizer would end up NEGATIVE on a refund:
            // PayoutService settles `total - fees - refunded_amount`, so leaving
            // the fee behind on a fully refunded order would bill them for a sale
            // that no longer exists.
            $keptShare = $refundable > 0 ? max(0.0, ($refundable - $newRefunded) / $refundable) : 0.0;
            $fees = $full ? 0.0 : round((float) $locked->fees * $keptShare, 2);

            if ($full) {
                $locked->update([
                    'status' => 'refunded',
                    'refunded_at' => now(),
                    'refunded_amount' => $refundable,
                    'fees' => 0,
                ]);
                $locked->tickets()->whereIn('status', ['valid', 'checked_in'])->update(['status' => 'refunded']);
                $this->releaseStock($locked);
            } else {
                $locked->update(['refunded_amount' => $newRefunded, 'fees' => $fees]);
            }

            return ['ok' => true, 'full' => $full, 'amount' => $amt, 'reason' => 'ok'];
        });

        // Revenue in GA should fall when money goes back, partial refunds
        // included — once GA has the sale (otherwise the sync sends both, in order).
        if ($result['ok'] && Tracking::serverSide()) {
            $refunded = $order->fresh();
            defer(fn () => app(GoogleAnalytics::class)->refundChanged($refunded));
        }

        // Only a full refund flips the order + emails the "order refunded" notice
        // (partial refunds are communicated by the refund-request approval flow).
        if ($result['ok'] && $result['full'] && $order->fresh()->buyer_email) {
            try {
                $fresh = $order->fresh()->load('event');
                defer(fn () => Mail::to($fresh->buyer_email)->send(new OrderRefundedMail($fresh)));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $result;
    }

    /**
     * Buyer self-cancels a free registration before the event: void its tickets and
     * hand the seats back. Only valid for a settled free order (total 0); paid orders
     * must go through the refund flow. Idempotent. Returns true if it cancelled.
     */
    public function cancelFree(Order $order): bool
    {
        return DB::transaction(function () use ($order): bool {
            /** @var Order $locked */
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if ($locked->status !== 'paid' || (float) $locked->total > 0) {
                return false;
            }

            $locked->update(['status' => 'cancelled']);
            $locked->tickets()->whereIn('status', ['valid', 'checked_in'])->update(['status' => 'cancelled']);
            $this->releaseStock($locked);

            return true;
        });
    }

    /** Release a still-pending order's reserved stock (abandoned / failed / cancelled). */
    public function release(Order $order): void
    {
        DB::transaction(function () use ($order) {
            /** @var Order $locked */
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if ($locked->status !== 'pending') {
                return;
            }
            $this->releaseStock($locked);
            $locked->update(['status' => 'cancelled']);
        });
    }

    /** Give each line's reserved seats back to its ticket type (DB-portable, locked). */
    private function releaseStock(Order $order): void
    {
        foreach ($order->items as $item) {
            if ($item->ticket_type_id && $tt = TicketType::whereKey($item->ticket_type_id)->lockForUpdate()->first()) {
                $tt->update(['sold' => max(0, $tt->sold - (int) $item->quantity)]);
            }
        }
        // Free any seats this order held or owned (abandoned hold or refund).
        Seat::where('order_id', $order->id)->update(['status' => 'available', 'order_id' => null]);
    }

    private function uniqueReference(): string
    {
        // 10 uppercase alphanumerics (~50 bits) — the reference is a capability
        // token for guest checkout and is exposed to organizers, so it must not
        // be feasibly guessable/enumerable.
        do {
            $ref = 'DRSVP-'.strtoupper(Str::random(10));
        } while (Order::where('reference', $ref)->exists());

        return $ref;
    }
}
