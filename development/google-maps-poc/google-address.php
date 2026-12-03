<?php
declare(strict_types=1);

function lookupAddress(mixed $input, string $demoKey): array
{
    if (!is_string($input) || strlen(trim($input)) < 5 || strlen($input) > 500) {
        throw new InvalidArgumentException('Enter a street address with its town and postal code if known.');
    }
    if ($demoKey === '' || !extension_loaded('curl')) {
        throw new RuntimeException('Address lookup requires the Maps Demo Key and PHP cURL.');
    }
    $address = trim($input);
    $match = requestAddressSuggestion($address, $demoKey);
    $roadAddress = withoutHouseNumber($address);
    if (($match['level'] ?? 'area') === 'area' && $roadAddress !== $address) {
        $roadMatch = requestAddressSuggestion($roadAddress, $demoKey, false);
        if (($roadMatch['level'] ?? '') === 'road') {
            return $roadMatch;
        }
        $match ??= $roadMatch;
    }

    return $match ?? throw new InvalidArgumentException(
        'No address match. Add the town or postal code, or use your device location.'
    );
}

function withoutHouseNumber(string $address): string
{
    // Keep ordinal road names such as “2nd Lane” intact.
    return preg_replace('/^\d+(?:[\/\-]\p{L}[\p{L}\d]*|[\/\-]\d+|[a-z])?[,\s]+(?=\S)/iu', '', $address)
        ?? $address;
}

function requestAddressSuggestion(string $input, string $demoKey, bool $allowProperty = true): ?array
{
    $url = 'https://geocode.googleapis.com/v4/geocode/address/'
        . rawurlencode(trim($input)) . '?regionCode=LK';
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => [
            'X-Goog-Api-Key: ' . $demoKey,
            'X-Goog-FieldMask: results.formattedAddress,results.location,results.granularity,results.types',
        ],
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($status === 429) {
        throw new RuntimeException('The Google demo quota was reached. Use your device location or try later.');
    }
    if ($body === false || $status !== 200) {
        throw new RuntimeException('Google address lookup failed. Check connectivity and the Demo Key, or use your device location.');
    }
    return addressSuggestion($body, $allowProperty);
}

function addressSuggestion(string $body, bool $allowProperty = true): ?array
{
    $response = json_decode($body, true);
    if (!is_array($response)) {
        throw new RuntimeException('Google returned an unreadable address result.');
    }
    $match = $response['results'][0] ?? null;
    if (!is_array($match)) {
        return null;
    }
    $types = $match['types'] ?? [];
    $roadMatch = array_intersect(['route', 'street_address', 'intersection'], $types) !== [];
    $areaMatch = array_intersect(['locality', 'sublocality', 'political', 'postal_code'], $types) !== [];
    $propertyMatch = $allowProperty && !$areaMatch && !in_array('route', $types, true)
        && ($match['granularity'] ?? '') === 'ROOFTOP';
    $level = $propertyMatch ? 'property' : ($roadMatch ? 'road' : 'area');
    $point = [
        'lat' => coordinate($match['location']['latitude'] ?? null, 90, 'latitude'),
        'lng' => coordinate($match['location']['longitude'] ?? null, 180, 'longitude'),
    ];
    return [
        'address' => $match['formattedAddress'] ?? '',
        'level' => $level,
        'precision' => match ($level) {
            'property' => 'Property-level match',
            'road' => 'Road-level match',
            default => 'Area-level match',
        },
        'previewPoint' => $point,
        'pickupSuggestion' => $propertyMatch ? $point : null,
    ];
}
