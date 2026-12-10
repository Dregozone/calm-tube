<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('videos', function (Blueprint $table): void {
            // When a finished stream went live. Marks the card "Was live", so
            // a stream and the edited upload of it are easy to tell apart.
            $table->timestamp('streamed_at')->nullable()->after('scheduled_start_at');

            // Set while YouTube will not let this app's player show the video:
            // embedding turned off, age restricted or blocked in your region.
            // Still in the feed, marked "Can't play here".
            $table->timestamp('not_embeddable_at')->nullable()->after('unavailable_at');
        });
    }

    public function down(): void
    {
        Schema::table('videos', function (Blueprint $table): void {
            $table->dropColumn(['streamed_at', 'not_embeddable_at']);
        });
    }
};
