<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Api\Controller;
use App\Models\Addon;
use App\Models\OrganizationType;
use App\Models\PropertyFeature;
use App\Models\PropertyFeatureGroup;
use App\Models\ServiceCategory;
use App\Models\EmailTemplate;
use Illuminate\Http\Request;

class SlugAvailabilityController extends Controller
{
    public function __invoke(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'entity' => ['required', 'in:property_amenity,property_amenity_category,service_category,agent_type,addon,email_template'],
            'slug' => ['required', 'string', 'max:255'],
            'ignore_id' => ['nullable', 'uuid'],
        ]);

        $models = [
            'property_amenity' => PropertyFeature::class,
            'property_amenity_category' => PropertyFeatureGroup::class,
            'service_category' => ServiceCategory::class,
            'agent_type' => OrganizationType::class,
            'addon' => Addon::class,
            'email_template' => EmailTemplate::class,
        ];

        $query = $models[$data['entity']]::query()->where('slug', $data['slug']);
        if (!empty($data['ignore_id'])) {
            $query->whereKeyNot($data['ignore_id']);
        }

        $available = !$query->exists();

        return $this->success([
            'available' => $available,
            'slug' => $data['slug'],
        ], $available ? 'Slug is available.' : 'Slug is already taken.');
    }
}
