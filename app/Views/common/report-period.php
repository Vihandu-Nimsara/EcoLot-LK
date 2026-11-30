<label>Period
    <select name="period">
        <?php foreach (ReportRange::PRESETS as $key => $label): ?>
            <option value="<?= $escape($key) ?>" <?= ($range->preset ?? 'all') === (string) $key ? 'selected' : '' ?>><?= $escape($label) ?></option>
        <?php endforeach; ?>
    </select>
</label>
<label>Custom start <input type="date" name="from" value="<?= $escape(($range->preset ?? '') === 'custom' ? $range->from : '') ?>"></label>
<label>Custom end <input type="date" name="to" value="<?= $escape(($range->preset ?? '') === 'custom' ? $range->to : '') ?>"></label>
