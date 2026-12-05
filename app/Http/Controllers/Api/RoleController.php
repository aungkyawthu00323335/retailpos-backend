<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ValidatesUniqueMasterName;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RoleController extends Controller
{
    use ValidatesUniqueMasterName;

    private const ALLOWED_SORTS = ['id', 'name', 'status', 'created_at'];
    private const NO_STORE_HEADER = 'no-store, no-cache, must-revalidate, private';

    private function secureJson(array $payload, int $status = 200): JsonResponse
    {
        return response()
            ->json($payload, $status)
            ->header('Cache-Control', self::NO_STORE_HEADER);
    }

    private function isSuperAdminRole(Role $role): bool
    {
        return strtolower(trim((string) $role->slug)) === 'super_admin'
            || strtolower(trim((string) $role->name)) === 'super admin';
    }

    private function isSuperAdminName(string $name): bool
    {
        $norm = strtolower(preg_replace('/[\s_-]+/', ' ', trim($name)) ?? '');
        return $norm === 'super admin' || $norm === 'superadmin';
    }

    /**
     * Ensure a non-SuperAdmin caller holds every permission currently assigned to a target role
     * before allowing modification or deletion (prevents peer/superior role tampering).
     */
    private function callerDominatesRole(User $caller, Role $role): bool
    {
        if ($caller->isSuperAdmin()) {
            return true;
        }
        if ($this->isSuperAdminRole($role)) {
            return false;
        }

        $rolePerms = is_array($role->permissions) ? $role->permissions : [];
        foreach ($rolePerms as $perm) {
            $permStr = trim((string) $perm);
            if ($permStr === '') {
                continue;
            }
            if (PermissionCatalog::isWildcard($permStr) || !$caller->hasPermission($permStr)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Display a listing of roles with user counts.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Role::withCount('users');

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status') && $request->input('status') !== 'All') {
            $query->where('status', $request->input('status'));
        }

        $sortBy = (string) $request->input('sort_by', 'id');
        if (!in_array($sortBy, self::ALLOWED_SORTS, true)) {
            $sortBy = 'id';
        }
        $defaultOrder = $sortBy === 'id' ? 'desc' : 'asc';
        $sortOrder = strtolower((string) $request->input('sort_order', $defaultOrder)) === 'desc' ? 'desc' : 'asc';

        $query->orderBy($sortBy, $sortOrder);
        if ($sortBy !== 'id') {
            $query->orderBy('id', 'desc');
        }

        $roles = $query->get();

        return $this->secureJson([
            'status' => 'success',
            'total' => $roles->count(),
            'summary' => [
                'total_roles' => $roles->count(),
                'active_roles' => $roles->filter(fn (Role $r) => $r->isActive())->count(),
            ],
            'data' => $roles,
        ]);
    }

    /**
     * Get the canonical permission catalog structured module-by-module (plus flat backward-compatible data).
     */
    public function getAvailablePermissions(Request $request): JsonResponse
    {
        $caller = User::resolveFromRequest($request);
        $modules = PermissionCatalog::modules();
        $flat = PermissionCatalog::flatCatalog();

        return $this->secureJson([
            'status' => 'success',
            'data' => $flat,
            'modules' => $modules,
            'meta' => [
                'module_count' => count($modules),
                'screen_count' => count($flat),
                'total_actions' => count(PermissionCatalog::allCanonicalKeys()),
                'caller_is_super_admin' => (bool) ($caller?->isSuperAdmin() ?? false),
            ],
        ]);
    }

    /**
     * Backward-compatible static accessor delegating to the PermissionCatalog SSOT.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getPermissionCatalog(): array
    {
        return PermissionCatalog::flatCatalog();
    }

    /**
     * Store a newly created role with strict catalog whitelist & anti-escalation enforcement.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'color' => ['nullable', 'string', 'max:20', 'regex:/^#?[0-9A-Fa-f]{3,8}$/'],
            'permissions' => 'nullable|array|max:300',
            'permissions.*' => 'string|max:80',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        $caller = User::resolveFromRequest($request);
        $isCallerSuper = (bool) ($caller?->isSuperAdmin() ?? false);

        if ($caller && !$isCallerSuper && !$caller->hasPermission('roles.create')) {
            return $this->secureJson([
                'status' => 'error',
                'message' => 'Unauthorized. You do not have permission to create roles.',
            ], 403);
        }

        $cleanName = $this->normalizeMasterName($validated['name']);
        $validated['name'] = $cleanName;

        if ($this->isSuperAdminName($cleanName) && !$isCallerSuper) {
            Log::warning('RBAC blocked Super Admin role spoofing attempt on store', [
                'actor_id' => $caller?->id,
                'ip' => $request->ip(),
                'attempted_name' => $cleanName,
            ]);
            return $this->secureJson([
                'status' => 'error',
                'message' => 'Unauthorized. Cannot create role with name Super Admin.',
            ], 403);
        }

        $dup = $this->ensureUniqueMasterName('roles', $cleanName, 'Role');
        if ($dup) {
            return $dup->header('Cache-Control', self::NO_STORE_HEADER);
        }

        $normalizedPermissions = [];
        if (isset($validated['permissions']) && is_array($validated['permissions'])) {
            $check = PermissionCatalog::validateAndNormalize($validated['permissions'], $isCallerSuper);

            if (!empty($check['wildcards'])) {
                Log::warning('RBAC blocked wildcard permission injection on role store', [
                    'actor_id' => $caller?->id,
                    'ip' => $request->ip(),
                    'wildcards' => $check['wildcards'],
                ]);
                return $this->secureJson([
                    'status' => 'error',
                    'message' => 'Unauthorized. Only Super Admin can create roles with wildcard permissions.',
                ], 403);
            }

            if (!empty($check['invalid'])) {
                Log::warning('RBAC rejected unknown permission keys on role store', [
                    'actor_id' => $caller?->id,
                    'ip' => $request->ip(),
                    'invalid_permissions' => $check['invalid'],
                ]);
                return $this->secureJson([
                    'status' => 'error',
                    'code' => 'INVALID_PERMISSION',
                    'message' => 'Invalid or unrecognized permission key(s): ' . implode(', ', $check['invalid']),
                    'invalid_permissions' => $check['invalid'],
                ], 422);
            }

            $normalizedPermissions = $check['normalized'];

            // Privilege escalation prevention: non-SuperAdmin cannot grant unpossessed permissions
            if ($caller && !$isCallerSuper) {
                foreach ($normalizedPermissions as $perm) {
                    if (!$caller->hasPermission($perm)) {
                        Log::warning('RBAC blocked privilege escalation on role store', [
                            'actor_id' => $caller->id,
                            'ip' => $request->ip(),
                            'permission' => $perm,
                        ]);
                        return $this->secureJson([
                            'status' => 'error',
                            'message' => "Unauthorized. You cannot grant permission '{$perm}' which you do not possess.",
                        ], 403);
                    }
                }
            }
        }

        $slug = Str::slug($validated['name'], '_');
        if ($slug === '') {
            $slug = 'custom_role';
        }
        $originalSlug = $slug;
        $counter = 1;
        while (Role::where('slug', $slug)->exists()) {
            $slug = "{$originalSlug}_{$counter}";
            $counter++;
        }

        $role = Role::create([
            'name' => $validated['name'],
            'slug' => $slug,
            'description' => $validated['description'] ?? null,
            'color' => $validated['color'] ?? '#2563EB',
            'permissions' => $normalizedPermissions,
            'is_default' => false,
            'status' => $validated['status'] ?? 'Active',
        ]);

        Log::info('RBAC role created', [
            'actor_id' => $caller?->id,
            'ip' => $request->ip(),
            'role_id' => $role->id,
            'role_name' => $role->name,
            'permission_count' => count($normalizedPermissions),
        ]);

        return $this->secureJson([
            'status' => 'success',
            'message' => 'Role created successfully',
            'data' => $role->loadCount('users'),
        ], 201);
    }

    /**
     * Display the specified role without leaking staff PII to callers lacking `users.view`.
     */
    public function show(Request $request, $id): JsonResponse
    {
        $caller = User::resolveFromRequest($request);
        $canViewUsers = $caller && ($caller->isSuperAdmin() || $caller->hasPermission('users.view'));

        $query = Role::withCount('users');
        if ($canViewUsers) {
            $query->with([
                'users' => static function ($q) {
                    $q->select(['id', 'user_id', 'name', 'email', 'role', 'role_id', 'branch', 'status'])
                        ->with('roleModel:id,slug');
                },
            ]);
        }

        $role = $query->find($id);

        if (!$role) {
            return $this->secureJson([
                'status' => 'error',
                'message' => 'Role not found',
            ], 404);
        }

        if (!$canViewUsers) {
            $role->setRelation('users', collect());
        }

        return $this->secureJson([
            'status' => 'success',
            'data' => $role,
        ]);
    }

    /**
     * Update the specified role with strict whitelist, non-escalation & self-lockout protection.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $role = Role::find($id);

        if (!$role) {
            return $this->secureJson([
                'status' => 'error',
                'message' => 'Role not found',
            ], 404);
        }

        $caller = User::resolveFromRequest($request);
        $isCallerSuper = (bool) ($caller?->isSuperAdmin() ?? false);

        if ($caller && !$isCallerSuper && !$caller->hasPermission('roles.update')) {
            return $this->secureJson([
                'status' => 'error',
                'message' => 'Unauthorized. You do not have permission to update roles.',
            ], 403);
        }

        // SEC-03: Prevent non-SuperAdmin from editing Super Admin role
        $isSuperRole = $this->isSuperAdminRole($role);
        if ($isSuperRole && !$isCallerSuper) {
            Log::warning('RBAC blocked non-SuperAdmin edit of Super Admin role', [
                'actor_id' => $caller?->id,
                'ip' => $request->ip(),
                'role_id' => $role->id,
            ]);
            return $this->secureJson([
                'status' => 'error',
                'message' => 'Unauthorized. Super Admin role cannot be modified by non-super-admin users.',
            ], 403);
        }

        // Non-SuperAdmin cannot modify system default roles or roles holding permissions they lack
        if ($caller && !$isCallerSuper && ($role->is_default || !$this->callerDominatesRole($caller, $role))) {
            Log::warning('RBAC blocked tampering with higher/system role', [
                'actor_id' => $caller->id,
                'ip' => $request->ip(),
                'role_id' => $role->id,
                'role_name' => $role->name,
            ]);
            return $this->secureJson([
                'status' => 'error',
                'message' => 'Unauthorized. You cannot modify a system role or a role holding permissions you do not possess.',
            ], 403);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'color' => ['nullable', 'string', 'max:20', 'regex:/^#?[0-9A-Fa-f]{3,8}$/'],
            'permissions' => 'nullable|array|max:300',
            'permissions.*' => 'string|max:80',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if ($isSuperRole && isset($validated['status']) && strcasecmp(trim((string) $validated['status']), 'active') !== 0) {
            return $this->secureJson([
                'status' => 'error',
                'message' => 'Super Admin role cannot be deactivated.',
            ], 422);
        }

        // Prevent accidental self-lockout by deactivating caller's own currently assigned role
        if (
            $caller
            && $caller->role_id !== null
            && (int) $caller->role_id === (int) $role->id
            && isset($validated['status'])
            && strcasecmp(trim((string) $validated['status']), 'active') !== 0
        ) {
            return $this->secureJson([
                'status' => 'error',
                'message' => 'Cannot deactivate your own currently assigned role.',
            ], 422);
        }

        if (isset($validated['name'])) {
            $validated['name'] = $this->normalizeMasterName($validated['name']);

            if ($isSuperRole && !$this->isSuperAdminName($validated['name'])) {
                return $this->secureJson([
                    'status' => 'error',
                    'message' => 'Super Admin role cannot be renamed.',
                ], 422);
            }

            if ($this->isSuperAdminName($validated['name']) && !$isCallerSuper) {
                Log::warning('RBAC blocked renaming role to Super Admin', [
                    'actor_id' => $caller?->id,
                    'ip' => $request->ip(),
                    'role_id' => $role->id,
                ]);
                return $this->secureJson([
                    'status' => 'error',
                    'message' => 'Unauthorized. Cannot rename a role to Super Admin.',
                ], 403);
            }

            $dup = $this->ensureUniqueMasterName('roles', $validated['name'], 'Role', (int) $role->id);
            if ($dup) {
                return $dup->header('Cache-Control', self::NO_STORE_HEADER);
            }
        }

        if (array_key_exists('permissions', $validated) && is_array($validated['permissions'])) {
            $check = PermissionCatalog::validateAndNormalize($validated['permissions'], $isCallerSuper);

            if (!empty($check['wildcards'])) {
                Log::warning('RBAC blocked wildcard permission injection on role update', [
                    'actor_id' => $caller?->id,
                    'ip' => $request->ip(),
                    'role_id' => $role->id,
                    'wildcards' => $check['wildcards'],
                ]);
                return $this->secureJson([
                    'status' => 'error',
                    'message' => 'Unauthorized. Only Super Admin can assign wildcard permissions.',
                ], 403);
            }

            if (!empty($check['invalid'])) {
                Log::warning('RBAC rejected unknown permission keys on role update', [
                    'actor_id' => $caller?->id,
                    'ip' => $request->ip(),
                    'role_id' => $role->id,
                    'invalid_permissions' => $check['invalid'],
                ]);
                return $this->secureJson([
                    'status' => 'error',
                    'code' => 'INVALID_PERMISSION',
                    'message' => 'Invalid or unrecognized permission key(s): ' . implode(', ', $check['invalid']),
                    'invalid_permissions' => $check['invalid'],
                ], 422);
            }

            $normalizedPermissions = $check['normalized'];

            if ($caller && !$isCallerSuper) {
                foreach ($normalizedPermissions as $perm) {
                    if (!$caller->hasPermission($perm)) {
                        Log::warning('RBAC blocked privilege escalation on role update', [
                            'actor_id' => $caller->id,
                            'ip' => $request->ip(),
                            'role_id' => $role->id,
                            'permission' => $perm,
                        ]);
                        return $this->secureJson([
                            'status' => 'error',
                            'message' => "Unauthorized. You cannot grant permission '{$perm}' which you do not possess.",
                        ], 403);
                    }
                }
            }

            // Preserve Super Admin full wildcard if Super Admin updates the Super Admin role with full catalog
            if ($isSuperRole && count($normalizedPermissions) >= count(PermissionCatalog::allCanonicalKeys())) {
                $normalizedPermissions = ['*'];
            }

            $validated['permissions'] = $normalizedPermissions;
        }

        $previousPermissions = is_array($role->permissions) ? $role->permissions : [];

        DB::transaction(function () use ($role, $validated) {
            $oldName = $role->name;
            $role->update($validated);

            if ($oldName !== $role->name) {
                User::where('role_id', $role->id)->update(['role' => $role->name]);
            }

            if (isset($validated['status']) && strcasecmp(trim((string) $validated['status']), 'active') !== 0) {
                User::where('role_id', $role->id)->update([
                    'api_token' => null,
                    'api_token_created_at' => null,
                ]);
            }
        });

        $currentPermissions = is_array($role->permissions) ? $role->permissions : [];
        Log::info('RBAC role updated', [
            'actor_id' => $caller?->id,
            'ip' => $request->ip(),
            'role_id' => $role->id,
            'role_name' => $role->name,
            'added_count' => count(array_diff($currentPermissions, $previousPermissions)),
            'removed_count' => count(array_diff($previousPermissions, $currentPermissions)),
            'status' => $role->status,
        ]);

        return $this->secureJson([
            'status' => 'success',
            'message' => 'Role updated successfully',
            'data' => $role->loadCount('users'),
        ]);
    }

    /**
     * Remove the specified role.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $role = Role::withCount('users')->find($id);

        if (!$role) {
            return $this->secureJson([
                'status' => 'error',
                'message' => 'Role not found',
            ], 404);
        }

        $caller = User::resolveFromRequest($request);
        $isCallerSuper = (bool) ($caller?->isSuperAdmin() ?? false);

        if ($caller && !$isCallerSuper && !$caller->hasPermission('roles.delete')) {
            return $this->secureJson([
                'status' => 'error',
                'message' => 'Unauthorized. You do not have permission to delete roles.',
            ], 403);
        }

        if ($this->isSuperAdminRole($role)) {
            return $this->secureJson([
                'status' => 'error',
                'message' => 'Unauthorized. Super Admin role cannot be deleted.',
            ], 403);
        }

        if ($role->is_default) {
            return $this->secureJson([
                'status' => 'error',
                'message' => 'System default role cannot be deleted',
            ], 422);
        }

        if ($caller && !$isCallerSuper && !$this->callerDominatesRole($caller, $role)) {
            Log::warning('RBAC blocked non-SuperAdmin deletion of superior role', [
                'actor_id' => $caller->id,
                'ip' => $request->ip(),
                'role_id' => $role->id,
                'role_name' => $role->name,
            ]);
            return $this->secureJson([
                'status' => 'error',
                'message' => 'Unauthorized. You cannot delete a role holding permissions you do not possess.',
            ], 403);
        }

        $assignedCount = (int) ($role->users_count ?? $role->users()->count());
        if ($assignedCount > 0) {
            return $this->secureJson([
                'status' => 'error',
                'message' => "Cannot delete role '{$role->name}' because {$assignedCount} user(s) are currently assigned to it. Please reassign them first.",
            ], 422);
        }

        $roleName = $role->name;
        $roleId = $role->id;
        $role->delete();

        Log::info('RBAC role deleted', [
            'actor_id' => $caller?->id,
            'ip' => $request->ip(),
            'role_id' => $roleId,
            'role_name' => $roleName,
        ]);

        return $this->secureJson([
            'status' => 'success',
            'message' => 'Role deleted successfully',
        ]);
    }
}
