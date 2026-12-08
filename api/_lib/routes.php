<?php
/**
 * Google Routes API client.
 *
 * Uses the "Compute Routes" endpoint:
 *   POST https://routes.googleapis.com/directions/v2:computeRoutes
 *
 * Why:
 *   - Accepts address strings directly (no separate Geocoding call needed)
 *   - Returns actual driving distance, not straight-line
 *   - Latest generation API (Distance Matrix Legacy is being deprecated)
 *
 * Cost control:
 *   - Minimal field mask (routes.distanceMeters only) — cheapest tier
 *   - TRAFFIC_UNAWARE routing (we don't need real-time traffic for distance)
 *
 * Docs: https://developers.google.com/maps/documentation/routes/compute_route_directions
 */

declare(strict_types=1);

require_once MSG_LIB_DIR . '/http.php';

class RoutesApi
{
    private string $apiKey;
    private string $endpoint = 'https://routes.googleapis.com/directions/v2:computeRoutes';

    public function __construct()
    {
        $this->apiKey = config_required('GOOGLE_MAPS_API_KEY');
    }

    /**
     * Compute driving distance between two addresses.
     *
     * @param string $origin       Origin address or postcode (e.g. "YO15 3QY, UK")
     * @param string $destination  Destination address or postcode
     *
     * @return array {
     *   ok:           bool,
     *   distanceMiles: ?int,    // null if ok=false
     *   error:        ?string,  // reason if ok=false
     * }
     */
    public function computeDistance(string $origin, string $destination): array
    {
        $body = [
            'origin'            => ['address' => $origin],
            'destination'       => ['address' => $destination],
            'travelMode'        => 'DRIVE',
            'routingPreference' => 'TRAFFIC_UNAWARE', // we only care about distance
            'units'             => 'IMPERIAL',
            'languageCode'      => 'en-GB',
            'regionCode'        => 'GB',
        ];

        $headers = [
            'X-Goog-Api-Key: ' . $this->apiKey,
            'X-Goog-FieldMask: routes.distanceMeters',
        ];

        $res = http_request('POST', $this->endpoint, $headers, $body, 12);

        if (!$res['ok']) {
            $reason = $this->extractGoogleError($res);
            log_error('routes.compute', 'Google Routes API failed', [
                'status' => $res['status'], 'reason' => $reason, 'raw' => $res['raw'],
            ]);
            return ['ok' => false, 'distanceMiles' => null, 'error' => $reason];
        }

        $routes = $res['data']['routes'] ?? [];
        if (empty($routes) || !isset($routes[0]['distanceMeters'])) {
            log_error('routes.compute', 'No route found', ['origin' => $origin, 'destination' => $destination]);
            return ['ok' => false, 'distanceMiles' => null, 'error' => 'no_route_found'];
        }

        $meters = (int) $routes[0]['distanceMeters'];
        // 1 metre = 0.000621371 miles. Round to nearest whole mile.
        $miles = (int) round($meters * 0.000621371);

        return ['ok' => true, 'distanceMiles' => $miles, 'error' => null];
    }

    /**
     * Extract a sensible error reason from a Google API error response.
     */
    private function extractGoogleError(array $res): string
    {
        if (isset($res['data']['error']['message'])) {
            return 'google_api: ' . $res['data']['error']['message'];
        }
        return 'google_api_http_' . $res['status'];
    }
}
