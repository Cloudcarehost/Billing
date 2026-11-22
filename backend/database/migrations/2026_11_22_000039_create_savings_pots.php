<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('savings_pots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hotel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('purpose', 30)->default('other');
            $table->decimal('target_amount', 14, 2);
            $table->decimal('current_balance', 14, 2)->default(0);
            $table->date('target_date')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['hotel_id', 'outlet_id', 'status']);
            $table->index(['outlet_id', 'target_date']);
        });

        Schema::create('savings_pot_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('savings_pot_id')->constrained()->cascadeOnDelete();
            $table->foreignId('hotel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->decimal('amount', 14, 2);
            $table->decimal('balance_before', 14, 2);
            $table->decimal('balance_after', 14, 2);
            $table->string('account_type', 30)->nullable();
            $table->date('business_date');
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['savings_pot_id', 'business_date', 'id']);
            $table->index(['hotel_id', 'outlet_id', 'business_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('savings_pot_movements');
        Schema::dropIfExists('savings_pots');
    }
};
