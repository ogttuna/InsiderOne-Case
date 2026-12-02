<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A message keeps what the approved texts and the recipient give it, unshortened. A subject the screen accepts
     * (80 characters) can hold far more than 255 code points: 40 family emoji are 280. A full name joins two names of
     * up to 255 each. The provider decides the length of its ids. As varchar(255) they made the approval fail.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->text('recipient_name')->change();
            $table->text('subject')->nullable()->change();
            $table->text('provider_message_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('recipient_name')->change();
            $table->string('subject')->nullable()->change();
            $table->string('provider_message_id')->nullable()->change();
        });
    }
};
