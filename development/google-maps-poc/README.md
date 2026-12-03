# EcoLot LK Google Maps proof of concept

This standalone demo uses PHP 8.1+ with cURL, a browser, and no database. Serve only its `public` directory on localhost. Both Google features are disabled by default.

## Run offline

From the EcoLot repository root:

```sh
php development/google-maps-poc/check.php
POC_ENABLE_MAP=0 POC_ENABLE_OPTIMIZER=0 php -S localhost:8080 -t development/google-maps-poc/public
```

Open [the local demo](http://localhost:8080/). Enter `6.91585` and `79.8637861`, then confirm. Change a coordinate and verify the confirmation clears. Try latitude 91 and verify the form rejects it. Use **Use My Location** to exercise the browser's permission prompt. Manual entry remains available if access is denied. The browser's actual location is sent to the loopback PHP server for validation only. The route request uses four fixed public landmark points.

The offline script tests server coordinate validation, request construction, valid fixture parsing and invalid-response rejection. Synthetic results never appear in the demo interface.

## Configure Google Cloud after approval

1. Open [Google Cloud Console](https://console.cloud.google.com/). Use the project selector to create or select a dedicated EcoLot development project. Record the **project ID**.
2. Open **Billing**, select the project, and link the approved billing account.
3. In **APIs & Services → Library**, enable **Maps JavaScript API** and **Route Optimization API**. The demo uses Google's test map ID for markers. External Google Maps directions links require no additional API. [Maps setup](https://developers.google.com/maps/documentation/javascript/cloud-setup) · [Route Optimization setup](https://developers.google.com/maps/documentation/route-optimization/cloud-setup)
4. In **APIs & Services → Credentials → Create credentials → API key**, edit the key. Under **Application restrictions**, select **Websites** and add `http://localhost:8080/*`. Under **API restrictions**, select **Restrict key** and choose only **Maps JavaScript API**. Save. Open the demo using the same hostname and port. [Key restrictions](https://developers.google.com/maps/api-security-best-practices)
5. In **IAM & Admin → IAM**, grant the Google identity running the demo **Route Optimization Viewer** (`roles/routeoptimization.viewer`), which supports synchronous OptimizeTours. Grant **Service Usage Consumer** (`roles/serviceusage.serviceUsageConsumer`) on the quota project if the identity does not already have `serviceusage.services.use`. Install or use the official Google Cloud CLI and sign in with Application Default Credentials as that identity. The CLI command below issues a short-lived token with the Cloud Platform scope. The PHP request sends that token as a bearer credential and sets `X-Goog-User-Project`. [OAuth and IAM setup](https://developers.google.com/maps/documentation/route-optimization/cloud-setup) · [ADC quota permissions](https://cloud.google.com/docs/quotas/set-quota-project)
6. In **Google Maps Platform → Quotas**, select each enabled API and review its effective limits. Where editable, use conservative demo quotas, such as five optimization requests per minute. In **Billing → Budgets & alerts**, create a budget scoped to this project and set email thresholds. Budget alerts do not automatically stop usage. Four shipments are submitted per button click, including a deliberate retry. Each map instance is a separate map load. [Optimization usage](https://developers.google.com/maps/documentation/route-optimization/usage-and-billing) · [Budget alerts](https://cloud.google.com/billing/docs/how-to/budgets)

## Run the approved live test

Use `env.example` as a reference. Keep the real key and access token local. Stop the offline PHP server first. The following commands assume zsh or Bash and use a hidden prompt for the restricted browser key.

```sh
gcloud auth application-default login
export GOOGLE_CLOUD_PROJECT='your-project-id'
gcloud auth application-default set-quota-project "$GOOGLE_CLOUD_PROJECT"
printf 'Restricted browser key: '
read -rs GOOGLE_MAPS_BROWSER_KEY
printf '\n'
export GOOGLE_MAPS_BROWSER_KEY
GOOGLE_OAUTH_ACCESS_TOKEN="$(gcloud auth application-default print-access-token)" \
  POC_ENABLE_MAP=1 POC_ENABLE_OPTIMIZER=1 \
  php -S localhost:8080 -t development/google-maps-poc/public
```

Use only the map flag if approval covers map display alone. The backend token is read from the PHP process environment. Only the website-restricted browser key appears in the generated page. If the OAuth token expires, stop PHP and restart it with a new token.

1. Open [the local demo](http://localhost:8080/) and verify both maps load. Confirm a sample coordinate and check that its marker matches the confirmed point.
2. Click **Optimize Sample Route** once. Verify that exactly four pickups appear in optimized order, the council marker represents both endpoints, and the returned polyline and metrics display. Verify that each navigation link opens its corresponding point and the return link targets Town Hall.
3. During validation, report the actual order, road distance, estimated driving duration, map display and any provider errors. The objective weights road distance. Google does not promise a mathematically proven global optimum. Public landmark coordinates are approximate reference points and Google may snap them to nearby roads.
4. Refreshing discards the result and does not call the optimizer. The demo displays the live result only in the current page and sends HTTP `Cache-Control: no-store`. Production refresh recovery depends on the retention decision below.

Sample coordinate references: [Colombo Town Hall](https://en.wikipedia.org/wiki/Town_Hall,_Colombo), [Independence Memorial Hall](https://www.wikidata.org/wiki/Q6016118), [Gangaramaya Temple](https://en.wikipedia.org/wiki/Gangaramaya_Temple), [Colombo National Museum](https://en.wikipedia.org/wiki/Colombo_National_Museum), [Viharamahadevi Park](https://en.wikipedia.org/wiki/Viharamahadevi_Park). These points were sourced independently of Google Maps.

## Retention and integration gate

The standard public Google terms checked on 28 November 2026 contain a limited Route Optimization coordinate caching exception and no explicit permission identified for retaining the returned stop order as an operational plan. Written confirmation under the project's applicable agreement must cover storing the accepted sequence mapped to EcoLot request IDs and reusing it across refresh, sign-in, outages, and rejected-submission rework. Specify the required operational and historical retention periods in that request. The demo keeps no route output on disk. [Google Maps Platform Terms](https://cloud.google.com/maps-platform/terms) · [Service-specific terms](https://cloud.google.com/maps-platform/terms/maps-service-terms) · [Route Optimization policies](https://developers.google.com/maps/documentation/route-optimization/policies)

After live validation, retention clearance and explicit approval, add confirmed profile coordinates, immutable request snapshots, a route-required flag for new schedules, a route with ordered stops, and officer review history. Reuse the existing Admin role, assignment workflow, Collector forms and Officer Review. Commit successful route start atomically, gate pickup CRUD and return on persisted progress, and permit rejected-batch corrections without generating a new route. Grandfather existing schedules. Apply and test database changes in an isolated database first.
