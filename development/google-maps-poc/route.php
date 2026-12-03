<?php
declare(strict_types=1);

const COUNCIL = ['name' => 'Colombo Town Hall', 'lat' => 6.9158500, 'lng' => 79.8637861];
const PICKUPS = [
    ['id' => 'P1', 'name' => 'Independence Memorial Hall', 'lat' => 6.904167, 'lng' => 79.867500],
    ['id' => 'P2', 'name' => 'Gangaramaya Temple', 'lat' => 6.91639, 'lng' => 79.85639],
    ['id' => 'P3', 'name' => 'Colombo National Museum', 'lat' => 6.91000, 'lng' => 79.86083],
    ['id' => 'P4', 'name' => 'Viharamahadevi Park', 'lat' => 6.91389, 'lng' => 79.86056],
];

function coordinate(mixed $value, int $limit, string $name): float
{
    if ((!is_string($value) && !is_int($value) && !is_float($value)) || !is_numeric($value)) {
        throw new InvalidArgumentException("Enter a numeric {$name}.");
    }
    $number = (float) $value;
    if (!is_finite($number) || abs($number) > $limit) {
        throw new InvalidArgumentException(ucfirst($name) . " must be between -{$limit} and {$limit}.");
    }
    return $number;
}

function googlePoint(array $point): array
{
    return ['latitude' => $point['lat'], 'longitude' => $point['lng']];
}

function routeRequest(): array
{
    return [
        'timeout' => '15s',
        'considerRoadTraffic' => false,
        'populatePolylines' => true,
        'model' => [
            'shipments' => array_map(static fn (array $pickup): array => [
                'label' => $pickup['id'],
                'pickups' => [['arrivalLocation' => googlePoint($pickup)]],
            ], PICKUPS),
            'vehicles' => [[
                'label' => 'demo-vehicle',
                'travelMode' => 'DRIVING',
                'startLocation' => googlePoint(COUNCIL),
                'endLocation' => googlePoint(COUNCIL),
                'costPerKilometer' => 1.0,
            ]],
        ],
    ];
}

function acceptedRoute(array $response): array
{
    $routes = $response['routes'] ?? [];
    if (($response['skippedShipments'] ?? []) !== [] || !is_array($routes) || count($routes) !== 1 || !is_array($routes[0] ?? null)) {
        throw new RuntimeException('Google did not return one complete route. A pickup may be unreachable or skipped.');
    }
    $route = $routes[0];
    $visits = $route['visits'] ?? [];
    $transitions = $route['transitions'] ?? [];
    if (($route['vehicleIndex'] ?? 0) !== 0 || ($route['vehicleLabel'] ?? '') !== 'demo-vehicle'
        || !is_array($visits) || !array_is_list($visits) || count($visits) !== count(PICKUPS)
        || !is_array($transitions) || !array_is_list($transitions) || count($transitions) !== count(PICKUPS) + 1) {
        throw new RuntimeException('Google returned an unexpected vehicle, pickup count or number of route legs.');
    }

    $order = [];
    foreach ($visits as $visit) {
        if (!is_array($visit)) {
            throw new RuntimeException('Google returned an unreadable pickup.');
        }
        // Protobuf JSON can omit a zero-valued shipment or visit-request index.
        $index = $visit['shipmentIndex'] ?? 0;
        if (!is_int($index) || !isset(PICKUPS[$index]) || isset($order[$index])
            || ($visit['shipmentLabel'] ?? '') !== PICKUPS[$index]['id']
            || ($visit['isPickup'] ?? false) !== true || ($visit['visitRequestIndex'] ?? 0) !== 0) {
            throw new RuntimeException('Google returned a duplicate, unexpected or invalid pickup.');
        }
        $order[$index] = PICKUPS[$index];
    }

    $meters = $route['metrics']['travelDistanceMeters'] ?? null;
    $duration = $route['metrics']['travelDuration'] ?? '';
    $polyline = $route['routePolyline']['points'] ?? '';
    if (!is_int($meters) || $meters <= 0 || !is_string($duration)
        || !preg_match('/^([0-9]+(?:\.[0-9]{1,9})?)s$/D', $duration, $match)
        || (float) $match[1] <= 0 || !is_string($polyline) || $polyline === '') {
        throw new RuntimeException('Google did not return usable route distance, driving duration and geometry.');
    }
    return [
        'order' => array_values($order),
        'meters' => $meters,
        'seconds' => (float) $match[1],
        'polyline' => $polyline,
    ];
}

function optimizeRoute(): array
{
    if (getenv('POC_ENABLE_OPTIMIZER') !== '1') {
        throw new RuntimeException('Live optimization is disabled. Enable it only after approval.');
    }
    $project = getenv('GOOGLE_CLOUD_PROJECT') ?: '';
    $token = getenv('GOOGLE_OAUTH_ACCESS_TOKEN') ?: '';
    if (!preg_match('/^(?:[a-z][a-z0-9-]{4,28}[a-z0-9]|[0-9]+)$/D', $project)
        || $token === '' || preg_match('/\s/', $token)) {
        throw new RuntimeException('Set the Google Cloud project and a current OAuth access token, then restart the local server.');
    }
    if (!extension_loaded('curl')) {
        throw new RuntimeException('Enable the PHP cURL extension.');
    }

    $curl = curl_init("https://routeoptimization.googleapis.com/v1/projects/{$project}:optimizeTours");
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token,
            'X-Goog-User-Project: ' . $project,
        ],
        CURLOPT_POSTFIELDS => json_encode(routeRequest(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($body === false) {
        throw new RuntimeException(curl_errno($curl) === CURLE_OPERATION_TIMEDOUT
            ? 'Google timed out. You can retry.'
            : 'Could not connect to Google. Check the network and retry.');
    }
    if ($status !== 200) {
        throw new RuntimeException(match ($status) {
            401 => 'Google rejected the OAuth token. Refresh it and restart PHP.',
            403 => 'Google denied access. Check IAM, project billing and API enablement.',
            429 => 'Google quota was exceeded. Wait before retrying and check the project quota.',
            400 => 'Google rejected the sample request. Check the project and route inputs.',
            default => "Google returned HTTP {$status}. Try again later.",
        });
    }
    $response = json_decode($body, true);
    if (!is_array($response)) {
        throw new RuntimeException('Google returned an unreadable response.');
    }
    return acceptedRoute($response);
}
