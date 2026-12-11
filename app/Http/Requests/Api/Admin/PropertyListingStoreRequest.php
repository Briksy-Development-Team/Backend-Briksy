<?php

namespace App\Http\Requests\Api\Admin;

use App\Support\Properties\PropertyListingRules;
use Illuminate\Foundation\Http\FormRequest;
use App\Rules\AustralianState;

class PropertyListingStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return PropertyListingRules::store();
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('state')) {
            $this->merge(['state' => AustralianState::normalize($this->input('state'))]);
        }
    }

    protected function passedValidation(): void
    {
        $errors = PropertyListingRules::categoryErrors($this->validated());
        if ($errors !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
    }
}
