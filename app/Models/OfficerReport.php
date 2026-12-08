<?php
declare(strict_types=1);

final class OfficerReport extends Model
{
    public function campaigns(): array
    {
        return $this->query(
            'SELECT campaign_id, campaign_name FROM monthly_campaigns ORDER BY campaign_month DESC'
        )->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function summary(int $officer, ?int $campaignId): array
    {
        $schedules = $this->schedules($officer, $campaignId);
        $elots = (new OfficerELot($this->db))->reportRows($officer, $campaignId);
        foreach ($elots as &$lot) {
            $lot['weightKg'] = (float) $lot['weightKg'];
            $lot['bids'] = (int) $lot['bids'];
        }
        unset($lot);

        $requests = ['submitted' => 0, 'approved' => 0, 'assigned' => 0, 'collected' => 0, 'rejected' => 0];
        $performance = [];
        $openSchedules = 0;
        foreach ($schedules as $row) {
            $assigned = $row['has_assignment'] ? (int) $row['eligible'] : 0;
            $collected = (int) $row['collected'];
            $requests['submitted'] += (int) $row['submitted'];
            $requests['approved'] += (int) $row['approved'];
            $requests['assigned'] += $assigned;
            $requests['collected'] += $collected;
            $requests['rejected'] += (int) $row['rejected'];
            if ($row['within_cutoff'] && $row['eligible'] < $row['request_capacity']) {
                $openSchedules++;
            }

            $performance[] = [
                'schedule' => sprintf('SCH-%04d', $row['schedule_id']),
                'area' => $row['area_name'],
                'date' => (new DateTimeImmutable($row['collection_date']))->format('d M Y'),
                'assigned' => $assigned,
                'collected' => $collected,
                'pending' => $row['is_verified'] ? 0 : max(0, $assigned - $collected),
                'verified' => $row['is_verified'] ? $collected : 0,
                'weightKg' => (float) $row['weight_kg'],
            ];
        }

        return [
            'metrics' => [
                'scheduledAreas' => count(array_unique(array_column($schedules, 'postal_area_id'))),
                'openSchedules' => $openSchedules,
                'submittedRequests' => $requests['submitted'],
                'verifiedCollections' => array_sum(array_column($performance, 'verified')),
                'activeElots' => count(array_filter($elots, static fn (array $lot): bool =>
                    in_array($lot['status'], ['OPEN_FOR_BIDDING', 'AWARDED'], true)
                )),
                'totalWeightKg' => array_sum(array_column($performance, 'weightKg')),
            ],
            'requests' => $requests,
            'performance' => $performance,
            'elots' => $elots,
            'feedback' => (new OfficerFeedback($this->db))->counts($officer, $campaignId),
        ];
    }

    private function schedules(int $officer, ?int $campaignId): array
    {
        $params = ['officer' => $officer];
        $campaign = '';
        if ($campaignId !== null) {
            $campaign = ' AND s.campaign_id = :campaign';
            $params['campaign'] = $campaignId;
        }

        return $this->query("SELECT s.schedule_id, s.postal_area_id, a.area_name, s.collection_date, s.request_capacity,
            s.schedule_status = 'OPEN' AND s.request_cutoff_at >= CURRENT_TIMESTAMP AS within_cutoff,
            EXISTS (SELECT 1 FROM schedule_assignments sa
                WHERE sa.schedule_id = s.schedule_id AND sa.unassigned_at IS NULL) AS has_assignment,
            COALESCE(sc.verification_status = 'VERIFIED', 0) AS is_verified,
            COUNT(r.request_id) AS submitted,
            COUNT(CASE WHEN r.request_status IN ('APPROVED', 'COMPLETED') THEN 1 END) AS approved,
            COUNT(CASE WHEN r.request_status NOT IN ('REJECTED', 'CANCELLED') THEN 1 END) AS eligible,
            COUNT(CASE WHEN r.request_status = 'REJECTED' THEN 1 END) AS rejected,
            COUNT(CASE WHEN sc.verification_status IN ('PENDING', 'VERIFIED')
                AND cr.pickup_result IN ('COLLECTED', 'PARTIAL') THEN 1 END) AS collected,
            COALESCE((SELECT SUM(ci.actual_weight_kg) FROM collection_records records
                JOIN collection_record_items ci ON ci.collection_record_id = records.collection_record_id
                WHERE records.schedule_collection_id = sc.schedule_collection_id
                    AND sc.verification_status = 'VERIFIED' AND ci.actual_quantity > 0), 0) AS weight_kg
            FROM area_collection_schedules s
            JOIN postal_code_areas a ON a.postal_area_id = s.postal_area_id
            LEFT JOIN e_waste_requests r ON r.schedule_id = s.schedule_id
            LEFT JOIN schedule_collections sc ON sc.schedule_id = s.schedule_id
            LEFT JOIN collection_records cr ON cr.request_id = r.request_id
                AND cr.schedule_collection_id = sc.schedule_collection_id
            WHERE s.created_by_officer_user_id = :officer" . $campaign . "
            GROUP BY s.schedule_id, s.postal_area_id, a.area_name, s.collection_date, s.request_capacity,
                s.schedule_status, s.request_cutoff_at, sc.schedule_collection_id, sc.verification_status
            ORDER BY s.collection_date DESC, s.schedule_id DESC", $params)->fetchAll();
    }
}
