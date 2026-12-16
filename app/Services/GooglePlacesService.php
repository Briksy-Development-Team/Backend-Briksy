<?php

namespace App\Services;

use App\Models\PropertyListing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GooglePlacesService
{
    private const ENDPOINT = 'https://places.googleapis.com/v1/places:searchNearby';
    private const GEOCODE_ENDPOINT = 'https://maps.googleapis.com/maps/api/geocode/json';

    /** @return array<int, array<string, mixed>> */
    public function nearbyForProperty(PropertyListing $property): array
    {
        $apiKey = (string) config('services.google.maps_api_key');
        if ($apiKey === '') {
            throw new RuntimeException('Google Places API is not configured.');
        }

        $coordinates = $this->coordinatesForProperty($property, $apiKey);
        if ($coordinates === null) return [];

        $cacheKey = sprintf('property-nearby-places:%s:%s:%s', $property->getKey(), $coordinates['latitude'], $coordinates['longitude']);

        return Cache::remember($cacheKey, now()->addHours(6), function () use ($coordinates, $apiKey): array {
            $response = Http::acceptJson()
                ->withHeaders([
                    'X-Goog-Api-Key' => $apiKey,
                    'X-Goog-FieldMask' => implode(',', [
                        'places.id',
                        'places.displayName',
                        'places.formattedAddress',
                        'places.location',
                        'places.primaryType',
                        'places.types',
                        'places.googleMapsUri',
                    ]),
                ])
                ->timeout((int) config('services.google.places_timeout', 8))
                ->post(self::ENDPOINT, [
                    'includedTypes' => [
                        'school', 'preschool', 'child_care_agency',
                        'primary_school', 'secondary_school',
                        'transit_station', 'train_station', 'bus_station',
                        'hospital', 'pharmacy', 'supermarket', 'restaurant',
                    ],
                    'maxResultCount' => 20,
                    'rankPreference' => 'DISTANCE',
                    'locationRestriction' => [
                        'circle' => [
                            'center' => [
                                'latitude' => $coordinates['latitude'],
                                'longitude' => $coordinates['longitude'],
                            ],
                            'radius' => (float) config('services.google.places_radius', 3000),
                        ],
                    ],
                ]);

            $response->throw();

            return collect($response->json('places', []))
                ->map(fn (array $place): ?array => $this->normalize($place, $coordinates))
                ->filter()
                ->values()
                ->all();
        });
    }

    /** @return array<string, mixed>|null */
    private function normalize(array $place, array $coordinates): ?array
    {
        $name = data_get($place, 'displayName.text');
        $location = data_get($place, 'location');
        if (!is_string($name) || !is_array($location) || !isset($location['latitude'], $location['longitude'])) {
            return null;
        }

        $types = array_values(array_filter((array) ($place['types'] ?? []), 'is_string'));
        $primaryType = (string) ($place['primaryType'] ?? ($types[0] ?? 'point_of_interest'));

        return [
            'id' => (string) ($place['id'] ?? md5($name . json_encode($location))),
            'name' => $name,
            'address' => $place['formattedAddress'] ?? null,
            'category' => $this->category($primaryType, $types),
            'type' => $primaryType,
            'distance_km' => round($this->distanceKm($coordinates['latitude'], $coordinates['longitude'], (float) $location['latitude'], (float) $location['longitude']), 2),
            'google_maps_uri' => $place['googleMapsUri'] ?? null,
        ];
    }

    /** @return array{latitude: float, longitude: float}|null */
    private function coordinatesForProperty(PropertyListing $property, string $apiKey): ?array
    {
        if ($property->latitude !== null && $property->longitude !== null) {
            return ['latitude' => (float) $property->latitude, 'longitude' => (float) $property->longitude];
        }

        $address = collect([
            $property->formatted_address,
            $property->full_address,
            $property->address,
            $property->suburb,
            $property->state,
            $property->postcode,
            $property->country ?: 'Australia',
        ])->filter(fn ($value) => is_string($value) && trim($value) !== '')->implode(', ');
        if ($address === '') return null;

        $query = $property->place_id ? ['place_id' => $property->place_id] : ['address' => $address];
        $response = Http::acceptJson()
            ->withQueryParameters([...$query, 'key' => $apiKey])
            ->timeout((int) config('services.google.places_timeout', 8))
            ->get(self::GEOCODE_ENDPOINT);
        if (!$response->successful()) return null;

        $location = $response->json('results.0.geometry.location');
        return is_array($location) && isset($location['lat'], $location['lng'])
            ? ['latitude' => (float) $location['lat'], 'longitude' => (float) $location['lng']]
            : null;
    }

    private function category(string $primaryType, array $types): string
    {
        $allTypes = array_merge([$primaryType], $types);

        return match (true) {
            (bool) array_intersect($allTypes, ['school', 'primary_school', 'secondary_school', 'preschool']) => 'Schools',
            (bool) array_intersect($allTypes, ['child_care_agency', 'child_care']) => 'Child care',
            (bool) array_intersect($allTypes, ['transit_station', 'train_station', 'bus_station']) => 'Transport',
            (bool) array_intersect($allTypes, ['hospital', 'pharmacy']) => 'Health',
            (bool) array_intersect($allTypes, ['supermarket', 'restaurant']) => 'Lifestyle',
            default => 'Other',
        };
    }

    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371;
        $latDelta = deg2rad($lat2 - $lat1);
        $lngDelta = deg2rad($lng2 - $lng1);
        $a = sin($latDelta / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lngDelta / 2) ** 2;

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(max(0, 1 - $a)));
    }
}
