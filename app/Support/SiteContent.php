<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Superadmin-editable site content — the toggleable landing sections and the
 * footer. Stored as JSON settings, merged over sensible defaults.
 */
class SiteContent
{
    /** Landing sections (each admin-toggleable) merged over defaults. */
    public static function landing(): array
    {
        // Read once per request (the home page asks more than once). On the
        // container, not a static, so a long-lived worker never keeps an old copy.
        if (app()->bound('site.landing.memo')) {
            return app('site.landing.memo');
        }

        $landing = self::buildLanding();
        app()->instance('site.landing.memo', $landing);

        return $landing;
    }

    private static function buildLanding(): array
    {
        $defaults = self::defaultLanding();
        $premadeSeo = $defaults['seo_text'];   // capture before the merge loop mutates it
        $saved = Setting::getArray('landing_sections', []);

        foreach ($defaults as $key => $section) {
            if (isset($saved[$key]) && is_array($saved[$key])) {
                $defaults[$key] = array_replace($section, $saved[$key]);
            }
        }

        // Keep the premade SEO copy visible until the admin writes their own,
        // while always respecting an explicit enable/disable choice.
        $defaults['seo_text'] = self::mergeSeoText($premadeSeo, $saved['seo_text'] ?? []);

        return $defaults;
    }

    /**
     * Merge a saved SEO-text block over its premade default: respect the admin's
     * enable/disable toggle, but fall back to the premade heading/body whenever the
     * admin hasn't supplied their own — so the block never renders empty.
     */
    private static function mergeSeoText(array $premade, array $saved): array
    {
        return [
            'enabled' => array_key_exists('enabled', $saved) ? (bool) $saved['enabled'] : $premade['enabled'],
            'heading' => filled($saved['heading'] ?? null) ? $saved['heading'] : $premade['heading'],
            'body' => filled($saved['body'] ?? null) ? $saved['body'] : $premade['body'],
        ];
    }

    /**
     * Homepage SEO. The landing page itself is premade and not content-editable —
     * the superadmin can only tune its title / description / keywords here.
     */
    /** @param  string|null  $region  null = this request's region; '' = the default alone */
    public static function homeSeo(?string $region = null): array
    {
        $site = config('seo.site_name', 'DropRSVP');

        $defaults = [
            'title' => "{$site} — Discover events near you",
            'description' => "Find events happening near you and get tickets, or host your own on {$site}. Concerts, conferences, food festivals, workshops and community meetups.",
            'keywords' => '',
            // Social share image. Blank = the branded site-wide default
            // (config seo.default_image, /og-default.png).
            'image' => '',
        ];

        // Only non-blank saved values override the defaults (a cleared title still
        // falls back to a sensible default rather than an empty <title>).
        $saved = array_filter(RegionalSettings::get('home_seo', $region), fn ($v) => filled($v));

        return array_replace($defaults, $saved);
    }

    /**
     * The promo slot in the blog's right-hand rail. Blank image = no ad is
     * rendered, so the rail simply closes up. Edited under Admin → Blog.
     *
     * @return array{enabled: bool, title: string, image: string, url: string, caption: string}
     */
    public static function blogAd(): array
    {
        $saved = Setting::getArray('blog_ad', []);

        return [
            'enabled' => (bool) ($saved['enabled'] ?? false),
            'title' => (string) ($saved['title'] ?? 'Advertise with us'),
            'image' => (string) ($saved['image'] ?? ''),
            'url' => (string) ($saved['url'] ?? ''),
            'caption' => (string) ($saved['caption'] ?? ''),
        ];
    }

    /** The served robots.txt — the superadmin's custom text, or a sensible default. */
    public static function robotsTxt(): string
    {
        $saved = Setting::get('robots_txt');

        return filled($saved) ? (string) $saved : self::defaultRobotsTxt();
    }

    /** Default robots.txt — allows the public site, blocks private/admin areas. */
    public static function defaultRobotsTxt(): string
    {
        return implode("\n", [
            'User-agent: *',
            'Allow: /',
            'Disallow: /admin',
            'Disallow: /host',
            'Disallow: /my',
            'Disallow: /settings',
            'Disallow: /dashboard',
            'Disallow: /checkout',
            '',
            'Sitemap: '.url('/sitemap.xml'),
        ])."\n";
    }

