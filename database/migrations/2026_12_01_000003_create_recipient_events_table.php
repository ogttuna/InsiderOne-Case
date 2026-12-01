<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Shopping history as an event log: "added to cart" and "purchased".
        Schema::create('recipient_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipient_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['cart_add', 'purchase']);
            $table->timestampTz('occurred_at');

            $table->index(['recipient_id', 'type', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipient_events');
    }
};
