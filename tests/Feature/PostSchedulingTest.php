<?php

namespace Tests\Feature;

use App\Models\CmsPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** WordPress-style scheduled publishing for blog posts. */
class PostSchedulingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        Role::findOrCreate('superadmin', 'web');
        $user = User::factory()->create();
        $user->assignRole('superadmin');

        return $user;
    }

    /** @param array<string, mixed> $overrides */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Merdeka Sale 2026',
            'slug' => '',
            'excerpt' => '',
            'body' => '<p>Hello</p>',
            'cover_image' => '',
            'category' => '',
            'status' => 'draft',
            'published_at' => '',
            'seo' => [],
        ], $overrides);
    }

    public function test_a_post_can_be_scheduled_for_a_future_date(): void
    {
        $at = now()->addDays(2);

        $this->actingAs($this->admin())
            ->post('/admin/cms/posts', $this->payload(['status' => 'scheduled', 'published_at' => $at->toIso8601String()]))
            ->assertRedirect();

        $post = CmsPost::firstOrFail();
        $this->assertSame('scheduled', $post->status);
        $this->assertTrue($post->isScheduled());
        $this->assertEquals($at->startOfMinute(), $post->published_at->startOfMinute());
    }

    public function test_a_scheduled_post_is_invisible_everywhere_until_its_date(): void
    {
        CmsPost::create([
            'title' => 'Future', 'slug' => 'future', 'body' => '<p>x</p>',
            'status' => 'scheduled', 'published_at' => now()->addDay(),
        ]);

        $this->get('/en-my/blog/future')->assertNotFound();
        $this->get('/en-my/blog')->assertOk()->assertInertia(fn ($p) => $p->count('posts.data', 0));
        $this->get('/sitemap.xml')->assertOk()->assertDontSee('/en-my/blog/future/', false);
    }

    /** The date is checked at query time too, so a late cron can't leak a post. */
    public function test_a_future_dated_published_post_is_still_held_back(): void
    {
        CmsPost::create([
            'title' => 'Early', 'slug' => 'early', 'body' => '<p>x</p>',
            'status' => 'published', 'published_at' => now()->addHour(),
        ]);

        $this->get('/en-my/blog/early')->assertNotFound();
        $this->get('/en-my/blog')->assertInertia(fn ($p) => $p->count('posts.data', 0));
    }

    public function test_the_scheduler_command_publishes_posts_that_are_due(): void
    {
        $due = CmsPost::create(['title' => 'Due', 'slug' => 'due', 'body' => '<p>x</p>', 'status' => 'scheduled', 'published_at' => now()->subMinute()]);
        $later = CmsPost::create(['title' => 'Later', 'slug' => 'later', 'body' => '<p>x</p>', 'status' => 'scheduled', 'published_at' => now()->addDay()]);

        $this->artisan('posts:publish-scheduled')->assertSuccessful();

        $this->assertSame('published', $due->fresh()->status);
        $this->assertSame('scheduled', $later->fresh()->status);
        $this->get('/en-my/blog/due')->assertOk();
    }

    public function test_scheduling_a_date_in_the_past_just_publishes_it(): void
    {
        $this->actingAs($this->admin())
            ->post('/admin/cms/posts', $this->payload(['status' => 'scheduled', 'published_at' => now()->subHour()->toIso8601String()]))
            ->assertRedirect();

        $this->assertSame('published', CmsPost::firstOrFail()->status);
    }

    /**
     * A post published at 11:53 AM with today's 12:53 PM as its date was kept as
     * "published" for 8:53 PM: listed as Published, 404 on the site all day.
     */
    public function test_a_picked_time_is_local_time_not_utc(): void
    {
        $this->travelTo(Carbon::parse('2026-12-28 11:53:00', 'Asia/Kuala_Lumpur'));

        $this->actingAs($this->admin())
            ->post('/admin/cms/posts', $this->payload(['title' => 'Open House', 'status' => 'published', 'published_at' => '2026-12-28T12:53']))
            ->assertSessionHas('success', 'Post scheduled. It is not on the site until its publish date.');

        $post = CmsPost::firstOrFail();
        $this->assertSame('scheduled', $post->status);
        $this->assertSame('2026-12-28 04:53:00', $post->published_at->utc()->toDateTimeString());
        $this->get('/en-my/blog/open-house')->assertNotFound();

        $this->travelTo(Carbon::parse('2026-12-28 12:54:00', 'Asia/Kuala_Lumpur'));
        $this->artisan('posts:publish-scheduled')->assertSuccessful();
        $this->get('/en-my/blog/open-house')->assertOk();
    }

    /** From a computer set to Tokyo time, 12:53 there is 11:53 here: live at once. */
    public function test_the_editors_exact_moment_is_kept_from_any_timezone(): void
    {
        $this->travelTo(Carbon::parse('2026-12-28 11:53:30', 'Asia/Kuala_Lumpur'));

        $this->actingAs($this->admin())
            ->post('/admin/cms/posts', $this->payload(['title' => 'Open House', 'status' => 'published', 'published_at' => '2026-12-28T12:53:00+09:00']))
            ->assertSessionHas('success', 'Post saved. It is live on the site.');

        $post = CmsPost::firstOrFail();
        $this->assertSame('published', $post->status);
        $this->get('/en-my/blog/open-house')->assertOk();

        // The editor and the list get the moment itself, not a wall time.
        $this->get("/admin/cms/posts/{$post->id}/edit")
            ->assertInertia(fn ($p) => $p->where('post.published_at', '2026-12-28T03:53:00+00:00'));
    }

    /** Posts saved before the fix: the list says what a visitor would find. */
    public function test_the_list_never_calls_a_post_published_before_its_date(): void
    {
        CmsPost::create([
            'title' => 'Early', 'slug' => 'early', 'body' => '<p>x</p>',
            'status' => 'published', 'published_at' => now()->addHour(),
        ]);

        $this->actingAs($this->admin())->get('/admin/cms/posts')
            ->assertInertia(fn ($p) => $p->where('posts.0.status', 'scheduled'));
    }

    public function test_scheduling_requires_a_date(): void
    {
        $this->actingAs($this->admin())
            ->post('/admin/cms/posts', $this->payload(['status' => 'scheduled', 'published_at' => '']))
            ->assertSessionHasErrors('published_at');
    }

    public function test_editing_a_live_post_keeps_its_original_publish_date(): void
    {
        $original = now()->subWeek()->startOfMinute();
        $post = CmsPost::create(['title' => 'Old', 'slug' => 'old', 'body' => '<p>x</p>', 'status' => 'published', 'published_at' => $original]);

        $this->actingAs($this->admin())
            ->put("/admin/cms/posts/{$post->id}", $this->payload(['title' => 'Old', 'slug' => 'old', 'status' => 'published', 'published_at' => '']))
            ->assertRedirect();

        $this->assertEquals($original, $post->fresh()->published_at->startOfMinute());
    }

    public function test_a_draft_clears_the_publish_date(): void
    {
        $post = CmsPost::create(['title' => 'P', 'slug' => 'p', 'body' => '<p>x</p>', 'status' => 'published', 'published_at' => now()]);

        $this->actingAs($this->admin())
            ->put("/admin/cms/posts/{$post->id}", $this->payload(['title' => 'P', 'slug' => 'p', 'status' => 'draft']))
            ->assertRedirect();

        $this->assertSame('draft', $post->fresh()->status);
        $this->assertNull($post->fresh()->published_at);
    }
}