    /** Superadmin-editable SEO for the /en-my/all browse page (blank → computed default). */
    public static function discoverSeo(): array
    {
        $saved = array_filter(Setting::getArray('discover_seo', []), fn ($v) => filled($v));

        return array_replace(['title' => '', 'description' => ''], $saved);
    }

    /**
     * SEO for the blog INDEX (/en-my/blog/). Individual posts carry their own
     * per-entry SeoMeta; the listing had nothing editable at all and fell back
     * to a hardcoded title.
     */
    public static function blogSeo(?string $region = null): array
    {
        $saved = array_filter(RegionalSettings::get('blog_seo', $region), fn ($v) => filled($v));

        return array_replace(
            ['title' => '', 'description' => '', 'keywords' => '', 'image' => ''],
            $saved,
        );
    }

    /**
     * The /en-my/all events page — its admin-set hero banner (a fallback lead slide
     * when there are no featured organizer banners) and a foot-of-page SEO text block.
     */
    public static function eventsPage(): array
    {
        $defaults = self::defaultEventsPage();
        $premadeSeo = $defaults['seo_text'];   // capture before the merge loop mutates it
        $saved = Setting::getArray('events_page', []);

        foreach ($defaults as $key => $section) {
            if (isset($saved[$key]) && is_array($saved[$key])) {
                $defaults[$key] = array_replace($section, $saved[$key]);
            }
        }

        $defaults['seo_text'] = self::mergeSeoText($premadeSeo, $saved['seo_text'] ?? []);

        return $defaults;
    }

    public static function defaultEventsPage(): array
    {
        return [
            // A promotional banner shown at the very top of the events page. Featured
            // organizer banners (events with a banner_image) slide in alongside it.
            'hero' => [
                'enabled' => true,
                'heading' => 'Discover the best events near you',
                'subheading' => 'Concerts, festivals, workshops and meetups happening across Malaysia.',
                'image' => '',
                'cta_label' => '',
                'cta_url' => '',
                'align' => 'left',
            ],
            // A keyword-friendly text block below the event grid (collapsed to a
            // teaser). Shown with premade copy out of the box; the admin can edit or
            // hide it from Admin → Events page → SEO text block.
            'seo_text' => [
                'enabled' => true,
                'heading' => 'Events & things to do in Malaysia',
                'body' => self::eventsSeoBody(),
            ],
        ];
    }

    /** Premade, keyword-friendly copy for the events page's SEO text block. */
    private static function eventsSeoBody(): string
    {
        return implode("\n", [
            '<p>Looking for things to do in Malaysia? Explore upcoming events on DropRSVP — concerts, festivals, workshops, conferences, sports, nightlife, food fairs and community meetups, all in one place.</p>',
            '<p>Filter by city to find events in Kuala Lumpur, Petaling Jaya, Penang, Johor Bahru, Ipoh and more, or narrow your search by category to match your interests. Every listing shows the date, venue, ticket price and how many people are going, so you can decide fast.</p>',
            '<p>Found something you like? Grab your ticket in seconds and receive a secure QR pass that gets you straight through the door. Your tickets live in your DropRSVP account, ready whenever the event begins.</p>',
            "<p>Organizers add new events every day, so check back often to see what's happening near you.</p>",
        ]);
    }

    /**
     * Footer content as a Puck-shaped document (cached — shared on every page).
     * Rendered by a plain (no-Puck) renderer on the public side; authored via a
     * Puck editor in the admin.
     */
    public static function footer(): array
    {
        // Bumped to v4 when the social links prop was added (v3 = legal-row / copyright / background).
        return Cache::rememberForever('site.footer_v4', function () {
            $saved = Setting::getArray('footer', []);

            if (empty($saved['content'])) {
                return self::defaultFooter();
            }

            // Backfill any Footer props added after this footer was last saved (legal
            // links, copyright, support email, background) so the editor shows the
            // current defaults instead of blanks the admin would accidentally erase.
            $defaults = self::defaultFooter()['content'][0]['props'] ?? [];
            foreach ($saved['content'] as $i => $block) {
                if (($block['type'] ?? null) === 'Footer') {
                    $saved['content'][$i]['props'] = array_merge($defaults, $block['props'] ?? []);
                }
            }

            return $saved;
        });
    }

