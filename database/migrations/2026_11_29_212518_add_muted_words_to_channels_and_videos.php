<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Words you never want from a channel ("reacts", "LIVE", "#shorts"), and
     * when a video was set aside for having one in its archived title.
     */
    public function up(): void
    {
        Schema::table('channels', function (Blueprint $table): void {
            // A JSON list of words or phrases; null for none.
            $table->text('muted_words')->nullable()->after('sample_note');
        });

        Schema::table('videos', function (Blueprint $table): void {
            $table->timestamp('muted_at')->nullable()->after('sampled_out_at');
        });
    }

    public function down(): void
    {
        Schema::table('videos', function (Blueprint $table): void {
            $table->dropColumn('muted_at');
        });

        Schema::table('channels', function (Blueprint $table): void {
            $table->dropColumn('muted_words');
        });
    }
};
