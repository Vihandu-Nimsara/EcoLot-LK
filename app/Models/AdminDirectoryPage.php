<?php
declare(strict_types=1);

final class AdminDirectoryPage
{
    public const SIZE = 20;

    public static function searchTerm(mixed $value): string
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8')
            ? mb_substr(trim($value), 0, 120, 'UTF-8') : '';
    }

    public static function pattern(string $term): string
    {
        return '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    public static function window(int $total, mixed $requested): array
    {
        $pages = max(1, (int) ceil($total / self::SIZE));
        $number = is_scalar($requested) ? filter_var($requested, FILTER_VALIDATE_INT) : false;
        return ['total' => $total, 'page' => min(max(1, (int) $number), $pages), 'pages' => $pages];
    }
}
