import type {FormDataConvertible} from '@inertiajs/core';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArmchairIcon, ArrowLeft, ImagePlus, LayoutGrid, Maximize2, Plus, Repeat2, Trash2 } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import { ArtworkPreview } from '@/components/artwork-preview';
import type { CustomField } from '@/components/custom-fields';
import { CustomFieldsBuilder } from '@/components/custom-fields-builder';
import { LayoutEditorOverlay, LayoutPreview } from '@/components/layout-editor-overlay';
import { usePrompt } from '@/components/prompt-dialog';
import { RichEditor } from '@/components/rich-editor';
import {  newSection } from '@/components/seat-layout-editor';
import type {LayoutSectionRow} from '@/components/seat-layout-editor';
import { newTable } from '@/components/table-layout-editor';
import type { PropRow, TableRow } from '@/components/table-layout-editor';
import { AppSelect } from '@/components/ui/app-select';
import { Button } from '@/components/ui/button';
import { DateTimePicker } from '@/components/ui/date-time-picker';
import { Label } from '@/components/ui/label';
import { SearchableSelect } from '@/components/ui/searchable-select';
import { Switch, SwitchField } from '@/components/ui/switch';
import { useUnsavedChanges } from '@/hooks/use-unsaved-changes';
import { currencySymbol } from '@/lib/money';
import { imageError, uploadImage, uploadImageWithToast } from '@/lib/upload';
import { cn } from '@/lib/utils';

interface Category { id: number; name: string }
interface City { name: string; slug: string; state: string }
interface SessionRow { id?: number; title: string; starts_at: string; ends_at: string; capacity: string }
interface TicketRow {
    id?: number; name: string; description: string; kind: 'paid' | 'free' | 'donation';
    price: string; compare_at_price: string; group_min: string; group_price: string; quantity: string; min_per_order: string; max_per_order: string;
    sales_start: string; sales_end: string; is_active: boolean;
}
type SectionRow = LayoutSectionRow;
interface SeatTemplate { id: number; name: string; data: Array<Partial<LayoutSectionRow> & { name: string; kind: 'seated' | 'ga' | 'stage' }> }
interface EventProp {
    slug: string; title: string; subtitle: string | null; category_id: number | null;
    description: string | null; cover_image: string | null; banner_image: string | null; gallery: string[] | null; custom_fields: unknown[] | null; visibility: string; timezone: string; region?: string;
    is_online: boolean; venue_name: string | null; venue_address: string | null; city: string | null; online_url: string | null;
    capacity: number | null; show_participants: boolean; show_reviews: boolean; daily_checkin?: boolean; refund_policy?: string; refund_policy_note?: string | null; seating_enabled: boolean;
    ticketing_mode?: 'general' | 'reserved' | 'tables'; auto_assign_tables?: boolean;
    table_choice?: boolean; table_choice_limit?: number | null; tables_per_ticket_type?: boolean;
    // *_local are the same instants in the EVENT's timezone, computed server-side
    // for the datetime-local inputs, which carry no timezone of their own.
    sessions: Array<{ id: number; title: string | null; starts_at: string | null; ends_at: string | null; starts_at_local?: string | null; ends_at_local?: string | null; capacity: number | null }>;
    discount_codes?: Array<{ id: number; code: string; kind: 'percent' | 'fixed'; value: string; min_subtotal: string | null; max_redemptions: number | null; starts_at: string | null; ends_at: string | null; starts_on?: string | null; ends_on?: string | null; is_active: boolean; is_public: boolean; redemptions: number }>;
    ticket_types: Array<{ id: number; name: string; description: string | null; kind: TicketRow['kind']; price: string; compare_at_price: string | null; group_min?: number | null; group_price?: string | null; quantity: number | null; min_per_order: number; max_per_order: number; sales_start: string | null; sales_end: string | null; is_active: boolean }>;
    seat_sections?: Array<{ id: number; name: string; color: string; kind: 'seated' | 'ga' | 'stage'; price: string; rows: number | null; cols: number | null; capacity: number | null; x: number; y: number; width: number | null; height: number | null; row_label_start: string; curve: number | null; rotation?: number | null }>;
    seating_tables?: Array<{ id: number; name: string; shape: 'round' | 'rect'; capacity: number; pos_x: number; pos_y: number; rotation?: number }>;
    props?: Array<{ id: number; kind: string; label: string | null; color: string | null; pos_x: number; pos_y: number; width: number; height: number; rotation: number }>;
}
type TicketingMode = 'general' | 'reserved' | 'tables';
interface TicketingModes { general: boolean; reserved: boolean; tables: boolean }

interface RegionOption { code: string; name: string; flag: string; country: string; timezone: string; area: string; default: boolean; zones: string[] }

/**
 * The region a NEW event starts in: the organizer's last event's region, else
 * the one whose country this browser's clock is in (auto-detected), else the
 * default region.
 */
function startingRegion(regions: RegionOption[], suggested: string | null): RegionOption | undefined {
    const byCode = (code: string | null) => regions.find((r) => r.code === code);
    let zone = '';

    try {
        zone = Intl.DateTimeFormat().resolvedOptions().timeZone ?? '';
    } catch {
        /* no Intl: fall through */
    }

    return byCode(suggested) ?? regions.find((r) => r.zones.includes(zone)) ?? regions.find((r) => r.default) ?? regions[0];
}

/** "2026-11-14" → "14 Nov 2026" (the date as picked; no timezone shift). */
const niceDate = (ymd: string) => {
    const [y, m, d] = ymd.split('-').map(Number);

    return y && m && d ? new Date(y, m - 1, d).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : ymd;
};

const field = 'h-11 w-full rounded-lg border border-input bg-card px-3 text-sm outline-none transition-[color,box-shadow] focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/20';
/**
 * Value for a datetime-local input.
 *
 * Prefers the *_local field the server computes in the EVENT's timezone. The
 * raw column is UTC, and slicing that fed the input a time 8 hours off for a
 * Malaysian event — which is the same confusion that made the public page show
 * 11pm for a 3pm session. Falls back to slicing for a value with no local
 * companion (a brand new, unsaved row).
 */
const dt = (v: string | null | undefined) => (v ? v.slice(0, 16) : '');

// Any shape is shown whole now (see ArtworkPreview), so this no longer pushes a
// 16:9 crop on organizers whose poster is an Instagram portrait.
const RECOMMEND_COVER = 'Any shape works — landscape or a portrait poster (e.g. 1080×1350) · JPG or PNG · under 5 MB';
const RECOMMEND_BANNER = 'Recommended: 2400×800px (wide 3:1) · shown across the top of your event page & featured in the events-page hero';
const RECOMMEND_GALLERY = 'Recommended: 1200×800px or larger · JPG or PNG · under 5 MB each · up to 12 images';
const MAX_GALLERY = 12;

