<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CashierShift extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'cashier_id',
        'cashier_name',
        'cashier_code',
        'branch_id',
        'branch_name',
        'warehouse_id',
        'warehouse_name',
        'opened_at',
        'closed_at',
        'opening_cash',
        'closing_cash_actual',
        'total_cash_sales',
        'total_non_cash_sales',
        'total_cash_in',
        'total_cash_out',
        'status',
        'closing_notes',
        'is_inspected',
        'inspected_at',
        'inspected_by',
    ];

    protected function casts(): array
    {
        return [
            'cashier_id' => 'integer',
            'branch_id' => 'integer',
            'warehouse_id' => 'integer',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'opening_cash' => 'float',
            'closing_cash_actual' => 'float',
            'total_cash_sales' => 'float',
            'total_non_cash_sales' => 'float',
            'total_cash_in' => 'float',
            'total_cash_out' => 'float',
            'is_inspected' => 'boolean',
            'inspected_at' => 'datetime',
        ];
    }
}

