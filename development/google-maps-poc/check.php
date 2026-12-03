<?php
declare(strict_types=1);
require __DIR__ . '/route.php';
require __DIR__ . '/google-roads.php';
require __DIR__ . '/google-address.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function rejects(callable $call, string $message): void
{
    try {
        $call();
    } catch (RuntimeException | InvalidArgumentException) {
        return;
    }
    throw new RuntimeException($message);
}

check(coordinate('6.91585', 90, 'latitude') === 6.91585, 'Valid latitude rejected');
foreach ([null, [], '', 'north', '1e999', -91, NAN] as $input) {
    rejects(fn () => coordinate($input, 90, 'latitude'), 'Invalid latitude accepted');
}
rejects(fn () => coordinate(181, 180, 'longitude'), 'Invalid longitude accepted');
$route = shortestSampleLoop();
$ids = array_column($route['order'], 'id');
sort($ids);
check($ids === array_column(PICKUPS, 'id'), 'Route must visit every pickup once');
$expected = 0.0;
$previous = COUNCIL;
foreach ([...$route['order'], COUNCIL] as $stop) {
    $expected += straightLineMeters($previous, $stop);
    $previous = $stop;
}
check(abs($route['meters'] - $expected) < 0.001, 'Route must include return to council');
check(abs($route['meters'] - 4133.42) < 0.02, 'Unexpected minimum for sample coordinates');
// Handwritten test data. Distances differ by direction, as they can on one-way roads.
$directed = [[0, 10, 2], [3, 0, null], [9, 4, 0]];
check(shortestMatrixLoop($directed) === ['order' => [2, 1], 'meters' => 9.0], 'Directed matrix loop failed');
rejects(fn () => shortestMatrixLoop([[0, 2], [null, 0]]), 'Unreachable return was accepted');
rejects(fn () => shortestMatrixLoop([[0, 2], [0]]), 'Invalid matrix was accepted');
check(googleDistanceFromResponse('{"routes":[{"distanceMeters":123}]}') === 123, 'Unable to read Google distance');
check(googleDistanceFromResponse('{}') === null, 'No route must be unreachable');
rejects(fn () => googleDistanceFromResponse('{"routes":[{}]}'), 'Missing road distance was accepted');
$suggestion = addressSuggestion('{"results":[{"formattedAddress":"Sample","location":{"latitude":6.9,"longitude":79.8},"granularity":"ROOFTOP"}]}');
check($suggestion['pickupSuggestion']['lat'] === 6.9 && $suggestion['precision'] === 'Property-level match', 'Address suggestion parser failed');
check(addressSuggestion('{"results":[]}') === null, 'Empty lookup should permit a road retry');
$town = addressSuggestion('{"results":[{"formattedAddress":"Sample town","location":{"latitude":6.3,"longitude":80.8},"granularity":"APPROXIMATE"}]}');
check($town['previewPoint']['lat'] === 6.3 && $town['pickupSuggestion'] === null, 'Town result must only center the map');
check(withoutHouseNumber('197/B 2nd Lane, Example Town') === '2nd Lane, Example Town', 'House number was not removed');
check(withoutHouseNumber('2nd Lane, Example Town') === '2nd Lane, Example Town', 'Ordinal road name was changed');
$road = addressSuggestion('{"results":[{"types":["route"],"location":{"latitude":6.3,"longitude":80.8},"granularity":"GEOMETRIC_CENTER"}]}');
check($road['level'] === 'road' && $road['pickupSuggestion'] === null, 'Road result must only center the map');
check($town['level'] === 'area', 'Town must be classified as area only');
echo "PASS: coordinate validation and closed-loop sample optimization
";
