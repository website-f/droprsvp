import { Link, router, useForm } from '@inertiajs/react';
import { CheckCircle2, Copy, FlaskConical, PlugZap, Rocket, TriangleAlert } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';

type Env = 'sandbox' | 'production';

interface EnvForm {
    client_id: string; account_id: string; api_version: string;
    api_key_set: boolean; api_key_hint: string | null; webhook_secret_set: boolean; ready: boolean; webhook_url: string;
}
export interface AirwallexForm { enabled: boolean; env: Env; configured: boolean; problem?: string | null; sandbox: EnvForm; production: EnvForm }

interface EnvInput { client_id: string; account_id: string; api_version: string; api_key: string; webhook_secret: string; clear_api_key: boolean; clear_webhook_secret: boolean }

const input = 'h-10 w-full rounded-lg border border-input bg-card px-3 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/20';

const blank = (f: EnvForm): EnvInput => ({
    client_id: f.client_id ?? '', account_id: f.account_id ?? '', api_version: f.api_version ?? '',
    api_key: '', webhook_secret: '', clear_api_key: false, clear_webhook_secret: false,
});

const LABEL: Record<Env, { title: string; hint: string; icon: typeof Rocket }> = {
    sandbox: { title: 'Sandbox', hint: 'Testing only — Airwallex test cards, no real money. Keys come from your Airwallex sandbox login (“Log in to sandbox”).', icon: FlaskConical },
    production: { title: 'Production', hint: 'Live payments with real cards. Keys come from your normal Airwallex login.', icon: Rocket },
};

/**
 * Settings → Airwallex: card payments for events outside Malaysia (CHIP stays
 * for Malaysia). Sandbox and production credentials are kept side by side,
 * like test and live keys; "Use" picks which one checkout runs on. Keys are
 * saved encrypted and never shown again — only "saved ••••1234".
 */
