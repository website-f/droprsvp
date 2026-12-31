<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Order;
use App\Services\CheckoutService;
use App\Services\Payments\Airwallex;
use App\Services\Payments\Gateways;
use App\Services\Payments\PaymentTests;
use App\Support\CountryRates;
use App\Support\Regions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin → Payment tests: make a hidden event that charges a small real
 * amount, pay it, watch it settle, refund it, remove it. See PaymentTests.
 */
class PaymentTestController extends Controller
{
    public function __construct(private readonly PaymentTests $tests) {}

    public function index()
    {
        return inertia('admin/payment-tests', [
            // The page polls `tests` while a payment is under way; the rest is
            // closures so a poll does not work it out again.
            'tests' => fn () => $this->tests->all(),
            'places' => fn () => PaymentTests::places(),
            'history' => fn () => PaymentTests::history(),
            // Why countries outside Malaysia can't be paid yet (null when they can).
            'airwallexProblem' => fn () => Airwallex::problem(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['region' => ['required', Rule::in(Regions::codes())]]);
        $currency = CountryRates::for(CountryRates::countryOf($data['region']))['currency'];
        $max = PaymentTests::maxAmount($currency);

        $data += $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:'.$max],
        ], [
            'amount.max' => 'Keep a test small: '.CountryRates::money($max, $currency).' at most.',
            'amount.min' => 'Enter an amount above zero.',
        ]);

        $this->tests->create($request->user(), $data['region'], round((float) $data['amount'], 2));

        return back()->with('flash_success', 'Test event created. Only superadmins can see it.');
    }

    /** Ask the gateway about a payment that has not settled here yet. */
    public function check(Order $order, CheckoutService $checkout)
    {
        $this->mustBeTest($order);

        if (in_array($order->status, ['pending', 'cancelled'], true) && $checkout->reconcile($order)) {
            return back()->with('flash_success', 'Paid — the gateway confirmed it.');
        }

        return back()->with('flash_warning', 'The gateway says this one isn’t paid yet.');
    }

    public function refund(Order $order, CheckoutService $checkout, Gateways $gateways)
    {
        $this->mustBeTest($order);

        $result = $checkout->refund($order, null, $gateways->forOrder($order));

        if (! $result['ok']) {
            return back()->with('flash_error', $result['reason'] === 'gateway'
                ? 'The payment gateway rejected the refund.'
                : 'This payment can no longer be refunded.');
        }

        return back()->with('flash_success', CountryRates::money($result['amount'], $order->currency).' refunded.');
    }

    public function destroy(Request $request, Event $event)
    {
        abort_unless($event->isTest(), 404);

        $result = $this->tests->remove($event, $request->boolean('refund'));

        return back()->with($result['ok'] ? 'flash_success' : 'flash_error', $result['message']);
    }

    private function mustBeTest(Order $order): void
    {
        abort_unless((bool) $order->event?->isTest(), 404);
    }
}
