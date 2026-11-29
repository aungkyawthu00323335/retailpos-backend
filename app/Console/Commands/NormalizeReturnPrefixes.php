<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Setting;
use App\Models\PurchaseReturn;
use App\Models\SaleReturn;

class NormalizeReturnPrefixes extends Command
{
    protected $signature = 'pos:normalize-returns';
    protected $description = 'Audit-only report of non-standard return reference prefixes (historical voucher reference numbers are immutable)';

    public function handle()
    {
        $prPrefix = Setting::where('key', 'purchase_return_prefix')->value('value') ?: 'PR_';
        $srPrefix = Setting::where('key', 'sale_return_prefix')->value('value') ?: 'SR_';

        // BUG-030: Historical posted voucher reference numbers are immutable accounting audit trail identifiers.
        // Never mutate existing purchase_returns.reference_no or sale_returns.reference_no.
        $prNonStandard = PurchaseReturn::query()
            ->whereNotNull('reference_no')
            ->where('reference_no', '!=', '')
            ->where('reference_no', 'not like', $prPrefix . '%')
            ->count();

        $srNonStandard = SaleReturn::query()
            ->whereNotNull('reference_no')
            ->where('reference_no', '!=', '')
            ->where('reference_no', 'not like', $srPrefix . '%')
            ->count();

        $this->warn('Audit-only mode (BUG-030): Historical voucher reference numbers are immutable and will NOT be modified.');
        $this->info("Non-standard prefixes detected (read-only) — Purchase Returns: {$prNonStandard}, Sale Returns: {$srNonStandard}.");
        $this->info("Configured future prefixes — PR: {$prPrefix}, SR: {$srPrefix}.");
        return Command::SUCCESS;
    }
}
