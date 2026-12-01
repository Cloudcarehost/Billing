<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dining_session_timeline_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hotel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dining_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event_type', 80);
            $table->string('dedupe_key', 191)->nullable();
            $table->json('event_data')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['dining_session_id', 'occurred_at'], 'session_events_session_time_idx');
            $table->index(['hotel_id', 'occurred_at'], 'session_events_hotel_time_idx');
            $table->index(['hotel_id', 'outlet_id', 'occurred_at'], 'session_events_scope_time_idx');
            $table->index(['hotel_id', 'event_type', 'occurred_at'], 'session_events_type_time_idx');
            $table->unique(['hotel_id', 'dedupe_key'], 'session_events_hotel_dedupe_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dining_session_timeline_events');
    }
};
