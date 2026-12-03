<?php
declare(strict_types=1);
require dirname(__DIR__) . '/route.php';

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
            'confirm' => [
                'lat' => coordinate($_POST['lat'] ?? null, 90, 'latitude'),
                'lng' => coordinate($_POST['lng'] ?? null, 180, 'longitude'),
            ],
            'optimize' => optimizeRoute(),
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

$mapKey = getenv('POC_ENABLE_MAP') === '1' ? (getenv('GOOGLE_MAPS_BROWSER_KEY') ?: '') : '';
$optimizeEnabled = getenv('POC_ENABLE_OPTIMIZER') === '1';
$client = json_encode(['council' => COUNCIL, 'pickups' => PICKUPS, 'csrf' => $_SESSION['csrf']],
    JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>EcoLot LK Maps Proof of Concept</title>
<style>
body { font: 1rem/1.5 system-ui, sans-serif; max-width: 62rem; margin: 2rem auto; padding: 0 1rem; color: #172923; }
section { margin-block: 2rem; }
form { display: flex; flex-wrap: wrap; align-items: end; gap: .75rem; }
label { display: grid; gap: .25rem; }
button, input { font: inherit; padding: .45rem; }
.map { height: min(55vh, 24rem); margin-block: 1rem; border: 1px solid #ccd5ce; border-radius: .5rem; }
a { color: #145d4c; }
</style>
</head>
<body>
<h1>EcoLot LK Maps Proof of Concept</h1>
<p id="map-status" role="status"><?= $mapKey === '' ? 'Google Maps is disabled. Coordinate validation works offline.' : 'Loading Google Maps…' ?></p>
<section>
<h2>Pickup location confirmation</h2>
<p>Enter independently obtained coordinates or use your location while at the pickup point.</p>
<form id="location-form">
    <label>Latitude <input id="lat" name="lat" type="number" step="any" min="-90" max="90" required></label>
    <label>Longitude <input id="lng" name="lng" type="number" step="any" min="-180" max="180" required></label>
    <button id="geolocate" type="button">Use My Location</button>
    <button type="submit">Confirm Pickup Location</button>
</form>
<p id="location-status" role="status"></p>
<div class="map" id="location-map" aria-label="Pickup location map" <?= $mapKey === '' ? 'hidden' : '' ?>></div>
</section>
<section>
<h2>Closed-loop route optimization</h2>
<p>One sample collector and vehicle. Start and return at Colombo Town Hall. Pickup points are public landmarks.</p>
<h3>Original pickup order</h3>
<ol>
<?php foreach (PICKUPS as $pickup): ?>
    <li><?= escape($pickup['name']) ?></li>
<?php endforeach; ?>
</ol>
<button type="button" id="optimize" <?= $optimizeEnabled ? '' : 'disabled' ?>>Optimize Sample Route</button>
<p id="route-status" role="status"><?= $optimizeEnabled ? 'Each optimization attempt calls Google and may incur charges.' : 'Live optimization is disabled until approved.' ?></p>
<div class="map" id="route-map" aria-label="Council and pickup route map" <?= $mapKey === '' ? 'hidden' : '' ?>></div>
<div id="route-result" hidden>
    <p id="route-metrics"></p>
    <p>Route data from Google Maps</p>
    <h3>Optimized pickup order</h3>
    <ol id="optimized-order"></ol>
    <p id="return-navigation"></p>
</div>
</section>
<script type="application/json" id="poc-config"><?= $client ?></script>
<script src="poc.js"></script>
<?php if ($mapKey !== ''): ?>
<script async src="https://maps.googleapis.com/maps/api/js?key=<?= rawurlencode($mapKey) ?>&amp;loading=async&amp;callback=initMaps" onerror="mapUnavailable()"></script>
<?php endif; ?>
</body>
</html>
