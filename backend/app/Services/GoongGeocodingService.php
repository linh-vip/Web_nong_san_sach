<?php

/*
 * Resolve customer-entered delivery addresses to coordinates used by shipping calculations.
 */

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoongGeocodingService
{
    public function __construct(private GoongRequestRateLimiter $rateLimiter)
    {
    }

    /**
     * Geocode a full address on the server so clients cannot submit fabricated coordinates.
     *
     * @return array{latitude: float, longitude: float}
     */
    public function geocode(string $address, ?int $customerId = null): array
    {
        // Định vị phải được thực hiện qua thông tin cấu hình phía máy chủ.
        $apiKey = config('services.goong.api_key');
        $endpoint = config('services.goong.geocoding_url');

        if (! is_string($apiKey) || $apiKey === '' || ! is_string($endpoint) || $endpoint === '') {
            throw new RuntimeException('Goong Geocoding is not configured.');
        }

        if ($customerId !== null) {
            $this->rateLimiter->consumeForCustomer($customerId);
        }

        $response = Http::acceptJson()
            ->timeout(10)
            ->get($endpoint, [
                'address' => $address,
                'api_key' => $apiKey,
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Goong Geocoding returned HTTP status '.$response->status().'.');
        }

        // Đọc tọa độ của kết quả đầu tiên do Goong trả về.
        $location = $response->json('results.0.geometry.location');
        $latitude = is_array($location) ? ($location['lat'] ?? null) : null;
        $longitude = is_array($location) ? ($location['lng'] ?? null) : null;

        // Kiểm tra cả kiểu dữ liệu và giới hạn kinh/vĩ độ trước khi trả về.
        if (
            ! is_numeric($latitude)
            || ! is_numeric($longitude)
            || (float) $latitude < -90
            || (float) $latitude > 90
            || (float) $longitude < -180
            || (float) $longitude > 180
        ) {
            throw new RuntimeException('Goong Geocoding did not return valid coordinates.');
        }

        return [
            'latitude' => (float) $latitude,
            'longitude' => (float) $longitude,
        ];
    }
}
