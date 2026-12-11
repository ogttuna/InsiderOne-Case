<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_revisions', function (Blueprint $table) {
            $table->jsonb('rule')->nullable();
        });

        // Rules were immutable before this migration, so every historical revision had its campaign's rule.
        // Approved audiences, messages and queued jobs are deliberately untouched.
        DB::statement('UPDATE campaign_revisions AS revision SET rule = campaign.rule FROM campaigns AS campaign WHERE revision.campaign_id = campaign.id');
        DB::statement('ALTER TABLE campaign_revisions ALTER COLUMN rule SET NOT NULL');
    }

    public function down(): void
    {
        Schema::table('campaign_revisions', function (Blueprint $table) {
            $table->dropColumn('rule');
        });
    }
};
