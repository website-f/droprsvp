<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class MenuItem extends Model
{
    /**
     * Where a link shows:
     *  - header: the main bar, next to the search;
     *  - topbar: the slim strip above it, right-hand side ("Become an
     *    organizer", "Help", "Contact"…).
     */
    public const LOCATIONS = ['header', 'topbar'];

    protected $fillable = ['location', 'label', 'url', 'new_tab', 'sort'];

    protected $casts = [
        'new_tab' => 'boolean',
        'sort' => 'integer',
    ];

    protected static function booted(): void
    {
        // Keep the cached public navigation in sync with any change.
        static::saved(fn () => self::forgetCache());
        static::deleted(fn () => self::forgetCache());
    }

    public static function forgetCache(): void
    {
        foreach (self::LOCATIONS as $location) {
            Cache::forget('nav.'.$location);
        }
    }

    /** The header navigation, ordered — cached for the public site. */
    public static function header(): array
    {
        return self::at('header');
    }

    /** The top strip's links (right-hand side), ordered — cached. */
    public static function topbar(): array
    {
        return self::at('topbar');
    }

    private static function at(string $location): array
    {
        return Cache::rememberForever('nav.'.$location, fn () => static::query()
            ->where('location', $location)
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['label', 'url', 'new_tab'])
            ->map(fn ($i) => ['label' => $i->label, 'url' => $i->url, 'new_tab' => $i->new_tab])
            ->all());
    }
}
