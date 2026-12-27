<?php
declare(strict_types=1);

final class RecyclerReport extends Model
{
    public function forOwner(int $owner, ReportRange $range): array
    {
        $bidParams = [$owner];
        $bidWhere = 'b.recycler_user_id = ?' . $range->where('b.submitted_at', $bidParams);
        $awardParams = [$owner];
        $awardWhere = "b.recycler_user_id = ? AND b.bid_status = 'WINNING'" . $range->where('b.reviewed_at', $awardParams);
        $statuses = $this->query("SELECT b.bid_status, COUNT(*) FROM recycler_bids b
            WHERE $bidWhere GROUP BY b.bid_status", $bidParams)->fetchAll(PDO::FETCH_KEY_PAIR);
        $handoverCounts = array_fill_keys(['UNRECORDED', 'PENDING', 'SCHEDULED', 'COMPLETED', 'CANCELLED'], 0);
        $awardedValue = '0.00';
        foreach ($this->query("SELECT COALESCE(h.handover_status, 'UNRECORDED') AS status,
            COUNT(*) AS total, SUM(SUM(b.bid_amount)) OVER () AS value FROM recycler_bids b
            LEFT JOIN handover_records h ON h.winning_bid_id = b.bid_id
            WHERE $awardWhere GROUP BY status", $awardParams) as $row) {
            $handoverCounts[$row['status']] = (int) $row['total'];
            $awardedValue = $row['value'];
        }
        $won = (int) ($statuses['WINNING'] ?? 0);
        $lost = (int) ($statuses['REJECTED'] ?? 0);
        return [
            'bidCount' => (int) array_sum($statuses),
            'submittedCount' => (int) ($statuses['SUBMITTED'] ?? 0),
            'wonCount' => $won,
            'rejectedCount' => $lost,
            'withdrawnCount' => (int) ($statuses['WITHDRAWN'] ?? 0),
            'winRate' => $won + $lost > 0 ? number_format(100 * $won / ($won + $lost), 1) . '%' : 'N/A',
            'awardedValue' => ReportRange::decimal($awardedValue, 2),
            'awardedCount' => array_sum($handoverCounts),
            'handoverCounts' => $handoverCounts,
            'awaitingCount' => $handoverCounts['PENDING'] + $handoverCounts['SCHEDULED'],
            'handedCount' => $handoverCounts['COMPLETED'],
            'recentBids' => $this->query("SELECT b.bid_id, b.bid_amount, b.bid_status, b.submitted_at,
                l.e_lot_id, l.lot_code, l.title, c.category_name FROM recycler_bids b
                JOIN e_lots l ON l.e_lot_id = b.e_lot_id JOIN waste_categories c ON c.category_id = l.category_id
                WHERE $bidWhere ORDER BY b.submitted_at DESC, b.bid_id DESC LIMIT 5", $bidParams)->fetchAll(),
            'recentAwards' => $this->query("SELECT b.bid_id, b.bid_amount, b.reviewed_at,
                l.e_lot_id, l.lot_code, l.title, c.category_name, h.handover_status, h.handover_date
                FROM recycler_bids b JOIN e_lots l ON l.e_lot_id = b.e_lot_id
                JOIN waste_categories c ON c.category_id = l.category_id
                LEFT JOIN handover_records h ON h.winning_bid_id = b.bid_id
                WHERE $awardWhere ORDER BY b.reviewed_at DESC, b.bid_id DESC LIMIT 5", $awardParams)->fetchAll(),
        ];
    }
}
