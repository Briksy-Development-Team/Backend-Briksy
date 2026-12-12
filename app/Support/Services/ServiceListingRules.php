<?php

namespace App\Support\Services;

use Illuminate\Validation\Rule;

final class ServiceListingRules
{
    private const AUSTRALIAN_SERVICE_AREAS = [
        'Australia-wide',
        'Australian Capital Territory',
        'New South Wales',
        'Northern Territory',
        'Queensland',
        'South Australia',
        'Tasmania',
        'Victoria',
        'Western Australia',
    ];

    public static function isAustralianServiceArea(?string $value): bool
    {
        if ($value === null || trim($value) === '') {
            return false;
        }

        $areas = array_filter(array_map('trim', explode(',', $value)));

        return $areas !== [] && collect($areas)->every(
            fn (string $area): bool => in_array($area, self::AUSTRALIAN_SERVICE_AREAS, true)
        );
    }

    public static function store(?string $ignoreServiceId = null): array
    {
        // Slugs are internal routing identifiers and are generated when omitted.
        $slugRule = ['nullable', 'string', 'max:100'];

        if ($ignoreServiceId) {
            $slugRule[] = Rule::unique('services', 'slug')->ignore($ignoreServiceId);
        } else {
            $slugRule[] = 'unique:services,slug';
        }

        return [
            // Kept nullable for old clients; the controller derives it from
            // service_category_id and never trusts a submitted value.
            'name' => ['nullable', 'string', 'max:150'],
            'service_category_id' => ['nullable', 'uuid', 'exists:service_categories,id'],
            'title' => ['nullable', 'string', 'max:150'],
            'category' => ['nullable', 'string', 'max:100'],
            'slug' => $slugRule,
            'description' => ['nullable', 'string'],
            'service_area' => [
                'nullable',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || trim((string) $value) === '') {
                        return;
                    }

                    $areas = array_filter(array_map('trim', explode(',', (string) $value)));
                    $invalid = array_diff($areas, self::AUSTRALIAN_SERVICE_AREAS);
                    if ($invalid !== []) {
                        $fail('The selected service area contains an invalid Australian region.');
                    }
                },
            ],
            'service_area_geometry' => ['nullable', 'array'],
            'service_area_geometry.type' => ['nullable', 'string', 'in:Polygon'],
            'service_area_geometry.coordinates' => ['nullable', 'array'],
            'rate_from' => ['nullable', 'numeric', 'min:0'],
            'rate_to' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'organization_id' => ['nullable', 'uuid', 'exists:organizations,id'],
            'type_id' => ['nullable', 'uuid', 'exists:organization_types,id'],
            'images' => ['nullable', 'array'],
            'images.*' => ['file', 'image', 'max:5120'],
            'videos' => ['nullable', 'array'],
            'videos.*' => ['file', 'mimetypes:video/mp4,video/quicktime,video/x-msvideo,video/x-matroska', 'max:51200'],
        ];
    }
}
