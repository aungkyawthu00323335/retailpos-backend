<?php

namespace Database\Seeders;

use App\Models\Supplier;
use App\Models\SupplierCategory;
use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SupplierSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 500;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->prepareForBulkSeeding();

        // 1. Ensure default and standard supplier categories exist
        $categories = [
            [
                'name' => 'General',
                'color' => '#1D5DE8',
                'description' => 'General supplier category for retail procurement',
            ],
            [
                'name' => 'Beverages & Coffee',
                'color' => '#0284C7',
                'description' => 'Soft drinks, water, coffee, tea, and energy beverages',
            ],
            [
                'name' => 'Consumer FMCG & Health',
                'color' => '#059669',
                'description' => 'Fast-moving consumer goods and wellness products',
            ],
            [
                'name' => 'Electronics & Mobile',
                'color' => '#6366F1',
                'description' => 'Consumer electronics, gadgets, and mobile accessories',
            ],
            [
                'name' => 'Fashion & Apparel',
                'color' => '#0D9488',
                'description' => 'Garments, footwear, textiles, and accessories',
            ],
            [
                'name' => 'Household & Hygiene',
                'color' => '#7C3AED',
                'description' => 'Cleaning detergents, home care, and personal hygiene',
            ],
            [
                'name' => 'Packaged Groceries',
                'color' => '#EA580C',
                'description' => 'Dry foods, rice, cooking oil, noodles, and pantry staples',
            ],
            [
                'name' => 'Meat & Poultry',
                'color' => '#E11D48',
                'description' => 'Fresh and frozen protein, meat, poultry, and seafood supply',
            ],
        ];

        foreach ($categories as $category) {
            SupplierCategory::firstOrCreate(
                ['name' => $category['name']],
                [
                    'color' => $category['color'],
                    'description' => $category['description'],
                    'status' => 'Active',
                ]
            );
        }

        // 2. Ensure default Walk-in Supplier exists without overwriting existing balances
        if (!DB::table('suppliers')->where('name', 'Walk-in Supplier')->exists()) {
            Supplier::create([
                'name' => 'Walk-in Supplier',
                'contact_person' => 'Walk-in Supplier',
                'phone' => '0900000000',
                'email' => 'supplier@pos.com',
                'category' => 'General',
                'country' => 'Myanmar',
                'city' => 'Yangon',
                'address' => 'Direct Retail Procurement',
                'balance_due' => 0.00,
                'opening_balance' => null,
                'payment_terms' => 'Cash On Delivery',
                'status' => 'Active',
                'notes' => 'Default Walk-in supplier for spot purchases and cash goods receipts',
            ]);
        }

        // 3. Ensure named enterprise baseline suppliers (shared with PurchaseSeeder) exist before bulk fill
        $baselineSuppliers = [
            'Apex Global Logistics & Wholesale',
            'Golden Myanmar FMCG Distributors',
            'Shwe Taung Consumer Supply Co.',
            'Yangon Premier Trading Group',
            'Mandalay Apparel & Textile Hub',
            'Asia Pacific Beverage Imports',
            'Ayarwady Agro & Grain Co.',
            'Evergreen Electronics Distribution',
            'Diamond Star Household Wholesale',
        ];

        foreach ($baselineSuppliers as $idx => $name) {
            if ((int) DB::table('suppliers')->count() >= self::TARGET_COUNT) {
                return;
            }
            if (!DB::table('suppliers')->where('name', $name)->exists()) {
                Supplier::create([
                    'name' => $name,
                    'contact_person' => 'Manager ' . ($idx + 1),
                    'phone' => sprintf('0979000%04d', $idx + 101),
                    'email' => sprintf('supplier%02d@retailpos.com', $idx + 1),
                    'category' => 'General',
                    'country' => 'Myanmar',
                    'city' => ($idx % 2 === 0) ? 'Yangon' : 'Mandalay',
                    'address' => 'Industrial Zone, Myanmar',
                    'balance_due' => 0.00,
                    'opening_balance' => null,
                    'payment_terms' => 'Net 30',
                    'status' => 'Active',
                    'notes' => 'Enterprise wholesale supplier',
                ]);
            }
        }

        $existing = (int) DB::table('suppliers')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        // 4. Bulk seed remaining suppliers up to TARGET_COUNT (500)
        $existingNames = array_flip(DB::table('suppliers')->pluck('name')->all());
        $existingPhones = array_flip(DB::table('suppliers')->pluck('phone')->all());
        $existingEmails = array_flip(
            DB::table('suppliers')->whereNotNull('email')->pluck('email')->all()
        );

        $companyPrefixes = [
            'Shwe', 'Golden', 'Myanmar', 'Irrawaddy', 'Yoma', 'Padauk', 'Mingalar', 'Aung',
            'Apex', 'Evergreen', 'Diamond', 'Silver', 'Royal', 'Pacific', 'Metro', 'Delta',
            'Summit', 'Horizon', 'Starlight', 'Emerald', 'Crown', 'Pioneer', 'Victory',
            'United', 'Premier',
        ];
        $companySuffixes = [
            'FMCG Distribution', 'Wholesale Trading', 'Consumer Supply Co.', 'Beverage Imports',
            'Retail Logistics', 'Agro & Grain Co.', 'Food & Pantry Supply', 'Electronics Hub',
            'Apparel Distributors', 'Hygiene & Care Co.', 'Packaging Solutions', 'Cold Chain Supply',
            'Merchant Group', 'Commercial Trading', 'General Distributors', 'Provisions Co.',
            'Hardware Supply', 'Stationery Trading', 'Global Imports', 'Industrial Supply',
            'Express Wholesale', 'Direct Sourcing', 'Market Partners', 'Supply Chain Ltd.',
            'Goods Distribution',
        ];

        $contactTitles = ['U', 'Daw', 'Ko', 'Ma'];
        $contactFirsts = [
            'Kyaw', 'Aung', 'Zaw', 'Min', 'Htet', 'Thura', 'Win', 'Myo',
            'Khin', 'Hnin', 'Aye', 'Su', 'May', 'Thinzar', 'Sandar', 'Wai',
        ];
        $contactLasts = [
            'Swar', 'Naing', 'Lwin', 'Oo', 'Tun', 'Myint', 'Soe', 'Hlaing',
            'Mar', 'Thu', 'Ei', 'Phyu', 'Mon', 'Zin', 'Kyi', 'Lin',
        ];

        $cityAddresses = [
            ['city' => 'Yangon', 'address' => 'Hlaing Tharyar Industrial Zone, Yangon'],
            ['city' => 'Yangon', 'address' => 'Bayintnaung Wholesale Market, Yangon'],
            ['city' => 'Yangon', 'address' => 'South Dagon Industrial Zone, Yangon'],
            ['city' => 'Mandalay', 'address' => 'Pyigyidagun Industrial Zone, Mandalay'],
            ['city' => 'Mandalay', 'address' => 'Chanayethazan Commercial Hub, Mandalay'],
            ['city' => 'Naypyidaw', 'address' => 'Dekkhina Thiri Wholesale Park, Naypyidaw'],
            ['city' => 'Taunggyi', 'address' => 'Aye Thar Yar Industrial Zone, Taunggyi'],
            ['city' => 'Bago', 'address' => 'Pyay Road Commercial Zone, Bago'],
            ['city' => 'Mawlamyine', 'address' => 'Myaing Thayar Industrial Zone, Mawlamyine'],
            ['city' => 'Pathein', 'address' => 'Kangyidaunt Trade Hub, Pathein'],
            ['city' => 'Monywa', 'address' => 'Monywa Industrial Zone, Sagaing'],
        ];

        $categoryNames = array_column($categories, 'name');
        $paymentTerms = ['Immediate', 'Net 7 Days', 'Net 15 Days', 'Net 30 Days', 'Net 45 Days', 'Net 60 Days'];
        $phonePrefixes = ['0979', '0945', '0925', '0996', '0940', '0968', '0977', '0995'];

        $needed = self::TARGET_COUNT - $existing;
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        $seq = 10;
        $nameIdx = 0;
        $prefixCount = count($companyPrefixes);
        $suffixCount = count($companySuffixes);

        while (count($rows) < $needed) {
            do {
                $p = $companyPrefixes[$nameIdx % $prefixCount];
                $s = $companySuffixes[intdiv($nameIdx, $prefixCount) % $suffixCount];
                $cycle = intdiv($nameIdx, $prefixCount * $suffixCount);
                $name = $cycle === 0 ? "{$p} {$s}" : sprintf('%s %s %03d', $p, $s, $seq);
                $nameIdx++;
            } while (isset($existingNames[$name]));
            $existingNames[$name] = true;

            $phoneOffset = $seq;
            do {
                $pp = $phonePrefixes[$phoneOffset % count($phonePrefixes)];
                $phone = sprintf('%s%07d', $pp, 2000000 + (($phoneOffset * 149) % 7999999));
                $phoneOffset++;
            } while (isset($existingPhones[$phone]));
            $existingPhones[$phone] = true;

            $emailSeq = $seq;
            do {
                $email = sprintf('supplier%05d@retailpos.com', $emailSeq);
                $emailSeq++;
            } while (isset($existingEmails[$email]));
            $existingEmails[$email] = true;

            $ct = $contactTitles[$seq % count($contactTitles)];
            $cf = $contactFirsts[$seq % count($contactFirsts)];
            $cl = $contactLasts[intdiv($seq, count($contactFirsts)) % count($contactLasts)];
            $loc = $cityAddresses[$seq % count($cityAddresses)];
            $catName = $categoryNames[$seq % count($categoryNames)];
            $terms = $paymentTerms[$seq % count($paymentTerms)];

            $rows[] = [
                'name' => $name,
                'contact_person' => "{$ct} {$cf} {$cl}",
                'phone' => $phone,
                'email' => $email,
                'category' => $catName,
                'country' => 'Myanmar',
                'city' => $loc['city'],
                'address' => $loc['address'],
                'balance_due' => 0.00,
                'opening_balance' => null,
                'payment_terms' => $terms,
                'status' => 'Active',
                'notes' => "Wholesale supplier for {$catName}",
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $seq++;
        }

        $this->insertChunks('suppliers', $rows, 50);
    }
}
