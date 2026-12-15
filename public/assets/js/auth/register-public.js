(function () {
    "use strict";

    const leafletBase = new URL("../../vendor/leaflet/", document.currentScript.src);
    const form = document.querySelector(".public-registration-page .registration-form");
    if (!form) {
        return;
    }

    const mapElement = document.getElementById("location-map");
    const mapControls = document.getElementById("map-controls");
    const manualCoordinates = document.getElementById("manual-coordinates");
    const latitude = document.getElementById("latitude");
    const longitude = document.getElementById("longitude");
    const status = document.getElementById("location-status");
    const locateButton = document.getElementById("use-my-location-btn");
    const autocompleteBox = document.getElementById("place-autocomplete-container");

    const bounds = { south: 5.85, west: 79.5, north: 9.9, east: 81.95 };
    let googleUnavailable = false;
    let loadTimeout;

    function showStatus(message, isError = false) {
        status.textContent = message;
        status.classList.toggle("is-error", isError);
    }

    function validLocation(lat, lng) {
        return lat >= bounds.south && lat <= bounds.north
            && lng >= bounds.west && lng <= bounds.east;
    }

    function enteredLocation() {
        return { lat: latitude.valueAsNumber, lng: longitude.valueAsNumber };
    }

    function requestLocation(selectLocation) {
        if (!navigator.geolocation) {
            showStatus("Location is unavailable. Click the map to place your pin.", true);
            return;
        }
        showStatus("Getting your location...");
        navigator.geolocation.getCurrentPosition(
            ({ coords }) => selectLocation(coords.latitude, coords.longitude, true),
            () => showStatus("Could not get your location. Click the map to place your pin.", true),
            { enableHighAccuracy: true, timeout: 10000 }
        );
    }

    function showManualCoordinates() {
        clearTimeout(loadTimeout);
        googleUnavailable = true;
        if (mapControls) {
            mapControls.hidden = true;
        }
        manualCoordinates.hidden = false;
        showStatus("The map is unavailable. Enter your latitude and longitude manually.", true);
    }

    function showFallback() {
        if (googleUnavailable) return;
        googleUnavailable = true;
        clearTimeout(loadTimeout);
        loadTimeout = setTimeout(showManualCoordinates, 12000);

        // Detach Google Maps so a late callback cannot overwrite the backup map.
        const container = mapElement.cloneNode(false);
        container.removeAttribute("style");
        mapElement.replaceWith(container);
        autocompleteBox.hidden = true;
        const button = locateButton.cloneNode(true);
        button.disabled = true;
        locateButton.replaceWith(button);
        showStatus("Loading map...");

        const css = document.createElement("link");
        css.rel = "stylesheet";
        css.href = new URL("leaflet.css", leafletBase);
        const script = document.createElement("script");
        script.src = new URL("leaflet.js", leafletBase);
        css.onerror = script.onerror = showManualCoordinates;
        css.onload = () => document.head.appendChild(script);
        script.onload = () => {
            if (mapControls.hidden) return;
            try {
                initBackupMap(container, button);
            } catch (error) {
                showManualCoordinates();
            }
        };
        document.head.appendChild(css);
    }

    function initBackupMap(container, button) {
        const L = window.L;
        const map = L.map(container).setView([6.9271, 79.8612], 12);
        const tiles = L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
        });
        let marker;
        function select(lat, lng, zoom = false) {
            if (mapControls.hidden) return;
            if (!validLocation(lat, lng)) {
                if (marker) marker.setLatLng(enteredLocation());
                showStatus("Choose a location within the supported area.", true);
                return;
            }
            latitude.value = lat.toFixed(7);
            longitude.value = lng.toFixed(7);
            if (!marker) {
                marker = L.marker([lat, lng], { draggable: true }).addTo(map);
                marker.on("dragend", () => {
                    const point = marker.getLatLng();
                    select(point.lat, point.lng);
                });
            } else {
                marker.setLatLng([lat, lng]);
            }
            if (zoom) map.setView([lat, lng], 18);
            showStatus("Location selected. You can drag the pin to adjust it.");
        }
        tiles.once("tileload", () => {
            if (mapControls.hidden) return;
            clearTimeout(loadTimeout);
            manualCoordinates.hidden = true;
            button.disabled = false;
            if (!marker) showStatus("Click the map to place your pin.");
        });
        const { lat, lng } = enteredLocation();
        if (validLocation(lat, lng)) select(lat, lng, true);
        tiles.addTo(map);
        map.on("click", ({ latlng }) => select(latlng.lat, latlng.lng));
        button.addEventListener("click", () => requestLocation(select));
    }

    window.handleGoogleMapsLoadError = showFallback;
    window.gm_authFailure = showFallback;

    window.initEcoLotMap = async function () {
        try {
            const [{ Map }, { AdvancedMarkerElement }] = await Promise.all([
                google.maps.importLibrary("maps"),
                google.maps.importLibrary("marker")
            ]);
            if (googleUnavailable) {
                return;
            }

            const map = new Map(mapElement, {
                center: { lat: 6.9271, lng: 79.8612 },
                zoom: 12,
                mapId: "DEMO_MAP_ID",
                restriction: {
                    latLngBounds: { south: 5.5, west: 79.2, north: 10.2, east: 82.3 },
                    strictBounds: false
                },
                streetViewControl: false,
                fullscreenControl: false
            });
            let marker;
            let lastValidLocation;

            function selectLocation(lat, lng, zoomIn = false) {
                if (googleUnavailable) {
                    return;
                }
                if (!validLocation(lat, lng)) {
                    if (marker) {
                        marker.position = lastValidLocation;
                    }
                    showStatus("Choose a location within the supported area.", true);
                    return;
                }

                latitude.value = lat.toFixed(7);
                longitude.value = lng.toFixed(7);
                lastValidLocation = { lat, lng };
                if (marker) {
                    marker.position = lastValidLocation;
                } else {
                    marker = new AdvancedMarkerElement({
                        map, position: lastValidLocation, gmpDraggable: true, title: "Drag to adjust"
                    });
                    marker.addListener("dragend", () => {
                        const { lat, lng } = marker.position;
                        selectLocation(
                            typeof lat === "function" ? marker.position.lat() : lat,
                            typeof lng === "function" ? marker.position.lng() : lng
                        );
                    });
                }

                if (zoomIn) {
                    map.setCenter(lastValidLocation);
                    map.setZoom(Math.max(map.getZoom() || 0, 18));
                }
                showStatus("Location selected. You can drag the pin to adjust it.");
            }

            map.addListener("click", ({ latLng }) => {
                selectLocation(latLng.lat(), latLng.lng());
            });
            locateButton.addEventListener("click", () => requestLocation(selectLocation));

            const { lat, lng } = enteredLocation();
            if (validLocation(lat, lng)) {
                selectLocation(lat, lng, true);
            } else {
                showStatus("Click the map to place your pin.");
            }
            locateButton.disabled = false;
            manualCoordinates.hidden = true;
            clearTimeout(loadTimeout);

            try {
                const { PlaceAutocompleteElement } = await google.maps.importLibrary("places");
                if (googleUnavailable) {
                    return;
                }
                const autocomplete = new PlaceAutocompleteElement({ includedRegionCodes: ["lk"] });
                autocompleteBox.appendChild(autocomplete);
                autocomplete.addEventListener("gmp-select", async ({ placePrediction }) => {
                    try {
                        const place = placePrediction.toPlace();
                        await place.fetchFields({ fields: ["location"] });
                        selectLocation(place.location.lat(), place.location.lng(), true);
                    } catch (error) {
                        showStatus("Could not load that address. Click the map to place your pin.", true);
                    }
                });
                autocomplete.addEventListener("gmp-error", () => {
                    showStatus("Address search is unavailable. Click the map to place your pin.", true);
                });
            } catch (error) {
                // Map selection still works if Places fails to load.
            }
        } catch (error) {
            showFallback();
        }
    };

    if (mapElement) {
        loadTimeout = setTimeout(showFallback, 10000);
        manualCoordinates.addEventListener("input", showManualCoordinates, { once: true });
    }

    form.addEventListener("submit", (event) => {
        const { lat, lng } = enteredLocation();
        if (!validLocation(lat, lng)) {
            event.preventDefault();
            showStatus(
                manualCoordinates.hidden
                    ? "Choose a map pin within the supported area."
                    : "Enter valid latitude and longitude values within the supported area.",
                true
            );
            if (!manualCoordinates.hidden) {
                latitude.focus();
            }
            return;
        }

        const submitButton = form.querySelector('button[type="submit"]');
        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = "Processing...";
        }
    });
}());
