<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Quotation extends Model
{
    use HasFactory;

    protected $fillable = [
        'reference_no',
        'customer_id',
        'customer_name',
        'warehouse_id',
        'warehouse_name',
        'date',
        'tax_rate',
        'tax_amount',
        'discount',
        'shipping',
        'grand_total',
        'status', // Sent, Pending, Ordered, Expired
        'expiry_date',
        'notes',
        'created_by',
        'user_id',
        'user_name',
        'user_role',
    ];

    protected $casts = [
        'date' => 'datetime:Y-m-d H:i:s',
        'warehouse_id' => 'integer',
        'user_id' => 'integer',
        'expiry_date' => 'date:Y-m-d',
        'tax_rate' => 'float',
        'tax_amount' => 'float',
        'discount' => 'float',
        'shipping' => 'float',
        'grand_total' => 'float',
    ];

    public function setDateAttribute($value): void
    {
        if (is_string($value) && trim($value) !== '' && (str_contains($value, 'T') || str_ends_with($value, 'Z') || str_ends_with($value, 'z'))) {
            try {
                $this->attributes['date'] = \Carbon\Carbon::parse($value)->format('Y-m-d H:i:s');
                return;
            } catch (\Throwable $e) {
            }
        }
        $this->attributes['date'] = $value;
    }

    public function items()
    {
        return $this->hasMany(QuotationItem::class, 'quotation_id')->orderBy('id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function sale()
    {
        return $this->hasOne(Sale::class, 'quotation_id')
            ->whereNotIn('sales.status', ['Voided', 'Cancelled']);
    }
}