    public static function forgetFooter(): void
    {
        Cache::forget('site.footer_v4');
    }

    /**
     * Brand logos + per-surface sizing (superadmin-editable, cached — shared on
     * every page). Empty logo values fall back to the shipped defaults.
     */
    public static function branding(): array
    {
        return Cache::rememberForever('site.branding', function () {
            $defaults = self::defaultBranding();
            $saved = array_filter(Setting::getArray('branding', []), fn ($v) => $v !== null && $v !== '');

            return array_replace($defaults, $saved);
        });
    }

    public static function forgetBranding(): void
    {
        Cache::forget('site.branding');
    }

    /**
     * The site-wide announcement (a promo/ads banner or first-load modal),
     * superadmin-editable under Admin → Settings. Shared on every page; the client
     * dismisses it by `version` so an edited announcement re-shows.
     *
     * @return array{active: bool, style: string, level: string, title: string, body: string, cta_label: string, cta_url: string, version: int}
     */
    public static function announcement(): array
    {
        return Cache::rememberForever('site.announcement', function () {
            $saved = Setting::getArray('announcement', []);
            $style = $saved['style'] ?? 'banner';
            $level = $saved['level'] ?? 'info';

            return [
                'active' => (bool) ($saved['active'] ?? false),
                'style' => in_array($style, ['banner', 'modal'], true) ? $style : 'banner',
                'level' => in_array($level, ['info', 'success', 'warning'], true) ? $level : 'info',
                'title' => (string) ($saved['title'] ?? ''),
                'body' => (string) ($saved['body'] ?? ''),
                'cta_label' => (string) ($saved['cta_label'] ?? ''),
                'cta_url' => (string) ($saved['cta_url'] ?? ''),
                'version' => (int) ($saved['version'] ?? 1),
            ];
        });
    }

    public static function forgetAnnouncement(): void
    {
        Cache::forget('site.announcement');
    }

    public static function defaultBranding(): array
    {
        return [
            'logo_full' => '/logo-full.png',   // horizontal wordmark
            'logo_mark' => '/logo-mark.png',   // square mark / favicon
            'header_height' => 44,             // public site header (px)
            'sidebar_height' => 40,            // dashboard sidebar (px)
            'footer_height' => 36,             // footer brand (px)
            'auth_height' => 32,               // auth + checkout pages (px)
            'invert_dark' => true,             // monochrome-dark logo → invert on dark bg
        ];
    }

