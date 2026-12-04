<?php

namespace App\Support;

use App\Models\Event;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * An event's address, from its title.
 *
 * Two events with the same title — a weekly session, a re-run — used to
 * become title, title-2, title-3: nobody can tell from the link which is which.
 * The second one now takes its date instead (yymmdd, in the event's own time
 * zone): free-blood-on-the-clocktower-online-session-261204. Only when even
 * that is taken (two sessions on one day) does a number follow.
 */
final class EventSlug
{
    public static function unique(string $title, CarbonInterface|string|null $startsAt = null, ?string $timezone = null, ?int $exceptId = null): string
    {
        $base = Str::limit(Str::slug($title) ?: 'event', 200, '');

        if (! self::taken($base, $exceptId)) {
            return $base;
        }

        if ($startsAt) {
            $date = ($startsAt instanceof CarbonInterface ? $startsAt : Carbon::parse($startsAt))
                ->copy()->setTimezone($timezone ?: config('app.display_timezone', 'Asia/Kuala_Lumpur'))
                ->format('ymd');
            $dated = $base.'-'.$date;

            if (! self::taken($dated, $exceptId)) {
                return $dated;
            }
            $base = $dated;
        }

        $i = 2;
        while (self::taken($base.'-'.$i, $exceptId)) {
            $i++;
        }

        return $base.'-'.$i;
    }

    /** A duplicate's placeholder address ("…-copy", "…-copy-2"), to be replaced when it goes live. */
    public static function isCopy(?string $slug): bool
    {
        return (bool) preg_match('/-copy(-\d+)?$/', (string) $slug);
    }

    private static function taken(string $slug, ?int $exceptId): bool
    {
        return Event::withTrashed()->where('slug', $slug)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->exists();
    }
}
