<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\ContactMessage;
use App\Models\Event;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Payout;
use App\Models\User;
use App\Support\EventPayoutStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Admin analytics that follow the filters (with the platform's profit),
 * payout status per event, payout filters, the contact inbox alert, and the
 * editable top bar.
 */
class AdminInsightsAndTopBarTest extends TestCase
{
    use RefreshDatabase;

    private function superadmin(): User
    {
        Role::findOrCreate('superadmin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');

        return $admin;
    }

    private function event(User $host, string $title, array $attrs = []): Event
    {
        return Event::create(array_merge([
            'user_id' => $host->id, 'title' => $title, 'slug' => Str::slug($title).'-'.Str::lower(Str::random(4)),
            'status' => 'published', 'visibility' => 'public', 'region' => 'en-my', 'timezone' => 'Asia/Kuala_Lumpur',
            'starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(3)->addHours(2),
        ], $attrs));
    }

    private function sale(Event $event, float $total, float $fees, $paidAt): Order
    {
        $order = Order::create([
            'reference' => 'DRSVP-'.Str::upper(Str::random(8)), 'event_id' => $event->id, 'status' => 'paid',
            'buyer_name' => 'Ali', 'buyer_email' => Str::random(6).'@example.com', 'subtotal' => $total, 'total' => $total, 'fees' => $fees, 'currency' => 'MYR',
        ]);
        $order->forceFill(['paid_at' => $paidAt, 'created_at' => $paidAt])->save();
        $order->tickets()->create(['event_id' => $event->id, 'attendee_name' => 'Ali', 'status' => 'valid']);

        return $order;
    }

    public function test_the_headline_cards_follow_the_period_and_show_the_platforms_profit(): void
    {
        $host = User::factory()->create();
        $event = $this->event($host, 'Dance at DOME');
        $this->sale($event, 100, 5, now()->subDays(2));
        $this->sale($event, 300, 15, now()->subDays(40));

        $admin = $this->superadmin();

        $this->actingAs($admin)->get('/admin/analytics?period=7d')->assertInertia(fn (Assert $p) => $p
            ->where('kpis.revenue', 100)
            ->where('kpis.tickets', 1)
            ->where('kpis.profit', 5)
            ->where('kpis.profit_breakdown.fees', 5));

        $this->actingAs($admin)->get('/admin/analytics?period=90d')->assertInertia(fn (Assert $p) => $p
            ->where('kpis.revenue', 400)
            ->where('kpis.tickets', 2)
            ->where('kpis.profit', 20)
            ->where('events.data.0.profit', 20));
    }

    public function test_payouts_are_applied_to_an_organizers_events_oldest_first(): void
    {
        $host = User::factory()->create();
        $first = $this->event($host, 'First', ['ends_at' => now()->subDays(20)]);
        $second = $this->event($host, 'Second', ['ends_at' => now()->subDays(5)]);
        $third = $this->event($host, 'Third', ['ends_at' => now()->subDay()]);
        $this->sale($first, 310, 10, now()->subDays(21));   // owed 300
        $this->sale($second, 420, 20, now()->subDays(6));   // owed 400
        $this->sale($third, 110, 10, now()->subDays(2));    // owed 100
        Payout::create(['user_id' => $host->id, 'reference' => 'PO-1', 'amount' => 500, 'currency' => 'MYR', 'status' => 'paid', 'paid_at' => now()]);
        Payout::create(['user_id' => $host->id, 'reference' => 'PO-2', 'amount' => 200, 'currency' => 'MYR', 'status' => 'pending', 'requested_at' => now()]);

        $status = EventPayoutStatus::for([$first, $second, $third]);

        $this->assertSame('paid', $status[$first->id]['status']);
        $this->assertSame(['requested', 200.0], [$status[$second->id]['status'], $status[$second->id]['paid']], '200 paid + 200 requested covers it');
        $this->assertSame('unpaid', $status[$third->id]['status']);
    }

    public function test_a_ringgit_payout_does_not_mark_singapore_dollar_sales_as_paid(): void
    {
        $host = User::factory()->create();
        $sg = $this->event($host, 'Singapore', ['ends_at' => now()->subDays(9)]);
        $my = $this->event($host, 'Malaysia', ['ends_at' => now()->subDays(3)]);
        $this->sale($sg, 110, 10, now()->subDays(10));
        $sg->orders()->update(['currency' => 'SGD']);
        $this->sale($my, 110, 10, now()->subDays(4));
        Payout::create(['user_id' => $host->id, 'reference' => 'PO-RM', 'amount' => 100, 'currency' => 'MYR', 'status' => 'paid', 'paid_at' => now()]);

        $status = EventPayoutStatus::for([$sg, $my]);

        $this->assertSame(['unpaid', 'paid'], [$status[$sg->id]['status'], $status[$my->id]['status']]);
    }

    public function test_the_payouts_list_filters_paid_from_not_paid_and_shows_who_is_owed(): void
    {
        $paidHost = User::factory()->create(['name' => 'Paid Host']);
        $waitingHost = User::factory()->create(['name' => 'Waiting Host']);
        $owedHost = User::factory()->create(['name' => 'Owed Host']);
        Payout::create(['user_id' => $paidHost->id, 'reference' => 'PO-PAID', 'amount' => 100, 'currency' => 'MYR', 'status' => 'paid', 'paid_at' => now()]);
        Payout::create(['user_id' => $waitingHost->id, 'reference' => 'PO-WAIT', 'amount' => 50, 'currency' => 'MYR', 'status' => 'pending', 'requested_at' => now()]);
        $this->sale($this->event($owedHost, 'Owed Gig', ['ends_at' => now()->subDays(10)]), 210, 10, now()->subDays(11));

        $admin = $this->superadmin();

        $this->actingAs($admin)->get('/admin/payouts?status=awaiting')->assertInertia(fn (Assert $p) => $p
            ->has('payouts.data', 1)->where('payouts.data.0.reference', 'PO-WAIT')
            ->where('counts.awaiting', 1)->where('counts.paid', 1)
            ->where('totals.awaiting', [['currency' => 'MYR', 'amount' => 50]])->where('totals.paid', [['currency' => 'MYR', 'amount' => 100]]));

        $this->actingAs($admin)->get('/admin/payouts?status=paid')->assertInertia(fn (Assert $p) => $p
            ->has('payouts.data', 1)->where('payouts.data.0.reference', 'PO-PAID'));

        $this->actingAs($admin)->get('/admin/payouts?status=owed')->assertInertia(fn (Assert $p) => $p
            ->has('payouts.data', 0)
            ->has('owed', 1)->where('owed.0.name', 'Owed Host')->where('owed.0.available', 200));

        $this->actingAs($admin)->get('/admin/payouts?q=WAIT')->assertInertia(fn (Assert $p) => $p->has('payouts.data', 1));
    }

    public function test_a_contact_message_reaches_the_admins_bell_and_the_menu_badge(): void
    {
        $admin = $this->superadmin();

        $this->post('/en-my/contact', [
            'name' => 'Siti', 'email' => 'siti@example.com', 'phone' => '0123456789', 'category' => 'support', 'message' => 'Where is my ticket?',
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, ContactMessage::count());
        $this->assertTrue(AppNotification::where('user_id', $admin->id)->where('url', '/admin/contact?status=open')->exists());

        $this->actingAs($admin)->get('/admin/contact')->assertInertia(fn (Assert $p) => $p
            ->where('auth.contact_open', 1)
            ->where('messages.data.0.name', 'Siti'));
    }

    public function test_the_top_bar_has_editable_links(): void
    {
        // Seeded by the migration.
        $this->get('/en-my/')->assertInertia(fn (Assert $p) => $p
            ->where('topbar.0.label', 'Become an organizer')
            ->where('topbar.0.url', '/get-started'));

        $admin = $this->superadmin();
        $this->actingAs($admin)->post('/admin/cms/menu', ['label' => 'Pricing', 'url' => '/pricing', 'location' => 'topbar'])->assertSessionHasNoErrors();
        $this->assertSame('topbar', MenuItem::where('label', 'Pricing')->value('location'));

        $this->actingAs($admin)->get('/admin/cms/menu?location=topbar')->assertInertia(fn (Assert $p) => $p
            ->where('location', 'topbar')->has('items', 4));

        $this->get('/en-my/')->assertInertia(fn (Assert $p) => $p
            ->has('topbar', 4)
            ->where('nav', fn ($nav) => collect($nav)->doesntContain('label', 'Pricing')));
    }
}
