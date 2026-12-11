<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Channels whose new videos go straight onto the feed's Saved tab rather
     * than Unwatched, for the ones you always save for later anyway.
     */
    public function up(): void
    {
        Schema::table('channels', function (Blueprint $table): void {
            // Off by default: only videos found after you switch it on are saved.
            $table->boolean('saves_new_videos_for_later')->default(false)->after('summarizes_descriptions');
        });
    }

    public function down(): void
    {
        Schema::table('channels', function (Blueprint $table): void {
            $table->dropColumn('saves_new_videos_for_later');
        });
    }
};
