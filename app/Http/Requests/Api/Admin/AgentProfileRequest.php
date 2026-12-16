<?php

namespace App\Http\Requests\Api\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Rules\AustralianMobile;
use App\Rules\AustralianState;

class AgentProfileRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    protected function prepareForValidation(): void
    {
        $data = [];
        if ($this->has('professional_phone')) $data['professional_phone'] = AustralianMobile::normalize($this->input('professional_phone'));
        if ($this->has('licence_state')) $data['licence_state'] = AustralianState::normalize($this->input('licence_state'));
        if ($this->has('experience_years') || $this->has('experience_months')) {
            $years = $this->input('experience_years');
            $months = $this->input('experience_months');
            if ($years !== null && $years !== '' && $months !== null && $months !== '') $data['experience_total_months'] = ((int) $years * 12) + (int) $months;
            if ($years !== null && $years !== '') $data['years_experience'] = (int) $years;
        }
        $this->merge($data);
    }

    public function rules(): array
    {
        return [
            'user_id' => ['sometimes', 'uuid'],
            'display_name' => ['nullable', 'string', 'max:160'],
            'designation' => ['nullable', 'string', 'max:160'],
            'tagline' => ['nullable', 'string', 'max:255'],
            'short_introduction' => ['nullable', 'string', 'max:1000'],
            'biography' => ['nullable', 'string', 'max:10000'],
            'years_experience' => ['nullable', 'integer', 'min:0', 'max:80'],
            'experience_years' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:80'],
            'experience_months' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:11'],
            'experience_total_months' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:971'],
            'licence_number' => ['nullable', 'string', 'max:100'],
            'licence_state' => ['nullable', new AustralianState],
            'qualifications' => ['nullable', 'array'],
            'specialisations' => ['nullable', 'array'],
            'service_areas' => ['nullable', 'array'],
            'languages' => ['nullable', 'array'],
            'professional_email' => ['nullable', 'email', 'max:255'],
            'professional_phone' => ['nullable', 'string', 'max:50', new AustralianMobile],
            'google_reviews_url' => ['nullable', 'url', 'max:1000'],
            'social_links' => ['nullable', 'array'],
            'photo_url' => ['nullable', 'url', 'max:1000'],
            'cover_image_url' => ['nullable', 'url', 'max:1000'],
            'status' => ['sometimes', Rule::in(['draft', 'pending_review', 'approved', 'published', 'rejected', 'suspended'])],
            'is_visible' => ['sometimes', 'boolean'],
        ];
    }
}
