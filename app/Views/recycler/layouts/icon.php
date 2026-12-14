<?php
// Icons shared by the Recycler workspace.
return static function (string $name): string {
    $paths = [
        'lots' => '<path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Zm0 9 8-4.5M12 12 4 7.5M12 12v9"/>',
        'bid' => '<path d="M7 3h10v18H7zM10 8h4m-4 4h4m-4 4h4"/>',
        'award' => '<path d="M8 4h8v5a4 4 0 0 1-8 0V4Zm0 2H4v2a4 4 0 0 0 4 4m8-6h4v2a4 4 0 0 1-4 4m-4 1v5m-4 2h8"/>',
        'handover' => '<path d="M3 6h11v11H3zM14 10h4l3 3v4h-7"/><circle cx="7" cy="17" r="2"/><circle cx="17" cy="17" r="2"/>',
        'menu' => '<path d="M3 6h18M3 12h18M3 18h18"/>',
    ];
    return '<svg class="recycler-icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ($paths[$name] ?? '') . '</svg>';
};
