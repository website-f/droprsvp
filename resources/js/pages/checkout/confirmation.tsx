import { Head, Link, router, usePage } from '@inertiajs/react';
import { CheckCircle2, Clock, KeyRound, Ticket } from 'lucide-react';
import { useEffect } from 'react';
import { PurchaseEvent } from '@/components/analytics-events';
import { Wordmark } from '@/components/brand';
import { Button } from '@/components/ui/button';
import { money } from '@/lib/money';
import { region } from '@/lib/routes';

interface OrderView {
    reference: string; status: string; currency: string; total: number;
    buyer_name?: string; buyer_email?: string;
    /** An admin's payment test (Admin → Payment tests). */
    is_test?: boolean;
    event: { title: string; slug: string; when: string | null; venue_name: string | null; is_online: boolean };
    items: Array<{ name: string; quantity: number; line_total: number }>;
    tickets?: Array<{ qr_token: string; attendee_name: string | null; status: string; qr?: string }>;
}

export default function CheckoutConfirmation({ order, analytics }: { order: OrderView; analytics: Record<string, unknown> | null }) {
    const paid = order.status === 'paid';
    const { auth, branding } = usePage().props;

    // "This page will update once it's done" — it never did. The gateway often
    // returns the buyer a few seconds before the payment settles, and the page
    // sat on "Payment processing" until they refreshed by hand (so their
    // tickets looked missing, and the purchase was never reported). Poll the
    // order instead; each poll also reconciles with the gateway on the server.
    // Gives up after ~3 minutes, by when a refresh or the emailed tickets take over.
    useEffect(() => {
        if (order.status !== 'pending') {
            return;
        }

        let tries = 0;
        const timer = window.setInterval(() => {
            tries += 1;

            if (tries > 45) {
                window.clearInterval(timer);

                return;
            }

            router.reload({ only: ['order', 'analytics', 'pending'] });
        }, 4000);

        return () => window.clearInterval(timer);
    }, [order.status]);

    return (
        <>
            <PurchaseEvent payload={analytics} reference={order.reference} />
            <Head title={paid ? 'You’re going!' : 'Order received'} />
            <div className="min-h-screen bg-background text-foreground">
                <header className="border-b border-border">
                    <div className="mx-auto max-w-2xl px-6 py-4">
                        <Link href="/" aria-label="DropRSVP home"><Wordmark height={branding?.auth_height ?? 32} /></Link>
                    </div>
                </header>

                <main className="mx-auto max-w-2xl px-6 py-12">
                    <div className="flex flex-col items-center text-center">
                        {paid ? <CheckCircle2 className="size-12" /> : <Clock className="size-12 text-muted-foreground" />}
                        <h1 className="mt-4 text-2xl font-bold tracking-tight">
                            {paid ? 'You’re going!' : 'Payment processing'}
                        </h1>
                        <p className="mt-2 text-sm text-muted-foreground">
                            {paid
                                ? `Your tickets for ${order.event.title} are confirmed. A copy has been sent to your email.`
                                : 'We’ve received your order and are confirming your payment. This page will update once it’s done.'}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">Order {order.reference}</p>
                    </div>

                    <div className="mt-8 rounded-2xl border border-border bg-card p-5 shadow-sm">
                        <div className="font-semibold">{order.event.title}</div>
                        {order.event.when && <div className="mt-1 text-xs text-muted-foreground">{order.event.when}</div>}
                        <div className="mt-1 text-xs text-muted-foreground">{order.event.is_online ? 'Online event' : order.event.venue_name}</div>

                        <div className="my-4 h-px bg-border" />
                        <div className="grid gap-2 text-sm">
                            {order.items.map((i, idx) => (
                                <div key={idx} className="flex justify-between">
                                    <span className="text-muted-foreground">{i.quantity} × {i.name}</span>
                                    <span>{money(i.line_total, order.currency)}</span>
                                </div>
                            ))}
                        </div>
                        <div className="my-4 h-px bg-border" />
                        <div className="flex justify-between font-semibold"><span>Total paid</span><span>{money(order.total, order.currency)}</span></div>
                    </div>

                    {paid && order.tickets && order.tickets.length > 0 && (
                        <div className="mt-6 rounded-2xl border border-border bg-card p-5 shadow-sm">
                            <div className="mb-1 flex items-center gap-2 font-semibold"><Ticket className="size-4" /> Your tickets ({order.tickets.length})</div>
                            {order.tickets.length > 1 && (
                                <p className="mb-3 text-sm text-muted-foreground">One QR code per person — each guest shows their own at the door. Forward each ticket’s link to the person it’s for.</p>
                            )}
                            <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                {order.tickets.map((t, i) => (
                                    <li key={t.qr_token} className="flex flex-col items-center gap-2 rounded-xl border border-border p-4 text-sm">
                                        <div className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Ticket {i + 1} of {order.tickets!.length}</div>
                                        {t.qr && <div className="rounded-lg bg-white p-2 [&_svg]:block [&_svg]:size-32" dangerouslySetInnerHTML={{ __html: t.qr }} />}
                                        <span className="font-medium">{t.attendee_name ?? 'Guest'}</span>
                                        <Link href={`/tickets/${t.qr_token}`} className="font-medium underline underline-offset-4">Open ticket</Link>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    {/* An account checkout made for them. Asked here, after the
                        tickets, rather than as a wall in front of them. */}
                    {paid && auth?.must_set_password && (
                        <div className="mt-6 flex flex-col gap-3 rounded-2xl border border-border bg-muted/30 p-5 sm:flex-row sm:items-center sm:justify-between">
                            <div className="flex items-start gap-3">
                                <KeyRound className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                                <div className="text-sm">
                                    <div className="font-medium">Choose a password</div>
                                    <div className="text-muted-foreground">So you can sign in next time and find these tickets again.</div>
                                </div>
                            </div>
                            <Button asChild variant="outline" size="sm" className="shrink-0"><Link href="/set-password">Set password</Link></Button>
                        </div>
                    )}

                    <div className="mt-8 flex flex-wrap justify-center gap-3">
                        {order.is_test && <Button asChild><Link href="/admin/payment-tests">Back to payment tests</Link></Button>}
                        {auth?.user && !order.is_test && <Button asChild><Link href="/my/tickets">My tickets</Link></Button>}
                        <Button asChild variant="outline"><Link href={`/${region()}/e/${order.event.slug}/`}>Back to event</Link></Button>
                    </div>
                </main>
            </div>
        </>
    );
}
