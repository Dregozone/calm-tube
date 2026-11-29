<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channels', function (Blueprint $table): void {
            // Deleting a group leaves its channels ungrouped, never deleted.
            $table->foreignId('channel_group_id')->nullable()->after('is_followed')
                ->constrained('channel_groups')->nullOnDelete();

            // "Keep" on the channels page's list of channels you have stopped
            // watching: quiet for one more window, then asked again.
            $table->timestamp('dormant_kept_at')->nullable()->after('snoozed_until');
        });
    }

    public function down(): void
    {
        Schema::table('channels', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('channel_group_id');
            $table->dropColumn('dormant_kept_at');
        });
    }
};
