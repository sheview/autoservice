<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two more kinds of a ticket's link:
 *
 *   staff  one of our own technicians, opened from the ticket page to use the on-site form
 *          (parts approval, work, sign-off) on a phone or a computer
 *   parts  sent to the customer to approve the parts to change (what and why, written by the
 *          technician when making the link): what the parts are drawn from stock or bought on
 *
 * Only widens the modes allowed and adds the parts asked for; nothing stored changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_field_links', function (Blueprint $table) {
            // A "parts" link: the parts to change and why, as the technician wrote them.
            $table->text('parts_request')->nullable()->after('holder_phone');
            $table->text('parts_reason')->nullable()->after('parts_request');
        });
        DB::statement('ALTER TABLE ticket_field_links DROP CONSTRAINT ticket_field_links_mode_check');
        DB::statement("ALTER TABLE ticket_field_links ADD CONSTRAINT ticket_field_links_mode_check CHECK (mode IN ('work', 'sign', 'staff', 'parts'))");
    }

    public function down(): void
    {
        // Back to the two kinds (every company's links: a schema change, not tenant data work).
        DB::table('ticket_field_links')->where('mode', 'staff')->update(['mode' => 'work']);
        DB::table('ticket_field_links')->where('mode', 'parts')->update(['mode' => 'sign']);
        DB::statement('ALTER TABLE ticket_field_links DROP CONSTRAINT ticket_field_links_mode_check');
        DB::statement("ALTER TABLE ticket_field_links ADD CONSTRAINT ticket_field_links_mode_check CHECK (mode IN ('work', 'sign'))");
        Schema::table('ticket_field_links', function (Blueprint $table) {
            $table->dropColumn(['parts_request', 'parts_reason']);
        });
    }
};
