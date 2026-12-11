<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            // Only a send whose direct 429 answer is durably recorded earns an exclusion from the retry budget.
            // Historical calls cannot be reconstructed safely from the optional monitoring log.
            $table->unsignedInteger('rate_limited_attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('rate_limited_attempts');
        });
    }
};
