<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SavingsPotMovement extends Model
{
    protected $fillable = [
        'savings_pot_id', 'hotel_id', 'outlet_id', 'type', 'amount', 'balance_before',
        'balance_after', 'account_type', 'business_date', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'balance_before' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'business_date' => 'date',
        ];
    }

    public function savingsPot(): BelongsTo
    {
        return $this->belongsTo(SavingsPot::class);
    }

    public function hotel(): BelongsTo
    {
        return $this->belongsTo(Hotel::class);
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
