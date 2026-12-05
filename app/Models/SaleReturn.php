<?php

namespace App\Models;

use App\Models\Concerns\TracksRegisterSplitFlag;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SaleReturn extends Model
{
    use HasFactory;
    use TracksRegisterSplitFlag;

    /**
     * Per-PDO cached schema feature flags for projection & denormalized columns.
     *
     * @var array<string, array{line_tax: bool, items_table: bool, has_items_col: bool}>
     */
    private static array $schemaFeatureCache = [];

    private static function schemaFeatures($conn): array
    {
        $connName = $conn->getName();
        $key = $connName . ':' . spl_object_id($conn->getPdo());
        $cached = self::$schemaFeatureCache[$key] ?? null;
        if ($cached !== null && $cached['line_tax'] && $cached['items_table'] && $cached['has_items_col']) {
            return $cached;
        }
        $schema = Schema::connection($connName);
        $features = [
            'line_tax' => $cached['line_tax'] ?? false ?: $schema->hasColumn('sale_returns', 'line_tax_total'),
            'items_table' => $cached['items_table'] ?? false ?: $schema->hasTable('sale_return_items'),
            'has_items_col' => $cached['has_items_col'] ?? false ?: $schema->hasColumn('sale_returns', 'has_return_items'),
        ];
        return self::$schemaFeatureCache[$key] = $features;
    }

    /**
     * Distinguish genuine embedded line-item tax on a sale return payload line from
     * mirrored order-level tax so neither Dashboard/P&L nor Top Selling double-subtracts tax.
     */
    public static function extractEmbeddedLineTax(
        array $item,
        float $headerTax = 0.0,
        float $headerSubtotal = 0.0,
        float $headerTaxRate = 0.0
    ): float {
        $lTax = max(0.0, (float)($item['tax'] ?? 0));
        if ($lTax <= 0.00001) {
            return 0.0;
        }

        $qty = (float)($item['quantity'] ?? 0);
        $unitPrice = (float)($item['unit_price'] ?? ($item['price'] ?? 0));
        $lineDisc = max(0.0, (float)($item['discount'] ?? 0));
        $lineGross = $qty * $unitPrice;
        $lSub = isset($item['subtotal']) ? (float)$item['subtotal'] : max(0.0, $lineGross - $lineDisc);

        if ($lineGross > 0.0001) {
            $lineBase = max(0.0, $lineGross - $lineDisc);
            $isEmbedded = abs($lSub - ($lineBase + $lTax)) <= 0.02;
            $isMirrored = $headerTax > 0.001
                && abs($lSub - $lineGross) <= 0.02
                && abs($lTax - $headerTax) <= 0.02
                && ($headerTaxRate <= 0.001 || abs($headerTax - round($headerSubtotal * ($headerTaxRate / 100.0), 2)) <= 0.05);
            return ($isEmbedded && !$isMirrored) ? round($lTax, 2) : 0.0;
        }

        // Minimal payloads without unit_price: treat line tax as embedded only when no header tax is set
        // and subtotal explicitly covers the tax.
        if ($headerTax <= 0.001 && $lSub >= ($lTax - 0.02)) {
            return round($lTax, 2);
        }

        return 0.0;
    }

    /**
     * Resolve effective header subtotal for discount proration; falls back to summed line subtotals
     * when header subtotal is omitted/zero so header discounts are never silently dropped.
     */
    public static function computeEffectiveHeaderSubtotal(array $items, float $headerSubtotal): float
    {
        if ($headerSubtotal > 0.0001) {
            return $headerSubtotal;
        }
        $sum = 0.0;
        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            $qty = (float)($it['quantity'] ?? 0);
            $unitPrice = (float)($it['unit_price'] ?? ($it['price'] ?? 0));
            $lSub = isset($it['subtotal']) ? (float)$it['subtotal'] : ($qty * $unitPrice);
            if ($lSub > 0) {
                $sum += $lSub;
            }
        }
        return $sum;
    }

    /**
     * Compute canonical base quantity, embedded line tax, and tax-exclusive discount-prorated
     * net revenue for a single return line item.
     *
     * @return array{product_id: int, product_variant_id: ?int, base_quantity: float, net_revenue: float, embedded_tax: float, line_subtotal: float}|null
     */
    public static function parseReturnItemMetrics(
        array $item,
        float $effectiveHeaderSub,
        float $headerDisc,
        float $headerTax = 0.0,
        float $headerSubtotal = 0.0,
        float $headerTaxRate = 0.0
    ): ?array {
        $pid = isset($item['product_id']) ? (int)$item['product_id'] : 0;
        if ($pid <= 0) {
            return null;
        }
        $vid = !empty($item['product_variant_id']) ? (int)$item['product_variant_id'] : null;
        $qty = (float)($item['quantity'] ?? 0);
        $conv = (float)($item['conversion_rate'] ?? 1.0);
        if ($conv <= 0) {
            $conv = 1.0;
        }
        $baseQty = (float)($item['base_quantity'] ?? 0);
        if ($baseQty <= 0) {
            $baseQty = $qty * $conv;
        }
        $unitPrice = (float)($item['unit_price'] ?? ($item['price'] ?? 0));
        $lSub = isset($item['subtotal']) ? (float)$item['subtotal'] : ($qty * $unitPrice);
        $lTax = self::extractEmbeddedLineTax($item, $headerTax, $headerSubtotal, $headerTaxRate);
        $discShare = $effectiveHeaderSub > 0.0001 ? ($headerDisc * ($lSub / $effectiveHeaderSub)) : 0.0;
        $netRev = max(0.0, $lSub - $lTax - $discShare);

        return [
            'product_id' => $pid,
            'product_variant_id' => $vid,
            'base_quantity' => round($baseQty, 4),
            'net_revenue' => round($netRev, 4),
            'embedded_tax' => $lTax,
            'line_subtotal' => $lSub,
        ];
    }

    /**
     * Build normalized sale_return_items projection rows from a return's header + JSON items_payload.
     *
     * @return array<int, array{sale_return_id: int, product_id: int, product_variant_id: ?int, base_quantity: float, net_revenue: float}>
     */
    public static function buildReturnItemsProjectionRows(
        int $saleReturnId,
        ?string $itemsPayload,
        float $headerSubtotal,
        float $headerDiscount,
        float $headerTax = 0.0,
        float $headerTaxRate = 0.0
    ): array {
        $raw = (string)($itemsPayload ?? '');
        if ($raw === '' || $raw === '[]') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded)) {
            return [];
        }

        $effectiveHeaderSub = self::computeEffectiveHeaderSubtotal($decoded, $headerSubtotal);
        $rows = [];
        foreach ($decoded as $it) {
            if (!is_array($it)) {
                continue;
            }
            $metrics = self::parseReturnItemMetrics(
                $it,
                $effectiveHeaderSub,
                $headerDiscount,
                $headerTax,
                $headerSubtotal,
                $headerTaxRate
            );
            if ($metrics === null) {
                continue;
            }
            $rows[] = [
                'sale_return_id' => $saleReturnId,
                'product_id' => $metrics['product_id'],
                'product_variant_id' => $metrics['product_variant_id'],
                'base_quantity' => $metrics['base_quantity'],
                'net_revenue' => $metrics['net_revenue'],
            ];
        }
        return $rows;
    }

    /**
     * Synchronize this SaleReturn's normalized sale_return_items projection rows.
     */
    public function syncReturnItemsProjection(): void
    {
        if (empty($this->id)) {
            return;
        }
        $conn = $this->getConnection();
        $features = self::schemaFeatures($conn);
        if (!$features['items_table']) {
            return;
        }

        $db = DB::connection($conn->getName());
        $srId = (int)$this->id;
        $headerSubtotal = (float)($this->subtotal ?? 0);
        $headerDiscount = (float)($this->discount ?? 0) + (float)($this->getAttribute('points_discount') ?? 0);
        $headerTax = (float)($this->tax_amount ?? 0);
        $headerTaxRate = (float)($this->tax_rate ?? 0);

        $rows = self::buildReturnItemsProjectionRows(
            $srId,
            $this->items_payload,
            $headerSubtotal,
            $headerDiscount,
            $headerTax,
            $headerTaxRate
        );

        $db->table('sale_return_items')->where('sale_return_id', $srId)->delete();
        if (!empty($rows)) {
            $db->table('sale_return_items')->insert($rows);
        }

        if ($features['has_items_col']) {
            $db->table($this->getTable())->where('id', $srId)->update(['has_return_items' => 1]);
            $this->setAttribute('has_return_items', true);
            $this->syncOriginalAttribute('has_return_items');
        }
    }

    protected static function booted(): void
    {
        static::saving(function (self $ret): void {
            if (empty($ret->sale_id) && !empty($ret->sale_reference_no)) {
                $clean = trim((string)$ret->sale_reference_no);
                if ($clean !== '') {
                    $ret->sale_id = Sale::whereIn('reference_no', [
                        $clean,
                        str_replace('-', '_', $clean),
                        str_replace('_', '-', $clean),
                    ])->value('id');
                }
            }

            // Keep denormalized line_tax_total synchronized whenever items_payload or header tax fields change
            if (
                $ret->isDirty('items_payload')
                || $ret->isDirty('tax_amount')
                || $ret->isDirty('subtotal')
                || $ret->isDirty('tax_rate')
                || $ret->getAttribute('line_tax_total') === null
            ) {
                $features = self::schemaFeatures($ret->getConnection());
                if ($features['line_tax']) {
                    $lineTax = 0.0;
                    $raw = (string)($ret->items_payload ?? '');
                    if ($raw !== '' && $raw !== '[]' && stripos($raw, '"tax"') !== false) {
                        $decoded = json_decode($raw, true);
                        if (is_array($decoded)) {
                            $hTax = (float)($ret->tax_amount ?? 0);
                            $hSub = (float)($ret->subtotal ?? 0);
                            $hRate = (float)($ret->tax_rate ?? 0);
                            foreach ($decoded as $it) {
                                if (is_array($it)) {
                                    $lineTax += self::extractEmbeddedLineTax($it, $hTax, $hSub, $hRate);
                                }
                            }
                        }
                    }
                    $ret->setAttribute('line_tax_total', round($lineTax, 2));
                }
            }
        });

        static::saved(function (self $ret): void {
            if (
                $ret->wasRecentlyCreated
                || $ret->wasChanged(['items_payload', 'subtotal', 'discount', 'points_discount', 'tax_amount', 'tax_rate'])
            ) {
                $ret->syncReturnItemsProjection();
            }
        });

        static::deleted(function (self $ret): void {
            if (empty($ret->id)) {
                return;
            }
            $conn = $ret->getConnection();
            $features = self::schemaFeatures($conn);
            if ($features['items_table']) {
                DB::connection($conn->getName())
                    ->table('sale_return_items')
                    ->where('sale_return_id', (int)$ret->id)
                    ->delete();
            }
        });
    }

    protected $fillable = [
        'reference_no',
        'sale_id',
        'sale_reference_no',
        'customer_id',
        'customer_name',
        'warehouse_id',       // Fixed: was missing from $fillable — critical bug
        'warehouse_name',
        'date',
        'status', // Completed, Pending, Voided
        'tax_rate',
        'tax_amount',
        'line_tax_total',
        'has_return_items',
        'discount',
        'shipping',
        'subtotal',
        'grand_total',
        'paid_amount',
        'due_amount',
        'applied_credit_amount',
        'return_cost_total',
        'cost_variance',
        'payment_status',
        'payment_type',
        'cash_register_id',
        'notes',
        'void_reason',
        'voided_by',
        'voided_at',
        'return_reason',      // New: reason for the return
        'refund_tender',      // New: how refund is given (Cash, KBZPay, Store Credit, etc.)
        'items_payload',
        'payments_payload',
        'created_by',
        'user_id',
        'user_name',
        'user_role',
    ];

    protected $casts = [
        'tax_rate'     => 'float',
        'tax_amount'   => 'float',
        'line_tax_total' => 'float',
        'has_return_items' => 'boolean',
        'discount'     => 'float',
        'shipping'     => 'float',
        'subtotal'     => 'float',
        'grand_total'  => 'float',
        'paid_amount'  => 'float',
        'due_amount'   => 'float',
        'applied_credit_amount' => 'float',
        'return_cost_total' => 'float',
        'cost_variance' => 'float',
        'sale_id'      => 'integer',
        'warehouse_id' => 'integer',
        'cash_register_id' => 'integer',
        'user_id'      => 'integer',
        'voided_at'    => 'datetime',
    ];

    protected $appends = ['items', 'payments'];

    public function getPaymentsAttribute(): array
    {
        if ($this->payments_payload !== null && $this->payments_payload !== '') {
            $decoded = json_decode($this->payments_payload, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        if ((float)$this->paid_amount > 0.05 && strtolower(trim((string)$this->payment_status)) !== 'unpaid') {
            return [
                [
                    'id'              => 1,
                    'reference_no'    => !empty($this->reference_no) ? 'REF-' . $this->reference_no : 'REF-SR-001',
                    'payment_date'    => $this->date ?: now()->toDateTimeString(),
                    'payment_type'    => $this->refund_tender ?: ($this->payment_type ?: 'Cash'),
                    'amount'          => (float)$this->paid_amount,
                    'received_amount' => (float)$this->paid_amount,
                    'change_amount'   => 0.0,
                    'user_name'       => $this->user_name ?: ($this->created_by ?: 'Super Admin'),
                    'user_role'       => $this->user_role ?: 'Super Admin',
                    'notes'           => $this->notes ?: $this->return_reason,
                ]
            ];
        }

        return [];
    }

    public function getItemsAttribute()
    {
        if (!empty($this->items_payload)) {
            $decoded = json_decode($this->items_payload, true);
            if (is_array($decoded) && !empty($decoded)) {
                return $decoded;
            }
        }

        // Try to load items from linked sale if available
        if (!empty($this->sale_reference_no)) {
            $clean = trim($this->sale_reference_no);
            $variants = [
                $clean,
                str_replace('-', '_', $clean),
                str_replace('_', '-', $clean),
            ];
            $linkedSale = Sale::whereIn('reference_no', $variants)->with('items')->first();
            if ($linkedSale && $linkedSale->items && $linkedSale->items->isNotEmpty()) {
                return $linkedSale->items->map(function ($it) {
                    return [
                        'id'                 => $it->id,
                        'product_id'         => $it->product_id,
                        'product_variant_id' => $it->product_variant_id,
                        'product_name'       => $it->product_name,
                        'product_code'       => $it->product_code,
                        'unit_name'          => $it->unit_name ?: 'Pcs',
                        'unit_price'         => (float)$it->unit_price,
                        'quantity'           => (float)$it->quantity,
                        'discount'           => (float)$it->discount,
                        'tax'                => (float)$it->tax,
                        'subtotal'           => (float)$it->subtotal,
                        'unit_cost'          => (float)($it->unit_cost ?? $it->unit_price),
                    ];
                })->values()->all();
            }
        }

        return [];
    }

    public function sale()
    {
        if (!empty($this->sale_id)) {
            return $this->belongsTo(Sale::class, 'sale_id');
        }
        return $this->belongsTo(Sale::class, 'sale_reference_no', 'reference_no');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function costLayers()
    {
        return $this->hasMany(SaleReturnCostLayer::class, 'sale_return_id');
    }
}
