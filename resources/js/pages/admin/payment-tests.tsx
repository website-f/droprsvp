import { Head, Link, router, useForm, usePoll } from '@inertiajs/react';
import { Check, Clock, CreditCard, ExternalLink, FlaskConical, Plus, RefreshCw, Trash2, TriangleAlert, Undo2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { PaymentBadge } from '@/components/payment-badge';
import type { PaymentInfo } from '@/components/payment-badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { SearchableSelect } from '@/components/ui/searchable-select';
import { currencySymbol, money } from '@/lib/money';
import { cn } from '@/lib/utils';

interface Gateway { key: string; label: string; mode: 'live' | 'sandbox' | 'fake' | 'off' }
interface Place { region: string; name: string; flag: string; currency: string; suggested: number; max: number; gateway: Gateway }
interface TestOrder {
    reference: string; status: string; total: number; currency: string; gateway: Gateway; method: PaymentInfo | null;
    started: string | null; sent_to_gateway: boolean; paid_at: string | null;
    expects_webhook: boolean; webhook_at: string | null; webhook_late: boolean;
    tickets: number; email: string | null; refunded: number; refunded_at: string | null;
}
interface Test {
    slug: string; title: string; region: string; flag: string; country: string; ticket_type_id: number | null;
    amount: number; currency: string; gateway: Gateway; created: string | null; ended: boolean; orders: TestOrder[];
}
interface Past { reference: string; title: string; total: number; refunded: number; currency: string; gateway: Gateway; payment_ref: string | null; paid_at: string | null; webhook: boolean }

const MODE: Record<Gateway['mode'], { label: string; note: string; tone: string }> = {
    live: { label: 'Live', note: 'Charges a real card or bank account.', tone: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' },
    sandbox: { label: 'Sandbox', note: 'Pay with an Airwallex test card. No real money moves.', tone: 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300' },
    off: { label: 'Not set up', note: 'Nobody can pay in this country until Airwallex is set up.', tone: 'bg-destructive/10 text-destructive' },
    fake: { label: 'Development', note: 'Pays instantly without a gateway. No real money moves.', tone: 'bg-muted text-muted-foreground' },
};

function GatewayBadge({ gateway }: { gateway: Gateway }) {
    return (
        <span className={cn('inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium', MODE[gateway.mode].tone)}>
            {gateway.mode === 'fake' ? gateway.label : `${gateway.label} · ${MODE[gateway.mode].label}`}
        </span>
    );
}

type StepState = 'done' | 'waiting' | 'late' | 'todo';

const DOT: Record<StepState, string> = {
    done: 'bg-emerald-600 text-white',
    waiting: 'bg-muted text-foreground ring-2 ring-ring/30',
    late: 'bg-amber-500 text-white',
    todo: 'bg-muted text-muted-foreground/60',
};

function Step({ state, title, note, last }: { state: StepState; title: string; note?: React.ReactNode; last?: boolean }) {
    const Icon = state === 'done' ? Check : state === 'late' ? TriangleAlert : Clock;

    return (
        <li className="relative flex gap-3 pb-5 last:pb-0 sm:flex-1 sm:flex-col sm:gap-2 sm:pb-0">
            {!last && <span aria-hidden="true" className={cn('absolute left-3 top-6 h-full w-px sm:left-6 sm:top-3 sm:h-px sm:w-full', state === 'done' ? 'bg-emerald-600/40' : 'bg-border')} />}
            <span className={cn('relative z-10 flex size-6 shrink-0 items-center justify-center rounded-full', DOT[state])}>
                <Icon className={cn('size-3.5', state === 'waiting' && 'motion-safe:animate-pulse')} />
            </span>
            <div className="min-w-0 sm:pr-3">
                <div className={cn('text-sm font-medium', state === 'todo' && 'text-muted-foreground')}>{title}</div>
                {note && <div className="mt-0.5 text-xs text-muted-foreground">{note}</div>}
            </div>
        </li>
    );
}

const isPaid = (o: TestOrder) => o.paid_at !== null;
/** Still moving: worth asking the server again. */
const underWay = (o: TestOrder) => (o.status === 'pending') || (isPaid(o) && o.expects_webhook && !o.webhook_at && !o.webhook_late);

function Progress({ order }: { order: TestOrder }) {
    const paid = isPaid(order);
    const gaveUp = !paid && order.status !== 'pending';

    return (
        <ol className="flex flex-col sm:flex-row">
            <Step state={order.sent_to_gateway ? 'done' : gaveUp ? 'todo' : 'waiting'} title="Payment page" note={order.sent_to_gateway ? `Opened at ${order.gateway.label}` : gaveUp ? 'Never opened' : 'Fill in the checkout form'} />
            <Step state={paid ? 'done' : order.sent_to_gateway && !gaveUp ? 'waiting' : 'todo'} title="Paid" note={paid ? order.paid_at : gaveUp ? 'Not paid' : 'Waiting for payment'} />
            {order.expects_webhook && (
                <Step
                    state={order.webhook_at ? 'done' : order.webhook_late ? 'late' : paid ? 'waiting' : 'todo'}
                    title="Webhook"
                    note={order.webhook_at ? `Received ${order.webhook_at}` : order.webhook_late ? 'Not received' : paid ? 'Usually takes a few seconds' : undefined}
                />
            )}
            <Step state={order.tickets > 0 ? 'done' : 'todo'} title="Ticket" note={order.tickets > 0 ? `Issued. Check the email to ${order.email}` : undefined} last={order.refunded <= 0} />
            {order.refunded > 0 && <Step state="done" title="Refunded" note={`${money(order.refunded, order.currency)}${order.refunded_at ? ` · ${order.refunded_at}` : ''}`} last />}
        </ol>
    );
}

function TestCard({ test, onRemove }: { test: Test; onRemove: () => void }) {
    const confirm = useConfirm();
    const [busy, setBusy] = useState<string | null>(null);
    const [latest, ...earlier] = test.orders;
    const amount = money(test.amount, test.currency);
    const opts = (key: string) => ({ preserveScroll: true, onStart: () => setBusy(key), onFinish: () => setBusy(null) });

    const pay = () => router.post(`/e/${test.slug}/checkout`, { items: [{ ticket_type_id: test.ticket_type_id, quantity: 1 }] }, opts('pay'));
    const check = (o: TestOrder) => router.post(`/admin/payment-tests/orders/${o.reference}/check`, {}, opts('check'));
    const refund = async (o: TestOrder) => {
        if (await confirm({ title: `Refund ${money(o.total - o.refunded, o.currency)}?`, description: `${o.gateway.label} sends it back to the card or account that paid. This also tests that refunds work.`, confirmText: 'Refund' })) {
            router.post(`/admin/payment-tests/orders/${o.reference}/refund`, {}, opts('refund'));
        }
    };

    const refundable = (o: TestOrder) => o.status === 'paid' && o.total - o.refunded > 0.001;
    const checkable = (o: TestOrder) => !isPaid(o) && o.sent_to_gateway;
    const allGood = latest && isPaid(latest) && latest.tickets > 0 && (!latest.expects_webhook || latest.webhook_at);

    return (
        <section className="rounded-xl border border-border bg-card shadow-sm">
            <header className="flex flex-col gap-3 border-b border-border p-4 sm:flex-row sm:items-start sm:justify-between sm:p-5">
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 className="font-semibold"><span aria-hidden="true">{test.flag}</span> {test.country} · {amount}</h2>
                        <GatewayBadge gateway={test.gateway} />
                    </div>
                    <p className="mt-1 text-xs text-muted-foreground">Created {test.created}. {MODE[test.gateway.mode].note}</p>
                </div>
                <div className="flex shrink-0 flex-wrap items-center gap-2">
                    <Button asChild variant="outline" size="sm"><a href={`/${test.region}/e/${test.slug}/`} target="_blank" rel="noreferrer">Event page <ExternalLink className="size-3.5" /></a></Button>
                    <Button variant="outline" size="sm" onClick={onRemove}><Trash2 className="size-3.5" /> Remove</Button>
                    {!test.ended && test.gateway.mode !== 'off' && <Button size="sm" className="max-sm:order-first max-sm:w-full" onClick={pay} disabled={busy !== null}><CreditCard className="size-3.5" /> {latest ? 'Pay again' : `Pay ${amount}`}</Button>}
                </div>
            </header>

            <div className="p-4 sm:p-5">
                {!latest ? (
                    <p className="text-sm text-muted-foreground">
                        {test.ended ? 'This test has passed its date. Remove it and create a new one.' : 'Not paid yet. Press Pay to go through checkout the way a customer does. Each step shows up here.'}
                    </p>
                ) : (
                    <div className="grid gap-4">
                        <Progress order={latest} />

                        {latest.webhook_late && (
                            <div className="flex items-start gap-2.5 rounded-lg bg-amber-100 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-200">
                                <TriangleAlert className="mt-0.5 size-4 shrink-0" />
                                <p>
                                    The payment worked, but {latest.gateway.label} never told us about it. A customer who closes the page right after paying could miss their ticket.
                                    {latest.gateway.key === 'airwallex' && <> Check the webhook address and secret in <Link href="/admin/settings?tab=airwallex" className="font-medium underline underline-offset-4">Settings → Airwallex</Link>.</>}
                                </p>
                            </div>
                        )}
                        {allGood && latest.refunded <= 0 && (
                            <p className="rounded-lg bg-emerald-100 p-3 text-sm text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200">Everything worked. Refund it to test refunds as well, or remove the test.</p>
                        )}

                        <div className="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-border pt-4 text-xs text-muted-foreground">
                            <span className="font-mono">{latest.reference}</span>
                            {latest.method && <PaymentBadge payment={latest.method} />}
                            <span>Started {latest.started}</span>
                            <div className="ml-auto flex flex-wrap gap-2">
                                {checkable(latest) && <Button variant="outline" size="sm" disabled={busy !== null} onClick={() => check(latest)}><RefreshCw className="size-3.5" /> Check with {latest.gateway.label}</Button>}
                                {isPaid(latest) && <Button asChild variant="outline" size="sm"><Link href={`/orders/${latest.reference}`}>View order</Link></Button>}
                                {refundable(latest) && <Button variant="outline" size="sm" disabled={busy !== null} onClick={() => refund(latest)}><Undo2 className="size-3.5" /> Refund</Button>}
                            </div>
                        </div>

                        {earlier.length > 0 && (
                            <details className="text-sm">
                                <summary className="cursor-pointer text-xs font-medium text-muted-foreground hover:text-foreground">Earlier attempts ({earlier.length})</summary>
                                <ul className="mt-2 divide-y divide-border rounded-lg border border-border">
                                    {earlier.map((o) => (
                                        <li key={o.reference} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-3 py-2 text-xs">
                                            <span className="font-mono">{o.reference}</span>
                                            <span className="text-muted-foreground">{o.started}</span>
                                            <span className="font-medium">{o.refunded > 0 ? 'Refunded' : isPaid(o) ? `Paid ${money(o.total, o.currency)}` : o.status === 'pending' ? 'Not paid yet' : 'Not paid'}</span>
                                            <div className="ml-auto flex gap-2">
                                                {checkable(o) && <Button variant="ghost" size="sm" disabled={busy !== null} onClick={() => check(o)}>Check</Button>}
                                                {refundable(o) && <Button variant="ghost" size="sm" disabled={busy !== null} onClick={() => refund(o)}>Refund</Button>}
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            </details>
                        )}
                    </div>
                )}
            </div>
        </section>
    );
}

function RemoveDialog({ test, onClose }: { test: Test | null; onClose: () => void }) {
    const [refund, setRefund] = useState(true);
    const [busy, setBusy] = useState(false);
    const owed = (test?.orders ?? []).filter((o) => o.status === 'paid').reduce((sum, o) => sum + o.total - o.refunded, 0);

    const remove = () => router.delete(`/admin/payment-tests/${test?.slug}`, {
        data: { refund },
        preserveScroll: true,
        onStart: () => setBusy(true),
        onFinish: () => {
            setBusy(false);
            onClose();
        },
    });

    return (
        <Dialog open={test !== null} onOpenChange={(open) => !open && !busy && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Remove this test?</DialogTitle>
                    <DialogDescription>The test event, its orders and tickets are deleted for good. A one-line record of any payment stays under Past payments.</DialogDescription>
                </DialogHeader>
                {owed > 0.001 && (
                    <label className="flex cursor-pointer items-start gap-3 rounded-lg border border-border p-3 text-sm">
                        <Checkbox checked={refund} onCheckedChange={(v) => setRefund(v === true)} className="mt-0.5" />
                        <span>
                            <span className="font-medium">Refund {money(owed, test?.currency)} first</span>
                            <span className="mt-0.5 block text-xs text-muted-foreground">Untick to leave the money in your gateway balance.</span>
                        </span>
                    </label>
                )}
                <DialogFooter className="gap-2 sm:gap-2">
                    <Button variant="outline" onClick={onClose} disabled={busy}>Cancel</Button>
                    <Button variant="destructive" onClick={remove} disabled={busy}>{busy ? 'Removing…' : owed > 0.001 && refund ? 'Refund and remove' : 'Remove test'}</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Admin → Payment tests: a hidden event that charges a small real amount, to
 * check a gateway end to end before (or while) customers use it.
 */
export default function PaymentTests({ tests, places, history, airwallexProblem }: { tests: Test[]; places: Place[]; history: Past[]; airwallexProblem?: string | null }) {
    // Start on a country Airwallex serves, when there is one: that is the
    // gateway worth proving. Singapore first, where "1" is about a dollar.
    const abroad = places.filter((p) => p.gateway.key === 'airwallex');
    const first = abroad.find((p) => p.region === 'en-sg') ?? abroad[0] ?? places[0];
    const { data, setData, post, processing, errors, clearErrors } = useForm({ region: first?.region ?? '', amount: String(first?.suggested ?? 1) });
    const place = places.find((p) => p.region === data.region) ?? first;
    const [removing, setRemoving] = useState<Test | null>(null);

    // Follow a payment as it happens (it may be going on in another tab).
    const live = tests.some((t) => t.orders.some(underWay));
    const { start, stop } = usePoll(4000, { only: ['tests'] }, { autoStart: false });
    useEffect(() => {
        if (!live) {
            return;
        }

        start();

        return stop;
        // eslint-disable-next-line react-hooks/exhaustive-deps -- start/stop are new functions on every render
    }, [live]);

    const choose = (region: string) => {
        const next = places.find((p) => p.region === region);
        clearErrors();
        setData({ region, amount: String(next?.suggested ?? 1) });
    };

    return (
        <>
            <Head title="Payment tests" />
            <div className="mx-auto w-full max-w-4xl flex-1 p-4">
                <div className="mb-6">
                    <h1 className="text-2xl font-bold tracking-tight">Payment tests</h1>
                    <p className="mt-1 max-w-2xl text-sm text-muted-foreground">
                        Create a hidden event with a small price and pay for it yourself. Only superadmins can open it, and it never appears in listings, reports or payouts.
                    </p>
                </div>

                {airwallexProblem && (
                    <div className="mb-6 flex items-start gap-2.5 rounded-lg bg-amber-100 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-200">
                        <TriangleAlert className="mt-0.5 size-4 shrink-0" />
                        <p>
                            <span className="font-medium">Countries outside Malaysia can’t take payments yet.</span> {airwallexProblem}{' '}
                            <Link href="/admin/settings?tab=airwallex" className="font-medium underline underline-offset-4">Open Airwallex settings</Link>
                        </p>
                    </div>
                )}

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        post('/admin/payment-tests', { preserveScroll: true });
                    }}
                    className="mb-6 rounded-xl border border-border bg-card p-4 shadow-sm sm:p-5"
                >
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-[minmax(0,1fr)_180px_auto] sm:items-end">
                        <div className="grid gap-1.5">
                            <Label htmlFor="pt-region">Country</Label>
                            <SearchableSelect id="pt-region" value={data.region} onChange={choose} searchPlaceholder="Type a country"
                                options={places.map((p) => ({ value: p.region, label: `${p.flag} ${p.name}`, hint: `${p.gateway.label}${p.gateway.mode === 'fake' ? '' : ` ${MODE[p.gateway.mode].label.toLowerCase()}`} · ${p.currency}` }))} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="pt-amount">Amount</Label>
                            <div className="flex h-10 items-center rounded-lg border border-input bg-card pl-3 focus-within:border-ring focus-within:ring-[3px] focus-within:ring-ring/20">
                                <span className="shrink-0 text-sm text-muted-foreground">{currencySymbol(place?.currency)}</span>
                                <input id="pt-amount" type="number" inputMode="decimal" min="0.01" step="0.01" max={place?.max} required value={data.amount} onChange={(e) => setData('amount', e.target.value)}
                                    className="h-full w-full min-w-0 bg-transparent px-2 text-sm outline-none" />
                            </div>
                        </div>
                        <Button type="submit" className="h-10" disabled={processing || !place}><Plus className="size-4" /> Create test event</Button>
                    </div>
                    {(errors.amount || errors.region) && <p className="mt-2 text-xs text-destructive">{errors.amount ?? errors.region}</p>}
                    {place && (
                        <p className="mt-3 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                            <GatewayBadge gateway={place.gateway} /> {MODE[place.gateway.mode].note} No tax or platform fee is added.
                        </p>
                    )}
                </form>

                <div className="grid gap-4">
                    {tests.length === 0 ? (
                        <div className="flex flex-col items-center rounded-xl border border-dashed border-border px-6 py-12 text-center">
                            <FlaskConical className="size-8 text-muted-foreground/60" />
                            <p className="mt-3 text-sm font-medium">No tests right now</p>
                            <p className="mt-1 max-w-sm text-sm text-muted-foreground">Pick a country and an amount above to make one.</p>
                        </div>
                    ) : tests.map((t) => <TestCard key={t.slug} test={t} onRemove={() => setRemoving(t)} />)}
                </div>

                {history.length > 0 && (
                    <section className="mt-8">
                        <h2 className="text-sm font-semibold">Past payments</h2>
                        <p className="mt-0.5 text-xs text-muted-foreground">From tests you have removed. The gateway ID finds each one in the gateway’s own dashboard.</p>
                        <ul className="mt-3 divide-y divide-border rounded-xl border border-border bg-card">
                            {history.map((h) => (
                                <li key={h.reference} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 text-sm">
                                    <span className="font-medium">{money(h.total, h.currency)}</span>
                                    <GatewayBadge gateway={h.gateway} />
                                    <span className="text-xs text-muted-foreground">{h.paid_at}</span>
                                    <span className="text-xs text-muted-foreground">{h.refunded > 0 ? 'Refunded' : 'Not refunded'}{h.gateway.mode !== 'fake' && !h.webhook ? ' · no webhook' : ''}</span>
                                    {h.payment_ref && <span className="min-w-0 truncate font-mono text-xs text-muted-foreground sm:ml-auto">{h.payment_ref}</span>}
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>

            <RemoveDialog key={removing?.slug ?? 'none'} test={removing} onClose={() => setRemoving(null)} />
        </>
    );
}

PaymentTests.layout = {
    breadcrumbs: [{ title: 'Payment tests', href: '/admin/payment-tests' }],
};
