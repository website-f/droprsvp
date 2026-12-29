import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArmchairIcon, Banknote, CreditCard, Flame, Globe, Landmark, LifeBuoy, Megaphone, Percent, ReceiptText, Send, Settings2, ShieldCheck, Store, Users } from 'lucide-react';
import { useState } from 'react';
import { AirwallexSettings } from '@/components/admin/airwallex-settings';
import type { AirwallexForm } from '@/components/admin/airwallex-settings';
import { BuyerNotesSettings } from '@/components/admin/buyer-notes-settings';
import { CountryRatesSettings } from '@/components/admin/country-rates-settings';
import type { Rate } from '@/components/admin/country-rates-settings';
import { RegionsSettings } from '@/components/admin/regions-settings';
import type { CatalogCountry } from '@/components/admin/regions-settings';
import { AppSelect } from '@/components/ui/app-select';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { TagInput } from '@/components/ui/tag-input';

interface TicketingModes { general: boolean; reserved: boolean; tables: boolean }
interface Announcement { active: boolean; style: string; level: string; title: string; body: string; cta_label: string; cta_url: string; version: number }
interface SettingsData {
    fee_percent: number; fee_flat: number;
    boost_price: number; boost_days: number; premium_price: number; premium_days: number;
    tax_percent: number; tax_label: string; tax_inclusive: boolean; support_email: string;
    ticketing_modes: TicketingModes; announcement: Announcement; trending_keywords: string;
    organizer_auto_approve: boolean;
}

const input = 'h-10 w-full rounded-lg border border-input bg-card px-3 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/20';
const area = 'w-full rounded-lg border border-input bg-card px-3 py-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/20';

const TAB_KEYS = ['payments', 'tax', 'rates', 'airwallex', 'ticketing', 'organizers', 'regions', 'search', 'general'] as const;
type Tab = (typeof TAB_KEYS)[number];

function Field({ label, hint, children }: { label: string; hint?: string; children: React.ReactNode }) {
    return (
        <div className="grid gap-1.5">
            <Label>{label}</Label>
            {children}
            {hint && <p className="text-xs text-muted-foreground">{hint}</p>}
        </div>
    );
}

