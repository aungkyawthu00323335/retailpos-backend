<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\CustomerGroup;
use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CustomerSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 500;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->prepareForBulkSeeding();

        // 1. Ensure default and standard customer groups exist
        $groups = [
            [
                'name' => 'General',
                'discount_percentage' => 0.00,
                'color' => '#1D5DE8',
                'description' => 'Default customer group for retail walk-in sales',
            ],
            [
                'name' => 'VIP Platinum',
                'discount_percentage' => 10.00,
                'color' => '#7C3AED',
                'description' => 'Top-tier loyalty members with priority privileges',
            ],
            [
                'name' => 'Gold VIP',
                'discount_percentage' => 5.00,
                'color' => '#D97706',
                'description' => 'High-frequency VIP members with preferred pricing',
            ],
            [
                'name' => 'Silver Regular',
                'discount_percentage' => 2.00,
                'color' => '#0284C7',
                'description' => 'Regular returning retail customers',
            ],
            [
                'name' => 'Bronze Club',
                'discount_percentage' => 0.00,
                'color' => '#059669',
                'description' => 'Entry-level registered member tier',
            ],
        ];

        foreach ($groups as $group) {
            CustomerGroup::firstOrCreate(
                ['name' => $group['name']],
                [
                    'discount_percentage' => $group['discount_percentage'],
                    'color' => $group['color'],
                    'description' => $group['description'],
                    'status' => 'Active',
                ]
            );
        }

        // 2. Ensure default Walk-in Customer exists without overwriting existing aggregates
        if (!DB::table('customers')->where('name', 'Walk-in Customer')->orWhere('customer_id', 'CUST-001')->exists()) {
            Customer::create([
                'customer_id' => 'CUST-001',
                'name' => 'Walk-in Customer',
                'phone' => '0900000000',
                'email' => 'walkin@pos.com',
                'tier' => 'General',
                'reward_points' => 0,
                'total_spent' => 0.00,
                'credit_limit' => null,
                'total_visits' => 1,
                'avatar' => null,
                'status' => 'Active',
                'notes' => 'Default Walk-in customer for retail sales (Walkincustomer)',
            ]);
        }

        // 3. Ensure named enterprise baseline customers (shared with SaleSeeder) exist before bulk fill
        $baselineCustomers = [
            'Daw Aye Myint', 'U Aung Ko Ko', 'Ma Su Hlaing', 'Ko Min Thant',
            'Daw Khin Marlar', 'U Zaw Win Htut', 'Ma Thinzar Oo', 'Ko Htet Aung',
            'Shwe Padauk Mini Mart', 'City Star Wholesale Mart', 'Mandalay Plaza Retail',
            'Taunggyi Fresh Mart', 'Bago Family Store', 'Naypyidaw Express Shop',
        ];

        foreach ($baselineCustomers as $idx => $name) {
            if ((int) DB::table('customers')->count() >= self::TARGET_COUNT) {
                return;
            }
            $cid = sprintf('CUST-%03d', $idx + 2);
            if (!DB::table('customers')->where('name', $name)->orWhere('customer_id', $cid)->exists()) {
                Customer::create([
                    'customer_id' => $cid,
                    'name' => $name,
                    'phone' => sprintf('0945000%04d', $idx + 101),
                    'email' => sprintf('customer%02d@retailpos.com', $idx + 2),
                    'tier' => 'General',
                    'reward_points' => 0,
                    'total_spent' => 0.00,
                    'credit_limit' => null,
                    'total_visits' => 0,
                    'avatar' => null,
                    'status' => 'Active',
                    'notes' => 'Enterprise seeded customer',
                ]);
            }
        }

        $existing = (int) DB::table('customers')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        // 4. Bulk seed remaining customers up to TARGET_COUNT (500)
        $existingCustomerIds = array_flip(
            DB::table('customers')->whereNotNull('customer_id')->pluck('customer_id')->all()
        );
        $existingNames = array_flip(DB::table('customers')->pluck('name')->all());
        $existingPhones = array_flip(
            DB::table('customers')->whereNotNull('phone')->pluck('phone')->all()
        );

        $usedNumbers = [];
        foreach (array_keys($existingCustomerIds) as $cid) {
            if (preg_match('/(?:CUST-)?([0-9]+)$/i', (string) $cid, $matches)) {
                $usedNumbers[(int) $matches[1]] = true;
            }
        }

        $personalTitles = ['U', 'Daw', 'Ko', 'Ma'];
        $firstParts = [
            'Aung', 'Kyaw', 'Min', 'Htet', 'Zaw', 'Thura', 'Myo', 'Nyi', 'Ye', 'Win',
            'Khin', 'Aye', 'Su', 'Hnin', 'Thinzar', 'May', 'Nwe', 'Wai', 'Phyu', 'Ei',
            'Hlaing', 'Thandar', 'Mon', 'Sandar', 'Zin',
        ];
        $secondParts = [
            'Ko', 'Lwin', 'Naing', 'Soe', 'Htut', 'Oo', 'Lin', 'Maung', 'Tun', 'Moe',
            'San', 'Kyi', 'Myint', 'Hla', 'Thu', 'Phyo', 'Pyae', 'Kyaw', 'Aung', 'Wai',
        ];

        $locations = [
            'Yangon', 'Mandalay', 'Naypyidaw', 'Taunggyi', 'Bago', 'Mawlamyine',
            'Pathein', 'Pyay', 'Magway', 'Sagaing', 'Meiktila', 'Myeik', 'Dawei',
            'Pyin Oo Lwin', 'Lashio', 'Hpa-An', 'Monywa', 'Kalaw', 'Shwe', 'Mingalar',
            'Padauk', 'Yoma', 'Thazin', 'Aung', 'Star',
        ];
        $storeTypes = [
            'Mart', 'Mini Mart', 'Grocery', 'Retail Store', 'Trading', 'Supermarket',
            'Provision Shop', 'Wholesale Hub', 'Corner Store', 'Family Mart',
            'Fresh Market', 'Enterprise',
        ];

        $phonePrefixes = ['0945', '0979', '0925', '0997', '0942', '0969', '0977', '0996'];
        $tierDefinitions = [
            ['tier' => 'General', 'credit_limit' => null],
            ['tier' => 'Silver Regular', 'credit_limit' => 1000000.00],
            ['tier' => 'Gold VIP', 'credit_limit' => 3000000.00],
            ['tier' => 'VIP Platinum', 'credit_limit' => 5000000.00],
            ['tier' => 'Bronze Club', 'credit_limit' => 500000.00],
        ];

        $needed = self::TARGET_COUNT - $existing;
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        $seq = 16;
        $personalIndex = 0;
        $storeIndex = 0;
        $firstCount = count($firstParts);
        $secondCount = count($secondParts);
        $locCount = count($locations);
        $storeTypeCount = count($storeTypes);

        while (count($rows) < $needed) {
            while (isset($usedNumbers[$seq]) || isset($existingCustomerIds[sprintf('CUST-%05d', $seq)]) || isset($existingCustomerIds[sprintf('CUST-%03d', $seq)])) {
                $seq++;
            }
            $customerId = sprintf('CUST-%05d', $seq);
            $usedNumbers[$seq] = true;
            $existingCustomerIds[$customerId] = true;

            $isBusiness = ($seq % 3 === 0);
            if ($isBusiness) {
                $loc = $locations[$storeIndex % $locCount];
                $storeType = $storeTypes[intdiv($storeIndex, $locCount) % $storeTypeCount];
                $cycle = intdiv($storeIndex, $locCount * $storeTypeCount);
                $name = $cycle === 0
                    ? "{$loc} {$storeType}"
                    : sprintf('%s %s %03d', $loc, $storeType, $seq);
                $storeIndex++;
            } else {
                $fIdx = $personalIndex % $firstCount;
                $sIdx = intdiv($personalIndex, $firstCount) % $secondCount;
                $tIdx = ($personalIndex + $sIdx) % count($personalTitles);
                $cycle = intdiv($personalIndex, $firstCount * $secondCount);
                $name = $cycle === 0
                    ? "{$personalTitles[$tIdx]} {$firstParts[$fIdx]} {$secondParts[$sIdx]}"
                    : sprintf('%s %s %s %03d', $personalTitles[$tIdx], $firstParts[$fIdx], $secondParts[$sIdx], $seq);
                $personalIndex++;
            }

            if (isset($existingNames[$name])) {
                $name = sprintf('%s (%s)', $name, $customerId);
            }
            $existingNames[$name] = true;

            $phoneOffset = $seq;
            do {
                $prefix = $phonePrefixes[$phoneOffset % count($phonePrefixes)];
                $phone = sprintf('%s%07d', $prefix, 1000000 + (($phoneOffset * 137) % 8999999));
                $phoneOffset++;
            } while (isset($existingPhones[$phone]));
            $existingPhones[$phone] = true;

            $tierDef = $tierDefinitions[$seq % count($tierDefinitions)];
            $rows[] = [
                'customer_id' => $customerId,
                'name' => $name,
                'phone' => $phone,
                'email' => sprintf('customer%05d@retailpos.com', $seq),
                'tier' => $tierDef['tier'],
                'reward_points' => 0,
                'total_spent' => 0.00,
                'credit_limit' => $tierDef['credit_limit'],
                'total_visits' => 0,
                'avatar' => null,
                'status' => 'Active',
                'notes' => $isBusiness ? 'Seeded wholesale & retail business customer' : 'Seeded retail member customer',
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $seq++;
        }

        $this->insertChunks('customers', $rows, 50);
    }
}
