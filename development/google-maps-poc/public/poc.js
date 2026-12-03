'use strict';

const byId = (id) => document.getElementById(id);
const { council, pickups, csrf } = JSON.parse(byId('poc-config').textContent);
let locationMap;
let routeMap;
let locationMarker;
let routeMarkers = [];
let routeLine;
let markerLibrary;
let confirmedPoint;
let stopLocationLookup;
let result;

function mapUnavailable() {
    byId('map-status').textContent = 'Google Maps could not load. Check API enablement, key, referrer and billing.';
    locationMap = undefined;
    routeMap = undefined;
}
window.gm_authFailure = mapUnavailable;

async function initMaps() {
    try {
        const { Map } = await google.maps.importLibrary('maps');
        markerLibrary = await google.maps.importLibrary('marker');
        const options = { center: council, zoom: 14, mapId: 'DEMO_MAP_ID' };
        locationMap = new Map(byId('location-map'), options);
        locationMap.addListener('click', ({ latLng }) => {
            if (!latLng) return;
            setPickupPoint(latLng.toJSON());
            byId('location-status').textContent = 'Pin placed. Check the pickup entrance and confirm.';
        });
        routeMap = new Map(byId('route-map'), options);
        byId('map-status').textContent = '';
        updateLocationMarker();
        drawRoute();
    } catch {
        mapUnavailable();
    }
}

function updateLocationMarker() {
    if (!locationMap) return;
    const lat = byId('lat').valueAsNumber;
    const lng = byId('lng').valueAsNumber;
    if (!Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180) {
        if (locationMarker) locationMarker.map = null;
        return;
    }
    const point = confirmedPoint ?? { lat, lng };
    if (!locationMarker) {
        locationMarker = new markerLibrary.AdvancedMarkerElement({
            title: 'Pickup location. Drag to adjust.',
            gmpDraggable: true,
        });
        locationMarker.addEventListener('gmp-dragstart', () => stopLocationLookup?.());
        locationMarker.addEventListener('gmp-dragend', () => {
            const position = locationMarker.position;
            if (!position) return;
            setPickupPoint(position.toJSON?.() ?? position);
            byId('location-status').textContent = 'Pin moved. Confirm the pickup entrance.';
        });
    }
    locationMarker.position = point;
    locationMarker.map = locationMap;
    locationMap.panTo(point);
}

function stopPin(glyphText, label, isDepot = false) {
    const pin = document.createElement('div');
    pin.className = isDepot ? 'stop-pin stop-pin--depot' : 'stop-pin';
    const glyph = document.createElement('span');
    glyph.className = 'pin-glyph';
    glyph.textContent = glyphText;
    const caption = document.createElement('span');
    caption.className = 'pin-label';
    caption.textContent = label;
    pin.append(glyph, caption);
    return pin;
}

function drawRoute() {
    if (!routeMap) return;
    routeMarkers.forEach((marker) => { marker.map = null; });
    routeLine?.setMap(null);
    const bounds = new google.maps.LatLngBounds();
    const stops = [council, ...(result?.order ?? pickups)];
    routeMarkers = stops.map((position, index) => {
        bounds.extend(position);
        const isDepot = index === 0;
        const marker = new markerLibrary.AdvancedMarkerElement({
            map: routeMap, position, title: position.name, anchorTop: '-50%',
        });
        marker.append(stopPin(isDepot ? 'C' : String(index), position.name, isDepot));
        return marker;
    });
    if (result && !result.roadDistance) {
        routeLine = new google.maps.Polyline({
            map: routeMap, path: [...stops, council], strokeColor: '#15744f', strokeWeight: 5,
        });
    }
    routeMap.fitBounds(bounds, 45);
}

async function post(action, fields = {}) {
    const response = await fetch('./', { method: 'POST', body: new URLSearchParams({ action, csrf, ...fields }) });
    const data = await response.json();
    if (!response.ok) throw new Error(data.error ?? 'The request failed.');
    return data;
}

function locationChanged() {
    stopLocationLookup?.();
    confirmedPoint = undefined;
    byId('location-status').textContent = '';
    updateLocationMarker();
}

function setPickupPoint(point) {
    byId('lat').value = point?.lat ?? '';
    byId('lng').value = point?.lng ?? '';
    locationChanged();
}

byId('address-form')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const button = event.submitter;
    const status = byId('address-status');
    button.disabled = true;
    stopLocationLookup?.();
    status.textContent = 'Looking up the address…';
    try {
        const point = await post('address', { address: new FormData(form).get('address') });
        setPickupPoint(point.pickupSuggestion);
        if (locationMap) {
            locationMap.setCenter(point.previewPoint);
            locationMap.setZoom({ property: 18, road: 17, area: 15 }[point.level]);
        }
        const matchedAddress = point.address ? ` · ${point.address}` : '';
        const instruction = {
            property: 'Check the pickup entrance before confirming.',
            road: 'The house number is unverified. Tap the pickup entrance on the map.',
            area: 'Google only found the area. Try a nearby landmark, tap the entrance, or use My Location at the gate.',
        };
        status.textContent = `Google Maps · ${point.precision}${matchedAddress}. ${instruction[point.level]}`;
    } catch (error) {
        status.textContent = error.message;
    } finally {
        button.disabled = false;
    }
});

