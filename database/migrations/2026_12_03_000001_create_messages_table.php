<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One message per person and channel of an approved campaign, written in the approval's transaction together
        // with its queue job (DECISIONS.md §17). The text is filled in at approval from the approved revision and
        // the approved audience and never changes. Campaigns approved before this table existed have no messages and
        // are never sent.
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            // No foreign key: the person may later be deleted; the message keeps what was approved.
            $table->unsignedBigInteger('recipient_id');
            $table->string('recipient_name');
            $table->string('channel', 10);
            $table->string('address');
            $table->string('subject')->nullable();
            $table->text('body');
            // Sent with every call for this message: the provider accepts a key once (§17).
            $table->uuid('idempotency_key')->unique();
            $table->string('status', 20);
            $table->unsignedSmallInteger('attempts')->default(0);
            // An attempt's outcome was never learned: the provider may have accepted it (§18).
            $table->boolean('outcome_unknown')->default(false);
            $table->string('skip_reason', 40)->nullable();
            $table->text('last_error')->nullable();
            $table->string('provider_message_id')->nullable();
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            // The same person never gets a second message of a campaign on a channel (R-11).
            $table->unique(['campaign_id', 'recipient_id', 'channel']);
            $table->index(['campaign_id', 'status']);
        });

        // The next free call slot per channel, shared by every worker (§19). Microseconds since the epoch.
        Schema::create('channel_rate_limits', function (Blueprint $table) {
            $table->string('channel', 10)->primary();
            $table->bigInteger('next_slot_us');
        });

        DB::table('channel_rate_limits')->insert([
            ['channel' => 'sms', 'next_slot_us' => 0],
            ['channel' => 'email', 'next_slot_us' => 0],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_rate_limits');
        Schema::dropIfExists('messages');
    }
};
