<?php

namespace App\Services\Payments;

use App\Models\Event;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Services\CheckoutService;
use App\Support\CountryRates;
use App\Support\Dates;
use App\Support\PaymentMethod;
use App\Support\Regions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Payment tests: checking a live gateway with a real, small charge.
 *
 * A test is an ordinary published event with visibility "test"
 * (Event::TEST), so the payment goes through exactly the checkout, gateway,
 * webhook and ticket code a customer's does — in that country, its currency
 * and its gateway. What differs is only who sees it (superadmins) and that it
 * is left out of every listing, report and payout. It charges the amount
 * typed and nothing else: no tax, no commission.
 *
 * Removing one deletes the event and its orders for good. The money was
 * real, so a short record of each payment is kept (LOG).
 */
final class PaymentTests
{
    /** Setting key: payments of tests since removed, newest first. */
    public const LOG = 'payment_tests_log';

    private const LOG_KEEP = 20;

    /** About one dollar, for currencies where "1" is too little for a gateway to accept. */
    private const SMALL = [
        'IDR' => 20000, 'VND' => 30000, 'KHR' => 5000, 'LAK' => 25000, 'MMK' => 5000, 'KRW' => 1500, 'JPY' => 150,
        'THB' => 35, 'PHP' => 60, 'INR' => 90, 'TWD' => 35, 'HKD' => 10,
    ];

    public function __construct(private readonly CheckoutService $checkout) {}

    public static function suggestedAmount(string $currency): float
    {
        return (float) (self::SMALL[strtoupper($currency)] ?? 1);
    }

    /** The most a test may charge: enough for any real check, too little for an expensive typo. */
    public static function maxAmount(string $currency): float
    {
        return self::suggestedAmount($currency) * 100;
    }

    // ---- where a test can run --------------------------------------------------

    /**
     * Every region that is on, with what paying there means today.
     *
     * @return list<array<string, mixed>>
     */
    public static function places(): array
    {
        return array_map(function (array $r) {
            $rates = CountryRates::for($r['country']);

            return [
                'region' => $r['code'],
                'name' => $r['name'],
                'flag' => $r['flag'],
                'currency' => $rates['currency'],
                'suggested' => self::suggestedAmount($rates['currency']),
                'max' => self::maxAmount($rates['currency']),
                'gateway' => self::gatewayLabel($rates['gateway'], Airwallex::activeEnv()),
            ];
        }, Regions::enabled());
    }

    /** @return array{key: string, label: string, mode: string} mode: live | sandbox | fake | off (not set up: nobody can pay) */
    private static function gatewayLabel(string $gateway, ?string $env, bool $paid = false): array
    {
        if ($gateway === 'airwallex') {
            return ['key' => 'airwallex', 'label' => 'Airwallex', 'mode' => match (true) {
                ! Airwallex::configured() && ! $paid => 'off',
                $env === 'production' => 'live',
                default => 'sandbox',
            }];
        }

        // Whether CHIP itself is in test mode depends on its keys, which it
        // does not tell us — so "live" here means "the real CHIP".
        return config('services.chip.driver') === 'chip'
            ? ['key' => 'chip', 'label' => 'CHIP', 'mode' => 'live']
            : ['key' => 'chip', 'label' => 'Development gateway', 'mode' => 'fake'];
    }

    // ---- the tests themselves ----------------------------------------------------

    public function create(User $admin, string $region, float $amount): Event
    {
        $place = Regions::find($region) ?? Regions::default();
        $currency = CountryRates::for($place['country'])['currency'];
        $starts = now()->addDays(30)->setTimezone($place['timezone'])->setTime(20, 0)->utc();

        return DB::transaction(function () use ($admin, $place, $amount, $currency, $starts) {
            $event = Event::create([
                'user_id' => $admin->id,
                'title' => 'Payment test · '.$place['name'],
                'slug' => 'payment-test-'.Str::lower(Str::random(10)),
                'subtitle' => 'Checks that payments work. Only admins can see this event.',
                'description' => '<p>This event exists to test paying, with a real charge. Remove it from Admin → Payment tests when you are done.</p>',
                'status' => 'published',
                'visibility' => Event::TEST,
                'published_at' => now(),
                'region' => $place['code'],
                'timezone' => $place['timezone'],
                'is_online' => true,
                'starts_at' => $starts,
                'ends_at' => $starts->addHours(2),
                'show_participants' => false,
                'show_reviews' => false,
                'refund_policy' => 'anytime',
            ]);

            $event->ticketTypes()->create([
                'name' => 'Test ticket', 'kind' => 'paid', 'price' => $amount, 'currency' => $currency,
                'quantity' => null, 'min_per_order' => 1, 'max_per_order' => 1, 'is_active' => true,
            ]);

            return $event;
        });
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return Event::withTests()->where('visibility', Event::TEST)
            ->with(['ticketTypes', 'orders' => fn ($q) => $q->withCount('tickets')->latest('id')])
            ->latest('id')->get()
            ->map(fn (Event $e) => $this->row($e))->all();
    }

