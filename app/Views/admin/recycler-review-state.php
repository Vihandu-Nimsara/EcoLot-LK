<?php
// Shared presentation only. Every decision is revalidated by the review endpoints.
$reviewLinks = static function (string $status, int $renewals, int $changes, bool $scope): array {
    if ($status === 'PENDING') return ['licence-review' => 'Review application'];
    if (!in_array($status, ['VERIFIED','SUSPENDED'], true)) return [];
    $links = [];
    if ($renewals) $links['licence-updates'] = 'Review renewal';
    if ($scope) $links['licence-scope'] = 'Review scope';
    if ($changes) $links['capability-changes'] = "Review changes ($changes)";
    return $links;
};
$licenceState = static function (?string $state, bool $expired, bool $reviewed): string {
    if (!$state) return 'Not selected';
    if ($state === 'VALID') {
        if ($expired) return 'Expired';
        return $reviewed ? 'Valid' : 'Review unconfirmed';
    }
    return ucfirst(strtolower($state));
};
