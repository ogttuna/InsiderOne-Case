<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every call made to the provider, written by ProviderClient after its answer (DECISIONS.md §21): the call rate
        // and the 429s per channel. `created_at` is when the call started, by the app's clock, in microseconds.
        Schema::create('provider_calls', function (Blueprint $table) {
            $table->id();
            $table->string('channel', 10);
            // Not foreign keys: a log of what happened stays even if a campaign is removed.
            $table->unsignedBigInteger('campaign_id')->nullable();
            $table->unsignedBigInteger('message_id')->nullable();
            // send, lookup or list (the reconciliation's call).
            $table->string('kind', 10);
            // accepted, rate_limited, temporary, permanent, no_answer, not_accepted or listed.
            $table->string('outcome', 20);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->timestampTz('created_at', 6);

            $table->index(['channel', 'created_at']);
            $table->index(['campaign_id', 'channel']);
        });

        // Queue jobs whose latest runs ended with an exception, one row per job (by its uuid, which stays the same
        // when the job is released). Removed by the job's next run that ends without one (DECISIONS.md §21).
        Schema::create('queue_job_errors', function (Blueprint $table) {
            $table->uuid('job_uuid')->primary();
            $table->string('job_name');
            $table->unsignedBigInteger('message_id')->nullable();
            $table->unsignedInteger('errors');
            $table->text('last_error');
            $table->timestampTz('first_error_at');
            $table->timestampTz('last_error_at');
        });

        // The latest comparison of a finished campaign's messages with the provider's own records (DECISIONS.md §21).
        Schema::create('provider_reconciliations', function (Blueprint $table) {
            $table->foreignId('campaign_id')->primary()->constrained()->cascadeOnDelete();
            $table->timestampTz('checked_at');
            // Null when the provider could not be asked; `error` then says why.
            $table->unsignedInteger('provider_accepted')->nullable();
            $table->unsignedInteger('mismatches')->nullable();
            $table->jsonb('issues');
            $table->text('error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_reconciliations');
        Schema::dropIfExists('queue_job_errors');
        Schema::dropIfExists('provider_calls');
    }
};
