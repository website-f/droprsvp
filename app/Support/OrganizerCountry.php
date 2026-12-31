<?php

namespace App\Support;

use App\Models\Event;
use App\Models\User;

/**
 * The country an organizer registered to run events in, and what follows from
 * it: which regions they can put an event in, and so its currency and how it
 * is paid (CountryRates).
 *
 * They choose it on their application; an admin can change it on their
 * organizer page. An organizer registered in Malaysia is not offered
 * Singapore, and the other way round. Superadmins can use every region.
 */
final class OrganizerCountry
{
    /** ISO-2. */
    public static function of(User $organizer): string
    {
        if ($country = $organizer->organizerProfile?->country) {
            return strtoupper($country);
        }

        // Organizers from before there were applications: where their account
        // says they are, else where their events have been, else Malaysia.
        $name = mb_strtolower(trim((string) $organizer->country));
        foreach ($name !== '' ? Regions::enabled() : [] as $region) {
            if (mb_strtolower($region['name']) === $name) {
                return $region['country'];
            }
        }

        $last = $organizer->events()->latest('id')->value('region');

        return $last ? CountryRates::countryOf($last) : CountryRates::HOME;
    }

    /**
     * The regions an event may be put in: the owner's own country — plus the
     * one the event is already in, so an edit never forces it to move. All of
     * them for a superadmin, or when DropRSVP has no pages for the owner's
     * country (they have to list it somewhere).
     *
     * @return list<array<string, mixed>>
     */
    public static function regions(User $owner, ?User $editor = null, ?Event $event = null): array
    {
        $enabled = Regions::enabled();

        if (($editor ?? $owner)->hasRole('superadmin')) {
            return $enabled;
        }

        $country = self::of($owner);
        $own = array_filter($enabled, fn (array $r) => $r['country'] === $country);

        return $own === []
            ? $enabled
            : array_values(array_filter($enabled, fn (array $r) => $r['country'] === $country || $r['code'] === $event?->region));
    }
}
