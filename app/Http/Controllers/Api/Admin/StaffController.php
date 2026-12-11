<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Admin\StaffIndexRequest;
use App\Http\Resources\Admin\AdminStaffResource;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PermissionInheritanceService;
use App\Services\Webhooks\WebhookDispatcherService;
use App\Support\Business\BusinessModuleResolver;
use App\Support\Query\ApiQueryBuilder;
use App\Support\Business\PlanCapabilityResolver;
use App\Rules\AustralianMobile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

class StaffController extends Controller
{
    public function __construct(
        private readonly BusinessModuleResolver $moduleResolver,
        private readonly NotificationService $notificationService,
        private readonly WebhookDispatcherService $webhookDispatcher,
        private readonly PermissionInheritanceService $permissionInheritance,
        private readonly PlanCapabilityResolver $planCapabilities
    )
    {
    }

    public function index(StaffIndexRequest $request): JsonResponse
    {
        $organizationId = $request->user()?->organization_id;

        if (!$organizationId) {
            return response()->json([
                'success' => false,
                'message' => 'Admin account is not assigned to an organization.',
            ], 403);
        }

        $query = User::query()
            ->with('roles')
            ->where('organization_id', $organizationId)
            ->whereHas('roles', static function ($roleQuery): void {
                $roleQuery->where('roles.name', 'admin_staff');
            });

        ApiQueryBuilder::applySearch($query, $request->string('search')->toString(), ['name', 'email']);
        $filters = $request->filters();
        $roles = collect(explode(',', (string) ($filters['roles'] ?? '')))
            ->map(fn (string $role): string => trim($role))
            ->filter()
            ->intersect(['admin_staff'])
            ->values()
            ->all();
        if ($roles !== []) {
            $query->whereHas('roles', static fn ($roleQuery) => $roleQuery->whereIn('roles.name', $roles));
        }
        if (!empty($filters['created_at'])) {
            ApiQueryBuilder::applyDateRangeFilter($query, 'created_at', $filters['created_at']);
        }
        // The shared React table sends `per_page`; older admin endpoints used
        // `items_per_page`. Accept both so the returned rows and pagination
        // metadata always describe the same page.
        $requestedPerPage = $request->integer('per_page') ?: $request->integer('items_per_page');
        ApiQueryBuilder::applySort(
            $query,
            $request->sort(),
            $request->direction(),
            $request->allowedSorts(),
            'created_at'
        );
        $staff = $query->orderByDesc('id')
            ->paginate(ApiQueryBuilder::normalizePerPage($requestedPerPage, 10, 100));

        return $this->paginated(
            AdminStaffResource::collection($staff)->resolve(),
            $staff,
            'Staff members retrieved successfully.'
        );
    }

    public function defaults(Request $request): JsonResponse
    {
        $role = Role::query()->where('name', 'admin_staff')->with('permissions')->first();

        $permissions = $role?->permissions
            ->reject(fn (Permission $permission): bool => in_array($permission->name, [
                'property.approve',
                'property.reject',
                'property.publish',
                'property.archive',
                'property.verify_location',
                'property.unverify_location',
            ], true))
            ->pluck('name')
            ->values()
            ->all() ?? [];

        return $this->success([
            'role' => 'admin_staff',
            'permissions' => $permissions,
        ], 'Staff role defaults retrieved successfully.');
    }

    public function show(Request $request, User $user): JsonResponse
    {
        abort_unless($this->isInAdminOrganization($request, $user), 403);
        abort_unless($user->hasRole('admin_staff'), 404);

        return $this->success(
            new AdminStaffResource($user->loadMissing('roles')),
            'Staff member retrieved successfully.'
        );
    }