    /** @return array<string, mixed> */
    private function row(Event $event): array
    {
        $rates = CountryRates::forEvent($event);
        $ticket = $event->ticketTypes->first();
        $place = Regions::describe($rates['country']);

        return [
            'slug' => $event->slug,
            'title' => $event->title,
            'region' => $event->region,
            'flag' => $place['flag'],
            'country' => $place['name'],
            'ticket_type_id' => $ticket?->id,
            'amount' => (float) $ticket?->price,
            'currency' => $rates['currency'],
            'gateway' => self::gatewayLabel($rates['gateway'], Airwallex::activeEnv()),
            'created' => Dates::display($event->created_at, 'j M Y, g:i A'),
            'ended' => $event->hasEnded(),
            'orders' => $event->orders->map(fn (Order $o) => $this->order($o))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function order(Order $order): array
    {
        $gateway = self::gatewayLabel((string) ($order->gateway ?: 'chip'), $order->meta['airwallex_env'] ?? Airwallex::activeEnv(), $order->payment_ref !== null);
        $webhookAt = $order->meta['webhook_at'] ?? null;

        return [
            'reference' => $order->reference,
            'status' => $order->status,
            'total' => (float) $order->total,
            'currency' => $order->currency,
            'gateway' => $gateway,
            'method' => PaymentMethod::describe($order->payment_method, $order->payment_brand),
            'started' => Dates::display($order->created_at, 'j M, g:i A'),
            'sent_to_gateway' => $order->payment_ref !== null,
            'paid_at' => Dates::display($order->paid_at, 'j M, g:i:s A'),
            // The development gateway has no webhook, so there is none to wait for.
            'expects_webhook' => $gateway['mode'] !== 'fake',
            'webhook_at' => $webhookAt ? Dates::display(Carbon::parse($webhookAt), 'j M, g:i:s A') : null,
            // Webhooks normally land within seconds; after two minutes one is late.
            'webhook_late' => ! $webhookAt && $order->paid_at !== null && $order->paid_at->lt(now()->subMinutes(2)),
            'tickets' => (int) $order->tickets_count,
            'email' => $order->buyer_email,
            'refunded' => (float) $order->refunded_amount,
            'refunded_at' => Dates::display($order->refunded_at, 'j M, g:i A'),
        ];
    }

    /**
     * The gateway called our webhook about this order. The return page settles
     * most payments first, so a webhook that never arrives (a wrong address or
     * secret) goes unnoticed until a buyer closes the tab — this is how a test
     * shows it. Written straight into the JSON, so it cannot overwrite
     * anything else a request in flight is saving there.
     */
    public static function webhookArrived(Order $order): void
    {
        if ($order->event?->isTest() && empty($order->fresh()?->meta['webhook_at'])) {
            Order::whereKey($order->id)->update(['meta->webhook_at' => now()->toIso8601String()]);
        }
    }

    // ---- removing ------------------------------------------------------------------

    /**
     * Delete a test for good: the event, its orders and tickets.
     *
     * Anything the gateway has taken but we have not heard about is settled
     * first, so no charge disappears unrecorded. With $refund, what is still
     * unrefunded goes back to the card — and if the gateway refuses, nothing
     * is deleted.
     *
     * @return array{ok: bool, message: string}
     */
    public function remove(Event $event, bool $refund): array
    {
        $event->orders()->whereIn('status', ['pending', 'cancelled'])->whereNotNull('payment_ref')->get()
            ->each(fn (Order $o) => $this->checkout->reconcile($o));

        $refunded = [];
        $kept = [];
        foreach ($event->orders()->where('status', 'paid')->get() as $order) {
            $left = $order->remainingRefundable();
            if ($left <= 0) {
                continue;
            }

            if (! $refund) {
                $kept[] = CountryRates::money($left, $order->currency);

                continue;
            }

            if (! $this->checkout->refund($order, null, app(Gateways::class)->forOrder($order))['ok']) {
                return ['ok' => false, 'message' => "The gateway refused the refund for {$order->reference}, so the test was not removed. Try again, or refund it in the gateway’s own dashboard and remove the test without a refund."];
            }
            $refunded[] = CountryRates::money($left, $order->currency);
        }

        $this->log($event);

        DB::transaction(function () use ($event) {
            $event->orders()->delete(); // items and tickets go with them
            $event->forceDelete();
        });

        return ['ok' => true, 'message' => 'Test removed.'
            .($refunded ? ' '.implode(' + ', $refunded).' is on its way back to the card.' : '')
            .($kept ? ' '.implode(' + ', $kept).' was not refunded, so it stays in your gateway balance.' : '')];
    }

    /** @return list<array<string, mixed>> */
    public static function history(): array
    {
        return array_values(Setting::getArray(self::LOG));
    }

    private function log(Event $event): void
    {
        $rows = $event->orders()->whereNotNull('paid_at')->latest('id')->get()->map(function (Order $o) use ($event) {
            $row = $this->order($o->loadCount('tickets'));

            return [
                'reference' => $o->reference,
                'title' => $event->title,
                'total' => $row['total'],
                'refunded' => $row['refunded'],
                'currency' => $o->currency,
                'gateway' => $row['gateway'],
                'payment_ref' => $o->payment_ref,
                'paid_at' => Dates::display($o->paid_at, 'j M Y, g:i A'),
                'webhook' => $row['webhook_at'] !== null,
            ];
        })->all();

        if ($rows) {
            Setting::putArray(self::LOG, array_slice([...$rows, ...self::history()], 0, self::LOG_KEEP));
        }
    }
}
