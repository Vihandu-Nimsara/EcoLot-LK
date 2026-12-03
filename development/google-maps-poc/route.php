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

function straightLineMeters(array $from, array $to): float
{
    $latitudeChange = deg2rad($to['lat'] - $from['lat']);
    $longitudeChange = deg2rad($to['lng'] - $from['lng']);
    $a = sin($latitudeChange / 2) ** 2
        + cos(deg2rad($from['lat'])) * cos(deg2rad($to['lat'])) * sin($longitudeChange / 2) ** 2;
    return 6371008.8 * 2 * asin(sqrt(min(1.0, $a)));
}

function shortestSampleLoop(): array
{
    $points = [COUNCIL, ...PICKUPS];
    $matrix = array_map(
        static fn (array $from): array => array_map(
            static fn (array $to): float => straightLineMeters($from, $to),
            $points
        ),
        $points
    );
    $route = shortestMatrixLoop($matrix);
    return [
        'order' => array_map(static fn (int $index): array => $points[$index], $route['order']),
        'meters' => $route['meters'],
    ];
}

/** Index zero is the depot. Each matrix entry is directed. Null means no road connection. */
function shortestMatrixLoop(array $matrix): array
{
    $size = count($matrix);
    if ($size < 2 || $size > count(PICKUPS) + 1 || !array_is_list($matrix)) {
        throw new InvalidArgumentException('The demo supports one to four pickups and one depot.');
    }
    foreach ($matrix as $row) {
        if (!is_array($row) || !array_is_list($row) || count($row) !== $size) {
            throw new InvalidArgumentException('The distance matrix must be square.');
        }
        foreach ($row as $meters) {
            if ($meters !== null && ((!is_float($meters) && !is_int($meters))
                || !is_finite($meters) || $meters < 0)) {
                throw new InvalidArgumentException('Expected non-negative distances in meters or null.');
            }
        }
    }

    $best = ['order' => [], 'meters' => INF];
    searchLoops($matrix, 0, range(1, $size - 1), [], 0.0, $best);
    if ($best['order'] === []) {
        throw new RuntimeException('No complete loop can visit all pickups and return to the council.');
    }
    return $best;
}

function searchLoops(array $matrix, int $current, array $remaining, array $order, float $meters, array &$best): void
{
    if ($remaining === []) {
        $returnMeters = $matrix[$current][0];
        if ($returnMeters !== null && $meters + $returnMeters < $best['meters']) {
            $best = ['order' => $order, 'meters' => $meters + $returnMeters];
        }
        return;
    }

    foreach ($remaining as $index => $next) {
        $leg = $matrix[$current][$next];
        if ($leg === null) {
            continue;
        }
        $unvisited = $remaining;
        unset($unvisited[$index]);
        searchLoops($matrix, $next, $unvisited, [...$order, $next], $meters + $leg, $best);
    }
}
