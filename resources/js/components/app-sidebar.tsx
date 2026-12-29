import { Link, usePage } from '@inertiajs/react';
import { Archive, AtSign, Contact, BadgeCheck, Ban, Banknote, Bot, CalendarDays, ChartColumn, CircleDollarSign, Coins, Crown, FileSearch, FileText, Flag, FlaskConical, GalleryHorizontalEnd, Gauge, Image as ImageIcon, Inbox, LayoutGrid, LayoutTemplate, LifeBuoy, Mail, Megaphone, Menu, MessageCircle, MessagesSquare, Newspaper, Palette, PanelBottom, PanelRight, Receipt, ScrollText, Search, Send, Settings2, Shapes, ShieldCheck, SlidersHorizontal, Ticket, Undo2, UserRoundCheck, Users, Wallet, Workflow } from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavGroup } from '@/components/nav-group';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useChatStore } from '@/lib/chat-store';
import { dashboard } from '@/routes';
import type { NavItem } from '@/types';

// Buyer "You" nav — tickets, invoices and Go Premium are attendee features.
const buyerNav: NavItem[] = [
    { title: 'Dashboard', href: dashboard(), icon: LayoutGrid },
    { title: 'My tickets', href: '/my/tickets', icon: Ticket },
    { title: 'Invoices', href: '/my/invoices', icon: Receipt },
    { title: 'Messages', href: '/messages', icon: MessageCircle },
    { title: 'Following', href: '/following', icon: UserRoundCheck },
    { title: 'Go Premium', href: '/premium', icon: Crown },
];

// Sellers (organizers / admins) are charged via event fees and don't buy
// tickets, so they get a trimmed "You" nav — their money lives under Organizing.
const sellerNav: NavItem[] = [
    { title: 'Dashboard', href: dashboard(), icon: LayoutGrid },
    { title: 'Messages', href: '/messages', icon: MessageCircle },
    { title: 'Following', href: '/following', icon: UserRoundCheck },
];

const organizingNav: NavItem[] = [
    { title: 'Events', href: '/host/events', icon: CalendarDays },
    { title: 'Analytics', href: '/host/analytics', icon: ChartColumn },
    { title: 'Customers', href: '/host/customers', icon: Contact },
    { title: 'Finance', href: '/host/finance', icon: CircleDollarSign },
    { title: 'Invoices', href: '/host/invoices', icon: Receipt },
    { title: 'Refunds', href: '/host/refunds', icon: Undo2 },
    { title: 'Team', href: '/host/team', icon: Users },
    { title: 'Payouts', href: '/host/payouts', icon: Wallet },
];

// Admin groups — each item tagged with its permission section so staff accounts
// only see what a superadmin has granted them.
type AdminNavItem = NavItem & { section: string; superadmin?: boolean };
const platformNav: AdminNavItem[] = [
    { title: 'Overview', href: '/admin/overview', icon: Gauge, section: 'overview' },
    { title: 'Analytics', href: '/admin/analytics', icon: ChartColumn, section: 'analytics' },
    { title: 'All events', href: '/admin/all-events', icon: CalendarDays, section: 'events' },
    { title: 'Categories', href: '/admin/categories', icon: Shapes, section: 'categories' },
    { title: 'Organizers', href: '/admin/organizers', icon: BadgeCheck, section: 'organizers' },
    { title: 'Users', href: '/admin/users', icon: Users, section: 'users' },
    { title: 'Payout requests', href: '/admin/payouts', icon: Banknote, section: 'payouts' },
    { title: 'Finance', href: '/admin/finance', icon: CircleDollarSign, section: 'finance' },
    { title: 'Refunds', href: '/admin/refunds', icon: Undo2, section: 'refunds' },
    { title: 'Payment tests', href: '/admin/payment-tests', icon: FlaskConical, section: 'settings', superadmin: true },
    { title: 'Contact messages', href: '/admin/contact', icon: Inbox, section: 'contact' },
    { title: 'Archive', href: '/admin/archive', icon: Archive, section: 'archive' },
    { title: 'Settings', href: '/admin/settings', icon: Settings2, section: 'settings' },
];

// EDM — email marketing has its own group: it is a workspace of its own
// (campaigns, templates, the list, deliverability), not one admin screen.
const edmNav: NavItem[] = [
    { title: 'Overview', href: '/admin/edm', icon: Gauge },
    { title: 'Campaigns', href: '/admin/edm/campaigns', icon: Send },
    { title: 'Automations', href: '/admin/edm/automations', icon: Workflow },
    { title: 'Templates', href: '/admin/edm/templates', icon: LayoutTemplate },
    { title: 'Subscribers', href: '/admin/edm/subscribers', icon: Users },
    { title: 'Organizers', href: '/admin/edm/organizers', icon: BadgeCheck },
    { title: 'Organizer rules', href: '/admin/edm/organizer-rules', icon: SlidersHorizontal },
    { title: 'Deliverability', href: '/admin/edm/deliverability', icon: ShieldCheck },
    { title: 'Settings', href: '/admin/edm/settings', icon: Settings2 },
];

