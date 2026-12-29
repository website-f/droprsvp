<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Promotion;
use App\Models\Ticket;
use App\Models\User;
use App\Support\PlatformFee;

class OverviewController extends Controller
{
    /** Superadmin platform overview + editable platform fee. */
    public function index()
    {
        $paid = Order::exceptTests()->where('status', 'paid');
        $gross = (float) (clone $paid)->sum(\DB::raw('total - refunded_amount'));

        return inertia('admin/overview', [
            'fee_percent' => PlatformFee::percent(),
            'fee_label' => PlatformFee::label(),
            'boost_revenue' => (float) Promotion::where('status', 'paid')->sum('amount'),
            'stats' => [
                'organizers' => User::has('events')->count(),
                'events' => Event::count(),
                'published' => Event::where('status', 'published')->count(),
                'tickets_sold' => Ticket::whereNotIn('event_id', Event::testIds())->whereIn('status', ['valid', 'checked_in'])->count(),
                'gross' => $gross,
                // Buyer-paid booking fees the platform kept (non-refundable).
                'platform_fees' => (float) Order::whereIn('status', ['paid', 'refunded'])->sum('fees'),
                'pending_payouts' => (float) Payout::where('status', 'pending')->sum('amount'),
                'paid_out' => (float) Payout::where('status', 'paid')->sum('amount'),
            ],
        ]);
    }
}
