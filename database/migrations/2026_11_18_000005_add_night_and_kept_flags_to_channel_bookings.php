<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two facts about an imported stay that the sync had been guessing at.
 *
 * `holds_nights`: whether this block actually took its nights. One that
 * collided with a direct booking was flagged and took nothing — and was
 * later released as if it had, taking the direct guest's night with it.
 *
 * `kept_at`: staff looked at a stay the feed had dropped and said it is
 * real. Without it "keep blocked" lasted three syncs before asking again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_bookings', function (Blueprint $table): void {
            $table->boolean('holds_nights')->default(true);
            $table->timestamp('kept_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('channel_bookings', function (Blueprint $table): void {
            $table->dropColumn(['holds_nights', 'kept_at']);
        });
    }
};
