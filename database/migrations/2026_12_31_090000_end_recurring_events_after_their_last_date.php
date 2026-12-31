<?php

use App\Models\Event;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An event on several dates, with no end time on some, was saved without an
 * end (or with an early one) and closed after its first date. Work the end
 * out again from every date, the way saving an event does now.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('event_sessions')->groupBy('event_id')->havingRaw('count(*) > 1 and count(ends_at) < count(*)')->pluck('event_id');

        foreach ($ids->chunk(200) as $chunk) {
            $events = DB::table('events')->whereIn('id', $chunk)->get(['id', 'timezone']);
            $sessions = DB::table('event_sessions')->whereIn('event_id', $chunk)->get(['event_id', 'starts_at', 'ends_at'])->groupBy('event_id');

            foreach ($events as $event) {
                $dates = $sessions[$event->id]->map(fn ($s) => ['starts_at' => $s->starts_at, 'ends_at' => $s->ends_at]);

                DB::table('events')->where('id', $event->id)
                    ->update(['ends_at' => Event::lastEnd($dates, $event->timezone)?->format('Y-m-d H:i:s')]);
            }
        }
    }

    public function down(): void
    {
        // The old values were the bug; nothing to restore.
    }
};
