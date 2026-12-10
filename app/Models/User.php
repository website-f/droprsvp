<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Edm\Consent;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'google_id', 'avatar', 'password', 'phone', 'gender', 'age_band', 'birth_year', 'city', 'country', 'notification_preferences', 'profile_completed_at', 'payout_bank_code', 'payout_bank_account_number', 'payout_bank_account_name', 'chip_bank_account_id'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable, PasskeyAuthenticatable, SoftDeletes, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'premium_until' => 'datetime',
            'profile_completed_at' => 'datetime',
            'disabled_at' => 'datetime',
            'must_set_password' => 'boolean',
            'buyer_notes' => 'boolean',
            'notification_preferences' => 'array',
            // Per-organizer booking-fee override (NULL = use the global rate).
            'platform_fee_percent' => 'decimal:2',
            'platform_fee_flat' => 'decimal:2',
        ];
    }

    /**
     * Non-transactional notification channels the user can opt out of. Keys map
     * to the toggles on Settings → Notifications; every category defaults to on.
     * Transactional mail (receipts, tickets, refund decisions, password) always
     * sends and is intentionally not listed here.
     *
     * @var array<string, string>
     */
    public const NOTIFICATION_CHANNELS = [
        'product_news' => 'Product news & announcements from DropRSVP',
        'event_reminders' => 'Reminders before events you’re attending',
        'organizer_updates' => 'Updates from organizers you follow',
        'chat_messages' => 'Emails about unread messages',
        'organizer_sales' => 'Emails when someone books one of your events',
    ];

    /**
     * Channels that only mean something to an organizer. They are hidden from
     * everyone else's settings page rather than offering a switch for mail
     * that could never arrive.
     *
     * @var list<string>
     */
    public const ORGANIZER_NOTIFICATION_CHANNELS = ['organizer_sales'];

    protected static function booted(): void
    {
        // Marketing consent is keyed on the address mail goes to. When someone
        // changes their email, the decision they made (an opt-OUT especially)
        // must follow them rather than staying behind on the old address.
        static::updated(function (User $user) {
            if ($user->wasChanged('email')) {
                Consent::moveToNewAddress($user, $user->getOriginal('email'), $user->email);
            }
        });
    }

    /** This user's notification settings, merged over the all-on defaults. */
    public function notificationSettings(): array
    {
        $saved = is_array($this->notification_preferences) ? $this->notification_preferences : [];

        $out = [];
        foreach (array_keys(self::NOTIFICATION_CHANNELS) as $key) {
            $out[$key] = (bool) ($saved[$key] ?? true);
        }

        return $out;
    }

    /**
     * The channels worth showing this user, in registry order.
     *
     * @return array<string, string>
     */
    public function notificationChannels(): array
    {
        if ($this->hasAnyRole(['organizer', 'superadmin'])) {
            return self::NOTIFICATION_CHANNELS;
        }

        return array_diff_key(self::NOTIFICATION_CHANNELS, array_flip(self::ORGANIZER_NOTIFICATION_CHANNELS));
    }

    /** Whether the user still wants a given non-transactional notification. */
    public function wantsNotification(string $channel): bool
    {
        $saved = is_array($this->notification_preferences) ? $this->notification_preferences : [];

        return (bool) ($saved[$channel] ?? true);
    }

    /** Whether the user currently holds an active premium membership. */
    public function isPremium(): bool
    {
        return $this->premium_until !== null && $this->premium_until->isFuture();
    }

    /** A disabled (suspended) account can't sign in and must be disabled before deletion. */
    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /**
     * Premium-level access for gating (full member lists, posting in discussions).
     * Superadmins always have it (platform owner); they never subscribe.
     */
    public function hasPremiumAccess(): bool
    {
        return $this->hasRole('superadmin') || $this->isPremium();
    }

    /** Superadmins run the platform and don't buy the consumer Premium membership. */
    public function canSubscribeToPremium(): bool
    {
        return ! $this->hasRole('superadmin');
    }

    /**
     * Whether this organizer is billed at a booking-fee rate of their own instead
     * of the platform-wide one. Set by an admin; see \App\Support\PlatformFee.
     */
    public function hasFeeOverride(): bool
    {
        return $this->platform_fee_percent !== null || $this->platform_fee_flat !== null;
    }

    /**
     * Put this organizer on their own booking-fee rate, or (with nulls) hand them
     * back to the global one. Deliberately not mass-assignable — it's money config
     * and may only be changed from the admin fee screens.
     */
    public function setFeeOverride(?float $percent, ?float $flat): void
    {
        $this->forceFill([
            'platform_fee_percent' => $percent,
            'platform_fee_flat' => $flat,
        ])->save();
    }

    /** A URL-safe organizer handle derived from the name, de-duplicated with a count. */
    public static function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'organizer';
        $slug = $base;
        $i = 2;
        while (static::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    /** Return this user's organizer slug, generating + saving one if missing. */
    public function ensureSlug(): string
    {
        if (blank($this->slug)) {
            $this->slug = static::uniqueSlug($this->name);
            $this->save();
        }

        return $this->slug;
    }

    /** Events this user hosts. */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    /**
     * May buyers leave "Notes for the organizer" at checkout for this
     * organizer's events? The admin's choice for them (users.buyer_notes),
     * else the platform default (Settings → Organizers, on unless changed).
     * Some organizers ask for it off: free-text requests they cannot honour
     * (a table, a seat) turn into complaints.
     */
    public function allowsBuyerNotes(): bool
    {
        return $this->buyer_notes ?? (bool) Setting::get('buyer_notes_default', true);
    }

    /** Money paid (or being paid) out to this organizer. */
    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class);
    }

    /** In-app bell notifications (distinct from Laravel's Notifiable channel). */
    public function appNotifications(): HasMany
    {
        return $this->hasMany(AppNotification::class)->latest();
    }

    public function organizerProfile(): HasOne
    {
        return $this->hasOne(OrganizerProfile::class);
    }

    /** Organizers this user follows. */
    public function following(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'follows', 'follower_id', 'organizer_id')->withTimestamps();
    }

    /** Users who follow this organizer. */
    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'follows', 'organizer_id', 'follower_id')->withTimestamps();
    }

    public function isFollowing(User $organizer): bool
    {
        return $this->following()->whereKey($organizer->id)->exists();
    }

    /** Collaborators this account owner has granted access to their events. */
    public function teamMembers(): HasMany
    {
        return $this->hasMany(TeamMember::class, 'owner_id');
    }

    /** Teams this user has been added to (as a collaborator). */
    public function teamMemberships(): HasMany
    {
        return $this->hasMany(TeamMember::class, 'member_id');
    }

    /**
     * Owner user-ids whose events this user may manage: their own, plus any owner
     * whose team they've been added to. Drives the host-panel event queries.
     *
     * @return array<int, int>
     */
    public function manageableOwnerIds(): array
    {
        return $this->teamMemberships()->pluck('owner_id')->push($this->id)->unique()->values()->all();
    }
}
