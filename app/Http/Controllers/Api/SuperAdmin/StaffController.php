<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\SuperAdmin\StaffIndexRequest;
use App\Http\Requests\Api\SuperAdmin\StaffStoreRequest;
use App\Http\Requests\Api\SuperAdmin\StaffUpdateRequest;
use App\Http\Resources\SuperAdmin\UserResource;
use App\Models\Permission;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PermissionInheritanceService;
use App\Support\Query\ApiQueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class StaffController extends Controller
{
    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly PermissionInheritanceService $permissionInheritance
    )
    {
    }

    public function index(StaffIndexRequest $request): JsonResponse
    {
        $query = User::query()
            ->whereHas('roles', fn ($role) => $role->where('name', 'super_admin_employee'))
            ->with(['roles', 'organization']);

        ApiQueryBuilder::applySearch($query, $request->search(), $request->searchableColumns());
        ApiQueryBuilder::applyFilters($query, $request->filters(), $request->allowedFilters());
        ApiQueryBuilder::applyDateRangeFilter($query, 'created_at', $request->input('filter.created_at'));
        if ($request->filled('filter.roles')) {
            $roles = explode(',', $request->string('filter.roles')->toString());
            $query->whereHas('roles', fn ($role) => $role->whereIn('name', $roles));
        }
        ApiQueryBuilder::applySort($query, $request->sort(), $request->direction(), $request->allowedSorts(), 'created_at', stablePagination: true);

        $staffMembers = $query->paginate($request->perPage())->withQueryString();

        return $this->paginated(
            UserResource::collection($staffMembers),
            $staffMembers,
            'Staff members retrieved successfully.'
        );
    }

    public function forOrganization(StaffIndexRequest $request, Organization $organization): JsonResponse
    {
        $query = User::query()
            ->where('organization_id', $organization->id)
            ->whereHas('roles', fn ($role) => $role->whereIn('name', ['admin', 'admin_staff']))
            ->with(['roles', 'organization']);

        ApiQueryBuilder::applySearch($query, $request->search(), $request->searchableColumns());
        ApiQueryBuilder::applySort($query, $request->sort(), $request->direction(), $request->allowedSorts(), 'created_at', stablePagination: true);

        $staffMembers = $query->paginate($request->perPage())->withQueryString();

        return $this->paginated(
            UserResource::collection($staffMembers),
            $staffMembers,
            'Organization staff members retrieved successfully.'
        );
    }

    public function defaults(): JsonResponse
    {
        $role = Role::query()->where('name', 'super_admin_employee')->with('permissions')->first();

        return $this->success([
            'role' => 'super_admin_employee',
            'permissions' => $role?->permissions->pluck('name')->values()->all() ?? [],
        ], 'Staff role defaults retrieved successfully.');
    }

    public function show(User $staff): JsonResponse
    {
        if (!$staff->hasRole('super_admin_employee')) {
            return response()->json([
                'success' => false,
                'message' => 'Staff member not found.',
            ], 404);
        }

        $staff->load(['roles', 'organization']);

        return $this->success(
            new UserResource($staff),
            'Staff member retrieved successfully.'
        );
    }

    public function store(StaffStoreRequest $request): JsonResponse
    {
        $user = DB::transaction(function () use ($request): User {
            $user = User::create([
                'name' => $request->input('name'),
                'email' => $request->input('email'),
                'password_hash' => $request->input('password'),
                'mobile_number' => $request->input('mobile_number'),
                'display_name' => $request->input('display_name'),
                'organization_id' => null,
                'id_verified' => false,
            ]);

            $role = Role::query()->firstOrCreate(
                ['name' => 'super_admin_employee'],
                ['scope' => 'global', 'is_system' => true]
            );

            $user->roles()->syncWithoutDetaching([
                $role->id => [
                    'id' => (string) str()->uuid(),
                    'organization_id' => null,
                ],
            ]);

            if ($request->has('permissions')) {
                $this->syncDirectPermissions($user, $request->input('permissions', []));
            } else {
                $this->permissionInheritance->applyDefaults($user);
            }

            return $user->load(['roles', 'organization']);
        });

        return $this->created(
            new UserResource($user),
            'Staff member created successfully.'
        );
    }

    public function update(StaffUpdateRequest $request, User $staff): JsonResponse
    {
        if (!$staff->hasRole('super_admin_employee')) {
            return response()->json([
                'success' => false,
                'message' => 'Staff member not found.',
            ], 404);
        }

        $validatedData = $request->validated();

        if (!empty($validatedData['password'])) {
            $validatedData['password_hash'] = $validatedData['password'];
        }

        unset($validatedData['password']);
        $permissionNames = array_key_exists('permissions', $validatedData)
            ? $validatedData['permissions']
            : null;
        unset($validatedData['permissions']);

        $staff->fill($validatedData);
        $staff->save();

        if ($staff->roles()->exists()) {
            $role = Role::query()->firstOrCreate(
                ['name' => 'super_admin_employee'],
                ['scope' => 'global', 'is_system' => true]
            );

            if ($staff->roles()->where('roles.id', $role->id)->exists()) {
                $staff->roles()->updateExistingPivot($role->id, ['organization_id' => null]);
            } else {
                $staff->roles()->attach($role->id, [
                    'id' => (string) str()->uuid(),
                    'organization_id' => null,
                ]);
            }
        }

        if ($permissionNames !== null) {
            $this->syncDirectPermissions($staff, $permissionNames);
        }

        return $this->success(
            new UserResource($staff->fresh()->load(['roles', 'organization'])),
            'Staff member updated successfully.'
        );
    }

    public function destroy(User $staff): JsonResponse
    {
        if (!$staff->hasRole('super_admin_employee')) {
            return response()->json([
                'success' => false,
                'message' => 'Staff member not found.',
            ], 404);
        }

        $staff->delete();

        return $this->success([], 'Staff member deleted successfully.');
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['required', 'uuid'],
        ]);
        $staffMembers = User::query()
            ->whereIn('id', $validated['ids'])
            ->whereHas('roles', fn ($role) => $role->where('name', 'super_admin_employee'))
            ->get();

        foreach ($staffMembers as $staff) {
            $staff->delete();
        }

        return $this->success(['deleted' => $staffMembers->count()], 'Selected staff members deleted successfully.');
    }

    private function syncDirectPermissions(User $user, array $permissionNames): void
    {
        $this->permissionInheritance->syncSelection($user, $permissionNames);
    }
}
