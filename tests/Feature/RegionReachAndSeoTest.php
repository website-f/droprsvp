<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Setting;
use App\Models\User;
use App\Services\EventDuplicator;
use App\Support\EventSlug;
use App\Support\Regions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Online events in every region, dated addresses for same-titled events, the
 * home grid's size, the region picker in the dashboard, and regions kept out
 * of search engines (with hreflang between the rest).
 */
class RegionReachAndSeoTest extends TestCase
{
    use RefreshDatabase;

    private function abs(string $path): string
    {
        return rtrim(url('/'), '/').$path;
    }

    private function superadmin(): User
    {
        Role::findOrCreate('superadmin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');

        return $admin;
    }

    private function event(string $title, array $attrs = []): Event
    {
        return Event::create(array_merge([
            'user_id' => User::factory()->create()->id, 'title' => $title, 'slug' => Str::slug($title),
            'status' => 'published', 'visibility' => 'public', 'region' => 'en-my', 'timezone' => 'Asia/Kuala_Lumpur',
            'starts_at' => now()->addWeek(),
        ], $attrs));
    }

    public function test_an_online_event_is_listed_and_opens_in_every_region(): void
    {
        $online = $this->event('Blood on the Clocktower Online', ['is_online' => true]);
        $this->event('KL Board Game Night');

        $this->assertSame([$online->id], Event::published()->inRegion('en-sg')->pluck('id')->all());

        // Opened from Singapore it stays there; its canonical is still its own region's.
        $this->get('/en-sg/e/'.$online->slug.'/')->assertOk()
            ->assertSee('<link rel="canonical" href="'.$this->abs('/en-my/e/'.$online->slug.'/').'"', false);
        // An in-person event still moves to its own region.
        $this->get('/en-sg/e/kl-board-game-night/')->assertRedirect($this->abs('/en-my/e/kl-board-game-night/'));
    }

    public function test_a_second_event_with_the_same_title_takes_its_date(): void
    {
        $this->event('Free Blood on the Clocktower Online Session');

        $this->assertSame(
            'free-blood-on-the-clocktower-online-session-261204',
            EventSlug::unique('Free Blood on the Clocktower Online Session', '2026-12-04 12:00:00', 'Asia/Kuala_Lumpur'),
        );
        // Without a date, a number as before.
        $this->assertSame('free-blood-on-the-clocktower-online-session-2', EventSlug::unique('Free Blood on the Clocktower Online Session'));
    }

    public function test_a_duplicate_gets_a_dated_address_when_it_is_published(): void
    {
        $host = $this->organizer();
        $source = $this->event('Dance at DOME', ['user_id' => $host->id]);
        $copy = app(EventDuplicator::class)->duplicate($source);
        $this->assertTrue(EventSlug::isCopy($copy->slug));

        $this->actingAs($host)->put(route('host.events.update', $copy), [
            'title' => 'Dance at DOME', 'visibility' => 'public', 'timezone' => 'Asia/Kuala_Lumpur', 'region' => 'en-my', 'publish' => true,
            'ticketTypes' => [['name' => 'Entry', 'kind' => 'free', 'price' => '0', 'min_per_order' => 1, 'max_per_order' => 5, 'is_active' => true]],
            'sessions' => [['starts_at' => '2026-12-19T11:00', 'ends_at' => '2026-12-19T13:00']], 'gallery' => [], 'sections' => [],
        ])->assertSessionHasNoErrors();

        $this->assertSame('dance-at-dome-261219', $copy->fresh()->slug);
    }

    public function test_the_admin_sizes_the_happening_soon_grid(): void
    {
        foreach (range(1, 9) as $i) {
            $this->event("Upcoming {$i}", ['starts_at' => now()->addDays($i)]);
        }

        $this->get('/en-my/')->assertInertia(fn (Assert $p) => $p->has('featured', 3)->where('sections.featured_events.columns', 3));

        $this->actingAs($this->superadmin())->post('/admin/site/landing', [
            'featured_events' => ['enabled' => true, 'heading' => 'This week', 'subheading' => '', 'columns' => 4, 'rows' => 2],
        ])->assertSessionHasNoErrors();

        $this->get('/en-my/')->assertInertia(fn (Assert $p) => $p->has('featured', 8)->where('sections.featured_events.heading', 'This week'));

        $this->actingAs($this->superadmin())->post('/admin/site/landing', ['featured_events' => ['columns' => 9]])->assertSessionHasErrors('featured_events.columns');
    }

    public function test_a_signed_in_user_picks_a_region_from_the_dashboard_and_stays_there(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->from('/dashboard')->post('/region', ['code' => 'en-sg'])
            ->assertRedirect('/dashboard')
            ->assertCookie('region', 'en-sg');

        $this->actingAs($user)->withCookie('region', 'en-sg')->get('/settings/profile')->assertInertia(fn (Assert $p) => $p->where('region.code', 'en-sg'));

        $this->actingAs($user)->post('/region', ['code' => 'en-zz'])->assertSessionHasErrors('code');
    }

    public function test_a_region_can_be_kept_out_of_search_engines(): void
    {
        $this->actingAs($this->superadmin())->post('/admin/settings/regions', [
            'enabled' => ['MY', 'SG', 'TH'], 'default' => 'MY', 'noindex' => ['TH', 'MY'],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['TH'], Setting::getArray('regions')['noindex'], 'the default region is always indexed');
        $this->assertSame(['en-my', 'en-sg'], Regions::indexableCodes());

        // (Singapore first: in a test the SEO head is one object across requests.)
        $sg = $this->get('/en-sg/')->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/<meta name="robots" content="noindex/', $sg);

        // hreflang between the listed regions only.
        $this->assertStringContainsString('<link rel="alternate" hreflang="en-SG" href="'.$this->abs('/en-sg/').'">', $sg);
        $this->assertStringContainsString('<link rel="alternate" hreflang="x-default" href="'.$this->abs('/en-my/').'">', $sg);
        $this->assertStringNotContainsString('hreflang="en-TH"', $sg);

        // Thailand: open to visitors, but noindex.
        $th = $this->get('/en-th/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<meta name="robots" content="noindex/', $th);

        // Not in the sitemap; its events neither.
        $this->event('Bangkok Jazz', ['region' => 'en-th']);
        $pages = $this->get('/page-sitemap.xml')->getContent();
        $this->assertStringContainsString('<loc>'.$this->abs('/en-sg/').'</loc>', $pages);
        $this->assertStringNotContainsString('/en-th/', $pages);
        $this->assertStringContainsString('<xhtml:link rel="alternate" hreflang="en-MY"', $pages);
        $this->assertStringNotContainsString('bangkok-jazz', $this->get('/event-sitemap.xml')->getContent());
    }
}