// An organizer's own email marketing, to the buyers who opted in to them.
const hostEdmNav: NavItem[] = [
    { title: 'Overview', href: '/host/edm', icon: Gauge },
    { title: 'Campaigns', href: '/host/edm/campaigns', icon: Send },
    { title: 'Automations', href: '/host/edm/automations', icon: Workflow },
    { title: 'Templates', href: '/host/edm/templates', icon: LayoutTemplate },
    { title: 'Subscribers', href: '/host/edm/subscribers', icon: Users },
    { title: 'Credits', href: '/host/edm/credits', icon: Coins },
    { title: 'Sending domain', href: '/host/edm/domains', icon: AtSign },
];

// Chat moderation: one screen with tabs; the group links straight to the busy ones.
const chatAdminNav: NavItem[] = [
    { title: 'Reports', href: '/admin/chat', icon: Flag },
    { title: 'Announcements', href: '/admin/chat?tab=broadcasts', icon: Megaphone },
    { title: 'IP bans', href: '/admin/chat?tab=ips', icon: Ban },
    { title: 'Chat settings', href: '/admin/chat?tab=settings', icon: Settings2 },
];

const cmsNav: NavItem[] = [
    { title: 'Pages', href: '/admin/cms/pages', icon: FileText },
    { title: 'Posts', href: '/admin/cms/posts', icon: Newspaper },
    { title: 'Media', href: '/admin/cms/media', icon: GalleryHorizontalEnd },
    { title: 'Blog sidebar', href: '/admin/site/blog', icon: PanelRight },
    { title: 'Help center', href: '/admin/cms/help', icon: LifeBuoy },
    { title: 'Legal pages', href: '/admin/site/legal', icon: ScrollText },
    { title: 'Homepage SEO', href: '/admin/site/home-seo', icon: Search },
    { title: 'Events SEO', href: '/admin/seo/events', icon: FileSearch },
    { title: 'robots.txt', href: '/admin/site/robots', icon: Bot },
    { title: 'Menu', href: '/admin/cms/menu', icon: Menu },
];

const siteNav: NavItem[] = [
    { title: 'Branding', href: '/admin/site/branding', icon: ImageIcon },
    { title: 'Landing', href: '/admin/site/landing', icon: LayoutTemplate },
    { title: 'Events page', href: '/admin/site/events-page', icon: GalleryHorizontalEnd },
    { title: 'Footer', href: '/admin/site/footer', icon: PanelBottom },
];

export function AppSidebar() {
    const { auth } = usePage().props;
    const isAdmin = auth?.is_admin;
    const sections = auth?.admin_sections ?? [];
    // Organizing tools (create events, payouts) are for vendors — public/free
    // attendee accounts don't see them. Superadmins always do.
    const isOrganizer = auth?.is_organizer;
    // Organizer email marketing, per the platform's rules: hidden when switched
    // off; when Premium would unlock it, only the overview (which says so).
    const edm = auth?.organizer_edm;
    const edmItems = edm?.state === 'locked'
        ? hostEdmNav.slice(0, 1)
        : hostEdmNav.filter((i) => (i.href !== '/host/edm/automations' || edm?.automations) && (i.href !== '/host/edm/domains' || edm?.domains));

    // Staff only see sections they've been granted; superadmin gets everything.
    const contactOpen = (auth as { contact_open?: number } | undefined)?.contact_open ?? 0;
    const platformItems = platformNav
        .filter((i) => sections.includes(i.section) && (!i.superadmin || auth?.is_superadmin))
        // Unanswered contact-form messages, counted on the menu item.
        .map((i) => (i.href === '/admin/contact' && contactOpen > 0 ? { ...i, badge: contactOpen } : i));
    const { unread } = useChatStore();
    const youNav = ((isOrganizer || isAdmin) ? sellerNav : buyerNav).map((i) => (i.href === '/messages' ? { ...i, badge: unread } : i));

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                {/* Quick access stays flat; the heavy admin areas collapse into
                    one main category each so the sidebar stays manageable. */}
                <NavMain items={youNav} label="You" />
                {isOrganizer && <NavGroup label="Organizing" icon={CalendarDays} items={organizingNav} />}
                {isOrganizer && edm && edm.state !== 'off' && <NavGroup label="Email marketing" icon={Megaphone} items={edmItems} />}
                {isAdmin && platformItems.length > 0 && <NavGroup label="Platform admin" icon={ShieldCheck} items={platformItems} />}
                {isAdmin && sections.includes('edm') && <NavGroup label="EDM" icon={Mail} items={edmNav} />}
                {isAdmin && sections.includes('chat') && <NavGroup label="Chat" icon={MessagesSquare} items={chatAdminNav} />}
                {isAdmin && sections.includes('content') && <NavGroup label="Content (CMS)" icon={FileText} items={cmsNav} />}
                {isAdmin && sections.includes('appearance') && <NavGroup label="Appearance" icon={Palette} items={siteNav} />}
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
