<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventDailyStat;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\GoogleAnalytics;
use App\Services\Payments\Airwallex;
use App\Services\Payments\PaymentTests;
use App\Services\PayoutService;
use App\Support\CountryRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Admin → Payment tests: a hidden event that charges a small real amount. */
class PaymentTestsTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.airwallex.com';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->admin = $this->withRole('superadmin');
        // Production keys in use, and tax on: a test must still charge exactly its amount.
        Airwallex::save(['enabled' => true, 'env' => 'production', 'production' => ['client_id' => 'cid', 'account_id' => 'acct_1', 'api_key' => 'live-key', 'webhook_secret' => 'whsec']]);
        CountryRates::save(['countries' => ['SG' => ['tax_percent' => 9]]]);
    }

    private function withRole(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create(['phone' => '+60123456789']);
        $user->assignRole($role);

        return $user;
    }

    private function fakeAirwallex(string $refund = 'RECEIVED', string $intent = 'SUCCEEDED'): void
    {
        Http::fake([
            self::API.'/api/v1/authentication/login' => Http::response(['token' => 'tok'], 201),
            self::API.'/api/v1/checkout/checkout_sessions/create' => Http::response(['id' => 'cs_1', 'url' => 'https://checkout.airwallex.com/pay/cs_1'], 201),
            self::API.'/api/v1/checkout/checkout_sessions/cs_1' => Http::response(['id' => 'cs_1', 'payment_intent_id' => 'int_1']),
            self::API.'/api/v1/pa/payment_intents/int_1' => Http::response(['id' => 'int_1', 'status' => $intent, 'latest_payment_attempt' => ['payment_method' => ['type' => 'card', 'card' => ['brand' => 'visa']]]]),
            self::API.'/api/v1/pa/refunds/create' => Http::response(['id' => 'rfd_1', 'status' => $refund], 201),
        ]);
    }

    private function makeTest(string $region = 'en-sg', float $amount = 1): Event
    {
        $this->actingAs($this->admin)->post('/admin/payment-tests', ['region' => $region, 'amount' => $amount])->assertSessionHasNoErrors();

        return Event::withTests()->where('visibility', Event::TEST)->latest('id')->firstOrFail();
    }

    /** Through checkout as the admin, up to the hand-off to the gateway. */
    private function payFor(Event $event): Order
    {
        $this->actingAs($this->admin)->post("/e/{$event->slug}/checkout", ['items' => [['ticket_type_id' => $event->ticketTypes()->first()->id, 'quantity' => 1]]]);
        $order = Order::latest('id')->firstOrFail();
        $this->post("/checkout/{$order->reference}/pay", ['buyer_name' => 'Admin', 'buyer_email' => $this->admin->email, 'buyer_phone' => '0123456789', 'consent' => true]);

        return $order->fresh();
    }

    private function webhook(Order $order)
    {
        $body = json_encode(['name' => 'payment_intent.succeeded', 'data' => ['object' => ['id' => 'int_1', 'status' => 'SUCCEEDED', 'merchant_order_id' => $order->reference]]]);
        $ts = (string) now()->getTimestampMs();

        return $this->call('POST', '/webhooks/airwallex', [], [], [], [
            'HTTP_X_TIMESTAMP' => $ts, 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $ts.$body, 'whsec'), 'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    public function test_only_a_superadmin_can_open_or_buy_a_test(): void
    {
        $event = $this->makeTest();
        $page = "/en-sg/e/{$event->slug}";
        $buy = ['items' => [['ticket_type_id' => $event->ticketTypes()->first()->id, 'quantity' => 1]]];

        $this->actingAs($this->admin)->get($page.'/')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('event.is_test', true));

        foreach ([null, $this->withRole('organizer'), $this->withRole('staff')] as $user) {
            $user ? $this->actingAs($user) : auth()->logout();
            $this->get($page.'/')->assertNotFound();
            $this->get($page.'/calendar.ics')->assertNotFound();
            $this->post("/e/{$event->slug}/checkout", $buy)->assertNotFound();
            $this->post("/e/{$event->slug}/waitlist", ['name' => 'A', 'email' => 'a@example.com'])->assertNotFound();
        }
        $this->assertSame(0, Order::count());
    }

    public function test_the_page_and_its_actions_are_for_superadmins(): void
    {
        $event = $this->makeTest();

        foreach (['staff', 'organizer'] as $role) {
            $this->actingAs($this->withRole($role));
            $this->get('/admin/payment-tests')->assertForbidden();
            $this->post('/admin/payment-tests', ['region' => 'en-sg', 'amount' => 1])->assertForbidden();
            $this->assertContains($this->delete("/admin/payment-tests/{$event->slug}")->status(), [403, 404]);
        }
        $this->assertSame(1, Event::withTests()->count());
    }

    public function test_a_test_is_in_no_listing_and_the_host_tools_cannot_open_it(): void
    {
        $event = $this->makeTest();
        $title = $event->title;

        $this->assertSame(0, Event::count());
        $this->actingAs($this->admin);
        foreach (['/en-sg/', '/en-sg/all/', '/host/events', '/admin/all-events', '/dashboard', '/admin/overview'] as $url) {
            $this->get($url)->assertDontSee($title);
        }
        $this->get("/host/events/{$event->slug}/edit")->assertForbidden();
        $this->put("/host/events/{$event->slug}", ['visibility' => 'public'])->assertForbidden();
        $this->assertSame(Event::TEST, $event->fresh()->visibility);
    }

    public function test_it_charges_exactly_the_amount_on_the_live_gateway_and_settles_like_a_sale(): void
    {
        $this->fakeAirwallex();
        $event = $this->makeTest();
        $order = $this->payFor($event);

        $this->assertSame(['airwallex', 'SGD', 1.0, 0.0, 0.0], [$order->gateway, $order->currency, (float) $order->total, (float) $order->tax, (float) $order->fees]);
        $this->assertSame('production', $order->meta['airwallex_env']);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/checkout_sessions/create')
            && $r['currency'] === 'SGD' && (float) $r['line_items'][0]['price']['unit_amount'] === 1.0);

        // Back from the gateway: paid, with a ticket — but no webhook yet.
        $this->get('/checkout/return?reference='.$order->reference)->assertRedirect("/orders/{$order->reference}");
        $this->get("/orders/{$order->reference}")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('order.is_test', true)->where('analytics', null));
        $this->get('/admin/payment-tests')->assertInertia(fn (Assert $p) => $p
            ->where('tests.0.orders.0.status', 'paid')->where('tests.0.orders.0.tickets', 1)
            ->where('tests.0.orders.0.gateway.mode', 'live')
            ->where('tests.0.orders.0.webhook_at', null)->where('tests.0.orders.0.webhook_late', false));

        $this->travel(3)->minutes();
        $this->get('/admin/payment-tests')->assertInertia(fn (Assert $p) => $p->where('tests.0.orders.0.webhook_late', true));

        $this->webhook($order)->assertOk();
        $this->get('/admin/payment-tests')->assertInertia(fn (Assert $p) => $p
            ->whereNot('tests.0.orders.0.webhook_at', null)->where('tests.0.orders.0.webhook_late', false));
        $this->assertSame(1, Ticket::count());
        $this->assertSame('production', $order->fresh()->meta['airwallex_env']); // the stamp kept the rest
    }

    public function test_a_paid_test_counts_nowhere(): void
    {
        $this->fakeAirwallex();
        $order = $this->payFor($this->makeTest());
        app(CheckoutService::class)->reconcile($order);
        $this->assertSame('paid', $order->fresh()->status);

        $this->get('/admin/overview')->assertInertia(fn (Assert $p) => $p
            ->where('stats.gross', 0)->where('stats.tickets_sold', 0)->where('stats.events', 0));
        $this->get('/admin/finance')->assertInertia(fn (Assert $p) => $p->where('kpis.ticket_sales', 0)->where('transactions.total', 0));
        $this->get('/admin/analytics')->assertInertia(fn (Assert $p) => $p->where('kpis.revenue', 0)->where('kpis.tickets', 0)->where('topEvents', []));
        $this->assertSame(0.0, app(PayoutService::class)->balanceFor($this->admin)['net']);
        $this->assertSame(0, GoogleAnalytics::unreported()->count());
        $this->assertSame(0, EventDailyStat::count());
    }

    public function test_a_refund_goes_to_the_gateway_and_a_repeated_webhook_does_not_undo_it(): void
    {
        $this->fakeAirwallex();
        $order = $this->payFor($this->makeTest());
        app(CheckoutService::class)->reconcile($order);

        $this->post("/admin/payment-tests/orders/{$order->reference}/refund")->assertSessionHas('flash_success');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/refunds/create') && (float) $r['amount'] === 1.0);
        $this->assertSame('refunded', $order->fresh()->status);

        $this->webhook($order)->assertOk();
        $this->post("/admin/payment-tests/orders/{$order->reference}/check");
        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertSame(1, Ticket::count());
    }

    public function test_removing_refunds_first_and_leaves_only_a_record(): void
    {
        $this->fakeAirwallex();
        $event = $this->makeTest();
        // Paid at the gateway, but we have not heard: removal must notice.
        $order = $this->payFor($event);
        $this->assertSame('pending', $order->status);

        $this->delete("/admin/payment-tests/{$event->slug}", ['refund' => true])->assertSessionHas('flash_success');

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/refunds/create'));
        $this->assertSame([0, 0, 0], [Event::withTests()->withTrashed()->count(), Order::count(), Ticket::count()]);
        $log = PaymentTests::history();
        $this->assertSame([$order->reference, 1.0, 1.0, 'int_1'], [$log[0]['reference'], (float) $log[0]['total'], (float) $log[0]['refunded'], $log[0]['payment_ref']]);
    }

    public function test_a_refused_refund_keeps_the_test(): void
    {
        $this->fakeAirwallex(refund: 'FAILED');
        $event = $this->makeTest();
        app(CheckoutService::class)->reconcile($this->payFor($event));

        $this->delete("/admin/payment-tests/{$event->slug}", ['refund' => true])->assertSessionHas('flash_error');
        $this->assertSame(1, Order::where('status', 'paid')->count());

        // Without a refund it goes, and says the money stayed.
        $this->delete("/admin/payment-tests/{$event->slug}", ['refund' => false])
            ->assertSessionHas('flash_success', fn ($m) => str_contains($m, 'S$ 1.00 was not refunded'));
        $this->assertSame(0, Event::withTests()->count());
    }

    public function test_the_amount_is_kept_small_and_real_events_are_out_of_reach(): void
    {
        $this->actingAs($this->admin)->post('/admin/payment-tests', ['region' => 'en-sg', 'amount' => 5000])->assertSessionHasErrors('amount');
        $this->post('/admin/payment-tests', ['region' => 'en-sg', 'amount' => 0])->assertSessionHasErrors('amount');
        $this->post('/admin/payment-tests', ['region' => 'en-xx', 'amount' => 1])->assertSessionHasErrors('region');

        $real = Event::create(['user_id' => $this->admin->id, 'title' => 'Real', 'slug' => 'real', 'status' => 'published', 'visibility' => 'public', 'region' => 'en-sg', 'timezone' => 'Asia/Singapore', 'starts_at' => now()->addWeek()]);
        $order = Order::create(['reference' => 'DRSVP-REAL', 'event_id' => $real->id, 'status' => 'paid', 'total' => 50, 'currency' => 'SGD', 'paid_at' => now()]);
        $this->delete('/admin/payment-tests/real')->assertNotFound();
        $this->post("/admin/payment-tests/orders/{$order->reference}/refund")->assertNotFound();
        $this->assertSame('paid', $order->fresh()->status);
    }

    public function test_malaysia_tests_chip(): void
    {
        $this->makeTest('en-my', 1);
        $this->get('/admin/payment-tests')->assertInertia(fn (Assert $p) => $p->where('tests.0.gateway.key', 'chip')->where('tests.0.currency', 'MYR'));
        $this->assertNull(Setting::get(PaymentTests::LOG));
    }
}