function formatBytes(n: number): string {
    if (n < 1024) {
return `${n} B`;
}

    if (n < 1024 * 1024) {
return `${Math.round(n / 1024)} KB`;
}

    return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

/** Read an image's natural dimensions + file size for the "uploaded 1600×900 · 240 KB" hint. */
function readImageMeta(file: File): Promise<{ w: number; h: number; size: number }> {
    return new Promise((resolve) => {
        const url = URL.createObjectURL(file);
        const img = new Image();
        img.onload = () => {
 resolve({ w: img.naturalWidth, h: img.naturalHeight, size: file.size }); URL.revokeObjectURL(url); 
};
        img.onerror = () => {
 resolve({ w: 0, h: 0, size: file.size }); URL.revokeObjectURL(url); 
};
        img.src = url;
    });
}

const emptySession = (): SessionRow => ({ title: '', starts_at: '', ends_at: '', capacity: '' });

/*
 * Repeating dates. The pickers hold the event's local wall time as
 * "YYYY-MM-DDTHH:mm" (no timezone), so the arithmetic is done on calendar
 * days in UTC — no daylight-saving shift can move a date.
 */
type Repeat = 'day' | 'week' | 'fortnight' | 'month';
const REPEAT_LABEL: Record<Repeat, string> = { day: 'Every day', week: 'Every week', fortnight: 'Every 2 weeks', month: 'Every month' };
const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

const splitLocal = (v: string) => {
    const [d, t = '00:00'] = v.split('T');
    const [y, m, day] = d.split('-').map(Number);

    return y && m && day ? { date: new Date(Date.UTC(y, m - 1, day)), time: t.slice(0, 5) } : null;
};
const ymd = (d: Date) => d.toISOString().slice(0, 10);
/** "20:00" → "8:00 PM". */
const time12 = (t: string) => {
    const [h, m] = t.split(':').map(Number);

    return `${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`;
};
const shortDay = (d: Date) => d.toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' });

/** The dates from `start` to `until` (inclusive) on a pattern, capped at 104. */
function repeatDates(start: Date, until: Date, every: Repeat): Date[] {
    const out: Date[] = [];

    for (let i = 0; out.length < 104; i++) {
        const d = new Date(start);

        if (every === 'month') {
            d.setUTCMonth(start.getUTCMonth() + i);

            // The 31st has no place in a short month: skip it rather than roll over.
            if (d.getUTCDate() !== start.getUTCDate()) {
                continue;
            }
        } else {
            d.setUTCDate(start.getUTCDate() + i * (every === 'day' ? 1 : every === 'week' ? 7 : 14));
        }

        if (d > until) {
            break;
        }

        out.push(d);
    }

    return out;
}

/** One session per date: the first one's times (end the same evening, or the next morning) and capacity. */
function sessionsFrom(first: SessionRow, dates: Date[]): SessionRow[] {
    const start = splitLocal(first.starts_at);
    const end = first.ends_at ? splitLocal(first.ends_at) : null;
    // How many days after its start a date ends (0 = same day; 1 = past midnight).
    const overnight = end && start ? Math.max(0, Math.min(1, Math.round((end.date.getTime() - start.date.getTime()) / 86400000))) : 0;

    return dates.map((d, i) => {
        const endDay = new Date(d);
        endDay.setUTCDate(d.getUTCDate() + overnight);

        return {
            ...(i === 0 && first.id ? { id: first.id } : {}),
            title: first.title,
            starts_at: `${ymd(d)}T${start?.time ?? '00:00'}`,
            ends_at: end ? `${ymd(endDay)}T${end.time}` : '',
            capacity: first.capacity,
        };
    });
}
interface DiscountRow {
    id?: number; code: string; kind: 'percent' | 'fixed'; value: string;
    min_subtotal: string; max_redemptions: string; starts_at: string; ends_at: string;
    is_active: boolean; is_public: boolean;
    /** Read-only, from the server — a redeemed code can't simply be deleted. */
    redemptions?: number;
}

const emptyDiscount = (): DiscountRow => ({
    code: '', kind: 'percent', value: '', min_subtotal: '', max_redemptions: '',
    starts_at: '', ends_at: '', is_active: true, is_public: true,
});

const emptyTicket = (): TicketRow => ({ name: '', description: '', kind: 'paid', price: '0', compare_at_price: '', group_min: '', group_price: '', quantity: '', min_per_order: '1', max_per_order: '10', sales_start: '', sales_end: '', is_active: true });

interface PlatformFeeInfo { percent: number; flat: number; label: string; custom: boolean; min_ticket_price: number; currency?: string; payments_ready?: boolean }

export default function EventForm({ event, categories, cities = [], seatTemplates = [], ticketingModes = { general: true, reserved: true, tables: true }, isSuperadmin = false, platformFee: accountFee, feesByRegion = {}, regions = [], suggestedRegion = null }: { event: EventProp | null; categories: Category[]; cities?: City[]; seatTemplates?: SeatTemplate[]; ticketingModes?: TicketingModes; isSuperadmin?: boolean; platformFee?: PlatformFeeInfo; feesByRegion?: Record<string, PlatformFeeInfo>; regions?: RegionOption[]; suggestedRegion?: string | null }) {
    const isEdit = !!event;
    // A mode is offered if the platform allows it (superadmins always see all).
    const modeAllowed = (m: TicketingMode) => m === 'general' || isSuperadmin || ticketingModes[m];

    const form = useForm({
        title: event?.title ?? '',
        subtitle: event?.subtitle ?? '',
        category_id: event?.category_id ? String(event.category_id) : '',
        description: event?.description ?? '',
        cover_image: event?.cover_image ?? '',
        banner_image: event?.banner_image ?? '',
        gallery: (event?.gallery ?? []) as string[],
        visibility: event?.visibility ?? 'public',
        timezone: event?.timezone ?? startingRegion(regions, suggestedRegion)?.timezone ?? 'Asia/Kuala_Lumpur',
        region: event?.region ?? startingRegion(regions, suggestedRegion)?.code ?? 'en-my',
        is_online: event?.is_online ?? false,
        venue_name: event?.venue_name ?? '',
        venue_address: event?.venue_address ?? '',
        city: event?.city ?? '',
        online_url: event?.online_url ?? '',
        capacity: event?.capacity ? String(event.capacity) : '',
        show_participants: event?.show_participants ?? true,
        show_reviews: event?.show_reviews ?? true,
        daily_checkin: event?.daily_checkin ?? false,
        refund_policy: event?.refund_policy ?? 'until_event',
        refund_policy_note: event?.refund_policy_note ?? '',
        seating_enabled: event?.seating_enabled ?? false,
        ticketing_mode: (event?.ticketing_mode ?? (event?.seating_enabled ? 'reserved' : 'general')) as TicketingMode,
        auto_assign_tables: event?.auto_assign_tables ?? false,
        table_choice: event?.table_choice ?? false,
        table_choice_limit: event?.table_choice_limit != null ? String(event.table_choice_limit) : '',
        tables_per_ticket_type: event?.tables_per_ticket_type ?? false,
        tables: (event?.seating_tables ?? []).map((t): TableRow => ({ id: t.id, name: t.name, shape: t.shape, capacity: t.capacity, pos_x: t.pos_x, pos_y: t.pos_y, rotation: t.rotation ?? 0 })),
        props: (event?.props ?? []).map((p): PropRow => ({ id: p.id, kind: p.kind, label: p.label ?? '', color: p.color ?? '#6c63ff', pos_x: p.pos_x, pos_y: p.pos_y, width: p.width, height: p.height, rotation: p.rotation ?? 0 })),
        publish: false,
        custom_fields: ((event?.custom_fields ?? []) as CustomField[]),
        // A new event starts with one empty date row, so the date fields are
        // in front of the organizer rather than behind "Add session".
        sessions: event?.sessions?.length
            ? event.sessions.map((s): SessionRow => ({ id: s.id, title: s.title ?? '', starts_at: s.starts_at_local ?? dt(s.starts_at), ends_at: s.ends_at_local ?? dt(s.ends_at), capacity: s.capacity != null ? String(s.capacity) : '' }))
            : [emptySession()],
        discounts: (event?.discount_codes ?? []).map((d): DiscountRow => ({
            id: d.id, code: d.code, kind: d.kind, value: String(d.value),
            min_subtotal: d.min_subtotal != null ? String(d.min_subtotal) : '',
            max_redemptions: d.max_redemptions != null ? String(d.max_redemptions) : '',
            // The days in the event's own timezone (the UTC timestamps can fall on the day before).
            starts_at: d.starts_on ?? (d.starts_at ? String(d.starts_at).slice(0, 10) : ''),
            ends_at: d.ends_on ?? (d.ends_at ? String(d.ends_at).slice(0, 10) : ''),
            is_active: d.is_active, is_public: d.is_public, redemptions: d.redemptions,
        })),
        ticketTypes: (event?.ticket_types ?? []).map((t): TicketRow => ({ id: t.id, name: t.name, description: t.description ?? '', kind: t.kind, price: String(t.price), compare_at_price: t.compare_at_price != null ? String(t.compare_at_price) : '', group_min: t.group_min != null ? String(t.group_min) : '', group_price: t.group_price != null ? String(t.group_price) : '', quantity: t.quantity != null ? String(t.quantity) : '', min_per_order: String(t.min_per_order), max_per_order: String(t.max_per_order), sales_start: dt(t.sales_start), sales_end: dt(t.sales_end), is_active: t.is_active })),
        sections: (event?.seat_sections ?? []).map((s): SectionRow => ({ id: s.id, name: s.name, color: s.color, kind: s.kind, price: String(s.price), rows: s.rows != null ? String(s.rows) : '4', cols: s.cols != null ? String(s.cols) : '8', capacity: s.capacity != null ? String(s.capacity) : '100', x: s.x ?? 20, y: s.y ?? 20, width: s.width ?? null, height: s.height ?? null, row_label_start: s.row_label_start || 'A', curve: s.curve != null ? String(s.curve) : '0', rotation: s.rotation != null ? String(s.rotation) : '0' })),
    });
    const { data, setData, errors, processing } = form;

    // The state is a picker convenience, not stored data — only the city is
    // saved. Seed it from the event's existing city so editing opens on the
    // right state instead of an empty box.
    const states = useMemo<string[]>(() => [...new Set(cities.map((c) => c.state))], [cities]);
    // Malaysia has the state → city picker; elsewhere the city is typed.
    const isMalaysia = (regions.find((r) => r.code === data.region)?.country ?? 'MY') === 'MY';
    // The fee and currency where this event happens (Settings → Country rates).
    const platformFee = (data.region ? feesByRegion[data.region] : undefined) ?? accountFee;
    const cur = currencySymbol(platformFee?.currency);
    const regionName = regions.find((r) => r.code === data.region)?.name ?? '';
    const citiesFor = (state: string) => (state ? cities.filter((c) => c.state === state) : []);
    const [stateValue, setStateValue] = useState(
        () => cities.find((c) => c.name === (event?.city ?? ''))?.state ?? '',
    );
    // Warn before losing unsaved event edits (refresh, back, or navigating away).
    useUnsavedChanges(form.isDirty && !processing);
    const mode = data.ticketing_mode;
    const prompt = usePrompt();
    const [editorOpen, setEditorOpen] = useState(false);
    const tabCls = (active: boolean) => `flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium transition-colors ${active ? 'bg-foreground text-background' : 'text-muted-foreground hover:text-foreground'}`;
    const formRef = useRef<HTMLFormElement>(null);
    const coverRef = useRef<HTMLInputElement>(null);
    const bannerRef = useRef<HTMLInputElement>(null);
    const galleryRef = useRef<HTMLInputElement>(null);
    const [uploadingCover, setUploadingCover] = useState(false);
    const [uploadingBanner, setUploadingBanner] = useState(false);
    const [uploadingGallery, setUploadingGallery] = useState(false);
    const [coverMeta, setCoverMeta] = useState<{ w: number; h: number; size: number } | null>(null);
    const [bannerMeta, setBannerMeta] = useState<{ w: number; h: number; size: number } | null>(null);
    // Block Save/Publish while any image is still uploading, so a half-uploaded form can't be submitted.
    const uploadingAny = uploadingCover || uploadingBanner || uploadingGallery;

    const onPickCover = async (file: File | undefined) => {
        if (!file) {
return;
}

        setUploadingCover(true);
        const url = await uploadImageWithToast(file);

        if (url) {
            setData('cover_image', url);
            readImageMeta(file).then(setCoverMeta).catch(() => {});   // meta is best-effort
        }

        setUploadingCover(false);
    };

    const onPickBanner = async (file: File | undefined) => {
        if (!file) {
return;
}

        setUploadingBanner(true);
        const url = await uploadImageWithToast(file);

        if (url) {
            setData('banner_image', url);
            readImageMeta(file).then(setBannerMeta).catch(() => {});
        }

        setUploadingBanner(false);
    };

    const onPickGallery = async (files: FileList | null) => {
        if (!files || files.length === 0) {
return;
}

        const clearInput = () => {
            if (galleryRef.current) {
                galleryRef.current.value = '';
            }
        };

        // Reject invalid files up-front (each with its own reason).
        const valid = Array.from(files).filter((f) => {
            const err = imageError(f);

            if (err) {
                toast.error(err);
            }

            return !err;
        });

        const room = MAX_GALLERY - data.gallery.length;

        if (room <= 0) {
            toast.error(`You’ve reached the ${MAX_GALLERY}-image limit.`);
            clearInput();

            return;
        }

        const toUpload = valid.slice(0, room);

        if (valid.length > room) {
            toast.error(`Only ${room} more image${room === 1 ? '' : 's'} can be added.`);
        }

        if (toUpload.length === 0) {
            clearInput();

            return;
        }

        setUploadingGallery(true);

        try {
            const results = await Promise.allSettled(toUpload.map((f) => uploadImage(f)));
            const urls = results.filter((r): r is PromiseFulfilledResult<string> => r.status === 'fulfilled').map((r) => r.value);
            const failed = results.length - urls.length;

            if (urls.length > 0) {
                setData('gallery', [...data.gallery, ...urls].slice(0, MAX_GALLERY));
            }

            if (failed > 0) {
                toast.error(`${failed} image${failed === 1 ? '' : 's'} failed to upload.`);
            }
        } finally {
            setUploadingGallery(false);
            clearInput();
        }
    };

    const removeGalleryImage = (i: number) => setData('gallery', data.gallery.filter((_, idx) => idx !== i));

    // The "Repeat…" panel: repeat the first date on a pattern until a day.
    const [repeatOpen, setRepeatOpen] = useState(false);
    const [repeatEvery, setRepeatEvery] = useState<Repeat>('week');
    const [repeatUntil, setRepeatUntil] = useState('');
    const firstStart = data.sessions[0]?.starts_at ? splitLocal(data.sessions[0].starts_at) : null;
    const untilDate = repeatUntil ? splitLocal(`${repeatUntil}T00:00`)?.date ?? null : null;
    const repeatPreview = firstStart && untilDate && untilDate >= firstStart.date ? repeatDates(firstStart.date, untilDate, repeatEvery) : [];
    const applyRepeat = () => {
        if (!data.sessions[0] || repeatPreview.length === 0) {
            return;
        }

        setData('sessions', sessionsFrom(data.sessions[0], repeatPreview));
        setRepeatOpen(false);
        toast.success(`${repeatPreview.length} dates created — ${REPEAT_LABEL[repeatEvery].toLowerCase()}.`);
    };

    /**
     * A date that runs non-stop for most of a week or more is almost always a
     * weekly event typed as one long block (start on the first Sunday, end on
     * the last). Offered as weekly dates instead, keeping its times.
     */
    const longBlock = (row: SessionRow) => {
        const a = row.starts_at ? splitLocal(row.starts_at) : null;
        const b = row.ends_at ? splitLocal(row.ends_at) : null;

        if (!a || !b) {
            return null;
        }

        const days = Math.round((b.date.getTime() - a.date.getTime()) / 86400000);

        return days >= 6 ? { days, start: a, end: b, weekday: WEEKDAYS[a.date.getUTCDay()] } : null;
    };
    const splitWeekly = (i: number) => {
        const row = data.sessions[i];
        const block = longBlock(row);

        if (!block) {
            return;
        }

        // Each week: the block's start time to its end time, on the start's weekday.
        const dates = repeatDates(block.start.date, block.end.date, 'week');
        const sameDayEnd = `${row.starts_at.slice(0, 10)}T${block.end.time}`;
        const made = sessionsFrom({ ...row, ends_at: block.end.time > block.start.time ? sameDayEnd : '' }, dates);
        setData('sessions', [...data.sessions.slice(0, i), ...made, ...data.sessions.slice(i + 1)]);
        toast.success(`Every ${block.weekday}: ${made.length} dates created.`);
    };

    const patchSession = (i: number, key: keyof SessionRow, val: string) =>
        setData('sessions', data.sessions.map((s, idx) => {
            if (idx !== i) {
                return s;
            }

            const start = key === 'starts_at' ? splitLocal(val) : null;

            // Moving the start to a later day than the end brings the end along,
            // at its own time (the next morning if that is before the start). It
            // used to stay behind, on a day before the event began.
            if (start && s.ends_at && s.ends_at.slice(0, 10) < val.slice(0, 10)) {
                const endTime = s.ends_at.slice(11);
                const endDay = new Date(start.date);
                endDay.setUTCDate(endDay.getUTCDate() + (endTime > start.time ? 0 : 1));

                return { ...s, starts_at: val, ends_at: `${ymd(endDay)}T${endTime}` };
            }

            return { ...s, [key]: val };
        }));
    const patchTicket = (i: number, key: keyof TicketRow, val: string | boolean) =>
        setData('ticketTypes', data.ticketTypes.map((t, idx) => (idx === i ? { ...t, [key]: val } : t)));

    const updateDiscount = (index: number, patch: Partial<DiscountRow>) =>
        setData('discounts', data.discounts.map((d, i) => (i === index ? { ...d, ...patch } : d)));

    const removeDiscount = (index: number) =>
        setData('discounts', data.discounts.filter((_, i) => i !== index));

    /** Server-side error for one field of one promo row, e.g. discounts.2.code. */
    const discountError = (index: number, key: string): string | undefined =>
        (errors as unknown as Record<string, string | undefined>)[`discounts.${index}.${key}`];


    const saveTemplate = async () => {
        const name = await prompt({ title: 'Save seating template', label: 'Template name', placeholder: 'e.g. Main Hall 400', confirmText: 'Save' });

        if (!name?.trim()) {
            return;
        }

        router.post('/host/seat-templates', { name: name.trim(), sections: data.sections } as unknown as Record<string, FormDataConvertible>, { preserveScroll: true, preserveState: true });
    };
    const loadTemplate = (id: string) => {
        const tpl = seatTemplates.find((t) => String(t.id) === id);

        if (!tpl) {
            return;
        }

        setData('sections', tpl.data.map((s, i): SectionRow => ({
            name: s.name, color: s.color ?? '#6c63ff', kind: s.kind, price: s.price != null ? String(s.price) : '0',
            rows: s.rows != null ? String(s.rows) : '4', cols: s.cols != null ? String(s.cols) : '8',
            capacity: s.capacity != null ? String(s.capacity) : '100',
            x: s.x ?? 40, y: s.y ?? (40 + i * 40), width: s.width ?? null, height: s.height ?? null, row_label_start: s.row_label_start ?? 'A', curve: s.curve != null ? String(s.curve) : '0', rotation: s.rotation != null ? String(s.rotation) : '0',
        })));
    };

    const save = (publish: boolean) => {
        // A draft may be saved before the date is known: drop untouched date
        // rows. Publishing sends them all, and the server insists on a start
        // and an end.
        form.transform((d) => ({ ...d, publish, sessions: publish ? d.sessions : d.sessions.filter((s) => s.starts_at || s.ends_at) }));

        const options = {
            preserveScroll: true,
            onError: (errs: Record<string, string>) => {
                const messages = Object.values(errs).filter(Boolean);
                const n = messages.length;
                const first = messages[0] ?? 'Please review the highlighted fields.';
                toast.error(publish ? 'Can’t publish yet' : 'Can’t save yet', {
                    description: n > 1 ? `${first} (and ${n - 1} more)` : first,
                });

                // Bring the first invalid field into view (mobile + desktop) and focus it.
                requestAnimationFrame(() => {
                    const marker = formRef.current?.querySelector('.text-destructive');

                    if (!marker) {
                        return;
                    }

                    marker.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    const input = marker.closest('div')?.querySelector('input, textarea, select, [tabindex]') as HTMLElement | null;
                    input?.focus({ preventScroll: true });
                });
            },
            // Success feedback comes from the server flash (global FlashWatcher),
            // which distinguishes "Event published." vs "Draft saved."
        };

        if (isEdit) {
form.put(`/host/events/${event!.slug}`, options);
} else {
form.post('/host/events', options);
}
    };

    return (
        <>
            <Head title={isEdit ? 'Edit event' : 'Create event'} />
            <form ref={formRef} onSubmit={(e) => {
 e.preventDefault(); save(false);
}} className="mx-auto w-full max-w-3xl flex-1 p-4">
                <div className="mb-6 flex items-center gap-3">
                    <Button asChild variant="ghost" size="icon"><Link href="/host/events"><ArrowLeft className="size-4" /></Link></Button>
                    <h1 className="text-2xl font-bold tracking-tight">{isEdit ? 'Edit event' : 'Create event'}</h1>
                </div>

                {/* Details */}
                <section className="mb-6 rounded-xl border border-border bg-card p-5">
                    <h2 className="mb-4 text-sm font-semibold uppercase tracking-wide text-muted-foreground">Details</h2>
                    <div className="grid gap-4">
                        {/* Cover image */}
                        <div className="grid gap-1.5">
                            <Label>Cover image</Label>
                            {data.cover_image
                                ? (
                                    // Previewed as the public site shows it — the whole image
                                    // at its own shape, plus how it sits on an event card —
                                    // rather than cropped to 16:9 (an Instagram portrait
                                    // poster used to show as a sliver here).
                                    <ArtworkPreview
                                        src={data.cover_image}
                                        busy={uploadingCover}
                                        onReplace={() => coverRef.current?.click()}
                                        onRemove={() => setData('cover_image', '')}
                                        cardRatio="aspect-[16/10]"
                                    />
                                )
                                : (
                                    <button type="button" onClick={() => coverRef.current?.click()} disabled={uploadingCover}
                                        className="flex aspect-[16/9] w-full flex-col items-center justify-center gap-2 rounded-lg border border-dashed border-border text-sm text-muted-foreground transition-colors hover:border-foreground/40 hover:text-foreground">
                                        <ImagePlus className="size-6" />
                                        {uploadingCover ? 'Uploading…' : 'Upload a cover image — any shape, portrait posters included'}
                                    </button>
                                )}
                            <input ref={coverRef} type="file" accept="image/*" hidden onChange={(e) => onPickCover(e.target.files?.[0])} />
                            <p className="text-xs text-muted-foreground">
                                {RECOMMEND_COVER}
                                {coverMeta && coverMeta.w > 0 ? ` · uploaded ${coverMeta.w}×${coverMeta.h}px, ${formatBytes(coverMeta.size)}` : ''}
                            </p>
                        </div>
                        {/* Banner image — wide hero shown on the event page & the events-page hero carousel */}
                        <div className="grid gap-1.5">
                            <Label>Event banner <span className="font-normal text-muted-foreground">(optional)</span></Label>
                            {data.banner_image
                                ? (
                                    // The banner is shown whole on the event page too; it is
                                    // not used on cards, so there is no card preview.
                                    <ArtworkPreview
                                        src={data.banner_image}
                                        busy={uploadingBanner}
                                        onReplace={() => bannerRef.current?.click()}
                                        onRemove={() => setData('banner_image', '')}
                                    />
                                )
                                : (
                                    <button type="button" onClick={() => bannerRef.current?.click()} disabled={uploadingBanner}
                                        className="flex aspect-[3/1] w-full flex-col items-center justify-center gap-2 rounded-lg border border-dashed border-border text-sm text-muted-foreground transition-colors hover:border-foreground/40 hover:text-foreground">
                                        <ImagePlus className="size-6" />
                                        {uploadingBanner ? 'Uploading…' : 'Upload a wide banner (featured at the top of the events page)'}
                                    </button>
                                )}
                            <input ref={bannerRef} type="file" accept="image/*" hidden onChange={(e) => onPickBanner(e.target.files?.[0])} />
                            <p className="text-xs text-muted-foreground">
                                {RECOMMEND_BANNER}
                                {bannerMeta && bannerMeta.w > 0 ? ` · uploaded ${bannerMeta.w}×${bannerMeta.h}px, ${formatBytes(bannerMeta.size)}` : ''}
                            </p>
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="title">Event title</Label>
                            <input id="title" className={field} value={data.title} onChange={(e) => setData('title', e.target.value)} placeholder="e.g. KL Indie Music Night" />
                            {errors.title && <p className="text-xs text-destructive">{errors.title}</p>}
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="subtitle">Subtitle</Label>
                            <input id="subtitle" className={field} value={data.subtitle} onChange={(e) => setData('subtitle', e.target.value)} placeholder="A short one-liner" />
                        </div>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="grid gap-1.5">
                                <Label htmlFor="category">Category</Label>
                                <AppSelect
                                    id="category"
                                    value={data.category_id || 'none'}
                                    onChange={(v) => setData('category_id', v === 'none' ? '' : v)}
                                    options={[{ value: 'none', label: '— None —' }, ...categories.map((c) => ({ value: String(c.id), label: c.name }))]}
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="visibility">Visibility</Label>
                                <AppSelect
                                    id="visibility"
                                    value={data.visibility}
                                    onChange={(v) => setData('visibility', v)}
                                    options={[{ value: 'public', label: 'Public' }, { value: 'unlisted', label: 'Unlisted (hidden, link only)' }, { value: 'private', label: 'Private (only you)' }]}
                                />
                                <p className="text-xs text-muted-foreground">
                                    {data.visibility === 'public'
                                        ? 'Listed on DropRSVP, your organizer page and search engines.'
                                        : data.visibility === 'unlisted'
                                            ? 'Hidden from DropRSVP listings and search engines. Anyone you share the link with can still view it and register as usual.'
                                            : 'Only you can see it. Nobody else can open the page or register.'}
                                </p>
                            </div>
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="description">Description</Label>
                            {/* A rich editor rather than a plain textarea: organizers were
                                asking for bold text and lists, and a wall of unformatted
                                prose is the hardest version of an event page to read.
                                Compact mode — no headings/tables/HTML tab; see RichEditor. */}
                            <div id="description">
                                <RichEditor
                                    compact
                                    minHeight="min-h-44"
                                    value={data.description}
                                    onChange={(html) => setData('description', html)}
                                    placeholder="Tell attendees what to expect…"
                                />
                            </div>
                        </div>
                    </div>
                </section>

                {/* Gallery (optional) */}
                <section className="mb-6 rounded-xl border border-border bg-card p-5">
                    <h2 className="text-sm font-semibold uppercase tracking-wide text-muted-foreground">
                        Gallery <span className="text-xs font-normal normal-case">(optional)</span>
                    </h2>
                    <p className="mb-4 mt-1 text-xs text-muted-foreground">{RECOMMEND_GALLERY}</p>
                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                        {data.gallery.map((src, i) => (
                            <div key={i} className="group relative overflow-hidden rounded-lg border border-border">
                                <img src={src} alt="" className="aspect-square w-full object-cover" />
                                <button type="button" onClick={() => removeGalleryImage(i)} aria-label="Remove image"
                                    className="absolute right-1.5 top-1.5 rounded-md bg-background/90 p-1.5 text-destructive opacity-0 shadow transition-opacity group-hover:opacity-100">
                                    <Trash2 className="size-4" />
                                </button>
                            </div>
                        ))}
                        {data.gallery.length < MAX_GALLERY && (
                            <button type="button" onClick={() => galleryRef.current?.click()} disabled={uploadingGallery}
                                className="flex aspect-square w-full flex-col items-center justify-center gap-1.5 rounded-lg border border-dashed border-border text-xs text-muted-foreground transition-colors hover:border-foreground/40 hover:text-foreground">
                                <ImagePlus className="size-5" />
                                {uploadingGallery ? 'Uploading…' : 'Add images'}
                            </button>
                        )}
                    </div>
                    <input ref={galleryRef} type="file" accept="image/*" multiple hidden onChange={(e) => onPickGallery(e.target.files)} />
                </section>

                {/* Location */}
                <section className="mb-6 rounded-xl border border-border bg-card p-5">
                    <h2 className="mb-4 text-sm font-semibold uppercase tracking-wide text-muted-foreground">Location</h2>
                    {regions.length > 0 && (
                        <div className="mb-4 grid gap-1.5">
                            <Label htmlFor="region">Country</Label>
                            {/* An organizer runs events in the country they registered in,
                                so there is nothing to choose; admins can pick any. */}
                            {regions.length === 1 ? (
                                <div id="region" className="flex h-11 items-center gap-2 rounded-lg border border-border bg-muted/40 px-3 text-sm font-medium"><span aria-hidden>{regions[0].flag}</span> {regions[0].name}</div>
                            ) : <SearchableSelect
                                id="region"
                                value={data.region ?? ''}
                                onChange={(code) => {
                                    const next = regions.find((r) => r.code === code);

                                    if (!next) {
                                        return;
                                    }

                                    // The event keeps its region's clock: a Singapore
                                    // event is in Singapore time. A timezone already in
                                    // that country (Sabah, say) is left alone.
                                    setData((d) => ({
                                        ...d,
                                        region: next.code,
                                        timezone: next.zones.includes(d.timezone) ? d.timezone : next.timezone,
                                        // Malaysia's city list does not apply elsewhere.
                                        city: next.country === 'MY' || !cities.some((c) => c.name === d.city) ? d.city : '',
                                    }));
                                }}
                                options={regions.map((r) => ({ value: r.code, label: `${r.flag} ${r.name}`, hint: r.area }))}
                                searchPlaceholder="Search a country"
                                aria-label="Country"
                            />}
                            <p className="text-xs text-muted-foreground">
                                Listed on the {regionName} pages of DropRSVP · times in {data.timezone.replace(/_/g, ' ')} · tickets priced in {cur}.
                                {regions.length === 1 && ' This is the country your account is registered in. Contact us to change it.'}
                            </p>
                            {errors.region && <p className="text-xs text-destructive">{errors.region}</p>}
                        </div>
                    )}
                    <span className="mb-4 flex items-center gap-2 text-sm">
                        <Switch checked={data.is_online} onCheckedChange={(v) => setData('is_online', v)} aria-label="This is an online event" />
                        This is an online event
                    </span>
                    {data.is_online ? (
                        <div className="grid gap-1.5">
                            <Label htmlFor="online_url">Online URL</Label>
                            <input id="online_url" className={field} value={data.online_url} onChange={(e) => setData('online_url', e.target.value)} placeholder="https://…" />
                            {errors.online_url && <p className="text-xs text-destructive">{errors.online_url}</p>}
                        </div>
                    ) : (
                        <div className="grid gap-4">
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div className="grid gap-1.5">
                                    <Label htmlFor="venue_name">Venue name</Label>
                                    <input id="venue_name" className={field} value={data.venue_name} onChange={(e) => setData('venue_name', e.target.value)} placeholder="e.g. The Bee, Publika" />
                                </div>
                                {/* State first, then the cities in it. Picking from
                                    66 unrelated names was the complaint; narrowing to
                                    one state leaves a handful. Only the city is stored
                                    — the state is derived from it, so nothing about
                                    the saved data or the city URLs changes. */}
                                {isMalaysia ? (<>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="state">State</Label>
                                    <AppSelect
                                        id="state"
                                        value={stateValue || 'none'}
                                        onChange={(v) => {
                                            const next = v === 'none' ? '' : v;
                                            setStateValue(next);

                                            // The chosen city almost certainly isn't in
                                            // the new state, so don't leave a mismatch.
                                            if (data.city && citiesFor(next).every((c) => c.name !== data.city)) {
                                                setData('city', '');
                                            }
                                        }}
                                        options={[{ value: 'none', label: '— Select state —' }, ...states.map((st) => ({ value: st, label: st }))]}
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="city">City</Label>
                                    <AppSelect
                                        id="city"
                                        value={data.city || 'none'}
                                        onChange={(v) => setData('city', v === 'none' ? '' : v)}
                                        options={[
                                            { value: 'none', label: stateValue ? '— Select city —' : '— Select a state first —' },
                                            ...citiesFor(stateValue).map((c) => ({ value: c.name, label: c.name })),
                                        ]}
                                    />
                                    <p className="text-xs text-muted-foreground">Used for search &amp; the city landing pages.</p>
                                </div>
                                </>) : (
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="city">City</Label>
                                        <input id="city" className={field} value={data.city} onChange={(e) => setData('city', e.target.value)} placeholder="e.g. Singapore, Jakarta, Bangkok" maxLength={80} />
                                        <p className="text-xs text-muted-foreground">Used for search &amp; the city landing pages.</p>
                                    </div>
                                )}
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="venue_address">Address</Label>
                                <input id="venue_address" className={field} value={data.venue_address} onChange={(e) => setData('venue_address', e.target.value)} />
                            </div>
                        </div>
                    )}
                </section>

                {/* Sessions */}
                <section className="mb-6 rounded-xl border border-border bg-card p-5">
                    <div className="mb-4 flex items-center justify-between">
                        <h2 className="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Dates & sessions</h2>
                        <div className="flex flex-wrap gap-2">
                            <Button type="button" variant="outline" size="sm" disabled={!firstStart} title={firstStart ? 'Repeat the first date' : 'Set the first date first'} onClick={() => setRepeatOpen((v) => !v)}><Repeat2 className="size-3.5" /> Repeat…</Button>
                            <Button type="button" variant="outline" size="sm" onClick={() => setData('sessions', [...data.sessions, emptySession()])}><Plus className="size-3.5" /> Add session</Button>
                        </div>
                    </div>
                    {data.sessions.length === 0 && <p className="text-sm text-muted-foreground">Add at least one date. For an event that repeats — every Sunday, say — set the first date, then press Repeat.</p>}
                    {errors.sessions && <p className="mb-3 text-sm text-destructive">{errors.sessions}</p>}

                    {repeatOpen && firstStart && (
                        <div className="mb-4 grid gap-3 rounded-lg border border-border bg-muted/40 p-3">
                            <div className="text-sm font-medium">Repeat the first date ({shortDay(firstStart.date)}, {time12(firstStart.time)})</div>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div className="grid gap-1.5">
                                    <Label>How often</Label>
                                    <AppSelect
                                        value={repeatEvery}
                                        onChange={(v) => setRepeatEvery(v as Repeat)}
                                        options={(Object.keys(REPEAT_LABEL) as Repeat[]).map((k) => ({
                                            value: k,
                                            label: k === 'week' || k === 'fortnight' ? `${REPEAT_LABEL[k]} on ${WEEKDAYS[firstStart.date.getUTCDay()]}` : REPEAT_LABEL[k],
                                        }))}
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="repeat-until">Until</Label>
                                    <input id="repeat-until" type="date" className={field} min={ymd(firstStart.date)} value={repeatUntil} onChange={(e) => setRepeatUntil(e.target.value)} />
                                </div>
                            </div>
                            <p className="text-xs text-muted-foreground">
                                {repeatPreview.length > 0
                                    ? `${repeatPreview.length} date${repeatPreview.length === 1 ? '' : 's'}: ${repeatPreview.slice(0, 4).map(shortDay).join(', ')}${repeatPreview.length > 4 ? `, … ${shortDay(repeatPreview[repeatPreview.length - 1])}` : ''}. Same times and capacity as the first. This replaces the dates below.`
                                    : 'Pick the last date. Each date keeps the first one’s times; tickets are for the event, so every date is open to them.'}
                            </p>
                            <div className="flex gap-2">
                                <Button type="button" size="sm" disabled={repeatPreview.length < 2} onClick={applyRepeat}>Create {repeatPreview.length > 1 ? `${repeatPreview.length} dates` : 'dates'}</Button>
                                <Button type="button" size="sm" variant="ghost" onClick={() => setRepeatOpen(false)}>Cancel</Button>
                            </div>
                        </div>
                    )}
                    <div className="grid gap-4">
                        {data.sessions.map((s, i) => (
                            <div key={i} className="grid grid-cols-1 gap-3 rounded-lg border border-border p-3 sm:grid-cols-[1fr_1fr_1fr_auto]">
                                <div className="grid gap-1.5">
                                    <Label>Starts <span aria-hidden className="text-destructive">*</span></Label>
                                    <DateTimePicker value={s.starts_at} onChange={(v) => patchSession(i, 'starts_at', v)} />
                                    {errors[`sessions.${i}.starts_at` as keyof typeof errors] && <p className="text-xs text-destructive">{errors[`sessions.${i}.starts_at` as keyof typeof errors]}</p>}
                                </div>
                                <div className="grid gap-1.5">
                                    <Label>Ends</Label>
                                    <DateTimePicker value={s.ends_at} near={s.starts_at} onChange={(v) => patchSession(i, 'ends_at', v)} />
                                    {s.ends_at !== '' && s.ends_at < s.starts_at && !errors[`sessions.${i}.ends_at` as keyof typeof errors] && <p className="text-xs text-destructive">This is before it starts.</p>}
                                    {errors[`sessions.${i}.ends_at` as keyof typeof errors] && <p className="text-xs text-destructive">{errors[`sessions.${i}.ends_at` as keyof typeof errors]}</p>}
                                </div>
                                <div className="grid gap-1.5">
                                    <Label>Capacity</Label>
                                    <input type="number" min={0} className={field} value={s.capacity} onChange={(e) => patchSession(i, 'capacity', e.target.value)} placeholder="∞" />
                                </div>
                                <div className="flex items-end">
                                    <Button type="button" variant="ghost" size="icon" onClick={() => setData('sessions', data.sessions.filter((_, idx) => idx !== i))}><Trash2 className="size-4" /></Button>
                                </div>
                                {(() => {
                                    const block = longBlock(s);

                                    return block ? (
                                        <div className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm sm:col-span-4">
                                            <p>
                                                This date runs <strong>non-stop for {block.days} days</strong>, {shortDay(block.start.date)} {time12(block.start.time)} to {shortDay(block.end.date)} {time12(block.end.time)} — so from the second day on, the event looks like it has already started.
                                                If it happens <strong>every {block.weekday}</strong> instead:
                                            </p>
                                            <Button type="button" size="sm" className="mt-2" onClick={() => splitWeekly(i)}>
                                                <Repeat2 className="size-3.5" /> Make it every {block.weekday}, {time12(block.start.time)}{block.end.time > block.start.time ? `–${time12(block.end.time)}` : ''}, until {shortDay(block.end.date)}
                                            </Button>
                                        </div>
                                    ) : null;
                                })()}
                            </div>
                        ))}
                    </div>
                </section>

                {/* Ticketing — general admission, reserved seating, or table management */}
                <section className="mb-6 rounded-xl border border-border bg-card p-5">
                    <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <h2 className="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Ticketing</h2>
                        <div className="inline-flex flex-wrap rounded-lg border border-border p-0.5">
                            {modeAllowed('general') && (
                                <button type="button" onClick={() => setData('ticketing_mode', 'general')} className={tabCls(mode === 'general')}><Plus className="size-3.5" /> General admission</button>
                            )}
                            {modeAllowed('reserved') && (
                                <button type="button" onClick={() => {
                                    setData('ticketing_mode', 'reserved');

                                    if (data.sections.length === 0) {
                                        setData('sections', [newSection('stage', 40, 20, 0), newSection('seated', 40, 100, 1)]);
                                    }
                                }} className={tabCls(mode === 'reserved')}><ArmchairIcon className="size-3.5" /> Reserved seating</button>
                            )}
                            {modeAllowed('tables') && (
                                <button type="button" onClick={() => {
                                    setData('ticketing_mode', 'tables');

                                    if (data.tables.length === 0) {
                                        setData('tables', [newTable(0)]);
                                    }
                                }} className={tabCls(mode === 'tables')}><LayoutGrid className="size-3.5" /> Table management</button>
                            )}
                        </div>
                    </div>

                    {/* ---------- Reserved seating: preview + full-screen editor ---------- */}
                    {mode === 'reserved' ? (
                        <div className="grid gap-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <p className="text-sm text-muted-foreground">Design your seat map — stage, seated rows and standing areas. Buyers pick their exact seat.</p>
                                <Button type="button" size="sm" onClick={() => setEditorOpen(true)}><Maximize2 className="size-3.5" /> Open editor</Button>
                            </div>
                            <LayoutPreview mode="reserved" tables={data.tables} propsList={data.props} sections={data.sections} />
                        </div>
                    ) : (
                    <>
                    {/* ---------- Table management: banquet floorplan + auto-assign ---------- */}
                    {mode === 'tables' && (
                        <div className="mb-5 grid gap-4">
                            <SwitchField
                                checked={data.table_choice}
                                onCheckedChange={(v) => setData('table_choice', v)}
                                label="Let buyers choose their table"
                                description="At checkout, buyers see your tables with the seats left and pick one for their group. Everyone in one order sits together."
                            />
                            {data.table_choice && (
                                <div className="-mt-1 grid gap-2 rounded-lg bg-muted/40 p-3">
                                    <Label>Who can choose</Label>
                                    <div className="inline-flex w-max flex-wrap rounded-lg border border-border bg-card p-0.5">
                                        <button type="button" onClick={() => setData('table_choice_limit', '')} className={tabCls(data.table_choice_limit === '')}>Every buyer</button>
                                        <button type="button" onClick={() => setData('table_choice_limit', data.table_choice_limit || '10')} className={tabCls(data.table_choice_limit !== '')}>Only the first few orders</button>
                                    </div>
                                    {data.table_choice_limit !== '' && (
                                        <div className="flex flex-wrap items-center gap-2 text-sm">
                                            <span>The first</span>
                                            <input type="number" min={1} className={cn(field, 'h-9 w-24')} value={data.table_choice_limit} onChange={(e) => setData('table_choice_limit', e.target.value)} aria-label="Number of orders that can choose a table" />
                                            <span>orders can choose a table.</span>
                                        </div>
                                    )}
                                    <p className="text-xs text-muted-foreground">
                                        {data.table_choice_limit === ''
                                            ? 'Every buyer can pick, while a table has room for their group.'
                                            : `After ${data.table_choice_limit || 'that many'} orders, buyers can no longer pick — ${data.auto_assign_tables ? 'they are seated automatically.' : 'you seat them from the Seating page (or turn on auto-assign below).'}`}
                                        {' '}Buyers can also choose “No preference”.
                                    </p>
                                    {errors.table_choice_limit && <p className="text-xs text-destructive">{errors.table_choice_limit}</p>}
                                </div>
                            )}
                            <SwitchField
                                checked={data.auto_assign_tables}
                                onCheckedChange={(v) => setData('auto_assign_tables', v)}
                                label="Auto-assign attendees to tables"
                                description={data.table_choice
                                    ? 'Anyone who did not pick a table is seated at one with room as soon as they pay — groups together where a table fits them. You can still rearrange anyone from the Seating page.'
                                    : 'Seat each paid attendee at a table with free space automatically on purchase — groups together where a table fits them. You can still rearrange anyone from the Seating page.'}
                            />
                            <SwitchField
                                checked={data.tables_per_ticket_type}
                                onCheckedChange={(v) => setData('tables_per_ticket_type', v)}
                                label="Each ticket type is its own sitting"
                                description="Turn on when your ticket types are sessions or time slots (Session A, Session B…) at the same tables: every table's seats are free again for each ticket type."
                            />
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <p className="text-sm text-muted-foreground">Design your floorplan — round/rect tables plus stage &amp; props. Buyers get seated at a table.</p>
                                <Button type="button" size="sm" onClick={() => setEditorOpen(true)}><Maximize2 className="size-3.5" /> Open editor</Button>
                            </div>
                            <LayoutPreview mode="tables" tables={data.tables} propsList={data.props} sections={data.sections} />
                            <div className="border-t border-border pt-4">
                                <p className="text-sm font-medium">Tickets</p>
                                <p className="text-xs text-muted-foreground">Attendees buy these tickets, then get seated at one of your tables.</p>
                            </div>
                        </div>
                    )}
                    {platformFee?.payments_ready === false && (
                        <p className="mb-4 rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm">
                            Online payment for {regionName} isn’t switched on yet, so buyers can’t pay for tickets there. Free tickets work.
                            {isSuperadmin && <> <a href="/admin/settings?tab=airwallex" target="_blank" rel="noreferrer" className="font-medium underline underline-offset-4">Set up Airwallex</a></>}
                        </p>
                    )}
                    <div className="mb-4 flex justify-end">
                        <Button type="button" variant="outline" size="sm" onClick={() => setData('ticketTypes', [...data.ticketTypes, emptyTicket()])}><Plus className="size-3.5" /> Add ticket type</Button>
                    </div>
                    {data.ticketTypes.length === 0 && <p className="text-sm text-muted-foreground">Add a ticket type — free RSVP, paid, or donation.</p>}
                    <div className="grid gap-4">
                        {data.ticketTypes.map((t, i) => (
                            <div key={i} className="grid gap-3 rounded-lg border border-border p-3">
                                <div className="flex items-center justify-between gap-2 border-b border-border/60 pb-2">
                                    <span className="text-sm font-semibold text-muted-foreground">Ticket {i + 1}{t.name ? ` · ${t.name}` : ''}</span>
                                    <Button type="button" variant="ghost" size="sm" className="h-8 gap-1.5 text-destructive hover:bg-destructive/10 hover:text-destructive" onClick={() => setData('ticketTypes', data.ticketTypes.filter((_, idx) => idx !== i))}><Trash2 className="size-4" /> Remove</Button>
                                </div>
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <div className="grid gap-1.5">
                                        <Label>Name</Label>
                                        <input className={field} value={t.name} onChange={(e) => patchTicket(i, 'name', e.target.value)} placeholder="e.g. Early Bird" />
                                        {errors[`ticketTypes.${i}.name` as keyof typeof errors] && <p className="text-xs text-destructive">Required</p>}
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label>Type</Label>
                                        <AppSelect
                                            value={t.kind}
                                            onChange={(v) => patchTicket(i, 'kind', v)}
                                            options={[{ value: 'paid', label: 'Paid' }, { value: 'free', label: 'Free' }, { value: 'donation', label: 'Donation' }]}
                                        />
                                    </div>
                                </div>

                                {/* Pricing — free tickets have no price; paid tickets can show a discount */}
                                {t.kind !== 'free' && (
                                    <div className="rounded-lg bg-muted/40 p-3">
                                        <div className="grid grid-cols-1 items-start gap-3 sm:grid-cols-2">
                                            <div className="grid gap-1.5">
                                                <Label>{t.kind === 'donation' ? `Suggested amount (${cur})` : `Selling price (${cur})`}</Label>
                                                <input type="number" min={0} step="0.01" className={field} value={t.price} onChange={(e) => patchTicket(i, 'price', e.target.value)} />
                                                {/* Buyers pay the ticket price alone — the platform fee comes out
                                                    of the organizer's takings, so a price under it would pay them
                                                    a negative amount. The server enforces the same floor. */}
                                                {t.kind === 'paid' && platformFee && platformFee.min_ticket_price > 0 && (() => {
                                                    const price = parseFloat(t.price || '0');
                                                    const below = price > 0 && price < platformFee.min_ticket_price;
                                                    const net = Math.max(price - Math.max(price * platformFee.percent / 100, platformFee.flat), price - platformFee.flat);

                                                    return below ? (
                                                        <p className="text-xs text-destructive">
                                                            Below the {cur}{platformFee.min_ticket_price.toFixed(2)} platform fee on your account —
                                                            you would receive {cur}{net.toFixed(2)} per sale. Price it at {cur}{platformFee.min_ticket_price.toFixed(2)} or more.
                                                        </p>
                                                    ) : (
                                                        <p className="text-xs text-muted-foreground">
                                                            Buyers pay this exactly. Platform fee is {platformFee.label}, taken from your payout
                                                            {price > 0 ? ` — you keep ${cur}${(price - Math.max(price * platformFee.percent / 100, platformFee.flat)).toFixed(2)}` : ''}.
                                                        </p>
                                                    );
                                                })()}
                                                {errors[`ticketTypes.${i}.price` as keyof typeof errors] && <p className="text-xs text-destructive">{String(errors[`ticketTypes.${i}.price` as keyof typeof errors])}</p>}
                                            </div>
                                            {t.kind === 'paid' && (
                                                <div className="grid gap-1.5">
                                                    <Label>Normal price ({cur}) <span className="font-normal text-muted-foreground">— optional</span></Label>
                                                    <input type="number" min={0} step="0.01" className={field} value={t.compare_at_price} onChange={(e) => patchTicket(i, 'compare_at_price', e.target.value)} placeholder="e.g. 50.00" />
                                                </div>
                                            )}
                                        </div>
                                        {t.kind === 'paid' && (
                                            <p className="mt-2 text-xs text-muted-foreground">If the normal price is higher than the selling price, it shows struck-through so buyers see the discount.</p>
                                        )}
                                        {/* One ticket type with a cheaper price for groups, instead of
                                            separate 1-pax and 3-pax tickets for every session. */}
                                        {t.kind === 'paid' && (
                                            <div className="mt-3 border-t border-border/60 pt-3">
                                                <Label>Group price <span className="font-normal text-muted-foreground">— optional</span></Label>
                                                <div className="mt-1.5 flex flex-wrap items-center gap-2 text-sm">
                                                    <span>Buy</span>
                                                    <input type="number" min={2} className={cn(field, 'h-9 w-20')} value={t.group_min} onChange={(e) => patchTicket(i, 'group_min', e.target.value)} placeholder="3" aria-label="Group size" />
                                                    <span>or more, and each ticket is {cur}</span>
                                                    <input type="number" min={0} step="0.01" className={cn(field, 'h-9 w-28')} value={t.group_price} onChange={(e) => patchTicket(i, 'group_price', e.target.value)} placeholder="15.00" aria-label="Group price per ticket" />
                                                </div>
                                                {(() => {
                                                    const min = parseInt(t.group_min || '0', 10);
                                                    const each = parseFloat(t.group_price || '0');
                                                    const price = parseFloat(t.price || '0');

                                                    if (!t.group_min && !t.group_price) {
                                                        return <p className="mt-1.5 text-xs text-muted-foreground">e.g. buy 3 or more at {cur}15 each — no need for a separate 3-pax ticket.</p>;
                                                    }

                                                    if (min < 2 || !(each > 0)) {
                                                        return <p className="mt-1.5 text-xs text-muted-foreground">Fill in both: a group of 2 or more, and the price per ticket.</p>;
                                                    }

                                                    if (each >= price) {
                                                        return <p className="mt-1.5 text-xs text-destructive">Make the group price lower than the selling price ({cur}{price.toFixed(2)}), or it won’t apply.</p>;
                                                    }

                                                    return <p className="mt-1.5 text-xs text-muted-foreground">{min} tickets cost {cur}{(min * each).toFixed(2)} instead of {cur}{(min * price).toFixed(2)}. Buyers see the deal on the event page.</p>;
                                                })()}
                                                {errors[`ticketTypes.${i}.group_price` as keyof typeof errors] && <p className="mt-1 text-xs text-destructive">{String(errors[`ticketTypes.${i}.group_price` as keyof typeof errors])}</p>}
                                            </div>
                                        )}
                                    </div>
                                )}

                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-4">
                                    <div className="grid gap-1.5">
                                        <Label>Quantity</Label>
                                        <input type="number" min={0} className={field} value={t.quantity} onChange={(e) => patchTicket(i, 'quantity', e.target.value)} placeholder="∞" />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label>Min / order</Label>
                                        <input type="number" min={1} className={field} value={t.min_per_order} onChange={(e) => patchTicket(i, 'min_per_order', e.target.value)} />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label>Max / order</Label>
                                        <input type="number" min={1} className={field} value={t.max_per_order} onChange={(e) => patchTicket(i, 'max_per_order', e.target.value)} />
                                    </div>
                                    <span className="flex items-end gap-2 pb-2 text-sm">
                                        <Switch checked={t.is_active} onCheckedChange={(v) => patchTicket(i, 'is_active', v)} aria-label="Active" />
                                        Active
                                    </span>
                                </div>
                            </div>
                        ))}
                    </div>
                    </>
                    )}

                    {(mode === 'reserved' || mode === 'tables') && (
                        <LayoutEditorOverlay
                            open={editorOpen}
                            onClose={() => setEditorOpen(false)}
                            mode={mode === 'tables' ? 'tables' : 'reserved'}
                            sections={data.sections}
                            onSections={(s) => setData('sections', s)}
                            tables={data.tables}
                            onTables={(t) => setData('tables', t)}
                            propsList={data.props}
                            onProps={(p) => setData('props', p)}
                            toolbar={mode === 'reserved' ? (
                                <>
                                    {seatTemplates.length > 0 && (
                                        <div className="w-44"><AppSelect value="" onChange={loadTemplate} options={[{ value: '', label: 'Load a template…' }, ...seatTemplates.map((t) => ({ value: String(t.id), label: t.name }))]} /></div>
                                    )}
                                    {data.sections.length > 0 && <Button type="button" variant="outline" size="sm" onClick={saveTemplate}><LayoutGrid className="size-3.5" /> Save template</Button>}
                                </>
                            ) : undefined}
                        />
                    )}
                </section>

                {/* Organizer's own extra fields on the checkout form. */}
                <section className="mb-6 rounded-xl border border-border bg-card p-5">
                    <h2 className="mb-4 text-sm font-semibold uppercase tracking-wide text-muted-foreground">
                        Additional fields
                    </h2>
                    <CustomFieldsBuilder
                        fields={data.custom_fields}
                        onChange={(next) => setData('custom_fields', next)}
                        errors={errors as unknown as Record<string, string>}
                    />
                </section>

                {/* Promo codes.
                    Lives in the builder rather than only on its own screen so a
                    launch offer can be set up with the event, instead of being
                    something you only discover exists after publishing. The
                    standalone screen keeps the redemption + revenue reporting. */}
                <section className="mb-6 rounded-xl border border-border bg-card p-5">
                    <div className="mb-1 flex flex-wrap items-center justify-between gap-2">
                        <h2 className="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Promo codes</h2>
                        {event?.slug && (
                            <a href={`/host/events/${event.slug}/discounts`} className="text-xs font-medium text-muted-foreground underline-offset-2 hover:text-foreground hover:underline">
                                Redemption report &rarr;
                            </a>
                        )}
                    </div>
                    <p className="mb-4 text-xs text-muted-foreground">
                        Buyers enter these at checkout. Turn on &ldquo;Show on event page&rdquo; to advertise one publicly;
                        leave it off for a private code you share yourself.
                    </p>

                    {data.discounts.length === 0 && (
                        <p className="mb-3 rounded-lg border border-dashed border-border px-3 py-4 text-center text-xs text-muted-foreground">
                            No promo codes. Add one to run an early-bird or partner offer.
                        </p>
                    )}

                    <div className="grid gap-3">
                        {data.discounts.map((d, i) => (
                            <div key={d.id ?? `new-${i}`} className="grid gap-3 rounded-lg border border-border p-3">
                                {/* Header: which code, and remove. The code gets a full row of
                                    its own — squeezed beside Type and Amount it shrank to a
                                    sliver on a phone. */}
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Promo code {i + 1}</span>
                                    <Button type="button" variant="ghost" size="sm" className="h-8 gap-1.5 text-destructive hover:bg-destructive/10 hover:text-destructive" onClick={() => removeDiscount(i)} aria-label={`Remove ${d.code || 'promo code'}`}>
                                        <Trash2 className="size-4" /> Remove
                                    </Button>
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor={`discount-code-${i}`} className="text-xs">Code</Label>
                                    <input
                                        id={`discount-code-${i}`}
                                        className={cn(field, 'font-mono text-base tracking-wider uppercase')}
                                        value={d.code}
                                        placeholder="EARLYBIRD"
                                        autoCapitalize="characters"
                                        autoCorrect="off"
                                        spellCheck={false}
                                        onChange={(e) => updateDiscount(i, { code: e.target.value.toUpperCase().replace(/[^A-Z0-9._-]/g, '') })}
                                    />
                                    {discountError(i, 'code') && <p className="text-xs text-destructive">{discountError(i, 'code')}</p>}
                                </div>
                                <div className="grid grid-cols-2 gap-3">
                                    <div className="grid gap-1.5">
                                        <Label className="text-xs">Discount type</Label>
                                        <AppSelect
                                            value={d.kind}
                                            onChange={(v) => updateDiscount(i, { kind: v as DiscountRow['kind'] })}
                                            options={[{ value: 'percent', label: 'Percent (%)' }, { value: 'fixed', label: `Amount (${cur})` }]}
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor={`discount-value-${i}`} className="text-xs">{d.kind === 'percent' ? 'Percent off' : `${cur} off`}</Label>
                                        <input
                                            id={`discount-value-${i}`}
                                            type="number" step="0.01" min="0.01" max={d.kind === 'percent' ? 100 : undefined}
                                            inputMode="decimal"
                                            className={field}
                                            value={d.value}
                                            onChange={(e) => updateDiscount(i, { value: e.target.value })}
                                        />
                                        {discountError(i, 'value') && <p className="text-xs text-destructive">{discountError(i, 'value')}</p>}
                                    </div>
                                </div>

                                <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor={`discount-min-${i}`} className="text-xs">Min spend ({cur})</Label>
                                        <input id={`discount-min-${i}`} type="number" step="0.01" min="0" className={field} value={d.min_subtotal} placeholder="Any" onChange={(e) => updateDiscount(i, { min_subtotal: e.target.value })} />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor={`discount-max-${i}`} className="text-xs">Max uses</Label>
                                        <input id={`discount-max-${i}`} type="number" min="1" className={field} value={d.max_redemptions} placeholder="Unlimited" onChange={(e) => updateDiscount(i, { max_redemptions: e.target.value })} />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor={`discount-from-${i}`} className="text-xs">Starts</Label>
                                        <input id={`discount-from-${i}`} type="date" className={field} value={d.starts_at} onChange={(e) => updateDiscount(i, { starts_at: e.target.value })} />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor={`discount-to-${i}`} className="text-xs">Ends</Label>
                                        <input id={`discount-to-${i}`} type="date" className={field} value={d.ends_at} onChange={(e) => updateDiscount(i, { ends_at: e.target.value })} />
                                        {discountError(i, 'ends_at') && <p className="text-xs text-destructive">{discountError(i, 'ends_at')}</p>}
                                    </div>
                                </div>
                                {(d.starts_at || d.ends_at) && (
                                    <p className="-mt-1 text-xs text-muted-foreground">
                                        {d.starts_at ? `Works from 12:00 AM on ${niceDate(d.starts_at)}` : 'Works from now'}
                                        {d.ends_at ? ` until 11:59 PM on ${niceDate(d.ends_at)}` : ''} ({data.timezone.replace('_', ' ')} time).
                                    </p>
                                )}

                                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                    <div className="rounded-lg border border-border p-3">
                                        <SwitchField checked={d.is_active} onCheckedChange={(v) => updateDiscount(i, { is_active: v })} label="Active" description="Off pauses the code without deleting it." />
                                    </div>
                                    <div className="rounded-lg border border-border p-3">
                                        <SwitchField checked={d.is_public} onCheckedChange={(v) => updateDiscount(i, { is_public: v })} label="Show on event page" description="Advertise it publicly so buyers can apply it in one tap." />
                                    </div>
                                </div>

                                {(d.redemptions ?? 0) > 0 && (
                                    <p className="text-xs text-muted-foreground">
                                        Used {d.redemptions} time{d.redemptions === 1 ? '' : 's'}. Removing it here switches it off
                                        rather than deleting it, so those orders keep their record.
                                    </p>
                                )}
                            </div>
                        ))}
                    </div>

                    <Button type="button" variant="outline" size="sm" className="mt-3" onClick={() => setData('discounts', [...data.discounts, emptyDiscount()])}>
                        <Plus className="size-3.5" /> Add promo code
                    </Button>
                </section>

                {/* Event page sections */}
                <section className="grid gap-3 rounded-xl border border-border bg-card p-4 shadow-sm">
                    <h2 className="text-sm font-semibold">Event page</h2>
                    <div className="rounded-lg border border-border p-3">
                        <SwitchField checked={data.show_participants} onCheckedChange={(v) => setData('show_participants', v)} label="Show participants" description="Display who's going on the event page." />
                    </div>
                    <div className="rounded-lg border border-border p-3">
                        <SwitchField checked={data.show_reviews} onCheckedChange={(v) => setData('show_reviews', v)} label="Show reviews & ratings" description="Let attendees rate and review; show the average on the page." />
                    </div>
                    <div className="rounded-lg border border-border p-3">
                        <SwitchField
                            checked={data.daily_checkin}
                            onCheckedChange={(v) => setData('daily_checkin', v)}
                            label="Check in every day"
                            description="For events that run over several days (a week-long programme, volunteers): each ticket is scanned once per day, and the Attendance page shows who came on which day, with an export."
                        />
                    </div>
                    <div className="grid gap-2 rounded-lg border border-border p-3">
                        <div>
                            <div className="text-sm font-medium">Refund policy</div>
                            <div className="text-xs text-muted-foreground">Controls whether attendees can request a refund. You always decide each request.</div>
                        </div>
                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-[1fr_1.5fr]">
                            <AppSelect value={data.refund_policy} onChange={(v) => setData('refund_policy', v)} options={[
                                { value: 'until_event', label: 'Refundable until event starts' },
                                { value: 'anytime', label: 'Refundable anytime' },
                                { value: 'no_refunds', label: 'No refunds' },
                            ]} />
                            <input className={field} value={data.refund_policy_note ?? ''} onChange={(e) => setData('refund_policy_note', e.target.value)} placeholder="Optional note shown to attendees" />
                        </div>
                    </div>
                </section>

                {/* Actions — generous, responsive spacing off the last card */}
                <div className="mt-8 flex flex-col-reverse gap-3 border-t border-border pt-6 sm:flex-row sm:items-center sm:justify-end">
                    {uploadingAny && <span className="text-xs text-muted-foreground sm:mr-auto">Finishing image upload…</span>}
                    <Button type="button" variant="outline" className="w-full sm:w-auto" disabled={processing || uploadingAny} onClick={() => save(false)}>Save draft</Button>
                    <Button type="button" className="w-full sm:w-auto" disabled={processing || uploadingAny} onClick={() => save(true)}>Publish</Button>
                </div>
            </form>
        </>
    );
}

EventForm.layout = {
    breadcrumbs: [
        { title: 'Events', href: '/host/events' },
        { title: 'Builder', href: '/host/events/create' },
    ],
};
