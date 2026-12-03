<?php
declare(strict_types=1);
require __DIR__ . '/route.php';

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
$model = routeRequest()['model'];
check($model['vehicles'][0]['startLocation'] === $model['vehicles'][0]['endLocation'], 'Depot differs');
check($model['vehicles'][0]['costPerKilometer'] === 1.0, 'Distance weighting missing');
check(count($model['shipments']) === 4, 'Incorrect sample shipment count');
foreach ($model['shipments'] as $shipment) {
    check(count($shipment['pickups']) === 1 && !isset($shipment['deliveries']) && !isset($shipment['penaltyCost']), 'Incorrect shipment shape');
}

// Synthetic parser fixture. These are not API results and the UI never serves this fixture.
$indices = [2, 0, 3, 1];
$fixture = ['routes' => [[
    'vehicleLabel' => 'demo-vehicle',
    'visits' => array_map(static fn (int $index): array => [
        'shipmentLabel' => PICKUPS[$index]['id'],
        'isPickup' => true,
    ] + ($index === 0 ? [] : ['shipmentIndex' => $index]), $indices),
    'transitions' => array_fill(0, 5, []),
    'metrics' => ['travelDistanceMeters' => 4000, 'travelDuration' => '301.25s'],
    'routePolyline' => ['points' => 'synthetic-polyline'],
]]];
check(array_column(acceptedRoute($fixture)['order'], 'id') === ['P3', 'P1', 'P4', 'P2'], 'Order mapping failed');
rejects(fn () => acceptedRoute($fixture + ['skippedShipments' => [['index' => 1]]]), 'Skipped shipment accepted');
$duplicate = $fixture;
$duplicate['routes'][0]['visits'][1] = $duplicate['routes'][0]['visits'][0];
rejects(fn () => acceptedRoute($duplicate), 'Duplicate pickup accepted');
$incomplete = $fixture;
array_pop($incomplete['routes'][0]['visits']);
rejects(fn () => acceptedRoute($incomplete), 'Incomplete route accepted');
$wrongLabel = $fixture;
$wrongLabel['routes'][0]['visits'][0]['shipmentLabel'] = 'unknown';
rejects(fn () => acceptedRoute($wrongLabel), 'Unexpected pickup accepted');
$noGeometry = $fixture;
unset($noGeometry['routes'][0]['routePolyline']);
rejects(fn () => acceptedRoute($noGeometry), 'Missing geometry accepted');
putenv('POC_ENABLE_OPTIMIZER=0');
rejects('optimizeRoute', 'Disabled optimizer was callable');
echo "PASS: coordinate validation, request shape, fixture route acceptance/rejection, live request guard\n";
