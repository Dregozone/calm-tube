<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where you are up to in a course, kept by Calm Tube alone.
     *
     * Personal Assistant only takes a percentage, so the link to the lesson
     * you stopped at and a word on where that is live here. A refresh updates
     * rows by reading_list_id without touching these columns, so they last as
     * long as the course stays on the list.
     */
    public function up(): void
    {
        Schema::table('reading_list_courses', function (Blueprint $table): void {
            $table->text('resume_url')->nullable()->after('notes');
            $table->string('resume_note')->nullable()->after('resume_url');
            $table->timestamp('progress_recorded_at')->nullable()->after('resume_note');
        });
    }

    public function down(): void
    {
        Schema::table('reading_list_courses', function (Blueprint $table): void {
            $table->dropColumn(['resume_url', 'resume_note', 'progress_recorded_at']);
        });
    }
};
