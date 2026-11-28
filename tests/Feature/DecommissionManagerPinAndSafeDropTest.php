<?php

namespace Tests\Feature;

use App\Models\CashRegister;
use App\Models\CashRegisterTransaction;
use App\Models\Outlet;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RoleAndUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DecommissionManagerPinAndSafeDropTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_pin_and_safe_drop_endpoints_and_permissions_are_removed(): void
    {
        $outlet = Outlet::create(['name' => 'Main Outlet', 'code' => 'MAIN-01', 'is_active' => true]);
        $this->seed(RoleAndUserSeeder::class);

        $admin = User::where('email', 'admin@pos.com')->firstOrFail();
        $admin->api_token = 'tok_decomm_admin';
        $admin->api_token_created_at = now();
        $admin->save();

        // 1. Role catalog & seeded roles do NOT expose cash_register.safe_drop
        $permsRes = $this->withToken($admin->api_token)->getJson('/api/roles/permissions')->assertStatus(200);
        $this->assertStringNotContainsString('safe_drop', $permsRes->getContent());

        foreach (Role::all() as $role) {
            $perms = is_array($role->permissions) ? $role->permissions : [];
            $this->assertNotContains('cash_register.safe_drop', $perms, "Role {$role->slug} still has cash_register.safe_drop");
        }

        // 2. Removed API routes return 404/405
        $this->assertContains(
            $this->withToken($admin->api_token)->postJson('/api/settings/verify-manager-pin', ['pin' => '1234'])->status(),
            [404, 405]
        );
        $this->assertContains(
            $this->withToken($admin->api_token)->postJson('/api/cash-register/transaction', [
                'type' => 'drop',
                'amount' => 100.0,
                'reason' => 'Test',
            ])->status(),
            [404, 405]
        );

        // 3. Legacy manager_pin in settings table is stripped on GET /api/settings and rejected on POST /api/settings
        DB::table('settings')->updateOrInsert(['key' => 'manager_pin'], ['value' => '1234', 'updated_at' => now(), 'created_at' => now()]);
        $this->withToken($admin->api_token)->getJson('/api/settings')
            ->assertStatus(200)
            ->assertJsonMissingPath('data.manager_pin')
            ->assertJsonMissingPath('data.has_manager_pin')
            ->assertJsonMissingPath('data.manager_pin_length');
        $this->withToken($admin->api_token)->getJson('/api/settings/security-policy')
            ->assertStatus(200)
            ->assertJsonMissingPath('data.manager_pin')
            ->assertJsonMissingPath('data.has_manager_pin')
            ->assertJsonMissingPath('data.manager_pin_length');
        $this->withToken($admin->api_token)->postJson('/api/settings', ['manager_pin' => '9999'])
            ->assertStatus(422);

        // 4. Migration cleans legacy manager_pin row and cash_register.safe_drop from existing roles
        $legacyRole = Role::create([
            'name' => 'Legacy Shift Role',
            'slug' => 'legacy_shift_role',
            'permissions' => ['cash_register.view', 'cash_register.safe_drop', 'pos.view'],
            'status' => 'Active',
        ]);
        $migration = require database_path('migrations/2026_11_29_000001_decommission_manager_pin_and_safe_drop_permissions.php');
        $migration->up();

        $this->assertDatabaseMissing('settings', ['key' => 'manager_pin']);
        $legacyRole->refresh();
        $this->assertNotContains('cash_register.safe_drop', $legacyRole->permissions ?? []);
        $this->assertContains('cash_register.view', $legacyRole->permissions ?? []);
    }

    public function test_cash_flow_excludes_legacy_safe_drops_and_floats_while_preserving_void_refunds(): void
    {
        $outlet = Outlet::create(['name' => 'Treasury Branch', 'code' => 'TR-01', 'is_active' => true]);
        $this->seed(RoleAndUserSeeder::class);
        $admin = User::where('email', 'admin@pos.com')->firstOrFail();
        $admin->api_token = 'tok_decomm_cf';
        $admin->api_token_created_at = now();
        $admin->save();

        $day = '2026-05-10';
        $reg = CashRegister::create([
            'reference_no' => 'REG-DECOMM-CF-1',
            'user_id' => $admin->id,
            'user_name' => $admin->name,
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'opening_cash' => 1000.0,
            'expected_cash' => 1000.0,
            'status' => 'open',
            'opened_at' => $day . ' 08:00:00',
        ]);

        $sale = Sale::create([
            'reference_no' => 'SL-DECOMM-CF-1',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'cash_register_id' => $reg->id,
            'date' => $day . ' 09:00:00',
            'status' => 'Completed',
            'subtotal' => 500.0,
            'grand_total' => 500.0,
            'paid_amount' => 500.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        SalePayment::create([
            'sale_id' => $sale->id,
            'cash_register_id' => $reg->id,
            'reference_no' => 'PAY-DECOMM-CF-1',
            'payment_date' => $day . ' 09:00:00',
            'payment_type' => 'Cash',
            'amount' => 500.0,
            'received_amount' => 500.0,
            'change_amount' => 0.0,
        ]);

        // Legacy internal drawer transfers (MUST be ignored) + real cross-shift void_refund (MUST be kept!)
        DB::table('cash_register_transactions')->insert([
            [
                'cash_register_id' => $reg->id,
                'type' => 'safe_drop',
                'amount' => 300.0,
                'reason' => 'Legacy drop to safe',
                'created_at' => $day . ' 10:00:00',
                'updated_at' => $day . ' 10:00:00',
            ],
            [
                'cash_register_id' => $reg->id,
                'type' => 'float_in',
                'amount' => 200.0,
                'reason' => 'Legacy float in',
                'created_at' => $day . ' 10:30:00',
                'updated_at' => $day . ' 10:30:00',
            ],
            [
                'cash_register_id' => $reg->id,
                'type' => 'void_refund',
                'amount' => 80.0,
                'reason' => 'Cross-shift void cash refund',
                'created_at' => $day . ' 11:00:00',
                'updated_at' => $day . ' 11:00:00',
            ],
        ]);

        // Cash Flow: Inflow = 500 (Sale), Outflow = 80 (Void Refund), Financing = 0, Net = 420
        $cf = $this->withToken($admin->api_token)
            ->getJson("/api/reports/cash-flow?warehouse={$outlet->id}&start_date={$day}&end_date={$day}&force_refresh=1")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(500.0, (float)$cf->json('summary.total_inflow'), 0.01);
        $this->assertEqualsWithDelta(80.0, (float)$cf->json('summary.total_outflow'), 0.01);
        $this->assertEqualsWithDelta(420.0, (float)$cf->json('summary.net_cash_flow'), 0.01);

        // Register Details expected_cash = Opening(1000) + CashSale(500) - VoidRefund(80) = 1420 (ignores legacy drop/float)
        $regRes = $this->withToken($admin->api_token)
            ->getJson("/api/cash-register/details/{$reg->id}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(1420.0, (float)$regRes->json('register.expected_cash'), 0.01);
        $this->assertEqualsWithDelta(80.0, (float)$regRes->json('register.cash_refunds'), 0.01);
    }
}
