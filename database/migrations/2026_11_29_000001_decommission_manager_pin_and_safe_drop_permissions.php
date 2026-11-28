<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Decommission legacy Manager PIN setting
        if (Schema::hasTable('settings')) {
            DB::table('settings')->where('key', 'manager_pin')->delete();
        }

        // 2. Strip decommissioned cash_register.safe_drop permission from all stored roles
        if (Schema::hasTable('roles')) {
            $roles = DB::table('roles')->select(['id', 'permissions'])->get();
            foreach ($roles as $role) {
                $decoded = is_string($role->permissions) ? json_decode($role->permissions, true) : null;
                if (!is_array($decoded)) {
                    continue;
                }
                $filtered = array_values(array_filter(
                    $decoded,
                    static fn ($perm) => $perm !== 'cash_register.safe_drop'
                ));
                if (count($filtered) !== count($decoded)) {
                    DB::table('roles')
                        ->where('id', $role->id)
                        ->update(['permissions' => json_encode($filtered)]);
                }
            }
        }
    }

    public function down(): void
    {
        // Irreversible module decommission; historical cash_register_transactions rows remain preserved for audit.
    }
};
