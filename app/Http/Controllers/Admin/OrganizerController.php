<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\OrganizerApplicationMail;
use App\Models\OrganizerProfile;
use App\Support\Dates;
use App\Support\RegionCatalog;
use App\Support\Regions;
use App\Support\SocialLinks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

class OrganizerController extends Controller
{
    /** Superadmin — organizer/vendor applications to review. */
    public function index(Request $request)
    {
        $status = in_array($request->query('status'), ['pending', 'appealed', 'approved', 'rejected', 'all'], true) ? $request->query('status') : 'pending';
        // Organizers from one country only (ISO-2), or everyone.
        $country = strtoupper((string) $request->query('country', ''));
        $country = isset(RegionCatalog::COUNTRIES[$country]) ? $country : '';

        // An "appeal" is a rejected organizer who re-submitted: back to pending, but
        // with reviewed_at set from the earlier rejection. First-time pending has none.
        $applications = OrganizerProfile::whereNotNull('status')->with('user:id,name,email')
            ->when($status === 'pending', fn ($q) => $q->where('status', 'pending')->whereNull('reviewed_at'))
            ->when($status === 'appealed', fn ($q) => $q->where('status', 'pending')->whereNotNull('reviewed_at'))
            ->when(in_array($status, ['approved', 'rejected'], true), fn ($q) => $q->where('status', $status))
            ->when($country !== '', fn ($q) => $q->where('country', $country))
            ->orderByRaw("case status when 'pending' then 0 when 'rejected' then 1 else 2 end")
            ->orderByDesc('submitted_at')
            ->paginate(12)
            ->withQueryString()
            ->through(fn (OrganizerProfile $p) => [
                'id' => $p->id,
                'name' => $p->user?->name,
                'account_email' => $p->user?->email,
                'business_name' => $p->business_name,
                // The contact address from the application, falling back to the
                // account's for applications submitted before the field existed.
                'email' => $p->email ?: $p->user?->email,
                'website' => $p->website,
                'phone' => $p->phone,
                'country' => $p->country ? ['code' => $p->country, 'name' => RegionCatalog::COUNTRIES[$p->country][0] ?? $p->country, 'flag' => Regions::flag($p->country)] : null,
                'bio' => $p->bio,
                'poster' => $p->poster,
                'gallery' => $p->gallery ?? [],
                'status' => $p->status,
                'is_appeal' => $p->status === 'pending' && $p->reviewed_at !== null,
                'reason' => $p->review_reason,
                'submitted_at' => Dates::display($p->submitted_at, 'j M Y'),
            ]);

        return inertia('admin/organizers/index', [
            'applications' => $applications,
            'filters' => ['status' => $status, 'country' => $country],
            'counts' => [
                'pending' => OrganizerProfile::where('status', 'pending')->whereNull('reviewed_at')->when($country !== '', fn ($q) => $q->where('country', $country))->count(),
                'appealed' => OrganizerProfile::where('status', 'pending')->whereNotNull('reviewed_at')->when($country !== '', fn ($q) => $q->where('country', $country))->count(),
                'approved' => OrganizerProfile::where('status', 'approved')->when($country !== '', fn ($q) => $q->where('country', $country))->count(),
                'rejected' => OrganizerProfile::where('status', 'rejected')->when($country !== '', fn ($q) => $q->where('country', $country))->count(),
            ],
            // The countries organizers have applied from, with how many each.
            'countries' => OrganizerProfile::whereNotNull('status')->whereNotNull('country')
                ->selectRaw('country, count(*) as total')->groupBy('country')->orderByDesc('total')->get()
                ->map(fn ($r) => ['code' => $r->country, 'name' => RegionCatalog::COUNTRIES[$r->country][0] ?? $r->country, 'flag' => Regions::flag($r->country), 'total' => (int) $r->total])
                ->values(),
        ]);
    }

    /** Full application detail — reviewed before approving/rejecting. */
    public function show(OrganizerProfile $organizer)
    {
        $organizer->load('user:id,name,email,created_at');

        // Opening a *pending* application locks it from further applicant edits.
        if ($organizer->status === 'pending' && $organizer->review_opened_at === null) {
            $organizer->forceFill(['review_opened_at' => now()])->save();
        }

        return inertia('admin/organizers/show', [
            'application' => [
                'id' => $organizer->id,
                'name' => $organizer->user?->name,
                // Two different addresses, deliberately both shown: the account
                // they sign in with, and the business address they gave on the
                // application (which is where they asked to be contacted).
                'account_email' => $organizer->user?->email,
                'member_since' => Dates::display($organizer->user?->created_at, 'j M Y'),
                'business_name' => $organizer->business_name,
                'email' => $organizer->email ?: $organizer->user?->email,
                'website' => $organizer->website,
                'socials' => SocialLinks::forDisplay($organizer->socials),
                'phone' => $organizer->phone,
                'country' => $organizer->country,
                'bio' => $organizer->bio,
                'poster' => $organizer->poster,
                'gallery' => $organizer->gallery ?? [],
                'status' => $organizer->status,
                'reason' => $organizer->review_reason,
                'submitted_at' => Dates::display($organizer->submitted_at, 'j M Y, g:i A'),
                'reviewed_at' => Dates::display($organizer->reviewed_at, 'j M Y, g:i A'),
                'review_opened_at' => Dates::display($organizer->review_opened_at, 'j M Y, g:i A'),
            ],
            'countries' => Regions::countryOptions(),
        ]);
    }

    /** Where they run events: the only country they can create new ones in (OrganizerCountry). */
    public function country(Request $request, OrganizerProfile $organizer)
    {
        $data = $request->validate(['country' => ['required', 'string', Rule::in(array_keys(RegionCatalog::COUNTRIES))]]);
        $organizer->update($data);

        return back()->with('flash_success', ($organizer->business_name ?: $organizer->user?->name).' can now create events in '.RegionCatalog::COUNTRIES[$data['country']][0].'. Events they already have stay where they are.');
    }

    public function approve(OrganizerProfile $organizer)
    {
        $organizer->update(['status' => 'approved', 'review_reason' => null, 'reviewed_at' => now()]);

        // Mint their public handle now rather than lazily. Slugs were only
        // generated the first time something happened to render a link to
        // them, so an approved organizer with no published event yet had no
        // profile URL at all: /en-my/o/ 404s without a slug, and they were
        // missing from the sitemap. Approval is the moment they become public.
        $organizer->user?->ensureSlug();
        $this->notify($organizer, true);

        return redirect()->route('admin.organizers.index')->with('flash_success', "{$organizer->user?->name} approved.");
    }

    public function reject(Request $request, OrganizerProfile $organizer)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $organizer->update(['status' => 'rejected', 'review_reason' => $data['reason'], 'reviewed_at' => now()]);
        $this->notify($organizer, false);

        return redirect()->route('admin.organizers.index')->with('flash_success', "{$organizer->user?->name} rejected — they can re-apply.");
    }

    /** Email the applicant (non-fatal — works once SMTP is configured). */
    private function notify(OrganizerProfile $organizer, bool $approved): void
    {
        $email = $organizer->user?->email;
        if (! $email) {
            return;
        }
        try {
            Mail::to($email)->send(new OrganizerApplicationMail($organizer, $approved));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
