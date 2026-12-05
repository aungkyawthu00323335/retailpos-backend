<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Outlet;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductImage;
use App\Models\ProductUnit;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImageCompressionSettingAndCleanupTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private array $authHeaders;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        Outlet::create([
            'name' => 'Main Warehouse',
            'code' => 'WH-01',
            'is_active' => true,
            'is_warehouse' => true,
        ]);
        ProductCategory::create(['name' => 'General']);
        Brand::create(['name' => 'Generic']);
        ProductUnit::create(['name' => 'Piece']);

        $role = Role::create([
            'name' => 'Super Admin',
            'slug' => 'super_admin',
            'permissions' => ['*'],
            'is_default' => true,
            'status' => 'Active',
        ]);

        $token = 'test_super_admin_image_token_12345';
        $this->superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'admin-img@test.local',
            'password' => Hash::make('password123'),
            'role' => 'Super Admin',
            'role_id' => $role->id,
            'status' => 'Active',
            'api_token' => hash('sha256', $token),
            'api_token_created_at' => now(),
        ]);

        $this->authHeaders = [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ];
    }

    public function test_settings_allows_configuring_product_image_compression_or_original_and_rejects_invalid_mode(): void
    {
        foreach (['original', 'standard', 'hd'] as $mode) {
            $res = $this->withHeaders($this->authHeaders)
                ->postJson('/api/settings', [
                    'product_image_compression_mode' => $mode,
                ]);

            $res->assertStatus(200)->assertJsonPath('status', 'success');
            $this->assertSame($mode, Setting::get('product_image_compression_mode'));

            $get = $this->withHeaders($this->authHeaders)->getJson('/api/settings');
            $get->assertStatus(200)
                ->assertJsonPath('data.product_image_compression_mode', $mode);
        }

        $invalid = $this->withHeaders($this->authHeaders)
            ->postJson('/api/settings', [
                'product_image_compression_mode' => 'ultra_4k_invalid',
            ]);
        $invalid->assertStatus(422);
    }

    public function test_upload_image_enforces_strict_5mb_limit_for_server_performance(): void
    {
        // > 5 MB file (5121 KB) MUST be rejected with 422 and clear 5 MB message
        $oversized = UploadedFile::fake()->create('huge_camera.jpg', 5121, 'image/jpeg');
        $rejected = $this->withHeaders($this->authHeaders)
            ->post('/api/upload-image', [
                'folder' => 'products',
                'image' => $oversized,
            ]);
        $rejected->assertStatus(422)
            ->assertJsonValidationErrors(['image'])
            ->assertJsonPath('errors.image.0', 'Image size must not exceed 5 MB.');

        // <= 5 MB valid image MUST succeed
        $valid = UploadedFile::fake()->image('optimized_product.jpg', 800, 800);
        $accepted = $this->withHeaders($this->authHeaders)
            ->post('/api/upload-image', [
                'folder' => 'products',
                'image' => $valid,
            ]);
        $accepted->assertStatus(200)
            ->assertJsonPath('status', 'success');
    }

    public function test_updating_product_image_deletes_old_database_rows_and_old_storage_file(): void
    {
        Storage::disk('public')->put('products/old_photo.jpg', 'old-bytes');
        Storage::disk('public')->put('products/extra_stale.jpg', 'stale-bytes');
        Storage::disk('public')->put('products/new_photo.jpg', 'new-bytes');

        $oldUrl = 'http://localhost/storage/products/old_photo.jpg';
        $staleUrl = 'http://localhost/storage/products/extra_stale.jpg';
        $newUrl = 'http://localhost/storage/products/new_photo.jpg';

        $createRes = $this->withHeaders($this->authHeaders)
            ->postJson('/api/products', [
                'name' => 'Coffee Beans 500g',
                'sku' => 'COF-500',
                'cost_price' => 5000,
                'selling_price' => 8000,
                'image_url' => $oldUrl,
                'images' => [$oldUrl, $staleUrl],
            ]);
        $createRes->assertStatus(201);
        $productId = (int) $createRes->json('data.id');

        $this->assertSame(2, ProductImage::where('product_id', $productId)->count());

        // Replace image on update
        $updateRes = $this->withHeaders($this->authHeaders)
            ->putJson("/api/products/{$productId}", [
                'name' => 'Coffee Beans 500g',
                'image_url' => $newUrl,
            ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('data.image_url', $newUrl);

        // Old rows in product_images table are deleted; only the new single primary image remains
        $dbImages = ProductImage::where('product_id', $productId)->get();
        $this->assertCount(1, $dbImages);
        $this->assertSame($newUrl, $dbImages->first()->path);

        // Old files deleted from public storage, new file preserved
        $this->assertFalse(Storage::disk('public')->exists('products/old_photo.jpg'));
        $this->assertFalse(Storage::disk('public')->exists('products/extra_stale.jpg'));
        $this->assertTrue(Storage::disk('public')->exists('products/new_photo.jpg'));
    }

    public function test_clearing_product_image_deletes_product_images_rows_and_storage_file_without_resurrection(): void
    {
        Storage::disk('public')->put('products/to_remove.jpg', 'remove-me');
        $imgUrl = 'http://localhost/storage/products/to_remove.jpg';

        $createRes = $this->withHeaders($this->authHeaders)
            ->postJson('/api/products', [
                'name' => 'Green Tea Box',
                'sku' => 'TEA-001',
                'cost_price' => 2000,
                'selling_price' => 3500,
                'image_url' => $imgUrl,
            ]);
        $createRes->assertStatus(201);
        $productId = (int) $createRes->json('data.id');
        $this->assertSame(1, ProductImage::where('product_id', $productId)->count());

        // Clear image_url to empty string
        $updateRes = $this->withHeaders($this->authHeaders)
            ->putJson("/api/products/{$productId}", [
                'name' => 'Green Tea Box',
                'image_url' => '',
            ]);
        $updateRes->assertStatus(200)
            ->assertJsonPath('data.image_url', '');

        // Both product_images DB row and file on disk must be gone
        $this->assertSame(0, ProductImage::where('product_id', $productId)->count());
        $this->assertFalse(Storage::disk('public')->exists('products/to_remove.jpg'));

        // Re-fetching product must NOT resurrect the deleted image
        $showRes = $this->withHeaders($this->authHeaders)->getJson("/api/products/{$productId}");
        $showRes->assertStatus(200)
            ->assertJsonPath('data.image_url', '');
    }

    public function test_updating_and_deleting_variant_images_cleans_up_old_files(): void
    {
        Storage::disk('public')->put('products/var_red_old.jpg', 'red-old');
        Storage::disk('public')->put('products/var_red_new.jpg', 'red-new');
        Storage::disk('public')->put('products/var_blue_del.jpg', 'blue-del');

        $redOld = 'http://localhost/storage/products/var_red_old.jpg';
        $redNew = 'http://localhost/storage/products/var_red_new.jpg';
        $blueDel = 'http://localhost/storage/products/var_blue_del.jpg';

        $createRes = $this->withHeaders($this->authHeaders)
            ->postJson('/api/products', [
                'name' => 'Polo Shirt',
                'sku' => 'POLO-01',
                'has_variants' => true,
                'cost_price' => 8000,
                'selling_price' => 15000,
                'variants' => [
                    [
                        'name' => 'Red',
                        'sku' => 'POLO-01-RED',
                        'cost_price' => 8000,
                        'selling_price' => 15000,
                        'image_url' => $redOld,
                    ],
                    [
                        'name' => 'Blue',
                        'sku' => 'POLO-01-BLUE',
                        'cost_price' => 8000,
                        'selling_price' => 15000,
                        'image_url' => $blueDel,
                    ],
                ],
            ]);
        $createRes->assertStatus(201);
        $productId = (int) $createRes->json('data.id');
        $redVariantId = (int) $createRes->json('data.variants.0.id');

        // Replace Red's image and delete Blue variant
        $updateRes = $this->withHeaders($this->authHeaders)
            ->putJson("/api/products/{$productId}", [
                'name' => 'Polo Shirt',
                'has_variants' => true,
                'variants' => [
                    [
                        'id' => $redVariantId,
                        'name' => 'Red',
                        'sku' => 'POLO-01-RED',
                        'cost_price' => 8000,
                        'selling_price' => 15000,
                        'image_url' => $redNew,
                    ],
                ],
            ]);
        $updateRes->assertStatus(200);

        $this->assertFalse(Storage::disk('public')->exists('products/var_red_old.jpg'));
        $this->assertFalse(Storage::disk('public')->exists('products/var_blue_del.jpg'));
        $this->assertTrue(Storage::disk('public')->exists('products/var_red_new.jpg'));
    }

    public function test_shared_image_file_is_preserved_while_another_product_still_references_it(): void
    {
        Storage::disk('public')->put('products/shared.jpg', 'shared-bytes');
        Storage::disk('public')->put('products/unique_new.jpg', 'new-bytes');

        $sharedUrl = 'http://localhost/storage/products/shared.jpg';
        $newUrl = 'http://localhost/storage/products/unique_new.jpg';

        $pA = $this->withHeaders($this->authHeaders)
            ->postJson('/api/products', [
                'name' => 'Shared Item A',
                'sku' => 'SHR-A',
                'cost_price' => 1000,
                'selling_price' => 2000,
                'image_url' => $sharedUrl,
            ])->assertStatus(201);

        $this->withHeaders($this->authHeaders)
            ->postJson('/api/products', [
                'name' => 'Shared Item B',
                'sku' => 'SHR-B',
                'cost_price' => 1000,
                'selling_price' => 2000,
                'image_url' => $sharedUrl,
            ])->assertStatus(201);

        // Update Product A to a new image
        $this->withHeaders($this->authHeaders)
            ->putJson('/api/products/' . $pA->json('data.id'), [
                'name' => 'Shared Item A',
                'image_url' => $newUrl,
            ])->assertStatus(200);

        // Shared file MUST remain because Product B still references it
        $this->assertTrue(Storage::disk('public')->exists('products/shared.jpg'));
        $this->assertTrue(Storage::disk('public')->exists('products/unique_new.jpg'));
    }

    public function test_draft_replace_url_upload_cleans_up_unreferenced_draft_but_protects_saved_db_image(): void
    {
        Storage::disk('public')->put('products/unsaved_draft.jpg', 'draft');
        Storage::disk('public')->put('products/saved_prod.jpg', 'saved');

        $savedUrl = 'http://localhost/storage/products/saved_prod.jpg';
        Product::create([
            'name' => 'Saved Product',
            'code' => 'SAV-01',
            'sku' => 'SAV-01',
            'cost_price' => 100,
            'selling_price' => 200,
            'image_url' => $savedUrl,
        ]);

        // 1. Uploading with replace_url pointing to an UNSAVED draft deletes the draft
        $res1 = $this->withHeaders($this->authHeaders)
            ->post('/api/upload-image', [
                'folder' => 'products',
                'replace_url' => 'http://localhost/storage/products/unsaved_draft.jpg',
                'image' => UploadedFile::fake()->image('replacement.jpg', 300, 300),
            ]);
        $res1->assertStatus(200);
        $this->assertFalse(Storage::disk('public')->exists('products/unsaved_draft.jpg'));

        // 2. Uploading with replace_url pointing to a SAVED DB product image does NOT delete it before Save
        $res2 = $this->withHeaders($this->authHeaders)
            ->post('/api/upload-image', [
                'folder' => 'products',
                'replace_url' => $savedUrl,
                'image' => UploadedFile::fake()->image('next.jpg', 300, 300),
            ]);
        $res2->assertStatus(200);
        $this->assertTrue(Storage::disk('public')->exists('products/saved_prod.jpg'));
    }

    public function test_updating_settings_logo_brand_payment_method_and_user_avatar_deletes_old_files(): void
    {
        Storage::disk('public')->put('company/logo_old.png', 'old-logo');
        Storage::disk('public')->put('company/logo_new.png', 'new-logo');
        Storage::disk('public')->put('brands/brand_old.png', 'old-brand');
        Storage::disk('public')->put('brands/brand_new.png', 'new-brand');
        Storage::disk('public')->put('payment_methods/qr_old.png', 'old-qr');
        Storage::disk('public')->put('payment_methods/qr_new.png', 'new-qr');
        Storage::disk('public')->put('users/avatar_old.png', 'old-avatar');
        Storage::disk('public')->put('users/avatar_new.png', 'new-avatar');

        // 1. Settings logo_url
        Setting::set('logo_url', 'http://localhost/storage/company/logo_old.png');
        $this->withHeaders($this->authHeaders)
            ->postJson('/api/settings', [
                'logo_url' => 'http://localhost/storage/company/logo_new.png',
            ])->assertStatus(200);
        $this->assertFalse(Storage::disk('public')->exists('company/logo_old.png'));
        $this->assertTrue(Storage::disk('public')->exists('company/logo_new.png'));

        // 2. Brand image_url
        $brand = Brand::create([
            'name' => 'Sony Test',
            'image_url' => 'http://localhost/storage/brands/brand_old.png',
        ]);
        $this->withHeaders($this->authHeaders)
            ->putJson("/api/brands/{$brand->id}", [
                'name' => 'Sony Test',
                'image_url' => 'http://localhost/storage/brands/brand_new.png',
            ])->assertStatus(200);
        $this->assertFalse(Storage::disk('public')->exists('brands/brand_old.png'));
        $this->assertTrue(Storage::disk('public')->exists('brands/brand_new.png'));

        // 3. PaymentMethod qr_code_image
        $pm = PaymentMethod::create([
            'name' => 'KBZPay Test',
            'code' => 'KPAY',
            'qr_code_image' => 'http://localhost/storage/payment_methods/qr_old.png',
            'is_active' => true,
        ]);
        $this->withHeaders($this->authHeaders)
            ->putJson("/api/payment-methods/{$pm->id}", [
                'name' => 'KBZPay Test',
                'qr_code_image' => 'http://localhost/storage/payment_methods/qr_new.png',
            ])->assertStatus(200);
        $this->assertFalse(Storage::disk('public')->exists('payment_methods/qr_old.png'));
        $this->assertTrue(Storage::disk('public')->exists('payment_methods/qr_new.png'));

        // 4. User avatar
        $this->superAdmin->update(['avatar' => 'http://localhost/storage/users/avatar_old.png']);
        $this->withHeaders($this->authHeaders)
            ->putJson("/api/users/{$this->superAdmin->id}", [
                'avatar' => 'http://localhost/storage/users/avatar_new.png',
            ])->assertStatus(200);
        $this->assertFalse(Storage::disk('public')->exists('users/avatar_old.png'));
        $this->assertTrue(Storage::disk('public')->exists('users/avatar_new.png'));
    }

    public function test_storage_fallback_route_serves_managed_media_and_blocks_traversal_or_unknown_folders(): void
    {
        $fakeJpg = UploadedFile::fake()->image('avatar_ok.jpg', 80, 80);
        $storedPath = $fakeJpg->storeAs('avatars', 'avatar_ok.jpg', 'public');
        $this->assertSame('avatars/avatar_ok.jpg', $storedPath);

        $ok = $this->get('/storage/avatars/avatar_ok.jpg');
        $ok->assertStatus(200);
        $this->assertStringContainsString('max-age=86400', (string) $ok->headers->get('Cache-Control'));

        // Traversal, dotfiles, unknown folders, and missing files must return 404
        $this->get('/storage/avatars/../.env')->assertStatus(404);
        $this->get('/storage/avatars/%2e%2e/secret.txt')->assertStatus(404);
        $this->get('/storage/avatars/.gitignore')->assertStatus(404);
        $this->get('/storage/private_secret/leak.txt')->assertStatus(404);
        $this->get('/storage/avatars/missing_file.jpg')->assertStatus(404);
    }

    public function test_app_bar_profile_avatar_enforces_5mb_limit_and_cleans_up_on_replace_and_remove(): void
    {
        // 1. Oversized avatar upload (> 5 MB) must be rejected with 422
        $oversized = UploadedFile::fake()->create('huge_avatar.jpg', 5121, 'image/jpeg');
        $this->withHeaders($this->authHeaders)
            ->post('/api/upload-image', [
                'folder' => 'avatars',
                'image' => $oversized,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['image'])
            ->assertJsonPath('errors.image.0', 'Image size must not exceed 5 MB.');

        // 2. Updating profile avatar via /api/update-profile deletes the previous avatar file
        Storage::disk('public')->put('avatars/appbar_old.jpg', 'old-avatar');
        Storage::disk('public')->put('avatars/appbar_new.jpg', 'new-avatar');

        $this->superAdmin->update(['avatar' => 'http://127.0.0.1:8000/storage/avatars/appbar_old.jpg']);

        $this->withHeaders($this->authHeaders)
            ->postJson('/api/update-profile', [
                'avatar' => 'http://127.0.0.1:8000/storage/avatars/appbar_new.jpg',
            ])
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $this->assertFalse(Storage::disk('public')->exists('avatars/appbar_old.jpg'));
        $this->assertTrue(Storage::disk('public')->exists('avatars/appbar_new.jpg'));

        // 3. Clearing profile avatar via /api/update-profile removes the file and clears DB column
        $this->withHeaders($this->authHeaders)
            ->postJson('/api/update-profile', [
                'avatar' => '',
            ])
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $this->superAdmin->refresh();
        $this->assertNull($this->superAdmin->avatar);
        $this->assertFalse(Storage::disk('public')->exists('avatars/appbar_new.jpg'));
    }
}