    public function store(Request $request): JsonResponse
    {
        $organizationId = $request->user()?->organization_id;

        if (!$organizationId) {
            return response()->json([
                'success' => false,
                'message' => 'Admin account is not assigned to an organization.',
            ], 403);
        }


        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'mobile_number' => ['nullable', 'string', 'max:30', new AustralianMobile, 'unique:users,mobile_number'],
            'display_name' => ['nullable', 'string', 'max:120'],
            'password' => ['required', Password::min(8)->mixedCase()->numbers()->symbols()],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
        ]);

        $staff = DB::transaction(function () use ($validated, $organizationId, $request): User {
            $organization = \App\Models\Organization::query()->with(['plan', 'currentSubscription'])->lockForUpdate()->findOrFail($organizationId);
            $request->user()->setRelation('organization', $organization);
            $entitlements = $this->planCapabilities->resolved($request->user());
            if (!$entitlements['active']) {
                throw new HttpResponseException(response()->json(['success' => false, 'code' => 'SUBSCRIPTION_REQUIRED', 'message' => 'An active subscription is required.'], 402));
            }
            $staffLimit = $entitlements['limits']['staff_members'] ?? 0;
            $staffCount = User::query()
                ->where('organization_id', $organizationId)
                ->whereHas('roles', static fn ($roleQuery) => $roleQuery->where('roles.name', 'admin_staff'))
                ->count();
            if ($staffLimit !== null && $staffCount >= (int) $staffLimit) {
                throw new HttpResponseException(response()->json(['success' => false, 'code' => 'PLAN_STAFF_LIMIT_REACHED', 'message' => sprintf('Your %s plan allows up to %d staff members. Upgrade your plan to add more staff.', $entitlements['plan']['name'] ?? 'current', $staffLimit)], 422));
            }

            $staff = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password_hash' => $validated['password'],
                'mobile_number' => $validated['mobile_number'] ?? null,
                'display_name' => $validated['display_name'] ?? null,
                'organization_id' => $organizationId,
                'id_verified' => false,
            ]);

            $role = Role::query()->firstOrCreate(
                ['name' => 'admin_staff'],
                ['scope' => 'tenant', 'is_system' => true]
            );

            $staff->roles()->syncWithoutDetaching([
                $role->id => [
                    'id' => (string) str()->uuid(),
                    'organization_id' => $organizationId,
                ],
            ]);

            if (array_key_exists('permissions', $validated)) {
                $this->syncDirectPermissions($staff, $validated['permissions']);
            } else {
                $this->permissionInheritance->applyDefaults($staff);
            }

            return $staff->load('roles');
        });

        $this->notificationService->notifyAdminsForOrganisation(
            $organizationId,
            $this->notificationService->buildPayload(
                'user_invited',
                'User invited',
                sprintf('Staff member "%s" has been invited.', $staff->name),
                User::class,
                $staff->id,
                '/admin/users',
                'normal',
                $request->user()?->id,
                $organizationId
            ),
            'User invited',
            'View users'
        );

        $this->webhookDispatcher->dispatch(
            'user.created',
            [
                'user_id' => $staff->id,
                'email' => $staff->email,
                'name' => $staff->name,
                'role' => 'admin_staff',
            ],
            $staff->organization,
            $request->user(),
            sprintf('user.created:%s', $staff->id)
        );

        return $this->created(
            new AdminStaffResource($staff),
            'Staff member created successfully.'
        );
    }

    public function update(Request $request, User $user): JsonResponse
    {
        abort_unless($this->isInAdminOrganization($request, $user), 403);
        abort_unless($user->hasRole('admin_staff'), 404);

        $organizationId = $request->user()?->organization_id;

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'email' => ['sometimes', 'email', 'max:150', 'unique:users,email,' . $user->id],
            'mobile_number' => ['nullable', 'string', 'max:30', new AustralianMobile, 'unique:users,mobile_number,' . $user->id],
            'display_name' => ['nullable', 'string', 'max:120'],
            'password' => ['nullable', Password::min(8)->mixedCase()->numbers()->symbols()],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
        ]);

        if (!empty($validated['password'])) {
            $validated['password_hash'] = $validated['password'];
        }

        $permissionNames = array_key_exists('permissions', $validated)
            ? $validated['permissions']
            : null;

        unset($validated['password'], $validated['permissions']);

        $user->fill($validated);
        $user->organization_id = $organizationId;
        $user->save();

        if ($permissionNames !== null) {
            $this->syncDirectPermissions($user, $permissionNames);
        }

        $this->notificationService->notifyAdminsForOrganisation(
            $organizationId,
            $this->notificationService->buildPayload(
                'user_role_changed',
                'User updated',
                sprintf('Staff member "%s" was updated.', $user->name),
                User::class,
                $user->id,
                '/admin/users',
                'normal',
                $request->user()?->id,
                $organizationId
            ),
            'User updated',
            'View users'
        );

        $this->webhookDispatcher->dispatch(
            'user.updated',
            [
                'user_id' => $user->id,
                'email' => $user->email,
                'name' => $user->name,
                'role' => 'admin_staff',
            ],
            $user->organization,
            $request->user(),
            sprintf('user.updated:%s', $user->id)
        );

        return $this->success(
            new AdminStaffResource($user->fresh('roles')),
            'Staff member updated successfully.'
        );
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        abort_if($user->is($request->user()), 422, 'You cannot delete the account you are currently using.');
        abort_if($user->hasRole('admin'), 422, 'Admin accounts cannot be deleted here. Please contact Briksy Support to close the account.');
        abort_unless($this->isInAdminOrganization($request, $user), 403);
        abort_unless($user->hasRole('admin_staff'), 404);

        $user->delete();

        $this->webhookDispatcher->dispatch(
            'user.deleted',
            [
                'user_id' => $user->id,
                'email' => $user->email,
                'name' => $user->name,
                'role' => 'admin_staff',
            ],
            $request->user()?->organization,
            $request->user(),
            sprintf('user.deleted:%s', $user->id)
        );

        return $this->success([], 'Staff member deleted successfully.');
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['required', 'uuid'],
        ]);
        $organizationId = $request->user()?->organization_id;
        if (in_array($request->user()?->id, $validated['ids'], true)) {
            return response()->json([
                'success' => false,
                'code' => 'CURRENT_USER_CANNOT_BE_DELETED',
                'message' => 'You cannot delete the account you are currently using.',
            ], 422);
        }
        $protectedAdminSelected = User::query()
            ->whereIn('id', $validated['ids'])
            ->whereHas('roles', static fn ($roleQuery) => $roleQuery->where('roles.name', 'admin'))
            ->exists();
        if ($protectedAdminSelected) {
            return response()->json([
                'success' => false,
                'code' => 'ADMIN_ACCOUNT_CANNOT_BE_DELETED',
                'message' => 'Admin accounts cannot be deleted here. Please contact Briksy Support to close the account.',
            ], 422);
        }
        $staffMembers = User::query()
            ->whereIn('id', $validated['ids'])
            ->where('organization_id', $organizationId)
            ->whereHas('roles', static fn ($roleQuery) => $roleQuery->where('roles.name', 'admin_staff'))
            ->get();

        foreach ($staffMembers as $staff) {
            $staff->delete();
            $this->webhookDispatcher->dispatch(
                'user.deleted',
                ['user_id' => $staff->id, 'email' => $staff->email, 'name' => $staff->name, 'role' => 'admin_staff'],
                $request->user()?->organization,
                $request->user(),
                sprintf('user.deleted:%s', $staff->id)
            );
        }

        return $this->success(['deleted' => $staffMembers->count()], 'Selected staff members deleted successfully.');
    }

    private function isInAdminOrganization(Request $request, User $user): bool
    {
        $organizationId = $request->user()?->organization_id;

        return (bool) $organizationId && $user->organization_id === $organizationId;
    }

    private function syncDirectPermissions(User $user, array $permissionNames): void
    {
        $this->assertAllowedPermissions($user, $permissionNames);

        $this->permissionInheritance->syncSelection($user, $permissionNames);
    }

    private function assertAllowedPermissions(User $user, array $permissionNames): void
    {
        $allowed = ['dashboard.view', 'user.view', 'user.create', 'user.update', 'user.delete', 'settings.view', 'settings.update'];

        if ($this->moduleResolver->isPropertyAllowed($user)) {
            $allowed = array_merge($allowed, ['property.view', 'property.map', 'property.create', 'property.update', 'property.delete']);
        }

        if (in_array('builder_management', $this->moduleResolver->resolve($user), true)) {
            $allowed = array_merge($allowed, ['project.view', 'project.create', 'project.update', 'project.delete']);
        }

        if ($this->moduleResolver->isServiceAllowed($user)) {
            $allowed = array_merge($allowed, ['service.view', 'service.create', 'service.update', 'service.delete']);
        }

        $invalid = array_values(array_diff($permissionNames, $allowed));

        if ($invalid !== []) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'message' => 'One or more permissions are not allowed for this business type.',
                'errors' => [
                    'permissions' => ['Invalid permissions: ' . implode(', ', $invalid)],
                ],
            ], 403));
        }
    }
}