byId('location-form').addEventListener('input', locationChanged);
byId('geolocate').addEventListener('click', (event) => {
    const status = byId('location-status');
    const button = event.currentTarget;
    const geolocation = navigator.geolocation;
    if (!geolocation) {
        status.textContent = 'Device location is unavailable. Tap the map or enter coordinates manually.';
        return;
    }

    const maximumAccuracyMeters = 50;
    let bestAccuracy = Infinity;
    let active = true;
    button.disabled = true;
    status.textContent = 'Looking for a fresh location reading…';

    const finish = (message) => {
        stopLocationLookup();
        status.textContent = message;
    };
    const timer = setTimeout(() => {
        const message = Number.isFinite(bestAccuracy)
            ? `Best reading was about ±${Math.ceil(bestAccuracy)} m. Tap the pickup entrance or try from your phone at the gate.`
            : 'No location reading arrived. Check location permissions or tap the pickup entrance on the map.';
        finish(message);
    }, 12000);
    const watchId = geolocation.watchPosition(({ coords }) => {
        if (!active || !Number.isFinite(coords.accuracy) || coords.accuracy < 0) return;
        bestAccuracy = Math.min(bestAccuracy, coords.accuracy);
        if (coords.accuracy > maximumAccuracyMeters) {
            status.textContent = `Best reading so far: about ±${Math.ceil(bestAccuracy)} m. Waiting for a better fix…`;
            return;
        }
        setPickupPoint({ lat: coords.latitude, lng: coords.longitude });
        locationMap?.setZoom(18);
        status.textContent = `Device estimate: about ±${Math.ceil(coords.accuracy)} m. Drag the pin to the gate if needed, then confirm.`;
    }, (error) => {
        if (active && error.code === 1) {
            finish('Location permission was denied. Allow it in your browser or tap the pickup entrance on the map.');
        }
    }, { enableHighAccuracy: true, maximumAge: 0, timeout: 12000 });
    stopLocationLookup = () => {
        active = false;
        clearTimeout(timer);
        geolocation.clearWatch(watchId);
        stopLocationLookup = undefined;
        button.disabled = false;
        status.textContent = '';
    };
});

byId('location-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    stopLocationLookup?.();
    const status = byId('location-status');
    const lat = byId('lat').value;
    const lng = byId('lng').value;
    const submit = event.submitter;
    submit.disabled = true;
    try {
        const point = await post('confirm', { lat, lng });
        if (lat !== byId('lat').value || lng !== byId('lng').value) return;
        confirmedPoint = point;
        updateLocationMarker();
        status.textContent = `Pickup location confirmed (${point.lat}, ${point.lng}).`;
    } catch (error) {
        status.textContent = error.message;
    } finally {
        submit.disabled = false;
    }
});

function navigationLink(point, text) {
    const link = document.createElement('a');
    const params = new URLSearchParams({
        api: '1', destination: `${point.lat},${point.lng}`, travelmode: 'driving', dir_action: 'navigate',
    });
    link.href = 'https://www.google.com/maps/dir/?' + params;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    link.textContent = text;
    return link;
}

byId('optimize').addEventListener('click', async (event) => {
    const button = event.currentTarget;
    const status = byId('route-status');
    button.disabled = true;
    delete status.dataset.error;
    status.textContent = 'Checking distances and comparing pickup orders…';
    try {
        result = await post('optimize');
        byId('route-metrics').textContent =
            `${(result.meters / 1000).toFixed(2)} km ${result.roadDistance ? 'driving loop from Google Maps' : 'straight-line loop'}`;
        byId('optimized-order').replaceChildren(...result.order.map((point) => {
            const item = document.createElement('li');
            const name = document.createElement('span');
            name.textContent = point.name;
            const link = navigationLink(point, 'Navigate');
            link.setAttribute('aria-label', `Navigate to ${point.name}`);
            item.append(name, link);
            return item;
        }));
        byId('return-navigation').replaceChildren(navigationLink(council, 'Navigate back to Colombo Town Hall'));
        byId('original-order').hidden = true;
        byId('route-result').hidden = false;
        button.hidden = true;
        status.textContent = 'All four pickups are included. The loop starts and ends at Colombo Town Hall.';
        drawRoute();
    } catch (error) {
        status.textContent = error.message;
        status.dataset.error = '';
        button.textContent = 'Retry Optimization';
        button.disabled = false;
    }
});
