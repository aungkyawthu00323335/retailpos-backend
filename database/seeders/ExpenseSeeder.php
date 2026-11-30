<?php

namespace Database\Seeders;

use App\Models\ExpenseCategory;
use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ExpenseSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 15000;
    public const REF_PREFIX = 'EXP_';
    public const START_SEQ = 10001;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('expenses')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        $outlets = $this->ensureEnterpriseOutlets();
        $categories = $this->ensureExpenseCategories();
        $actor = $this->resolveSeedActor();

        $pmRows = DB::table('payment_methods')->where('is_active', 1)->get(['id', 'name']);
        $pmIdByName = [];
        foreach ($pmRows as $pm) {
            $pmIdByName[(string) $pm->name] = (int) $pm->id;
        }

        $outletCount = count($outlets);
        $catCount = count($categories);
        $payTypes = ['Cash', 'KBZPay', 'WavePay', 'Split Payment'];
        $now = now()->format('Y-m-d H:i:s');

        $expenseRows = [];
        $expenseSpecs = [];

        for ($i = 0; $i < self::TARGET_COUNT; $i++) {
            $seq = self::START_SEQ + $i;
            $refNo = self::REF_PREFIX . sprintf('%07d', $seq);
            $txDateTime = $this->spreadDateTime($i, self::TARGET_COUNT, 360);
            $txDate = substr($txDateTime, 0, 10);
            $txTime = substr($txDateTime, 11, 8);

            $outlet = $outlets[$i % $outletCount];
            $cat = $categories[$i % $catCount];

            // Realistic MMK operating expense amounts: 2,000 - 150,000 Ks
            $amount = (float) (2000 + (($i * 1750) % 148000));
            $amount = round($amount / 500) * 500;

            $mod100 = $i % 100;
            if ($mod100 < 78) {
                $paymentStatus = 'Paid';
                $paidAmount = $amount;
            } elseif ($mod100 < 90) {
                $paymentStatus = 'Partial';
                $paidAmount = round($amount * 0.5, 2);
            } else {
                $paymentStatus = 'Unpaid';
                $paidAmount = 0.0;
            }
            $dueAmount = round(max(0.0, $amount - $paidAmount), 2);
            $paymentMethod = $paidAmount <= 0 ? 'Cash' : $payTypes[$i % count($payTypes)];
            $pmId = $paymentMethod === 'Split Payment' ? null : ($pmIdByName[$paymentMethod] ?? null);

            $expenseRows[] = [
                'reference_no' => $refNo,
                'warehouse_name' => $outlet['name'],
                'warehouse_id' => $outlet['id'],
                'expense_category_id' => $cat['id'],
                'expense_category_name' => $cat['name'],
                'title' => sprintf('%s - %s #%05d', $cat['name'], $outlet['name'], $i + 1),
                'amount' => $amount,
                'paid_amount' => $paidAmount,
                'due_amount' => $dueAmount,
                'payment_status' => $paymentStatus,
                'payment_method' => $paymentMethod,
                'payment_method_id' => $pmId,
                'cash_register_id' => null,
                'transfer_id' => null,
                'date' => $txDateTime,
                'details' => "Operating expense voucher {$refNo} for {$cat['name']}",
                'created_by' => $actor['name'],
                'user_id' => $actor['id'],
                'user_name' => $actor['name'],
                'user_role' => $actor['role'],
                'created_at' => $txDateTime,
                'updated_at' => $now,
            ];

            $expenseSpecs[$refNo] = [
                'paid_amount' => $paidAmount,
                'payment_method' => $paymentMethod,
                'date' => $txDate,
                'time' => $txTime,
                'datetime' => $txDateTime,
            ];

            if (count($expenseRows) >= 500) {
                $this->insertChunks('expenses', $expenseRows, 500);
            }
        }
        $this->insertChunks('expenses', $expenseRows, 500);

        // Insert expense_payments for all Paid & Partial expenses
        $dbExpenses = DB::table('expenses')
            ->where('reference_no', 'like', self::REF_PREFIX . '%')
            ->orderBy('id')
            ->get(['id', 'reference_no']);

        $paymentRows = [];
        foreach ($dbExpenses as $de) {
            $ref = (string) $de->reference_no;
            if (!isset($expenseSpecs[$ref])) {
                continue;
            }
            $sp = $expenseSpecs[$ref];
            if ($sp['paid_amount'] <= 0.001) {
                continue;
            }
            $expId = (int) $de->id;

            if ($sp['payment_method'] === 'Split Payment') {
                $leg1 = round($sp['paid_amount'] * 0.6, 2);
                $leg2 = round($sp['paid_amount'] - $leg1, 2);
                $paymentRows[] = [
                    'expense_id' => $expId,
                    'reference_no' => "EPAY-{$ref}-01",
                    'payment_date' => $sp['datetime'],
                    'payment_time' => $sp['time'],
                    'payment_type' => 'Cash',
                    'cash_register_id' => null,
                    'amount' => $leg1,
                    'received_amount' => $leg1,
                    'change_amount' => 0.0,
                    'notes' => 'Split expense payment leg 1',
                    'created_by' => $actor['name'],
                    'user_id' => $actor['id'],
                    'user_name' => $actor['name'],
                    'user_role' => $actor['role'],
                    'created_at' => $sp['datetime'],
                    'updated_at' => $now,
                ];
                $paymentRows[] = [
                    'expense_id' => $expId,
                    'reference_no' => "EPAY-{$ref}-02",
                    'payment_date' => $sp['datetime'],
                    'payment_time' => $sp['time'],
                    'payment_type' => 'KBZPay',
                    'cash_register_id' => null,
                    'amount' => $leg2,
                    'received_amount' => $leg2,
                    'change_amount' => 0.0,
                    'notes' => 'Split expense payment leg 2',
                    'created_by' => $actor['name'],
                    'user_id' => $actor['id'],
                    'user_name' => $actor['name'],
                    'user_role' => $actor['role'],
                    'created_at' => $sp['datetime'],
                    'updated_at' => $now,
                ];
            } else {
                $paymentRows[] = [
                    'expense_id' => $expId,
                    'reference_no' => "EPAY-{$ref}-01",
                    'payment_date' => $sp['datetime'],
                    'payment_time' => $sp['time'],
                    'payment_type' => $sp['payment_method'],
                    'cash_register_id' => null,
                    'amount' => $sp['paid_amount'],
                    'received_amount' => $sp['paid_amount'],
                    'change_amount' => 0.0,
                    'notes' => 'Expense settlement',
                    'created_by' => $actor['name'],
                    'user_id' => $actor['id'],
                    'user_name' => $actor['name'],
                    'user_role' => $actor['role'],
                    'created_at' => $sp['datetime'],
                    'updated_at' => $now,
                ];
            }

            if (count($paymentRows) >= 500) {
                $this->insertChunks('expense_payments', $paymentRows, 500);
            }
        }
        $this->insertChunks('expense_payments', $paymentRows, 500);

        $this->syncReferenceCounter('expense', self::REF_PREFIX, self::START_SEQ + self::TARGET_COUNT - 1);
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private function ensureExpenseCategories(): array
    {
        $names = [
            'Store Rent', 'Electricity & Utilities', 'Staff Salaries & Wages',
            'Logistics & Delivery', 'Packaging Supplies', 'Internet & Telecom',
            'Marketing & Advertising', 'Equipment Maintenance', 'Cleaning & Hygiene',
            'Office Stationery', 'Insurance & Compliance', 'Security Services',
            'Fuel & Transport', 'Bank & Transfer Fees', 'Staff Training',
            'Software Subscriptions', 'Warehouse Handling', 'Permits & Licenses',
            'Store Repairs', 'Miscellaneous Operating',
        ];

        foreach ($names as $idx => $name) {
            ExpenseCategory::firstOrCreate(
                ['name' => $name],
                [
                    'code' => sprintf('EXCAT-%02d', $idx + 1),
                    'description' => "Operating expense category for {$name}",
                    'status' => 'Active',
                ]
            );
        }

        return DB::table('expense_categories')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name])
            ->all();
    }
}
