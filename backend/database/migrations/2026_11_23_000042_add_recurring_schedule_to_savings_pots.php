<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('savings_pots', function (Blueprint $table) {
            $table->string('target_schedule', 20)->default('one_time')->after('current_balance');
            $table->unsignedTinyInteger('target_day')->nullable()->after('target_date');
            $table->index(
                ['outlet_id', 'status', 'target_schedule', 'target_day'],
                'savings_pot_schedule_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('savings_pots', function (Blueprint $table) {
            $table->dropIndex('savings_pot_schedule_idx');
            $table->dropColumn(['target_schedule', 'target_day']);
        });
    }
};
