<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outlets', function (Blueprint $table): void {
            $table->boolean('minimum_bill_enabled')->default(false)->after('order_flow');
            $table->decimal('minimum_bill_amount', 14, 2)->default(0)->after('minimum_bill_enabled');
            $table->decimal('minimum_bill_tax_rate', 7, 4)->default(0)->after('minimum_bill_amount');
        });

        Schema::table('dining_sessions', function (Blueprint $table): void {
            $table->boolean('minimum_bill_enabled_snapshot')->default(false)->after('service_charge_amount');
            $table->decimal('minimum_bill_amount_snapshot', 14, 2)->default(0)->after('minimum_bill_enabled_snapshot');
            $table->decimal('minimum_bill_tax_rate_snapshot', 7, 4)->default(0)->after('minimum_bill_amount_snapshot');
            $table->boolean('minimum_bill_applied')->default(false)->after('minimum_bill_tax_rate_snapshot');
            $table->decimal('minimum_bill_charge', 14, 2)->default(0)->after('minimum_bill_applied');
            $table->decimal('minimum_bill_tax_amount', 14, 2)->default(0)->after('minimum_bill_charge');
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->decimal('minimum_bill_target', 14, 2)->default(0)->after('service_charge_amount');
            $table->decimal('minimum_bill_tax_rate', 7, 4)->default(0)->after('minimum_bill_target');
            $table->boolean('minimum_bill_applied')->default(false)->after('minimum_bill_tax_rate');
            $table->decimal('minimum_bill_charge', 14, 2)->default(0)->after('minimum_bill_applied');
            $table->decimal('minimum_bill_tax_amount', 14, 2)->default(0)->after('minimum_bill_charge');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn([
                'minimum_bill_target', 'minimum_bill_tax_rate', 'minimum_bill_applied',
                'minimum_bill_charge', 'minimum_bill_tax_amount',
            ]);
        });

        Schema::table('dining_sessions', function (Blueprint $table): void {
            $table->dropColumn([
                'minimum_bill_enabled_snapshot', 'minimum_bill_amount_snapshot', 'minimum_bill_tax_rate_snapshot',
                'minimum_bill_applied', 'minimum_bill_charge', 'minimum_bill_tax_amount',
            ]);
        });

        Schema::table('outlets', function (Blueprint $table): void {
            $table->dropColumn(['minimum_bill_enabled', 'minimum_bill_amount', 'minimum_bill_tax_rate']);
        });
    }
};
