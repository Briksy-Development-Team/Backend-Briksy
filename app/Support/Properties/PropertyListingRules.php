<?php

namespace App\Support\Properties;

use App\Rules\AustralianPostcode;
use Illuminate\Validation\Rule;
use App\Models\PropertyType;
use App\Support\Properties\CommercialTransactionStatus;
use App\Support\Properties\PropertyTypeApplicability;
use App\Rules\AustralianState;

final class PropertyListingRules
{
    public static function store(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            // Nullable keeps legacy/imported residential rows compatible;
            // the Add Property UI requires an explicit category/type.
            'property_type_id' => ['nullable', 'uuid', 'exists:property_types,id'],
            'address_line_1' => ['nullable', 'string', 'max:500'],
            'address_line_2' => ['nullable', 'string', 'max:500'],
            'address' => ['nullable', 'string', 'max:500'],
            'full_address' => ['nullable', 'string'],
            'status' => ['sometimes', Rule::in(PropertyWorkflow::STATUSES)],
            'listing_purpose' => ['sometimes', Rule::in(['SELL', 'RENT', 'BOTH'])],
            'transaction_status' => ['nullable', Rule::in(CommercialTransactionStatus::VALUES)],
            'is_auction' => ['sometimes', 'boolean'],
            'auction_date' => ['nullable', 'date', 'required_if:is_auction,1,true'],
            'auction_time' => ['nullable', 'date_format:H:i'],
            'auction_venue' => ['nullable', 'string', 'max:500'],
            'auctioneer' => ['nullable', 'string', 'max:255'],
            'auction_contact' => ['nullable', 'string', 'max:255'],
            'auction_description' => ['nullable', 'string'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'pricing_type' => ['sometimes', Rule::in(['fixed', 'estimated'])],
            'price_min' => ['nullable', 'numeric', 'min:0'],
            'price_max' => ['nullable', 'numeric', 'min:0'],
            'land_area_sqm' => ['nullable', 'numeric', 'min:0'],
            'floor_area_sqm' => ['nullable', 'numeric', 'min:0'],
            'carpet_area' => ['nullable', 'numeric', 'min:0'],
            'carpet_area_unit' => ['sometimes', Rule::in(['sqm', 'sqft'])],
            'land_area_unit' => ['sometimes', Rule::in(['sqm', 'sqft'])],
            'floor_area_unit' => ['sometimes', Rule::in(['sqm', 'sqft'])],
            'bedroom_option' => ['nullable', Rule::in(['studio', '0', '1', '2', '3', '4', '5_plus'])],
            'bathroom_option' => ['nullable', Rule::in(['0', '1', '2', '3_plus'])],
            'car_space_option' => ['nullable', Rule::in(['0', '1', '2', '3_plus'])],
            'suburb' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', new AustralianState],
            'postcode' => ['nullable', new AustralianPostcode],
            'country' => ['nullable', 'string', 'max:100'],
            'latitude' => ['nullable', 'numeric'],
            'formatted_address' => ['nullable', 'string'],
            'place_id' => ['nullable', 'string', 'max:255'],
            'longitude' => ['nullable', 'numeric'],
            'features' => ['nullable', 'array'],
            'features.*' => ['uuid', 'distinct', 'exists:property_features,id'],
            'feature_values' => ['nullable', 'array'],
            'feature_values.*' => ['nullable', 'numeric', 'min:0'],
            'location_verified' => ['prohibited'],
            'images' => ['nullable', 'array'],
            'images.*' => ['file', 'image', 'max:5120'],
            'floorplan' => ['nullable', 'file', 'image', 'max:5120'],
            'videos' => ['nullable', 'array'],
            'videos.*' => ['file', 'mimetypes:video/mp4,video/quicktime,video/x-msvideo,video/x-matroska,video/webm', 'max:1048576'],
        ];
    }

