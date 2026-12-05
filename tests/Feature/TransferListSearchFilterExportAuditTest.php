<?php

namespace Tests\Feature;

use App\Models\Outlet;
use App\Models\Role;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TransferListSearchFilterExportAuditTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $permissions, string $roleName = 'Audit Role'): User
    {
        $role = Role::create([
            'name' => $roleName === 'Super Admin' ? 'Super Admin' : ($roleName . ' ' . Str::random(4)),
            'slug' => $roleName === 'Super Admin' ? 'super-admin-' . Str::lower(Str::random(4)) : (Str::slug($roleName) . '-' . Str::lower(Str::random(6))),
            'permissions' => $permissions,
        ]);

        return User::create([
            'user_id' => 'USR-' . Str::upper(Str::random(6)),
            'name' => 'Audit Accountant',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'phone' => '+95900000000',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'role' => $role->name,
            'branch' => 'All Branches',
            'api_token' => Str::random(40),
            'status' => 'Active',
        ]);
    }

    private function seedTransfers(Outlet $yangon, Outlet $defaultWh, Outlet $mandalay): array
    {
        $t1 = StockTransfer::create([
            'reference_no' => 'TR_0025000',
            'from_warehouse_id' => $yangon->id,
            'from_warehouse' => $yangon->name,
            'to_warehouse_id' => $defaultWh->id,
            'to_warehouse' => $defaultWh->name,
            'date' => '2026-11-30',
            'transfer_time' => '15:40:00',
            'items_count' => 1,
            'total_quantity' => 3,
            'shipping_charge' => 0,
            'status' => 'Pending',
            'notes' => 'Routine replenishment',
            'created_by' => 'Admin (Super Admin)',
            'user_name' => 'Admin',
            'user_role' => 'Super Admin',
        ]);
        StockTransferItem::create([
            'stock_transfer_id' => $t1->id,
            'product_code' => 'SKU-ALOE',
            'product_name' => 'Aloe Vera Gel',
            'variant_name' => '500ml Green',
            'unit_name' => 'Bottle',
            'conversion_rate' => 1,
            'quantity' => 3,
            'base_quantity' => 3,
            'unit_cost' => 1000,
            'base_unit_cost' => 1000,
            'subtotal' => 3000,
        ]);

        $t2 = StockTransfer::create([
            'reference_no' => 'TR_0024997',
            'from_warehouse_id' => $defaultWh->id,
            'from_warehouse' => $defaultWh->name,
            'to_warehouse_id' => $mandalay->id,
            'to_warehouse' => $mandalay->name,
            'date' => '2026-11-29',
            'transfer_time' => '14:01:00',
            'items_count' => 2,
            'total_quantity' => 5,
            'shipping_charge' => 2000,
            'status' => 'Completed',
            'notes' => '=HYPERLINK("http://evil.test","Click") Express courier',
            'created_by' => 'Aye Aye',
            'user_name' => 'Aye Aye',
            'user_role' => 'Manager',
        ]);
        StockTransferItem::create([
            'stock_transfer_id' => $t2->id,
            'product_code' => 'SKU-MUG',
            'product_name' => 'Ceramic Coffee Mug',
            'variant_name' => 'Ocean Blue',
            'unit_name' => 'Pcs',
            'conversion_rate' => 1,
            'quantity' => 5,
            'base_quantity' => 5,
            'unit_cost' => 2000,
            'base_unit_cost' => 2000,
            'subtotal' => 10000,
        ]);

        $t3 = StockTransfer::create([
            'reference_no' => 'TR_00125000',
            'from_warehouse_id' => $mandalay->id,
            'from_warehouse' => $mandalay->name,
            'to_warehouse_id' => $yangon->id,
            'to_warehouse' => $yangon->name,
            'date' => '2026-11-25',
            'transfer_time' => '09:15:00',
            'items_count' => 3,
            'total_quantity' => 10,
            'shipping_charge' => 5000,
            'status' => 'Sent',
            'notes' => 'Gate 88 urgent dispatch',
            'created_by' => 'Kyaw_Win',
            'user_name' => 'Kyaw_Win',
            'user_role' => 'Supervisor',
        ]);

        StockTransfer::create([
            'reference_no' => 'TR_0024990',
            'from_warehouse_id' => $yangon->id,
            'from_warehouse' => $yangon->name,
            'to_warehouse_id' => $mandalay->id,
            'to_warehouse' => $mandalay->name,
            'date' => '2026-11-20',
            'transfer_time' => '08:00:00',
            'items_count' => 1,
            'total_quantity' => 1,
            'shipping_charge' => 0,
            'status' => 'Completed',
            'notes' => 'Wildcard check row',
            'created_by' => 'KyawXWin',
            'user_name' => 'KyawXWin',
            'user_role' => 'Staff',
        ]);

        return [$t1, $t2, $t3];
    }

    public function test_transfer_list_tokenized_search_filters_sorting_and_no_digit_bleed(): void
    {
        $admin = $this->makeUser([
            'transfers.view',
            'transfers.export',
            'products.view_cost',
            'outlets.view',
        ], 'Super Admin');

        $yangon = Outlet::create(['name' => 'Yangon Central Branch', 'is_active' => true]);
        $defaultWh = Outlet::create(['name' => 'defaultwarehouse', 'is_active' => true]);
        $mandalay = Outlet::create(['name' => 'Mandalay North Branch', 'is_active' => true]);
        $admin->outlets()->sync([$yangon->id, $defaultWh->id, $mandalay->id]);

        [$t1, $t2, $t3] = $this->seedTransfers($yangon, $defaultWh, $mandalay);

        $headers = ['Authorization' => 'Bearer ' . $admin->api_token];

        // 1. Reference prefix normalization without false matches on TR_00125000
        foreach (['TR-25000', 'TR_25000', 'TK_0025000', 'TR_0025000'] as $q) {
            $resp = $this->withHeaders($headers)->getJson('/api/transfers?no_items=1&search=' . urlencode($q));
            $resp->assertOk();
            $refs = collect($resp->json('data'))->pluck('reference_no')->all();
            $this->assertSame(['TR_0025000'], $refs, "Query {$q} must match only TR_0025000");
        }

        // 2. Multi-token search (From + To warehouse)
        $resp = $this->withHeaders($headers)->getJson('/api/transfers?no_items=1&search=' . urlencode('Yangon defaultwarehouse'));
        $resp->assertOk();
        $this->assertSame(['TR_0025000'], collect($resp->json('data'))->pluck('reference_no')->all());

        // 3. Exact ID with leading #
        $resp = $this->withHeaders($headers)->getJson('/api/transfers?no_items=1&search=' . urlencode('#' . $t1->id));
        $resp->assertOk();
        $this->assertSame(['TR_0025000'], collect($resp->json('data'))->pluck('reference_no')->all());

        // 4. Comma-formatted shipping charge search
        $resp = $this->withHeaders($headers)->getJson('/api/transfers?no_items=1&search=' . urlencode('2,000'));
        $resp->assertOk();
        $this->assertSame(['TR_0024997'], collect($resp->json('data'))->pluck('reference_no')->all());

        // 5. DD-MM-YYYY date search matching table display format
        $resp = $this->withHeaders($headers)->getJson('/api/transfers?no_items=1&search=30-11-2026');
        $resp->assertOk();
        $this->assertSame(['TR_0025000'], collect($resp->json('data'))->pluck('reference_no')->all());

        // 6. Item variant_name search
        $resp = $this->withHeaders($headers)->getJson('/api/transfers?no_items=1&search=' . urlencode('500ml Green'));
        $resp->assertOk();
        $this->assertSame(['TR_0025000'], collect($resp->json('data'))->pluck('reference_no')->all());

        // 7. No digit bleed on non-reference words ("Gate 88")
        $resp = $this->withHeaders($headers)->getJson('/api/transfers?no_items=1&search=' . urlencode('Gate 88'));
        $resp->assertOk();
        $this->assertSame(['TR_00125000'], collect($resp->json('data'))->pluck('reference_no')->all());

        // 8. Shipping status filter (Paid / Free)
        $paidResp = $this->withHeaders($headers)->getJson('/api/transfers?no_items=1&shipping_status=Paid&sort_by=shippingStatus&sort_order=desc');
        $paidResp->assertOk();
        $this->assertSame(['TR_00125000', 'TR_0024997'], collect($paidResp->json('data'))->pluck('reference_no')->all());

        $freeResp = $this->withHeaders($headers)->getJson('/api/transfers?no_items=1&shipping_status=Free');
        $freeResp->assertOk();
        $this->assertSame(2, $freeResp->json('pagination.total'));

        // 9. Case-insensitive & trimmed From/To Warehouse and Created By (including wildcard safety)
        $fromResp = $this->withHeaders($headers)->getJson('/api/transfers?no_items=1&from_warehouse=' . urlencode('  yangon central branch  ') . '&to_warehouse=' . urlencode('DEFAULTWAREHOUSE'));
        $fromResp->assertOk();
        $this->assertSame(['TR_0025000'], collect($fromResp->json('data'))->pluck('reference_no')->all());

        $adminCreatorResp = $this->withHeaders($headers)->getJson('/api/transfers?no_items=1&created_by=admin');
        $adminCreatorResp->assertOk();
        $this->assertSame(['TR_0025000'], collect($adminCreatorResp->json('data'))->pluck('reference_no')->all());

        $wildcardCreatorResp = $this->withHeaders($headers)->getJson('/api/transfers?no_items=1&created_by=Kyaw_Win');
        $wildcardCreatorResp->assertOk();
        $this->assertSame(['TR_00125000'], collect($wildcardCreatorResp->json('data'))->pluck('reference_no')->all());

        // 10. Sort by shippingStatus orders by shipping_charge (NOT delivery status)
        $sortedResp = $this->withHeaders($headers)->getJson('/api/transfers?no_items=1&sort_by=shippingStatus&sort_order=desc');
        $sortedResp->assertOk();
        $sortedCharges = collect($sortedResp->json('data'))->pluck('shipping_charge')->map(fn($v) => (float) $v)->all();
        $this->assertSame([5000.0, 2000.0, 0.0, 0.0], $sortedCharges);
    }

    public function test_transfer_rbac_zero_outlet_isolation_and_single_outlet_scoping(): void
    {
        $yangon = Outlet::create(['name' => 'Yangon Central Branch', 'is_active' => true]);
        $defaultWh = Outlet::create(['name' => 'defaultwarehouse', 'is_active' => true]);
        $mandalay = Outlet::create(['name' => 'Mandalay North Branch', 'is_active' => true]);
        $this->seedTransfers($yangon, $defaultWh, $mandalay);

        // User with ZERO assigned outlets MUST see 0 rows in BOTH list & export
        $zeroOutletUser = $this->makeUser(['transfers.view', 'transfers.export'], 'Branch Clerk');
        $zeroHeaders = ['Authorization' => 'Bearer ' . $zeroOutletUser->api_token];

        $listResp = $this->withHeaders($zeroHeaders)->getJson('/api/transfers?no_items=1');
        $listResp->assertOk();
        $this->assertSame(0, $listResp->json('pagination.total'));
        $this->assertSame([], $listResp->json('data'));

        $exportResp = $this->withHeaders($zeroHeaders)->get('/api/transfers/export');
        $exportResp->assertOk();
        $csv = $exportResp->streamedContent();
        $this->assertStringContainsString('TOTAL,"0 Transfers"', $csv);
        $this->assertStringNotContainsString('TR_0025000', $csv);

        // Single-outlet user (Mandalay only) sees ONLY transfers touching Mandalay
        $mandalayUser = $this->makeUser(['transfers.view', 'transfers.export'], 'Mandalay Manager');
        $mandalayUser->outlets()->sync([$mandalay->id]);
        $mdyResp = $this->withHeaders(['Authorization' => 'Bearer ' . $mandalayUser->api_token])
            ->getJson('/api/transfers?no_items=1');
        $mdyResp->assertOk();
        $mdyRefs = collect($mdyResp->json('data'))->pluck('reference_no')->all();
        $this->assertNotContains('TR_0025000', $mdyRefs);
        $this->assertContains('TR_0024997', $mdyRefs);
        $this->assertContains('TR_00125000', $mdyRefs);
    }

    public function test_transfer_export_honors_filters_shipping_status_formula_escape_and_reconciles_totals(): void
    {
        $admin = $this->makeUser([
            'transfers.view',
            'transfers.export',
            'products.view_cost',
            'outlets.view',
        ], 'Super Admin');

        $yangon = Outlet::create(['name' => 'Yangon Central Branch', 'is_active' => true]);
        $defaultWh = Outlet::create(['name' => 'defaultwarehouse', 'is_active' => true]);
        $mandalay = Outlet::create(['name' => 'Mandalay North Branch', 'is_active' => true]);
        $admin->outlets()->sync([$yangon->id, $defaultWh->id, $mandalay->id]);
        $this->seedTransfers($yangon, $defaultWh, $mandalay);

        $resp = $this->withHeaders(['Authorization' => 'Bearer ' . $admin->api_token])
            ->get('/api/transfers/export?shipping_status=Paid&sort_by=shippingStatus&sort_order=desc');
        $resp->assertOk();

        $rawCsv = $resp->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $rawCsv);

        $lines = array_values(array_filter(
            preg_split('/\r\n|\r|\n/', substr($rawCsv, 3)),
            static fn($line) => $line !== ''
        ));
        $rows = array_map('str_getcsv', $lines);

        // Metadata includes Shipping Status = Paid
        $this->assertContains(['Shipping Status', 'Paid'], $rows);

        // Header row includes Shipping Status column
        $headerRowIndex = null;
        foreach ($rows as $idx => $r) {
            if (($r[0] ?? null) === 'SN' && ($r[1] ?? null) === 'Reference No') {
                $headerRowIndex = $idx;
                break;
            }
        }
        $this->assertNotNull($headerRowIndex, 'CSV header row not found');
        $this->assertSame([
            'SN', 'Reference No', 'From Warehouse', 'To Warehouse',
            'Status', 'Items Count', 'Total Quantity', 'Shipping Charge',
            'Shipping Status', 'Created By', 'User Role', 'Date', 'Time', 'Notes',
        ], $rows[$headerRowIndex]);

        // Exactly 2 Paid rows in descending shipping charge order
        $row1 = $rows[$headerRowIndex + 1];
        $row2 = $rows[$headerRowIndex + 2];
        $totalRow = $rows[$headerRowIndex + 3];

        $this->assertSame('TR_00125000', $row1[1]);
        $this->assertSame('Paid', $row1[8]);
        $this->assertSame('TR_0024997', $row2[1]);
        $this->assertSame('Paid', $row2[8]);
        // Formula injection neutralization on Notes cell
        $this->assertStringStartsWith("'=HYPERLINK(", $row2[13]);

        // Accounting reconciliation TOTAL row: Items Count=5, Total Qty=15.00, Shipping=7000.00
        $this->assertSame('TOTAL', $totalRow[0]);
        $this->assertSame('2 Transfers', $totalRow[1]);
        $this->assertSame('5', $totalRow[5]);
        $this->assertSame('15.00', $totalRow[6]);
        $this->assertSame('7000.00', $totalRow[7]);
    }
}
