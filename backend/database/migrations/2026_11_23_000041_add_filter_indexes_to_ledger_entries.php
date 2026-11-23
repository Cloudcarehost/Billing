<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->index(
                ['hotel_id', 'outlet_id', 'occurred_on', 'created_by'],
                'ledger_entry_creator_filter_idx'
            );
            $table->index(
                ['hotel_id', 'outlet_id', 'occurred_on', 'category'],
                'ledger_entry_category_filter_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->dropIndex('ledger_entry_creator_filter_idx');
            $table->dropIndex('ledger_entry_category_filter_idx');
        });
    }
};
