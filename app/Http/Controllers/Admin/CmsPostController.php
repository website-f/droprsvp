<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CmsCategory;
use App\Models\CmsPost;
use App\Support\Dates;
use App\Support\HtmlSanitizer;
use App\Support\RegionVersions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CmsPostController extends Controller
{
    public function index()
    {
        return inertia('admin/cms/posts/index', [
            'posts' => CmsPost::with('category:id,name')->latest()->get()->map(fn ($p) => [
                'id' => $p->id, 'title' => $p->title, 'slug' => $p->slug,
                // Not on the site until its date, so not "published" yet.
                'status' => $p->status === 'published' && $p->published_at?->isFuture() ? 'scheduled' : $p->status,
                'category' => $p->category?->name, 'updated_at' => Dates::display($p->updated_at, 'j M Y'),
                'published_at' => $p->published_at?->toIso8601String(),
                // null = every region.
                'regions' => $p->regions ? array_values($p->regions) : null,
                'region_names' => $p->regions ? RegionVersions::names($p->regions) : null,
            ]),
            'regionOptions' => RegionVersions::options(),
        ]);
    }

    public function create()
    {
        return inertia('admin/cms/posts/form', ['post' => null, 'categories' => $this->categories(), 'regionOptions' => RegionVersions::options()]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, null);

        $post = new CmsPost($this->attributes($data));
        $post->author_id = $request->user()->id;
        $post->category_id = $this->resolveCategory($data['category'] ?? null);
        $post->slug = $this->uniqueSlug(($data['slug'] ?? '') ?: $data['title'], null);
        $post->save();
        $post->seo()->create($this->seoAttributes($data));

        return redirect()->route('admin.cms.posts.index')->with('success', $this->savedMessage($post));
    }

    public function edit(CmsPost $post)
    {
        $post->load(['seo', 'category']);

        return inertia('admin/cms/posts/form', ['post' => $this->formPayload($post), 'categories' => $this->categories(), 'regionOptions' => RegionVersions::options()]);
    }

    public function update(Request $request, CmsPost $post)
    {
        $data = $this->validated($request, $post->id);

        $post->fill($this->attributes($data, $post));
        $post->category_id = $this->resolveCategory($data['category'] ?? null);
        $post->slug = $this->uniqueSlug(($data['slug'] ?? '') ?: $data['title'], $post->id);
        $post->save();
        $post->seo()->updateOrCreate([], $this->seoAttributes($data));

        return redirect()->route('admin.cms.posts.index')->with('success', $this->savedMessage($post));
    }

    public function destroy(CmsPost $post)
    {
        $post->delete();

        return redirect()->route('admin.cms.posts.index')->with('success', 'Post deleted.');
    }

    // ---- helpers -----------------------------------------------------------

    private function savedMessage(CmsPost $post): string
    {
        return match ($post->status) {
            'scheduled' => 'Post scheduled. It is not on the site until its publish date.',
            'published' => 'Post saved. It is live on the site.',
            default => 'Draft saved.',
        };
    }

    private function validated(Request $request, ?int $ignoreId): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'slug' => ['nullable', 'string', 'max:180', Rule::unique('cms_posts', 'slug')->ignore($ignoreId)],
            'excerpt' => ['nullable', 'string', 'max:300'],
            'body' => ['nullable', 'string'],
            'cover_image' => ['nullable', 'string', 'max:2048'],
            'category' => ['nullable', 'string', 'max:80'],
            // draft | published | scheduled. A schedule needs a future date;
            // without one it's just an immediate publish.
            'status' => ['required', 'in:draft,published,scheduled'],
            'published_at' => ['nullable', 'date', 'required_if:status,scheduled'],
            'seo' => ['array'],
            'seo.seo_title' => ['nullable', 'string', 'max:70'],
            'seo.meta_description' => ['nullable', 'string', 'max:320'],
            'seo.focus_keyphrase' => ['nullable', 'string', 'max:120'],
            'seo.meta_keywords' => ['nullable', 'string', 'max:500'],
            'seo.canonical_url' => ['nullable', 'url', 'max:2048'],
            'seo.robots_index' => ['boolean'],
            'seo.robots_follow' => ['boolean'],
            'seo.og_title' => ['nullable', 'string', 'max:120'],
            'seo.og_description' => ['nullable', 'string', 'max:320'],
            'seo.og_image' => ['nullable', 'string', 'max:2048'],
            // The countries the post is for; none = all of them.
            ...RegionVersions::rules(),
        ]);
    }

    /**
     * @param  CmsPost|null  $existing  the post being updated, so an already-live
     *                                  post keeps its original publish date
     */
    private function attributes(array $data, ?CmsPost $existing = null): array
    {
        [$status, $publishedAt] = $this->publishState($data, $existing);

        return [
            'title' => $data['title'],
            'excerpt' => $data['excerpt'] ?? null,
            'body' => HtmlSanitizer::clean($data['body'] ?? null),
            'cover_image' => $data['cover_image'] ?? null,
            'status' => $status,
            'published_at' => $publishedAt,
            'regions' => $data['regions'] ?? null,
        ];
    }

    /**
     * Resolve the post's status + publish date.
     *
     * The date decides, not the button: ahead of now is scheduled, otherwise it
     * is live. A post used to be saved as "published" with a date still to
     * come, which the list showed as Published while its page was a 404.
     *
     * The editor sends the exact moment (with its offset), so it is right from
     * any timezone; a bare "2026-12-28T12:53" is read as our own local time.
     * It was read as UTC, which made every picked time eight hours late.
     *
     * Editing a live post preserves its original date so its URL, ordering and
     * "published on" line don't shift.
     *
     * @return array{0: string, 1: Carbon|null}
     */
    private function publishState(array $data, ?CmsPost $existing): array
    {
        $status = $data['status'];
        $when = ! empty($data['published_at']) ? Carbon::parse($data['published_at'], Dates::tz())->utc() : null;

        if ($status === 'draft') {
            return ['draft', null];
        }

        if ($when?->isFuture()) {
            return ['scheduled', $when];
        }

        // Publish now — or keep the date this post already went live on.
        return ['published', $when ?? $existing?->published_at ?? now()];
    }

    private function seoAttributes(array $data): array
    {
        $seo = $data['seo'] ?? [];

        return [
            'seo_title' => $seo['seo_title'] ?? null,
            'meta_description' => $seo['meta_description'] ?? null,
            'focus_keyphrase' => $seo['focus_keyphrase'] ?? null,
            'meta_keywords' => $seo['meta_keywords'] ?? null,
            'canonical_url' => $seo['canonical_url'] ?? null,
            'robots_index' => $seo['robots_index'] ?? true,
            'robots_follow' => $seo['robots_follow'] ?? true,
            'og_title' => $seo['og_title'] ?? null,
            'og_description' => $seo['og_description'] ?? null,
            'og_image' => $seo['og_image'] ?? null,
        ];
    }

    private function resolveCategory(?string $name): ?int
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        return CmsCategory::firstOrCreate(['slug' => Str::slug($name)], ['name' => $name])->id;
    }

    private function uniqueSlug(string $from, ?int $ignoreId): string
    {
        $base = Str::slug($from) ?: 'post';
        $slug = $base;
        $i = 2;
        while (CmsPost::withTrashed()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    private function categories(): array
    {
        return CmsCategory::orderBy('name')->pluck('name')->all();
    }

    private function formPayload(CmsPost $post): array
    {
        return [
            'id' => $post->id,
            'title' => $post->title,
            'slug' => $post->slug,
            'excerpt' => $post->excerpt,
            'body' => $post->body,
            'cover_image' => $post->cover_image,
            'category' => $post->category?->name,
            'status' => $post->status,
            // The exact moment; the editor shows it in the author's own time.
            'published_at' => $post->published_at?->toIso8601String(),
            'regions' => array_values((array) $post->regions),
            'seo' => [
                'seo_title' => $post->seo?->seo_title,
                'meta_description' => $post->seo?->meta_description,
                'focus_keyphrase' => $post->seo?->focus_keyphrase,
                'meta_keywords' => $post->seo?->meta_keywords,
                'canonical_url' => $post->seo?->canonical_url,
                'robots_index' => $post->seo?->robots_index ?? true,
                'robots_follow' => $post->seo?->robots_follow ?? true,
                'og_title' => $post->seo?->og_title,
                'og_description' => $post->seo?->og_description,
                'og_image' => $post->seo?->og_image,
            ],
        ];
    }
}
