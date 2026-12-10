<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-organizer switch for the "Notes for the organizer" box at checkout.
 * Null follows the platform default (Settings → Organizers); true / false is
 * an admin's choice for this organizer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('buyer_notes')->nullable()->after('platform_fee_flat');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('buyer_notes');
        });
    }
};
