<?php

namespace App\Support\Properties;

use App\Models\PropertyType;

final class PropertyTypeApplicability
{
    /** @return list<string> */
    public static function measurements(?PropertyType $type): array
    {
        if (! $type) {
            return ['bedroom_option', 'bathroom_option', 'car_space_option', 'land_area_sqm', 'floor_area_sqm'];
        }

        $slug = strtolower((string) $type->slug);
        $category = strtolower((string) $type->category);

        if ($category === 'commercial') {
            return match ($slug) {
                'office' => ['car_space_option', 'land_area_sqm', 'floor_area_sqm', 'carpet_area'],
                'shop', 'retail', 'showroom' => ['car_space_option', 'land_area_sqm', 'floor_area_sqm', 'carpet_area'],
                'warehouse', 'industrial' => ['car_space_option', 'land_area_sqm', 'floor_area_sqm'],
                default => ['car_space_option', 'land_area_sqm', 'floor_area_sqm'],
            };
        }

        return match ($slug) {
            'land' => ['land_area_sqm'],
            'apartment-unit' => ['bedroom_option', 'bathroom_option', 'car_space_option', 'floor_area_sqm'],
            default => ['bedroom_option', 'bathroom_option', 'car_space_option', 'land_area_sqm', 'floor_area_sqm'],
        };
    }

    /** @return array{measurements:list<string>} */
    public static function capabilities(?PropertyType $type): array
    {
        return ['measurements' => self::measurements($type)];
    }
}
