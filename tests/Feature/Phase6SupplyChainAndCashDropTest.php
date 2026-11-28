<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\Product;
use App\Models\CashRegister;
use App\Models\CashRegisterTransaction;
use App\Models\Outlet;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockTransfer;

class Phase6SupplyChainAndCashDropTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
    }

    public function test_cash_register_safe_drop_and_float_in_endpoint_is_decommissioned(): void
    {
        $outlet = Outlet::create(['name' => 'Main Outlet', 'code' => 'OUT-01']);

        $openResponse = $this->postJson('/api/cash-register/open', [
            'opening_cash' => 100000.0,
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'register_name' => 'Register 01',
            'user_name' => 'Cashier Mg Mg',
        ]);
        $openResponse->assertStatus(200);

        $register = CashRegister::where('status', 'open')->first();
        $this->assertNotNull($register);

        // Decommissioned endpoint returns 404/405
        $dropResponse = $this->postJson('/api/cash-register/transaction', [
            'cash_register_id' => $register->id,
            'type' => 'drop',
            'amount' => 40000.0,
            'reason' => 'Mid-day drop to store safe',
        ]);
        $this->assertContains($dropResponse->status(), [404, 405]);

        // Even if legacy drop/float_in rows exist, expected cash ignores them
        CashRegisterTransaction::create([
            'cash_register_id' => $register->id,
            'type' => 'drop',
            'amount' => 40000.0,
            'reason' => 'Legacy drop row',
        ]);
        CashRegisterTransaction::create([
            'cash_register_id' => $register->id,
            'type' => 'float_in',
            'amount' => 15000.0,
            'reason' => 'Legacy float row',
        ]);

        // Close register with opening 100,000 Ks -> variance is 0
        $closeResponse = $this->postJson("/api/cash-register/close/{$register->id}", [
            'closing_cash' => 100000.0,
        ]);
        $closeResponse->assertStatus(200);
        $this->assertEquals(100000.0, (float)$closeResponse->json('register.expected_cash'));
        $this->assertEquals(0.0, (float)$closeResponse->json('register.difference'));
    }

    public function test_two_step_inter_branch_transfer_dispatch_and_in_transit_receipt(): void
    {
        $yangon = Outlet::create(['name' => 'Yangon Central Warehouse', 'code' => 'WH-YGN']);
        $mandalay = Outlet::create(['name' => 'Mandalay Branch Outlet', 'code' => 'OUT-MDY']);

        $product = Product::create([
            'name' => 'Enterprise Barcode Scanner',
            'code' => 'SCN-990',
            'stock_quantity' => 50.0,
            'purchase_price' => 45000.0,
            'cost_price' => 45000.0,
            'retail_price' => 65000.0,
        ]);

        StockBalance::create([
            'product_id' => $product->id,
            'warehouse_id' => $yangon->id,
            'quantity' => 50.0,
        ]);

        StockBalance::create([
            'product_id' => $product->id,
            'warehouse_id' => $mandalay->id,
            'quantity' => 0.0,
        ]);

        // Step 1: Dispatch transfer as 'Sent' (In-Transit)
        $dispatchResponse = $this->postJson('/api/transfers', [
            'reference_no' => 'TRF-YGN-MDY-001',
            'from_warehouse_id' => $yangon->id,
            'from_warehouse' => $yangon->name,
            'to_warehouse_id' => $mandalay->id,
            'to_warehouse' => $mandalay->name,
            'date' => now()->toDateString(),
            'status' => 'Sent',
            'shipping_charge' => 5000.0,
            'notes' => 'Highway transport truck #7',
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_code' => $product->code,
                    'product_name' => $product->name,
                    'quantity' => 20.0,
                    'unit_cost' => 45000.0,
                ],
            ],
        ]);
        $dispatchResponse->assertStatus(201)
            ->assertJsonPath('data.status', 'Sent');

        $transferId = $dispatchResponse->json('data.id');

        // Verify Source stock (Yangon) is DEDUCTED immediately (50 - 20 = 30)
        $yangonStock = StockBalance::where('product_id', $product->id)
            ->where('warehouse_id', $yangon->id)
            ->value('quantity');
        $this->assertEquals(30.0, (float)$yangonStock);

        // Verify Destination stock (Mandalay) is STILL 0 (goods are on transport truck)
        $mandalayStockBefore = StockBalance::where('product_id', $product->id)
            ->where('warehouse_id', $mandalay->id)
            ->value('quantity');
        $this->assertEquals(0.0, (float)$mandalayStockBefore);

        // Step 2: Goods arrive at Mandalay branch -> Branch Manager receives transfer
        $receiveResponse = $this->postJson("/api/transfers/{$transferId}/receive", [
            'received_by' => 'U Hla (Mandalay Manager)',
            'receiving_notes' => 'All 20 scanner boxes inspected intact',
        ]);
        $receiveResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.status', 'Completed')
            ->assertJsonPath('data.received_by', 'U Hla (Mandalay Manager)');

        // Verify Destination stock (Mandalay) is NOW replenished (0 + 20 = 20)
        $mandalayStockAfter = StockBalance::where('product_id', $product->id)
            ->where('warehouse_id', $mandalay->id)
            ->value('quantity');
        $this->assertEquals(20.0, (float)$mandalayStockAfter);

        // Verify destination FIFO batch created
        $this->assertDatabaseHas('inventory_batches', [
            'warehouse_id' => $mandalay->id,
            'product_id' => $product->id,
            'remaining_quantity' => 20.0,
        ]);
    }
}