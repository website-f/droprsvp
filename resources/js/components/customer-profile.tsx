import { Mail, MapPin, MessageCircle, MessageSquareText, Phone, Receipt, Ticket, UserRound } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Detail, initials, Section, whatsappUrl } from '@/components/attendee-profile';
import { Badge } from '@/components/ui/badge';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { money } from '@/lib/money';

interface Answer { label: string; answer: string | null }
interface Attendee { name: string; email: string | null; type: string | null; status: string; answers: Answer[] }
interface CustomerOrder {
    reference: string; event: string; event_slug: string; date: string | null; status: string;
    tickets: number; items: { name: string; quantity: number }[];
    total: number; discount: number; code: string | null; refunded: number; currency: string;
    notes: string | null; attendees: Attendee[];
}
interface CustomerDetail {
    customer: {
        name: string; email: string; phone: string | null; city: string | null; state: string | null;
        gender: string | null; birth_year: number | null; age: number | null; age_band: string | null; source: string | null;
        consent: { subscribed: boolean; since: string | null } | null;
    };
    orders: CustomerOrder[];
}

/**
 * Everything one customer told you across all your events, opened from the
 * Customers list. Fetched on open — the list itself stays one light row per
 * person — and laid out like the attendee profile: who they are, then each
 * order with the answers given for every ticket in it.
 */
