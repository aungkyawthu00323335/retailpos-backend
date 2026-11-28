<?php

namespace Tests\Feature;

use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Step2BSecurityHardeningAndZeroLeakTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;
    private Role $superRole;
    private User $superAdmin;
    private string $superPlainToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outlet = Outlet::create([
            'name' => 'Main Outlet',
            'code' => 'MO-01',
            'is_active' => true,
        ]);

        $this->superRole = Role::create([
            'name' => 'Super Admin',
            'slug' => 'super_admin',
            'permissions' => ['*'],
            'status' => 'Active',
        ]);

        $this->superPlainToken = 'super_plain_tok_step2b_0001';
        $this->superAdmin = User::create([
            'user_id' => '100001',
            'name' => 'Primary Super Admin',
            'email' => 'admin@step2b.test',
            'phone' => '09-123-456-789',
            'password' => Hash::make('AdminPass123!'),
            'role_id' => $this->superRole->id,
            'role' => 'Super Admin',
            'status' => 'Active',
            'api_token' => User::hashApiToken($this->superPlainToken),
            'api_token_created_at' => now(),
        ]);
        $this->superAdmin->outlets()->sync([$this->outlet->id]);
    }

    public function test_bug_003_auth_hardening_hashed_tokens_strict_phone_password_role_and_server_delete_pin(): void
    {
        // 1. Login hashes api_token at rest (SHA-256) and rejects stolen DB hash as Bearer token
        $loginRes = $this->postJson('/api/login', [
            'email' => 'admin@step2b.test',
            'password' => 'AdminPass123!',
        ]);
        $loginRes->assertStatus(200);
        $plainToken = (string) $loginRes->json('token');
        $this->assertNotEmpty($plainToken);

        $this->superAdmin->refresh();
        $dbToken = (string) $this->superAdmin->api_token;
        $this->assertSame(64, strlen($dbToken));
        $this->assertNotSame($plainToken, $dbToken);
        $this->assertSame(hash('sha256', $plainToken), $dbToken);

        // Valid plaintext token works; raw DB hash sent as Bearer fails 401
        $this->withToken($plainToken)->getJson('/api/me')->assertStatus(200);
        $this->withToken($dbToken)->getJson('/api/me')->assertStatus(401);

        // 2. Strict phone matching: full normalized phone succeeds; 7-digit partial suffix fails 401
        $this->postJson('/api/login', [
            'login' => '09123456789',
            'password' => 'AdminPass123!',
        ])->assertStatus(200);

        $this->postJson('/api/login', [
            'login' => '3456789',
            'password' => 'AdminPass123!',
        ])->assertStatus(401);

        // Refresh active plaintext token after phone login rotated it
        $activeToken = (string) $this->postJson('/api/login', [
            'email' => 'admin@step2b.test',
            'password' => 'AdminPass123!',
        ])->json('token');

        // 3. Auth middleware enforced on logout / me / change-password / update-profile
        $this->postJson('/api/logout')->assertStatus(401);
        $this->getJson('/api/me')->assertStatus(401);
        $this->postJson('/api/change-password', [
            'current_password' => 'AdminPass123!',
            'new_password' => 'NewPass123!',
            'new_password_confirmation' => 'NewPass123!',
        ])->assertStatus(401);
        $this->postJson('/api/update-profile', ['name' => 'Hacker'])->assertStatus(401);

        // 4. UserController::store requires explicit password (no silent 'password123' default)
        $this->withToken($activeToken)->postJson('/api/users', [
            'name' => 'No Password Staff',
            'email' => 'nopass@step2b.test',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);

        // 5. User with role_id = null fails hasActiveRole(), login (403), and Bearer auth (401)
        $orphanPlainTok = 'orphan_role_null_token_001';
        $orphan = User::create([
            'user_id' => '100099',
            'name' => 'Roleless User',
            'email' => 'orphan@step2b.test',
            'password' => Hash::make('OrphanPass123!'),
            'role_id' => null,
            'role' => 'Cashier',
            'status' => 'Active',
            'api_token' => User::hashApiToken($orphanPlainTok),
            'api_token_created_at' => now(),
        ]);
        $this->assertFalse($orphan->hasActiveRole());
        $this->postJson('/api/login', [
            'email' => 'orphan@step2b.test',
            'password' => 'OrphanPass123!',
        ])->assertStatus(403);
        $this->withToken($orphanPlainTok)->getJson('/api/me')->assertStatus(401);

        // 6. Delete Security PIN hashed at rest, never returned in GET /api/settings, and enforced server-side on DELETE
        $this->withToken($activeToken)->postJson('/api/settings', [
            'delete_security_pin' => '741852',
        ])->assertStatus(200);

        $storedPin = (string) Setting::get('delete_security_pin', '');
        $this->assertNotSame('741852', $storedPin);
        $this->assertTrue(Hash::check('741852', $storedPin));

        // Even Super Admin never receives plaintext or hash in GET /api/settings
        $this->withToken($activeToken)->getJson('/api/settings')
            ->assertStatus(200)
            ->assertJsonPath('data.delete_security_pin', '')
            ->assertJsonPath('data.has_delete_security_pin', true);

        // Create a draft sale to delete
        $customer = Customer::create(['name' => 'Delete Test Customer', 'phone' => '09555000111']);
        $sale = Sale::create([
            'reference_no' => 'SA-DEL-PIN-01',
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => now()->toDateTimeString(),
            'status' => 'Draft',
            'grand_total' => 1000.0,
            'paid_amount' => 0.0,
            'due_amount' => 1000.0,
            'payment_status' => 'Unpaid',
        ]);

        // Direct DELETE without PIN or verified token is strictly rejected (403 DELETE_PIN_REQUIRED)
        $this->withToken($activeToken)->deleteJson("/api/sales/{$sale->id}")
            ->assertStatus(403)
            ->assertJsonPath('code', 'DELETE_PIN_REQUIRED');

        // Wrong X-Delete-Pin header is rejected (403)
        $this->withToken($activeToken)
            ->withHeader('X-Delete-Pin', '000000')
            ->deleteJson("/api/sales/{$sale->id}")
            ->assertStatus(403);

        // Verify Delete PIN -> receive short-lived delete_pin_token -> DELETE succeeds (200)
        $verifyRes = $this->withToken($activeToken)->postJson('/api/settings/verify-delete-pin', [
            'pin' => '741852',
        ]);
        $verifyRes->assertStatus(200)->assertJsonPath('verified', true);
        $pinGrantToken = (string) $verifyRes->json('delete_pin_token');
        $this->assertNotEmpty($pinGrantToken);

        $this->withToken($activeToken)
            ->withHeader('X-Delete-Pin-Token', $pinGrantToken)
            ->deleteJson("/api/sales/{$sale->id}")
            ->assertStatus(200);
    }

    public function test_bug_004_005_006_actor_spoofing_completed_revert_and_offline_sync_bypass_blocked(): void
    {
        $cashierRole = Role::create([
            'name' => 'Cashier',
            'slug' => 'cashier',
            'permissions' => ['pos.view', 'pos.checkout', 'sales.view', 'sales.create', 'sales.update', 'sale_returns.create', 'sale_returns.pay'],
            'status' => 'Active',
        ]);

        $tokA = 'cashier_a_tok_step2b';
        $cashierA = User::create([
            'user_id' => '200001',
            'name' => 'Cashier Alice',
            'email' => 'alice@step2b.test',
            'password' => Hash::make('secret123'),
            'role_id' => $cashierRole->id,
            'role' => 'Cashier',
            'status' => 'Active',
            'api_token' => User::hashApiToken($tokA),
            'api_token_created_at' => now(),
        ]);
        $cashierA->outlets()->sync([$this->outlet->id]);

        $tokB = 'cashier_b_tok_step2b';
        $cashierB = User::create([
            'user_id' => '200002',
            'name' => 'Cashier Bob',
            'email' => 'bob@step2b.test',
            'password' => Hash::make('secret123'),
            'role_id' => $cashierRole->id,
            'role' => 'Cashier',
            'status' => 'Active',
            'api_token' => User::hashApiToken($tokB),
            'api_token_created_at' => now(),
        ]);
        $cashierB->outlets()->sync([$this->outlet->id]);

        $regA = CashRegister::create([
            'reference_no' => 'REG-ALICE-01',
            'register_name' => 'Counter A',
            'user_id' => $cashierA->id,
            'user_name' => $cashierA->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'opening_cash' => 10000.0,
            'expected_cash' => 10000.0,
            'status' => 'open',
            'opened_at' => now()->subHour(),
        ]);

        $regB = CashRegister::create([
            'reference_no' => 'REG-BOB-01',
            'register_name' => 'Counter B',
            'user_id' => $cashierB->id,
            'user_name' => $cashierB->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'opening_cash' => 10000.0,
            'expected_cash' => 10000.0,
            'status' => 'open',
            'opened_at' => now()->subHour(),
        ]);

        $product = Product::create([
            'name' => 'Coffee Pack',
            'code' => 'COF-001',
            'cost_price' => 5000.0,
            'purchase_price' => 5000.0,
            'selling_price' => 8000.0,
            'retail_price' => 8000.0,
            'stock_quantity' => 10.0,
        ]);
        StockBalance::create([
            'warehouse_id' => $this->outlet->id,
            'product_id' => $product->id,
            'quantity' => 10.0,
        ]);

        $customer = Customer::create(['name' => 'Regular Buyer', 'phone' => '09444000111']);

        // BUG-004 (1): Cashier A cannot hijack Cashier B's open register by spoofing user_id=Bob
        $this->withToken($tokA)->postJson('/api/sales', [
            'user_id' => $cashierB->id,
            'user_name' => $cashierB->name,
            'created_by' => 'Cashier Bob (Cashier)',
            'cash_register_id' => $regB->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => now()->toDateTimeString(),
            'status' => 'Completed',
            'subtotal' => 8000.0,
            'grand_total' => 8000.0,
            'paid_amount' => 8000.0,
            'payment_type' => 'Cash',
            'items' => [[
                'product_id' => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'quantity' => 1,
                'unit_price' => 8000.0,
                'subtotal' => 8000.0,
            ]],
        ])->assertStatus(422);

        // BUG-004 (2): Cashier A spoofing user_id/created_by on own sale is strictly overridden with Alice
        $saleRes = $this->withToken($tokA)->postJson('/api/sales', [
            'user_id' => $cashierB->id,
            'user_name' => 'Cashier Bob',
            'created_by' => 'Cashier Bob (Cashier)',
            'cash_register_id' => $regA->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => now()->toDateTimeString(),
            'status' => 'Completed',
            'subtotal' => 8000.0,
            'grand_total' => 8000.0,
            'paid_amount' => 8000.0,
            'payment_type' => 'Cash',
            'items' => [[
                'product_id' => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'quantity' => 1,
                'unit_price' => 8000.0,
                'subtotal' => 8000.0,
            ]],
        ]);
        $saleRes->assertStatus(201);
        $saleId = (int) $saleRes->json('data.id');
        $saleModel = Sale::findOrFail($saleId);
        $this->assertSame($cashierA->id, (int) $saleModel->user_id);
        $this->assertSame('Cashier Alice', $saleModel->user_name);
        $this->assertSame('Cashier Alice (Cashier)', $saleModel->created_by);

        // BUG-004 (3): Cashier A spoofing user_id/created_by on SaleReturn is overridden with Alice
        $retRes = $this->withToken($tokA)->postJson('/api/sale-returns', [
            'sale_id' => $saleId,
            'user_id' => $cashierB->id,
            'user_name' => 'Cashier Bob',
            'created_by' => 'Cashier Bob (Cashier)',
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => now()->toDateString(),
            'status' => 'Completed',
            'subtotal' => 8000.0,
            'grand_total' => 8000.0,
            'paid_amount' => 8000.0,
            'payment_type' => 'Cash',
            'items' => [[
                'product_id' => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'quantity' => 1,
                'unit_price' => 8000.0,
                'subtotal' => 8000.0,
            ]],
        ]);
        $retRes->assertStatus(201);
        $this->assertSame($cashierA->id, (int) $retRes->json('data.user_id'));
        $this->assertSame('Cashier Alice', $retRes->json('data.user_name'));

        // BUG-005: Reverting a Completed sale to Draft / Pending / Ordered is strictly forbidden (422)
        $sale2Res = $this->withToken($tokA)->postJson('/api/sales', [
            'cash_register_id' => $regA->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => now()->toDateTimeString(),
            'status' => 'Completed',
            'subtotal' => 8000.0,
            'grand_total' => 8000.0,
            'paid_amount' => 8000.0,
            'payment_type' => 'Cash',
            'items' => [[
                'product_id' => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'quantity' => 1,
                'unit_price' => 8000.0,
                'subtotal' => 8000.0,
            ]],
        ])->assertStatus(201);
        $sale2Id = (int) $sale2Res->json('data.id');

        foreach (['Draft', 'Pending', 'Ordered'] as $invalidRevertStatus) {
            $this->withToken($tokA)->putJson("/api/sales/{$sale2Id}", [
                'status' => $invalidRevertStatus,
            ])->assertStatus(422);
            $this->assertSame('Completed', Sale::findOrFail($sale2Id)->status);
        }

        // BUG-006 (1): Online POST /api/sales with is_offline_sync=true rejected (422)
        $this->withToken($tokA)->postJson('/api/sales', [
            'is_offline_sync' => true,
            'cash_register_id' => $regA->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => now()->toDateTimeString(),
            'status' => 'Completed',
            'subtotal' => 800000.0,
            'grand_total' => 800000.0,
            'paid_amount' => 800000.0,
            'payment_type' => 'Cash',
            'items' => [[
                'product_id' => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'quantity' => 100,
                'unit_price' => 8000.0,
                'subtotal' => 800000.0,
            ]],
        ])->assertStatus(422);

        // BUG-006 (2): bulkSync requires idempotency_key AND enforces quotations.convert_sale
        $quotation = Quotation::create([
            'reference_no' => 'QUO-SYNC-01',
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => now()->toDateString(),
            'status' => 'Sent',
            'subtotal' => 8000.0,
            'grand_total' => 8000.0,
        ]);

        $bulkFailRes = $this->withToken($tokA)->postJson('/api/sales/bulk-sync', [
            'sales' => [
                [
                    // Missing idempotency_key
                    'customer_id' => $customer->id,
                    'customer_name' => $customer->name,
                    'warehouse_id' => $this->outlet->id,
                    'warehouse_name' => $this->outlet->name,
                    'date' => now()->toDateTimeString(),
                    'status' => 'Completed',
                    'subtotal' => 8000.0,
                    'grand_total' => 8000.0,
                    'paid_amount' => 8000.0,
                    'payment_type' => 'Cash',
                    'items' => [[
                        'product_id' => $product->id,
                        'product_code' => $product->code,
                        'product_name' => $product->name,
                        'quantity' => 1,
                        'unit_price' => 8000.0,
                        'subtotal' => 8000.0,
                    ]],
                ],
                [
                    // Unauthorized quotation conversion (Cashier lacks quotations.convert_sale)
                    'idempotency_key' => 'quo-convert-unauth-01',
                    'quotation_id' => $quotation->id,
                    'customer_id' => $customer->id,
                    'customer_name' => $customer->name,
                    'warehouse_id' => $this->outlet->id,
                    'warehouse_name' => $this->outlet->name,
                    'date' => now()->toDateTimeString(),
                    'status' => 'Completed',
                    'subtotal' => 8000.0,
                    'grand_total' => 8000.0,
                    'paid_amount' => 8000.0,
                    'payment_type' => 'Cash',
                    'items' => [[
                        'product_id' => $product->id,
                        'product_code' => $product->code,
                        'product_name' => $product->name,
                        'quantity' => 1,
                        'unit_price' => 8000.0,
                        'subtotal' => 8000.0,
                    ]],
                ],
            ],
        ]);
        $bulkFailRes->assertStatus(200)
            ->assertJsonPath('synced_count', 0)
            ->assertJsonPath('failed_count', 2);
    }

    public function test_bug_014_rbac_payment_bypass_and_all_zero_leak_cost_and_blind_count_defenses(): void
    {
        // 1. Role with products.view_cost + purchases.create (NO purchases.pay) cannot record payment on PO
        $costViewerNoPayRole = Role::create([
            'name' => 'Cost Viewer No Pay',
            'slug' => 'cost_viewer_no_pay',
            'permissions' => ['products.view_cost', 'purchases.create', 'purchases.view'],
            'status' => 'Active',
        ]);
        $costNoPayTok = 'cost_viewer_no_pay_tok';
        $costNoPayUser = User::create([
            'user_id' => '300001',
            'name' => 'Cost Clerk',
            'email' => 'costclerk@step2b.test',
            'password' => Hash::make('secret123'),
            'role_id' => $costViewerNoPayRole->id,
            'role' => 'Cost Viewer No Pay',
            'status' => 'Active',
            'api_token' => User::hashApiToken($costNoPayTok),
            'api_token_created_at' => now(),
        ]);
        $costNoPayUser->outlets()->sync([$this->outlet->id]);

        // 2. Cost-blind, blind-count restricted staff role
        $blindRole = Role::create([
            'name' => 'Blind Staff',
            'slug' => 'blind_staff',
            'permissions' => [
                'cash_register.view',
                'products.view',
                'purchases.view',
                'purchase_returns.view',
                'purchase_returns.pay',
                'suppliers.view',
                'suppliers.update',
                'suppliers.delete',
                'supplier_categories.update',
                'supplier_categories.delete',
                'report_cash_flow.view',
                'report_product_margins.view',
            ],
            'status' => 'Active',
        ]);
        $blindTok = 'blind_staff_tok_step2b';
        $blindUser = User::create([
            'user_id' => '300002',
            'name' => 'Blind Staff User',
            'email' => 'blind@step2b.test',
            'password' => Hash::make('secret123'),
            'role_id' => $blindRole->id,
            'role' => 'Blind Staff',
            'status' => 'Active',
            'api_token' => User::hashApiToken($blindTok),
            'api_token_created_at' => now(),
        ]);
        $blindUser->outlets()->sync([$this->outlet->id]);

        // 3. Minimal-privilege role (no user/report/transaction read perms) for /api/users?compact=1 check
        $minimalRole = Role::create([
            'name' => 'Catalog Only',
            'slug' => 'catalog_only',
            'permissions' => ['products.view'],
            'status' => 'Active',
        ]);
        $minimalTok = 'minimal_catalog_tok';
        $minimalUser = User::create([
            'user_id' => '300003',
            'name' => 'Catalog Viewer',
            'email' => 'catalog@step2b.test',
            'password' => Hash::make('secret123'),
            'role_id' => $minimalRole->id,
            'role' => 'Catalog Only',
            'status' => 'Active',
            'api_token' => User::hashApiToken($minimalTok),
            'api_token_created_at' => now(),
        ]);
        $minimalUser->outlets()->sync([$this->outlet->id]);

        $supCat = SupplierCategory::create(['name' => 'Wholesale', 'status' => 'Active']);
        $supLow = Supplier::create(['name' => 'Alpha Vendor', 'phone' => '09100001', 'category' => 'Wholesale', 'balance_due' => 5000.0]);
        $supHigh = Supplier::create(['name' => 'Beta Vendor', 'phone' => '09100002', 'category' => 'Wholesale', 'balance_due' => 95000.0]);

        $prodLowCost = Product::create(['name' => 'Cheap Cost Item', 'code' => 'P-LOW', 'cost_price' => 100.0, 'purchase_price' => 100.0, 'selling_price' => 1000.0, 'retail_price' => 1000.0, 'stock_quantity' => 50]);
        $prodHighCost = Product::create(['name' => 'High Cost Item', 'code' => 'P-HIGH', 'cost_price' => 950.0, 'purchase_price' => 950.0, 'selling_price' => 1000.0, 'retail_price' => 1000.0, 'stock_quantity' => 50]);
        StockBalance::create(['warehouse_id' => $this->outlet->id, 'product_id' => $prodLowCost->id, 'quantity' => 50]);
        StockBalance::create(['warehouse_id' => $this->outlet->id, 'product_id' => $prodHighCost->id, 'quantity' => 50]);

        // Test 1: products.view_cost WITHOUT purchases.pay CANNOT record payment on Purchase create (403)
        $this->withToken($costNoPayTok)->postJson('/api/purchases', [
            'supplier_id' => $supLow->id,
            'supplier_name' => $supLow->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => now()->toDateString(),
            'status' => 'Received',
            'subtotal' => 1000.0,
            'grand_total' => 1000.0,
            'paid_amount' => 1000.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'items' => [[
                'product_id' => $prodLowCost->id,
                'product_code' => $prodLowCost->code,
                'product_name' => $prodLowCost->name,
                'quantity' => 10,
                'unit_cost' => 100.0,
                'subtotal' => 1000.0,
            ]],
        ])->assertStatus(403);

        // Test 2: Closed cash-register/details masks expected_cash & cash_sales when lacking cash_register.view_expected
        $closedReg = CashRegister::create([
            'reference_no' => 'REG-CLOSED-BLIND-01',
            'register_name' => 'Counter 1',
            'user_id' => $blindUser->id,
            'user_name' => $blindUser->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'opening_cash' => 10000.0,
            'expected_cash' => 25000.0,
            'closing_cash' => 24000.0,
            'cash_difference' => -1000.0,
            'status' => 'closed',
            'opened_at' => now()->subHours(4),
            'closed_at' => now()->subHour(),
        ]);

        $this->withToken($blindTok)->getJson("/api/cash-register/details/{$closedReg->id}")
            ->assertStatus(200)
            ->assertJsonPath('register.blind_count_masked', true)
            ->assertJsonPath('register.expected_cash', null)
            ->assertJsonPath('register.difference', null)
            ->assertJsonPath('register.cash_sales', null);

        // Test 3: Cash Flow tender_inflows excludes supplier refunds when !canViewCost
        PurchaseReturn::create([
            'reference_no' => 'PR-LEAK-01',
            'supplier_id' => $supLow->id,
            'supplier_name' => $supLow->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => now()->toDateTimeString(),
            'status' => 'Completed',
            'subtotal' => 7777.0,
            'grand_total' => 7777.0,
            'paid_amount' => 7777.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'KBZPay',
        ]);

        $cfBlind = $this->withToken($blindTok)->getJson('/api/reports/cash-flow?start_date=' . now()->toDateString() . '&end_date=' . now()->toDateString());
        $cfBlind->assertStatus(200);
        $this->assertEmpty($cfBlind->json('tender_inflows'));

        // Super Admin DOES see KBZPay supplier refund in tender_inflows
        $cfSuper = $this->withToken($this->superPlainToken)->getJson('/api/reports/cash-flow?start_date=' . now()->toDateString() . '&end_date=' . now()->toDateString());
        $cfSuper->assertStatus(200);
        $this->assertEquals(7777.0, (float) ($cfSuper->json('tender_inflows.0.amount') ?? 0));

        // Test 4: product-margins?margin_health=high ignores filter when !canViewCost (zero margin-bracket oracle)
        $customer = Customer::create(['name' => 'Margin Test Buyer', 'phone' => '09333000111']);
        $this->withToken($this->superPlainToken)->postJson('/api/sales', [
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => now()->toDateTimeString(),
            'status' => 'Completed',
            'subtotal' => 2000.0,
            'grand_total' => 2000.0,
            'paid_amount' => 2000.0,
            'payment_type' => 'Cash',
            'items' => [
                ['product_id' => $prodLowCost->id, 'product_code' => $prodLowCost->code, 'product_name' => $prodLowCost->name, 'quantity' => 1, 'unit_price' => 1000.0, 'subtotal' => 1000.0],
                ['product_id' => $prodHighCost->id, 'product_code' => $prodHighCost->code, 'product_name' => $prodHighCost->name, 'quantity' => 1, 'unit_price' => 1000.0, 'subtotal' => 1000.0],
            ],
        ])->assertStatus(201);

        $pmBlind = $this->withToken($blindTok)->getJson('/api/reports/product-margins?margin_health=high&start_date=' . now()->toDateString() . '&end_date=' . now()->toDateString());
        $pmBlind->assertStatus(200)
            ->assertJsonPath('summary.margin_health', 'All')
            ->assertJsonCount(2, 'data');

        // Test 5: GET /api/users?compact=1 blocks minimal user (403) & strips privilege fields for non-users.view callers
        $this->withToken($minimalTok)->getJson('/api/users?compact=1')->assertStatus(403);

        $blindUsersRes = $this->withToken($blindTok)->getJson('/api/users?compact=1');
        $blindUsersRes->assertStatus(200);
        foreach ($blindUsersRes->json('data') as $uRow) {
            $this->assertArrayNotHasKey('is_super_admin', $uRow);
            $this->assertArrayNotHasKey('role_id', $uRow);
        }

        // Test 6: Financial sort side-channel ignored when !canViewCost (Suppliers balance_due & Products cost_price)
        $supSortBlind = $this->withToken($blindTok)->getJson('/api/suppliers?sort_by=balance_due&sort_order=asc');
        $supSortBlind->assertStatus(200);
        // Falls back to id desc -> supHigh (higher id) comes FIRST, NOT supLow (lower balance_due)
        $this->assertSame($supHigh->id, (int) $supSortBlind->json('data.0.id'));

        $prodSortBlind = $this->withToken($blindTok)->getJson('/api/products?sort_by=cost_price&sort_order=asc');
        $prodSortBlind->assertStatus(200);
        // Falls back to id desc -> prodHighCost (higher id) comes FIRST, NOT prodLowCost
        $this->assertSame($prodHighCost->id, (int) $prodSortBlind->json('data.0.id'));

        // Test 7: Mutation response & error message cost masking (SupplierCategory, Supplier, PurchaseReturn)
        $this->withToken($blindTok)->patchJson("/api/supplier-categories/{$supCat->id}/toggle-status")
            ->assertStatus(200)
            ->assertJsonPath('data.total_due', null)
            ->assertJsonPath('data.cost_masked', true);

        $delCatRes = $this->withToken($blindTok)->deleteJson("/api/supplier-categories/{$supCat->id}");
        $delCatRes->assertStatus(422);
        $this->assertStringNotContainsString('100,000', (string) $delCatRes->json('message'));

        $this->withToken($blindTok)->patchJson("/api/suppliers/{$supHigh->id}/toggle-status")
            ->assertStatus(200)
            ->assertJsonPath('data.balance_due', null)
            ->assertJsonPath('data.cost_masked', true);

        $delSupRes = $this->withToken($blindTok)->deleteJson("/api/suppliers/{$supHigh->id}");
        $delSupRes->assertStatus(422)
            ->assertJsonPath('balance_due', null);
        $this->assertStringNotContainsString('95,000', (string) $delSupRes->json('message'));

        // PurchaseReturn overpayment 422 must not leak exact priorDue to cost-blind caller
        $prUnpaid = PurchaseReturn::create([
            'reference_no' => 'PR-UNPAID-LEAK',
            'supplier_id' => $supLow->id,
            'supplier_name' => $supLow->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => now()->toDateTimeString(),
            'status' => 'Completed',
            'subtotal' => 4321.0,
            'grand_total' => 4321.0,
            'paid_amount' => 0.0,
            'due_amount' => 4321.0,
            'payment_status' => 'Unpaid',
            'payment_type' => 'Cash',
        ]);
        $prOverpayRes = $this->withToken($blindTok)->postJson("/api/purchase-returns/{$prUnpaid->id}/payments", [
            'amount' => 9999.0,
            'payment_type' => 'Cash',
        ]);
        $prOverpayRes->assertStatus(422);
        $this->assertStringNotContainsString('4321', (string) $prOverpayRes->json('message'));
    }
}
