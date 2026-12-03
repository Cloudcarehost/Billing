<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Outlet extends Model
{
    use HasFactory;

    protected $attributes = [
        'order_flow' => 'kitchen',
        'minimum_bill_enabled' => false,
        'minimum_bill_amount' => 0,
        'minimum_bill_tax_rate' => 0,
    ];

    protected $fillable = [
        'hotel_id', 'name', 'code', 'invoice_prefix', 'address', 'is_active', 'order_flow',
        'minimum_bill_enabled', 'minimum_bill_amount', 'minimum_bill_tax_rate',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'minimum_bill_enabled' => 'boolean',
            'minimum_bill_amount' => 'decimal:2',
            'minimum_bill_tax_rate' => 'decimal:4',
        ];
    }

    public function hotel(): BelongsTo
    {
        return $this->belongsTo(Hotel::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(InventoryStock::class);
    }

    public function diningTables(): HasMany
    {
        return $this->hasMany(DiningTable::class);
    }

    public function kitchenStations(): HasMany
    {
        return $this->hasMany(KitchenStation::class);
    }

    public function diningSessions(): HasMany
    {
        return $this->hasMany(DiningSession::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function invoiceSequences(): HasMany
    {
        return $this->hasMany(InvoiceSequence::class);
    }

    public function customerComplaints(): HasMany
    {
        return $this->hasMany(CustomerComplaint::class);
    }

    public function dailyMoneyRegisters(): HasMany
    {
        return $this->hasMany(DailyMoneyRegister::class);
    }

    public function savingsPots(): HasMany
    {
        return $this->hasMany(SavingsPot::class);
    }

    public function productShortcuts(): HasMany
    {
        return $this->hasMany(OutletProductShortcut::class);
    }
}