interface PermissionSection { key: string; label: string }
export default function Settings({ settings, rolePermissions, permissionSections, regionSettings: regions, regionCatalog = [], regionAreas = [], regionEvents = {}, countryRates = { foreign: {}, countries: {} }, airwallex, buyerNotes }: {
    settings: SettingsData; rolePermissions: { staff: string[] }; permissionSections: PermissionSection[];
    regionSettings: { enabled: string[]; default: string; noindex?: string[] }; regionCatalog?: CatalogCountry[]; regionAreas?: string[]; regionEvents?: Record<string, number>;
    countryRates?: { foreign: Rate; countries: Record<string, Rate> }; airwallex?: AirwallexForm;
    buyerNotes?: { default: boolean; overrides: { id: number; name: string; email: string; enabled: boolean }[] };
}) {
    const flash = usePage().props.flash as { success?: string } | undefined;
    const isSuperadmin = !!usePage().props.auth?.is_superadmin;
    // ?tab=airwallex opens a tab directly (linked from Payment tests).
    const { url } = usePage();
    const [tab, setTab] = useState<Tab>(() => {
        const wanted = new URLSearchParams(url.split('?')[1] ?? '').get('tab') as Tab;

        return TAB_KEYS.includes(wanted) ? wanted : 'payments';
    });
    // The role → section permission matrix has its own save endpoint (superadmin only).
    const perms = useForm<{ permissions: { staff: string[] } }>({ permissions: { staff: rolePermissions.staff ?? [] } });
    const togglePerm = (section: string) => {
        const cur = perms.data.permissions.staff;
        perms.setData('permissions', { staff: cur.includes(section) ? cur.filter((s) => s !== section) : [...cur, section] });
    };
    const form = useForm({
        fee_percent: String(settings.fee_percent),
        fee_flat: String(settings.fee_flat),
        boost_price: String(settings.boost_price),
        boost_days: String(settings.boost_days),
        premium_price: String(settings.premium_price),
        premium_days: String(settings.premium_days),
        tax_percent: String(settings.tax_percent),
        tax_label: settings.tax_label ?? '',
        tax_inclusive: settings.tax_inclusive,
        support_email: settings.support_email ?? '',
        ticketing_modes: settings.ticketing_modes,
        announcement: settings.announcement,
        trending_keywords: settings.trending_keywords ?? '',
        organizer_auto_approve: !!settings.organizer_auto_approve,
    });
    const { data, setData, processing } = form;
    const setMode = (key: keyof TicketingModes, v: boolean) => setData('ticketing_modes', { ...data.ticketing_modes, [key]: v });
    const setAnnounce = (key: keyof Announcement, v: string | boolean) => setData('announcement', { ...data.announcement, [key]: v });

    // A broadcast is a separate one-shot action (its own endpoint), not part of the settings save.
    const broadcast = useForm({ audience: 'all', title: '', body: '', url: '', level: 'info' });

    const TABS: { key: Tab; label: string; icon: typeof Banknote }[] = [
        { key: 'payments', label: 'Payments & fees', icon: Banknote },
        { key: 'tax', label: 'Tax', icon: Percent },
        { key: 'rates', label: 'Country rates', icon: Landmark },
        { key: 'airwallex', label: 'Airwallex', icon: CreditCard },
        { key: 'ticketing', label: 'Ticketing', icon: ArmchairIcon },
        { key: 'organizers', label: 'Organizers', icon: Store },
        { key: 'regions', label: 'Regions', icon: Globe },
        { key: 'search', label: 'Search', icon: Flame },
        { key: 'general', label: 'General', icon: Settings2 },
    ];

    return (
        <>
            <Head title="Settings" />
            <div className="mx-auto w-full max-w-3xl flex-1 p-4">
                <div className="mb-6 flex items-center justify-between">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight">Settings</h1>
                        <p className="text-sm text-muted-foreground">Platform fees, tax and general configuration.</p>
                    </div>
                    {/* These tabs save on their own. */}
                    {!['rates', 'airwallex', 'regions'].includes(tab) && (
                        <Button onClick={() => form.post('/admin/settings', { preserveScroll: true })} disabled={processing}>Save changes</Button>
                    )}
                </div>
                {flash?.success && <div className="mb-4 rounded-lg bg-secondary px-4 py-2 text-sm">{flash.success}</div>}

                {/* Tabs */}
                <div className="mb-6 flex gap-1 overflow-x-auto border-b border-border [scrollbar-width:none]">
                    {TABS.map((t) => {
                        const active = tab === t.key;

                        return (
                            <button key={t.key} type="button" onClick={() => setTab(t.key)}
                                className={`flex shrink-0 items-center gap-2 whitespace-nowrap border-b-2 px-4 py-2.5 text-sm font-medium transition-colors ${active ? 'border-foreground text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground'}`}>
                                <t.icon className="size-4" /> {t.label}
                            </button>
                        );
                    })}
                </div>

                <section className="rounded-xl border border-border bg-card p-5 shadow-sm">
                    {tab === 'payments' && (
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="sm:col-span-2 grid gap-1.5">
                                <Label>Platform fee <span className="font-normal text-muted-foreground">— the higher of % or flat RM, deducted from the organizer’s ticket sales (buyers pay the ticket price only)</span></Label>
                                <div className="flex flex-wrap items-center gap-2">
                                    <div className="relative w-36">
                                        <input type="number" min={0} max={100} step="0.1" className={`${input} pr-8`} value={data.fee_percent} onChange={(e) => setData('fee_percent', e.target.value)} />
                                        <span className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">%</span>
                                    </div>
                                    <span className="text-sm font-medium text-muted-foreground">or</span>
                                    <div className="relative w-36">
                                        <span className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">RM</span>
                                        <input type="number" min={0} step="0.5" className={`${input} pl-10`} value={data.fee_flat} onChange={(e) => setData('fee_flat', e.target.value)} />
                                    </div>
                                    <span className="text-sm font-medium text-muted-foreground">whichever is higher</span>
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    Added to each paid order as a booking fee and shown as its own line on the receipt. The system charges whichever is greater — so a RM29 ticket earns the flat RM{data.fee_flat || '0'}, while a RM200 ticket earns {data.fee_percent || '0'}%. Organizers keep the full ticket price; free tickets are never charged.
                                </p>
                            </div>
                            {/* The fee above is the platform default; single organizers can be
                                moved onto a rate of their own from here. */}
                            <Link href="/admin/organizer-fees" className="sm:col-span-2 flex items-center justify-between rounded-lg border border-border p-3 transition-colors hover:border-foreground/30 hover:bg-muted/40">
                                <div className="flex items-center gap-3">
                                    <span className="flex size-9 items-center justify-center rounded-lg bg-muted"><Users className="size-4" /></span>
                                    <div>
                                        <div className="text-sm font-medium">Apply to individual organizers</div>
                                        <div className="text-xs text-muted-foreground">Override the fee above for a specific organizer — a negotiated deal, promo period or high-volume host.</div>
                                    </div>
                                </div>
                                <span className="shrink-0 text-sm font-medium text-muted-foreground">Manage →</span>
                            </Link>

                            <Field label="Event boost price (RM)"><input type="number" min={0} step="1" className={input} value={data.boost_price} onChange={(e) => setData('boost_price', e.target.value)} /></Field>
                            <Field label="Boost duration (days)"><input type="number" min={1} step="1" className={input} value={data.boost_days} onChange={(e) => setData('boost_days', e.target.value)} /></Field>
                            <Field label="Premium price / period (RM)"><input type="number" min={0} step="1" className={input} value={data.premium_price} onChange={(e) => setData('premium_price', e.target.value)} /></Field>
                            <Field label="Premium duration (days)"><input type="number" min={1} step="1" className={input} value={data.premium_days} onChange={(e) => setData('premium_days', e.target.value)} /></Field>
                        </div>
                    )}

                    {tab === 'tax' && (
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <Field label="Tax rate (%)" hint="0 turns tax off. Applied to ticket subtotals at checkout."><input type="number" min={0} max={100} step="0.1" className={input} value={data.tax_percent} onChange={(e) => setData('tax_percent', e.target.value)} /></Field>
                            <Field label="Tax label" hint="e.g. SST, GST, VAT."><input className={input} value={data.tax_label} onChange={(e) => setData('tax_label', e.target.value)} /></Field>
                            <div className="sm:col-span-2 flex items-center justify-between rounded-lg border border-border p-3">
                                <div><div className="text-sm font-medium">Prices include tax</div><div className="text-xs text-muted-foreground">Show ticket prices as tax-inclusive.</div></div>
                                <Switch checked={data.tax_inclusive} onCheckedChange={(v) => setData("tax_inclusive", v)} />
                            </div>
                        </div>
                    )}

                    {tab === 'rates' && (
                        <CountryRatesSettings
                            initial={countryRates}
                            catalog={regionCatalog}
                            defaults={{ fee_percent: settings.fee_percent, fee_flat: settings.fee_flat, tax_percent: settings.tax_percent, tax_label: settings.tax_label }}
                            airwallexOn={!!airwallex?.configured}
                        />
                    )}

                    {tab === 'airwallex' && airwallex && (
                        <AirwallexSettings initial={airwallex} />
                    )}

                    {tab === 'ticketing' && (
                        <div className="grid gap-3">
                            <p className="text-sm text-muted-foreground">Choose which ticketing modes organizers can use when building an event. General admission is always available.</p>
                            <div className="flex items-center justify-between rounded-lg border border-border p-3 opacity-70">
                                <div><div className="text-sm font-medium">General admission</div><div className="text-xs text-muted-foreground">Free / paid / donation tickets. Always on.</div></div>
                                <Switch checked disabled onCheckedChange={() => {}} aria-label="General admission (always on)" />
                            </div>
                            <div className="flex items-center justify-between rounded-lg border border-border p-3">
                                <div><div className="text-sm font-medium">Reserved seating</div><div className="text-xs text-muted-foreground">Seat maps with a stage — for concerts &amp; theatres.</div></div>
                                <Switch checked={data.ticketing_modes.reserved} onCheckedChange={(v) => setMode('reserved', v)} />
                            </div>
                            <div className="flex items-center justify-between rounded-lg border border-border p-3">
                                <div><div className="text-sm font-medium">Table management</div><div className="text-xs text-muted-foreground">Banquet tables with capacity &amp; auto-assign — for dinners &amp; galas.</div></div>
                                <Switch checked={data.ticketing_modes.tables} onCheckedChange={(v) => setMode('tables', v)} />
                            </div>
                        </div>
                    )}

                    {tab === 'organizers' && (
                        <div className="grid gap-3 rounded-xl border border-border p-4">
                            <div className="flex items-start justify-between gap-4">
                                <div>
                                    <h2 className="text-sm font-semibold">Approve organizers automatically</h2>
                                    <p className="mt-0.5 text-sm text-muted-foreground">
                                        {data.organizer_auto_approve
                                            ? 'On: anyone who applies to host is approved straight away and can create events at once. You’re notified of each new organizer, and can still reject them from Organizers.'
                                            : 'Off: every application waits for you to approve it under Organizers before they can create events.'}
                                    </p>
                                </div>
                                <Switch checked={data.organizer_auto_approve} onCheckedChange={(v) => setData('organizer_auto_approve', v)} aria-label="Approve organizers automatically" />
                            </div>
                            <p className="text-xs text-muted-foreground">Saves with the <strong>Save changes</strong> button above. Applications already waiting are not approved by turning this on — approve those under Organizers.</p>
                        </div>
                    )}
                    {tab === 'organizers' && buyerNotes && (
                        <div className="mt-4"><BuyerNotesSettings initial={buyerNotes} /></div>
                    )}

                    {tab === 'regions' && (
                        <RegionsSettings initial={regions} catalog={regionCatalog} areas={regionAreas} events={regionEvents} />
                    )}

                    {tab === 'general' && (
                        <div className="grid gap-8">
                            <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                                {/* Announcement banner / modal (saved with Settings) */}
                                <div className="grid content-start gap-3 rounded-xl border border-border p-4">
                                    <div className="flex items-center justify-between gap-3">
                                        <h2 className="flex items-center gap-2 text-sm font-semibold"><Megaphone className="size-4" /> Site announcement</h2>
                                        <Switch checked={data.announcement.active} onCheckedChange={(v) => setAnnounce('active', v)} aria-label="Show announcement" />
                                    </div>
                                    <p className="text-sm text-muted-foreground">A banner or first-load modal shown across the public site. Toggle it on, then edit — saving re-shows it for everyone.</p>
                                    <div className={`grid gap-3 transition-opacity ${data.announcement.active ? '' : 'pointer-events-none opacity-50'}`}>
                                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                            <Field label="Style"><AppSelect value={data.announcement.style} onChange={(v) => setAnnounce('style', v)} options={[{ value: 'banner', label: 'Top banner' }, { value: 'modal', label: 'Popup modal' }]} /></Field>
                                            <Field label="Tone"><AppSelect value={data.announcement.level} onChange={(v) => setAnnounce('level', v)} options={[{ value: 'info', label: 'Info' }, { value: 'success', label: 'Success' }, { value: 'warning', label: 'Warning' }]} /></Field>
                                        </div>
                                        <Field label="Title"><input className={input} value={data.announcement.title} onChange={(e) => setAnnounce('title', e.target.value)} placeholder="Big news!" /></Field>
                                        <Field label="Message"><textarea rows={2} className={area} value={data.announcement.body} onChange={(e) => setAnnounce('body', e.target.value)} /></Field>
                                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                            <Field label="Button label"><input className={input} value={data.announcement.cta_label} onChange={(e) => setAnnounce('cta_label', e.target.value)} placeholder="Learn more" /></Field>
                                            <Field label="Button link"><input className={input} value={data.announcement.cta_url} onChange={(e) => setAnnounce('cta_url', e.target.value)} placeholder="/en-my/all/" /></Field>
                                        </div>
                                    </div>
                                    <p className="text-xs text-muted-foreground">Announcement saves with the <strong>Save changes</strong> button above.</p>
                                </div>

                                {/* Broadcast — separate one-shot push to inboxes */}
                                <div className="grid content-start gap-3 rounded-xl border border-border bg-muted/20 p-4">
                                    <h2 className="flex items-center gap-2 text-sm font-semibold"><Send className="size-4" /> Send a broadcast</h2>
                                    <p className="text-sm text-muted-foreground">Push a notification to the bell inbox of a group of users. Sends immediately.</p>
                                    <Field label="Audience"><AppSelect value={broadcast.data.audience} onChange={(v) => broadcast.setData('audience', v)} options={[{ value: 'all', label: 'Everyone' }, { value: 'organizers', label: 'Organizers' }, { value: 'buyers', label: 'Buyers' }, { value: 'admins', label: 'Admins' }]} /></Field>
                                    <Field label="Title"><input className={input} value={broadcast.data.title} onChange={(e) => broadcast.setData('title', e.target.value)} placeholder="Scheduled maintenance" /></Field>
                                    <Field label="Message"><textarea rows={2} className={area} value={broadcast.data.body} onChange={(e) => broadcast.setData('body', e.target.value)} /></Field>
                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <Field label="Link (optional)"><input className={input} value={broadcast.data.url} onChange={(e) => broadcast.setData('url', e.target.value)} placeholder="/premium" /></Field>
                                        <Field label="Tone"><AppSelect value={broadcast.data.level} onChange={(v) => broadcast.setData('level', v)} options={[{ value: 'info', label: 'Info' }, { value: 'success', label: 'Success' }, { value: 'warning', label: 'Warning' }]} /></Field>
                                    </div>
                                    <div>
                                        <Button type="button" onClick={() => broadcast.post('/admin/broadcast', { preserveScroll: true, onSuccess: () => broadcast.reset('title', 'body', 'url') })} disabled={broadcast.processing || !broadcast.data.title.trim()}>
                                            <Send className="size-4" /> {broadcast.processing ? 'Sending…' : 'Send broadcast'}
                                        </Button>
                                    </div>
                                </div>
                            </div>

                            {/* Divider between the messaging tools and the general options */}
                            <div className="border-t border-border pt-6">
                                <h2 className="mb-4 flex items-center gap-2 text-sm font-semibold"><LifeBuoy className="size-4" /> Support &amp; documents</h2>
                                <div className="grid gap-4">
                                    <Field label="Support email" hint="Shown to users who need help."><input type="email" className={input} value={data.support_email} onChange={(e) => setData('support_email', e.target.value)} placeholder="support@droprsvp.com" /></Field>

                                    <Link href="/admin/site/receipt" className="flex items-center justify-between rounded-lg border border-border p-3 transition-colors hover:border-foreground/30 hover:bg-muted/40">
                                        <div className="flex items-center gap-3">
                                            <span className="flex size-9 items-center justify-center rounded-lg bg-muted"><ReceiptText className="size-4" /></span>
                                            <div><div className="text-sm font-medium">Receipt &amp; invoice template</div><div className="text-xs text-muted-foreground">Branding, content and layout of the PDF buyers download.</div></div>
                                        </div>
                                        <span className="text-sm font-medium text-muted-foreground">Open editor →</span>
                                    </Link>
                                </div>
                            </div>

                            {/* User permissions — superadmin controls which admin sections staff can access. */}
                            {isSuperadmin && (
                                <div className="border-t border-border pt-6">
                                    <h2 className="mb-1 flex items-center gap-2 text-sm font-semibold"><ShieldCheck className="size-4" /> User permissions</h2>
                                    <p className="mb-4 text-sm text-muted-foreground">Choose which admin sections <strong>Staff</strong> accounts can open. Superadmins always have full access and this list.</p>
                                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                        {permissionSections.map((s) => {
                                            const on = perms.data.permissions.staff.includes(s.key);

                                            return (
                                                <label key={s.key} className="flex cursor-pointer items-center justify-between rounded-lg border border-border p-3">
                                                    <span className="text-sm font-medium">{s.label}</span>
                                                    <Switch checked={on} onCheckedChange={() => togglePerm(s.key)} aria-label={s.label} />
                                                </label>
                                            );
                                        })}
                                    </div>
                                    <div className="mt-4">
                                        <Button type="button" onClick={() => perms.post('/admin/settings/permissions', { preserveScroll: true })} disabled={perms.processing}>
                                            {perms.processing ? 'Saving…' : 'Save permissions'}
                                        </Button>
                                    </div>
                                </div>
                            )}
                        </div>
                    )}

                    {tab === 'search' && (
                        <div className="grid gap-3">
                            <div className="flex items-center gap-2 text-sm font-medium"><Flame className="size-4 text-[#f5924a]" /> Trending keywords</div>
                            <p className="text-sm text-muted-foreground">Pin your own “what’s hot” terms — they show first (with a fire icon) in the global search box, combined with system suggestions.</p>
                            <TagInput value={data.trending_keywords} onChange={(v) => setData('trending_keywords', v)} placeholder="Type a keyword, press Enter…" />
                        </div>
                    )}

                </section>
            </div>
        </>
    );
}

Settings.layout = { breadcrumbs: [{ title: 'Settings', href: '/admin/settings' }] };
