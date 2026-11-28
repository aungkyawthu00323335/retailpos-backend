<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SupplierOpeningPayment extends Model
{
    use HasFactory;

    protected $table = 'supplier_opening_payments';

    protected $fillable = [
        'supplier_id',
        'reference_no',
        'warehouse_id',
        'warehouse_name',
        'cash_register_id',
        'payment_date',
        'payment_type',
        'amount',
        'notes',
        'user_id',
        'user_name',
        'user_role',
        'created_by',
    ];

    protected $casts = [
        'supplier_id' => 'integer',
        'warehouse_id' => 'integer',
        'cash_register_id' => 'integer',
        'user_id' => 'integer',
        'amount' => 'float',
    ];

    public function supplier()
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function cashRegister()
    {
        return $this->belongsTo(CashRegister::class, 'cash_register_id');
    }
}
