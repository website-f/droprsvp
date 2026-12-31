import { Head, useForm } from '@inertiajs/react';
import { Globe, ImageUp, Loader2, Plus, Store, X } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import { Wordmark } from '@/components/brand';
import { SocialIcon } from '@/components/social-icons';
import { AppSelect } from '@/components/ui/app-select';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { uploadImageWithToast } from '@/lib/upload';
import { cn } from '@/lib/utils';

interface Application {
    business_name: string; email: string | null; links: LinkRow[]; phone: string | null; bio: string | null; country?: string | null;
    poster: string | null; gallery: string[]; status: string | null; reason: string | null;
}

interface LinkRow { type: string; value: string }
interface Platform { value: string; label: string; hosts: string[] }
interface Country { code: string; name: string; flag: string; enabled: boolean }

/** The platform a pasted link is on, from its host; null for any other site. */
function detectPlatform(value: string, platforms: Platform[]): string | null {
    const typed = value.trim();
    let host = '';

    try {
        host = new URL(/^[a-z][a-z0-9+.-]*:/i.test(typed) ? typed : `https://${typed}`).hostname.toLowerCase();
    } catch {
        return null;
    }

    return platforms.find((p) => p.hosts.some((h) => host === h || host.endsWith(`.${h}`)))?.value ?? null;
}

const field = 'h-11 w-full rounded-xl border border-input bg-card px-3.5 text-sm outline-none transition-[color,box-shadow] focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/20';
const area = 'w-full rounded-xl border border-input bg-card px-3.5 py-2.5 text-sm outline-none transition-[color,box-shadow] focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/20';

