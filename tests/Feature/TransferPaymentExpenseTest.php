<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferPaymentExpenseTest extends TestCase
{
    use RefreshDatabase;

    private function seedTransferPrerequisites(): array
    {
        $wh1 = Outlet::create(['name' => 'Main Branch Outlet', 'code' => 'WH-MAIN', 'status' => 'Active']);
        $wh2 = Outlet::create(['name' => 'Downtown Store Branch', 'code' => 'WH-DOWN', 'status' => 'Active']);
        $product = Product::create([
            'code'           => 'TRF-PROD-01',
            'name'           => 'Transfer Test Item',
            'cost_price'     => 1000.0,
            'price'          => 1500.0,
            'stock_quantity' => 50.0,
        ]);
        StockBalance::create([
            'warehouse_id' => $wh1->id,
            'product_id'   => $product->id,
            'quantity'     => 50.0,
        ]);

        return [$wh1, $wh2, $product];
    }

    public function test_transfer_shipping_enforces_fully_paid_and_supports_split_payment_sync_with_expense(): void
    {
        [$wh1, $wh2, $product] = $this->seedTransferPrerequisites();

        // 1. Reject partial shipping payment on transfer creation (422)
        $partialAttempt = $this->postJson('/api/transfers', [
            'reference_no'      => 'TR_PARTIAL_BLOCK',
            'from_warehouse_id' => $wh1->id,
            'from_warehouse'    => $wh1->name,
            'to_warehouse_id'   => $wh2->id,
            'to_warehouse'      => $wh2->name,
            'date'              => '2026-09-29',
            'status'            => 'Completed',
            'shipping_charge'   => 50000.0,
            'payments'          => [
                ['payment_type' => 'Cash', 'amount' => 30000.0],
            ],
            'items' => [[
                'product_id'   => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'quantity'     => 2,
            ]],
        ]);
        $partialAttempt->assertStatus(422);

        // 2. Create a stock transfer with Split Payment totaling 100% of shipping_charge (30,000 Cash + 20,000 KBZPay = 50,000)
        $createRes = $this->postJson('/api/transfers', [
            'reference_no'      => 'TR_9998881',
            'from_warehouse_id' => $wh1->id,
            'from_warehouse'    => $wh1->name,
            'to_warehouse_id'   => $wh2->id,
            'to_warehouse'      => $wh2->name,
            'date'              => '2026-09-29',
            'status'            => 'Completed',
            'shipping_charge'   => 50000.0,
            'payments'          => [
                ['payment_type' => 'Cash', 'amount' => 30000.0],
                ['payment_type' => 'KBZPay', 'amount' => 20000.0],
            ],
            'items' => [[
                'product_id'   => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'quantity'     => 5,
            ]],
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.shipping_paid', 50000)
            ->assertJsonPath('data.shipping_due', 0)
            ->assertJsonPath('data.shipping_payment_status', 'Paid')
            ->assertJsonPath('data.payment_method', 'Split Payment');

        $transferId = (int) $createRes->json('data.id');
        $this->assertCount(2, $createRes->json('data.payments'));

        // Verify linked Expense record is Paid in full with Split Payment
        $expense = Expense::where('transfer_id', $transferId)->firstOrFail();
        $this->assertEquals(50000.0, (float) $expense->amount);
        $this->assertEquals(50000.0, (float) $expense->paid_amount);
        $this->assertEquals(0.0, (float) $expense->due_amount);
        $this->assertEquals('Paid', $expense->payment_status);
        $this->assertEquals('Split Payment', $expense->payment_method);
        $this->assertEquals(2, ExpensePayment::where('expense_id', $expense->id)->count());

        // 3. Test GET /api/transfers/{id}/payments returns normalized zero due
        $getPayments = $this->getJson("/api/transfers/{$transferId}/payments");
        $getPayments->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.grand_total', 50000)
            ->assertJsonPath('data.total_paid', 50000)
            ->assertJsonPath('data.due_amount', 0)
            ->assertJsonPath('data.payment_status', 'Paid');
        $this->assertCount(2, $getPayments->json('data.payments'));
    }

    public function test_transfer_separate_due_payment_endpoints_are_disabled_and_auto_paid_default_works(): void
    {
        [$wh1, $wh2, $product] = $this->seedTransferPrerequisites();

        // 1. Omitting `payments` auto-settles 100% of shipping_charge as Paid via Cash
        $autoPaidRes = $this->postJson('/api/transfers', [
            'reference_no'      => 'TR_2026-00908',
            'from_warehouse_id' => $wh1->id,
            'from_warehouse'    => $wh1->name,
            'to_warehouse_id'   => $wh2->id,
            'to_warehouse'      => $wh2->name,
            'date'              => '2026-09-30',
            'status'            => 'Completed',
            'shipping_charge'   => 10.50,
            'items' => [[
                'product_id'   => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'quantity'     => 2,
            ]],
        ]);
        $autoPaidRes->assertStatus(201)
            ->assertJsonPath('data.shipping_paid', 10.5)
            ->assertJsonPath('data.shipping_due', 0)
            ->assertJsonPath('data.shipping_payment_status', 'Paid')
            ->assertJsonPath('data.payment_method', 'Cash');

        $transferId = (int) $autoPaidRes->json('data.id');
        $paymentId = (int) $autoPaidRes->json('data.payments.0.id');

        // 2. Separate POST /api/transfers/{ref}/payments is rejected with 422
        $this->postJson('/api/transfers/TR_2026-00908/payments', [
            'amount'       => 5.00,
            'payment_type' => 'Cash',
        ])->assertStatus(422);

        // 3. Separate DELETE /api/transfers/{id}/payments/{paymentId} is rejected with 422
        $this->deleteJson("/api/transfers/{$transferId}/payments/{$paymentId}")
            ->assertStatus(422);
    }
}
