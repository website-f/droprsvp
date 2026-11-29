<?php

namespace Tests\Feature;

use App\Models\EmailConsent;
use App\Models\Event;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The organizer's customer detail view (everything a buyer filled in at
 * checkout, across the organizer's events) and the CSV exports of their
 * invoices for finance tracking.
 */
class HostCustomerDetailsAndInvoiceExportTest extends TestCase
{
    use RefreshDatabase;

    private function event(User $host, array $attrs = []): Event
    {
        return Event::create(array_merge([
            'user_id' => $host->id, 'title' => 'Board Game Night', 'slug' => 'board-game-night-'.Str::lower(Str::random(5)),
            'status' => 'published', 'visibility' => 'public', 'timezone' => 'Asia/Kuala_Lumpur',
            'starts_at' => now()->subDays(3),
        ], $attrs));
    }

    private function order(Event $event, array $attrs = [], int $tickets = 1, array $answers = []): Order
    {
        $total = $attrs['total'] ?? 50;
        $order = Order::create(array_merge([
            'reference' => 'DRSVP-'.Str::upper(Str::random(8)), 'event_id' => $event->id, 'status' => 'paid',
            'subtotal' => $total, 'total' => $total, 'fees' => 0, 'paid_at' => now(), 'currency' => 'MYR',
            'buyer_name' => 'Aina Rahman', 'buyer_email' => 'aina@example.test', 'buyer_phone' => '0123456789',
        ], $attrs));
        $order->items()->create(['name' => 'Entry', 'unit_price' => $total / $tickets, 'quantity' => $tickets, 'line_total' => $total]);

        for ($i = 0; $i < $tickets; $i++) {
            $order->tickets()->create([
                'event_id' => $event->id, 'attendee_name' => 'Guest '.($i + 1),
                'status' => $order->status === 'refunded' ? 'refunded' : 'valid',
                'custom_answers' => $answers[$i] ?? null,
            ]);
        }

        return $order;
    }

    // ---- customer detail ---------------------------------------------------------

    public function test_the_detail_shows_profile_consent_orders_and_answers_for_an_own_customer(): void
    {
        $host = $this->organizer();
        $event = $this->event($host, [
            'title' => 'Catan Cup',
            'custom_fields' => [
                ['id' => 'size', 'label' => 'T-shirt size', 'type' => 'select', 'options' => [['id' => 'm', 'label' => 'Medium'], ['id' => 'l', 'label' => 'Large']]],
                ['id' => 'diet', 'label' => 'Dietary needs', 'type' => 'text'],
            ],
        ]);
        $this->order($event, [
            'buyer_email' => 'Aina@Example.test', 'buyer_gender' => 'female', 'buyer_birth_year' => (int) now()->format('Y') - 27,
            'buyer_age_band' => '25-34', 'buyer_city' => 'Kajang', 'buyer_source' => 'instagram', 'notes' => 'Wheelchair access please',
            'total' => 80,
        ], 2, [['size' => 'm', 'diet' => 'Vegetarian'], ['size' => 'l']]);
        EmailConsent::create(['email' => 'aina@example.test', 'scope' => 'organizer:'.$host->id, 'organizer_id' => $host->id, 'status' => 'subscribed', 'source' => 'checkout', 'consented_at' => now()]);

        $this->actingAs($host)->getJson('/host/customers/detail?email='.urlencode('aina@example.test'))
            ->assertOk()
            ->assertJsonPath('customer.name', 'Aina Rahman')
            ->assertJsonPath('customer.gender', 'Female')
            ->assertJsonPath('customer.age', 27)
            ->assertJsonPath('customer.age_band', '25-34')
            ->assertJsonPath('customer.city', 'Kajang')
            ->assertJsonPath('customer.source', 'Instagram')
            ->assertJsonPath('customer.consent.subscribed', true)
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.event', 'Catan Cup')
            ->assertJsonPath('orders.0.tickets', 2)
            ->assertJsonPath('orders.0.total', 80)
            ->assertJsonPath('orders.0.notes', 'Wheelchair access please')
            ->assertJsonPath('orders.0.attendees.0.answers', [
                ['label' => 'T-shirt size', 'answer' => 'Medium'],
                ['label' => 'Dietary needs', 'answer' => 'Vegetarian'],
            ])
            ->assertJsonPath('orders.0.attendees.1.answers.0.answer', 'Large')
            ->assertJsonPath('orders.0.attendees.1.answers.1.answer', null);
    }

    public function test_the_detail_falls_back_to_the_age_band_and_a_team_member_can_open_it(): void
    {
        $host = $this->organizer();
        $this->order($this->event($host), ['buyer_age_band' => '35-44']);
        $member = $this->organizer();
        $host->teamMembers()->create(['member_id' => $member->id, 'role' => 'manager']);

        $this->actingAs($member)->getJson('/host/customers/detail?email=aina@example.test')
            ->assertOk()
            ->assertJsonPath('customer.age', null)
            ->assertJsonPath('customer.age_band', '35-44')
            ->assertJsonPath('customer.consent', null);
    }

