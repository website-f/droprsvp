<?php

namespace App\Http\Controllers;

use App\Support\Regions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\Rule;

/**
 * Pick a region from a page that has none in its address — the dashboard,
 * the host and admin panels. It is remembered exactly as browsing a region
 * remembers it (the same cookie SetRegion writes), and the page stays put:
 * the region a signed-in user prefers, without being sent to the public site.
 */
class RegionController extends Controller
{
    public function remember(Request $request): RedirectResponse
    {
        $code = $request->validate(['code' => ['required', 'string', Rule::in(Regions::codes())]])['code'];

        Cookie::queue(Cookie::make('region', $code, 60 * 24 * 365, null, null, null, false, false, 'lax'));

        return back()->with('flash_success', 'Region set to '.(Regions::find($code)['name'] ?? $code).'.');
    }
}
