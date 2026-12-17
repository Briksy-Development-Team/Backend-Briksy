<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Api\Controller;
use App\Http\Resources\Admin\AdminBuilderProjectResource;
use App\Models\BuilderProject;
use App\Support\Properties\PropertyWorkflow;
use App\Support\Query\ApiQueryBuilder;
use Illuminate\Http\Request;

class BuilderProjectController extends Controller
{
    public function index(Request $request)
    {
        $query = BuilderProject::query()->with('organization')->latest();
        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where(function ($builder) use ($search): void {
                $builder
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('project_type', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%");
            });
        }
        if ($request->filled('filter.status')) {
            $query->where('status', $request->string('filter.status')->toString());
        } else {
            $query->where('status', '!=', PropertyWorkflow::STATUS_ARCHIVED);
        }
        if ($request->filled('filter.organization_id')) {
            $query->where('organization_id', $request->string('filter.organization_id')->toString());
        }

        ApiQueryBuilder::applyDateRangeFilter($query, 'created_at', $request->input('filter.created_at'));

        $sort = $request->string('sort')->toString();
        $sortColumn = [
            'name' => 'name',
            'project_type' => 'project_type',
            'status' => 'status',
            'location' => 'location',
            'created_at' => 'created_at',
        ][$sort] ?? 'created_at';
        $direction = $request->string('direction')->toString() === 'asc' ? 'asc' : 'desc';
        $query->reorder($sortColumn, $direction)->orderBy('id');

        $perPage = max(1, min($request->integer('per_page', $request->integer('items_per_page', 20)), 100));
        $projects = $query->paginate($perPage)->withQueryString();
        return $this->paginated($projects, $projects, 'Builder projects retrieved successfully.');
    }

    public function approve(Request $request, BuilderProject $builderProject)
    {
        $builderProject->forceFill([
            'status' => PropertyWorkflow::STATUS_PUBLISHED,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'rejection_reason' => null,
            'published_at' => now(),
        ])->save();

        return $this->success($builderProject, 'Builder project approved and published successfully.');
    }

    public function show(BuilderProject $builderProject)
    {
        $builderProject->load(['organization', 'creator', 'reviewer', 'media', 'marketingReels']);

        return $this->success(new AdminBuilderProjectResource($builderProject), 'Builder project retrieved successfully.');
    }

    public function reject(Request $request, BuilderProject $builderProject)
    {
        $data = $request->validate(['rejection_reason' => ['required', 'string', 'max:2000']]);
        $builderProject->forceFill([
            'status' => PropertyWorkflow::STATUS_REJECTED,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'rejection_reason' => $data['rejection_reason'],
            'published_at' => null,
        ])->save();

        return $this->success($builderProject, 'Builder project rejected successfully.');
    }

    public function archive(BuilderProject $builderProject)
    {
        $builderProject->update([
            'archived_from_status' => $builderProject->status === PropertyWorkflow::STATUS_ARCHIVED
                ? $builderProject->archived_from_status
                : $builderProject->status,
            'status' => PropertyWorkflow::STATUS_ARCHIVED,
        ]);
        return $this->success([], 'Builder project archived successfully.');
    }

    public function restore(BuilderProject $builderProject)
    {
        $builderProject->update([
            'status' => $builderProject->archived_from_status ?: PropertyWorkflow::STATUS_PUBLISHED,
            'archived_from_status' => null,
        ]);
        return $this->success([], 'Builder project restored successfully.');
    }
}
