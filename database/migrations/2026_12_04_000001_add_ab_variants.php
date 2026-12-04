<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A/B campaigns (DECISIONS.md §25): chosen at generation and fixed afterwards. Every revision of such a
        // campaign carries a second set of texts (variant B); the existing columns are variant A.
        Schema::table('campaigns', function (Blueprint $table) {
            $table->boolean('ab_test')->default(false);
        });

        Schema::table('campaign_revisions', function (Blueprint $table) {
            $table->text('b_sms_text')->nullable();
            $table->text('b_email_subject')->nullable();
            $table->text('b_email_body')->nullable();
        });

        DB::statement('alter table campaign_revisions add constraint campaign_revisions_variant_b_whole check ('
            .'(b_sms_text is null and b_email_subject is null and b_email_body is null) or '
            .'(b_sms_text is not null and b_email_subject is not null and b_email_body is not null))');

        // The variant a message was written from, fixed at approval with its text: 'a' or 'b', null for a campaign
        // with one content. Nothing ever changes it, so a retry or a restart sends the same variant.
        Schema::table('messages', function (Blueprint $table) {
            $table->char('variant', 1)->nullable();
        });

        DB::statement("alter table messages add constraint messages_variant_known check (variant is null or variant in ('a', 'b'))");
    }

    public function down(): void
    {
        DB::statement('alter table messages drop constraint if exists messages_variant_known');
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('variant');
        });

        DB::statement('alter table campaign_revisions drop constraint if exists campaign_revisions_variant_b_whole');
        Schema::table('campaign_revisions', function (Blueprint $table) {
            $table->dropColumn(['b_sms_text', 'b_email_subject', 'b_email_body']);
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn('ab_test');
        });
    }
};
