import { Head, Link, router } from '@inertiajs/react';
import { ArrowUpDown, CalendarCheck, CalendarDays, ChartColumn, Download, Eye, PiggyBank, Repeat, Search, ShoppingBag, Store, Ticket, UserPlus, Users, Wallet } from 'lucide-react';
import { useState } from 'react';
import { AnalyticsToolbar, AudienceFilters } from '@/components/analytics-toolbar';
import { BarsChart, CountArea, DonutChart, MetricToggle, PALETTE, RevenueBars, TrendChart } from '@/components/charts';
import type { ReachMetric } from '@/components/charts';
import { CheckoutFunnel } from '@/components/checkout-funnel';
import type { FunnelSummary } from '@/components/checkout-funnel';
import { GaTally } from '@/components/ga-tally';
import type { GaTallyData } from '@/components/ga-tally';
import type { Paginator } from '@/components/pagination';
import { Pagination } from '@/components/pagination';
import { ResponsiveTable } from '@/components/responsive-table';
import { AppSelect } from '@/components/ui/app-select';
import { Button } from '@/components/ui/button';

interface Slice { name: string; value: number }
interface Reach { date: string; impressions: number; clicks: number }
interface Payout { owed: number; paid: number; status: 'paid' | 'requested' | 'partial' | 'unpaid' | 'none'; label: string }
interface EventRow { slug: string; title: string; status: string; when: string | null; impressions: number; clicks: number; ctr: number; sold: number; revenue: number; profit?: number; payout?: Payout | null; abandoned: number }

const PAYOUT_TONE: Record<string, string> = {
    paid: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300',
    requested: 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300',
    partial: 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300',
    unpaid: 'bg-rose-100 text-rose-800 dark:bg-rose-950 dark:text-rose-300',
};
interface Paginated extends Paginator { data: EventRow[]; prev_page_url: string | null; next_page_url: string | null; current_page: number; last_page: number; total: number }
interface Filters { q: string; sort: string; dir: string; status: string; category: string; city: string; source: string; region?: string; period: string; from: string; to: string; periodLabel: string }
interface People {
    kpis: { total: number; new: number; organizers: number; customers: number; customers_window: number; repeat: number; repeat_rate: number };
    signups: { date: string; signups: number }[];
    checkoutType: Slice[];
    newVsReturning: Slice[];
}
interface Customer { name: string | null; email: string; phone: string | null; orders: number; events: number; spend: number; last: string | null }
interface Organizer { name: string; slug: string | null; events: number; live: number; orders: number; revenue: number; fees: number }
interface Props {
    funnel: FunnelSummary;
    people: People;
    topCustomers: Customer[];
    topOrganizers: Organizer[];
    gaTally: GaTallyData;
    kpis: { events: number; published: number; users: number; tickets: number; revenue: number; impressions: number; profit?: number; profit_breakdown?: { fees: number; boosts: number; premium: number } };
    reach: Reach[];
    revenue: { date: string; revenue: number }[];
    topEvents: Slice[];
    demographics: { gender: Slice[]; age: Slice[]; source: Slice[] };
    events: Paginated;
    filters: Filters;
    statusOptions: string[];
    categoryOptions: { value: string; label: string }[];
    cityOptions: string[];
    sourceOptions: { value: string; label: string }[];
    regionOptions?: { value: string; label: string }[];
    exportUrl: string;
}