export function CustomerProfile({ email, onClose }: { email: string | null; onClose: () => void }) {
    // Keyed by the email it was loaded for, so switching customers never flashes the last one.
    const [result, setResult] = useState<{ email: string; data: CustomerDetail | null } | null>(null);
    const data = result && result.email === email ? result.data : null;
    const failed = !!result && result.email === email && !result.data;

    useEffect(() => {
        if (!email) {
            return;
        }

        const controller = new AbortController();

        fetch(`/host/customers/detail?email=${encodeURIComponent(email)}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: controller.signal,
        })
            .then((res) => (res.ok ? res.json() : Promise.reject(new Error(String(res.status)))))
            .then((json: CustomerDetail) => setResult({ email, data: json }))
            .catch((e: unknown) => {
                if (!(e instanceof DOMException && e.name === 'AbortError')) {
                    setResult({ email, data: null });
                }
            });

        return () => controller.abort();
    }, [email]);

    const c = data?.customer;
    const wa = c?.phone ? whatsappUrl(c.phone) : null;
    const place = c?.city ? [c.city, c.state && c.state !== c.city ? c.state : null].filter(Boolean).join(', ') : null;
    const age = c?.age != null ? `${c.age}` : c?.age_band;
    const summary = [c?.gender, age, place].filter(Boolean).join(' · ');

    return (
        <Sheet open={!!email} onOpenChange={(o) => !o && onClose()}>
            <SheetContent side="right" className="w-full gap-0 overflow-y-auto p-0 sm:max-w-lg">
                <SheetHeader className="gap-0 border-b border-border p-5 pr-10 text-left">
                    <div className="flex items-start gap-3">
                        <span className="flex size-12 shrink-0 items-center justify-center rounded-full bg-foreground text-base font-bold text-background">
                            {initials(c?.name ?? email ?? '')}
                        </span>
                        <div className="min-w-0 flex-1">
                            <SheetTitle className="text-lg break-words">{c?.name ?? 'Customer'}</SheetTitle>
                            <SheetDescription className="mt-0.5 [overflow-wrap:anywhere]">
                                {c ? summary || 'No profile details given' : email}
                            </SheetDescription>
                            {c && (
                                <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                    <Badge variant="outline">{data.orders.length} order{data.orders.length === 1 ? '' : 's'}</Badge>
                                    {c.consent && (
                                        <Badge variant={c.consent.subscribed ? 'default' : 'secondary'}>
                                            {c.consent.subscribed ? 'Gets your emails' : 'Unsubscribed'}
                                        </Badge>
                                    )}
                                </div>
                            )}
                        </div>
                    </div>
                </SheetHeader>

                {!data && !failed && (
                    <div className="flex items-center justify-center gap-2 p-10 text-sm text-muted-foreground"><Spinner /> Loading…</div>
                )}
                {failed && <p className="p-5 text-sm text-muted-foreground">Couldn't load this customer. Please try again.</p>}

                {c && data && (
                    <div className="grid gap-5 p-5">
                        <Section icon={<UserRound className="size-3.5" />} title="Contact">
                            <div className="grid gap-2">
                                <a href={`mailto:${c.email}`} className="flex min-w-0 items-center gap-2 rounded-lg border border-border px-3 py-2 text-sm font-medium hover:underline">
                                    <Mail className="size-4 shrink-0 text-muted-foreground" /><span className="truncate">{c.email}</span>
                                </a>
                                {c.phone && (
                                    <div className="flex items-center gap-2 rounded-lg border border-border px-3 py-2">
                                        <Phone className="size-4 shrink-0 text-muted-foreground" />
                                        <a href={`tel:${c.phone}`} className="min-w-0 flex-1 truncate text-sm font-medium hover:underline">{c.phone}</a>
                                        {wa && (
                                            <a href={wa} target="_blank" rel="noopener noreferrer" className="inline-flex shrink-0 items-center gap-1 rounded-full bg-emerald-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-emerald-700">
                                                <MessageCircle className="size-3" /> WhatsApp
                                            </a>
                                        )}
                                    </div>
                                )}
                            </div>
                        </Section>

                        <Section icon={<MapPin className="size-3.5" />} title="Profile">
                            <dl className="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                                <Detail label="Gender" value={c.gender} />
                                <Detail label="Age" value={c.age != null ? `${c.age} (born ${c.birth_year})` : c.age_band} />
                                <Detail label="City" value={c.city} />
                                <Detail label="State" value={c.state} />
                                <Detail label="Heard via" value={c.source} />
                                <Detail
                                    label="Marketing emails"
                                    value={c.consent ? `${c.consent.subscribed ? 'Subscribed' : 'Unsubscribed'}${c.consent.since ? ` · ${c.consent.since}` : ''}` : 'Not opted in'}
                                />
                            </dl>
                        </Section>

                        <Section icon={<Receipt className="size-3.5" />} title="Orders">
                            <ul className="grid gap-3">
                                {data.orders.map((o) => (
                                    <li key={o.reference} className="rounded-xl border border-border">
                                        <div className="flex items-start justify-between gap-3 border-b border-border px-3 py-2.5">
                                            <div className="min-w-0">
                                                <div className="font-medium break-words">{o.event}</div>
                                                <div className="text-xs text-muted-foreground">
                                                    {o.date ?? '—'} · <span className="font-mono">{o.reference}</span>
                                                </div>
                                            </div>
                                            <div className="shrink-0 text-right">
                                                <div className="font-semibold tabular-nums">{money(o.total, o.currency)}</div>
                                                <div className="text-xs text-muted-foreground">{o.tickets} ticket{o.tickets === 1 ? '' : 's'}</div>
                                            </div>
                                        </div>

                                        <div className="grid gap-2 px-3 py-2.5 text-sm">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                {o.status !== 'paid' && <Badge variant="destructive" className="capitalize">{o.status}</Badge>}
                                                {o.items.map((i, k) => (
                                                    <Badge key={k} variant="outline" className="max-w-full whitespace-normal break-words"><Ticket className="size-3" /> {i.name}{i.quantity > 1 ? ` ×${i.quantity}` : ''}</Badge>
                                                ))}
                                                {o.code && <Badge variant="outline" className="max-w-full whitespace-normal break-words">{o.code}{o.discount > 0 ? ` (−${money(o.discount, o.currency)})` : ''}</Badge>}
                                                {o.refunded > 0 && o.status === 'paid' && <Badge variant="secondary">Refunded {money(o.refunded, o.currency)}</Badge>}
                                            </div>

                                            {o.notes && (
                                                <p className="flex gap-1.5 rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-sm whitespace-pre-line break-words">
                                                    <MessageSquareText className="mt-0.5 size-3.5 shrink-0" /> <span className="min-w-0">{o.notes}</span>
                                                </p>
                                            )}

                                            {o.attendees.map((a, k) => (
                                                <div key={k} className="rounded-lg bg-muted/50 px-3 py-2">
                                                    <div className="flex flex-wrap items-baseline justify-between gap-x-2">
                                                        <span className="font-medium break-words">{a.name}</span>
                                                        {a.type && <span className="text-xs text-muted-foreground">{a.type}</span>}
                                                    </div>
                                                    {a.email && <div className="text-xs text-muted-foreground [overflow-wrap:anywhere]">{a.email}</div>}
                                                    {a.answers.length > 0 && (
                                                        <dl className="mt-1.5 grid gap-1">
                                                            {a.answers.map((q) => (
                                                                <div key={q.label} className="text-xs">
                                                                    <dt className="text-muted-foreground">{q.label}</dt>
                                                                    <dd className={`break-words ${q.answer ? 'font-medium text-foreground' : 'text-muted-foreground italic'}`}>{q.answer ?? 'Not answered'}</dd>
                                                                </div>
                                                            ))}
                                                        </dl>
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </Section>
                    </div>
                )}
            </SheetContent>
        </Sheet>
    );
}
