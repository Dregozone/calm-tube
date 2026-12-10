<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A short summary of a video's archived description, written by the AI
     * model once, for channels you have switched it on for. The description
     * itself is never touched.
     */
    public function up(): void
    {
        Schema::table('channels', function (Blueprint $table): void {
            // Off by default: each summary is a model call, and in production a paid one.
            $table->boolean('summarizes_descriptions')->default(false)->after('muted_words');
        });

        Schema::table('videos', function (Blueprint $table): void {
            $table->text('description_summary')->nullable()->after('description');
            // Set once the model has answered, even with nothing usable, so it is never asked again.
            $table->timestamp('summarized_at')->nullable()->after('description_summary');
        });
    }

    public function down(): void
    {
        Schema::table('videos', function (Blueprint $table): void {
            $table->dropColumn(['description_summary', 'summarized_at']);
        });

        Schema::table('channels', function (Blueprint $table): void {
            $table->dropColumn('summarizes_descriptions');
        });
    }
};
