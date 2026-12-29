/**
 * Between an exact moment (ISO, as the server sends it) and what a
 * DateTimePicker holds: "YYYY-MM-DDTHH:mm" on this computer's clock.
 */
const pad = (n: number) => String(n).padStart(2, '0');

export function toPickerValue(iso?: string | null): string {
    if (!iso) {
        return '';
    }

    const d = new Date(iso);

    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

/** The exact moment a picked local time stands for, whatever timezone this computer is in. */
export function fromPickerValue(value?: string | null): string {
    return value ? new Date(value).toISOString() : '';
}

/** "28 Dec 2026, 8:53 pm" on this computer's clock. */
export function localTime(iso: string): string {
    return new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

/** "Asia/Kuala_Lumpur" as "Kuala Lumpur". */
export function localZoneName(): string {
    return (Intl.DateTimeFormat().resolvedOptions().timeZone.split('/').pop() ?? '').replace(/_/g, ' ');
}
