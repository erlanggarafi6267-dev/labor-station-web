<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashDrawerMovement extends Model
{
    protected $fillable = [
        'cashier_shift_id',
        'user_id',
        'refund_id',
        'idempotency_key',
        'request_hash',
        'type',
        'amount',
        'reason',
        'movement_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'movement_at' => 'datetime',
        ];
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'cashier_shift_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
