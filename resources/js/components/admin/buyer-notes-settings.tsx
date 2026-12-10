import { useForm } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';

interface Override { id: number; name: string; email: string; enabled: boolean }
interface Found { id: number; name: string; email: string }

/**
 * "Notes for the organizer" at checkout — on or off for everyone, and the
 * other way round for chosen organizers (one who doesn't want seat or table
 * requests they can't honour, say).
 */
export function BuyerNotesSettings({ initial }: { initial: { default: boolean; overrides: Override[] } }) {
    const form = useForm<{ default: boolean; overrides: Override[] }>({ default: initial.default, overrides: initial.overrides ?? [] });
    const { data, setData, processing } = form;
    const [q, setQ] = useState('');
    const [found, setFound] = useState<Found[]>([]);

    // Organizer search (the same lookup as "Record a payout").
    useEffect(() => {
        const term = q.trim();

        if (term.length < 2) {
            return;
        }

        const ctrl = new AbortController();
        const t = setTimeout(() => {
            fetch(`/admin/payouts/organizers?q=${encodeURIComponent(term)}`, { headers: { Accept: 'application/json' }, signal: ctrl.signal })
                .then((r) => (r.ok ? r.json() : []))
                .then((rows: Found[]) => setFound(rows))
                .catch(() => {});
        }, 250);

        return () => {
            clearTimeout(t);
            ctrl.abort();
        };
    }, [q]);

    const add = (o: Found) => {
        if (!data.overrides.some((x) => x.id === o.id)) {
            // Added as the opposite of the default — that's why you'd add them.
            setData('overrides', [...data.overrides, { id: o.id, name: o.name, email: o.email, enabled: !data.default }]);
        }

        setQ('');
        setFound([]);
    };

    const shown = q.trim().length >= 2 ? found : [];

    return (
        <div className="grid gap-3 rounded-xl border border-border p-4">
            <div className="flex items-start justify-between gap-4">
                <div>
                    <h2 className="text-sm font-semibold">“Notes for the organizer” at checkout</h2>
                    <p className="mt-0.5 text-sm text-muted-foreground">
                        {data.default
                            ? 'On: buyers can leave the organizer a note (dietary needs, a question…). Turn it off for organizers below who don’t want requests they can’t honour, like seats or tables.'
                            : 'Off: no notes box at checkout, except for organizers you turn it on for below.'}
                    </p>
                </div>
                <Switch checked={data.default} onCheckedChange={(v) => setData('default', v)} aria-label="Notes for the organizer, for everyone" />
            </div>

            <div className="rounded-lg border border-border">
                <div className="border-b border-border px-3 py-2 text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    Organizers set differently ({data.overrides.length})
                </div>
                {data.overrides.length === 0 && <p className="px-3 py-4 text-sm text-muted-foreground">None — every organizer follows the switch above.</p>}
                <ul className="divide-y divide-border">
                    {data.overrides.map((o) => (
                        <li key={o.id} className="flex items-center gap-3 px-3 py-2">
                            <div className="min-w-0 flex-1">
                                <div className="truncate text-sm font-medium">{o.name}</div>
                                <div className="truncate text-xs text-muted-foreground">{o.email}</div>
                            </div>
                            <span className="text-xs text-muted-foreground">{o.enabled ? 'Notes on' : 'Notes off'}</span>
                            <Switch checked={o.enabled} onCheckedChange={(v) => setData('overrides', data.overrides.map((x) => (x.id === o.id ? { ...x, enabled: v } : x)))} aria-label={`Notes for ${o.name}`} />
                            <button type="button" aria-label={`Remove ${o.name}`} title="Follow the default again" onClick={() => setData('overrides', data.overrides.filter((x) => x.id !== o.id))}
                                className="flex size-7 items-center justify-center rounded-md text-muted-foreground hover:bg-accent hover:text-foreground"><X className="size-4" /></button>
                        </li>
                    ))}
                </ul>
                <div className="relative border-t border-border p-2">
                    <label className="flex h-9 items-center gap-2 rounded-lg border border-input px-2.5">
                        <Search className="size-4 shrink-0 text-muted-foreground" />
                        <input aria-label="Find an organizer" className="w-full bg-transparent text-sm outline-none" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Add an organizer — search name, business or email…" />
                    </label>
                    {shown.length > 0 && (
                        <ul className="absolute inset-x-2 top-full z-10 mt-1 max-h-60 overflow-y-auto rounded-lg border border-border bg-popover shadow-lg">
                            {shown.map((o) => (
                                <li key={o.id}>
                                    <button type="button" onClick={() => add(o)} className="flex w-full flex-col items-start px-3 py-2 text-left hover:bg-accent">
                                        <span className="text-sm font-medium">{o.name}</span>
                                        <span className="text-xs text-muted-foreground">{o.email}</span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </div>

            <div className="flex justify-end">
                <Button type="button" disabled={processing} onClick={() => form.post('/admin/settings/buyer-notes', { preserveScroll: true })}>Save checkout notes</Button>
            </div>
        </div>
    );
}
