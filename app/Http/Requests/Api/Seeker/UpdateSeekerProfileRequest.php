<?php

namespace App\Http\Requests\Api\Seeker;

use Illuminate\Foundation\Http\FormRequest;
use App\Rules\AustralianMobile;
use App\Rules\AustralianPostcode;

class UpdateSeekerProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'mobile_number' => ['nullable', 'string', 'max:30', new AustralianMobile],
            'current_postcode' => ['nullable', new AustralianPostcode],
            'preferred_budget_min' => ['nullable', 'numeric', 'min:0'],
            'preferred_budget_max' => ['nullable', 'numeric', 'min:0', 'gte:preferred_budget_min'],
        ];
    }
}
