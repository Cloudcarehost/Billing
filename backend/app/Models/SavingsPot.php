<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SavingsPot extends Model
{
    protected $fillable = [
        'hotel_id', 'outlet_id', 'name', 'purpose', 'target_amount', 'current_balance',
        'target_schedule', 'target_date', 'target_day', 'notes', 'status', 'created_by', 'updated_by', 'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'target_amount' => 'decimal:2',
            'current_balance' => 'decimal:2',
            'target_date' => 'date',
            'target_day' => 'integer',
            'archived_at' => 'datetime',
        ];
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

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(SavingsPotMovement::class);
    }
}
