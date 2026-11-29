<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Starting links for the new top bar (right-hand side). Editable under
 * Admin → Content → Menu → Top bar; only added when that menu is empty, so
 * re-running never duplicates or overwrites the admin's choice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('menu_items')->where('location', 'topbar')->exists()) {
            return;
        }

        $now = now();
        DB::table('menu_items')->insert([
            ['location' => 'topbar', 'label' => 'Become an organizer', 'url' => '/get-started', 'new_tab' => false, 'sort' => 0, 'created_at' => $now, 'updated_at' => $now],
            ['location' => 'topbar', 'label' => 'Help centre', 'url' => '/help', 'new_tab' => false, 'sort' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['location' => 'topbar', 'label' => 'Contact us', 'url' => '/contact', 'new_tab' => false, 'sort' => 2, 'created_at' => $now, 'updated_at' => $now],
        ]);

        Cache::forget('nav.topbar');
    }

    public function down(): void
    {
        DB::table('menu_items')->where('location', 'topbar')->delete();
        Cache::forget('nav.topbar');
    }
};
