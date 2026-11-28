<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CashRegisterTransaction extends Model
{
    use HasFactory;

    protected $table = 'cash_register_transactions';

    protected $fillable = [
        'cash_register_id',
        'type',
        'amount',
        'reason',
        'authorized_by',
    ];

    protected $casts = [
        'amount' => 'float',
    ];

    public function cashRegister()
    {
        return $this->belongsTo(CashRegister::class, 'cash_register_id');
    }
}