<?php

use App\Http\Controllers\AboutYouController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\Admin\AnalyticsController as AdminAnalyticsController;
use App\Http\Controllers\Admin\ArchiveController;
use App\Http\Controllers\Admin\BroadcastController;
use App\Http\Controllers\Admin\ChatModerationController;
use App\Http\Controllers\Admin\CmsCategoryController;
use App\Http\Controllers\Admin\CmsPageController;
use App\Http\Controllers\Admin\CmsPostController;
use App\Http\Controllers\Admin\ContactController as AdminContactController;
use App\Http\Controllers\Admin\EdmAudienceController;
use App\Http\Controllers\Admin\EdmAutomationController;
use App\Http\Controllers\Admin\EdmCampaignController;
use App\Http\Controllers\Admin\EdmDashboardController;
use App\Http\Controllers\Admin\EdmDeliverabilityController;
use App\Http\Controllers\Admin\EdmOrganizerController;
use App\Http\Controllers\Admin\EdmTemplateController;
use App\Http\Controllers\Admin\EventCategoryController;
use App\Http\Controllers\Admin\EventsController as AdminEventsController;
use App\Http\Controllers\Admin\EventSeoController;
use App\Http\Controllers\Admin\FinanceController;
use App\Http\Controllers\Admin\HelpController as AdminHelpController;
use App\Http\Controllers\Admin\LegalController as AdminLegalController;
use App\Http\Controllers\Admin\MediaController;
use App\Http\Controllers\Admin\MenuController;
use App\Http\Controllers\Admin\OrganizerController as AdminOrganizerController;
use App\Http\Controllers\Admin\OrganizerFeeController;
use App\Http\Controllers\Admin\OverviewController as AdminOverviewController;
use App\Http\Controllers\Admin\PaymentTestController;
use App\Http\Controllers\Admin\PayoutController as AdminPayoutController;
use App\Http\Controllers\Admin\SettingsController as AdminSettingsController;
use App\Http\Controllers\Admin\SiteController as AdminSiteController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\Auth\OrganizerSignupController;
use App\Http\Controllers\Auth\SetPasswordController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\Chat\ChatController;
use App\Http\Controllers\Chat\ChatMediaController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EdmTrackingController;
use App\Http\Controllers\FollowController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Host\AnalyticsController;
use App\Http\Controllers\Host\AttendanceController;
use App\Http\Controllers\Host\AttendeeController;
use App\Http\Controllers\Host\CheckInController;
use App\Http\Controllers\Host\CustomerController;
use App\Http\Controllers\Host\DiscountController;
use App\Http\Controllers\Host\Edm as HostEdm;
use App\Http\Controllers\Host\EventController;
use App\Http\Controllers\Host\EventPhotoController;
use App\Http\Controllers\Host\InvoiceController;
use App\Http\Controllers\Host\OrderController;
use App\Http\Controllers\Host\OrganizerApplicationController;
use App\Http\Controllers\Host\PayoutController;
use App\Http\Controllers\Host\PromotionController;
use App\Http\Controllers\Host\RefundController;
use App\Http\Controllers\Host\SeatingController;
use App\Http\Controllers\Host\SeatTemplateController;
use App\Http\Controllers\Host\TeamController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Public\BlogController;
use App\Http\Controllers\Public\ContactController;
use App\Http\Controllers\Public\DiscoverController;
use App\Http\Controllers\Public\EventCommentController;
use App\Http\Controllers\Public\EventController as PublicEventController;
use App\Http\Controllers\Public\EventReviewController;
use App\Http\Controllers\Public\HelpController;
use App\Http\Controllers\Public\OrganizerController;
use App\Http\Controllers\Public\PageController as PublicPageController;
use App\Http\Controllers\Public\SearchController;
use App\Http\Controllers\Public\WaitlistController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\RegionController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\WebhookController;
use App\Http\Middleware\ChatIpGuard;
use App\Http\Middleware\EnsureAboutYou;
use App\Http\Middleware\EnsureOrganizerApproved;
use App\Http\Middleware\EnsureOrganizerEdm;
use App\Http\Middleware\EnsureSectionAccess;
use App\Http\Middleware\SetRegion;
use App\Support\Regions;
use App\Support\SiteContent;
use App\Support\Url;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Everything lives under a region prefix (/en-my, /en-sg, …; Admin → Settings
// → Regions). The bare root sends a visitor to the region they last browsed,
// else their browser's country, else the default region.
Route::get('/', fn (Request $request) => redirect(Url::in(Regions::preferred($request)['code'])))->name('home');

// Global search autocomplete suggestions (JSON).
Route::get('search/suggest', [SearchController::class, 'suggest'])->middleware('throttle:suggest')->name('search.suggest');

// ---------------------------------------------------------------------------
// Public, indexable pages. Every one of them lives under the /en-my locale
// prefix and is served at a trailing-slash URL (Apache redirects to that form —
// see public/.htaccess); App\Support\Url builds the same string for canonicals,
// the sitemap and in-app links. Order matters: the literal paths are declared
// before the {city} catch-alls so "blog"/"help"/"contact" win over a city slug.
// ---------------------------------------------------------------------------
Route::prefix('{region}')->where(['region' => Regions::PATTERN])->middleware(SetRegion::class)->group(function () {
    // Locale home = the marketing landing. Browse/discovery lives one level
    // deeper: /en-my/all/, /en-my/{city}/, /en-my/{city}/{category}/.
    Route::get('/', [HomeController::class, 'index'])->name('home.locale');

    // Event page + its calendar file.
    Route::get('e/{event}', [PublicEventController::class, 'show'])->name('events.show');
    Route::get('e/{event}/calendar.ics', [CalendarController::class, 'event'])->name('events.ics');

    // Public organizer profile (all their events + follow) — pretty slug URL.
    Route::get('o/{organizer:slug}', [OrganizerController::class, 'show'])->name('organizers.show');
    // Load-more feed for the discussion wall (public read, paginated).
    Route::get('o/{organizer:slug}/discussion', [OrganizerController::class, 'discussionFeed'])->name('organizers.discussion.feed');

    // Public blog (SEO).
    Route::get('blog', [BlogController::class, 'index'])->name('blog.index');
    Route::get('blog/{post:slug}', [BlogController::class, 'show'])->name('blog.show');

    // Public help center (SEO).
    Route::get('help', [HelpController::class, 'index'])->name('help.index');
    Route::get('help/{article}', [HelpController::class, 'show'])->name('help.show');

    // Public contact form.
    Route::get('contact', [ContactController::class, 'show'])->name('contact.show');
    Route::post('contact', [ContactController::class, 'store'])->middleware('throttle:posting')->name('contact.store');

    // Discovery — and, for a single unrecognised segment, CMS pages: the
    // controller resolves city → category → published CMS page → 404, so
    // /en-my/terms/ reaches the Terms page without a second catch-all route.
    Route::get('{city}', [DiscoverController::class, 'index'])->name('discover.city');
    Route::get('{city}/{category}', [DiscoverController::class, 'index'])->name('discover.city.category');
});

// ---- Legacy URLs → 301 to the canonical locale form -----------------------
// These were live and are linked from the wild, so they redirect rather than
// 404. Destinations are absolute on purpose: a relative one is normalised by
// url()->to(), which strips the trailing slash and would cost a second hop.
Route::get('events', [DiscoverController::class, 'legacyRedirect'])->name('events.browse');
Route::get('blog', fn () => redirect(Url::to('blog'), 301));
Route::get('help', fn () => redirect(Url::to('help'), 301));
Route::get('contact', fn () => redirect(Url::to('contact'), 301));
Route::get('e/{event}', fn (string $event) => redirect(Url::to('e', $event), 301))->name('events.show.legacy');
Route::get('blog/{post}', fn (string $post) => redirect(Url::to('blog', $post), 301));
Route::get('help/{article}', fn (string $article) => redirect(Url::to('help', $article), 301));
Route::get('o/{organizer}', fn (string $organizer) => redirect(Url::to('o', $organizer), 301));

// Links inside campaign emails (EDM). Public, token-only, noindex. Kept off the
// /en-my/ locale prefix: they are not pages of the site, and the trailing-slash
// rule in .htaccess is scoped to /en-my/ so it never redirects them.
Route::prefix('m')->name('edm.')->group(function () {
    Route::get('o/{token}.gif', [EdmTrackingController::class, 'open'])->name('open');
    Route::get('c/{token}/{link}', [EdmTrackingController::class, 'click'])->whereNumber('link')->name('click');
    Route::get('v/{token}', [EdmTrackingController::class, 'view'])->name('view');
    Route::get('u/{token}', [EdmTrackingController::class, 'confirm'])->name('unsubscribe');
    Route::post('u/{token}', [EdmTrackingController::class, 'unsubscribe'])->middleware('throttle:60,1')->name('unsubscribe.confirm');
    Route::get('s/{token}', [EdmTrackingController::class, 'confirmSubscribe'])->name('subscribe');
    Route::post('s/{token}', [EdmTrackingController::class, 'subscribe'])->middleware('throttle:60,1')->name('subscribe.confirm');
});

// SEO plumbing.
Route::get('sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
// The same index under the name Yoast uses, so a link or a Search Console
// submission copied from a WordPress habit lands somewhere real.
Route::get('sitemap_index.xml', [SitemapController::class, 'index']);
// One sub-sitemap per content type: event-sitemap.xml, post-sitemap.xml, and so
// on. The controller rejects anything not in its own list.
Route::get('{section}-sitemap.xml', [SitemapController::class, 'section'])
    ->where('section', '[a-z]+')
    ->name('sitemap.section');
Route::get('robots.txt', function () {
    return response(SiteContent::robotsTxt(), 200)
        ->header('Content-Type', 'text/plain');
})->name('robots');

// Checkout (guest-friendly). `checkout/return` is declared before `checkout/{order}`
// so the literal path wins over the {order} binding.
Route::post('e/{event}/checkout', [CheckoutController::class, 'start'])->middleware('throttle:checkout')->name('checkout.start');
Route::post('e/{event}/waitlist', [WaitlistController::class, 'join'])->middleware('throttle:posting')->name('events.waitlist.join');
Route::get('checkout/return', [CheckoutController::class, 'return'])->name('checkout.return');
Route::get('checkout/{order}', [CheckoutController::class, 'show'])->name('checkout.show');
// "Already have an account?" from the checkout page — parks the return URL and
// hands off to the normal login screen.
Route::get('checkout/{order}/login', [CheckoutController::class, 'login'])->name('checkout.login');
Route::post('checkout/{order}/code', [CheckoutController::class, 'applyCode'])->middleware('throttle:checkout')->name('checkout.code');
Route::delete('checkout/{order}/code', [CheckoutController::class, 'removeCode'])->middleware('throttle:checkout')->name('checkout.code.remove');
Route::post('checkout/{order}/pay', [CheckoutController::class, 'pay'])->middleware('throttle:checkout')->name('checkout.pay');
Route::get('checkout/{order}/fake-pay', [CheckoutController::class, 'fake'])->name('checkout.fake');
Route::get('orders/{order}', [CheckoutController::class, 'confirmation'])->name('checkout.confirmation');
// The confirmation page reporting its sale to GA (claim, then ack). See GoogleAnalytics.
Route::post('orders/{order}/analytics/claim', [CheckoutController::class, 'analyticsClaim'])->middleware('throttle:30,1')->name('checkout.analytics.claim');
Route::post('orders/{order}/analytics/ack', [CheckoutController::class, 'analyticsAck'])->middleware('throttle:30,1')->name('checkout.analytics.ack');
Route::post('webhooks/chip', [WebhookController::class, 'chip'])->name('webhooks.chip');
Route::post('webhooks/airwallex', [WebhookController::class, 'airwallex'])->name('webhooks.airwallex');
Route::post('webhooks/airwallex/sandbox', [WebhookController::class, 'airwallex'])->defaults('env', 'sandbox')->name('webhooks.airwallex.sandbox');
Route::post('webhooks/chip-send', [WebhookController::class, 'chipSend'])->name('webhooks.chip-send');
Route::post('webhooks/promotions', [WebhookController::class, 'promotions'])->name('promotions.webhook');
Route::post('webhooks/edm-credits', [WebhookController::class, 'edmCredits'])->name('edm-credits.webhook');
Route::post('webhooks/subscriptions', [WebhookController::class, 'subscriptions'])->name('subscriptions.webhook');

// Public ticket pass (the qr_token in the URL is the credential).
Route::get('tickets/{ticket}', [TicketController::class, 'show'])->name('tickets.show');

// Organizer sign-up (email → code → name), guests only.
Route::middleware('guest')->group(function () {
    // "Sign up" lands here: pick attendee (→ register) or vendor (→ get-started).
    Route::inertia('signup', 'auth/choose')->name('signup');

    Route::get('get-started', [OrganizerSignupController::class, 'start'])->name('organizer.start');
    Route::post('get-started/code', [OrganizerSignupController::class, 'sendCode'])->middleware('throttle:otp')->name('organizer.code');
    Route::post('get-started/verify', [OrganizerSignupController::class, 'verifyCode'])->middleware('throttle:otp')->name('organizer.verify');
    Route::post('get-started/complete', [OrganizerSignupController::class, 'complete'])->middleware('throttle:posting')->name('organizer.complete');

    // "Continue with Google" (OAuth 2.0).
    // Throttled like the other sign-in entry points: the callback creates
    // accounts, so it shouldn't be an unmetered endpoint.
    Route::get('auth/google/redirect', [GoogleController::class, 'redirect'])->middleware('throttle:oauth')->name('google.redirect');
    Route::get('auth/google/callback', [GoogleController::class, 'callback'])->middleware('throttle:oauth')->name('google.callback');
});

// First-login password setup for auto-created guest buyer accounts.
Route::middleware('auth')->group(function () {
    Route::get('set-password', [SetPasswordController::class, 'show'])->name('password.set');
    Route::post('set-password', [SetPasswordController::class, 'update'])->name('password.set.save');

    // Leave a superadmin "view as" session. Lives outside the admin group on
    // purpose: the request is authenticated as the impersonated user, who has
    // no admin access, so an admin-gated route would strand them.
    Route::post('stop-impersonating', [ImpersonationController::class, 'stop'])->name('impersonate.stop');

    // Pick a region from the dashboard / panels (pages with no region in the URL).
    Route::post('region', [RegionController::class, 'remember'])->name('region.remember');

    // In-app notifications (bell inbox) — available to any signed-in user.
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifications/read', [NotificationController::class, 'markAllRead'])->name('notifications.read');
    Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead'])->whereNumber('notification')->name('notifications.read-one');
});

Route::middleware(['auth', 'verified', EnsureAboutYou::class])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Required "about you" profile for consumer accounts.
    Route::get('profile/about-you', [AboutYouController::class, 'edit'])->name('profile.about-you');
    Route::post('profile/about-you', [AboutYouController::class, 'update'])->name('profile.about-you.save');

    // Post-signup onboarding (skippable).
    Route::get('host/welcome', [OrganizerSignupController::class, 'welcome'])->name('organizer.welcome');
    Route::post('host/welcome', [OrganizerSignupController::class, 'saveOnboarding'])->name('organizer.onboarding');

    // Upgrade a signed-in free account to a vendor (organizer).
    Route::post('become-a-vendor', [OrganizerSignupController::class, 'becomeVendor'])->middleware('throttle:posting')->name('organizer.become');

    // Organizer application (submit business details → wait for approval). Role-gated
    // but NOT approval-gated, so applicants can reach them.
    Route::middleware('role:organizer|superadmin')->group(function () {
        Route::get('host/apply', [OrganizerApplicationController::class, 'show'])->name('host.apply');
        Route::post('host/apply', [OrganizerApplicationController::class, 'submit'])->name('host.apply.submit');
        Route::get('host/pending', [OrganizerApplicationController::class, 'pending'])->name('host.pending');
    });

    // Image uploads (event covers, CMS media) — any signed-in user.
    Route::post('uploads', [MediaController::class, 'store'])->middleware('throttle:uploads')->name('uploads');

    // The Media Library behind the image pickers. Admins see every image,
    // everyone else only their own uploads (App\Models\Media::visibleTo).
    Route::get('media-library', [MediaController::class, 'index'])->name('media.index');
    Route::patch('media-library/{media}', [MediaController::class, 'update'])->name('media.update');
    Route::delete('media-library/{media}', [MediaController::class, 'destroy'])->name('media.destroy');

    // Premium membership.
    Route::get('premium', [MembershipController::class, 'show'])->name('premium');
    Route::post('premium/subscribe', [MembershipController::class, 'subscribe'])->name('premium.subscribe');
    Route::get('premium/return', [MembershipController::class, 'return'])->name('premium.return');

    // Event discussion — post a question / reply (premium or organizer).
    Route::post('e/{event}/comments', [EventCommentController::class, 'store'])->middleware('throttle:posting')->name('events.comments.store');

    // Event rating + review (attendees only).
    Route::post('e/{event}/reviews', [EventReviewController::class, 'store'])->middleware('throttle:posting')->name('events.reviews.store');

    // Messages: one-to-one chat. Live updates come from the session-free
    // chat/poll route (bootstrap/app.php), not from here.
    Route::middleware(ChatIpGuard::class)->group(function () {
        Route::get('messages', [ChatController::class, 'index'])->name('chat.index');
        Route::get('messages/new/{user}', [ChatController::class, 'start'])->whereNumber('user')->name('chat.start');
        Route::get('messages/{conversation}', [ChatController::class, 'show'])->whereNumber('conversation')->name('chat.show');

        Route::prefix('chat')->name('chat.')->group(function () {
            Route::get('token', [ChatController::class, 'token'])->name('token');
            Route::get('search', [ChatController::class, 'search'])->middleware('throttle:60,1')->name('search');
            Route::get('announcements', [ChatController::class, 'announcements'])->name('announcements');
            Route::post('messages', [ChatController::class, 'send'])->middleware('throttle:60,1')->name('send');
            Route::delete('messages/{message}', [ChatController::class, 'unsend'])->whereNumber('message')->name('unsend');
            Route::get('media/{message}/{variant}', ChatMediaController::class)->whereNumber('message')->whereIn('variant', ['thumb', 'full'])->name('media');
            Route::get('conversations/{conversation}', [ChatController::class, 'conversation'])->whereNumber('conversation')->name('conversation');
            Route::get('conversations/{conversation}/older', [ChatController::class, 'older'])->whereNumber('conversation')->name('older');
            Route::post('conversations/{conversation}/read', [ChatController::class, 'read'])->whereNumber('conversation')->name('read');
            Route::post('conversations/{conversation}/typing', [ChatController::class, 'typing'])->whereNumber('conversation')->middleware('throttle:40,1')->name('typing');
            Route::post('conversations/{conversation}/accept', [ChatController::class, 'accept'])->whereNumber('conversation')->name('accept');
            Route::post('conversations/{conversation}/decline', [ChatController::class, 'decline'])->whereNumber('conversation')->name('decline');
            Route::post('conversations/{conversation}/hide', [ChatController::class, 'hide'])->whereNumber('conversation')->name('hide');
            Route::post('users/{user}/block', [ChatController::class, 'block'])->whereNumber('user')->name('block');
            Route::delete('users/{user}/block', [ChatController::class, 'unblock'])->whereNumber('user')->name('unblock');
            Route::post('reports', [ChatController::class, 'report'])->middleware('throttle:10,1')->name('report');
        });
    });

    // Follow organizers + the following feed.
    Route::post('organizers/{organizer}/follow', [FollowController::class, 'toggle'])->middleware('throttle:posting')->name('organizers.follow');
    Route::post('o/{organizer:slug}/discussion', [OrganizerController::class, 'discuss'])->middleware('throttle:posting')->name('organizers.discuss');
    Route::get('following', [FollowController::class, 'index'])->name('following');

    // Buyer account — purchase history + re-download/re-send tickets + invoices.
    Route::get('my/tickets', [AccountController::class, 'tickets'])->name('account.tickets');
    Route::get('my/invoices', [AccountController::class, 'invoices'])->name('account.invoices');
    Route::post('my/orders/{order}/resend', [AccountController::class, 'resend'])->middleware('throttle:posting')->name('account.orders.resend');
    Route::post('my/orders/{order}/cancel', [AccountController::class, 'cancel'])->middleware('throttle:posting')->name('account.orders.cancel');
    Route::post('my/tickets/{ticket}/transfer', [AccountController::class, 'transferTicket'])->middleware('throttle:posting')->name('account.tickets.transfer');
    Route::post('my/orders/{order}/refund-request', [AccountController::class, 'requestRefund'])->middleware('throttle:posting')->name('account.orders.refund-request');
    Route::get('my/orders/{order}/receipt', [ReceiptController::class, 'order'])->name('account.orders.receipt');
    Route::get('my/orders/{order}/receipt/pdf', [ReceiptController::class, 'orderPdf'])->name('account.orders.receipt.pdf');
    Route::get('my/payouts/{payout}/receipt', [ReceiptController::class, 'payout'])->name('account.payouts.receipt');
    Route::get('my/payouts/{payout}/receipt/pdf', [ReceiptController::class, 'payoutPdf'])->name('account.payouts.receipt.pdf');

    // Host panel — manage your events, ticket types and sessions.
    // Hard-gated to vendors: a free attendee account must upgrade (become a
    // vendor) before it can create or manage events.
    Route::middleware(['role:organizer|superadmin', EnsureOrganizerApproved::class])->prefix('host')->name('host.')->group(function () {
        // Email marketing: the organizer's own campaigns to the people who
        // joined their events and opted in. Same engine and builder as
        // DropRSVP's (see Host\Edm), behind the rules a superadmin sets.
        Route::prefix('edm')->name('edm.')->middleware(EnsureOrganizerEdm::class)->group(function () {
            Route::get('/', [HostEdm\WorkspaceController::class, 'overview'])->name('overview');

            Route::get('campaigns', [HostEdm\CampaignController::class, 'index'])->name('campaigns.index');
            Route::post('campaigns', [HostEdm\CampaignController::class, 'store'])->name('campaigns.store');
            Route::post('audience-count', [HostEdm\CampaignController::class, 'audienceCount'])->name('audience-count');
            Route::get('campaigns/{campaign}', [HostEdm\CampaignController::class, 'show'])->whereNumber('campaign')->name('campaigns.show');
            Route::put('campaigns/{campaign}', [HostEdm\CampaignController::class, 'update'])->whereNumber('campaign')->name('campaigns.update');
            Route::delete('campaigns/{campaign}', [HostEdm\CampaignController::class, 'destroy'])->whereNumber('campaign')->name('campaigns.destroy');
            Route::get('campaigns/{campaign}/editor', [HostEdm\CampaignController::class, 'editor'])->whereNumber('campaign')->name('campaigns.editor');
            Route::post('campaigns/{campaign}/design', [HostEdm\CampaignController::class, 'saveDesign'])->whereNumber('campaign')->name('campaigns.design');
            Route::get('campaigns/{campaign}/preview', [HostEdm\CampaignController::class, 'preview'])->whereNumber('campaign')->name('campaigns.preview');
            Route::post('campaigns/{campaign}/test', [HostEdm\CampaignController::class, 'test'])->whereNumber('campaign')->middleware('throttle:10,1')->name('campaigns.test');
            Route::post('campaigns/{campaign}/send', [HostEdm\CampaignController::class, 'send'])->whereNumber('campaign')->name('campaigns.send');
            Route::post('campaigns/{campaign}/schedule', [HostEdm\CampaignController::class, 'schedule'])->whereNumber('campaign')->name('campaigns.schedule');
            Route::post('campaigns/{campaign}/unschedule', [HostEdm\CampaignController::class, 'unschedule'])->whereNumber('campaign')->name('campaigns.unschedule');
            Route::post('campaigns/{campaign}/pause', [HostEdm\CampaignController::class, 'pause'])->whereNumber('campaign')->name('campaigns.pause');
            Route::post('campaigns/{campaign}/resume', [HostEdm\CampaignController::class, 'resume'])->whereNumber('campaign')->name('campaigns.resume');
            Route::post('campaigns/{campaign}/cancel', [HostEdm\CampaignController::class, 'cancel'])->whereNumber('campaign')->name('campaigns.cancel');
            Route::post('campaigns/{campaign}/duplicate', [HostEdm\CampaignController::class, 'duplicate'])->whereNumber('campaign')->name('campaigns.duplicate');

            Route::get('templates', [HostEdm\TemplateController::class, 'index'])->name('templates.index');
            Route::post('templates', [HostEdm\TemplateController::class, 'store'])->name('templates.store');
            Route::post('templates/use', [HostEdm\TemplateController::class, 'use'])->name('templates.use');
            Route::get('templates/starters/{key}/preview', [HostEdm\TemplateController::class, 'starterPreview'])->where('key', '[a-z0-9-]+')->name('templates.starter-preview');
            Route::put('templates/{template}', [HostEdm\TemplateController::class, 'update'])->whereNumber('template')->name('templates.update');
            Route::delete('templates/{template}', [HostEdm\TemplateController::class, 'destroy'])->whereNumber('template')->name('templates.destroy');
            Route::get('templates/{template}/editor', [HostEdm\TemplateController::class, 'editor'])->whereNumber('template')->name('templates.editor');
            Route::post('templates/{template}/design', [HostEdm\TemplateController::class, 'saveDesign'])->whereNumber('template')->name('templates.design');
            Route::get('templates/{template}/preview', [HostEdm\TemplateController::class, 'preview'])->whereNumber('template')->name('templates.preview');
            Route::post('templates/{template}/duplicate', [HostEdm\TemplateController::class, 'duplicate'])->whereNumber('template')->name('templates.duplicate');

            Route::get('subscribers', [HostEdm\SubscriberController::class, 'subscribers'])->name('subscribers');
            Route::get('subscribers/export', [HostEdm\SubscriberController::class, 'export'])->name('subscribers.export');
            Route::post('subscribers/{consent}/unsubscribe', [HostEdm\SubscriberController::class, 'unsubscribe'])->whereNumber('consent')->name('subscribers.unsubscribe');

            // Automations (can be switched off per organizer).
            Route::middleware(EnsureOrganizerEdm::class.':automations')->group(function () {
                Route::get('automations', [HostEdm\AutomationController::class, 'index'])->name('automations.index');
                Route::post('automations', [HostEdm\AutomationController::class, 'store'])->name('automations.store');
                Route::get('automations/{automation}', [HostEdm\AutomationController::class, 'show'])->whereNumber('automation')->name('automations.show');
                Route::put('automations/{automation}', [HostEdm\AutomationController::class, 'update'])->whereNumber('automation')->name('automations.update');
                Route::delete('automations/{automation}', [HostEdm\AutomationController::class, 'destroy'])->whereNumber('automation')->name('automations.destroy');
                Route::post('automations/{automation}/activate', [HostEdm\AutomationController::class, 'activate'])->whereNumber('automation')->name('automations.activate');
                Route::post('automations/{automation}/pause', [HostEdm\AutomationController::class, 'pause'])->whereNumber('automation')->name('automations.pause');
                Route::post('automations/{automation}/steps', [HostEdm\AutomationController::class, 'addStep'])->whereNumber('automation')->name('automations.steps.store');
                Route::put('automations/{automation}/steps/{step}', [HostEdm\AutomationController::class, 'updateStep'])->whereNumber(['automation', 'step'])->name('automations.steps.update');
                Route::delete('automations/{automation}/steps/{step}', [HostEdm\AutomationController::class, 'destroyStep'])->whereNumber(['automation', 'step'])->name('automations.steps.destroy');
                Route::get('automations/{automation}/steps/{step}/editor', [HostEdm\AutomationController::class, 'stepEditor'])->whereNumber(['automation', 'step'])->name('automations.steps.editor');
                Route::post('automations/{automation}/steps/{step}/design', [HostEdm\AutomationController::class, 'saveStepDesign'])->whereNumber(['automation', 'step'])->name('automations.steps.design');
                Route::get('automations/{automation}/steps/{step}/preview', [HostEdm\AutomationController::class, 'stepPreview'])->whereNumber(['automation', 'step'])->name('automations.steps.preview');
                Route::post('automations/{automation}/steps/{step}/test', [HostEdm\AutomationController::class, 'stepTest'])->whereNumber(['automation', 'step'])->middleware('throttle:10,1')->name('automations.steps.test');
            });

            Route::get('credits', [HostEdm\WorkspaceController::class, 'credits'])->name('credits');
            Route::post('credits', [HostEdm\WorkspaceController::class, 'buy'])->middleware('throttle:10,1')->name('credits.buy');
            Route::get('credits/return', [HostEdm\WorkspaceController::class, 'creditsReturn'])->name('credits.return');

            Route::middleware(EnsureOrganizerEdm::class.':domains')->group(function () {
                Route::get('domains', [HostEdm\WorkspaceController::class, 'domains'])->name('domains');
                Route::post('domains', [HostEdm\WorkspaceController::class, 'addDomain'])->middleware('throttle:10,1')->name('domains.store');
                Route::post('domains/{domain}/verify', [HostEdm\WorkspaceController::class, 'verifyDomain'])->whereNumber('domain')->middleware('throttle:20,1')->name('domains.verify');
                Route::delete('domains/{domain}', [HostEdm\WorkspaceController::class, 'removeDomain'])->whereNumber('domain')->name('domains.destroy');
            });
        });

        // Analytics across all the organizer's events (links out to each event's own).
        Route::get('analytics', [AnalyticsController::class, 'index'])->name('analytics');

        Route::get('events', [EventController::class, 'index'])->name('events.index');
        Route::get('events/create', [EventController::class, 'create'])->name('events.create');
        Route::post('events', [EventController::class, 'store'])->name('events.store');
        Route::get('events/{event}/edit', [EventController::class, 'edit'])->name('events.edit');
        Route::put('events/{event}', [EventController::class, 'update'])->name('events.update');
        Route::delete('events/{event}', [EventController::class, 'destroy'])->name('events.destroy');
        Route::post('events/{event}/duplicate', [EventController::class, 'duplicate'])->middleware('throttle:posting')->name('events.duplicate');
        // Appeal an admin cancellation (reason + proof attachments).
        Route::post('events/{event}/reappeal', [EventController::class, 'reappeal'])->name('events.reappeal');

        // Reusable seating templates.
        Route::post('seat-templates', [SeatTemplateController::class, 'store'])->name('seat-templates.store');
        Route::delete('seat-templates/{seatTemplate}', [SeatTemplateController::class, 'destroy'])->name('seat-templates.destroy');

        // Per-event analytics (reach, sales, audience demographics).
        Route::get('events/{event}/analytics', [AnalyticsController::class, 'show'])->name('events.analytics');

        // Promote / boost an event.
        Route::get('events/{event}/promote', [PromotionController::class, 'create'])->name('events.promote');
        Route::post('events/{event}/promote', [PromotionController::class, 'store'])->name('events.promote.store');
        Route::get('events/{event}/promote/return', [PromotionController::class, 'return'])->name('events.promote.return');

        // Door check-in console.
        Route::get('events/{event}/checkin', [CheckInController::class, 'index'])->name('events.checkin');
        Route::post('events/{event}/checkin', [CheckInController::class, 'scan'])->name('events.checkin.scan');

        // Visitor / admission management — list, detail, export + fullscreen scanner.
        Route::get('events/{event}/attendees', [AttendeeController::class, 'index'])->name('events.attendees');
        Route::get('events/{event}/attendees/export', [AttendeeController::class, 'export'])->name('events.attendees.export');
        // Who came on which day (daily check-in), and its exports.
        Route::get('events/{event}/attendance', [AttendanceController::class, 'index'])->name('events.attendance');
        Route::get('events/{event}/attendance/export', [AttendanceController::class, 'export'])->name('events.attendance.export');
        Route::post('events/{event}/attendees/scan', [AttendeeController::class, 'scan'])->name('events.attendees.scan');
        Route::post('events/{event}/attendees/{ticket}/check-in', [AttendeeController::class, 'checkIn'])->whereNumber('ticket')->name('events.attendees.checkin');
        Route::post('events/{event}/attendees/{ticket}/undo', [AttendeeController::class, 'undo'])->whereNumber('ticket')->name('events.attendees.undo');

        // Event photo album (organizer uploads; shown on their public profile).
        Route::get('events/{event}/photos', [EventPhotoController::class, 'index'])->name('events.photos');
        Route::post('events/{event}/photos', [EventPhotoController::class, 'store'])->name('events.photos.store');
        Route::delete('events/{event}/photos/{photo}', [EventPhotoController::class, 'destroy'])->name('events.photos.destroy');

        // Promo / discount codes + their redemption analytics.
        Route::get('events/{event}/discounts', [DiscountController::class, 'index'])->name('events.discounts');
        Route::post('events/{event}/discounts', [DiscountController::class, 'store'])->name('events.discounts.store');
        Route::put('events/{event}/discounts/{discount}', [DiscountController::class, 'update'])->whereNumber('discount')->name('events.discounts.update');
        Route::delete('events/{event}/discounts/{discount}', [DiscountController::class, 'destroy'])->whereNumber('discount')->name('events.discounts.destroy');

        // Waitlist — who's waiting for a sold-out event + invite them back.
        Route::get('events/{event}/waitlist', [App\Http\Controllers\Host\WaitlistController::class, 'index'])->name('events.waitlist');
        Route::post('events/{event}/waitlist/notify-all', [App\Http\Controllers\Host\WaitlistController::class, 'notifyAll'])->name('events.waitlist.notify-all');
        Route::post('events/{event}/waitlist/{entry}/notify', [App\Http\Controllers\Host\WaitlistController::class, 'notify'])->whereNumber('entry')->name('events.waitlist.notify');

        // Orders + refunds.
        Route::get('events/{event}/orders', [OrderController::class, 'index'])->name('events.orders');
        Route::post('events/{event}/orders/{order}/refund', [OrderController::class, 'refund'])->name('events.orders.refund');

        // Organizer money views: invoices (payout + per-event attendee invoices) + finance overview.
        Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('invoices/events/{event}', [InvoiceController::class, 'event'])->name('invoices.event');
        Route::get('invoices/export', [InvoiceController::class, 'exportIndex'])->name('invoices.export');
        Route::get('invoices/events/{event}/export', [InvoiceController::class, 'exportEvent'])->name('invoices.event.export');
        Route::get('finance', [App\Http\Controllers\Host\FinanceController::class, 'index'])->name('finance.index');
        // Everyone who has bought from this organizer, across all their events.
        Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('customers/export', [CustomerController::class, 'export'])->name('customers.export');
        Route::get('customers/detail', [CustomerController::class, 'show'])->name('customers.show');

        // Refund queue — approve/decline buyers' refund requests on the organizer's events.
        Route::get('refunds', [RefundController::class, 'index'])->name('refunds.index');
        Route::post('refunds/{refundRequest}/approve', [RefundController::class, 'approve'])->name('refunds.approve');
        Route::post('refunds/{refundRequest}/decline', [RefundController::class, 'decline'])->name('refunds.decline');

        // Seating & table management.
        Route::get('events/{event}/seating', [SeatingController::class, 'index'])->name('events.seating');
        Route::post('events/{event}/seating/tables', [SeatingController::class, 'saveTables'])->name('events.seating.tables');
        Route::post('events/{event}/seating/assign', [SeatingController::class, 'assign'])->name('events.seating.assign');
        Route::post('events/{event}/seating/auto-assign', [SeatingController::class, 'autoAssign'])->name('events.seating.auto-assign');

        // Team — collaborators who can help manage this account's events.
        Route::get('team', [TeamController::class, 'index'])->name('team.index');
        Route::post('team', [TeamController::class, 'store'])->middleware('throttle:posting')->name('team.store');
        Route::delete('team/{member}', [TeamController::class, 'destroy'])->whereNumber('member')->name('team.destroy');

        // Payouts (the organizer's own balance + requests).
        Route::get('payouts', [PayoutController::class, 'index'])->name('payouts.index');
        Route::post('payouts', [PayoutController::class, 'store'])->name('payouts.request');
        Route::post('payouts/bank', [PayoutController::class, 'bank'])->name('payouts.bank');
        Route::post('payouts/business', [PayoutController::class, 'business'])->name('payouts.business');
    });

    // Headless CMS — superadmin or staff granted the Content section.
    Route::middleware(['role:superadmin|staff', EnsureSectionAccess::class])->prefix('admin/cms')->name('admin.cms.')->group(function () {
        // Content → Media: the whole library, to browse, upload, rename and delete.
        Route::get('media', [MediaController::class, 'page'])->name('media');
        Route::get('pages', [CmsPageController::class, 'index'])->name('pages.index');
        Route::get('pages/create', [CmsPageController::class, 'create'])->name('pages.create');
        Route::post('pages', [CmsPageController::class, 'store'])->name('pages.store');
        Route::get('pages/{page:id}/edit', [CmsPageController::class, 'edit'])->name('pages.edit');
        Route::get('pages/{page:id}/builder', [CmsPageController::class, 'builder'])->name('pages.builder');
        Route::post('pages/{page:id}/builder', [CmsPageController::class, 'saveBuilder'])->name('pages.builder.save');
        Route::get('pages/{page:id}/preview', [CmsPageController::class, 'preview'])->name('pages.preview');
        Route::put('pages/{page:id}', [CmsPageController::class, 'update'])->name('pages.update');
        Route::delete('pages/{page:id}', [CmsPageController::class, 'destroy'])->name('pages.destroy');
        Route::post('pages/{page:id}/versions', [CmsPageController::class, 'addVersion'])->name('pages.versions.store');

        // Navigation menu (what shows in the public site header).
        Route::get('menu', [MenuController::class, 'index'])->name('menu.index');
        Route::post('menu', [MenuController::class, 'store'])->name('menu.store');
        Route::post('menu/reorder', [MenuController::class, 'reorder'])->name('menu.reorder');
        Route::put('menu/{menuItem}', [MenuController::class, 'update'])->name('menu.update');
        Route::delete('menu/{menuItem}', [MenuController::class, 'destroy'])->name('menu.destroy');

        // Help center articles.
        Route::get('help', [AdminHelpController::class, 'index'])->name('help.index');
        Route::get('help/create', [AdminHelpController::class, 'create'])->name('help.create');
        Route::post('help', [AdminHelpController::class, 'store'])->name('help.store');
        Route::get('help/{help:id}/edit', [AdminHelpController::class, 'edit'])->name('help.edit');
        Route::put('help/{help:id}', [AdminHelpController::class, 'update'])->name('help.update');
        Route::delete('help/{help:id}', [AdminHelpController::class, 'destroy'])->name('help.destroy');
        Route::post('help/{help:id}/versions', [AdminHelpController::class, 'addVersion'])->name('help.versions.store');

        Route::get('posts', [CmsPostController::class, 'index'])->name('posts.index');
        Route::get('posts/create', [CmsPostController::class, 'create'])->name('posts.create');
        Route::post('posts', [CmsPostController::class, 'store'])->name('posts.store');
        Route::get('posts/{post:id}/edit', [CmsPostController::class, 'edit'])->name('posts.edit');
        Route::put('posts/{post:id}', [CmsPostController::class, 'update'])->name('posts.update');
        Route::delete('posts/{post:id}', [CmsPostController::class, 'destroy'])->name('posts.destroy');
    });

    // Platform administration — superadmin (full) or staff, gated per section.
    Route::middleware(['role:superadmin|staff', EnsureSectionAccess::class])->prefix('admin')->name('admin.')->group(function () {
        Route::get('overview', [AdminOverviewController::class, 'index'])->name('overview');
        Route::get('analytics', [AdminAnalyticsController::class, 'index'])->name('analytics');
        Route::get('analytics/export', [AdminAnalyticsController::class, 'export'])->name('analytics.export');
        // Abandoned checkouts (before {event}, which would otherwise swallow it).
        Route::get('analytics/abandoned', [AdminAnalyticsController::class, 'abandoned'])->name('analytics.abandoned');
        Route::get('analytics/abandoned/export', [AdminAnalyticsController::class, 'abandonedExport'])->name('analytics.abandoned.export');
        Route::get('analytics/{event}', [AdminAnalyticsController::class, 'show'])->name('analytics.show');
        // Central platform settings (fees, tax, general) — tabbed.
        Route::get('settings', [AdminSettingsController::class, 'index'])->name('settings');
        Route::post('settings', [AdminSettingsController::class, 'update'])->name('settings.save');
        Route::post('settings/regions', [AdminSettingsController::class, 'saveRegions'])->name('settings.regions');
        Route::post('settings/country-rates', [AdminSettingsController::class, 'saveCountryRates'])->name('settings.country-rates');
        Route::post('settings/buyer-notes', [AdminSettingsController::class, 'saveBuyerNotes'])->name('settings.buyer-notes');
        Route::post('settings/airwallex', [AdminSettingsController::class, 'saveAirwallex'])->name('settings.airwallex');
        Route::post('settings/airwallex/test', [AdminSettingsController::class, 'testAirwallex'])->name('settings.airwallex.test');
        // Payment tests: a hidden event that charges a small real amount, to
        // check a gateway end to end. Superadmin only — it moves real money.
        Route::middleware('role:superadmin')->prefix('payment-tests')->name('payment-tests.')->group(function () {
            Route::get('/', [PaymentTestController::class, 'index'])->name('index');
            Route::post('/', [PaymentTestController::class, 'store'])->name('store');
            Route::post('orders/{order}/check', [PaymentTestController::class, 'check'])->name('check');
            Route::post('orders/{order}/refund', [PaymentTestController::class, 'refund'])->name('refund');
            Route::delete('{event}', [PaymentTestController::class, 'destroy'])->name('destroy');
        });
        // The role → section permission matrix (superadmin-only; guarded in the controller).
        Route::post('settings/permissions', [AdminSettingsController::class, 'savePermissions'])->name('settings.permissions');

        // Per-organizer booking-fee overrides (Settings → Payments → per-organizer).
        Route::get('organizer-fees', [OrganizerFeeController::class, 'index'])->name('organizer-fees.index');
        Route::post('organizer-fees/{user}', [OrganizerFeeController::class, 'update'])->name('organizer-fees.update');
        Route::delete('organizer-fees/{user}', [OrganizerFeeController::class, 'destroy'])->name('organizer-fees.destroy');
        // Broadcast an in-app notification to an audience.
        Route::post('broadcast', [BroadcastController::class, 'store'])->name('broadcast');

        // Event categories (used across discovery + event creation).
        Route::get('categories', [EventCategoryController::class, 'index'])->name('categories.index');
        Route::post('categories', [EventCategoryController::class, 'store'])->name('categories.store');
        Route::post('categories/browse-seo', [EventCategoryController::class, 'saveBrowseSeo'])->name('categories.browse-seo');
        Route::post('categories/reorder', [EventCategoryController::class, 'reorder'])->name('categories.reorder');
        Route::put('categories/{category}', [EventCategoryController::class, 'update'])->name('categories.update');
        Route::delete('categories/{category}', [EventCategoryController::class, 'destroy'])->name('categories.destroy');

        // Post (blog) categories — managed on the same tabbed page.
        Route::post('post-categories', [CmsCategoryController::class, 'store'])->name('post-categories.store');
        Route::put('post-categories/{cmsCategory}', [CmsCategoryController::class, 'update'])->name('post-categories.update');
        Route::delete('post-categories/{cmsCategory}', [CmsCategoryController::class, 'destroy'])->name('post-categories.destroy');

        // Per-event SEO manager.
        Route::get('seo/events', [EventSeoController::class, 'index'])->name('seo.events');
        Route::post('seo/templates', [EventSeoController::class, 'saveTemplates'])->name('seo.templates.save');
        Route::get('seo/events/{event}', [EventSeoController::class, 'edit'])->name('seo.events.edit');
        Route::put('seo/events/{event}', [EventSeoController::class, 'update'])->name('seo.events.update');
        Route::get('all-events', [AdminEventsController::class, 'index'])->name('events.index');
        Route::get('all-events/{event}', [AdminEventsController::class, 'show'])->name('events.show');
        Route::post('all-events/{event}/cancel', [AdminEventsController::class, 'cancel'])->name('events.cancel');
        Route::post('all-events/{event}/restore', [AdminEventsController::class, 'restore'])->name('events.restore');
        Route::post('all-events/{event}/dismiss-appeal', [AdminEventsController::class, 'dismissAppeal'])->name('events.dismiss-appeal');
        // Organizer/vendor applications.
        Route::get('organizers', [AdminOrganizerController::class, 'index'])->name('organizers.index');
        Route::get('organizers/{organizer}', [AdminOrganizerController::class, 'show'])->name('organizers.show');
        Route::post('organizers/{organizer}/country', [AdminOrganizerController::class, 'country'])->name('organizers.country');
        Route::post('organizers/{organizer}/approve', [AdminOrganizerController::class, 'approve'])->name('organizers.approve');
        Route::post('organizers/{organizer}/reject', [AdminOrganizerController::class, 'reject'])->name('organizers.reject');

        Route::get('users', [AdminUserController::class, 'index'])->name('users.index');
        Route::get('users/export', [AdminUserController::class, 'export'])->name('users.export');
        Route::post('users', [AdminUserController::class, 'store'])->name('users.store');
        Route::get('users/{user}', [AdminUserController::class, 'show'])->name('users.show');
        Route::post('users/{user}/role', [AdminUserController::class, 'setRole'])->name('users.role');
        Route::post('users/{user}/superadmin', [AdminUserController::class, 'toggleSuperadmin'])->name('users.superadmin');
        Route::post('users/{user}/disabled', [AdminUserController::class, 'toggleDisabled'])->name('users.disabled');
        Route::post('users/{user}/impersonate', [AdminUserController::class, 'impersonate'])->name('users.impersonate');
        Route::delete('users/{user}', [AdminUserController::class, 'destroy'])->name('users.destroy');

        // Finance — every transaction (tickets/boosts/subscriptions/payouts).
        Route::get('finance', [FinanceController::class, 'index'])->name('finance.index');

        // Email marketing (EDM): DropRSVP's own campaigns and list.
        // Chat moderation: reports, suspensions, IP bans, announcements, settings.
        Route::prefix('chat')->name('chat.')->group(function () {
            Route::get('/', [ChatModerationController::class, 'index'])->name('index');
            Route::get('reports/{report}/context', [ChatModerationController::class, 'context'])->whereNumber('report')->name('reports.context');
            Route::post('reports/{report}/resolve', [ChatModerationController::class, 'resolve'])->whereNumber('report')->name('reports.resolve');
            Route::post('users/{user}/suspend', [ChatModerationController::class, 'suspend'])->whereNumber('user')->name('users.suspend');
            Route::post('users/{user}/unsuspend', [ChatModerationController::class, 'unsuspend'])->whereNumber('user')->name('users.unsuspend');
            Route::post('ip-bans', [ChatModerationController::class, 'banIp'])->name('ip-bans.store');
            Route::delete('ip-bans/{ban}', [ChatModerationController::class, 'unbanIp'])->whereNumber('ban')->name('ip-bans.destroy');
            Route::post('broadcasts', [ChatModerationController::class, 'broadcast'])->middleware('throttle:10,1')->name('broadcasts.store');
            Route::delete('broadcasts/{broadcast}', [ChatModerationController::class, 'deleteBroadcast'])->whereNumber('broadcast')->name('broadcasts.destroy');
            Route::post('settings', [ChatModerationController::class, 'settings'])->name('settings');
        });

        Route::prefix('edm')->name('edm.')->group(function () {
            // EDM → Overview.
            Route::get('/', EdmDashboardController::class)->name('overview');

            Route::get('campaigns', [EdmCampaignController::class, 'index'])->name('campaigns.index');
            Route::post('campaigns', [EdmCampaignController::class, 'store'])->name('campaigns.store');
            Route::post('audience-count', [EdmCampaignController::class, 'audienceCount'])->name('audience-count');
            Route::get('campaigns/{campaign}', [EdmCampaignController::class, 'show'])->whereNumber('campaign')->name('campaigns.show');
            Route::put('campaigns/{campaign}', [EdmCampaignController::class, 'update'])->whereNumber('campaign')->name('campaigns.update');
            Route::delete('campaigns/{campaign}', [EdmCampaignController::class, 'destroy'])->whereNumber('campaign')->name('campaigns.destroy');
            Route::get('campaigns/{campaign}/editor', [EdmCampaignController::class, 'editor'])->whereNumber('campaign')->name('campaigns.editor');
            Route::post('campaigns/{campaign}/design', [EdmCampaignController::class, 'saveDesign'])->whereNumber('campaign')->name('campaigns.design');
            Route::get('campaigns/{campaign}/preview', [EdmCampaignController::class, 'preview'])->whereNumber('campaign')->name('campaigns.preview');
            Route::post('campaigns/{campaign}/test', [EdmCampaignController::class, 'test'])->whereNumber('campaign')->middleware('throttle:10,1')->name('campaigns.test');
            Route::post('campaigns/{campaign}/send', [EdmCampaignController::class, 'send'])->whereNumber('campaign')->name('campaigns.send');
            Route::post('campaigns/{campaign}/schedule', [EdmCampaignController::class, 'schedule'])->whereNumber('campaign')->name('campaigns.schedule');
            Route::post('campaigns/{campaign}/unschedule', [EdmCampaignController::class, 'unschedule'])->whereNumber('campaign')->name('campaigns.unschedule');
            Route::post('campaigns/{campaign}/pause', [EdmCampaignController::class, 'pause'])->whereNumber('campaign')->name('campaigns.pause');
            Route::post('campaigns/{campaign}/resume', [EdmCampaignController::class, 'resume'])->whereNumber('campaign')->name('campaigns.resume');
            Route::post('campaigns/{campaign}/cancel', [EdmCampaignController::class, 'cancel'])->whereNumber('campaign')->name('campaigns.cancel');
            Route::post('campaigns/{campaign}/duplicate', [EdmCampaignController::class, 'duplicate'])->whereNumber('campaign')->name('campaigns.duplicate');

            Route::get('subscribers', [EdmAudienceController::class, 'subscribers'])->name('subscribers');
            Route::get('subscribers/export', [EdmAudienceController::class, 'export'])->name('subscribers.export');
            Route::post('subscribers/{consent}/unsubscribe', [EdmAudienceController::class, 'unsubscribe'])->whereNumber('consent')->name('subscribers.unsubscribe');
            Route::post('subscribers/{consent}/suppress', [EdmAudienceController::class, 'suppress'])->whereNumber('consent')->name('subscribers.suppress');
            Route::post('suppressions/{suppression}/remove', [EdmAudienceController::class, 'unsuppress'])->whereNumber('suppression')->name('suppressions.remove');

            // Saved templates + built-in starters.
            Route::get('templates', [EdmTemplateController::class, 'index'])->name('templates.index');
            Route::post('templates', [EdmTemplateController::class, 'store'])->name('templates.store');
            Route::post('templates/use', [EdmTemplateController::class, 'use'])->name('templates.use');
            Route::get('templates/starters/{key}/preview', [EdmTemplateController::class, 'starterPreview'])->where('key', '[a-z0-9-]+')->name('templates.starter-preview');
            Route::put('templates/{template}', [EdmTemplateController::class, 'update'])->whereNumber('template')->name('templates.update');
            Route::delete('templates/{template}', [EdmTemplateController::class, 'destroy'])->whereNumber('template')->name('templates.destroy');
            Route::get('templates/{template}/editor', [EdmTemplateController::class, 'editor'])->whereNumber('template')->name('templates.editor');
            Route::post('templates/{template}/design', [EdmTemplateController::class, 'saveDesign'])->whereNumber('template')->name('templates.design');
            Route::get('templates/{template}/preview', [EdmTemplateController::class, 'preview'])->whereNumber('template')->name('templates.preview');
            Route::post('templates/{template}/duplicate', [EdmTemplateController::class, 'duplicate'])->whereNumber('template')->name('templates.duplicate');

            // Automations: sequences that send themselves.
            Route::get('automations', [EdmAutomationController::class, 'index'])->name('automations.index');
            Route::post('automations', [EdmAutomationController::class, 'store'])->name('automations.store');
            Route::get('automations/{automation}', [EdmAutomationController::class, 'show'])->whereNumber('automation')->name('automations.show');
            Route::put('automations/{automation}', [EdmAutomationController::class, 'update'])->whereNumber('automation')->name('automations.update');
            Route::delete('automations/{automation}', [EdmAutomationController::class, 'destroy'])->whereNumber('automation')->name('automations.destroy');
            Route::post('automations/{automation}/activate', [EdmAutomationController::class, 'activate'])->whereNumber('automation')->name('automations.activate');
            Route::post('automations/{automation}/pause', [EdmAutomationController::class, 'pause'])->whereNumber('automation')->name('automations.pause');
            Route::post('automations/{automation}/steps', [EdmAutomationController::class, 'addStep'])->whereNumber('automation')->name('automations.steps.store');
            Route::put('automations/{automation}/steps/{step}', [EdmAutomationController::class, 'updateStep'])->whereNumber(['automation', 'step'])->name('automations.steps.update');
            Route::delete('automations/{automation}/steps/{step}', [EdmAutomationController::class, 'destroyStep'])->whereNumber(['automation', 'step'])->name('automations.steps.destroy');
            Route::get('automations/{automation}/steps/{step}/editor', [EdmAutomationController::class, 'stepEditor'])->whereNumber(['automation', 'step'])->name('automations.steps.editor');
            Route::post('automations/{automation}/steps/{step}/design', [EdmAutomationController::class, 'saveStepDesign'])->whereNumber(['automation', 'step'])->name('automations.steps.design');
            Route::get('automations/{automation}/steps/{step}/preview', [EdmAutomationController::class, 'stepPreview'])->whereNumber(['automation', 'step'])->name('automations.steps.preview');
            Route::post('automations/{automation}/steps/{step}/test', [EdmAutomationController::class, 'stepTest'])->whereNumber(['automation', 'step'])->middleware('throttle:10,1')->name('automations.steps.test');

            // Every organizer's EDM usage, and the review screen for suspensions.
            Route::get('organizers', [EdmOrganizerController::class, 'index'])->name('organizers');
            Route::post('organizers/{organizer}/suspend', [EdmOrganizerController::class, 'suspend'])->whereNumber('organizer')->name('organizers.suspend');
            Route::post('organizers/{organizer}/reinstate', [EdmOrganizerController::class, 'reinstate'])->whereNumber('organizer')->name('organizers.reinstate');
            Route::post('organizers/{organizer}/adjust', [EdmOrganizerController::class, 'adjust'])->whereNumber('organizer')->name('organizers.adjust');
            Route::post('organizers/{organizer}/rules', [EdmOrganizerController::class, 'rules'])->whereNumber('organizer')->name('organizers.rules');
            // The rules every organizer sends under (overridable per organizer above).
            Route::get('organizer-rules', [EdmOrganizerController::class, 'globalRules'])->name('organizer-rules');
            Route::post('organizer-rules', [EdmOrganizerController::class, 'saveGlobalRules'])->name('organizer-rules.save');

            // Deliverability: setup checklist, DNS, blocklists, bounces.
            Route::get('deliverability', [EdmDeliverabilityController::class, 'index'])->name('deliverability');
            Route::post('deliverability/check', [EdmDeliverabilityController::class, 'check'])->middleware('throttle:6,1')->name('deliverability.check');
            Route::post('deliverability/bounces', [EdmDeliverabilityController::class, 'readBounces'])->middleware('throttle:6,1')->name('deliverability.bounces');

            Route::get('settings', [EdmAudienceController::class, 'settings'])->name('settings');
            Route::post('settings', [EdmAudienceController::class, 'saveSettings'])->name('settings.save');
        });
        Route::get('finance/export', [FinanceController::class, 'export'])->name('finance.export');

        // Refund oversight + reconciliation across all organizers.
        Route::get('refunds', [App\Http\Controllers\Admin\RefundController::class, 'index'])->name('refunds.index');

        // Archive — soft-deleted items across the platform (restore / permanent delete).
        Route::get('archive', [ArchiveController::class, 'index'])->name('archive.index');
        Route::post('archive/{type}/restore', [ArchiveController::class, 'restore'])->name('archive.restore');
        Route::post('archive/{type}/delete', [ArchiveController::class, 'destroy'])->name('archive.delete');

        Route::get('payouts', [AdminPayoutController::class, 'index'])->name('payouts.index');
        // A payout raised for an organizer (who never pressed "Request payout").
        Route::post('payouts', [AdminPayoutController::class, 'store'])->name('payouts.store');
        Route::get('payouts/organizers', [AdminPayoutController::class, 'organizers'])->name('payouts.organizers');
        Route::post('payouts/{payout}/paid', [AdminPayoutController::class, 'markPaid'])->name('payouts.paid');
        Route::post('payouts/{payout}/send', [AdminPayoutController::class, 'send'])->name('payouts.send');
        Route::post('payouts/{payout}/sync', [AdminPayoutController::class, 'sync'])->name('payouts.sync');

        // Contact-form inbox.
        Route::get('contact', [AdminContactController::class, 'index'])->name('contact.index');
        Route::get('contact/export', [AdminContactController::class, 'export'])->name('contact.export');
        Route::post('contact/{message}/toggle', [AdminContactController::class, 'toggle'])->name('contact.toggle');

        // Site appearance — landing sections + footer builder.
        Route::get('site/landing', [AdminSiteController::class, 'landing'])->name('site.landing');
        Route::post('site/landing', [AdminSiteController::class, 'saveLanding'])->name('site.landing.save');
        Route::get('site/footer', [AdminSiteController::class, 'footer'])->name('site.footer');
        Route::post('site/footer', [AdminSiteController::class, 'saveFooter'])->name('site.footer.save');
        // Receipt / invoice template editor.
        Route::get('site/receipt', [AdminSiteController::class, 'receipt'])->name('site.receipt');
        Route::post('site/receipt', [AdminSiteController::class, 'saveReceipt'])->name('site.receipt.save');
        Route::get('site/receipt/preview', [AdminSiteController::class, 'receiptPreview'])->name('site.receipt.preview');
        // Branding — logo (wordmark + mark) upload/remove + per-surface sizing.
        Route::get('site/branding', [AdminSiteController::class, 'branding'])->name('site.branding');
        Route::post('site/branding', [AdminSiteController::class, 'saveBranding'])->name('site.branding.save');
        // The /en-my/all events page — admin hero banner + foot-of-page SEO text block.
        Route::get('site/events-page', [AdminSiteController::class, 'eventsPage'])->name('site.events-page');
        Route::post('site/events-page', [AdminSiteController::class, 'saveEventsPage'])->name('site.events-page.save');
        // Homepage SEO — the landing page is premade, so only its SEO is editable.
        // Blog sidebar (promo slot shown beside posts).
        Route::get('site/blog', [AdminSiteController::class, 'blog'])->name('site.blog');
        Route::post('site/blog', [AdminSiteController::class, 'saveBlog'])->name('site.blog.save');

        Route::get('site/home-seo', [AdminSiteController::class, 'homeSeo'])->name('site.home-seo');
        // The blog INDEX had no editable SEO at all — posts carry their own.
        Route::get('site/blog-seo', [AdminSiteController::class, 'blogSeo'])->name('site.blog-seo');
        Route::post('site/blog-seo', [AdminSiteController::class, 'saveBlogSeo'])->name('site.blog-seo.save');
        Route::post('site/home-seo', [AdminSiteController::class, 'saveHomeSeo'])->name('site.home-seo.save');
        // Dedicated editor for the landing SEO text block.
        Route::get('site/seo-text', [AdminSiteController::class, 'seoText'])->name('site.seo-text');
        Route::post('site/seo-text', [AdminSiteController::class, 'saveSeoText'])->name('site.seo-text.save');
        // Superadmin robots.txt editor.
        Route::get('site/robots', [AdminSiteController::class, 'robots'])->name('site.robots');
        Route::post('site/robots', [AdminSiteController::class, 'saveRobots'])->name('site.robots.save');
        // Legal pages — Privacy Policy + Terms (rich text; live at /privacy-policy, /terms).
        Route::get('site/legal', [AdminLegalController::class, 'edit'])->name('site.legal');
        Route::post('site/legal', [AdminLegalController::class, 'update'])->name('site.legal.save');
    });
});

require __DIR__.'/settings.php';

// CMS pages used to live at their own root slug (/terms). They're now served
// under the locale prefix by DiscoverController, so this last-resort route only
// 301s the old URL across — and 404s anything that was never a page.
Route::fallback([PublicPageController::class, 'legacyRedirect']);