    public static function defaultLanding(): array
    {
        return [
            'hero' => [
                'style' => 'classic',   // classic (the built-in hero) | banners (image carousel)
                'autoplay' => true,
                'interval' => 5,         // seconds between banner slides
                'banners' => [],         // [{image, heading, subheading, cta_label, cta_url}]
            ],
            'organizer' => [
                'enabled' => true, // replaces the old always-on host CTA band
                'heading' => 'Hosting an event?',
                'body' => 'Create your event, sell tickets, manage seating and check guests in — all from one place. No setup fees.',
                'cta_label' => 'Create an event',
                'cta_url' => '/get-started',
                'image' => '',
            ],
            'event_time' => [
                'enabled' => true,
                'heading' => 'Find events by when',
                'items' => [
                    ['label' => 'Today', 'value' => 'today'],
                    ['label' => 'This weekend', 'value' => 'weekend'],
                    ['label' => 'This week', 'value' => 'week'],
                    ['label' => 'This month', 'value' => 'month'],
                ],
            ],
            'nearby_cities' => [
                'enabled' => true,
                'heading' => 'Popular near you',
                // City names must match the canonical Cities list so their slugs resolve.
                'cities' => ['Kuala Lumpur', 'Petaling Jaya', 'Shah Alam', 'George Town', 'Johor Bahru', 'Ipoh'],
            ],
            // "Happening soon": the next events, in a grid the admin sizes.
            'featured_events' => [
                'enabled' => true,
                'heading' => 'Happening soon',
                'subheading' => 'Hand-picked events worth showing up for.',
                'columns' => 3,   // per row on a wide screen: 2–6
                'rows' => 1,      // 1–4; events shown = columns × rows
            ],
            'featured_organizers' => [
                'enabled' => true,
                'heading' => 'Featured organizers',
                'subheading' => 'The people behind the events you love.',
            ],
            // Latest blog posts, shown just above the contact section.
            'blog' => [
                'enabled' => true,
                'heading' => 'From the blog',
                'subheading' => 'Guides, tips and stories for hosts and event-goers.',
                'cta_label' => 'See all posts',
            ],
            'contact' => [
                'enabled' => true,
                'heading' => 'Get in touch',
                'subheading' => 'Questions about tickets, your events, or working with us? Send a message and the right team will get back to you.',
            ],
            // Illustration showcase (the "gatherings" + "how it works" bands). Toggle
            // off to hide both — e.g. in favour of the SEO text block below.
            'showcase' => [
                'enabled' => true,
            ],
            // An SEO-friendly text block near the foot of the page (collapsed to a
            // teaser with "Read more"). Shown with premade copy out of the box; the
            // admin can edit or hide it from Admin → Landing → SEO text block.
            'seo_text' => [
                'enabled' => true,
                'heading' => 'Discover & host events across Malaysia',
                'body' => self::landingSeoBody(),
            ],
        ];
    }

    /** Premade, keyword-friendly copy for the home page's SEO text block. */
    private static function landingSeoBody(): string
    {
        return implode("\n", [
            "<p>DropRSVP is Malaysia's home for discovering and hosting events. From live concerts and music festivals to workshops, conferences, food fairs and community meetups, you'll always find something happening near you — in Kuala Lumpur, Petaling Jaya, Penang, Johor Bahru, Ipoh and beyond.</p>",
            '<p>Browse events by city or category, compare ticket prices, and check out in seconds with a secure QR pass that&rsquo;s ready at the door — no queues and no printing. Every ticket is saved to your account, so getting in is as easy as showing your phone.</p>',
            '<p>Running your own event? Create a listing in minutes, sell tickets online, manage reserved seating or table layouts, and check guests in with a quick QR scan. Track sales and attendance in real time and get paid straight to your bank — all from one simple dashboard.</p>',
            "<p>Whether you're after something to do this weekend or launching your next big night out, DropRSVP makes discovering, booking and hosting events across Malaysia effortless.</p>",
        ]);
    }

    /** Default footer as a Puck document (a single Footer block). */
    public static function defaultFooter(): array
    {
        return [
            'root' => (object) [],
            'content' => [[
                'type' => 'Footer',
                'props' => [
                    'id' => 'footer',
                    'tagline' => 'Find your people, fill your events. Discovery, ticketing, seating and QR check-in — all in one place.',
                    'ctaLabel' => 'Create an event',
                    'ctaUrl' => '/get-started',
                    'columns' => [
                        ['title' => 'Discover', 'links' => [
                            ['label' => 'Browse events', 'url' => Url::path('all')],
                            ['label' => 'Blog', 'url' => '/blog'],
                            ['label' => 'Help center', 'url' => '/help'],
                        ]],
                        ['title' => 'For hosts', 'links' => [
                            ['label' => 'Create an event', 'url' => '/get-started'],
                            ['label' => 'My tickets', 'url' => '/my/tickets'],
                            ['label' => 'Log in', 'url' => '/login'],
                        ]],
                    ],
                    'supportEmail' => 'support@droprsvp.com',
                    'socials' => [],
                    'background' => 'muted',
                    'legalLinks' => [
                        ['label' => 'Contact', 'url' => '/contact'],
                        ['label' => 'Privacy Policy', 'url' => '/privacy-policy'],
                        ['label' => 'Terms & Conditions', 'url' => '/terms'],
                    ],
                    'copyright' => '© {year} DropRSVP. All rights reserved.',
                ],
            ]],
        ];
    }
}
