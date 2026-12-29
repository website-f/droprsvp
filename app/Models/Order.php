<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    protected $fillable = [
        'reference', 'user_id', 'event_id', 'status', 'buyer_name', 'buyer_email', 'buyer_phone',
        'buyer_gender', 'buyer_age_band', 'buyer_birth_year', 'buyer_city', 'buyer_source', 'notes',
        'subtotal', 'discount', 'discount_code_id', 'fees', 'tax', 'total', 'refunded_amount', 'currency', 'gateway', 'payment_ref', 'payment_method', 'payment_brand', 'paid_at', 'refunded_at', 'meta',
        'custom_answers',
        'ga_claimed_at', 'ga_reported_at', 'ga_reported_via',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'fees' => 'decimal:2',
            'tax' => 'decimal:2',
            'total' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'ga_claimed_at' => 'datetime',
            'ga_reported_at' => 'datetime',
            'refunded_at' => 'datetime',
            'meta' => 'array',
            'custom_answers' => 'array',
        ];
    }

    /** Real sales only: leaves out orders made on a payment test (see Event::TEST). */
    public function scopeExceptTests(Builder $q): Builder
    {
        return $q->whereNotIn($q->qualifyColumn('event_id'), Event::testIds());
    }

    public function getRouteKeyName(): string
    {
        return 'reference';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function event(): BelongsTo
    {
        // A payment test's own records still know their event.
        return $this->belongsTo(Event::class)->withoutGlobalScope(Event::HIDE_TESTS);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function refundRequests(): HasMany
    {
        return $this->hasMany(RefundRequest::class);
    }

    public function discountCode(): BelongsTo
    {
        return $this->belongsTo(DiscountCode::class);
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    /**
     * Amount still refundable on a paid order. The buyer-paid platform booking fee
     * is non-refundable (industry standard), so only the ticket + tax portion
     * (total − fees) can be returned, minus anything already refunded.
     */
    public function remainingRefundable(): float
    {
        // The buyer pays the ticket price plus tax and nothing else — the
        // platform commission comes out of the organizer's takings, never the
        // buyer's card. So everything the buyer paid is refundable to them.
        //
        // This used to subtract `fees`, from when the buyer paid a booking fee on
        // top and that fee was kept on a refund. Under the current model that
        // would short the buyer by the commission on money they never paid.
        return max(0.0, round((float) $this->total - (float) $this->refunded_amount, 2));
    }

    /** Is there a refund request awaiting an organizer decision? */
    public function hasPendingRefund(): bool
    {
        return $this->refundRequests()->where('status', 'pending')->exists();
    }
}
