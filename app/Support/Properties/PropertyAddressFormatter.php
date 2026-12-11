<?php

namespace App\Support\Properties;

use App\Models\PropertyListing;

final class PropertyAddressFormatter
{
    public static function format(array|PropertyListing $source, ?string $fallback = null): string
    {
        $value = static function (string $key) use ($source): ?string {
            $raw = is_array($source) ? ($source[$key] ?? null) : $source->{$key};
            $value = is_scalar($raw) ? trim((string) $raw) : '';
            return $value !== '' ? $value : null;
        };

        $line1 = $value('address_line_1') ?: $value('address');
        $line2 = $value('address_line_2');
        $full = $value('formatted_address') ?: $value('full_address');
        $suburb = $value('suburb');
        $state = $value('state');
        $postcode = $value('postcode');

        if ($full && ! $suburb && ! $state && ! $postcode) return self::clean($full);
        if ($line2 && $line1 && preg_match('/^\d+[A-Za-z]?$/', $line2) === 1 && preg_match('/^\d+[A-Za-z]?\s+/', $line1) === 1) {
            $line1 = $line2.'/'.$line1;
        } elseif ($line2) {
            $line1 = $line1 ? $line2.', '.$line1 : $line2;
        }

        $locality = trim(implode(' ', array_values(array_filter([$state, $postcode], static fn (?string $part): bool => filled($part)))));
        $parts = array_values(array_filter([$line1, $suburb, $locality], static fn (?string $part): bool => filled($part)));
        if ($parts !== []) return self::clean(implode(', ', $parts));
        if ($full) return self::clean($full);
        return $fallback ?: 'Untitled Property Draft';
    }

    private static function clean(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', trim($value)) ?? trim($value);
        $value = preg_replace('/\s*,\s*,+/', ', ', $value) ?? $value;
        return trim($value, " ,");
    }
}
