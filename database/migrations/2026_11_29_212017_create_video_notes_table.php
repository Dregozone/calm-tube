<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What you took from a video, in your own words. Yours, not the
     * uploader's: kept apart from the archived metadata, which never changes.
     */
    public function up(): void
    {
        Schema::create('video_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('video_id')->constrained()->cascadeOnDelete();
            $table->text('body');

            // A moment in the video the note is about, when it is about one.
            $table->unsignedInteger('at_seconds')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('video_notes');
    }
};
