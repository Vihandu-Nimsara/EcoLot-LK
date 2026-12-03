'use strict';

const byId = (id) => document.getElementById(id);
const { council, pickups, csrf } = JSON.parse(byId('poc-config').textContent);
let locationMap;
let routeMap;
let locationMarker;
let routeMarkers = [];
let routeLine;
let markerLibrary;
let decodePath;
let confirmedPoint;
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
        ({ decodePath } = (await google.maps.importLibrary('geometry')).encoding);
        const options = { center: council, zoom: 14, mapId: 'DEMO_MAP_ID' };
        locationMap = new Map(byId('location-map'), options);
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
    locationMarker ??= new markerLibrary.AdvancedMarkerElement({ title: 'Pickup location' });
    locationMarker.position = point;
    locationMarker.map = locationMap;
    locationMap.panTo(point);
}

function drawRoute() {
    if (!routeMap) return;
    routeMarkers.forEach((marker) => { marker.map = null; });
    routeLine?.setMap(null);
    const bounds = new google.maps.LatLngBounds();
    const stops = [council, ...(result?.order ?? pickups)];
    routeMarkers = stops.map((position, index) => {
        bounds.extend(position);
        const glyphText = index === 0 ? 'C' : result ? String(index) : position.id;
        const pin = new markerLibrary.PinElement({ glyphText });
        const marker = new markerLibrary.AdvancedMarkerElement({ map: routeMap, position, title: position.name });
        marker.append(pin);
        return marker;
    });
    if (result) {
        try {
            const path = decodePath(result.polyline);
            if (path.length < 2) throw new Error('Incomplete path');
            path.forEach((point) => bounds.extend(point));
            routeLine = new google.maps.Polyline({ map: routeMap, path, strokeColor: '#15744f', strokeWeight: 5 });
        } catch {
            byId('route-status').textContent = 'Google returned an order, but its route geometry could not be displayed.';
        }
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
    confirmedPoint = undefined;
    byId('location-status').textContent = '';
    updateLocationMarker();
}

byId('location-form').addEventListener('input', locationChanged);
byId('geolocate').addEventListener('click', () => {
    const status = byId('location-status');
    if (!navigator.geolocation) {
        status.textContent = 'Device location is unavailable. Enter the coordinates manually.';
        return;
    }
    status.textContent = 'Requesting device location…';
    navigator.geolocation.getCurrentPosition(({ coords }) => {
        byId('lat').value = coords.latitude;
        byId('lng').value = coords.longitude;
        locationChanged();
        status.textContent = 'Device location loaded. Check the point and confirm.';
    }, () => {
        status.textContent = 'Device location failed or was denied. Enter the coordinates manually.';
    }, { enableHighAccuracy: true, timeout: 10000 });
});

byId('location-form').addEventListener('submit', async (event) => {
    event.preventDefault();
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
    status.textContent = 'Requesting an optimized route from Google…';
    try {
        result = await post('optimize');
        byId('route-metrics').textContent =
            `${(result.meters / 1000).toFixed(2)} km · ${(result.seconds / 60).toFixed(1)} min estimated driving`;
        byId('optimized-order').replaceChildren(...result.order.map((point) => {
            const item = document.createElement('li');
            item.append(point.name, ' · ', navigationLink(point, 'Navigate'));
            return item;
        }));
        byId('return-navigation').replaceChildren(navigationLink(council, 'Navigate back to Colombo Town Hall'));
        byId('route-result').hidden = false;
        status.textContent = 'Google returned all four pickups in a closed-loop route.';
        drawRoute();
    } catch (error) {
        status.textContent = error.message;
        button.textContent = 'Retry Optimization';
        button.disabled = false;
    }
});
