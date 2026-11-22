<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->string('payment_method', 20)->nullable()->after('type');
            $table->index(['hotel_id', 'outlet_id', 'occurred_on', 'type', 'payment_method'], 'ledger_expense_method_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->dropIndex('ledger_expense_method_idx');
            $table->dropColumn('payment_method');
        });
    }
};
