<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class AustralianMobile implements ValidationRule
{
    public static function normalize(?string $value): ?string
    {
        if ($value === null || trim($value) === '') return null;
        $digits = preg_replace('/\D+/', '', trim($value)) ?? '';
        if (str_starts_with($digits, '61')) $digits = substr($digits, 2);
        if (str_starts_with($digits, '0')) $digits = substr($digits, 1);
        if (!preg_match('/^4\d{8}$/', $digits)) return $value;
        return '+61 '.substr($digits, 0, 3).' '.substr($digits, 3, 3).' '.substr($digits, 6, 3);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $raw = trim((string) $value);
        if (preg_match('/[^0-9+\s().-]/', $raw) || substr_count($raw, '+') > 1 || (str_contains($raw, '+') && !str_starts_with($raw, '+')) || preg_match('/^\+?61\s?04/', $raw)) {
            $fail('Please enter a valid Australian mobile number, e.g. 0412 345 678.');
            return;
        }
        $digits = preg_replace('/\D+/', '', (string) $value) ?? '';
        if (str_starts_with($digits, '61')) $digits = substr($digits, 2);
        if (str_starts_with($digits, '0')) $digits = substr($digits, 1);
        if (!preg_match('/^4\d{8}$/', $digits)) $fail('Please enter a valid Australian mobile number, e.g. 0412 345 678.');
    }
}
