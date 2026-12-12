<?php

namespace App\Http\Requests\Api\SuperAdmin;

use App\Support\Services\ServiceListingRules;
use Illuminate\Foundation\Http\FormRequest;

class ServiceUpdateRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('service_area_geometry'))) {
            $decoded = json_decode($this->input('service_area_geometry'), true);
            if (is_array($decoded)) {
                $this->merge(['service_area_geometry' => $decoded]);
            }
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $service = $this->route('service');

        $rules = ServiceListingRules::store($service?->id);
        $rules['name'][0] = 'sometimes';
        $rules['slug'][0] = 'sometimes';
        $rules['service_category_id'] = ['sometimes', 'nullable', 'uuid', 'exists:service_categories,id'];

        // Existing services may contain a legacy/custom area that is no longer
        // offered for new records. Media-only edits still submit the complete
        // form, so preserve an unchanged legacy value instead of rejecting the
        // image/reel update. Any newly changed value remains strictly validated.
        if ($service && $this->has('service_area')
            && $this->input('service_area') === $service->service_area
            && !ServiceListingRules::isAustralianServiceArea($service->service_area)) {
            $rules['service_area'] = ['nullable', 'string', 'max:255'];
        }

        return $rules;
    }
}
