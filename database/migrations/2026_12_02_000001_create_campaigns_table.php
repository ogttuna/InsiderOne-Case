<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A campaign: the brief, its validated audience rule (fixed once saved) and where its review stands.
        // The texts live in campaign_revisions; `current_revision` is the latest one, the only one that can be
        // approved (DECISIONS.md §16).
        Schema::create('campaigns', function (Blueprint $table) {
            $table->id();
            $table->text('brief');
            $table->jsonb('rule');
            $table->string('status', 20)->default('draft')->index();
            $table->unsignedInteger('current_revision');
            $table->unsignedInteger('approved_revision')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampsTz();
        });

        // Every save is a new revision; a revision never changes, so an approval always names fixed texts.
        Schema::create('campaign_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->text('sms_text');
            $table->text('email_subject');
            $table->text('email_body');
            $table->string('source', 20);
            $table->timestampTz('created_at');

            $table->unique(['campaign_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_revisions');
        Schema::dropIfExists('campaigns');
    }
};
