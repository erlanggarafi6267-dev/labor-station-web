<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionItem extends Model
{
    protected $hidden = [
        'recipe_snapshot',
    ];

    protected $fillable = [
        'transaction_id',
        'product_id',
        'item_type',
        'temperature',
        'product_name_snapshot',
        'unit_price',
        'quantity',
        'subtotal',
        'recipe_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'integer',
            'quantity' => 'integer',
            'subtotal' => 'integer',
            'recipe_snapshot' => 'array',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}