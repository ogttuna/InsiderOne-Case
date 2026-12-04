<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Scheduled sending (DECISIONS.md §24). The time the marketer chose at approval (null: sent at approval) and
        // when a schedule was cancelled before it started. Absolute times; the screen shows them in the user's zone.
        Schema::table('campaigns', function (Blueprint $table) {
            $table->timestampTz('scheduled_for')->nullable();
            $table->timestampTz('schedule_cancelled_at')->nullable();
        });

        // A message is never sent before this time, and its delivery deadline counts from it: the approval for a
        // campaign sent at once, the chosen time for a scheduled one. Messages written before scheduling existed
        // started at their approval, when they were written.
        Schema::table('messages', function (Blueprint $table) {
            $table->timestampTz('not_before')->nullable();
        });
        DB::table('messages')->whereNull('not_before')->update(['not_before' => DB::raw('created_at')]);
        Schema::table('messages', function (Blueprint $table) {
            $table->timestampTz('not_before')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('not_before');
        });
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn(['scheduled_for', 'schedule_cancelled_at']);
        });
    }
};
