<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Controller;
use App\Models\InclusionPackage;
use Illuminate\Http\Request;

class InclusionPackageController extends Controller
{
    public function index(Request $request)
    {
        $items = InclusionPackage::query()->where('organization_id', $request->user()->organization_id)->latest()->paginate(max(1, min($request->integer('per_page', 20), 100)));
        return $this->paginated($items, $items, 'Inclusion packages retrieved successfully.');
    }

    public function show(Request $request, InclusionPackage $inclusionPackage)
    {
        $this->assertOwner($request, $inclusionPackage);
        return $this->success($inclusionPackage->load(['organization', 'homeDesigns']), 'Inclusion package retrieved successfully.');
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['organization_id'] = $request->user()->organization_id;
        return $this->created(InclusionPackage::create($data), 'Inclusion package created successfully.');
    }

    public function update(Request $request, InclusionPackage $inclusionPackage)
    {
        $this->assertOwner($request, $inclusionPackage);
        $inclusionPackage->update($this->validated($request));
        return $this->success($inclusionPackage, 'Inclusion package updated successfully.');
    }

    public function archive(Request $request, InclusionPackage $inclusionPackage)
    {
        $this->assertOwner($request, $inclusionPackage);
        $inclusionPackage->update(['status' => $inclusionPackage->status === 'archived' ? 'active' : 'archived']);
        return $this->success($inclusionPackage, 'Inclusion package status updated successfully.');
    }

    private function validated(Request $request): array
    {
        return $request->validate(['name' => ['required', 'string', 'max:150'], 'type' => ['nullable', 'string', 'max:80'], 'description' => ['nullable', 'string', 'max:5000'], 'price' => ['nullable', 'numeric', 'min:0'], 'status' => ['nullable', 'in:active,archived'], 'images' => ['nullable', 'array', 'max:20'], 'document_url' => ['nullable', 'url', 'max:500']]);
    }

    private function assertOwner(Request $request, InclusionPackage $package): void { abort_unless($package->organization_id === $request->user()->organization_id, 404); }
}
