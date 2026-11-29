<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CmsPage;
use App\Models\MenuItem;
use Illuminate\Http\Request;

class MenuController extends Controller
{
    /** ?location=header (main bar) | topbar (the strip above it). */
    private function location(Request $request): string
    {
        $l = (string) ($request->input('location') ?? $request->query('location') ?? 'header');

        return in_array($l, MenuItem::LOCATIONS, true) ? $l : 'header';
    }

    public function index(Request $request)
    {
        $location = $this->location($request);
        $items = MenuItem::where('location', $location)
            ->orderBy('sort')->orderBy('id')
            ->get(['id', 'label', 'url', 'new_tab', 'sort']);

        // Published pages the admin can add to the menu in one click.
        $pages = CmsPage::query()
            ->where('status', 'published')
            ->orderBy('title')
            ->get(['title', 'slug'])
            ->map(fn ($p) => ['label' => $p->title, 'url' => '/'.$p->slug])
            ->all();

        // Handy built-in destinations.
        $builtins = [
            ['label' => 'Home', 'url' => '/'],
            ['label' => 'Events', 'url' => '/events'],
            ['label' => 'Blog', 'url' => '/blog'],
            ['label' => 'Become an organizer', 'url' => '/get-started'],
            ['label' => 'Help centre', 'url' => '/help'],
            ['label' => 'Contact us', 'url' => '/contact'],
        ];

        return inertia('admin/cms/menu/index', [
            'items' => $items,
            'pages' => $pages,
            'builtins' => $builtins,
            'location' => $location,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:80'],
            'url' => ['required', 'string', 'max:2048'],
            'new_tab' => ['boolean'],
        ]);

        $location = $this->location($request);

        MenuItem::create([
            'location' => $location,
            'label' => $data['label'],
            'url' => $data['url'],
            'new_tab' => $data['new_tab'] ?? false,
            'sort' => (int) MenuItem::where('location', $location)->max('sort') + 1,
        ]);

        return back()->with('success', 'Menu item added.');
    }

    public function update(Request $request, MenuItem $menuItem)
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:80'],
            'url' => ['required', 'string', 'max:2048'],
            'new_tab' => ['boolean'],
        ]);

        $menuItem->update($data);

        return back()->with('success', 'Menu item updated.');
    }

    public function destroy(MenuItem $menuItem)
    {
        $menuItem->delete();

        return back()->with('success', 'Menu item removed.');
    }

    /** Persist a new order (array of ids, top-to-bottom). */
    public function reorder(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'exists:menu_items,id'],
        ]);

        foreach ($data['ids'] as $i => $id) {
            MenuItem::where('id', $id)->update(['sort' => $i]);
        }
        // A mass update fires no model events, so the cache is cleared here.
        MenuItem::forgetCache();

        return back()->with('success', 'Menu order saved.');
    }
}