const rm = (n: number) => `RM ${n.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

function Kpi({ icon: Icon, label, value, tint, hint }: { icon: typeof Eye; label: string; value: string; tint: string; hint?: string }) {
    return (
        <div className="rounded-2xl border border-border bg-card p-4 shadow-sm" title={hint}>
            <span className="flex size-9 items-center justify-center rounded-xl" style={{ backgroundColor: `${tint}1f`, color: tint }}><Icon className="size-4" /></span>
            <div className="mt-3 break-words text-2xl font-bold tracking-tight">{value}</div>
            <div className="text-xs text-muted-foreground">{label}</div>
        </div>
    );
}

function Panel({ title, children }: { title: string; children: React.ReactNode }) {
    return (
        <section className="rounded-2xl border border-border bg-card p-5 shadow-sm">
            <h2 className="mb-4 text-sm font-semibold">{title}</h2>
            {children}
        </section>
    );
}

function Th({ label, k, activeSort, onSort, className = '' }: { label: string; k?: string; activeSort?: string; onSort?: (k: string) => void; className?: string }) {
    return (
        <th className={`px-3 py-2 text-left font-medium ${className}`}>
            {k && onSort ? (
                <button onClick={() => onSort(k)} className={`inline-flex items-center gap-1 hover:text-foreground ${activeSort === k ? 'text-foreground' : ''}`}>
                    {label} <ArrowUpDown className="size-3" />
                </button>
            ) : label}
        </th>
    );
}

export default function AdminAnalytics({ funnel, people, topCustomers, topOrganizers, gaTally, kpis, reach, revenue, topEvents, demographics, events, filters, statusOptions, categoryOptions, cityOptions, sourceOptions, regionOptions = [], exportUrl }: Props) {
    const [q, setQ] = useState(filters.q);
    const [metric, setMetric] = useState<ReachMetric>('both');

    // The date-range window params — the toolbar owns these; everything else keeps them.
    const windowParams: Record<string, string> = filters.period === 'custom'
        ? { period: 'custom', from: filters.from, to: filters.to }
        : { period: filters.period };
    const windowQs = new URLSearchParams(windowParams).toString();
    // All non-window filters currently in effect (passed to the toolbar to preserve).
    const extra: Record<string, string> = {
        ...(q ? { q } : {}),
        ...(filters.status ? { status: filters.status } : {}),
        ...(filters.category ? { category: filters.category } : {}),
        ...(filters.city ? { city: filters.city } : {}),
        ...(filters.source ? { source: filters.source } : {}),
        ...(filters.region ? { region: filters.region } : {}),
        ...(filters.sort !== 'created_at' ? { sort: filters.sort } : {}),
        ...(filters.dir !== 'desc' ? { dir: filters.dir } : {}),
    };

    const nav = (overrides: Record<string, string | undefined>) => {
        const merged: Record<string, string | undefined> = { ...windowParams, ...extra, ...overrides };
        const clean: Record<string, string> = {};

        for (const [k, v] of Object.entries(merged)) {
            if (v) {
                clean[k] = v;
            }
        }

        router.get('/admin/analytics', clean, { preserveScroll: true, preserveState: true });
    };

    const search = (e: React.FormEvent) => {
        e.preventDefault();
        nav({ q: q || undefined });
    };
    const sortBy = (key: string) => {
        const dir = filters.sort === key && filters.dir === 'desc' ? 'asc' : 'desc';
        nav({ sort: key, dir });
    };

    return (
        <>
            <Head title="Analytics" />
            <div className="mx-auto w-full max-w-6xl flex-1 p-4">
                <div className="mb-6 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <h1 className="mb-1 text-2xl font-bold tracking-tight">Platform analytics</h1>
                        <p className="text-sm text-muted-foreground">Everything happening across DropRSVP.</p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <AudienceFilters path="/admin/analytics" city={filters.city} source={filters.source} cities={cityOptions} sources={sourceOptions} region={filters.region} regions={regionOptions} />
                        <AnalyticsToolbar path="/admin/analytics" filters={filters} extra={extra} />
                    </div>
                </div>

                {/* Every card follows the period and the filters above. */}
                <p className="mb-2 text-xs text-muted-foreground">Showing {filters.periodLabel}{filters.region || filters.city || filters.source ? ' · filtered' : ''}</p>
                <div className="grid grid-cols-2 gap-4 sm:grid-cols-4 lg:grid-cols-7">
                    <Kpi icon={CalendarDays} label="New events" value={kpis.events.toLocaleString()} tint={PALETTE[0]} hint="Events created in this period" />
                    <Kpi icon={CalendarCheck} label="Published" value={kpis.published.toLocaleString()} tint={PALETTE[2]} hint="Of those, now live" />
                    <Kpi icon={Users} label="New users" value={kpis.users.toLocaleString()} tint={PALETTE[4]} hint="Signed up in this period" />
                    <Kpi icon={Ticket} label="Tickets sold" value={kpis.tickets.toLocaleString()} tint={PALETTE[3]} hint="Tickets from orders paid in this period" />
                    <Kpi icon={Wallet} label="Revenue" value={rm(kpis.revenue)} tint={PALETTE[6]} hint="Ticket sales paid in this period, less refunds" />
                    <Kpi icon={PiggyBank} label="Platform profit" value={rm(kpis.profit ?? 0)} tint={PALETTE[1]}
                        hint={kpis.profit_breakdown ? `Fees ${rm(kpis.profit_breakdown.fees)} · Boosts ${rm(kpis.profit_breakdown.boosts)} · Premium ${rm(kpis.profit_breakdown.premium)}` : undefined} />
                    <Kpi icon={Eye} label="Impressions" value={kpis.impressions.toLocaleString()} tint={PALETTE[5]} />
                </div>
                {kpis.profit_breakdown && (
                    <p className="mt-2 text-xs text-muted-foreground">
                        Profit = ticket fees {rm(kpis.profit_breakdown.fees)} + event boosts {rm(kpis.profit_breakdown.boosts)} + premium {rm(kpis.profit_breakdown.premium)}.
                    </p>
                )}

                <div className="mt-6 grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <section className="rounded-2xl border border-border bg-card p-5 shadow-sm">
                        <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                            <h2 className="text-sm font-semibold">Reach · {filters.periodLabel}</h2>
                            <MetricToggle value={metric} onChange={setMetric} />
                        </div>
                        <TrendChart data={reach} metric={metric} />
                    </section>
                    <Panel title={`Revenue · ${filters.periodLabel}`}><RevenueBars data={revenue} /></Panel>
                </div>

                {/* Where buyers drop out */}
                <div className="mt-4">
                    <CheckoutFunnel data={funnel} title={`Checkout funnel · ${filters.periodLabel}`} abandonedHref={`/admin/analytics/abandoned?${windowQs}`} />
                </div>

                {/* The books vs Google Analytics */}
                <div className="mt-4">
                    <GaTally data={gaTally} periodLabel={filters.periodLabel} />
                </div>

                <div className="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <Panel title="Top events by revenue"><BarsChart data={topEvents} color={PALETTE[6]} height={260} /></Panel>
                    <Panel title="Audience age"><BarsChart data={demographics.age} color={PALETTE[2]} height={260} /></Panel>
                    <Panel title="Audience gender"><DonutChart data={demographics.gender} /></Panel>
                    <Panel title="Traffic sources"><DonutChart data={demographics.source} /></Panel>
                </div>

                {/* People: sign-ups, customers, organizers */}
                <h2 className="mb-3 mt-8 text-base font-semibold">People</h2>
                <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
                    <Kpi icon={Users} label="Total users" value={people.kpis.total.toLocaleString()} tint={PALETTE[4]} />
                    <Kpi icon={UserPlus} label={`New sign-ups · ${filters.periodLabel}`} value={people.kpis.new.toLocaleString()} tint={PALETTE[0]} />
                    <Kpi icon={Store} label="Organizers" value={people.kpis.organizers.toLocaleString()} tint={PALETTE[1]} />
                    <Kpi icon={ShoppingBag} label="Customers (ever)" value={people.kpis.customers.toLocaleString()} tint={PALETTE[6]} />
                    <Kpi icon={ShoppingBag} label={`Bought · ${filters.periodLabel}`} value={people.kpis.customers_window.toLocaleString()} tint={PALETTE[2]} />
                    <Kpi icon={Repeat} label={`Repeat customers · ${people.kpis.repeat_rate}%`} value={people.kpis.repeat.toLocaleString()} tint={PALETTE[5]} />
                </div>
                <div className="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-3">
                    <Panel title={`Sign-ups · ${filters.periodLabel}`}><CountArea data={people.signups} dataKey="signups" name="Sign-ups" /></Panel>
                    <Panel title="New vs returning buyers"><DonutChart data={people.newVsReturning} /></Panel>
                    <Panel title="Member vs guest checkout"><DonutChart data={people.checkoutType} /></Panel>
                </div>

                <div className="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <section className="rounded-2xl border border-border bg-card shadow-sm">
                        <h2 className="border-b border-border p-4 text-sm font-semibold">Top customers · {filters.periodLabel}</h2>
                        <ResponsiveTable>
                            <table className="w-full text-sm">
                                <thead className="text-xs text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2 text-left font-medium">Customer</th>
                                        <th className="px-3 py-2 text-right font-medium">Orders</th>
                                        <th className="px-3 py-2 text-right font-medium">Events</th>
                                        <th className="px-3 py-2 text-right font-medium">Spent</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {topCustomers.length === 0 && <tr><td colSpan={4} className="px-3 py-8 text-center text-muted-foreground">No purchases in this period.</td></tr>}
                                    {topCustomers.map((c) => (
                                        <tr key={c.email} className="border-t border-border/60 hover:bg-muted/40">
                                            <td className="max-w-[220px] px-3 py-2">
                                                <div className="truncate font-medium">{c.name || c.email}</div>
                                                <div className="truncate text-xs text-muted-foreground">{c.email}{c.last ? ` · last ${c.last}` : ''}</div>
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">{c.orders}</td>
                                            <td className="px-3 py-2 text-right tabular-nums">{c.events}</td>
                                            <td className="px-3 py-2 text-right font-medium tabular-nums">{rm(c.spend)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </ResponsiveTable>
                    </section>
                    <section className="rounded-2xl border border-border bg-card shadow-sm">
                        <h2 className="border-b border-border p-4 text-sm font-semibold">Top organizers · {filters.periodLabel}</h2>
                        <ResponsiveTable>
                            <table className="w-full text-sm">
                                <thead className="text-xs text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2 text-left font-medium">Organizer</th>
                                        <th className="px-3 py-2 text-right font-medium">Events</th>
                                        <th className="px-3 py-2 text-right font-medium">Orders</th>
                                        <th className="px-3 py-2 text-right font-medium">Revenue</th>
                                        <th className="px-3 py-2 text-right font-medium">Platform fee</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {topOrganizers.length === 0 && <tr><td colSpan={5} className="px-3 py-8 text-center text-muted-foreground">No sales in this period.</td></tr>}
                                    {topOrganizers.map((o) => (
                                        <tr key={o.slug ?? o.name} className="border-t border-border/60 hover:bg-muted/40">
                                            <td className="max-w-[200px] px-3 py-2">
                                                <div className="truncate font-medium">{o.name}</div>
                                                <div className="text-xs text-muted-foreground">{o.live} live now</div>
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">{o.events}</td>
                                            <td className="px-3 py-2 text-right tabular-nums">{o.orders}</td>
                                            <td className="px-3 py-2 text-right font-medium tabular-nums">{rm(o.revenue)}</td>
                                            <td className="px-3 py-2 text-right tabular-nums text-muted-foreground">{rm(o.fees)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </ResponsiveTable>
                    </section>
                </div>

                {/* Advanced events table — scales past the old dropdown */}
                <section className="mt-8 rounded-2xl border border-border bg-card shadow-sm">
                    <div className="flex flex-col gap-3 border-b border-border p-4">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <h2 className="flex items-center gap-2 text-sm font-semibold"><ChartColumn className="size-4" /> All events <span className="text-muted-foreground">({events.total.toLocaleString()})</span></h2>
                            <div className="flex items-center gap-2">
                                <form onSubmit={search} className="relative">
                                    <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                                    <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Search events…" className="h-9 w-44 rounded-lg border border-input bg-card pl-8 pr-3 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/20 sm:w-56" />
                                </form>
                                <Button asChild variant="outline" size="sm"><a href={exportUrl}><Download className="size-4" /> Export CSV</a></Button>
                            </div>
                        </div>
                        {/* Advanced filters — status + category (the window applies from the toolbar above) */}
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-xs font-medium text-muted-foreground">Filter:</span>
                            <div className="w-40"><AppSelect value={filters.status || 'all'} onChange={(v) => nav({ status: v === 'all' ? undefined : v })} options={[{ value: 'all', label: 'All statuses' }, ...statusOptions.map((s) => ({ value: s, label: s.charAt(0).toUpperCase() + s.slice(1) }))]} /></div>
                            <div className="w-44"><AppSelect value={filters.category || 'all'} onChange={(v) => nav({ category: v === 'all' ? undefined : v })} options={[{ value: 'all', label: 'All categories' }, ...categoryOptions]} /></div>
                            {(filters.status || filters.category || filters.q) && (
                                <button type="button" onClick={() => {
 setQ(''); router.get('/admin/analytics', windowParams, { preserveScroll: true, preserveState: true }); 
}} className="text-xs font-medium text-muted-foreground underline-offset-2 hover:text-foreground hover:underline">Clear filters</button>
                            )}
                        </div>
                    </div>

                    <ResponsiveTable>
                        <table className="w-full min-w-[820px] text-sm">
                            <thead className="border-b border-border text-xs text-muted-foreground">
                                <tr>
                                    <Th label="Event" k="title" activeSort={filters.sort} onSort={sortBy} />
                                    <Th label="Status" />
                                    <Th label="Date" />
                                    <Th label="Impressions" k="impressions" activeSort={filters.sort} onSort={sortBy} className="text-right" />
                                    <Th label="Clicks" className="text-right" />
                                    <Th label="CTR" className="text-right" />
                                    <Th label="Sold" k="sold" activeSort={filters.sort} onSort={sortBy} className="text-right" />
                                    <Th label="Revenue" k="revenue" activeSort={filters.sort} onSort={sortBy} className="text-right" />
                                    <Th label="Our profit" k="profit" activeSort={filters.sort} onSort={sortBy} className="text-right" />
                                    <Th label="Organizer payout" />
                                    <Th label="Abandoned" k="abandoned" activeSort={filters.sort} onSort={sortBy} className="text-right" />
                                    <th className="px-3 py-2" />
                                </tr>
                            </thead>
                            <tbody>
                                {events.data.length === 0 && (
                                    <tr><td colSpan={12} className="px-3 py-10 text-center text-muted-foreground">No events match your search.</td></tr>
                                )}
                                {events.data.map((e) => (
                                    <tr key={e.slug} className="border-b border-border/60 last:border-0 hover:bg-muted/40">
                                        <td className="max-w-[220px] truncate px-3 py-2 font-medium">{e.title}</td>
                                        <td className="px-3 py-2"><span className="rounded-full bg-muted px-2 py-0.5 text-xs capitalize text-muted-foreground">{e.status}</span></td>
                                        <td className="whitespace-nowrap px-3 py-2 text-muted-foreground">{e.when ?? '—'}</td>
                                        <td className="px-3 py-2 text-right tabular-nums">{e.impressions.toLocaleString()}</td>
                                        <td className="px-3 py-2 text-right tabular-nums">{e.clicks.toLocaleString()}</td>
                                        <td className="px-3 py-2 text-right tabular-nums">{e.ctr}%</td>
                                        <td className="px-3 py-2 text-right tabular-nums">{e.sold.toLocaleString()}</td>
                                        <td className="px-3 py-2 text-right font-medium tabular-nums">{rm(e.revenue)}</td>
                                        <td className="px-3 py-2 text-right tabular-nums text-emerald-700 dark:text-emerald-400">{rm(e.profit ?? 0)}</td>
                                        <td className="whitespace-nowrap px-3 py-2">
                                            {e.payout && e.payout.status !== 'none'
                                                ? (
                                                    <span title={`Owed ${rm(e.payout.owed)} · paid ${rm(e.payout.paid)}`} className={`rounded-full px-2 py-0.5 text-xs font-medium ${PAYOUT_TONE[e.payout.status] ?? 'bg-muted'}`}>
                                                        {e.payout.label}{e.payout.status === 'partial' ? ` · ${rm(e.payout.paid)} of ${rm(e.payout.owed)}` : ''}
                                                    </span>
                                                )
                                                : <span className="text-muted-foreground">—</span>}
                                        </td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {e.abandoned > 0
                                                ? <Link href={`/admin/analytics/abandoned?${windowQs}&event=${encodeURIComponent(e.slug)}`} className="text-rose-600 hover:underline dark:text-rose-400">{e.abandoned.toLocaleString()}</Link>
                                                : <span className="text-muted-foreground">0</span>}
                                        </td>
                                        <td className="px-3 py-2 text-right"><Button asChild size="sm" variant="outline"><Link href={`/admin/analytics/${e.slug}?${windowQs}`}>View analytics</Link></Button></td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </ResponsiveTable>

                    <Pagination paginator={events} noun="events" className="border-t border-border p-3" />
                </section>
            </div>
        </>
    );
}

AdminAnalytics.layout = {
    breadcrumbs: [{ title: 'Analytics', href: '/admin/analytics' }],
};
