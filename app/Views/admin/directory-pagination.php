<?php
$escapePage = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$pageLink = static fn (int $page): string => $escapePage($directoryUrl . '?' . http_build_query(
    array_filter($directoryQuery, static fn ($value): bool => $value !== '') + ['page' => $page]
));
?>
<nav class="directory-pagination" aria-label="Directory pagination">
    <span><?= (int) $directoryPage['total'] ?> matching records · Page <?= (int) $directoryPage['page'] ?> of <?= (int) $directoryPage['pages'] ?></span>
    <div>
        <?php if ($directoryPage['page'] > 1): ?><a href="<?= $pageLink($directoryPage['page'] - 1) ?>">Previous page</a><?php endif; ?>
        <?php if ($directoryPage['page'] < $directoryPage['pages']): ?><a href="<?= $pageLink($directoryPage['page'] + 1) ?>">Next page</a><?php endif; ?>
    </div>
</nav>
