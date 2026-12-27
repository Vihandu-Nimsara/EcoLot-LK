<label>Period
    <select name="period" data-report-period>
        <?php foreach (ReportRange::PRESETS as $key => $label): ?>
            <option value="<?= $escape($key) ?>" <?= ($range->preset ?? 'all') === (string) $key ? 'selected' : '' ?>><?= $escape($label) ?></option>
        <?php endforeach; ?>
    </select>
</label>
<label data-report-custom>Custom start <input type="date" name="from" value="<?= $escape(($range->preset ?? '') === 'custom' ? $range->from : '') ?>"></label>
<label data-report-custom>Custom end <input type="date" name="to" value="<?= $escape(($range->preset ?? '') === 'custom' ? $range->to : '') ?>"></label>
<script>
(() => {
    const period = document.currentScript.parentElement.querySelector("[data-report-period]");
    const dates = Array.from(period.form.querySelectorAll("[data-report-custom]"));
    const sync = () => {
        const custom = period.value === "custom";
        dates.forEach((label) => {
            label.hidden = !custom;
            label.querySelector("input").disabled = !custom;
        });
    };
    period.addEventListener("change", sync);
    window.addEventListener("pageshow", sync);
    sync();
})();
</script>