    public function test_another_organizer_gets_404_for_a_customer_who_never_bought_from_them(): void
    {
        $host = $this->organizer();
        $this->order($this->event($host));
        $other = $this->organizer();
        // The other organizer has customers of their own — just not this one.
        $this->order($this->event($other), ['buyer_email' => 'someone@example.test']);

        $this->actingAs($other)->getJson('/host/customers/detail?email=aina@example.test')->assertNotFound();
        $this->actingAs($host)->getJson('/host/customers/detail?email=nobody@example.test')->assertNotFound();
        $this->actingAs($host)->getJson('/host/customers/detail')->assertNotFound();
    }

    public function test_the_customer_export_has_gender_and_age(): void
    {
        $host = $this->organizer();
        $this->order($this->event($host), ['buyer_gender' => 'male', 'buyer_birth_year' => (int) now()->format('Y') - 30]);

        $csv = $this->actingAs($host)->get('/host/customers/export')->streamedContent();
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim(substr($csv, 3)))));

        $this->assertSame(['Name', 'Email', 'Phone', 'City', 'Gender', 'Age'], array_slice($rows[0], 0, 6));
        $this->assertSame(['Male', '30'], array_slice($rows[1], 4, 2));
    }

    // ---- invoice exports ---------------------------------------------------------

    public function test_the_invoices_export_has_one_row_per_event_matching_the_finance_figures(): void
    {
        $host = $this->organizer();
        $event = $this->event($host, ['title' => 'Gala Night']);
        $this->order($event, ['subtotal' => 100, 'total' => 100, 'fees' => 5], 2);
        // A partial refund: RM20 back, the fee follows it down.
        $this->order($event, ['subtotal' => 50, 'total' => 50, 'fees' => 2, 'refunded_amount' => 20], 1);
        // A full refund: shows in sales and refunds, nets to nothing.
        $this->order($event, ['status' => 'refunded', 'subtotal' => 30, 'total' => 30, 'fees' => 0, 'refunded_amount' => 30], 1);
        $this->event($host, ['title' => 'Quiet Night']);
        $this->event($this->organizer(), ['title' => 'Someone Elses Night']);

        $response = $this->actingAs($host)->get('/host/invoices/export');
        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringNotContainsString('Someone Elses Night', $csv);

        $rows = array_map('str_getcsv', array_filter(explode("\n", trim(substr($csv, 3)))));
        $this->assertSame(['Event', 'Date', 'Status', 'Tickets sold', 'Gross sales', 'Refunds', 'Platform fee', 'Net to organizer', 'Currency'], $rows[0]);
        $this->assertCount(3, $rows);

        $gala = collect($rows)->first(fn ($r) => $r[0] === 'Gala Night');
        // Gross − Refunds − Fee = Net; the fully refunded order's ticket is not "sold".
        $this->assertSame(['3', '180.00', '50.00', '7.00', '123.00', 'MYR'], array_slice($gala, 3));

        // The same net the Finance page reports for the event.
        $this->actingAs($host)->get('/host/finance')->assertInertia(fn ($page) => $page
            ->where('events', fn ($events) => collect($events)->firstWhere('title', 'Gala Night')['net'] == 123));
    }

    public function test_the_event_invoice_export_has_one_row_per_order_and_is_forbidden_to_other_organizers(): void
    {
        $host = $this->organizer();
        $event = $this->event($host);
        $paid = $this->order($event, [
            'buyer_name' => '=HYPERLINK("http://evil.test")', 'subtotal' => 110, 'discount' => 10, 'tax' => 6, 'total' => 106,
            'fees' => 4, 'refunded_amount' => 6, 'payment_method' => 'fpx', 'payment_brand' => 'maybank2u',
        ], 2);
        $this->order($event, ['status' => 'refunded', 'total' => 40, 'subtotal' => 40, 'refunded_amount' => 40, 'buyer_email' => 'b@example.test']);
        $this->order($event, ['status' => 'pending', 'buyer_email' => 'abandoned@example.test']);

        $csv = $this->actingAs($host)->get("/host/invoices/events/{$event->slug}/export")->assertOk()->streamedContent();
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim(substr($csv, 3)))));

        $this->assertSame([
            'Reference', 'Date', 'Buyer name', 'Email', 'Phone', 'Ticket types', 'Tickets',
            'Subtotal', 'Discount', 'Tax', 'Total', 'Refunded', 'Platform fee', 'Net to organizer',
            'Currency', 'Status', 'Payment method',
        ], $rows[0]);
        $this->assertCount(3, $rows); // header + paid + refunded; the pending checkout is not an invoice
        $this->assertStringNotContainsString('abandoned@example.test', $csv);

        $row = collect($rows)->first(fn ($r) => $r[0] === $paid->reference);
        $this->assertSame('\'=HYPERLINK("http://evil.test")', $row[2]); // neutralised, not a live formula
        $this->assertSame('Entry x2', $row[5]);
        $this->assertSame(['2', '110.00', '10.00', '6.00', '106.00', '6.00', '4.00', '96.00', 'MYR', 'paid', 'Online banking (FPX) - Maybank'], array_slice($row, 6));

        $refunded = collect($rows)->first(fn ($r) => $r[3] === 'b@example.test');
        $this->assertSame(['40.00', '40.00', '0.00', '0.00'], array_slice($refunded, 10, 4));

        $this->actingAs($this->organizer())->get("/host/invoices/events/{$event->slug}/export")->assertForbidden();
    }
}
