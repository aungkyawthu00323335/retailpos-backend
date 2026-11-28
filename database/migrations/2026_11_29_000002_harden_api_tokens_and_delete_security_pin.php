<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'api_token')) {
            DB::table('users')
                ->whereNotNull('api_token')
                ->where('api_token', '!=', '')
                ->select(['id', 'api_token'])
                ->orderBy('id')
                ->chunkById(200, function ($rows): void {
                    foreach ($rows as $row) {
                        $raw = (string) $row->api_token;
                        if (!preg_match('/^[0-9a-f]{64}$/i', $raw)) {
                            DB::table('users')
                                ->where('id', $row->id)
                                ->update(['api_token' => hash('sha256', $raw)]);
                        }
                    }
                });
        }

        if (Schema::hasTable('settings')) {
            $pinRow = DB::table('settings')->where('key', 'delete_security_pin')->first();
            if ($pinRow !== null) {
                $val = trim((string) ($pinRow->value ?? ''));
                $isHashed = $val !== '' && (
                    str_starts_with($val, '$2y$')
                    || str_starts_with($val, '$2b$')
                    || str_starts_with($val, '$argon2')
                );
                if ($val !== '' && !$isHashed) {
                    DB::table('settings')
                        ->where('key', 'delete_security_pin')
                        ->update([
                            'value' => Hash::make($val),
                            'updated_at' => now(),
                        ]);
                }
            }
        }
    }

    public function down(): void
    {
        // One-way cryptographic hashes cannot be reversed.
    }
};
