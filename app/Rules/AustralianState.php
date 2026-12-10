<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class AustralianState implements ValidationRule
{
    public const OPTIONS = ['NSW', 'VIC', 'QLD', 'WA', 'SA', 'TAS', 'ACT', 'NT'];
    private const NAMES = ['NEW SOUTH WALES' => 'NSW', 'VICTORIA' => 'VIC', 'QUEENSLAND' => 'QLD', 'WESTERN AUSTRALIA' => 'WA', 'SOUTH AUSTRALIA' => 'SA', 'TASMANIA' => 'TAS', 'AUSTRALIAN CAPITAL TERRITORY' => 'ACT', 'NORTHERN TERRITORY' => 'NT'];

    public static function normalize(?string $value): ?string
    {
        $value = strtoupper(trim((string) $value));
        return self::NAMES[$value] ?? (in_array($value, self::OPTIONS, true) ? $value : ($value === '' ? null : $value));
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!in_array(self::normalize((string) $value), self::OPTIONS, true)) $fail('Please select a valid Australian state or territory.');
    }
}
