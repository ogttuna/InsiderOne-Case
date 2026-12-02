<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every audience state a campaign's review screen was shown, person by person: who was in it, which channels
        // reached them, at which address, and the values their messages are filled in with. A state never changes;
        // a later change shows as a difference against it. The approved one is what sending will use
        // (DECISIONS.md §16).
        Schema::create('campaign_audiences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->char('version', 64);
            $table->date('reference_date');
            $table->unsignedInteger('matching');
            $table->unsignedInteger('reachable');
            $table->unsignedInteger('sms');
            $table->unsignedInteger('email');
            $table->jsonb('members');
            $table->timestampTz('created_at');

            $table->unique(['campaign_id', 'version']);
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->foreignId('approved_audience_id')->nullable()->after('approved_revision')->constrained('campaign_audiences');
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_audience_id');
        });

        Schema::dropIfExists('campaign_audiences');
    }
};
