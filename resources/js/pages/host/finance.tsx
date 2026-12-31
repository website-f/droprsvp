import { Head, Link } from '@inertiajs/react';
import { Banknote, CircleDollarSign, Clock, Landmark, TrendingUp, Wallet } from 'lucide-react';
import { ResponsiveTable } from '@/components/responsive-table';
import { Button } from '@/components/ui/button';
import { money } from '@/lib/money';

interface Balance {
    currency: string; other?: Record<string, number>;
    gross: number; fee_label: string;
    net: number; withdrawn: number; available: number; pending_clearance: number;
}
interface EventRow { slug: string; title: string; status: string; sold: number; gross: number; fee: number; net: number; currency: string }
interface Props { balance: Balance; feeLabel: string; events: EventRow[] }

function Stat({ icon: Icon, label, value, tint, hint }: { icon: typeof Wallet; label: string; value: string; tint: string; hint?: string }) {
    return (
        <div className="rounded-2xl border border-border bg-card p-4 shadow-sm">
            <span className="flex size-9 items-center justify-center rounded-xl" style={{ backgroundColor: `${tint}1f`, color: tint }}><Icon className="size-4" /></span>
            <div className="mt-3 text-2xl font-bold tabular-nums tracking-tight">{value}</div>
            <div className="text-xs text-muted-foreground">{label}</div>
            {hint && <div className="mt-0.5 text-[11px] text-muted-foreground">{hint}</div>}
        </div>
    );
}

export default function HostFinance({ balance, feeLabel, events }: Props) {
    const inBalance = (n: number) => money(n, balance.currency);
    // The figures up top are one currency; the table shows each event in its own.
    const counted = events.filter((e) => e.currency === balance.currency);
    const other = Object.entries(balance.other ?? {});

    return (
        <>
            <Head title="Finance" />
            <div className="mx-auto w-full max-w-5xl flex-1 p-4">
                <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight">Finance</h1>
                        <p className="text-sm text-muted-foreground">Your ticket sales, the platform fee ({feeLabel}) deducted from them, and what’s available to pay out.</p>
                    </div>
                    <Button asChild variant="outline"><Link href="/host/payouts"><Landmark className="size-4" /> Payouts</Link></Button>
                </div>

                <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
                    <Stat icon={TrendingUp} label="Ticket sales" value={inBalance(counted.reduce((s, e) => s + e.gross, 0))} tint="#6c63ff" hint="What buyers paid, after refunds" />
                    <Stat icon={CircleDollarSign} label="Platform fee" value={inBalance(counted.reduce((s, e) => s + e.fee, 0))} tint="#ff6584" hint="Deducted from your ticket sales" />
                    <Stat icon={Wallet} label="Net earnings" value={inBalance(balance.net)} tint="#22c55e" hint="Ticket sales minus the platform fee" />
                    <Stat icon={Banknote} label="Available to withdraw" value={inBalance(balance.available)} tint="#2ec4b6" />
                    <Stat icon={Clock} label="Held until events end" value={inBalance(balance.pending_clearance)} tint="#f5a524" hint="Clears once those events have taken place" />
                    <Stat icon={Landmark} label="Paid out / requested" value={inBalance(balance.withdrawn)} tint="#3b82f6" />
                </div>

                {other.length > 0 && <p className="mt-3 text-sm text-muted-foreground">You also have {other.map(([c, n]) => money(n, c)).join(' and ')} from sales in another currency. It is paid out separately.</p>}

                <div className="mt-8">
                    <h2 className="mb-3 text-sm font-semibold">Revenue by event</h2>
                    {events.length === 0 ? (
                        <p className="rounded-2xl border border-dashed border-border py-16 text-center text-sm text-muted-foreground">No revenue yet.</p>
                    ) : (
                        <ResponsiveTable className="rounded-2xl border border-border">
                            <table className="w-full min-w-[640px] text-sm">
                                <thead className="bg-muted/50 text-left text-xs uppercase tracking-wide text-muted-foreground">
                                    <tr>
                                        <th className="px-4 py-3 font-medium">Event</th>
                                        <th className="px-4 py-3 text-right font-medium">Sold</th>
                                        <th className="px-4 py-3 text-right font-medium">Gross</th>
                                        <th className="px-4 py-3 text-right font-medium">Fee</th>
                                        <th className="px-4 py-3 text-right font-medium">Net</th>
                                        <th className="px-4 py-3" />
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border">
                                    {events.map((e) => (
                                        <tr key={e.slug} className="hover:bg-muted/30">
                                            <td className="px-4 py-3">
                                                <div className="font-medium">{e.title}</div>
                                                <div className="text-xs capitalize text-muted-foreground">{e.status}</div>
                                            </td>
                                            <td className="px-4 py-3 text-right tabular-nums">{e.sold.toLocaleString()}</td>
                                            <td className="px-4 py-3 text-right tabular-nums">{money(e.gross, e.currency)}</td>
                                            <td className="px-4 py-3 text-right tabular-nums text-muted-foreground">− {money(e.fee, e.currency)}</td>
                                            <td className="px-4 py-3 text-right font-semibold tabular-nums">{money(e.net, e.currency)}</td>
                                            <td className="px-4 py-3 text-right">
                                                <Link href={`/host/invoices/events/${e.slug}`} className="text-xs font-medium text-muted-foreground hover:text-foreground">Invoices →</Link>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </ResponsiveTable>
                    )}
                    <p className="mt-3 text-xs text-muted-foreground">Net = gross − the platform fee ({feeLabel}). Available reflects matured events only; upcoming-event takings are held until the event has happened.</p>
                </div>
            </div>
        </>
    );
}

HostFinance.layout = {
    breadcrumbs: [{ title: 'Finance', href: '/host/finance' }],
};
