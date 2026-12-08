(() => {
    'use strict';

    const page = document.querySelector('[data-report-page]');
    if (!page) return;

    const data = JSON.parse(page.querySelector('[data-report-data]').textContent);
    const performanceBody = page.querySelector('[data-report-performance-body]');
    const elotsBody = page.querySelector('[data-report-elots-body]');

    const elotStatuses = {
        OPEN_FOR_BIDDING: { label: 'Open for bidding', className: 'open' },
        AWARDED: { label: 'Awarded', className: 'awarded' },
        COMPLETED: { label: 'Completed', className: 'completed' },
    };

    /* ------------------------------ helpers ------------------------------ */
    const NONE = '—';
    const intFormat = new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 });
    const kgFormat = new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 3 });

    const toNumber = (value) => (typeof value === 'number' && Number.isFinite(value) ? value : null);
    const formatCount = (value) => (toNumber(value) === null ? NONE : intFormat.format(value));
    const formatKg = (value) => (toNumber(value) === null ? NONE : `${kgFormat.format(value)} kg`);
    const plural = (count, word) => `${intFormat.format(count)} ${word}${count === 1 ? '' : 's'}`;

    const createElement = (tag, className, text) => {
        const element = document.createElement(tag);
        if (className) {
            element.className = className;
        }
        if (text !== undefined) {
            element.textContent = String(text);
        }
        return element;
    };

    const createCell = (text, className) => createElement('td', className, text);

    const setBarWidth = (fill, value, max) => {
        const amount = toNumber(value) || 0;
        const width = max > 0 ? Math.max(0, Math.min(100, (amount / max) * 100)) : 0;
        fill.style.setProperty('--rp-w', `${width}%`);
        fill.classList.toggle('is-zero', width === 0);
    };

    /* ------------------------------ renderers ----------------------------- */
    const renderMetrics = (data) => {
        const metrics = data.metrics || {};
        page.querySelectorAll('[data-report-metric]').forEach((element) => {
            const key = element.dataset.reportMetric;
            element.textContent = key === 'totalWeight'
                ? formatKg(metrics.totalWeightKg)
                : formatCount(metrics[key]);
        });
    };

    const renderRequestBars = (data) => {
        const requests = data.requests || {};
        const note = page.querySelector('[data-request-note]');
        const axis = page.querySelector('[data-request-axis]');
        const axisMax = page.querySelector('[data-request-axis-max]');
        const values = Array.from(page.querySelectorAll('[data-request-metric]'))
            .map((element) => toNumber(requests[element.dataset.requestMetric]) || 0);
        const max = Math.max(0, ...values);

        if (note && note.dataset.defaultText === undefined) {
            note.dataset.defaultText = note.textContent.replace(/\s+/g, ' ').trim();
        }

        page.querySelectorAll('[data-request-metric]').forEach((element) => {
            element.textContent = formatCount(requests[element.dataset.requestMetric]);
        });
        page.querySelectorAll('[data-request-fill]').forEach((fill) => {
            setBarWidth(fill, requests[fill.dataset.requestFill], max);
        });

        if (axis && axisMax) {
            axis.hidden = max === 0;
            axisMax.textContent = formatCount(max);
        }
        if (note) {
            note.textContent = max === 0
                ? 'No requests are recorded for this campaign.'
                : `${note.dataset.defaultText} Longest bar = ${plural(max, 'request')}.`;
        }
    };

    // Sums verified weight (and verified/pending counts) per area, largest weight first.
    const aggregateAreas = (rows) => {
        const areas = new Map();
        rows.forEach((row) => {
            const name = String(row.area || 'Unnamed area').trim();
            const entry = areas.get(name) || { area: name, weightKg: 0, verified: 0, pending: 0 };
            entry.weightKg += toNumber(row.weightKg) || 0;
            entry.verified += toNumber(row.verified) || 0;
            entry.pending += toNumber(row.pending) || 0;
            areas.set(name, entry);
        });
        return Array.from(areas.values()).sort((a, b) => (
            b.weightKg - a.weightKg || b.pending - a.pending || a.area.localeCompare(b.area)
        ));
    };

    const renderWeightChart = (data) => {
        const list = page.querySelector('[data-weight-bars]');
        const note = page.querySelector('[data-weight-note]');
        const axis = page.querySelector('[data-weight-axis]');
        const axisMax = page.querySelector('[data-weight-axis-max]');
        const rows = Array.isArray(data.performance) ? data.performance : [];
        const areas = aggregateAreas(rows);
        const max = areas.reduce((largest, entry) => Math.max(largest, entry.weightKg), 0);

        list.replaceChildren();
        list.hidden = areas.length === 0;
        axis.hidden = max === 0;
        axisMax.textContent = formatKg(max);

        areas.forEach((entry) => {
            const item = createElement('li', 'rp-bar-row');
            const label = createElement('span', 'rp-bar-label');
            label.appendChild(createElement('span', 'rp-bar-name', entry.area));
            const meta = createElement('span', 'rp-bar-meta');
            meta.appendChild(document.createTextNode(`${formatCount(entry.verified)} verified · `));
            meta.appendChild(createElement('span', entry.pending > 0 ? 'rp-bar-pending' : '', `${formatCount(entry.pending)} pending`));
            label.appendChild(meta);

            const track = createElement('span', 'rp-bar-track');
            track.setAttribute('aria-hidden', 'true');
            const fill = createElement('span', 'rp-bar-fill');
            setBarWidth(fill, entry.weightKg, max);
            track.appendChild(fill);

            item.append(label, track, createElement('span', 'rp-bar-value', formatKg(entry.weightKg)));
            list.appendChild(item);
        });

        if (!areas.length) {
            note.textContent = 'No collection areas are scheduled for this campaign.';
        } else if (max === 0) {
            note.textContent = 'No verified weight is recorded for this campaign yet. Pending counts are shown beside each area.';
        } else {
            note.textContent = `Bars share one scale. Longest bar = ${formatKg(max)}.`;
        }
    };

    const renderPerformance = (data) => {
        const rows = Array.isArray(data.performance) ? data.performance : [];
        const summary = page.querySelector('[data-pending-summary]');
        let totalPending = 0;
        let schedulesWithPending = 0;

        performanceBody.replaceChildren();
        performanceBody.closest('.report-table-wrapper')?.classList.toggle('is-empty', !rows.length);

        if (!rows.length) {
            const row = document.createElement('tr');
            const cell = createCell('No collection schedules are available for this campaign.', 'report-table-empty');
            cell.colSpan = 8;
            row.appendChild(cell);
            performanceBody.appendChild(row);
        }

        rows.forEach((item) => {
            const pending = toNumber(item.pending) || 0;
            totalPending += pending;
            if (pending > 0) {
                schedulesWithPending += 1;
            }

            const row = document.createElement('tr');
            const pendingCell = document.createElement('td');
            pendingCell.className = 'num';
            pendingCell.appendChild(createElement('span', pending > 0 ? 'rp-pending rp-pending--has' : 'rp-pending', formatCount(item.pending)));

            row.append(
                createCell(item.schedule ?? NONE),
                createCell(item.area ?? NONE),
                createCell(item.date ?? NONE),
                createCell(formatCount(item.assigned), 'num'),
                createCell(formatCount(item.collected), 'num'),
                pendingCell,
                createCell(formatCount(item.verified), 'num'),
                createCell(formatKg(item.weightKg), 'num'),
            );
            performanceBody.appendChild(row);
        });

        if (!rows.length) {
            summary.textContent = 'No schedules';
        } else if (totalPending === 0) {
            summary.textContent = 'No pending collections';
        } else {
            summary.textContent = `Pending: ${intFormat.format(totalPending)} across ${plural(schedulesWithPending, 'schedule')}`;
        }
        summary.classList.toggle('has-pending', totalPending > 0);
    };

    const renderElots = (data) => {
        const items = data.elots;
        elotsBody.replaceChildren();
        elotsBody.closest('.report-table-wrapper')?.classList.toggle('is-empty', !Array.isArray(items) || !items.length);

        if (!Array.isArray(items) || !items.length) {
            const row = document.createElement('tr');
            const message = Array.isArray(items)
                ? 'No E-Lots were created for this campaign.'
                : 'E-Lot data is not available for this campaign.';
            const cell = createCell(message, 'report-table-empty');
            cell.colSpan = 6;
            row.appendChild(cell);
            elotsBody.appendChild(row);
            return;
        }

        items.forEach((item) => {
            const known = elotStatuses[item.status];
            const badge = createElement(
                'span',
                `report-status ${known ? known.className : 'unknown'}`,
                known ? known.label : String(item.status || 'Unknown').replaceAll('_', ' '),
            );
            const statusCell = document.createElement('td');
            statusCell.appendChild(badge);

            const row = document.createElement('tr');
            row.append(
                createCell(item.code ?? NONE),
                createCell(item.category ?? NONE),
                createCell(formatKg(item.weightKg), 'num'),
                createCell(formatCount(item.bids), 'num'),
                statusCell,
                createCell(item.winner ?? NONE),
            );
            elotsBody.appendChild(row);
        });
    };

    const renderCountBars = (list, entries) => {
        const max = entries.reduce((largest, entry) => Math.max(largest, toNumber(entry.count) ?? 0), 0);
        list.hidden = entries.length === 0;
        list.replaceChildren(...entries.map(({ label, count }) => {
            const item = createElement('li', 'rp-bar-row');
            const track = createElement('span', 'rp-bar-track');
            track.setAttribute('aria-hidden', 'true');
            const fill = createElement('span', 'rp-bar-fill');
            setBarWidth(fill, count, max);
            track.appendChild(fill);
            item.append(
                createElement('span', 'rp-bar-label', label),
                track,
                createElement('span', 'rp-bar-value', formatCount(count)),
            );
            return item;
        }));
        return max;
    };

    const renderBids = (data) => {
        const entries = (data.elots ?? []).map(({ code, bids }) => ({ label: code, count: bids }));
        renderCountBars(page.querySelector('[data-bid-bars]'), entries);
        page.querySelector('[data-bid-note]').hidden = entries.length > 0;
    };

    const renderFeedback = (data) => {
        const feedback = data.feedback ?? {};
        const entries = [
            { label: 'Open', count: feedback.OPEN },
            { label: 'In Review', count: feedback.IN_REVIEW },
            { label: 'Resolved', count: feedback.RESOLVED },
        ];
        const max = renderCountBars(page.querySelector('[data-feedback-bars]'), entries);
        page.querySelector('[data-feedback-note]').hidden = max > 0;
    };

    renderMetrics(data);
    renderRequestBars(data);
    renderWeightChart(data);
    renderPerformance(data);
    renderElots(data);
    renderBids(data);
    renderFeedback(data);

    page.querySelector('[data-print-report]').addEventListener('click', () => window.print());
})();