    public static function update(): array
    {
        return [
            'title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'property_type_id' => ['sometimes', 'nullable', 'uuid', 'exists:property_types,id'],
            'address_line_1' => ['sometimes', 'nullable', 'string', 'max:500'],
            'address_line_2' => ['sometimes', 'nullable', 'string', 'max:500'],
            'address' => ['nullable', 'string', 'max:500'],
            'full_address' => ['nullable', 'string'],
            'status' => ['sometimes', Rule::in(PropertyWorkflow::STATUSES)],
            'listing_purpose' => ['sometimes', Rule::in(['SELL', 'RENT', 'BOTH'])],
            'transaction_status' => ['nullable', Rule::in(CommercialTransactionStatus::VALUES)],
            'is_auction' => ['sometimes', 'boolean'],
            'auction_date' => ['nullable', 'date', 'required_if:is_auction,1,true'],
            'auction_time' => ['nullable', 'date_format:H:i'],
            'auction_venue' => ['nullable', 'string', 'max:500'],
            'auctioneer' => ['nullable', 'string', 'max:255'],
            'auction_contact' => ['nullable', 'string', 'max:255'],
            'auction_description' => ['nullable', 'string'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'pricing_type' => ['sometimes', Rule::in(['fixed', 'estimated'])],
            'price_min' => ['nullable', 'numeric', 'min:0'],
            'price_max' => ['nullable', 'numeric', 'min:0'],
            'land_area_sqm' => ['nullable', 'numeric', 'min:0'],
            'floor_area_sqm' => ['nullable', 'numeric', 'min:0'],
            'carpet_area' => ['nullable', 'numeric', 'min:0'],
            'carpet_area_unit' => ['sometimes', Rule::in(['sqm', 'sqft'])],
            'land_area_unit' => ['sometimes', Rule::in(['sqm', 'sqft'])],
            'floor_area_unit' => ['sometimes', Rule::in(['sqm', 'sqft'])],
            'bedroom_option' => ['nullable', Rule::in(['studio', '0', '1', '2', '3', '4', '5_plus'])],
            'bathroom_option' => ['nullable', Rule::in(['0', '1', '2', '3_plus'])],
            'car_space_option' => ['nullable', Rule::in(['0', '1', '2', '3_plus'])],
            'suburb' => ['nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'nullable', new AustralianState],
            'postcode' => ['nullable', new AustralianPostcode],
            'country' => ['sometimes', 'nullable', 'string', 'max:100'],
            'latitude' => ['nullable', 'numeric'],
            'formatted_address' => ['sometimes', 'nullable', 'string'],
            'place_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'longitude' => ['nullable', 'numeric'],
            'features' => ['sometimes', 'array'],
            'features.*' => ['uuid', 'distinct', 'exists:property_features,id'],
            'feature_values' => ['sometimes', 'array'],
            'feature_values.*' => ['nullable', 'numeric', 'min:0'],
            'location_verified' => ['prohibited'],
            'images' => ['nullable', 'array'],
            'images.*' => ['file', 'image', 'max:5120'],
            'floorplan' => ['nullable', 'file', 'image', 'max:5120'],
            'videos' => ['nullable', 'array'],
            'videos.*' => ['file', 'mimetypes:video/mp4,video/quicktime,video/x-msvideo,video/x-matroska,video/webm', 'max:1048576'],
        ];
    }

    public static function categoryErrors(array $data): array
    {
        $propertyType = ! empty($data['property_type_id'])
            ? PropertyType::query()->find($data['property_type_id'])
            : null;
        $category = $propertyType?->category;
        $transactionStatus = $data['transaction_status'] ?? null;
        $errors = [];

        foreach (['bedroom_option', 'bathroom_option', 'car_space_option', 'land_area_sqm', 'floor_area_sqm', 'carpet_area'] as $field) {
            if (array_key_exists($field, $data) && filled($data[$field]) && ! in_array($field, PropertyTypeApplicability::measurements($propertyType), true)) {
                $errors[$field] = ['This measurement is not applicable to the selected property type.'];
            }
        }

        if ($category === 'commercial' && blank($transactionStatus)) {
            $errors['transaction_status'] = ['A commercial transaction status is required.'];
        }

        return array_merge($errors, self::pricingErrors($data));
    }

    public static function pricingErrors(array $data, ?string $existingType = null): array
    {
        $type = $data['pricing_type'] ?? $existingType ?? 'fixed';
        $errors = [];

        if ($type === 'fixed' && array_key_exists('pricing_type', $data) && blank($data['price'])) {
            $errors['price'] = ['A fixed price is required.'];
        }
        if ($type === 'estimated') {
            if (! array_key_exists('price_min', $data) || $data['price_min'] === null || $data['price_min'] === '') {
                $errors['price_min'] = ['A minimum price is required.'];
            }
            if (! array_key_exists('price_max', $data) || $data['price_max'] === null || $data['price_max'] === '') {
                $errors['price_max'] = ['A maximum price is required.'];
            }
            if (isset($data['price_min'], $data['price_max']) && (float) $data['price_min'] > (float) $data['price_max']) {
                $errors['price_max'] = ['The maximum price must be greater than or equal to the minimum price.'];
            }
        }

        return $errors;
    }
}
