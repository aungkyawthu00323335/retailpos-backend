<?php

namespace Database\Seeders;

use App\Models\Outlet;
use App\Models\Role;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class RoleAndUserSeeder extends Seeder
{
    /**
     * Seed canonical RBAC roles (derived from PermissionCatalog SSOT) and the primary Super Admin user.
     */
    public function run(): void
    {
        $rolePermissions = PermissionCatalog::seededRolePermissions();

        $roleDefinitions = [
            [
                'slug' => 'super_admin',
                'name' => 'Super Admin',
                'description' => 'Full unconstrained access to all retail POS modules, multi-warehouses, finance, and system settings.',
                'color' => '#7C3AED',
                'is_default' => true,
            ],
            [
                'slug' => 'store_manager',
                'name' => 'Store Manager',
                'description' => 'Comprehensive store operations, staff coordination, inventory control, and retail performance analytics.',
                'color' => '#2563EB',
                'is_default' => false,
            ],
            [
                'slug' => 'cashier',
                'name' => 'Cashier',
                'description' => 'Fast front-desk checkout, customer billing, and daily cash drawer reconciliation.',
                'color' => '#059669',
                'is_default' => false,
            ],
            [
                'slug' => 'inventory_clerk',
                'name' => 'Inventory Clerk',
                'description' => 'Stock warehouse control, purchase receiving, batch adjustments, and inventory tracking.',
                'color' => '#D97706',
                'is_default' => false,
            ],
            [
                'slug' => 'accountant',
                'name' => 'Accountant',
                'description' => 'Expense tracking, accounts receivable/payable, taxation reports, and general financial audit.',
                'color' => '#0284C7',
                'is_default' => false,
            ],
        ];

        $superAdmin = null;
        foreach ($roleDefinitions as $def) {
            $role = Role::updateOrCreate(
                ['slug' => $def['slug']],
                [
                    'name' => $def['name'],
                    'description' => $def['description'],
                    'color' => $def['color'],
                    'permissions' => $rolePermissions[$def['slug']] ?? [],
                    'is_default' => $def['is_default'],
                    'status' => 'Active',
                ]
            );
            if ($def['slug'] === 'super_admin') {
                $superAdmin = $role;
            }
        }

        User::where('email', 'admin@infypos.com')->delete();
        $admin = User::updateOrCreate(
            ['email' => 'admin@pos.com'],
            [
                'user_id' => '100001',
                'name' => 'Super Admin',
                'phone' => '+95 9 790 123 456',
                'password' => Hash::make('password'),
                'role_id' => $superAdmin->id,
                'role' => 'Super Admin',
                'branch' => 'defaultwarehouse',
                'avatar' => null,
                'status' => 'Active',
            ]
        );

        $activeOutletIds = Outlet::where('is_active', true)->pluck('id')->toArray();
        $admin->outlets()->sync($activeOutletIds);
    }
}