export default function OrganizerApply({ application, platforms, countries = [] }: { application: Application; platforms: Platform[]; countries?: Country[] }) {
    const form = useForm({
        business_name: application.business_name ?? '',
        email: application.email ?? '',
        phone: application.phone ?? '',
        country: application.country ?? '',
        links: (application.links?.length ? application.links : [{ type: 'website', value: '' }]) as LinkRow[],
        bio: application.bio ?? '',
        poster: application.poster ?? '',
        gallery: application.gallery ?? [],
    });
    const { data, setData, processing, errors } = form;
    const posterRef = useRef<HTMLInputElement>(null);
    const galleryRef = useRef<HTMLInputElement>(null);
    const [busy, setBusy] = useState<'poster' | 'gallery' | null>(null);

    const pickPoster = async (file?: File) => {
        if (!file) {
            return;
        }

        setBusy('poster');
        const url = await uploadImageWithToast(file);

        if (url) {
            setData('poster', url);
        }

        setBusy(null);
    };
    const pickGallery = async (files: FileList | null) => {
        if (!files?.length) {
            return;
        }

        const room = 8 - data.gallery.length;

        if (room <= 0) {
            toast.error('You can add up to 8 gallery images.');

            return;
        }

        const picked = [...files];

        if (picked.length > room) {
            toast.error(`Only ${room} more image${room === 1 ? '' : 's'} can be added.`);
        }

        setBusy('gallery');

        try {
            const results = await Promise.all(picked.slice(0, room).map((f) => uploadImageWithToast(f)));
            const urls = results.filter((u): u is string => u !== null);

            if (urls.length > 0) {
                setData('gallery', [...data.gallery, ...urls].slice(0, 8));
            }
        } finally {
            setBusy(null);
        }
    };

    const typeOptions = [{ value: 'website', label: 'Website' }, ...platforms.map((p) => ({ value: p.value, label: p.label }))];
    const linkError = (i: number) => (errors as Record<string, string | undefined>)[`links.${i}.value`];

    const setLink = (i: number, patch: Partial<LinkRow>) => {
        setData('links', data.links.map((row, idx) => {
            if (idx !== i) {
                return row;
            }

            const next = { ...row, ...patch };

            // An Instagram/TikTok/… link pasted into a row still on "Website"
            // switches the row to that platform, so it shows with its logo.
            if (patch.value !== undefined && next.type === 'website') {
                next.type = detectPlatform(patch.value, platforms) ?? 'website';
            }

            return next;
        }));
    };

    // A new row starts on the first kind not used yet.
    const addLink = () => {
        const used = new Set(data.links.map((l) => l.type));
        const type = typeOptions.find((o) => !used.has(o.value))?.value ?? 'website';
        setData('links', [...data.links, { type, value: '' }]);
    };

    const placeholderFor = (type: string) => {
        const fixed: Record<string, string> = { website: 'yourbrand.com', whatsapp: '+60 12-345 6789', linkedin: 'linkedin.com/company/yourbrand' };

        return fixed[type] ?? `@yourbrand or ${platforms.find((p) => p.value === type)?.hosts[0] ?? ''}/yourbrand`;
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/host/apply');
    };

    return (
        <>
            <Head title="Vendor application" />
            <div className="flex min-h-screen flex-col bg-muted/30">
                <header className="flex items-center justify-between px-6 py-5">
                    <Wordmark className="h-8" />
                </header>

                <div className="mx-auto w-full max-w-xl flex-1 px-6 pb-16">
                    <span className="flex size-12 items-center justify-center rounded-2xl bg-foreground text-background"><Store className="size-6" /></span>
                    <h1 className="mt-5 text-2xl font-bold tracking-tight sm:text-3xl">{application.status === 'rejected' ? 'Update your application' : 'Apply to host events'}</h1>
                    <p className="mt-1.5 text-sm text-muted-foreground">Tell us about your business. We review every application and will be in touch by email or phone.</p>

                    {application.status === 'rejected' && application.reason && (
                        <div className="mt-5 rounded-xl border border-destructive/30 bg-destructive/10 p-4 text-sm">
                            <div className="font-medium text-destructive">Your previous application wasn’t approved</div>
                            <p className="mt-1 text-muted-foreground">{application.reason}</p>
                            <p className="mt-1 text-muted-foreground">Update your details below and re-submit.</p>
                        </div>
                    )}

                    <form onSubmit={submit} className="mt-7 grid gap-4">
                        <div className="grid gap-1.5">
                            <Label htmlFor="business_name">Business / organizer name <span aria-hidden className="text-destructive">*</span></Label>
                            <input id="business_name" required className={field} value={data.business_name} onChange={(e) => setData('business_name', e.target.value)} />
                            {errors.business_name && <p className="text-xs text-destructive">{errors.business_name}</p>}
                        </div>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="grid gap-1.5">
                                <Label htmlFor="email">Contact email <span aria-hidden className="text-destructive">*</span></Label>
                                <input id="email" type="email" required className={field} inputMode="email" value={data.email} onChange={(e) => setData('email', e.target.value)} placeholder="bookings@yourbrand.com" />
                                {errors.email && <p className="text-xs text-destructive">{errors.email}</p>}
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="phone">Contact phone <span aria-hidden className="text-destructive">*</span></Label>
                                <input id="phone" required className={field} inputMode="tel" value={data.phone} onChange={(e) => setData('phone', e.target.value)} placeholder="+60 12-345 6789" />
                                {errors.phone && <p className="text-xs text-destructive">{errors.phone}</p>}
                            </div>
                        </div>
                        {countries.length > 0 && (
                            <div className="grid gap-1.5">
                                <Label htmlFor="country">Country you run events in</Label>
                                <select id="country" className={field} value={data.country} onChange={(e) => setData('country', e.target.value)}>
                                    {countries.some((c) => c.enabled) && (
                                        <optgroup label="On DropRSVP">
                                            {countries.filter((c) => c.enabled).map((c) => <option key={c.code} value={c.code}>{c.flag} {c.name}</option>)}
                                        </optgroup>
                                    )}
                                    <optgroup label="Other countries">
                                        {countries.filter((c) => !c.enabled).map((c) => <option key={c.code} value={c.code}>{c.flag} {c.name}</option>)}
                                    </optgroup>
                                </select>
                                <p className="text-xs text-muted-foreground">Your events are listed in this country and sold in its currency. Only we can change it once you’re approved.</p>
                                {errors.country && <p className="text-xs text-destructive">{errors.country}</p>}
                            </div>
                        )}
                        <div className="grid gap-1.5">
                            <Label>Website &amp; social media (optional)</Label>
                            <p className="-mt-0.5 text-xs text-muted-foreground">Add as many as you have. Paste a link or type your @handle.</p>
                            <div className="grid gap-2">
                                {data.links.map((row, i) => (
                                    <div key={i} className="grid gap-1">
                                        <div className="flex items-center gap-2">
                                            <AppSelect
                                                value={row.type}
                                                onChange={(type) => setLink(i, { type })}
                                                options={typeOptions}
                                                className="w-32 shrink-0 rounded-xl bg-card sm:w-40"
                                                aria-label={`Link ${i + 1} type`}
                                            />
                                            <div className="relative min-w-0 flex-1">
                                                <span className="pointer-events-none absolute top-1/2 left-3.5 -translate-y-1/2 text-muted-foreground">
                                                    {row.type === 'website' ? <Globe className="size-4" /> : <SocialIcon platform={row.type} className="size-4" />}
                                                </span>
                                                <input
                                                    className={cn(field, 'pl-10')}
                                                    inputMode="url"
                                                    autoCapitalize="none"
                                                    autoCorrect="off"
                                                    aria-label={`Link ${i + 1}`}
                                                    value={row.value}
                                                    onChange={(e) => setLink(i, { value: e.target.value })}
                                                    placeholder={placeholderFor(row.type)}
                                                />
                                            </div>
                                            {data.links.length > 1 && (
                                                <button type="button" aria-label={`Remove link ${i + 1}`} onClick={() => setData('links', data.links.filter((_, idx) => idx !== i))} className="flex size-9 shrink-0 items-center justify-center rounded-lg text-muted-foreground hover:bg-accent hover:text-foreground">
                                                    <X className="size-4" />
                                                </button>
                                            )}
                                        </div>
                                        {linkError(i) && <p className="text-xs text-destructive">{linkError(i)}</p>}
                                    </div>
                                ))}
                            </div>
                            {data.links.length < typeOptions.length && (
                                <Button type="button" variant="outline" size="sm" className="w-max" onClick={addLink}><Plus className="size-3.5" /> Add another link</Button>
                            )}
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="bio">About your events</Label>
                            <textarea id="bio" rows={3} className={area} value={data.bio} onChange={(e) => setData('bio', e.target.value)} placeholder="What kind of events do you run?" />
                        </div>

                        {/* Poster */}
                        <div className="grid gap-1.5">
                            <Label>Poster (optional)</Label>
                            <input ref={posterRef} type="file" accept="image/*" className="hidden" onChange={(e) => pickPoster(e.target.files?.[0])} />
                            {data.poster ? (
                                <div className="relative w-40 overflow-hidden rounded-xl border border-border">
                                    <img src={data.poster} alt="Poster" className="aspect-[3/4] w-full object-cover" />
                                    <button type="button" onClick={() => setData('poster', '')} className="absolute right-1 top-1 flex size-6 items-center justify-center rounded-full bg-foreground/80 text-background"><X className="size-3.5" /></button>
                                </div>
                            ) : (
                                <Button type="button" variant="outline" size="sm" className="w-max" disabled={busy === 'poster'} onClick={() => posterRef.current?.click()}>
                                    {busy === 'poster' ? <Loader2 className="size-3.5 animate-spin" /> : <ImageUp className="size-3.5" />} Upload poster
                                </Button>
                            )}
                        </div>

                        {/* Gallery */}
                        <div className="grid gap-1.5">
                            <Label>Gallery (optional, up to 8)</Label>
                            <input ref={galleryRef} type="file" accept="image/*" multiple className="hidden" onChange={(e) => pickGallery(e.target.files)} />
                            <div className="flex flex-wrap gap-2">
                                {data.gallery.map((g, i) => (
                                    <div key={i} className="relative size-20 overflow-hidden rounded-lg border border-border">
                                        <img src={g} alt="" className="size-full object-cover" />
                                        <button type="button" onClick={() => setData('gallery', data.gallery.filter((_, idx) => idx !== i))} className="absolute right-0.5 top-0.5 flex size-5 items-center justify-center rounded-full bg-foreground/80 text-background"><X className="size-3" /></button>
                                    </div>
                                ))}
                                {data.gallery.length < 8 && (
                                    <button type="button" onClick={() => galleryRef.current?.click()} disabled={busy === 'gallery'} className="flex size-20 items-center justify-center rounded-lg border border-dashed border-border text-muted-foreground hover:border-foreground/40">
                                        {busy === 'gallery' ? <Loader2 className="size-5 animate-spin" /> : <ImageUp className="size-5" />}
                                    </button>
                                )}
                            </div>
                        </div>

                        <Button type="submit" size="lg" className="mt-2" disabled={processing}>Submit application</Button>
                    </form>
                </div>
            </div>
        </>
    );
}
