<?php
declare(strict_types=1);

function googleRoadLoop(string $demoKey): array
{
    if (!extension_loaded('curl')) {
        throw new RuntimeException('Enable the PHP cURL extension for the road-distance demo.');
    }

    $points = [COUNCIL, ...PICKUPS];
    $matrix = [];
    foreach ($points as $originIndex => $origin) {
        foreach ($points as $destinationIndex => $destination) {
            $matrix[$originIndex][$destinationIndex] = $originIndex === $destinationIndex
                ? 0
                : googleRoadDistance($origin, $destination, $demoKey);
        }
    }
    $route = shortestMatrixLoop($matrix);

    return [
        'order' => array_map(static fn (int $index): array => $points[$index], $route['order']),
        'meters' => $route['meters'],
        'roadDistance' => true,
    ];
}

function googleRoadDistance(array $origin, array $destination, string $demoKey): ?int
{
    $waypoint = static fn (array $point): array => [
        'location' => ['latLng' => ['latitude' => $point['lat'], 'longitude' => $point['lng']]],
    ];
    $curl = curl_init('https://routes.googleapis.com/directions/v2:computeRoutes');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-Goog-Api-Key: ' . $demoKey,
            'X-Goog-FieldMask: routes.distanceMeters',
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'origin' => $waypoint($origin),
            'destination' => $waypoint($destination),
            'travelMode' => 'DRIVE',
            'routingPreference' => 'TRAFFIC_UNAWARE',
        ], JSON_THROW_ON_ERROR),
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($body === false) {
        throw new RuntimeException('Google Routes could not be reached. Check your connection and try again.');
    }
    if ($status === 429) {
        throw new RuntimeException('The Google Maps demo quota was reached. Try again when it resets.');
    }
    if (in_array($status, [400, 401, 403], true)) {
        throw new RuntimeException('Google Routes rejected the request. Check that the demo key supports Compute Routes.');
    }
    if ($status !== 200) {
        throw new RuntimeException("Google Routes returned HTTP {$status}.");
    }

    return googleDistanceFromResponse($body);
}

function googleDistanceFromResponse(string $body): ?int
{
    $response = json_decode($body, true);
    if (!is_array($response)) {
        throw new RuntimeException('Google returned an unreadable route response.');
    }
    $routes = $response['routes'] ?? [];
    if ($routes === []) {
        return null;
    }
    $meters = $routes[0]['distanceMeters'] ?? null;
    if (!is_int($meters) || $meters < 0) {
        throw new RuntimeException('Google returned an invalid driving distance.');
    }
    return $meters;
}
