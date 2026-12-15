<?php
$escape = static fn ($value): string => htmlspecialchars($value === null || $value === '' ? 'Not recorded' : (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$labels = ScheduleCollection::REVIEW_LABELS;
$reviewUrl = $basePath . '/officer/collection-records';
$link = static fn (array $changes = []): string => $reviewUrl . '?' . http_build_query(array_replace($reviewFilters, $changes));
$emptyMessages = ['DRAFT' => 'No collections are with the Collector for correction.', 'PENDING' => 'No collections are awaiting review.', 'VERIFIED' => 'No verified collections found.', 'REJECTED' => 'No rejected collections found.', '' => 'No submitted collections found.'];
?>
<section class="collection-records-page">
    <?php foreach ($errors as $error): ?><p class="officer-form-error" role="alert"><?= $escape($error) ?></p><?php endforeach; ?>
    <?php if ($notice): ?><p role="status" class="collection-review-notice"><?= $escape($notice) ?></p><?php endif; ?>
    <?php if ($selectedCollection === null): ?>
    <div class="page-toolbar"><div><h1>Collection Reviews</h1></div></div>
    <section class="records-filter-card compact-filter-card">
        <form class="records-filter-form" method="get" action="<?= $escape($reviewUrl) ?>">
            <div class="records-filter-grid">
                <div class="form-group"><label for="review-search">Search</label><input type="search" id="review-search" name="q" placeholder="Area, Collector, SCH-10, #5" maxlength="100" value="<?= htmlspecialchars($reviewFilters['q'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"></div>
                <div class="form-group"><label for="review-status">Status</label><select id="review-status" name="verification_status">
                    <?php foreach (['' => 'All statuses'] + $labels as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $statusFilter === $value ? 'selected' : '' ?>><?= $escape($label) ?></option>
                    <?php endforeach; ?>
                </select></div>
            </div>
            <div class="filter-actions"><button type="submit" class="primary-btn">Apply Filters</button><a class="secondary-btn" href="<?= $escape($reviewUrl) ?>">Clear</a></div>
        </form>
    </section>
    <section class="records-list-card">
        <div class="records-list-heading"><div><h2>Collection Submissions</h2><span class="record-result-count officer-result-count"><?= count($collections) ?> shown · <?= (int) $reviewQueue['total'] ?> matching submissions</span></div></div>
        <?php if (!$collections): ?><p class="officer-empty-state"><?= $escape($reviewFilters['q'] === '' ? $emptyMessages[$statusFilter] : 'No submissions match your search. Try another area, Collector or identifier.') ?></p><?php else: ?>
        <div class="records-table-wrapper officer-scan-wrapper"><table class="records-table officer-scan-table" role="table">
            <thead role="rowgroup"><tr role="row"><th role="columnheader" scope="col">Schedule</th><th role="columnheader" scope="col">Area</th><th role="columnheader" scope="col">Collector</th><th role="columnheader" scope="col">Requests</th><th role="columnheader" scope="col">Review Status</th><th role="columnheader" scope="col">Action</th></tr></thead>
            <tbody role="rowgroup">
            <?php foreach ($collections as $collection): ?>
                <tr role="row" data-review-row>
                    <td role="cell" class="scan-primary"><strong>SCH-<?= (int) $collection['schedule_id'] ?></strong><small class="review-table-secondary">Submission #<?= (int) $collection['schedule_collection_id'] ?></small></td>
                    <td role="cell"><strong><?= $escape($collection['area_name']) ?></strong><small class="review-table-secondary">Pickup <?= $escape($collection['collection_date']) ?></small></td>
                    <td role="cell"><?= $escape($collection['collector_name']) ?><small class="review-table-secondary">Submitted <?= $escape($collection['submitted_at']) ?></small></td>
                    <td role="cell"><?= (int) $collection['record_count'] ?> <span class="scan-mobile-label"><?= (int) $collection['record_count'] === 1 ? 'request' : 'requests' ?></span></td>
                    <td role="cell" class="scan-status">
                        <span class="verification-status <?= $escape(strtolower($collection['verification_status'])) ?>" data-status="<?= $escape($collection['verification_status']) ?>"><?= $escape($labels[$collection['verification_status']]) ?></span>
                    </td>
                    <td role="cell" class="scan-action"><a class="record-action-btn secondary-btn" href="<?= $escape($link(['submission_id' => $collection['schedule_collection_id']])) ?>#collection-details"><?= $collection['verification_status'] === 'PENDING' ? 'Review Submission' : 'View Details' ?></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div><?php endif; ?>
        <?php if ($reviewQueue['pages'] > 1): ?>
            <nav class="review-pagination" aria-label="Submission pages">
                <?php if ($reviewQueue['page'] > 1): ?><a class="secondary-btn" href="<?= $escape($link(['page' => $reviewQueue['page'] - 1])) ?>">Previous</a><?php endif; ?>
                <span>Page <?= (int) $reviewQueue['page'] ?> of <?= (int) $reviewQueue['pages'] ?></span>
                <?php if ($reviewQueue['page'] < $reviewQueue['pages']): ?><a class="secondary-btn" href="<?= $escape($link(['page' => $reviewQueue['page'] + 1])) ?>">Next</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    </section>
    <?php else: $selected = $selectedCollection; $overview = $selected['overview']; $reviewable = $selected['can_reject'] && $selected['records']; ?>
    <section class="records-list-card collection-review-details" id="collection-details" aria-labelledby="review-details-title">
        <div class="records-list-heading review-details-heading">
            <div>
                <h1 id="review-details-title">Collection Review · SCH-<?= (int) $selected['schedule_id'] ?></h1>
                <p class="review-metadata">Submission #<?= (int) $selected['schedule_collection_id'] ?> · <?= $escape($selected['area_name']) ?> · <?= $escape($selected['collection_date']) ?></p>
            </div>
            <a class="primary-btn review-back-link" href="<?= $escape($link()) ?>"><span aria-hidden="true">←</span> Back to submissions</a>
        </div>
        <p><span class="verification-status <?= $escape(strtolower($selected['verification_status'])) ?>"><?= $escape($labels[$selected['verification_status']]) ?></span> <?php if ($selected['verification_status'] === 'VERIFIED'): ?><span class="review-metadata-inline">Schedule completed</span><?php endif; ?></p>
        <p class="review-metadata">Submitted by <?= $escape($selected['collector_name']) ?> · <?= $escape($selected['submitted_at']) ?></p>
        <?php if ($selected['assigned_collector_name'] !== $selected['collector_name']): ?>
            <p class="review-metadata">Assigned Collector · <?= $escape($selected['assigned_collector_name']) ?></p>
        <?php endif; ?>
        <?php if ($selected['verification_status'] === 'DRAFT'): ?>
            <p>The Collector is correcting this submission. It will return to Pending Review when resubmitted.</p>
        <?php elseif ($selected['verification_status'] === 'PENDING' && $selected['last_return']): ?>
            <p>Resubmitted after correction. Review each pickup request again.</p>
        <?php endif; ?>
        <?php if (in_array($selected['verification_status'], ['VERIFIED', 'REJECTED'], true)): ?>
            <p class="review-metadata">Reviewed by <?= $escape($selected['reviewer_name']) ?> · <?= $escape($selected['verified_at']) ?></p>
            <?php if ($selected['verification_note'] !== null && $selected['verification_note'] !== ''): ?>
                <p class="collection-note"><strong><?= $selected['verification_status'] === 'REJECTED' ? 'Rejection reason' : 'Officer note' ?>:</strong> <?= $escape($selected['verification_note']) ?></p>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($selected['integrity_error']): ?><p class="officer-form-error" role="alert">Data integrity concern: <?= $escape($selected['integrity_error']) ?> Collection values have not been changed.</p><?php endif; ?>
        <?php if ($selected['verification_status'] === 'PENDING' && $selected['schedule_status'] !== 'COLLECTION_SUBMITTED'): ?><p class="officer-form-error" role="alert">The schedule and submission statuses are inconsistent. Review decisions are unavailable until this is investigated.</p><?php endif; ?>
        <h2 class="review-section-title">Collection Overview</h2>
        <div class="record-summary-grid" data-review-overview>
            <?php foreach (['requests'=>'Total requests','COLLECTED'=>'Collected','PARTIAL'=>'Partially collected','NOT_COLLECTED'=>'Not collected','actual_quantity'=>'Units collected','actual_weight_kg'=>'Weight collected (kg)'] as $key=>$label): ?><div><span><?= $escape($label) ?></span><strong data-total="<?= $escape($key) ?>"><?= $escape($overview[$key]) ?></strong></div><?php endforeach; ?>
        </div>
        <?php if ($overview['missing_weights']): ?><p role="alert">Recorded weight is incomplete: <?= (int) $overview['missing_weights'] ?> collected item entries have no measured weight.</p><?php endif; ?>
        <?php if (!$selected['records']): ?><p class="officer-form-error">No collection records were saved. This submission cannot be verified.</p><?php endif; ?>
        <h2 class="review-section-title">Pickup Requests</h2>
        <?php foreach ($selected['records'] as $record): ?>
            <details class="record-submissions-section" data-review-request="<?= (int) $record['request_id'] ?>">
                <summary>Request #<?= (int) $record['request_id'] ?> · <?= $escape($record['resident_name']) ?> · <?= $escape(ucfirst(strtolower(str_replace('_', ' ', $record['pickup_result'])))) ?></summary>
                <div class="review-request-content">
                <?php $requestId = (int) $record['request_id']; ?>
                <?php if (isset($selected['last_return']['reasons'][$requestId])): ?>
                    <p class="collection-note"><strong>Previous correction:</strong> <?= $escape($selected['last_return']['reasons'][$requestId]) ?></p>
                <?php endif; ?>
                <p><?= $escape($record['pickup_address']) ?></p>
                <p>Attempted: <?= $escape($record['pickup_attempted_at']) ?></p>
                <p class="collection-note"><strong>Collector note:</strong> <?= $escape($record['collector_note']) ?></p>
                <?php if (!$record['items']): ?><p class="officer-form-error">No request items are available. This submission cannot be verified.</p><?php else: ?>
                <div class="record-submissions-table-wrapper">
                    <table class="record-submissions-table" aria-label="Items for Request #<?= (int) $record['request_id'] ?>">
                        <thead>
                            <tr><th scope="col">Item</th><th scope="col">Qty collected</th><th scope="col">Weight (kg)</th><th scope="col">Outcome</th><th scope="col">Condition &amp; risk</th><th scope="col">Notes</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($record['items'] as $item): ?>
                                <tr>
                                    <td>
                                        <strong><?= $escape($item['item_name']) ?></strong>
                                        <small class="review-table-secondary"><?= $escape($item['category_name']) ?> · #<?= (int) $item['request_item_id'] ?></small>
                                        <?php if ($item['record_item_id'] === null): ?><strong class="review-table-warning">Missing actual collection data</strong><?php endif; ?>
                                        <?php if ($item['item_request_id'] != $record['request_id']): ?><strong class="review-table-warning">Item belongs to another request</strong><?php endif; ?>
                                    </td>
                                    <td><strong><?= $escape($item['actual_quantity']) ?></strong><small class="review-table-secondary">of <?= $escape($item['requested_quantity']) ?> requested</small></td>
                                    <td><?= $escape($item['actual_weight_kg']) ?></td>
                                    <td><?= $escape($item['item_result'] === null ? null : ucfirst(strtolower(str_replace('_', ' ', $item['item_result'])))) ?></td>
                                    <td>
                                        <?= $escape($item['actual_condition'] === null ? null : ucfirst(strtolower($item['actual_condition']))) ?>
                                        <?php if ($item['actual_risk_level'] !== null): ?><small class="review-table-secondary"><?= $escape(ucfirst(strtolower($item['actual_risk_level']))) ?> risk</small><?php endif; ?>
                                    </td>
                                    <td><?= $item['notes'] === null || $item['notes'] === '' ? '—' : $escape($item['notes']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
                <?php if ($reviewable): ?>
                    <fieldset class="request-review-options">
                        <legend>Review request #<?= $requestId ?></legend>
                        <label><input type="radio" name="request_reviews[<?= $requestId ?>]" value="APPROVE" form="pickup-review" required> <span class="review-approve">✓</span> Approve record</label>
                        <label><input type="radio" name="request_reviews[<?= $requestId ?>]" value="CORRECT" form="pickup-review" required> <span class="review-correct">✕</span> Needs correction</label>
                        <label class="request-review-reason">Reason if correction is needed
                            <textarea name="correction_reasons[<?= $requestId ?>]" form="pickup-review" rows="2" maxlength="500"></textarea>
                        </label>
                    </fieldset>
                <?php endif; ?>
                </div>
            </details>
        <?php endforeach; ?>
        <?php if ($reviewable): ?>
            <h2 class="review-section-title">Review Decision</h2>
            <p>Approve every record to verify the collection. Mark any record that needs correction and give a reason to return the schedule to the Collector.</p>
            <form id="pickup-review" method="post" action="<?= $escape($reviewUrl . '/' . $selected['schedule_collection_id'] . '/review?' . http_build_query($reviewFilters)) ?>">
                <input type="hidden" name="_csrf_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="decision" value="REVIEW">
                <input type="hidden" name="return_id" value="<?= htmlspecialchars($selected['last_return']['id'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                <button class="primary-btn" type="submit">Save Request Reviews</button>
            </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</section>
