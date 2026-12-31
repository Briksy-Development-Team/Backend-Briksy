<?php

namespace App\Http\Requests\Api\SuperAdmin;

use App\Http\Requests\Api\ApiListRequest;

class OrganizationIndexRequest extends ApiListRequest
{
    public function allowedSorts(): array
    {
        return [
            'created_at' => 'created_at',
            'abn' => 'abn',
            'contact_email' => 'contact_email',
            'pending_properties_count' => 'pending_properties_count',
            'pending_builder_projects_count' => 'pending_builder_projects_count',
            'name' => 'name',
            'ranking_priority' => 'ranking_priority',
            'avg_org_rating' => 'avg_org_rating',
            'display_id' => 'generated_id',
            'id' => 'id',
        ];
    }

    public function searchableColumns(): array
    {
        return [
            'name',
            'generated_id',
            'trading_name',
            'slug',
            'abn',
            'acn',
            'business_type',
            'business_verification_status',
        ];
    }

    public function allowedFilters(): array
    {
        return [
            'type_id' => 'type_id',
            'is_verified' => 'is_verified',
        ];
    }

    protected function filterRules(): array
    {
        return [
            'filter.type_id' => ['nullable', 'uuid', 'exists:organization_types,id'],
            'filter.type_slug' => ['nullable', 'string', 'max:100'],
            'filter.plan_family' => ['nullable', 'string', 'max:100'],
            'filter.active_subscription' => ['nullable', 'boolean'],
            'filter.service_slug' => ['nullable', 'string', 'max:100'],
            'filter.service_group_slug' => ['nullable', 'string', 'max:100'],
            'filter.addon_feature' => ['nullable', 'string', 'in:briksy_exclusive,briksy-exclusive'],
            'filter.business_type' => ['nullable', 'string', 'max:100'],
            'filter.business_verification_status' => ['nullable', 'string', 'in:pending,verified,rejected'],
            'filter.is_verified' => ['nullable', 'boolean'],
            'filter.created_at' => ['nullable', 'string', 'max:25'],
            'filter.review_status' => ['nullable', 'string', 'in:pending_properties,pending_projects,pending_any'],
        ];
    }
}
