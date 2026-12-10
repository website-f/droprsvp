<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Order;
use App\Models\TicketType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * "Sold out" with tickets left (abandoned checkouts holding them), the
 * checkout notes switch per organizer, and the admin settings page loading.
 */
class StockNotesAndSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function superadmin(): User
    {
        Role::findOrCreate('superadmin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');

        return $admin;
    }

    /** @return array{0: Event, 1: TicketType} */
    private function freeEvent(int $quantity = 12): array
    {
        $event = Event::create([
            'user_id' => User::factory()->create()->id, 'title' => 'Clocktower Online', 'slug' => 'clocktower-online',
            'status' => 'published', 'visibility' => 'public', 'region' => 'en-my', 'timezone' => 'Asia/Kuala_Lumpur',
            'is_online' => true, 'starts_at' => now()->addWeek(),
        ]);
        $tt = $event->ticketTypes()->create([
            'name' => '10/12 THU - Intermediate', 'kind' => 'free', 'price' => 0, 'quantity' => $quantity,
            'min_per_order' => 1, 'max_per_order' => 4, 'is_active' => true,
        ]);

        return [$event, $tt];
    }

    private function order(Event $event, TicketType $tt, int $qty, string $status, int $minutesAgo = 0): Order
    {
        $order = Order::create([
            'reference' => 'DRSVP-'.Str::upper(Str::random(8)), 'event_id' => $event->id, 'status' => $status,
            'buyer_name' => 'Ali', 'buyer_email' => Str::random(5).'@example.com', 'total' => 0, 'currency' => 'MYR',
        ]);
        $order->items()->create(['ticket_type_id' => $tt->id, 'name' => $tt->name, 'unit_price' => 0, 'quantity' => $qty, 'line_total' => 0]);
        $order->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
        if ($status === 'paid') {
            foreach (range(1, $qty) as $i) {
                $order->tickets()->create(['event_id' => $event->id, 'ticket_type_id' => $tt->id, 'attendee_name' => 'Ali', 'status' => 'valid']);
            }
        }

        return $order;
    }

    public function test_abandoned_checkouts_no_longer_make_a_ticket_look_sold_out(): void
    {
        [$event, $tt] = $this->freeEvent(12);
        $this->order($event, $tt, 4, 'paid');
        $this->order($event, $tt, 4, 'paid');
        $stale = $this->order($event, $tt, 4, 'pending', minutesAgo: 45);   // walked away
        $tt->update(['sold' => 12]);                                          // the counter says full

        $this->get('/en-my/e/clocktower-online/')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('event.ticket_types.0.sold_out', false)
            ->where('event.ticket_types.0.remaining', 4));

        $this->assertSame(8, $tt->fresh()->sold);
        $this->assertSame('cancelled', $stale->fresh()->status);
    }

    public function test_a_checkout_still_in_progress_keeps_its_hold(): void
    {
        [$event, $tt] = $this->freeEvent(12);
        $this->order($event, $tt, 4, 'paid');
        $this->order($event, $tt, 4, 'paid');
        $live = $this->order($event, $tt, 4, 'pending', minutesAgo: 5);       // still filling in details
        $tt->update(['sold' => 12]);

        $this->get('/en-my/e/clocktower-online/')->assertInertia(fn (Assert $p) => $p->where('event.ticket_types.0.sold_out', true));
        $this->assertSame('pending', $live->fresh()->status);
    }

    public function test_a_drifted_counter_is_put_right_and_raising_the_quantity_works(): void
    {
        [$event, $tt] = $this->freeEvent(12);
        $this->order($event, $tt, 4, 'paid');
        $tt->update(['sold' => 15, 'quantity' => 15]);   // counter ran ahead of reality

        // Checkout starts — and checks real stock, not the drifted counter.
        $this->post(route('checkout.start', $event), ['items' => [['ticket_type_id' => $tt->id, 'quantity' => 4]]])->assertRedirect();
        $this->assertSame(8, $tt->fresh()->sold);
    }

    public function test_the_checkout_notes_box_can_be_switched_off_for_one_organizer(): void
    {
        [$event, $tt] = $this->freeEvent(12);
        $order = $this->order($event, $tt, 1, 'pending');
        $admin = $this->superadmin();

        // On by default.
        $this->withSession(['checkout.orders' => [$order->id]])->get(route('checkout.show', $order));
        $this->assertTrue($event->user->allowsBuyerNotes());

        $this->actingAs($admin)->post('/admin/settings/buyer-notes', [
            'default' => true, 'overrides' => [['id' => $event->user_id, 'enabled' => false]],
        ])->assertSessionHasNoErrors();

        $this->assertFalse($event->user->fresh()->allowsBuyerNotes());
        $this->assertTrue(User::factory()->create()->allowsBuyerNotes(), 'everyone else keeps it');

        $this->actingAs($admin)->get('/admin/settings')->assertInertia(fn (Assert $p) => $p
            ->where('buyerNotes.default', true)
            ->where('buyerNotes.overrides.0.id', $event->user_id)
            ->where('buyerNotes.overrides.0.enabled', false));

        // A note sent anyway (an old form) is not stored.
        $this->actingAs($admin)->get(route('checkout.show', $order))->assertInertia(fn (Assert $p) => $p->where('notesEnabled', false));
        $this->actingAs($admin)->post(route('checkout.pay', $order), [
            'buyer_name' => 'Ali', 'buyer_email' => 'ali@example.com', 'buyer_phone' => '0123456789', 'consent' => true, 'notes' => 'Front row please',
        ]);
        $this->assertNull($order->fresh()->notes);

        // Taken off the list: back to the default.
        $this->actingAs($admin)->post('/admin/settings/buyer-notes', ['default' => true, 'overrides' => []])->assertSessionHasNoErrors();
        $this->assertNull($event->user->fresh()->buyer_notes);
    }

    public function test_the_admin_settings_page_keeps_the_shared_region_list(): void
    {
        $this->actingAs($this->superadmin())->get('/admin/settings')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('regionSettings.enabled')
            // The shared list the top-bar region picker reads stays a list.
            ->where('regions.0.code', 'en-my'));
    }
}
