<?php

namespace App\Http\Requests\Api\Seeker;

use Illuminate\Foundation\Http\FormRequest;

class StoreInquiryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'organization_id' => ['required', 'uuid', 'exists:organizations,id'],
            'property_listing_id' => ['nullable', 'uuid', 'exists:property_listings,id'],
            'staff_id' => ['nullable', 'uuid', 'exists:users,id'],
            'agent_profile_id' => ['nullable', 'uuid', 'exists:agent_profiles,id'],
            'lead_source' => ['nullable', 'string', 'max:80'],
            'subject' => ['required', 'string', 'max:150'],
            'is_urgent' => ['sometimes', 'boolean'],
            'interested_in' => ['nullable', 'array'],
            'interested_in.*' => ['string', 'in:inspection,property_information,price_sale_information,contract_section_32,making_an_offer,other'],
            'message' => ['nullable', 'string', 'max:5000'],
            'seeker_name' => ['required', 'string', 'max:120'],
            'seeker_email' => ['required', 'email', 'max:150'],
            'seeker_phone' => ['required', 'string', 'max:30', 'regex:/^\+61(?:\s?4)(?:\s?\d){8}$/'],
        ];
    }
}
