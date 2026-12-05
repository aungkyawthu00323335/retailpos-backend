<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SettingController extends Controller
{
    private const PREFIX_KEYS = [
        'purchase_prefix',
        'purchase_return_prefix',
        'sale_prefix',
        'sale_return_prefix',
        'adjustment_prefix',
        'transfer_prefix',
        'expense_prefix',
        'quotation_prefix',
        'pos_prefix',
    ];

    private const VOUCHER_KEYS = [
        'show_voucher_logo',
        'show_voucher_shop_name',
        'show_voucher_address',
        'show_voucher_phone',
        'show_voucher_email',
        'show_voucher_footer',
        'voucher_footer_text',
        'voucher_paper_size',
        'default_voucher_paper_size',
        'show_voucher_tax',
        'show_voucher_customer',
        'show_voucher_cashier',
        'show_voucher_barcode',
        'voucher_terms_text',
        'voucher_title_text',
        'receipt_header',
        'receipt_footer',
        'receipt_width',
    ];

    private const SECURITY_PIN_KEYS = [
        'delete_security_pin',
    ];

    private const GENERAL_KEYS = [
        'logo_url',
        'company_name',
        'default_email',
        'company_email',
        'company_phone',
        'developed_by',
        'footer',
        'default_customer',
        'default_supplier',
        'default_warehouse',
        'timezone',
        'country',
        'state',
        'city',
        'postal_code',
        'date_format',
        'address',
        'company_address',
        'default_currency',
        'currency_symbol',
        'currency_position',
        'default_language',
        'tax_rate',
        'tax_type',
        'default_tax_type',
        'default_tax_value',
        'tax_is_recoverable',
        'discount_type',
        'default_discount_type',
        'default_discount_value',
        'barcode_symbology',
        'pos_hide_out_of_stock',
        'product_image_compression_mode',
        'pricing_mode',
        'cashier_audit_variance_threshold',
        'return_window_days',
    ];

    public function getSettings(Request $request)
    {
        $defaults = [
            'logo_url' => '',
            'company_name' => 'အလင်းသစ် (Ah Linn Thit)',
            'default_email' => 'support@ahlinnthit.com',
            'company_email' => 'support@ahlinnthit.com',
            'company_phone' => '1234567890',
            'developed_by' => 'Ah Linn Thit',
            'footer' => 'All rights reserved by အလင်းသစ် (Ah Linn Thit)',
            'receipt_footer' => 'All rights reserved by အလင်းသစ် (Ah Linn Thit)',
            'default_customer' => 'walk-in-customer',
            'default_supplier' => '',
            'default_warehouse' => 'warehouse',
            'timezone' => 'Asia/Yangon',
            'country' => 'Myanmar',
            'state' => 'Yangon',
            'city' => 'Yangon',
            'postal_code' => '11181',
            'date_format' => 'YYYY-MM-DD',
            'address' => 'No. 124, Merchant Road, Yangon, Myanmar',
            'company_address' => 'No. 124, Merchant Road, Yangon, Myanmar',
            'default_currency' => 'USD',
            'currency_symbol' => '$',
            'currency_position' => 'Prefix',
            'default_language' => 'my',
            'receipt_header' => 'Welcome to အလင်းသစ် (Ah Linn Thit)!',
            'tax_rate' => '5',
            'tax_type' => 'percentage',
            'default_tax_type' => 'percentage',
            'default_tax_value' => '5',
            'tax_is_recoverable' => '0',
            'discount_type' => 'fixed',
            'default_discount_type' => 'fixed',
            'default_discount_value' => '0',
            'barcode_symbology' => 'CODE128',
            'receipt_width' => '80mm',
            // Transaction Reference Prefixes
            'purchase_prefix' => 'PO_',
            'purchase_return_prefix' => 'PR_',
            'sale_prefix' => 'SA_',
            'sale_return_prefix' => 'SR_',
            'adjustment_prefix' => 'AD_',
            'transfer_prefix' => 'TR_',
            'expense_prefix' => 'EXP_',
            'quotation_prefix' => 'QUO_',
            'pos_prefix' => 'POS_',
            'pos_hide_out_of_stock' => '0',
            'delete_security_pin' => '',
            'product_image_compression_mode' => 'hd',
            'pricing_mode' => 'retail_and_wholesale',
            'cashier_audit_variance_threshold' => '100',
            'return_window_days' => '30',
            // POS Voucher Customization Settings
            'show_voucher_logo' => '1',
            'show_voucher_shop_name' => '1',
            'show_voucher_address' => '1',
            'show_voucher_phone' => '1',
            'show_voucher_email' => '1',
            'show_voucher_footer' => '1',
            'voucher_footer_text' => 'ကျေးဇူးတင်ပါသည်၊ နောက်လည်း လာရောက်အားပေးပါရန် ဖိတ်ခေါ်အပ်ပါသည်။',
            'voucher_paper_size' => '80mm',
        ];

        $settings = Setting::all()->pluck('value', 'key')->toArray();
        $merged = array_merge($defaults, $settings);

        // Manager PIN module decommissioned: never expose any legacy manager_pin row
        unset($merged['manager_pin'], $merged['has_manager_pin'], $merged['manager_pin_length']);

        $rawDeletePin = trim((string)($merged['delete_security_pin'] ?? ''));
        $merged['has_delete_security_pin'] = $rawDeletePin !== '';
        // Never expose stored Delete Security PIN (plaintext or hash) in API responses
        $merged['delete_security_pin'] = '';

        return response()->json([
            'status' => 'success',
            'data' => $merged,
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    public static function deletePinGrantCacheKey(int $userId, string $token): string
    {
        return 'delete_pin_grant:' . $userId . ':' . hash('sha256', $token);
    }

    public static function verifyDeletePinValue(string $enteredPin): bool
    {
        $stored = trim((string) Setting::get('delete_security_pin', ''));
        if ($stored === '') {
            return true;
        }
        $entered = trim($enteredPin);
        if ($entered === '') {
            return false;
        }
        if (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$2b$') || str_starts_with($stored, '$argon2')) {
            return Hash::check($entered, $stored);
        }
        return hash_equals($stored, $entered);
    }

    /**
     * Lightweight non-secret security policy endpoint accessible to any authenticated user
     * so staff without general_settings.view still know when PIN verification is required.
     */
    public function getSecurityPolicy(Request $request)
    {
        $rawDeletePin = trim((string) Setting::get('delete_security_pin', ''));

        return response()->json([
            'status' => 'success',
            'data' => [
                'has_delete_security_pin' => $rawDeletePin !== '',
            ],
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    /**
     * Server-side verification of Super Level Delete Security PIN (never requires exposing plaintext PIN).
     * Issues a short-lived per-user verification grant token accepted by RequireDeleteSecurityPin middleware.
     */
    public function verifyDeletePin(Request $request)
    {
        $validated = $request->validate([
            'pin' => 'nullable|string|max:64',
        ]);

        $expected = trim((string) Setting::get('delete_security_pin', ''));
        $caller = User::resolveFromRequest($request) ?? $request->user();
        $issueGrant = function () use ($caller): ?string {
            if (!$caller || !$caller->id) {
                return null;
            }
            $grantToken = Str::random(48);
            Cache::put(self::deletePinGrantCacheKey((int) $caller->id, $grantToken), true, now()->addMinutes(5));
            return $grantToken;
        };

        if ($expected === '') {
            $grant = $issueGrant();
            return response()->json([
                'status' => 'success',
                'verified' => true,
                'delete_pin_token' => $grant,
            ]);
        }

        $entered = trim((string) ($validated['pin'] ?? ''));
        if ($entered !== '' && self::verifyDeletePinValue($entered)) {
            $grant = $issueGrant();
            return response()->json([
                'status' => 'success',
                'verified' => true,
                'delete_pin_token' => $grant,
            ]);
        }

        return response()->json([
            'status' => 'error',
            'verified' => false,
            'message' => 'Incorrect Super Level Security PIN.',
        ], 422);
    }

    public function updateSettings(Request $request)
    {
        $data = $request->all();
        if (!is_array($data) || empty($data)) {
            return response()->json([
                'status' => 'error',
                'message' => 'No settings payload provided.',
            ], 422);
        }

        $caller = User::resolveFromRequest($request);
        $isSuper = $caller !== null && $caller->isSuperAdmin();
        $canGeneral = $isSuper || ($caller !== null && $caller->hasPermission('general_settings.update'));
        $canVoucher = $isSuper || ($caller !== null && $caller->hasPermission('voucher_settings.update'));
        $canPrefix = $isSuper || ($caller !== null && $caller->hasPermission('prefix_settings.update'));

        $prefixSet = array_flip(self::PREFIX_KEYS);
        $voucherSet = array_flip(self::VOUCHER_KEYS);
        $pinSet = array_flip(self::SECURITY_PIN_KEYS);
        $generalSet = array_flip(self::GENERAL_KEYS);

        // 1. Validate allowlist + per-tab RBAC before writing ANY key
        $unknownKeys = [];
        $unauthorizedKeys = [];
        foreach (array_keys($data) as $key) {
            if (!is_string($key)) {
                continue;
            }
            if (isset($prefixSet[$key])) {
                if (!$canPrefix) {
                    $unauthorizedKeys[] = $key;
                }
            } elseif (isset($voucherSet[$key])) {
                if (!$canVoucher) {
                    $unauthorizedKeys[] = $key;
                }
            } elseif (isset($pinSet[$key]) || isset($generalSet[$key])) {
                if (!$canGeneral) {
                    $unauthorizedKeys[] = $key;
                }
            } else {
                $unknownKeys[] = $key;
            }
        }

        if (!empty($unknownKeys)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unsupported setting key(s): ' . implode(', ', $unknownKeys),
            ], 422);
        }

        if (!empty($unauthorizedKeys)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Access Denied: You do not have permission to modify setting(s): ' . implode(', ', $unauthorizedKeys),
            ], 403);
        }

        // 2. Field-level validation BEFORE mutating settings
        if (array_key_exists('timezone', $data)) {
            $tz = trim((string) $data['timezone']);
            if ($tz === '' || !in_array($tz, timezone_identifiers_list(), true)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid timezone identifier.',
                ], 422);
            }
        }

        if (array_key_exists('delete_security_pin', $data)) {
            $dPin = trim((string) $data['delete_security_pin']);
            if ($dPin !== '' && (strlen($dPin) < 4 || strlen($dPin) > 20)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Delete Security PIN must be between 4 and 20 characters (or empty to disable).',
                ], 422);
            }
        }

        $taxType = strtolower(trim((string) ($data['default_tax_type'] ?? $data['tax_type'] ?? Setting::get('default_tax_type', 'percentage'))));
        foreach (['tax_rate', 'default_tax_value'] as $taxKey) {
            if (array_key_exists($taxKey, $data)) {
                $rawTax = $data[$taxKey];
                if ($rawTax === '' || $rawTax === null) {
                    $data[$taxKey] = '0';
                } elseif (!is_numeric($rawTax) || (float) $rawTax < 0 || ($taxType === 'percentage' && (float) $rawTax > 100)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Invalid value for {$taxKey}.",
                    ], 422);
                }
            }
        }

        $discountType = strtolower(trim((string) ($data['default_discount_type'] ?? $data['discount_type'] ?? Setting::get('default_discount_type', 'fixed'))));
        if (array_key_exists('default_discount_value', $data)) {
            $rawDisc = $data['default_discount_value'];
            if ($rawDisc === '' || $rawDisc === null) {
                $data['default_discount_value'] = '0';
            } elseif (!is_numeric($rawDisc) || (float) $rawDisc < 0 || ($discountType === 'percentage' && (float) $rawDisc > 100)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid value for default_discount_value.',
                ], 422);
            }
        }

        if (array_key_exists('cashier_audit_variance_threshold', $data)) {
            $rawThresh = $data['cashier_audit_variance_threshold'];
            if ($rawThresh === '' || $rawThresh === null) {
                $data['cashier_audit_variance_threshold'] = '100';
            } elseif (!is_numeric($rawThresh) || (float) $rawThresh < 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid value for cashier_audit_variance_threshold (must be numeric >= 0).',
                ], 422);
            }
        }

        if (array_key_exists('return_window_days', $data)) {
            $rawWin = $data['return_window_days'];
            if ($rawWin === '' || $rawWin === null) {
                $data['return_window_days'] = '30';
            } elseif (!is_numeric($rawWin) || (int) $rawWin < 0 || (int) $rawWin > 3650 || floor((float)$rawWin) != (float)$rawWin) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid value for return_window_days (must be a whole number between 0 and 3650; 0 = unlimited).',
                ], 422);
            } else {
                $data['return_window_days'] = (string)((int)$rawWin);
            }
        }

        if (array_key_exists('product_image_compression_mode', $data)) {
            $compMode = strtolower(trim((string) $data['product_image_compression_mode']));
            if (!in_array($compMode, ['hd', 'standard', 'original'], true)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid value for product_image_compression_mode (must be hd, standard, or original).',
                ], 422);
            }
            $data['product_image_compression_mode'] = $compMode;
        }

        $previousLogoUrl = array_key_exists('logo_url', $data)
            ? trim((string) Setting::get('logo_url', ''))
            : '';

        // 3. Persist validated settings
        foreach ($data as $key => $value) {
            $strVal = is_array($value) ? json_encode($value) : (string) $value;

            if ($key === 'default_language') {
                $strVal = in_array(strtolower($strVal), ['my', 'en'], true) ? strtolower($strVal) : 'my';
            } elseif ($key === 'delete_security_pin') {
                $strVal = trim($strVal);
                if ($strVal !== '') {
                    $strVal = Hash::make($strVal);
                }
            } elseif ($key === 'timezone') {
                $strVal = trim($strVal);
            }

            Setting::set($key, $strVal);

            // Historical posted voucher reference numbers are immutable accounting audit trail identifiers.
            // Updating prefix settings applies to future sequential documents only.

            if ($key === 'timezone' && $strVal !== '') {
                \App\Http\Middleware\SetAppTimezone::resetCache($strVal);
            }
            if (in_array($key, ['timezone', 'company_name', 'currency_symbol', 'default_currency'], true)) {
                try {
                    app(\App\Services\TelegramNotificationService::class)->clearCaches();
                } catch (\Throwable $e) {
                    // Best-effort cache invalidation
                }
            }
        }

        if (array_key_exists('logo_url', $data)) {
            $nextLogoUrl = trim((string) ($data['logo_url'] ?? ''));
            if ($previousLogoUrl !== '' && $previousLogoUrl !== $nextLogoUrl) {
                app(\App\Services\ImageCleanupService::class)->deleteIfUnreferenced($previousLogoUrl);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Settings updated successfully',
        ]);
    }

    /**
     * Deprecated no-op: mutating historical voucher reference numbers destroys accounting audit links.
     */
    protected function updateModelPrefixes($modelClass, string $newPrefix): void
    {
        // Intentionally disabled: prefix changes affect future generated numbers only.
    }
}
