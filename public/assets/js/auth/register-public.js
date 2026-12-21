(function () {
    "use strict";

    const form = document.getElementById("public-registration-form")
        || document.querySelector(".public-registration-page .registration-form");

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
    const retryButton = document.getElementById("retry-map");

    const submitButton = document.querySelector(
        'button[type="submit"][form="public-registration-form"]'
    ) || form.querySelector('button[type="submit"]');

    const bounds = {
        south: 5.85,
        west: 79.5,
        north: 9.9,
        east: 81.95
    };

    let attempt = 0;
    let mapScript;
    let loadTimeout;

    function showStatus(message, isError = false) {
        if (!status) return;

        status.textContent = message;
        status.classList.toggle("is-error", isError);
    }

    function validLocation(lat, lng) {
        return Number.isFinite(lat)
            && Number.isFinite(lng)
            && lat >= bounds.south
            && lat <= bounds.north
            && lng >= bounds.west
            && lng <= bounds.east;
    }

    function enteredLocation() {
        return {
            lat: latitude.valueAsNumber,
            lng: longitude.valueAsNumber
        };
    }

    // Show manual coordinate fields whenever the map is unavailable.
    function showFallback() {
        clearTimeout(loadTimeout);

        attempt++;
        mapControls.hidden = true;
        manualCoordinates.hidden = false;
        locateButton.disabled = true;
        retryButton.hidden = false;

        showStatus(
            "The map is unavailable. Enter your latitude and longitude manually.",
            true
        );
    }

    function loadMap() {
        if (!navigator.onLine) {
            showFallback();
            return;
        }

        retryButton.hidden = true;
        mapControls.hidden = false;
        showStatus("Loading map...");
        loadTimeout = setTimeout(showFallback, 12000);

        if (window.google?.maps?.importLibrary) {
            window.initEcoLotMap();
            return;
        }

        if (mapScript) {
            mapScript.onerror = null;
            mapScript.remove();
        }
        mapScript = document.createElement("script");
        mapScript.src = mapElement.dataset.mapSrc;
        mapScript.onerror = showFallback;
        document.head.appendChild(mapScript);
    }

    window.initEcoLotMap = async function () {
        if (mapControls.hidden) return;
        const currentAttempt = ++attempt;

        try {
            const [{ Map }, { AdvancedMarkerElement }] = await Promise.all([
                google.maps.importLibrary("maps"),
                google.maps.importLibrary("marker")
            ]);

            if (currentAttempt !== attempt) return;

            const map = new Map(mapElement, {
                center: { lat: 6.9271, lng: 79.8612 },
                zoom: 12,
                mapId: "DEMO_MAP_ID",
                restriction: {
                    latLngBounds: {
                        south: 5.5,
                        west: 79.2,
                        north: 10.2,
                        east: 82.3
                    },
                    strictBounds: false
                },
                streetViewControl: false,
                fullscreenControl: false
            });

            let marker;
            let lastValidLocation;

            function selectLocation(lat, lng, zoomIn = false) {
                if (currentAttempt !== attempt) return;

                if (!validLocation(lat, lng)) {
                    if (marker && lastValidLocation) {
                        marker.position = lastValidLocation;
                    }

                    showStatus(
                        "Choose a location within the supported area.",
                        true
                    );
                    return;
                }

                latitude.value = lat.toFixed(7);
                longitude.value = lng.toFixed(7);

                lastValidLocation = { lat, lng };

                if (marker) {
                    marker.position = lastValidLocation;
                } else {
                    marker = new AdvancedMarkerElement({
                        map,
                        position: lastValidLocation,
                        gmpDraggable: true,
                        title: "Drag to adjust"
                    });

                    marker.addListener("dragend", () => {
                        const position = marker.position;

                        const newLat = typeof position.lat === "function"
                            ? position.lat()
                            : position.lat;

                        const newLng = typeof position.lng === "function"
                            ? position.lng()
                            : position.lng;

                        selectLocation(newLat, newLng);
                    });
                }

                if (zoomIn) {
                    map.setCenter(lastValidLocation);
                    map.setZoom(Math.max(map.getZoom() || 0, 18));
                }

                showStatus(
                    "Location selected. You can drag the pin to adjust it."
                );
            }

            map.addListener("click", ({ latLng }) => {
                selectLocation(latLng.lat(), latLng.lng());
            });

            map.addListener("tilesloaded", () => {
                if (currentAttempt !== attempt || manualCoordinates.hidden) return;

                clearTimeout(loadTimeout);
                manualCoordinates.hidden = true;
                locateButton.disabled = false;

                const { lat, lng } = enteredLocation();
                if (validLocation(lat, lng)) {
                    selectLocation(lat, lng, true);
                } else {
                    showStatus("Click the map to place your pin.");
                }
            });

            locateButton.onclick = () => {
                if (!navigator.geolocation) {
                    showStatus(
                        "Location is unavailable. Click the map to place your pin.",
                        true
                    );
                    return;
                }

                showStatus("Getting your location...");

                navigator.geolocation.getCurrentPosition(
                    ({ coords }) => {
                        selectLocation(
                            coords.latitude,
                            coords.longitude,
                            true
                        );
                    },
                    () => {
                        if (currentAttempt !== attempt) return;
                        showStatus(
                            "Could not get your location. Click the map to place your pin.",
                            true
                        );
                    },
                    {
                        enableHighAccuracy: true,
                        timeout: 10000
                    }
                );
            };
        } catch (error) {
            if (currentAttempt === attempt) showFallback();
        }
    };

    if (mapElement) {
        window.gm_authFailure = showFallback;
        window.addEventListener("offline", showFallback);
        retryButton.addEventListener("click", loadMap);
        loadMap();
    }

    // Validate coordinates before registration submission.
    form.addEventListener("submit", (event) => {
        if (submitButton?.disabled) {
            event.preventDefault();
            return;
        }

        const { lat, lng } = enteredLocation();

        if (!validLocation(lat, lng)) {
            event.preventDefault();

            showStatus(
                "Enter valid latitude and longitude values within the supported area.",
                true
            );

            if (manualCoordinates && !manualCoordinates.hidden) {
                latitude.focus();
            }

            return;
        }

        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = "Processing...";
        }
    });

}());
