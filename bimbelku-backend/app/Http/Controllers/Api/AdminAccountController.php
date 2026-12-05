<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminActivityLogService;
use App\Support\AdminPermissionCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminAccountController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizePrimary($request);

        return response()->json(User::query()
            ->where('role', 'admin')
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'role', 'status', 'admin_permissions', 'created_at'])
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'status' => $user->status,
                'is_primary' => $user->isPrimaryAdmin(),
                'is_primary_admin' => $user->isPrimaryAdmin(),
                'admin_permissions' => $user->effectiveAdminPermissions(),
                'created_at' => $user->created_at?->toIso8601String(),
            ]));
    }

    public function permissionCatalog(Request $request)
    {
        $this->authorizePrimary($request);

        return response()->json(['groups' => AdminPermissionCatalog::groups()]);
    }

    public function store(Request $request, AdminActivityLogService $activity)
    {
        $this->authorizePrimary($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:12', 'max:255'],
            'admin_permissions' => ['sometimes', 'array'],
            'admin_permissions.*' => ['required', 'string', Rule::in(AdminPermissionCatalog::allCodes())],
            'super_admin_password' => ['required', 'string'],
        ], [
            'email.unique' => 'Email ini sudah dipakai akun lain. Gunakan email admin yang berbeda.',
        ]);
        $this->verifyPassword($request, $validated['super_admin_password']);

        $admin = User::create([
            'name' => trim($validated['name']),
            'email' => mb_strtolower(trim($validated['email'])),
            'password' => Hash::make($validated['password']),
            'has_password' => true,
            'role' => 'admin',
            'admin_type' => 'standard_admin',
            'admin_permissions' => array_values(array_unique($validated['admin_permissions'] ?? [])),
            'admin_permissions_updated_by' => $request->user()->id,
            'admin_permissions_updated_at' => now(),
            'status' => 'active',
        ]);
        $request->attributes->set('admin_audit_target_override', $admin);
        $activity->record($request, $request->user(), 'admins', 'account.created', 'Membuat akun admin '.$admin->name.'.', 'User', $admin->id, [
            'email' => $admin->email,
            'status' => $admin->status,
            'admin_permissions' => $admin->effectiveAdminPermissions(),
        ]);

        return response()->json([
            'message' => 'Akun admin berhasil dibuat.',
            'data' => [...$admin->only(['id', 'name', 'email', 'status']), 'admin_permissions' => $admin->effectiveAdminPermissions()],
        ], 201);
    }

    public function update(Request $request, User $admin, AdminActivityLogService $activity)
    {
        $this->authorizePrimary($request);
        abort_unless($admin->role === 'admin', 404);
        $this->abortIfProtectedAdmin($request, $admin);
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($admin->id)],
            'password' => ['nullable', 'string', 'min:12', 'max:255'],
            'admin_permissions' => ['sometimes', 'array'],
            'admin_permissions.*' => ['required', 'string', Rule::in(AdminPermissionCatalog::allCodes())],
            'super_admin_password' => ['required', 'string'],
        ], [
            'email.unique' => 'Email ini sudah dipakai akun lain. Gunakan email admin yang berbeda.',
        ]);
        $this->verifyPassword($request, $validated['super_admin_password']);

        $before = [
            'name' => $admin->name,
            'email' => $admin->email,
            'admin_permissions' => $admin->effectiveAdminPermissions(),
        ];
        $changes = [
            'name' => trim($validated['name']),
            'email' => mb_strtolower(trim($validated['email'])),
        ];
        if (! $admin->isPrimaryAdmin() && array_key_exists('admin_permissions', $validated)) {
            $changes['admin_permissions'] = array_values(array_unique($validated['admin_permissions']));
            $changes['admin_permissions_updated_by'] = $request->user()->id;
            $changes['admin_permissions_updated_at'] = now();
            $changes['admin_type'] = 'standard_admin';
        } elseif ($admin->isPrimaryAdmin()) {
            // Defense in depth: retain full access if the configured primary
            // admin is submitted with a restricted list.
            $changes['admin_permissions'] = null;
        }
        if (! empty($validated['password'])) {
            $changes['password'] = Hash::make($validated['password']);
            $changes['has_password'] = true;
            $changes['password_updated_at'] = now();
        }
        $admin->forceFill($changes)->save();
        if (! empty($validated['password'])) {
            $admin->tokens()->delete();
        }
        $updated = $admin->fresh();
        $after = [
            'name' => $updated->name,
            'email' => $updated->email,
            'admin_permissions' => $updated->effectiveAdminPermissions(),
        ];
        $activity->record($request, $request->user(), 'admins', 'account.updated', 'Memperbarui akun admin '.$updated->name.'.', 'User', $updated->id, [
            'before' => $before,
            'after' => $after,
            'password_changed' => ! empty($validated['password']),
        ]);
        if ($before['admin_permissions'] !== $after['admin_permissions']) {
            $activity->record($request, $request->user(), 'admins', 'permissions.updated', 'Memperbarui izin akses admin '.$updated->name.'.', 'User', $updated->id, [
                'before' => ['admin_permissions' => $before['admin_permissions']],
                'after' => ['admin_permissions' => $after['admin_permissions']],
            ]);
        }

        return response()->json([
            'message' => 'Akun admin berhasil diperbarui.',
            'data' => [...$admin->fresh()->only(['id', 'name', 'email', 'status']), 'admin_permissions' => $admin->fresh()->effectiveAdminPermissions()],
        ]);
    }

    public function destroy(Request $request, User $admin, AdminActivityLogService $activity)
    {
        $this->authorizePrimary($request);
        abort_unless($admin->role === 'admin', 404);
        $this->abortIfProtectedAdmin($request, $admin);
        $validated = $request->validate(['super_admin_password' => ['required', 'string']]);
        $this->verifyPassword($request, $validated['super_admin_password']);

        $adminId = $admin->id;
        $deletedName = $admin->name;
        $admin->tokens()->delete();
        $admin->forceFill([
            'name' => 'Admin dihapus',
            'email' => 'deleted-admin-'.$adminId.'-'.now()->format('YmdHis').'@invalid.local',
            'password' => Hash::make(Str::random(64)),
            'status' => 'banned',
        ])->save();
        $admin->delete();
        $activity->record($request, $request->user(), 'admins', 'account.deleted', 'Menghapus akun admin '.$deletedName.'.', 'User', $adminId, ['status' => 'deleted']);

        return response()->json(['message' => 'Akun admin berhasil dihapus.']);
    }

    public function updateStatus(Request $request, User $admin, AdminActivityLogService $activity)
    {
        $this->authorizePrimary($request);
        abort_unless($admin->role === 'admin', 404);
        $this->abortIfProtectedAdmin($request, $admin);
        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'banned'])],
            'super_admin_password' => ['required', 'string'],
        ]);
        $this->verifyPassword($request, $validated['super_admin_password']);

        $beforeStatus = $admin->status;
        $admin->update(['status' => $validated['status']]);
        if ($validated['status'] === 'banned') {
            $admin->tokens()->delete();
        }
        $activity->record($request, $request->user(), 'admins', 'account.status_changed', 'Mengubah status admin '.$admin->name.' dari '.$beforeStatus.' menjadi '.$validated['status'].'.', 'User', $admin->id, [
            'before' => ['status' => $beforeStatus],
            'after' => ['status' => $validated['status']],
        ]);

        return response()->json(['message' => 'Status admin berhasil diperbarui.']);
    }

    private function authorizePrimary(Request $request): void
    {
        abort_unless($request->user()?->isPrimaryAdmin(), 403, 'Hanya admin utama yang dapat mengelola akun admin.');
    }

    private function abortIfProtectedAdmin(Request $request, User $admin): void
    {
        abort_if(
            $admin->isPrimaryAdmin() || (int) $request->user()->id === (int) $admin->id,
            422,
            'Akun Admin Utama tidak dapat diubah, dinonaktifkan, atau dihapus melalui daftar admin.'
        );
    }

    private function verifyPassword(Request $request, string $password): void
    {
        abort_unless(Hash::check($password, $request->user()->password), 422, 'Kata sandi admin utama tidak sesuai.');
    }
}
