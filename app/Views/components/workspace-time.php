<?php
// Keep the local database time and full precision without applying a timezone conversion.
return static function (?string $value): string {
    if (!$value) {
        return 'Not recorded';
    }
    $safe = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/D', $value)) {
        return $safe;
    }

    [$date, $time] = explode(' ', $safe);
    return '<time class="table-date" datetime="' . $date . 'T' . $time . '">' . $date
        . '<span class="table-secondary-text">' . $time . '</span></time>';
};
