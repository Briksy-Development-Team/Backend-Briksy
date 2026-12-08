<?php

namespace App\Http\Requests\Api\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StaffUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $staff = $this->route('staff');

        return [
            'organization_id' => ['nullable', 'uuid', 'exists:organizations,id'],
            'name' => ['sometimes', 'string', 'max:120'],
            'email' => [
                'sometimes',
                'email',
                'max:150',
                Rule::unique('users', 'email')->ignore($staff?->id),
            ],
            'password' => ['nullable', Password::min(8)->mixedCase()->numbers()->symbols()],
            'mobile_number' => [
                'nullable',
                'string',
                'max:30',
                Rule::unique('users', 'mobile_number')->ignore($staff?->id),
            ],
            'display_name' => ['nullable', 'string', 'max:120'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
        ];
    }
}
