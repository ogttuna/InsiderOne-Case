<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Campaign recipients (seeded mock people). Not the `users` table, which is kept for app sign-in.
        Schema::create('recipients', function (Blueprint $table) {
            $table->id();
            $table->string('external_ref')->unique();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('email')->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('city')->index();
            $table->string('locale', 10)->default('tr');
            $table->boolean('sms_consent')->default(false);
            $table->boolean('email_consent')->default(false);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipients');
    }
};
