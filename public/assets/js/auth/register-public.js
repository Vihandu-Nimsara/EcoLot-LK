(function () {
    "use strict";

    const form = document.querySelector(
        ".public-registration-page .registration-form"
    );

    if (!form) {
        return;
    }

    /* ---------- Map location picker (Google Maps) ---------- */

    const mapElement = document.getElementById("location-map");
    const latInput = document.getElementById("latitude");
    const lngInput = document.getElementById("longitude");
    const statusElement = document.getElementById("location-status");
    const autocompleteBox = document.getElementById(
        "place-autocomplete-container"
    );
    const locateButton = document.getElementById("use-my-location-btn");

    // Colombo, and a rough box around Sri Lanka.
    const DEFAULT_CENTER = { lat: 6.9271, lng: 79.8612 };
    const SRI_LANKA_BOUNDS = { south: 5.85, west: 79.5, north: 9.9, east: 81.95 };
    const MAP_RESTRICTION = { south: 5.5, west: 79.2, north: 10.2, east: 82.3 };

    let map = null;
    let marker = null;
    let AdvancedMarkerElement = null;

    function setStatus(message, isError) {
        if (!statusElement) {
            return;
        }

        statusElement.textContent = message;
        statusElement.classList.toggle("is-error", Boolean(isError));
    }

    function insideSriLanka(lat, lng) {
        return (
            lat >= SRI_LANKA_BOUNDS.south && lat <= SRI_LANKA_BOUNDS.north &&
            lng >= SRI_LANKA_BOUNDS.west && lng <= SRI_LANKA_BOUNDS.east
        );
    }

    function hasLocation() {
        const lat = parseFloat(latInput.value);
        const lng = parseFloat(lngInput.value);

        return Number.isFinite(lat) && Number.isFinite(lng);
    }

    function readCoordinate(value) {
        return typeof value === "function" ? value() : value;
    }

    function setLocation(lat, lng, zoomIn) {
        if (!insideSriLanka(lat, lng)) {
            setStatus("Please choose a location inside Sri Lanka.", true);
            return;
        }

        latInput.value = lat.toFixed(7);
        lngInput.value = lng.toFixed(7);

        if (marker === null) {
            marker = new AdvancedMarkerElement({
                map: map,
                position: { lat: lat, lng: lng },
                gmpDraggable: true,
                title: "Drag to adjust"
            });

            marker.addListener("dragend", () => {
                const position = marker.position;

                setLocation(
                    readCoordinate(position.lat),
                    readCoordinate(position.lng),
                    false
                );
            });
        } else {
            marker.position = { lat: lat, lng: lng };
        }

        if (zoomIn) {
            map.setCenter({ lat: lat, lng: lng });
            map.setZoom(Math.max(map.getZoom() || 0, 18));
        }

        setStatus(
            "Location selected. Drag the pin to adjust it if needed.",
            false
        );
    }

    function useCurrentLocation() {
        if (!navigator.geolocation) {
            setStatus("Your browser does not support location.", true);
            return;
        }

        setStatus("Getting your location...", false);

        navigator.geolocation.getCurrentPosition(
            (position) => {
                setLocation(
                    position.coords.latitude,
                    position.coords.longitude,
                    true
                );
            },
            () => {
                setStatus(
                    "Could not get your location. Click the map instead.",
                    true
                );
            },
            { enableHighAccuracy: true, timeout: 10000 }
        );
    }

    async function initMap() {
        if (!mapElement) {
            return;
        }

        try {
            const { Map } = await google.maps.importLibrary("maps");
            const markerLibrary = await google.maps.importLibrary("marker");
            const { PlaceAutocompleteElement } =
                await google.maps.importLibrary("places");

            AdvancedMarkerElement = markerLibrary.AdvancedMarkerElement;

            map = new Map(mapElement, {
                center: DEFAULT_CENTER,
                zoom: 12,
                mapId: "DEMO_MAP_ID",
                restriction: {
                    latLngBounds: MAP_RESTRICTION,
                    strictBounds: false
                },
                mapTypeControl: true,
                streetViewControl: false,
                fullscreenControl: false
            });

            map.addListener("click", (event) => {
                setLocation(event.latLng.lat(), event.latLng.lng(), false);
            });

            if (autocompleteBox) {
                const autocomplete = new PlaceAutocompleteElement({
                    includedRegionCodes: ["lk"]
                });

                autocomplete.placeholder = "Type your home address";
                autocompleteBox.appendChild(autocomplete);

                autocomplete.addEventListener(
                    "gmp-select",
                    async ({ placePrediction }) => {
                        try {
                            const place = placePrediction.toPlace();

                            await place.fetchFields({
                                fields: ["location", "formattedAddress"]
                            });

                            if (!place.location) {
                                throw new Error("No location");
                            }

                            setLocation(
                                place.location.lat(),
                                place.location.lng(),
                                true
                            );
                        } catch (error) {
                            setStatus(
                                "Could not load that address. Click the map to place the pin.",
                                true
                            );
                        }
                    }
                );

                autocomplete.addEventListener("gmp-error", () => {
                    setStatus(
                        "Address search failed. Check the API key settings.",
                        true
                    );
                });
            }

            if (hasLocation()) {
                setLocation(
                    parseFloat(latInput.value),
                    parseFloat(lngInput.value),
                    true
                );
            }

            if (locateButton) {
                locateButton.addEventListener("click", useCurrentLocation);
            }
        } catch (error) {
            setStatus(
                "The map could not load. Check your internet connection and API key.",
                true
            );
        }
    }

    // Google calls this when its script has finished loading.
    window.initEcoLotMap = initMap;

    // Google calls this if the API key is rejected.
    window.gm_authFailure = function () {
        setStatus(
            "Google Maps key problem. Check the key, billing and enabled APIs.",
            true
        );
    };

    if (mapElement && mapElement.dataset.mapsKeyMissing === "1") {
        setStatus(
            "Google Maps key is missing. Add it in config/app.php.",
            true
        );
    }

    /* ---------- Submit handling ---------- */

    form.addEventListener("submit", (event) => {
        if (mapElement && !hasLocation()) {
            event.preventDefault();
            setStatus("Please mark your exact location on the map.", true);
            mapElement.scrollIntoView({ behavior: "smooth", block: "center" });
            return;
        }

        const submitButton = form.querySelector(
            'button[type="submit"]'
        );

        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = "Processing...";
        }
    });
}());