<?php
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$reportUrl = $escape($basePath . '/officer/reports');
$feedbackUrl = $escape($basePath . '/officer/feedback');
?>
<section class="reports-page" data-report-page>

    <div class="page-toolbar">
        <div>
            <h1>Municipal Reports</h1>
            <p>Review municipal e-waste collection performance, verified weight and activity by campaign.</p>
        </div>

        <div class="toolbar-actions">
            <button type="button" class="secondary-btn print-report-btn" data-print-report>
                Print Report
            </button>
        </div>
    </div>

    <section class="report-filter-card compact-filter-card" aria-label="Report filter">
        <form class="report-filter-form" method="get" action="<?= $reportUrl ?>">
            <div class="report-filter-grid">
                <div class="form-group">
                    <label for="campaign">Monthly Campaign</label>
                    <select id="campaign" name="campaign" autocomplete="off">
                        <option value="">All Campaigns</option>
                        <?php foreach ($campaigns as $id => $name): ?>
                            <option value="<?= (int) $id ?>"<?= (int) $id === $campaignId ? ' selected' : '' ?>><?= $escape($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="filter-actions">
                <a href="<?= $reportUrl ?>" class="secondary-btn">Clear</a>
                <button type="submit" class="primary-btn">Apply Filters</button>
            </div>
        </form>
    </section>

    <noscript>
        <p class="rp-noscript">Enable JavaScript to display the report.</p>
    </noscript>

    <div class="rp-report" data-report-region>

        <div class="rp-context">
            <div>
                <p class="rp-eyebrow">Campaign shown in this report</p>
                <p class="rp-campaign-name"><?= $escape($campaigns[$campaignId] ?? 'All Campaigns') ?></p>
            </div>
        </div>

        <section class="rp-kpis" aria-label="Key figures">
            <dl class="rp-kpi-grid">
                <div class="report-summary-card rp-kpi rp-kpi--key">
                    <dt class="summary-label">Verified Collections</dt>
                    <dd class="rp-kpi-value" data-report-metric="verifiedCollections">—</dd>
                    <dd class="rp-kpi-note">Verified pickup records</dd>
                </div>
                <div class="report-summary-card rp-kpi rp-kpi--key">
                    <dt class="summary-label">Total Collected Weight</dt>
                    <dd class="rp-kpi-value" data-report-metric="totalWeight">—</dd>
                    <dd class="rp-kpi-note">Verified collection weight</dd>
                </div>
                <div class="report-summary-card rp-kpi">
                    <dt class="summary-label">Submitted Requests</dt>
                    <dd class="rp-kpi-value" data-report-metric="submittedRequests">—</dd>
                    <dd class="rp-kpi-note">Submitted for this campaign</dd>
                </div>
                <div class="report-summary-card rp-kpi">
                    <dt class="summary-label">Scheduled Areas</dt>
                    <dd class="rp-kpi-value" data-report-metric="scheduledAreas">—</dd>
                    <dd class="rp-kpi-note">Areas included in this campaign</dd>
                </div>
                <div class="report-summary-card rp-kpi">
                    <dt class="summary-label">Open Schedules</dt>
                    <dd class="rp-kpi-value" data-report-metric="openSchedules">—</dd>
                    <dd class="rp-kpi-note">Accepting pickup requests</dd>
                </div>
                <div class="report-summary-card rp-kpi">
                    <dt class="summary-label">Active E-Lots</dt>
                    <dd class="rp-kpi-value" data-report-metric="activeElots">—</dd>
                    <dd class="rp-kpi-note">Open or awarded E-Lots</dd>
                </div>
            </dl>
        </section>

        <div class="rp-chart-grid">

            <section class="report-card rp-chart-card" aria-labelledby="rp-requests-title">
                <div class="report-card-heading">
                    <div>
                        <h2 id="rp-requests-title">Request Status Summary</h2>
                        <p>Request counts by status for the selected campaign.</p>
                    </div>
                </div>

                <ul class="rp-bars" data-request-bars>
                    <li class="rp-bar-row">
                        <span class="rp-bar-label">Submitted</span>
                        <span class="rp-bar-track" aria-hidden="true"><span class="rp-bar-fill" data-request-fill="submitted"></span></span>
                        <span class="rp-bar-value" data-request-metric="submitted">—</span>
                    </li>
                    <li class="rp-bar-row">
                        <span class="rp-bar-label">Approved</span>
                        <span class="rp-bar-track" aria-hidden="true"><span class="rp-bar-fill" data-request-fill="approved"></span></span>
                        <span class="rp-bar-value" data-request-metric="approved">—</span>
                    </li>
                    <li class="rp-bar-row">
                        <span class="rp-bar-label">Assigned</span>
                        <span class="rp-bar-track" aria-hidden="true"><span class="rp-bar-fill" data-request-fill="assigned"></span></span>
                        <span class="rp-bar-value" data-request-metric="assigned">—</span>
                    </li>
                    <li class="rp-bar-row">
                        <span class="rp-bar-label">Collected</span>
                        <span class="rp-bar-track" aria-hidden="true"><span class="rp-bar-fill" data-request-fill="collected"></span></span>
                        <span class="rp-bar-value" data-request-metric="collected">—</span>
                    </li>
                    <li class="rp-bar-row">
                        <span class="rp-bar-label">Rejected</span>
                        <span class="rp-bar-track" aria-hidden="true"><span class="rp-bar-fill" data-request-fill="rejected"></span></span>
                        <span class="rp-bar-value" data-request-metric="rejected">—</span>
                    </li>
                </ul>

                <div class="rp-axis" aria-hidden="true" data-request-axis hidden>
                    <span class="rp-axis-scale"><span>0</span><span data-request-axis-max></span></span>
                </div>

                <p class="rp-chart-note" data-request-note>
                    Submitted counts all requests. The other bars show approval, assignment, pickup, and rejection.
                </p>
            </section>

            <section class="report-card rp-chart-card" aria-labelledby="rp-weight-title">
                <div class="report-card-heading">
                    <div>
                        <h2 id="rp-weight-title">Verified Weight by Area</h2>
                        <p>Verified collection weight per area, largest first.</p>
                    </div>
                </div>

                <ul class="rp-bars" data-weight-bars></ul>

                <div class="rp-axis" aria-hidden="true" data-weight-axis hidden>
                    <span class="rp-axis-scale"><span>0 kg</span><span data-weight-axis-max></span></span>
                </div>

                <p class="rp-chart-note" data-weight-note>Loading…</p>
            </section>

            <section class="report-card rp-chart-card" aria-labelledby="rp-bids-title">
                <div class="report-card-heading">
                    <h2 id="rp-bids-title">Bids by E-Lot</h2>
                </div>

                <ul class="rp-bars" aria-label="Bids by E-Lot" data-bid-bars></ul>
                <p class="rp-chart-note" data-bid-note hidden>No E-Lots were created for this campaign.</p>
            </section>

            <section class="report-card rp-chart-card" aria-labelledby="rp-feedback-title">
                <div class="report-card-heading">
                    <h2 id="rp-feedback-title">Feedback by Status</h2>
                    <a href="<?= $feedbackUrl ?>" class="secondary-btn feedback-link">View Feedback</a>
                </div>

                <ul class="rp-bars" aria-label="Feedback by status" data-feedback-bars></ul>
                <p class="rp-chart-note" data-feedback-note hidden>No feedback items are recorded for this campaign.</p>
            </section>

        </div>

        <section class="report-card" aria-labelledby="rp-performance-title">
            <div class="report-card-heading">
                <div>
                    <h2 id="rp-performance-title">Collection Performance</h2>
                    <p>Schedule-level collection and verification detail.</p>
                </div>
                <p class="rp-pending-summary" data-pending-summary>Pending: —</p>
            </div>

            <div class="report-table-wrapper" role="region" aria-label="Collection performance table, scrolls sideways on narrow screens" tabindex="0">
                <table class="report-table rp-performance-table">
                    <caption class="rp-sr-only">Collection performance by schedule</caption>
                    <thead>
                        <tr>
                            <th scope="col">Schedule</th>
                            <th scope="col">Area</th>
                            <th scope="col">Collection Date</th>
                            <th scope="col" class="num">Assigned Stops</th>
                            <th scope="col" class="num">Collected</th>
                            <th scope="col" class="num">Pending</th>
                            <th scope="col" class="num">Verified</th>
                            <th scope="col" class="num">Total Weight</th>
                        </tr>
                    </thead>
                    <tbody data-report-performance-body>
                        <tr><td colspan="8" class="report-table-empty">Loading collection performance…</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="report-card" aria-labelledby="rp-elots-title">
            <div class="report-card-heading">
                <div>
                    <h2 id="rp-elots-title">E-Lot &amp; Bid Summary</h2>
                    <p>E-Lot bidding and award activity.</p>
                </div>
            </div>

            <div class="report-table-wrapper" role="region" aria-label="E-Lot and bid table, scrolls sideways on narrow screens" tabindex="0">
                <table class="report-table rp-elots-table">
                    <caption class="rp-sr-only">E-Lots with bids, status and winner</caption>
                    <thead>
                        <tr>
                            <th scope="col">E-Lot Code</th>
                            <th scope="col">Category</th>
                            <th scope="col" class="num">Weight</th>
                            <th scope="col" class="num">Bids</th>
                            <th scope="col">Status</th>
                            <th scope="col">Winner</th>
                        </tr>
                    </thead>
                    <tbody data-report-elots-body>
                        <tr><td colspan="6" class="report-table-empty">Loading E-Lot summary…</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

    </div>

    <script type="application/json" data-report-data><?= json_encode($report, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?></script>
</section>
