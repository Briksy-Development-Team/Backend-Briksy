<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Api\Controller;
use App\Models\InclusionPackage;
use Illuminate\Http\Request;

class InclusionPackageController extends Controller
{
    public function index(Request $request)
    {
        $query = InclusionPackage::query()->with('organization:id,name')->latest();
        if ($request->filled('organization_id')) $query->where('organization_id', $request->string('organization_id')->toString());
        if ($request->filled('status')) $query->where('status', $request->string('status')->toString());
        if ($request->filled('search')) $query->where('name', 'like', '%' . $request->string('search')->toString() . '%');
        $items = $query->paginate(max(1, min($request->integer('per_page', 20), 100)));
        return $this->paginated($items, $items, 'Inclusion packages retrieved successfully.');
    }

    public function show(InclusionPackage $inclusionPackage)
    {
        return $this->success($inclusionPackage->load(['organization', 'homeDesigns']), 'Inclusion package retrieved successfully.');
    }

    public function store(Request $request)
    {
        return $this->created(InclusionPackage::create($this->validated($request, true)), 'Inclusion package created successfully.');
    }

    public function update(Request $request, InclusionPackage $inclusionPackage)
    {
        $inclusionPackage->update($this->validated($request, false));
        return $this->success($inclusionPackage->fresh('organization'), 'Inclusion package updated successfully.');
    }

    public function archive(InclusionPackage $inclusionPackage)
    {
        $inclusionPackage->update(['status' => $inclusionPackage->status === 'archived' ? 'active' : 'archived']);
        return $this->success($inclusionPackage, 'Inclusion package status updated successfully.');
    }

    private function validated(Request $request, bool $creating): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'type' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:5000'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', 'in:active,archived'],
            'images' => ['nullable', 'array', 'max:20'],
            'document_url' => ['nullable', 'url', 'max:500'],
        ];
        if ($creating) $rules['organization_id'] = ['required', 'uuid', 'exists:organizations,id'];
        return $request->validate($rules);
    }
}
