<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\StockBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductExcelImportExportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Outlet $wh1;
    private Outlet $wh2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wh1 = Outlet::create([
            'name' => 'Main Warehouse',
            'code' => 'WH-MAIN',
            'is_warehouse' => true,
            'is_active' => true,
        ]);
        $this->wh2 = Outlet::create([
            'name' => 'Branch Two',
            'code' => 'WH-BR2',
            'is_warehouse' => false,
            'is_active' => true,
        ]);

        $adminRole = Role::create([
            'name' => 'Super Admin',
            'slug' => 'super_admin',
            'status' => 'Active',
            'permissions' => ['*'],
        ]);

        $this->admin = User::create([
            'user_id' => 'USR-CSV-ADM',
            'name' => 'CSV Auditor Admin',
            'email' => 'csv-admin@retailpos.test',
            'role_id' => $adminRole->id,
            'role' => 'Super Admin',
            'status' => 'active',
            'password' => bcrypt('password123'),
            'api_token' => Str::random(60),
        ]);
    }

    /**
     * Build a strict Excel UTF-8 BOM Comma-Delimited CSV UploadedFile.
     */
    protected function createUtf8CsvFile(
        array $rows,
        string $filename = 'products_utf8.csv',
        bool $withBom = true,
        string $delimiter = ','
    ): UploadedFile {
        $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('csv_test_', true) . '_' . $filename;
        $fp = fopen($tmpPath, 'wb');
        if ($withBom) {
            fwrite($fp, "\xEF\xBB\xBF");
        }
        foreach ($rows as $row) {
            fputcsv($fp, $row, $delimiter, '"', '');
        }
        fclose($fp);

        return new UploadedFile($tmpPath, $filename, 'text/csv', null, true);
    }

    protected function createRawUploadedFile(string $rawBytes, string $filename, string $mime = 'text/csv'): UploadedFile
    {
        $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('raw_test_', true) . '_' . $filename;
        file_put_contents($tmpPath, $rawBytes);

        return new UploadedFile($tmpPath, $filename, $mime, null, true);
    }

    /**
     * 1. Templates MUST strictly output Excel CSV UTF-8 (Comma delimited) with UTF-8 BOM only.
     */
    public function test_download_templates_strictly_utf8_bom_csv_only(): void
    {
        $res1 = $this->withToken($this->admin->api_token)->get('/api/products/excel-template?type=import');
        $res1->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $res1->headers->get('Content-Type'));
        $this->assertStringContainsString('.csv', (string) $res1->headers->get('Content-Disposition'));
        $content1 = $res1->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content1);
        $firstLine = strtok(substr($content1, 3), "\r\n");
        $parsedHeaders = str_getcsv((string) $firstLine, ',', '"', '');
        $this->assertSame('Product Type', $parsedHeaders[0] ?? null);
        $this->assertSame('Product Code', $parsedHeaders[1] ?? null);
        $this->assertSame('Product Name', $parsedHeaders[2] ?? null);

        $res2 = $this->withToken($this->admin->api_token)->get('/api/products/excel-template?type=price_change');
        $res2->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $res2->headers->get('Content-Type'));
        $this->assertStringContainsString('.csv', (string) $res2->headers->get('Content-Disposition'));
        $this->assertStringStartsWith("\xEF\xBB\xBF", $res2->streamedContent());

        // Explicitly requesting non-CSV format (.xlsx) MUST be rejected with 422
        $this->withToken($this->admin->api_token)
            ->get('/api/products/excel-template?type=import&format=xlsx')
            ->assertStatus(422);
        $this->withToken($this->admin->api_token)
            ->get('/api/products/template?format=xlsx')
            ->assertStatus(422);
    }

    /**
     * 2. Importing valid UTF-8 BOM comma-delimited CSV succeeds atomically (Single + Variation).
     */
    public function test_import_new_products_utf8_csv_success(): void
    {
        $rows = [
            ['Product Type', 'Product Code', 'Product Name', 'Alternative Name (မြန်မာ)', 'Category', 'Brand', 'Base Unit', 'Purchase Unit', 'Sale Unit', 'Purchase Unit Links', 'Sale Unit Links', 'Product Cost', 'Retail Price', 'Wholesale Price', 'Stock Alert', 'Variation Name', 'Variation Type', 'Variation Code', 'Stock Qty', 'Status'],
            ['Single', 'P-1001', 'Coca Cola 330ml', 'ကိုကာကိုလာ', 'Beverages', 'Coca-Cola', 'Can', 'Pack', 'Can', 'Pack:24', '', '800', '1200', '1000', '20', '', '', 'P-1001', '100', 'Active'],
            ['Variation', 'P-2001', 'Polo T-Shirt', 'ပိုလိုရှပ်', 'Apparel', 'Polo', 'Piece', 'Box', 'Piece', 'Box:12', 'Piece:1', '5000', '9000', '7500', '10', 'Color', 'Red', 'P-2001-R', '15', 'Active'],
            ['Variation', 'P-2001', 'Polo T-Shirt', 'ပိုလိုရှပ်', 'Apparel', 'Polo', 'Piece', 'Box', 'Piece', 'Box:12', 'Piece:1', '5000', '9000', '7500', '10', 'Color', 'Blue', 'P-2001-B', '25', 'Active'],
        ];

        $file = $this->createUtf8CsvFile($rows, 'products_import.csv');
        $raw = file_get_contents($file->getRealPath());

        $response = $this->withToken($this->admin->api_token)->post('/api/products/excel-import', [
            'file' => $file,
            'warehouse_id' => $this->wh1->id,
            'file_size' => strlen($raw),
            'file_sha256' => hash('sha256', $raw),
            'expected_row_count' => 3,
            'idempotency_key' => 'test-idemp-key-001',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'status' => 'success',
            'imported_count' => 2,
        ]);

        $this->assertDatabaseHas('products', [
            'code' => 'P-1001',
            'name' => 'Coca Cola 330ml',
            'alternative_name' => 'ကိုကာကိုလာ',
            'retail_price' => 1200,
            'cost_price' => 800,
        ]);
        $this->assertDatabaseHas('products', [
            'code' => 'P-2001',
            'has_variants' => true,
            'stock_quantity' => 40,
        ]);
        $this->assertDatabaseHas('product_variants', ['sku' => 'P-2001-R']);
        $this->assertDatabaseHas('product_variants', ['sku' => 'P-2001-B']);
    }

    /**
     * 3. Strict Format Rejection: .xlsx, renamed ZIP/OLE2 binary, invalid UTF-8, semicolon/tab, and unclosed quote MUST fail 422 with 0 records saved.
     */
    public function test_import_strictly_rejects_non_utf8_csv_and_non_comma_formats(): void
    {
        // a) .xlsx extension rejected
        $xlsxExt = $this->createRawUploadedFile("Product Code,Product Name\nA,B\n", 'products.xlsx');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', ['file' => $xlsxExt])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_FILE_FORMAT');

        // b) Renamed .xlsx (ZIP PK\x03\x04 magic bytes) with .csv extension rejected
        $renamedZip = $this->createRawUploadedFile("PK\x03\x04fake-xlsx-zip-payload", 'fake_excel.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', ['file' => $renamedZip])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_FILE_FORMAT');

        // c) Renamed .xls (OLE2 magic bytes) with .csv extension rejected
        $renamedOle2 = $this->createRawUploadedFile("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1legacy-xls", 'legacy.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', ['file' => $renamedOle2])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_FILE_FORMAT');

        // d) Invalid non-UTF-8 (Windows-1252 / broken bytes) rejected
        $badUtf8 = $this->createRawUploadedFile("Product Code,Product Name,Category,Base Unit,Product Cost,Retail Price\nP1,Caf\xE9,Drinks,Cup,100,200\n", 'ansi.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', ['file' => $badUtf8])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_UTF8_ENCODING');

        // e) Semicolon-delimited CSV rejected
        $semiCsv = $this->createUtf8CsvFile([
            ['Product Code', 'Product Name', 'Category', 'Base Unit', 'Product Cost', 'Retail Price'],
            ['P1', 'Item One', 'General', 'Piece', '100', '200'],
        ], 'semicolon.csv', true, ';');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', ['file' => $semiCsv])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_CSV_DELIMITER');

        // f) Truncated / unclosed-quote CSV rejected
        $truncated = $this->createRawUploadedFile("\xEF\xBB\xBFProduct Code,Product Name,Category,Base Unit,Product Cost,Retail Price\nP1,\"Broken Unclosed Quote,General,Piece,100,200", 'truncated.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', ['file' => $truncated])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'TRUNCATED_OR_MALFORMED_CSV');

        $this->assertEquals(0, Product::count());
    }

    /**
     * 4. Strict All-or-Nothing Atomicity: ANY missing/invalid field (even on the last row) inserts ZERO products, categories, or brands!
     */
    public function test_import_all_or_nothing_atomicity_blocks_entire_file_on_any_row_error(): void
    {
        $rows = [
            ['Product Type', 'Product Code', 'Product Name', 'Category', 'Brand', 'Base Unit', 'Purchase Unit Links', 'Product Cost', 'Retail Price', 'Stock Alert', 'Stock Qty', 'Status'],
            ['Single', 'GOOD-001', 'Valid Product 1', 'NewCatOne', 'NewBrandOne', 'Piece', 'Box:12', '1000', '1500', '10', '5', 'Active'],
            ['Single', 'BAD-002', 'Missing Category Item', '', 'NewBrandTwo', 'Piece', 'Box:abc', '-50', '1500', '-2', '-1', 'InvalidStatus'],
        ];

        $file = $this->createUtf8CsvFile($rows, 'mixed_bad.csv');
        $res = $this->withToken($this->admin->api_token)->post('/api/products/excel-import', [
            'file' => $file,
        ]);

        $res->assertStatus(422);
        $res->assertJsonPath('status', 'error');
        $this->assertGreaterThanOrEqual(5, (int) $res->json('error_count'));

        // ZERO products, ZERO orphan categories, ZERO orphan brands created!
        $this->assertEquals(0, Product::count());
        $this->assertEquals(0, ProductCategory::where('name', 'NewCatOne')->count());
        $this->assertEquals(0, Brand::where('name', 'NewBrandOne')->count());
    }

    /**
     * 5. Network-Drop Resilience: truncated byte-size / SHA-256 / row-count fails 422 (0 rows);
     *    dry_run writes 0 rows; retrying same idempotency_key after commit replays 200 OK with 0 duplicates!
     */
    public function test_network_drop_integrity_checks_dry_run_and_idempotent_safe_retry(): void
    {
        $rows = [
            ['Product Type', 'Product Code', 'Product Name', 'Category', 'Brand', 'Base Unit', 'Product Cost', 'Retail Price', 'Stock Qty'],
            ['Single', 'NET-001', 'Network Safe Item 1', 'Snacks', 'BrandA', 'Pack', '500', '800', '10'],
            ['Single', 'NET-002', 'Network Safe Item 2', 'Snacks', 'BrandA', 'Pack', '600', '900', '20'],
        ];

        // a) Simulated mid-upload network drop (wrong byte size) -> 422 UPLOAD_INTEGRITY_MISMATCH, 0 saved
        $file1 = $this->createUtf8CsvFile($rows, 'net_drop.csv');
        $rawBytes = file_get_contents($file1->getRealPath());
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', [
                'file' => $file1,
                'file_size' => strlen($rawBytes) + 120,
                'file_sha256' => hash('sha256', $rawBytes),
                'expected_row_count' => 2,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'UPLOAD_INTEGRITY_MISMATCH');
        $this->assertEquals(0, Product::count());

        // b) Simulated wrong expected_row_count -> 422 UPLOAD_INTEGRITY_MISMATCH, 0 saved
        $file2 = $this->createUtf8CsvFile($rows, 'net_drop_rows.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', [
                'file' => $file2,
                'expected_row_count' => 5,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'UPLOAD_INTEGRITY_MISMATCH');
        $this->assertEquals(0, Product::count());

        // c) Dry-run pre-flight -> 200 OK, dry_run=true, valid_rows=2, ZERO records written!
        $file3 = $this->createUtf8CsvFile($rows, 'dry_run.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', [
                'file' => $file3,
                'dry_run' => '1',
                'file_size' => strlen($rawBytes),
                'file_sha256' => hash('sha256', $rawBytes),
                'expected_row_count' => 2,
            ])
            ->assertStatus(200)
            ->assertJsonPath('dry_run', true)
            ->assertJsonPath('valid_rows', 2)
            ->assertJsonPath('product_count', 2);
        $this->assertEquals(0, Product::count());

        // d) Real commit with idempotency_key -> commits ALL 2 products atomically
        $idempKey = 'idemp-network-drop-test-999';
        $file4 = $this->createUtf8CsvFile($rows, 'commit.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', [
                'file' => $file4,
                'idempotency_key' => $idempKey,
                'file_size' => strlen($rawBytes),
                'file_sha256' => hash('sha256', $rawBytes),
                'expected_row_count' => 2,
            ])
            ->assertStatus(200)
            ->assertJsonPath('imported_count', 2);
        $this->assertEquals(2, Product::count());

        // e) Client WiFi dropped right after server commit -> client retries with SAME idempotency_key & file!
        //    Server MUST return 200 OK (idempotent_replay: true) instead of failing with Duplicate Code errors!
        $file5 = $this->createUtf8CsvFile($rows, 'commit.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', [
                'file' => $file5,
                'idempotency_key' => $idempKey,
                'file_size' => strlen($rawBytes),
                'file_sha256' => hash('sha256', $rawBytes),
                'expected_row_count' => 2,
            ])
            ->assertStatus(200)
            ->assertJsonPath('idempotent_replay', true)
            ->assertJsonPath('imported_count', 2);
        $this->assertEquals(2, Product::count());
    }

    /**
     * 6. In-file duplicate (case-insensitive) & DB duplicate code rejection (All-or-Nothing).
     */
    public function test_import_fails_on_in_file_and_db_duplicate_codes(): void
    {
        Product::create([
            'code' => 'EXIST-999',
            'sku' => 'EXIST-999',
            'name' => 'Already Existing Product',
            'cost_price' => 500,
            'purchase_price' => 500,
            'retail_price' => 700,
            'selling_price' => 700,
            'unit_name' => 'Piece',
            'category_name' => 'General',
            'is_active' => true,
        ]);

        // Case-insensitive in-file duplicate ("DUP-001" vs "dup-001")
        $dupFile = $this->createUtf8CsvFile([
            ['Product Type', 'Product Code', 'Product Name', 'Category', 'Base Unit', 'Product Cost', 'Retail Price'],
            ['Single', 'DUP-001', 'Alpha', 'Beverages', 'Piece', '100', '150'],
            ['Single', 'dup-001', 'Alpha Copy', 'Beverages', 'Piece', '100', '150'],
        ], 'in_file_dup.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', ['file' => $dupFile])
            ->assertStatus(422)
            ->assertJsonFragment(['field' => 'Product Code']);
        $this->assertEquals(1, Product::count());

        // DB duplicate mixed with new rows -> 0 new rows saved
        $dbDupFile = $this->createUtf8CsvFile([
            ['Product Type', 'Product Code', 'Product Name', 'Category', 'Base Unit', 'Product Cost', 'Retail Price'],
            ['Single', 'NEW-001', 'Fresh Product 1', 'Beverages', 'Piece', '100', '150'],
            ['Single', 'EXIST-999', 'Clashing Product', 'Beverages', 'Piece', '200', '250'],
        ], 'db_dup.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', ['file' => $dbDupFile])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'EXIST-999']);
        $this->assertEquals(1, Product::count());
        $this->assertDatabaseMissing('products', ['code' => 'NEW-001']);
    }

    /**
     * 7. Bulk Price Change via strict UTF-8 CSV (atomic, blocks on nonexistent or in-file duplicate code).
     */
    public function test_bulk_price_change_strict_utf8_csv_success_and_atomicity(): void
    {
        $p1 = Product::create([
            'code' => 'PRICE-101',
            'sku' => 'PRICE-101',
            'name' => 'Original Product 1',
            'cost_price' => 1000,
            'purchase_price' => 1000,
            'retail_price' => 1500,
            'selling_price' => 1500,
            'wholesale_price' => 1300,
            'unit_name' => 'Piece',
            'category_name' => 'General',
            'is_active' => true,
        ]);

        // Nonexistent product mixed with valid -> 422 & p1 untouched!
        $badFile = $this->createUtf8CsvFile([
            ['Product Code', 'Product Name', 'New Cost Price', 'New Retail Price', 'New Wholesale Price'],
            ['PRICE-101', 'Original Product 1', '1200', '1800', '1600'],
            ['GHOST-999', 'Ghost Product', '1000', '1500', '1300'],
        ], 'bad_price.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/price-change-import', ['file' => $badFile])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'GHOST-999']);
        $p1->refresh();
        $this->assertEquals(1500.0, (float) $p1->retail_price);

        // Valid CSV update succeeds
        $goodFile = $this->createUtf8CsvFile([
            ['Product Code', 'Product Name', 'New Cost Price', 'New Retail Price', 'New Wholesale Price'],
            ['PRICE-101', 'Original Product 1', '1200', '1800', '1600'],
        ], 'good_price.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/price-change-import', ['file' => $goodFile])
            ->assertStatus(200)
            ->assertJsonPath('updated_count', 1);

        $p1->refresh();
        $this->assertEquals(1200.0, (float) $p1->cost_price);
        $this->assertEquals(1800.0, (float) $p1->retail_price);
        $this->assertEquals(1600.0, (float) $p1->wholesale_price);
    }

    /**
     * 8. Product List server-side filters (multi-token search, stock_status, status, brand, category, has_variants)
     *    and filtered UTF-8 BOM CSV export parity.
     */
    public function test_product_list_filters_and_filtered_utf8_csv_export_parity(): void
    {
        $pInStock = Product::create([
            'code' => 'PRD-14965',
            'sku' => 'PRD-14965',
            'name' => 'Stainless Vacuum Flask 100% #14965',
            'category_name' => 'Kitchenware',
            'brand_name' => 'ThermoPro',
            'unit_name' => 'Piece',
            'cost_price' => 5000,
            'retail_price' => 9000,
            'stock_quantity' => 50,
            'alert_quantity' => 10,
            'has_variants' => false,
            'status' => 'Active',
            'is_active' => true,
        ]);
        $pLowStock = Product::create([
            'code' => 'PRD-14966',
            'sku' => 'PRD-14966',
            'name' => 'Glass Water Pitcher',
            'category_name' => 'Kitchenware',
            'brand_name' => 'ClearHome',
            'unit_name' => 'Piece',
            'cost_price' => 3000,
            'retail_price' => 6000,
            'stock_quantity' => 4,
            'alert_quantity' => 10,
            'has_variants' => false,
            'status' => 'Active',
            'is_active' => true,
        ]);
        $pOutInactive = Product::create([
            'code' => 'PRD-14967',
            'sku' => 'PRD-14967',
            'name' => 'Discontinued Ceramic Mug',
            'category_name' => 'Kitchenware',
            'brand_name' => 'ThermoPro',
            'unit_name' => 'Piece',
            'cost_price' => 2000,
            'retail_price' => 4000,
            'stock_quantity' => 0,
            'alert_quantity' => 10,
            'has_variants' => false,
            'status' => 'Inactive',
            'is_active' => false,
        ]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $pInStock->id, 'quantity' => 50]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $pLowStock->id, 'quantity' => 4]);

        // Multi-token search "Vacuum 14965" finds PRD-14965
        $multiRes = $this->withToken($this->admin->api_token)
            ->getJson('/api/products?search=' . urlencode('Vacuum 14965'))
            ->assertStatus(200);
        $this->assertSame(['PRD-14965'], collect($multiRes->json('data'))->pluck('code')->all());

        // Server-side stock_status=low_stock returns ONLY PRD-14966
        $lowRes = $this->withToken($this->admin->api_token)
            ->getJson('/api/products?stock_status=low_stock')
            ->assertStatus(200);
        $this->assertSame(['PRD-14966'], collect($lowRes->json('data'))->pluck('code')->all());

        // Server-side stock_status=out_of_stock returns ONLY PRD-14967
        $outRes = $this->withToken($this->admin->api_token)
            ->getJson('/api/products?stock_status=out_of_stock')
            ->assertStatus(200);
        $this->assertSame(['PRD-14967'], collect($outRes->json('data'))->pluck('code')->all());

        // Server-side status=Inactive returns ONLY PRD-14967
        $inactRes = $this->withToken($this->admin->api_token)
            ->getJson('/api/products?status=Inactive')
            ->assertStatus(200);
        $this->assertSame(['PRD-14967'], collect($inactRes->json('data'))->pluck('code')->all());

        // Filtered UTF-8 BOM CSV export honors brand + stock_status!
        $expRes = $this->withToken($this->admin->api_token)
            ->get('/api/products/excel-export?brand=ThermoPro&stock_status=in_stock')
            ->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $expRes->headers->get('Content-Type'));
        $csv = $expRes->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('PRD-14965', $csv);
        $this->assertStringNotContainsString('PRD-14966', $csv);
        $this->assertStringNotContainsString('PRD-14967', $csv);
    }
}
