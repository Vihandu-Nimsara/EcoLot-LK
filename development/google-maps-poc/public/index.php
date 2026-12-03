<?php
declare(strict_types=1);
require dirname(__DIR__) . '/route.php';
require dirname(__DIR__) . '/google-roads.php';
require dirname(__DIR__) . '/google-address.php';

$demoKey = trim(getenv('GOOGLE_MAPS_DEMO_KEY') ?: '');
$roadMode = $demoKey !== '';

session_name('ecolot_maps_poc');
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict', 'use_strict_mode' => true]);
header('Cache-Control: no-store');
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    try {
        $csrf = $_POST['csrf'] ?? '';
        if (!is_string($csrf) || !hash_equals($_SESSION['csrf'], $csrf)) {
            http_response_code(403);
            throw new RuntimeException('Session check failed. Reload the page and try again.');
        }
        $result = match ($_POST['action'] ?? '') {
            'address' => lookupAddress($_POST['address'] ?? null, $demoKey),
            'confirm' => [
                'lat' => coordinate($_POST['lat'] ?? null, 90, 'latitude'),
                'lng' => coordinate($_POST['lng'] ?? null, 180, 'longitude'),
            ],
            'optimize' => $roadMode ? googleRoadLoop($demoKey) : shortestSampleLoop(),
            default => throw new InvalidArgumentException('Unknown action.'),
        };
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } catch (InvalidArgumentException | RuntimeException $error) {
        if (http_response_code() !== 403) {
            http_response_code($error instanceof InvalidArgumentException ? 422 : 503);
        }
        echo json_encode(['error' => $error->getMessage()]);
    }
    exit;
}

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

$mapKey = getenv('POC_ENABLE_MAP') === '1' ? ($demoKey ?: (getenv('GOOGLE_MAPS_BROWSER_KEY') ?: '')) : '';
$client = json_encode(['council' => COUNCIL, 'pickups' => PICKUPS, 'csrf' => $_SESSION['csrf']],
    JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>EcoLot LK Maps Proof of Concept</title>
<link rel="stylesheet" href="poc.css">
</head>
<body>
<header class="topbar">
    <a class="brand" href="#route"><span class="brand-mark" aria-hidden="true">E</span> EcoLot <small>LK</small></a>
    <nav aria-label="Demo sections">
        <a href="#route">Collection route</a>
        <a href="#pickup">Pickup location</a>
    </nav>
</header>
<main>
<h1>Collection route planner</h1>
<p class="subtitle">Plan a collection round in Colombo and confirm pickup locations.</p>
<p class="status map-status" id="map-status" role="status"><?= $mapKey === '' ? 'Map display is off. Route planning and coordinate confirmation are available.' : 'Loading Google Maps…' ?></p>

<section id="route" class="workspace route-workspace" aria-labelledby="route-title" <?= $mapKey === '' ? 'data-map-disabled' : '' ?>>
    <div class="panel">
        <h2 id="route-title">Colombo collection</h2>
        <p class="subtitle">4 pickups · Starts and ends at Town Hall</p>
        <div class="depot"><span aria-hidden="true">◆</span><div><small>Start and return</small><strong>Colombo Town Hall</strong></div></div>
        <div id="original-order">
            <h3>Pickup list</h3>
            <ol class="stops">
            <?php foreach (PICKUPS as $pickup): ?>
                <li><?= escape($pickup['name']) ?></li>
            <?php endforeach; ?>
            </ol>
        </div>
        <div id="route-result" hidden>
            <p class="route-metrics" id="route-metrics"></p>
            <h3>Optimized pickup order</h3>
            <ol class="stops" id="optimized-order"></ol>
            <p id="return-navigation"></p>
        </div>
        <button type="button" class="primary full" id="optimize">Optimize Sample Route</button>
        <p class="status" id="route-status" role="status"><?= $roadMode ? 'Uses Google Maps driving distances for 20 directed legs.' : 'Offline mode uses straight-line distances.' ?></p>
    </div>
    <div class="map-frame" <?= $mapKey === '' ? 'hidden' : '' ?>>
        <div class="map" id="route-map" aria-label="Council and pickup route map"></div>
    </div>
</section>

<section id="pickup" class="workspace" aria-labelledby="pickup-title" <?= $mapKey === '' ? 'data-map-disabled' : '' ?>>
    <div class="panel">
        <h2 id="pickup-title">Confirm a pickup location</h2>
        <p class="subtitle">Tap the pickup entrance on the map, then drag the pin to adjust it. Use My Location when you’re at the gate.</p>
        <?php if ($demoKey !== ''): ?>
        <form id="address-form">
            <label>Street address <input name="address" required minlength="5" maxlength="500" placeholder="Town Hall, Colombo 00700, Sri Lanka"></label>
            <button type="submit" class="secondary full">Find Address</button>
        </form>
        <p class="hint">Use a public address in this demo. Address lookup sends your entry to Google Maps.</p>
        <p class="status" id="address-status" role="status"></p>
        <?php endif; ?>
        <form id="location-form">
            <button id="geolocate" class="secondary full" type="button">◎ &nbsp; Use My Location</button>
            <div class="coordinate-fields">
                <label>Latitude <input id="lat" name="lat" type="number" step="any" min="-90" max="90" required></label>
                <label>Longitude <input id="lng" name="lng" type="number" step="any" min="-180" max="180" required></label>
            </div>
            <button type="submit" class="primary full">Confirm Pickup Location</button>
        </form>
        <p class="status" id="location-status" role="status"></p>
    </div>
    <div class="map-frame" <?= $mapKey === '' ? 'hidden' : '' ?>>
        <div class="map" id="location-map" aria-label="Pickup location map"></div>
    </div>
</section>
</main>
<script type="application/json" id="poc-config"><?= $client ?></script>
<script src="poc.js"></script>
<?php if ($mapKey !== ''): ?>
<script async src="https://maps.googleapis.com/maps/api/js?key=<?= rawurlencode($mapKey) ?>&amp;loading=async&amp;callback=initMaps" onerror="mapUnavailable()"></script>
<?php endif; ?>
</body>
</html>
