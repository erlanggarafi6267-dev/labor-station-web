<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ingredient extends Model
{
    protected $hidden = [
        'average_unit_cost',
    ];

    protected $fillable = [
        'name',
        'unit',
        'current_stock',
        'minimum_stock',
        'average_unit_cost',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'current_stock' => 'decimal:3',
            'minimum_stock' => 'decimal:3',
            'average_unit_cost' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }
}