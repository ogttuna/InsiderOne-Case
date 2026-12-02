<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Until when a 429 paused the channel, in microseconds since the epoch. A worker that took its slot before the
     * 429 and slept until it looks here before calling (DECISIONS.md §19).
     */
    public function up(): void
    {
        Schema::table('channel_rate_limits', function (Blueprint $table) {
            $table->bigInteger('paused_until_us')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('channel_rate_limits', function (Blueprint $table) {
            $table->dropColumn('paused_until_us');
        });
    }
};
