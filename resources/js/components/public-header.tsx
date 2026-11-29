import { Link, usePage } from '@inertiajs/react';
import { Menu, Search, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { AppearanceToggle } from '@/components/appearance-toggle';
import { Wordmark } from '@/components/brand';
import { MessagesButton } from '@/components/chat/messages-button';
import { Footer } from '@/components/cms/footer-blocks';
import type { FooterData } from '@/components/cms/footer-blocks';
import { HeaderSearch } from '@/components/header-search';
import { NotificationBell } from '@/components/notification-bell';
import { RegionAutoDetect, RegionSwitcher } from '@/components/region-switcher';
import { SiteAnnouncement } from '@/components/site-announcement';
import { Button } from '@/components/ui/button';
import { region } from '@/lib/routes';
import { dashboard, login } from '@/routes';
import type { PublicNavItem } from '@/types';

function NavLink({ item, onClick }: { item: PublicNavItem; onClick?: () => void }) {
    const cls = 'text-sm font-medium text-foreground/70 transition-colors hover:text-foreground';
    const isInternal = item.url.startsWith('/') && !item.new_tab;

    return isInternal ? (
        <Link href={item.url} className={cls} onClick={onClick}>{item.label}</Link>
    ) : (
        <a href={item.url} className={cls} onClick={onClick} {...(item.new_tab ? { target: '_blank', rel: 'noopener' } : {})}>{item.label}</a>
    );
}

/**
 * Shared chrome for every public, server-rendered page. The nav links come from
 * the cached `nav` shared prop (managed under Admin → Menu), so a page added to
 * the menu shows up here across the whole site.
 */
/**
 * The slim strip above the header (desktop): the region on the left, the
 * admin's top-bar links on the right — Become an organizer, Help, Contact…
 * (Admin → Content → Menu → Top bar).
 */
function TopBar({ links }: { links: PublicNavItem[] }) {
    const { auth } = usePage().props;
    const link = 'text-xs font-medium text-foreground/70 transition-colors hover:text-foreground';

    return (
        <div className="hidden border-b border-border/60 bg-muted/40 md:block">
            <div className="mx-auto flex h-9 max-w-6xl items-center justify-between gap-4 px-6">
                <RegionSwitcher compact />
                <nav aria-label="Quick links" className="ml-auto flex min-w-0 items-center gap-5">
                    {auth?.user && <Link href={dashboard()} className={link}>Dashboard</Link>}
                    {links.map((item, i) => (
                        item.url.startsWith('/') && !item.new_tab
                            ? <Link key={`t-${item.url}-${i}`} href={item.url} className={link}>{item.label}</Link>
                            : <a key={`t-${item.url}-${i}`} href={item.url} className={link} {...(item.new_tab ? { target: '_blank', rel: 'noopener' } : {})}>{item.label}</a>
                    ))}
                    <AppearanceToggle className="size-7" />
                </nav>
            </div>
        </div>
    );
}

export function PublicHeader() {
    const { auth, nav, branding, topbar } = usePage().props;
    const regionCount = ((usePage().props as { regions?: unknown[] }).regions ?? []).length;
    const items = (nav ?? []) as PublicNavItem[];
    const topLinks = (topbar ?? []) as PublicNavItem[];
    const [open, setOpen] = useState(false);
    // Mobile: search + location are hidden until the search icon is tapped, then
    // they slide open full-width. Keeps the small-screen header uncluttered.
    const [searchOpen, setSearchOpen] = useState(false);
    // The panel animates open with overflow-hidden (grid-rows 0fr→1fr). Once it's
    // fully open we switch to overflow-visible so the autocomplete dropdown can
    // spill below the header instead of being clipped away.
    const [searchExpanded, setSearchExpanded] = useState(false);

    useEffect(() => {
        // Wait for the open animation before allowing overflow; collapse (hide)
        // on the next tick when closing. Both go through a timer so we never call
        // setState synchronously inside the effect body.
        const t = setTimeout(() => setSearchExpanded(searchOpen), searchOpen ? 320 : 0);

        return () => clearTimeout(t);
    }, [searchOpen]);

    return (
        <>
        <header className="sticky top-0 z-30 border-b border-border bg-background/85 backdrop-blur">
            <TopBar links={topLinks} />
            {/* Tighter on a phone: logo, four 40px buttons, the gaps and the
                side padding came to more than a 390px screen, so the row
                overflowed and pushed the menu button half off the edge. */}
            <div className="mx-auto flex max-w-6xl items-center gap-3 px-4 py-3 sm:gap-4 sm:px-6">
                <Link href={`/${region()}/`} aria-label="DropRSVP home" className="min-w-0 shrink">
                    <Wordmark height={branding?.header_height ?? 44} className="max-h-9 max-w-full sm:max-h-none" />
                </Link>

                {/* Search + location (desktop) */}
                <HeaderSearch className="hidden flex-1 md:flex md:max-w-2xl" />

                {/* CMS menu links (wide screens) */}
                <nav className="hidden items-center gap-5 lg:flex">
                    {items.map((item, i) => <NavLink key={`${item.url}-${i}`} item={item} />)}
                </nav>

                <div className="ml-auto flex shrink-0 items-center gap-1.5 sm:gap-2 md:ml-0">
                    {/* In the menu on a phone, where the bar has no room for them. */}
                    <RegionAutoDetect />
                    {/* From md up these live in the top strip instead. */}
                    <RegionSwitcher className="hidden sm:flex md:hidden" />
                    <AppearanceToggle className="hidden sm:inline-flex md:hidden" />
                    {auth?.user && <MessagesButton />}
                    {auth?.user && <NotificationBell />}
                    {/* Search toggle (mobile only) */}
                    <button
                        type="button"
                        aria-label="Search"
                        aria-expanded={searchOpen}
                        onClick={() => setSearchOpen((v) => !v)}
                        className="flex size-10 items-center justify-center rounded-lg border border-border md:hidden"
                    >
                        {searchOpen ? <X className="size-5" /> : <Search className="size-5" />}
                    </button>
                    <div className="hidden items-center gap-2 md:flex">
                        {/* Help, Contact… are in the top strip now. */}
                        {topLinks.length === 0 && <Link href={`/${region()}/help/`} className="mr-1 text-sm font-medium text-foreground/70 transition-colors hover:text-foreground">Help</Link>}
                        {auth?.user ? (
                            <Button asChild><Link href={dashboard()}>Dashboard</Link></Button>
                        ) : (
                            <>
                                <Button asChild variant="ghost"><Link href={login()}>Log in</Link></Button>
                                <Button asChild><Link href="/signup">Sign up</Link></Button>
                            </>
                        )}
                    </div>
                    <button
                        type="button"
                        aria-label="Toggle menu"
                        onClick={() => setOpen((v) => !v)}
                        className="flex size-10 items-center justify-center rounded-lg border border-border md:hidden"
                    >
                        {open ? <X className="size-5" /> : <Menu className="size-5" />}
                    </button>
                </div>
            </div>

            {/* Search + location (mobile) — hidden until the search icon is tapped, then
                slides open full-width. The grid-rows 0fr→1fr trick animates height cleanly.
                overflow-hidden while animating, then visible so the suggestions can show. */}
            <div
                className={`grid px-4 transition-all duration-300 ease-out md:hidden ${searchExpanded ? 'overflow-visible' : 'overflow-hidden'} ${searchOpen ? 'grid-rows-[1fr] pb-3 opacity-100' : 'grid-rows-[0fr] pb-0 opacity-0'}`}
            >
                <div className={searchExpanded ? '' : 'min-h-0 overflow-hidden'}>
                    <HeaderSearch onSubmitted={() => setSearchOpen(false)} />
                </div>
            </div>

            {/* Mobile drawer */}
            {open && (
                <div className="border-t border-border bg-background md:hidden">
                    <nav className="mx-auto flex max-w-6xl flex-col gap-1 px-4 py-3 sm:px-6">
                        {items.map((item, i) => (
                            <div key={`m-${item.url}-${i}`} className="py-1.5">
                                <NavLink item={item} onClick={() => setOpen(false)} />
                            </div>
                        ))}
                        {topLinks.length > 0 && (
                            <div className="mt-1 border-t border-border pt-2">
                                {topLinks.map((item, i) => (
                                    <div key={`mt-${item.url}-${i}`} className="py-1.5">
                                        <NavLink item={item} onClick={() => setOpen(false)} />
                                    </div>
                                ))}
                            </div>
                        )}
                        {regionCount > 1 && (
                            <div className="flex items-center justify-between gap-3 py-1.5 sm:hidden">
                                <span className="text-sm text-foreground/70">Region</span>
                                <RegionSwitcher label />
                            </div>
                        )}
                        <div className="flex items-center justify-between py-1.5 sm:hidden">
                            <span className="text-sm text-foreground/70">Appearance</span>
                            <AppearanceToggle className="border border-border" />
                        </div>
                        <div className="mt-2 flex gap-2 border-t border-border pt-3">
                            {auth?.user ? (
                                <Button asChild className="flex-1"><Link href={dashboard()}>Dashboard</Link></Button>
                            ) : (
                                <>
                                    <Button asChild variant="outline" className="flex-1"><Link href={login()}>Log in</Link></Button>
                                    <Button asChild className="flex-1"><Link href="/signup">Sign up</Link></Button>
                                </>
                            )}
                        </div>
                    </nav>
                </div>
            )}
        </header>
        <SiteAnnouncement />
        </>
    );
}

export function PublicFooter() {
    const { footer } = usePage().props;
    // Footer is a single Puck block; render its props with the shared Footer component.
    const content = (footer as { content?: { type: string; props: Partial<FooterData> }[] } | undefined)?.content ?? [];
    const props = content.find((b) => b.type === 'Footer')?.props ?? {};

    return <Footer {...props} />;
}
