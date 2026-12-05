<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 500;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->prepareForBulkSeeding();

        if ((int) DB::table('roles')->count() === 0) {
            $this->call(RoleAndUserSeeder::class);
        }

        $existing = (int) DB::table('users')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        // Load active roles (prefer non-super-admin staff roles for realistic RBAC distribution)
        $allActiveRoles = DB::table('roles')
            ->where(function ($q) {
                $q->whereNull('status')->orWhereRaw("LOWER(TRIM(status)) = 'active'");
            })
            ->orderBy('id')
            ->get(['id', 'slug', 'name'])
            ->all();

        if (empty($allActiveRoles)) {
            $this->call(RoleAndUserSeeder::class);
            $allActiveRoles = DB::table('roles')->orderBy('id')->get(['id', 'slug', 'name'])->all();
        }

        $rolesBySlug = [];
        foreach ($allActiveRoles as $role) {
            $rolesBySlug[strtolower((string) $role->slug)] = [
                'id' => (int) $role->id,
                'name' => (string) $role->name,
            ];
        }

        // Weighted staff role schedule: 40% Cashier, 25% Inventory Clerk, 20% Store Manager, 15% Accountant
        $weightedSchedule = [];
        $weights = [
            'cashier' => 8,
            'inventory_clerk' => 5,
            'store_manager' => 4,
            'accountant' => 3,
        ];
        foreach ($weights as $slug => $count) {
            if (isset($rolesBySlug[$slug])) {
                for ($w = 0; $w < $count; $w++) {
                    $weightedSchedule[] = $rolesBySlug[$slug];
                }
            }
        }
        if (empty($weightedSchedule)) {
            foreach ($allActiveRoles as $role) {
                $weightedSchedule[] = [
                    'id' => (int) $role->id,
                    'name' => (string) $role->name,
                ];
            }
        }

        // Load active outlets/branches (or create default enterprise outlets if empty)
        $outlets = DB::table('outlets')
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn ($o) => ['id' => (int) $o->id, 'name' => (string) $o->name])
            ->all();

        if (empty($outlets)) {
            $outlets = $this->ensureEnterpriseOutlets();
        }

        $existingUserIds = array_flip(
            DB::table('users')->whereNotNull('user_id')->pluck('user_id')->all()
        );
        $existingEmails = array_flip(DB::table('users')->pluck('email')->all());
        $existingPhones = array_flip(
            DB::table('users')->whereNotNull('phone')->pluck('phone')->all()
        );

        $maxNumericId = 100000;
        foreach (array_keys($existingUserIds) as $uid) {
            if (ctype_digit((string) $uid)) {
                $n = (int) $uid;
                if ($n > $maxNumericId && $n < 9999999) {
                    $maxNumericId = $n;
                }
            }
        }

        $titles = ['U', 'Daw', 'Ko', 'Ma'];
        $firstParts = [
            'Aung', 'Kyaw', 'Min', 'Htet', 'Zaw', 'Thura', 'Myo', 'Nyi', 'Ye', 'Win',
            'Khin', 'Aye', 'Su', 'Hnin', 'Thinzar', 'May', 'Nwe', 'Wai', 'Phyu', 'Ei',
            'Hlaing', 'Thandar', 'Mon', 'Sandar', 'Zin',
        ];
        $secondParts = [
            'Ko', 'Lwin', 'Naing', 'Soe', 'Htut', 'Oo', 'Lin', 'Maung', 'Tun', 'Moe',
            'San', 'Kyi', 'Myint', 'Hla', 'Thu', 'Phyo', 'Pyae', 'Kyaw', 'Aung', 'Wai',
        ];
        $phonePrefixes = ['0945', '0979', '0925', '0997', '0942', '0969', '0977', '0996'];

        // Pre-hash once so bulk seeding 500 users completes in milliseconds
        $passwordHash = Hash::make('password');
        $now = now()->format('Y-m-d H:i:s');
        $needed = self::TARGET_COUNT - $existing;

        $rows = [];
        $outletByEmail = [];
        $seededEmails = [];
        $seq = $maxNumericId + 1;
        $nameIdx = 0;
        $firstCount = count($firstParts);
        $secondCount = count($secondParts);
        $roleCount = count($weightedSchedule);
        $outletCount = count($outlets);

        while (count($rows) < $needed) {
            while (isset($existingUserIds[(string) $seq])) {
                $seq++;
            }
            $userId = (string) $seq;
            $existingUserIds[$userId] = true;

            $emailSeq = $seq;
            do {
                $email = sprintf('staff%06d@retailpos.com', $emailSeq);
                $emailSeq++;
            } while (isset($existingEmails[$email]));
            $existingEmails[$email] = true;

            $phoneOffset = $seq;
            do {
                $prefix = $phonePrefixes[$phoneOffset % count($phonePrefixes)];
                $phone = sprintf('%s%07d', $prefix, 3000000 + (($phoneOffset * 157) % 6999999));
                $phoneOffset++;
            } while (isset($existingPhones[$phone]));
            $existingPhones[$phone] = true;

            $fIdx = $nameIdx % $firstCount;
            $sIdx = intdiv($nameIdx, $firstCount) % $secondCount;
            $tIdx = ($nameIdx + $sIdx) % count($titles);
            $cycle = intdiv($nameIdx, $firstCount * $secondCount);
            $name = $cycle === 0
                ? "{$titles[$tIdx]} {$firstParts[$fIdx]} {$secondParts[$sIdx]}"
                : sprintf('%s %s %s (%s)', $titles[$tIdx], $firstParts[$fIdx], $secondParts[$sIdx], $userId);
            $nameIdx++;

            $roleInfo = $weightedSchedule[count($rows) % $roleCount];
            $outletInfo = $outlets[count($rows) % $outletCount];

            $rows[] = [
                'user_id' => $userId,
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'password' => $passwordHash,
                'role_id' => $roleInfo['id'],
                'role' => $roleInfo['name'],
                'branch' => $outletInfo['name'],
                'avatar' => null,
                'status' => 'Active',
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $outletByEmail[$email] = $outletInfo['id'];
            $seededEmails[] = $email;
            $seq++;
        }

        $this->insertChunks('users', $rows, 50);

        // Attach each newly seeded user to their assigned outlet in outlet_user
        $pivotRows = [];
        foreach (array_chunk($seededEmails, 200) as $emailChunk) {
            $insertedUsers = DB::table('users')
                ->whereIn('email', $emailChunk)
                ->get(['id', 'email']);

            foreach ($insertedUsers as $u) {
                $outletId = $outletByEmail[$u->email] ?? null;
                if ($outletId !== null) {
                    $pivotRows[] = [
                        'user_id' => (int) $u->id,
                        'outlet_id' => (int) $outletId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
        }

        $this->insertChunks('outlet_user', $pivotRows, 50);
    }
}
