# EcoLot LK local route optimization demo

The PHP demo compares all 24 pickup orders for four fixed public landmarks in Colombo. It selects the shortest straight-line loop from Colombo Town Hall and back. The displayed length is a geographic estimate. Google Maps navigation links open driving directions for each chosen stop and the return to the council.

## Run locally

From the EcoLot repository root:

```sh
php development/google-maps-poc/check.php
POC_ENABLE_MAP=0 php -S localhost:8080 -t development/google-maps-poc/public
```

Open [the local demo](http://localhost:8080/) and select **Optimize Sample Route**. The ordered list, distance estimate and navigation links work with Google Cloud billing closed. The location form accepts manual coordinates or coordinates from the browser's location permission prompt. It validates the submitted point in PHP.

## Google Maps road-distance demo without billing

Sign in with a personal Google account, select **Get a Demo Key**, and accept the demo terms. Use the no-billing demo project. [Google Maps Demo Key](https://developers.google.com/maps/demo-key)

In macOS Terminal from the repository root, stop any previous PHP server and start this one. Paste the demo key at the hidden prompt.

```zsh
printf 'Google Maps Demo Key: '
read -rs GOOGLE_MAPS_DEMO_KEY
printf '\n'
export GOOGLE_MAPS_DEMO_KEY
POC_ENABLE_MAP=1 php -S localhost:8080 -t development/google-maps-poc/public
```

Open [the local demo](http://localhost:8080/) and click **Optimize Sample Route** once. The demo uses 20 directed Compute Routes calls, one per distinct pair of the five locations, and PHP chooses the lowest total distance over the 24 closed loops. It displays the ordered markers, road distance and external navigation links. The sum uses the driving paths returned by Google. The demo does not draw straight segments as road geometry. If a quota or request error occurs, it shows an error and does not substitute geographic distances. The result and Google distances are not written to disk. [Compute Routes](https://developers.google.com/maps/documentation/routes/reference/rest/v2/TopLevel/computeRoutes) · [Demo terms](https://cloud.google.com/terms/maps-platform/demo-project-terms)

Without a demo key, the original offline straight-line demonstration remains available. A standard browser key in `GOOGLE_MAPS_BROWSER_KEY` can separately enable map display.

## Try address lookup

With the same Demo Key, enter a public address such as `Town Hall, Colombo 00700, Sri Lanka` and click **Find Address**. The demo sends the typed address to Google’s Geocoding API v4, shows the matched address and suggested pin, and asks you to check the pickup entrance before confirmation. Use browser location or independently sourced coordinates if needed. The lookup result and confirmed point remain temporary in this demo. [Geocoding API v4](https://developers.google.com/maps/documentation/geocoding/start-v4)

## Scope

The exhaustive solver is for the fixed four-stop demo. Before enabling larger schedules, choose and test an implementation appropriate to their size. If the application needs minimum road distance, use a directed road-distance matrix as the solver input. The standalone demo uses no database and does not alter EcoLot's collection workflow. The Google Demo Key is for evaluation and testing only.
