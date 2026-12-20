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
    const autocompleteBox = document.getElementById("place-autocomplete-container");

    const submitButton = document.querySelector(
        'button[type="submit"][form="public-registration-form"]'
    ) || form.querySelector('button[type="submit"]');

    const bounds = {
        south: 5.85,
        west: 79.5,
        north: 9.9,
        east: 81.95
    };

    let mapUnavailable = false;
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

        mapUnavailable = true;

        if (mapControls) {
            mapControls.hidden = true;
        }

        if (manualCoordinates) {
            manualCoordinates.hidden = false;
        }

        if (locateButton) {
            locateButton.disabled = true;
        }

        showStatus(
            "The map is unavailable. Enter your latitude and longitude manually.",
            true
        );
    }

    // Handle Google Maps authentication failures.
    window.gm_authFailure = showFallback;

    // Handle Google Maps script loading failures.
    window.handleGoogleMapsLoadError = showFallback;

    // IMPORTANT: Detect when the user disconnects from the internet.
    window.addEventListener("offline", showFallback);

    // If the page is opened without an internet connection.
    if (!navigator.onLine && mapElement) {
        showFallback();
    }

    window.initEcoLotMap = async function () {
        try {
            if (mapUnavailable || !navigator.onLine) {
                showFallback();
                return;
            }

            const [{ Map }, { AdvancedMarkerElement }] = await Promise.all([
                google.maps.importLibrary("maps"),
                google.maps.importLibrary("marker")
            ]);

            if (mapUnavailable || !navigator.onLine) {
                showFallback();
                return;
            }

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
                if (mapUnavailable) return;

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

            // Show manual fields ONLY after map tiles load successfully.
            map.addListener("tilesloaded", () => {
                if (mapUnavailable || !navigator.onLine) {
                    showFallback();
                    return;
                }

                clearTimeout(loadTimeout);

                if (manualCoordinates) {
                    manualCoordinates.hidden = true;
                }

                if (locateButton) {
                    locateButton.disabled = false;
                }
            });

            if (locateButton) {
                locateButton.addEventListener("click", () => {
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
                });
            }

            const { lat, lng } = enteredLocation();

            if (validLocation(lat, lng)) {
                selectLocation(lat, lng, true);
            } else {
                showStatus("Click the map to place your pin.");
            }

            // Address autocomplete.
            try {
                const { PlaceAutocompleteElement } =
                    await google.maps.importLibrary("places");

                if (mapUnavailable) return;

                const autocomplete = new PlaceAutocompleteElement({
                    includedRegionCodes: ["lk"]
                });

                autocompleteBox.appendChild(autocomplete);

                autocomplete.addEventListener(
                    "gmp-select",
                    async ({ placePrediction }) => {
                        try {
                            const place = placePrediction.toPlace();

                            await place.fetchFields({
                                fields: ["location"]
                            });

                            selectLocation(
                                place.location.lat(),
                                place.location.lng(),
                                true
                            );
                        } catch (error) {
                            showStatus(
                                "Could not load that address. Click the map to place your pin.",
                                true
                            );
                        }
                    }
                );

                autocomplete.addEventListener("gmp-error", () => {
                    showStatus(
                        "Address search is unavailable. Click the map to place your pin.",
                        true
                    );
                });

            } catch (error) {
                // Map selection still works if Places fails to load.
            }

        } catch (error) {
            showFallback();
        }
    };

    // Keep the fallback timeout active until map tiles actually load.
    if (mapElement) {
        loadTimeout = setTimeout(() => {
            showFallback();
        }, 12000);
    }

    // Validate coordinates before registration submission.
    form.addEventListener("submit", (event) => {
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

        const submitButton = form.querySelector('button[type="submit"]');
        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = "Processing...";
        }
    });

}());