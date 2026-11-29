<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Mail\ContactMessageMail;
use App\Models\ContactMessage;
use App\Models\Setting;
use App\Support\Mailer;
use App\Support\PlatformAlert;
use App\Support\SeoManager;
use App\Support\Url;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ContactController extends Controller
{
    public const CATEGORIES = [
        ['value' => 'support', 'label' => 'Support'],
        ['value' => 'sales', 'label' => 'Sales'],
        ['value' => 'enquiry', 'label' => 'General enquiry'],
    ];

    /** Public contact page (server-rendered SEO). */
    public function show()
    {
        app(SeoManager::class)
            ->title('Contact us')
            ->description('Get in touch with the DropRSVP team — support, sales or a general enquiry.')
            ->canonical(Url::global('contact'))
            ->breadcrumb([
                ['name' => 'Home', 'url' => Url::to()],
                ['name' => 'Contact us', 'url' => Url::to('contact')],
            ])
            // The form itself can't be server-rendered usefully, but the page
            // must not reach a crawler as an empty body: say what it is and what
            // can be asked for, and link on to the help centre.
            ->crawlable(
                '<h1>Contact us</h1>'
                .'<p>Get in touch with the DropRSVP team — support, sales or a general enquiry.</p>'
                .'<p>Looking for a quick answer? Try the '
                .'<a href="'.e(Url::path('help')).'">help center</a>.</p>'
            );

        return inertia('public/contact', [
            'categories' => self::CATEGORIES,
            'seo' => ['title' => 'Contact us'],
        ]);
    }

    public function store(Request $request)
    {
        // Honeypot: a hidden field genuine users never see/fill. If a bot filled
        // it, feign success without storing or emailing anything.
        if (filled($request->input('website'))) {
            return back(303)->with('success', "Thanks — your message has been sent. We'll be in touch soon.");
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:180'],
            'phone' => ['required', 'string', 'max:40'],
            'category' => ['required', 'in:support,sales,enquiry'],
            'message' => ['required', 'string', 'max:5000'],
        ]);

        $message = ContactMessage::create($data);

        // In the admins' bell too, linking to the inbox (Platform admin →
        // Contact messages) — the email alone left people asking where the
        // messages went.
        PlatformAlert::bell('contact', 'New contact message from '.$data['name'], Str::limit($data['message'], 140), '/admin/contact?status=open');

        // Notify the support inbox. Non-fatal: the message is always stored, so a
        // missing/misconfigured mailer never blocks the visitor. Set support_email
        // (Admin → Settings) + real MAIL_* creds to deliver for real.
        $to = Setting::get('support_email') ?: config('mail.from.address');
        if ($to) {
            Mailer::defer($to, new ContactMessageMail($message));
        }

        return back(303)->with('success', "Thanks — your message has been sent. We'll be in touch soon.");
    }
}
