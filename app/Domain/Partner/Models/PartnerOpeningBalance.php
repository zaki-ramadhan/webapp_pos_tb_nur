<?php

namespace App\Domain\Partner\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerOpeningBalance extends Model
{
    protected $fillable = [
        'partner_type',
        'partner_id',
        'entry_date',
        'amount',
        'currency',
        'reference_number',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
        ];
    }
}

