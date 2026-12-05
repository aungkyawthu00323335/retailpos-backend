<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ValidatesUniqueMasterName;
use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PaymentMethodController extends Controller
{
    use ValidatesUniqueMasterName;

    private const CACHE_KEY = 'payment_methods_list_all';
    private const ALLOWED_SORTS = ['id', 'name', 'code', 'is_active', 'is_default', 'created_at'];

    public function index(Request $request)
    {
        $query = PaymentMethod::query()->select([
            'id', 'name', 'code', 'icon', 'qr_code_image', 'is_active', 'is_default', 'description',
            'account_number', 'account_name', 'created_at', 'updated_at'
        ]);

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%")
                  ->orWhere('account_number', 'like', "%{$search}%")
                  ->orWhere('account_name', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status') && $request->input('status') !== 'All') {
            $isActive = $request->input('status') === 'Active';
            $query->where('is_active', $isActive);
        }

        $sortBy = (string) $request->input('sort_by', 'id');
        if ($sortBy === 'status') {
            $sortBy = 'is_active';
        }
        if (!in_array($sortBy, self::ALLOWED_SORTS, true)) {
            $sortBy = 'id';
        }
        $defaultOrder = in_array($sortBy, ['id', 'is_default', 'created_at'], true) ? 'desc' : 'asc';
        $sortOrder = strtolower((string) $request->input('sort_order', $defaultOrder)) === 'desc' ? 'desc' : 'asc';

        $query->orderBy($sortBy, $sortOrder);
        if ($sortBy !== 'id') {
            $query->orderBy('id', 'desc');
        }

        $methodsArray = $query->get()->toArray();

        return response()->json([
            'status' => 'success',
            'total' => count($methodsArray),
            'data' => $methodsArray,
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    /**
     * Upload QR Code image for Payment Method
     */
    public function uploadQrImage(Request $request)
    {
        $validated = $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpeg,png,jpg,webp,gif', 'max:5120'],
        ], [
            'image.max' => 'Image size must not exceed 5 MB.',
        ]);

        $file = $request->file('image');
        $path = $file->store('payment_methods', 'public');
        $baseHost = $request->getSchemeAndHttpHost() ?: config('app.url');
        $url = rtrim($baseHost, '/') . '/storage/' . ltrim($path, '/');

        return response()->json([
            'status' => 'success',
            'message' => 'QR Code image uploaded successfully',
            'data' => [
                'path' => $path,
                'url' => $url,
            ],
        ], 200);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:100',
            'icon' => 'nullable|string|max:100',
            'qr_code_image' => 'nullable|string|max:1000',
            'is_active' => 'nullable|boolean',
            'is_default' => 'nullable|boolean',
            'description' => 'nullable|string',
            'account_number' => 'nullable|string|max:255',
            'account_name' => 'nullable|string|max:255',
        ]);

        $name = $this->normalizeMasterName($validated['name']);
        $dup = $this->ensureUniqueMasterName('payment_methods', $name, 'Payment method');
        if ($dup) {
            return $dup;
        }
        $code = !empty($validated['code'])
            ? trim($validated['code'])
            : strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 8));

        $icon = $validated['icon'] ?? 'payments_rounded';
        if (empty($validated['icon'])) {
            $lower = strtolower($name);
            if (str_contains($lower, 'card') || str_contains($lower, 'visa') || str_contains($lower, 'master') || str_contains($lower, 'cred')) {
                $icon = 'credit_card_rounded';
            } elseif (str_contains($lower, 'bank') || str_contains($lower, 'transfer')) {
                $icon = 'account_balance_rounded';
            } elseif (str_contains($lower, 'kpay') || str_contains($lower, 'kbz') || str_contains($lower, 'qr')) {
                $icon = 'qr_code_scanner_rounded';
            } elseif (str_contains($lower, 'wave') || str_contains($lower, 'phone')) {
                $icon = 'phone_android_rounded';
            } elseif (str_contains($lower, 'razor') || str_contains($lower, 'stripe') || str_contains($lower, 'online')) {
                $icon = 'bolt_rounded';
            } elseif (str_contains($lower, 'cheque') || str_contains($lower, 'check')) {
                $icon = 'receipt_long_rounded';
            } elseif (str_contains($lower, 'paypal') || str_contains($lower, 'wallet')) {
                $icon = 'account_balance_wallet_rounded';
            }
        }

        $method = DB::transaction(function () use ($name, $code, $icon, $validated) {
            $isDefault = $validated['is_default'] ?? false;

            if ($isDefault) {
                PaymentMethod::where('is_default', true)->update(['is_default' => false]);
            }

            return PaymentMethod::create([
                'name' => $name,
                'code' => $code,
                'icon' => $icon,
                'qr_code_image' => $validated['qr_code_image'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
                'is_default' => $isDefault,
                'description' => $validated['description'] ?? null,
                'account_number' => $validated['account_number'] ?? null,
                'account_name' => $validated['account_name'] ?? null,
            ]);
        });

        Cache::forget(self::CACHE_KEY);

        return response()->json([
            'status' => 'success',
            'message' => 'Payment method created successfully',
            'data' => $method,
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $method = PaymentMethod::find($id);
        if (!$method) {
            return response()->json(['status' => 'error', 'message' => 'Payment method not found'], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'code' => 'nullable|string|max:100',
            'icon' => 'nullable|string|max:100',
            'qr_code_image' => 'nullable|string|max:1000',
            'is_active' => 'nullable|boolean',
            'is_default' => 'nullable|boolean',
            'description' => 'nullable|string',
            'account_number' => 'nullable|string|max:255',
            'account_name' => 'nullable|string|max:255',
        ]);

        if (isset($validated['name'])) {
            $validated['name'] = $this->normalizeMasterName($validated['name']);
            $dup = $this->ensureUniqueMasterName('payment_methods', $validated['name'], 'Payment method', (int) $method->id);
            if ($dup) {
                return $dup;
            }
        }

        $previousQrImage = trim((string) ($method->qr_code_image ?? ''));

        DB::transaction(function () use ($method, $validated, $previousQrImage) {
            if (isset($validated['is_default']) && $validated['is_default']) {
                PaymentMethod::where('id', '!=', $method->id)->update(['is_default' => false]);
            }
            $method->update($validated);

            if (array_key_exists('qr_code_image', $validated)) {
                $nextQrImage = trim((string) ($method->qr_code_image ?? ''));
                if ($previousQrImage !== '' && $previousQrImage !== $nextQrImage) {
                    app(\App\Services\ImageCleanupService::class)->scheduleDeleteAfterCommit([$previousQrImage]);
                }
            }
        });

        // Instant Cache Invalidation
        Cache::forget(self::CACHE_KEY);

        return response()->json([
            'status' => 'success',
            'message' => 'Payment method updated successfully',
            'data' => $method->fresh(),
        ]);
    }

    public function toggleStatus($id)
    {
        $method = PaymentMethod::find($id);
        if (!$method) {
            return response()->json(['status' => 'error', 'message' => 'Payment method not found'], 404);
        }

        $method->is_active = !$method->is_active;
        $method->save();

        Cache::forget(self::CACHE_KEY);

        return response()->json([
            'status' => 'success',
            'message' => 'Status updated to ' . ($method->is_active ? 'Active' : 'Inactive'),
            'data' => $method,
        ]);
    }

    public function destroy($id)
    {
        $method = PaymentMethod::find($id);
        if (!$method) {
            return response()->json(['status' => 'error', 'message' => 'Payment method not found'], 404);
        }

        if ($method->is_default) {
            return response()->json([
                'status' => 'error',
                'message' => 'Default payment method cannot be deleted. Please set another payment method as default first.',
            ], 422);
        }

        $oldQrImage = trim((string) ($method->qr_code_image ?? ''));
        $method->delete();
        if ($oldQrImage !== '') {
            app(\App\Services\ImageCleanupService::class)->deleteIfUnreferenced($oldQrImage);
        }

        Cache::forget(self::CACHE_KEY);

        return response()->json(['status' => 'success', 'message' => 'Payment method deleted']);
    }
}
