<?php

namespace App\Http\Requests\Api\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Rules\AustralianMobile;
use App\Rules\AustralianPostcode;
use App\Rules\AustralianState;

class OrganizationUpdateRequest extends FormRequest
{
    private const OPENING_HOUR_DAYS = [
        'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday',
    ];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $organization = $this->route('organization');

        return [
            'name' => ['sometimes', 'string', 'max:200'],
            'trading_name' => ['nullable', 'string', 'max:200'],
            'slug' => ['sometimes', 'string', 'max:200', Rule::unique('organizations', 'slug')->ignore($organization?->id)],
            'abn' => ['sometimes', 'string', 'size:11', Rule::unique('organizations', 'abn')->ignore($organization?->id)],
            'business_type' => ['sometimes', Rule::in(['organisation', 'company', 'solo_trader'])],
            'business_verification_status' => ['nullable', Rule::in(['pending', 'verified', 'rejected'])],
            'acn' => ['nullable', 'string', 'size:9', Rule::unique('organizations', 'acn')->ignore($organization?->id)],
            'type_id' => ['sometimes', 'uuid', 'exists:organization_types,id'],
            'plan_id' => ['nullable', 'uuid', 'exists:subscription_plans,id'],
            'contact_email' => ['nullable', 'email', 'max:150'],
            'contact_phone' => ['nullable', 'string', 'max:30', new AustralianMobile],
            'address' => ['nullable', 'string'],
            'state' => ['nullable', new AustralianState],
            'postcode' => ['nullable', new AustralianPostcode],
            'offices' => ['sometimes', 'array', 'max:50'],
            'offices.*.id' => ['nullable', 'uuid'],
            'offices.*.name' => ['required', 'string', 'max:200'],
            'offices.*.address' => ['nullable', 'string'],
            'offices.*.state' => ['nullable', new AustralianState],
            'offices.*.postcode' => ['nullable', new AustralianPostcode],
            'offices.*.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'offices.*.longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'offices.*.contact_phone' => ['nullable', 'string', 'max:30'],
            'offices.*.contact_email' => ['nullable', 'email', 'max:150'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'ranking_priority' => ['nullable', 'integer', 'min:1'],
            'avg_org_rating' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'stripe_customer_id' => ['nullable', 'string', 'max:120'],
            'is_verified' => ['nullable', 'boolean'],
            'logo_url' => ['nullable', 'string', 'max:500'],
            'banner_url' => ['nullable', 'string', 'max:500'],
            'brand_primary_color' => ['nullable', 'string', 'max:20'],
            'brand_secondary_color' => ['nullable', 'string', 'max:20'],
            'licensed_staff_seats' => ['nullable', 'integer', 'min:0'],
            'description' => ['nullable', 'string', 'max:1500'],
            'website' => ['nullable', 'url', 'max:500'],
            'google_reviews_url' => ['nullable', 'url', 'max:1000'],
            'social_links' => ['nullable', 'array'],
            'social_links.*' => ['nullable', 'url', 'max:500'],
            'service_areas' => ['nullable', 'array', 'max:50'],
            'service_areas.*' => ['string', 'max:100'],
            'opening_hours' => ['nullable', 'array'],
            'opening_hours.*' => ['nullable', 'array'],
            'opening_hours.*.closed' => ['sometimes', 'boolean'],
            'opening_hours.*.intervals' => ['nullable', 'array', 'max:4'],
            'opening_hours.*.intervals.*' => ['array'],
            'opening_hours.*.intervals.*.open' => ['required_with:opening_hours.*.intervals', 'date_format:H:i'],
            'opening_hours.*.intervals.*.close' => ['required_with:opening_hours.*.intervals', 'date_format:H:i'],
            'intro_video_url' => ['nullable', 'url', 'max:1000'],
            'reel_urls' => ['nullable', 'array', 'max:10'],
            'reel_urls.*' => ['url', 'max:1000'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $openingHours = $this->input('opening_hours');

            if (!is_array($openingHours)) {
                return;
            }

            foreach ($openingHours as $day => $configuration) {
                if (!in_array($day, self::OPENING_HOUR_DAYS, true)) {
                    $validator->errors()->add("opening_hours.{$day}", 'The opening-hours day is invalid.');
                    continue;
                }

                if (!is_array($configuration) || (bool) ($configuration['closed'] ?? false)) {
                    continue;
                }

                $intervals = $configuration['intervals'] ?? [];
                if (!is_array($intervals)) {
                    continue;
                }

                $normalised = [];
                foreach ($intervals as $index => $interval) {
                    if (!is_array($interval) || !isset($interval['open'], $interval['close'])) {
                        continue;
                    }

                    if ($interval['open'] >= $interval['close']) {
                        $validator->errors()->add(
                            "opening_hours.{$day}.intervals.{$index}",
                            'The opening time must be before the closing time.'
                        );
                    }

                    $normalised[] = [$interval['open'], $interval['close'], $index];
                }

                usort($normalised, static fn (array $left, array $right): int => strcmp($left[0], $right[0]));
                foreach (array_slice($normalised, 1) as $position => [$open, $close, $index]) {
                    $previous = $normalised[$position];
                    if ($open < $previous[1]) {
                        $validator->errors()->add(
                            "opening_hours.{$day}.intervals.{$index}",
                            'Opening-hour intervals must not overlap.'
                        );
                    }
                }
            }
        });
    }
}
