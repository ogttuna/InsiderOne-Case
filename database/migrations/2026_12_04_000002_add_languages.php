<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Content by language (DECISIONS.md §26): the existing columns are the Turkish texts, these the English ones,
        // for variant A and, in an A/B campaign, variant B. Revisions saved before languages existed have none: their
        // English texts count as blank, so such a draft is approved only once someone writes them.
        Schema::table('campaign_revisions', function (Blueprint $table) {
            $table->text('en_sms_text')->nullable();
            $table->text('en_email_subject')->nullable();
            $table->text('en_email_body')->nullable();
            $table->text('b_en_sms_text')->nullable();
            $table->text('b_en_email_subject')->nullable();
            $table->text('b_en_email_body')->nullable();
        });

        DB::statement('alter table campaign_revisions add constraint campaign_revisions_english_whole check ('
            .'(en_sms_text is null and en_email_subject is null and en_email_body is null) or '
            .'(en_sms_text is not null and en_email_subject is not null and en_email_body is not null))');
        DB::statement('alter table campaign_revisions add constraint campaign_revisions_variant_b_english_whole check ('
            .'(b_en_sms_text is null and b_en_email_subject is null and b_en_email_body is null) or '
            .'(b_en_sms_text is not null and b_en_email_subject is not null and b_en_email_body is not null '
            .'and b_sms_text is not null))');

        // The language a message was written in, fixed at approval with its text. Null for messages written before
        // languages existed (all of them Turkish).
        Schema::table('messages', function (Blueprint $table) {
            $table->string('language', 2)->nullable();
        });

        DB::statement("alter table messages add constraint messages_language_known check (language is null or language in ('tr', 'en'))");
    }

    public function down(): void
    {
        DB::statement('alter table messages drop constraint if exists messages_language_known');
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('language');
        });

        DB::statement('alter table campaign_revisions drop constraint if exists campaign_revisions_variant_b_english_whole');
        DB::statement('alter table campaign_revisions drop constraint if exists campaign_revisions_english_whole');
        Schema::table('campaign_revisions', function (Blueprint $table) {
            $table->dropColumn(['en_sms_text', 'en_email_subject', 'en_email_body', 'b_en_sms_text', 'b_en_email_subject', 'b_en_email_body']);
        });
    }
};
