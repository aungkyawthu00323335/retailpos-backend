<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MasterModulesDuplicateOrderAndCountTest extends TestCase
{
    use RefreshDatabase;

    private function createMasterAdmin(): User
    {
        $role = Role::create([
            'name' => 'Master Admin',
            'slug' => 'master-admin-' . Str::lower(Str::random(5)),
            'permissions' => [
                'dashboard.view', 'sales.view', 'pos.view',
                'currencies.view', 'currencies.create', 'currencies.update', 'currencies.delete',
                'payment_methods.view', 'payment_methods.create', 'payment_methods.update', 'payment_methods.delete',
                'customer_groups.view', 'customer_groups.create', 'customer_groups.update', 'customer_groups.delete',
                'customers.view', 'customers.create', 'customers.update', 'customers.delete',
                'supplier_categories.view', 'supplier_categories.create', 'supplier_categories.update', 'supplier_categories.delete',
                'suppliers.view', 'suppliers.create', 'suppliers.update', 'suppliers.delete',
                'products.view_cost',
                'expense_categories.view', 'expense_categories.create', 'expense_categories.update', 'expense_categories.delete',
                'roles.view', 'roles.create', 'roles.update', 'roles.delete',
                'users.view', 'users.create', 'users.update', 'users.delete',
            ],
        ]);

        return User::create([
            'name' => 'Master Admin User',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'role' => 'Master Admin',
            'api_token' => Str::random(40),
            'is_active' => true,
        ]);
    }

    public function test_all_six_master_modules_block_case_and_whitespace_duplicates_and_allow_self_update(): void
    {
        $user = $this->createMasterAdmin();
        $headers = ['Authorization' => 'Bearer ' . $user->api_token];

        // 1. Currency (name + ISO code)
        $c1 = $this->postJson('/api/currencies', [
            'name' => '  Myanmar   Kyat  ',
            'code' => '  mmk ',
            'symbol' => 'Ks',
            'rate' => 1,
            'is_default' => true,
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $currId = $c1->json('data.id');
        $this->assertSame('Myanmar Kyat', $c1->json('data.name'));
        $this->assertSame('MMK', $c1->json('data.code'));

        $this->postJson('/api/currencies', [
            'name' => 'myanmar kyat',
            'code' => 'MM2',
            'symbol' => 'Ks',
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        $this->postJson('/api/currencies', [
            'name' => 'Another Kyat',
            'code' => ' mmk ',
            'symbol' => 'Ks',
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_CODE');

        $this->putJson("/api/currencies/{$currId}", [
            'name' => 'Myanmar Kyat',
            'code' => 'MMK',
            'symbol' => 'MMK',
            'status' => 'Active',
        ], $headers)->assertStatus(200)->assertJsonPath('data.symbol', 'MMK');

        // 2. Payment Method
        $pm1 = $this->postJson('/api/payment-methods', [
            'name' => '  KBZ   Pay  ',
            'is_active' => true,
        ], $headers)->assertStatus(201);
        $pm1Id = $pm1->json('data.id');
        $this->assertSame('KBZ Pay', $pm1->json('data.name'));

        $this->postJson('/api/payment-methods', [
            'name' => 'kbz pay',
            'is_active' => true,
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        $this->putJson("/api/payment-methods/{$pm1Id}", [
            'name' => 'KBZ Pay',
            'account_name' => 'Main Store',
            'is_active' => true,
        ], $headers)->assertStatus(200)->assertJsonPath('data.account_name', 'Main Store');

        // 3. Customer Group
        $cg1 = $this->postJson('/api/customer-groups', [
            'name' => '  Gold   Members ',
            'discount_percentage' => 5,
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $cg1Id = $cg1->json('data.id');
        $this->assertSame('Gold Members', $cg1->json('data.name'));

        $this->postJson('/api/customer-groups', [
            'name' => 'GOLD MEMBERS',
            'discount_percentage' => 10,
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        $this->putJson("/api/customer-groups/{$cg1Id}", [
            'name' => 'Gold Members',
            'discount_percentage' => 7.5,
            'status' => 'Active',
        ], $headers)->assertStatus(200);

        // 4. Supplier Group (supplier-categories)
        $sc1 = $this->postJson('/api/supplier-categories', [
            'name' => '  Local   Distributors ',
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $sc1Id = $sc1->json('data.id');
        $this->assertSame('Local Distributors', $sc1->json('data.name'));

        $this->postJson('/api/supplier-categories', [
            'name' => 'local distributors',
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        $this->putJson("/api/supplier-categories/{$sc1Id}", [
            'name' => 'Local Distributors',
            'description' => 'Domestic suppliers',
            'status' => 'Active',
        ], $headers)->assertStatus(200)->assertJsonPath('data.description', 'Domestic suppliers');

        // 5. Expense Category
        $ec1 = $this->postJson('/api/expense-categories', [
            'name' => '  Store   Utilities ',
            'code' => 'EXP-UTIL',
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $ec1Id = $ec1->json('data.id');
        $this->assertSame('Store Utilities', $ec1->json('data.name'));

        $this->postJson('/api/expense-categories', [
            'name' => 'store utilities',
            'code' => 'EXP-UTIL-2',
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        $this->putJson("/api/expense-categories/{$ec1Id}", [
            'name' => 'Store Utilities',
            'description' => 'Electricity & water',
            'status' => 'Active',
        ], $headers)->assertStatus(200)->assertJsonPath('data.description', 'Electricity & water');

        // 6. Role
        $r1 = $this->postJson('/api/roles', [
            'name' => '  Branch   Auditor ',
            'permissions' => ['dashboard.view'],
        ], $headers)->assertStatus(201);
        $r1Id = $r1->json('data.id');
        $this->assertSame('Branch Auditor', $r1->json('data.name'));

        $this->postJson('/api/roles', [
            'name' => 'branch auditor',
            'permissions' => ['dashboard.view'],
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        // Reserved Super Admin name still returns 403 Forbidden
        $this->postJson('/api/roles', [
            'name' => '  Super   Admin ',
            'permissions' => ['dashboard.view'],
        ], $headers)->assertStatus(403);

        $this->putJson("/api/roles/{$r1Id}", [
            'name' => 'Branch Auditor',
            'description' => 'Updated role desc',
            'permissions' => ['dashboard.view', 'sales.view'],
        ], $headers)->assertStatus(200)->assertJsonPath('data.description', 'Updated role desc');
    }

    public function test_all_six_master_modules_return_newest_created_first_and_live_counts(): void
    {
        $user = $this->createMasterAdmin();
        $headers = ['Authorization' => 'Bearer ' . $user->api_token];

        // 1. Currencies: newest at data.0 even if older currency is_default
        $this->postJson('/api/currencies', [
            'name' => 'US Dollar',
            'code' => 'USD',
            'symbol' => '$',
            'is_default' => true,
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $this->postJson('/api/currencies', [
            'name' => 'Thai Baht',
            'code' => 'THB',
            'symbol' => '฿',
            'is_default' => false,
            'status' => 'Active',
        ], $headers)->assertStatus(201);

        $currList = $this->getJson('/api/currencies?page=1&per_page=50', $headers)->assertStatus(200);
        $this->assertSame('Thai Baht', $currList->json('data.0.name'));
        $this->assertSame(2, $currList->json('total'));

        // 2. Payment Methods: newest at data.0 + live total
        $this->postJson('/api/payment-methods', ['name' => 'Alpha Pay', 'is_active' => true], $headers)->assertStatus(201);
        $this->postJson('/api/payment-methods', ['name' => 'Zeta Pay', 'is_active' => true], $headers)->assertStatus(201);

        $pmList = $this->getJson('/api/payment-methods', $headers)->assertStatus(200);
        $this->assertSame('Zeta Pay', $pmList->json('data.0.name'));
        $this->assertSame(2, $pmList->json('total'));

        // 3. Customer Groups: newest at data.0 + live members_count
        $this->postJson('/api/customer-groups', ['name' => 'Retail Tier', 'status' => 'Active'], $headers)->assertStatus(201);
        $vipRes = $this->postJson('/api/customer-groups', ['name' => 'VIP Tier', 'status' => 'Active'], $headers)->assertStatus(201);
        $vipId = $vipRes->json('data.id');

        Customer::create([
            'customer_id' => 'CUST-9001',
            'name' => 'Daw Mya',
            'phone' => '099000001',
            'tier' => 'VIP Tier',
            'status' => 'Active',
        ]);

        $cgList = $this->getJson('/api/customer-groups?page=1&per_page=50', $headers)->assertStatus(200);
        $this->assertSame('VIP Tier', $cgList->json('data.0.name'));
        $this->assertSame(1, $cgList->json('data.0.members_count'));
        $this->assertSame(2, $cgList->json('total'));

        // Updating VIP Tier preserves members_count = 1
        $updatedCg = $this->putJson("/api/customer-groups/{$vipId}", [
            'name' => 'VIP Tier',
            'discount_percentage' => 10,
            'status' => 'Active',
        ], $headers)->assertStatus(200);
        $this->assertSame(1, $updatedCg->json('data.members_count'));

        // 4. Supplier Categories: newest at data.0 + live suppliers_count
        $this->postJson('/api/supplier-categories', ['name' => 'Alpha Vendors', 'status' => 'Active'], $headers)->assertStatus(201);
        $supRes = $this->postJson('/api/supplier-categories', ['name' => 'Omega Vendors', 'status' => 'Active'], $headers)->assertStatus(201);
        $supCatId = $supRes->json('data.id');

        Supplier::create([
            'name' => 'Omega Trading Co.',
            'phone' => '099000002',
            'category' => 'Omega Vendors',
            'status' => 'Active',
        ]);

        $scList = $this->getJson('/api/supplier-categories?page=1&per_page=50', $headers)->assertStatus(200);
        $this->assertSame('Omega Vendors', $scList->json('data.0.name'));
        $this->assertSame(1, $scList->json('data.0.suppliers_count'));
        $this->assertSame(2, $scList->json('total'));

        $updatedSc = $this->putJson("/api/supplier-categories/{$supCatId}", [
            'name' => 'Omega Vendors',
            'description' => 'Preferred overseas vendors',
            'status' => 'Active',
        ], $headers)->assertStatus(200);
        $this->assertSame(1, $updatedSc->json('data.suppliers_count'));

        // 5. Expense Categories: newest at data.0 + live total
        $this->postJson('/api/expense-categories', ['name' => 'Alpha Expense', 'code' => 'EXP-A', 'status' => 'Active'], $headers)->assertStatus(201);
        $this->postJson('/api/expense-categories', ['name' => 'Beta Expense', 'code' => 'EXP-B', 'status' => 'Active'], $headers)->assertStatus(201);

        $ecList = $this->getJson('/api/expense-categories?page=1&per_page=50', $headers)->assertStatus(200);
        $this->assertSame('Beta Expense', $ecList->json('data.0.name'));
        $this->assertSame(2, $ecList->json('total'));

        // 6. Roles: newest at data.0 + live users_count + total
        $shiftRoleRes = $this->postJson('/api/roles', [
            'name' => 'Shift Lead',
            'permissions' => ['pos.view'],
        ], $headers)->assertStatus(201);
        $shiftRoleId = $shiftRoleRes->json('data.id');

        User::create([
            'name' => 'Ko Kyaw',
            'email' => 'kokyaw_' . Str::lower(Str::random(5)) . '@example.com',
            'password' => bcrypt('password'),
            'role_id' => $shiftRoleId,
            'role' => 'Shift Lead',
            'api_token' => Str::random(40),
            'is_active' => true,
        ]);

        $roleList = $this->getJson('/api/roles', $headers)->assertStatus(200);
        $this->assertSame('Shift Lead', $roleList->json('data.0.name'));
        $this->assertSame(1, $roleList->json('data.0.users_count'));
        $this->assertGreaterThanOrEqual(2, $roleList->json('total'));
    }
}
