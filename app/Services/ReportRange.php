<?php
declare(strict_types=1);

final class ReportRange
{
    public const PRESETS = ['all' => 'All time', '7' => 'Last 7 days', '30' => 'Last 30 days', 'month' => 'This month', 'custom' => 'Custom dates'];

    private function __construct(public readonly string $preset, public readonly string $from, public readonly string $to)
    {
    }

    public static function fromQuery(array $query): self
    {
        $preset = $query['period'] ?? 'all';
        if (!is_string($preset) || !isset(self::PRESETS[$preset])) {
            throw new InvalidArgumentException('Choose a valid report period.');
        }
        $zone = new DateTimeZone('Asia/Colombo');
        $today = new DateTimeImmutable('today', $zone);
        if ($preset === 'all') {
            return new self($preset, '', '');
        }
        if ($preset !== 'custom') {
            $from = $preset === 'month' ? $today->modify('first day of this month') : $today->modify('-' . ((int) $preset - 1) . ' days');
            return new self($preset, $from->format('Y-m-d'), $today->format('Y-m-d'));
        }
        $from = self::parseDate($query['from'] ?? null, $zone);
        $to = self::parseDate($query['to'] ?? null, $zone);
        if ($from > $to || $from->diff($to)->days > 730) {
            throw new InvalidArgumentException('Choose dates in order and no more than 731 calendar days.');
        }
        return new self($preset, $from->format('Y-m-d'), $to->format('Y-m-d'));
    }

    private static function parseDate(mixed $value, DateTimeZone $zone): DateTimeImmutable
    {
        if (is_string($value) && preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', $value) === 1) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
            if ($date && $date->format('Y-m-d') === $value && $value !== '9999-12-31') {
                return $date;
            }
        }
        throw new InvalidArgumentException('Enter valid start and end dates.');
    }

    /** Column identifiers are supplied by repository queries. */
    public function where(string $column, array &$parameters): string
    {
        if ($this->preset === 'all') {
            return '';
        }
        $parameters[] = $this->from . ' 00:00:00';
        $parameters[] = (new DateTimeImmutable($this->to, new DateTimeZone('Asia/Colombo')))
            ->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        return " AND $column >= ? AND $column < ?";
    }

    /** Display database DECIMAL strings without conversion to floating point. */
    public static function decimal(?string $value, int $scale): string
    {
        if ($value === null) {
            return 'Not recorded';
        }
        [$whole, $fraction] = explode('.', $value . '.');
        return preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) . '.' . str_pad($fraction, $scale, '0');
    }
}