export function AirwallexSettings({ initial }: { initial: AirwallexForm }) {
    const form = useForm<{ enabled: boolean; env: Env; sandbox: EnvInput; production: EnvInput }>({
        enabled: initial.enabled,
        env: initial.env,
        sandbox: blank(initial.sandbox),
        production: blank(initial.production),
    });
    const { data, setData, processing, errors } = form;
    const setEnv = (env: Env, patch: Partial<EnvInput>) => setData(env, { ...data[env], ...patch });

    const save = () => form.post('/admin/settings/airwallex', {
        preserveScroll: true,
        onSuccess: () => setData((d) => ({
            ...d,
            sandbox: { ...d.sandbox, api_key: '', webhook_secret: '', clear_api_key: false, clear_webhook_secret: false },
            production: { ...d.production, api_key: '', webhook_secret: '', clear_api_key: false, clear_webhook_secret: false },
        })),
    });

    const copy = async (text: string) => {
        try {
            await navigator.clipboard.writeText(text);
            toast.success('Webhook address copied.');
        } catch {
            toast.error('Couldn’t copy — select the address and copy it.');
        }
    };

    const active = LABEL[data.env];

    return (
        <div className="grid gap-5">
            {initial.problem && (
                <div className="flex items-start gap-2.5 rounded-lg bg-amber-100 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-200">
                    <TriangleAlert className="mt-0.5 size-4 shrink-0" />
                    <p><span className="font-medium">Events outside Malaysia can’t take payments yet.</span> {initial.problem} Fix it below, then save.</p>
                </div>
            )}
            <div className="grid gap-3 rounded-lg border border-border p-3">
                <div className="flex items-start justify-between gap-4">
                    <div>
                        <div className="flex items-center gap-2 text-sm font-medium">
                            Take payments through Airwallex outside Malaysia
                            {initial.configured && (
                                <span className={cn('inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs', initial.env === 'production' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300')}>
                                    <CheckCircle2 className="size-3" /> On · {initial.env === 'production' ? 'live' : 'sandbox (test cards)'}
                                </span>
                            )}
                        </div>
                        <p className="mt-0.5 text-xs text-muted-foreground">
                            Malaysia always uses CHIP. Every other country pays by card on Airwallex’s secure page, in its own currency. While this is off, paid tickets there can’t be bought.
                        </p>
                    </div>
                    <Switch checked={data.enabled} onCheckedChange={(v) => setData('enabled', v)} aria-label="Use Airwallex" />
                </div>

                <div className="grid gap-1.5">
                    <Label>Use</Label>
                    <div className="inline-flex w-fit rounded-lg border border-border p-0.5">
                        {(['sandbox', 'production'] as Env[]).map((env) => (
                            <button key={env} type="button" onClick={() => setData('env', env)}
                                className={cn('flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium transition-colors', data.env === env ? (env === 'production' ? 'bg-emerald-600 text-white' : 'bg-amber-500 text-white') : 'text-muted-foreground hover:text-foreground')}>
                                {(() => {
                                    const Icon = LABEL[env].icon;

                                    return <Icon className="size-3.5" />;
                                })()}
                                {LABEL[env].title}
                            </button>
                        ))}
                    </div>
                    <p className="text-xs text-muted-foreground">
                        Checkout uses <strong>{active.title}</strong>{data.env === 'sandbox' ? ' — buyers can only pay with Airwallex test cards, so don’t leave it on sandbox once you sell for real.' : ' — real cards, real money.'}
                        {' '}Orders already paid stay with the environment they were paid in, for refunds.
                    </p>
                </div>
            </div>

            {(['sandbox', 'production'] as Env[]).map((env) => {
                const saved = initial[env];
                const v = data[env];
                const Icon = LABEL[env].icon;
                const err = (k: string) => (errors as Record<string, string | undefined>)[`${env}.${k}`];

                return (
                    <section key={env} className={cn('grid gap-4 rounded-xl border p-4', data.env === env ? 'border-foreground/40' : 'border-border')}>
                        <div className="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <h3 className="flex items-center gap-2 text-sm font-semibold">
                                    <Icon className="size-4" /> {LABEL[env].title}
                                    {data.env === env && <span className="rounded-full bg-muted px-2 py-0.5 text-[11px] font-medium">in use</span>}
                                    {saved.ready && <span className="text-[11px] font-normal text-emerald-600">keys saved</span>}
                                </h3>
                                <p className="mt-0.5 text-xs text-muted-foreground">{LABEL[env].hint}</p>
                            </div>
                            <Button type="button" size="sm" variant="outline" disabled={processing || !saved.api_key_set}
                                onClick={() => router.post('/admin/settings/airwallex/test', { env }, { preserveScroll: true })}>
                                <PlugZap className="size-4" /> Test {LABEL[env].title.toLowerCase()}
                            </Button>
                        </div>

                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="grid gap-1.5">
                                <Label htmlFor={`aw-${env}-account`}>Account ID</Label>
                                <input id={`aw-${env}-account`} className={input} value={v.account_id} onChange={(e) => setEnv(env, { account_id: e.target.value })} placeholder="acct_…" autoComplete="off" />
                                {err('account_id') && <p className="text-xs text-destructive">{err('account_id')}</p>}
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor={`aw-${env}-client`}>Client ID</Label>
                                <input id={`aw-${env}-client`} className={input} value={v.client_id} onChange={(e) => setEnv(env, { client_id: e.target.value })} autoComplete="off" />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor={`aw-${env}-key`}>API key</Label>
                                <input id={`aw-${env}-key`} type="password" className={input} value={v.api_key} onChange={(e) => setEnv(env, { api_key: e.target.value })}
                                    placeholder={saved.api_key_set ? `Saved ${saved.api_key_hint ?? ''} — leave blank to keep` : 'Paste the API key'} autoComplete="new-password" />
                                {saved.api_key_set && (
                                    <label className="flex items-center gap-2 text-xs text-muted-foreground"><input type="checkbox" checked={v.clear_api_key} onChange={(e) => setEnv(env, { clear_api_key: e.target.checked })} /> Remove the saved key</label>
                                )}
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor={`aw-${env}-secret`}>Webhook secret</Label>
                                <input id={`aw-${env}-secret`} type="password" className={input} value={v.webhook_secret} onChange={(e) => setEnv(env, { webhook_secret: e.target.value })}
                                    placeholder={saved.webhook_secret_set ? 'Saved — leave blank to keep' : 'Paste the webhook secret'} autoComplete="new-password" />
                                {saved.webhook_secret_set && (
                                    <label className="flex items-center gap-2 text-xs text-muted-foreground"><input type="checkbox" checked={v.clear_webhook_secret} onChange={(e) => setEnv(env, { clear_webhook_secret: e.target.checked })} /> Remove the saved secret</label>
                                )}
                            </div>
                            <div className="grid gap-1.5 sm:col-span-2">
                                <Label>Webhook address for {LABEL[env].title.toLowerCase()}</Label>
                                <div className="flex gap-2">
                                    <input readOnly className={`${input} font-mono text-xs`} value={saved.webhook_url} onFocus={(e) => e.target.select()} />
                                    <Button type="button" variant="outline" onClick={() => copy(saved.webhook_url)}><Copy className="size-4" /> Copy</Button>
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    In {LABEL[env].title} Airwallex → Developer → Webhooks, add this address with <code>payment_intent.succeeded</code> and <code>checkout_session.completed</code>, then paste its secret above.
                                </p>
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor={`aw-${env}-version`}>API version <span className="font-normal text-muted-foreground">— optional</span></Label>
                                <input id={`aw-${env}-version`} className={input} value={v.api_version} onChange={(e) => setEnv(env, { api_version: e.target.value })} placeholder="2026-08-21" />
                                {err('api_version') && <p className="text-xs text-destructive">Use the format YYYY-MM-DD.</p>}
                            </div>
                        </div>
                    </section>
                );
            })}

            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-xs text-muted-foreground">
                    “Test” only checks the keys. To see a card charged, <Link href="/admin/payment-tests" className="font-medium text-foreground underline underline-offset-4">make a payment test</Link>.
                </p>
                <Button type="button" disabled={processing} onClick={save}>Save Airwallex</Button>
            </div>
        </div>
    );
}
