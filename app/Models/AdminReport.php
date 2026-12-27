<?php
declare(strict_types=1);

final class AdminReport extends Model
{
    public const TABS = [
        'overview' => 'Overview', 'collections' => 'Collections', 'lots' => 'E-Lots & Bids',
        'recyclers' => 'Recyclers', 'audit' => 'Audit Records',
    ];
    public const PAGE_SIZE = 25;

    public function filterOptions(string $tab): array
    {
        if (!in_array($tab, ['collections', 'lots'], true)) {
            return [];
        }
        $options = ['category' => $this->query('SELECT category_id, category_name FROM waste_categories
            ORDER BY category_name, category_id LIMIT 200')->fetchAll(PDO::FETCH_KEY_PAIR)];
        if ($tab === 'collections') {
            $options['area'] = $this->query('SELECT postal_area_id, area_name FROM postal_code_areas
                ORDER BY area_name, postal_area_id LIMIT 200')->fetchAll(PDO::FETCH_KEY_PAIR);
            $options['campaign'] = $this->query('SELECT campaign_id, campaign_name FROM monthly_campaigns
                ORDER BY campaign_month DESC, campaign_id LIMIT 200')->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        return $options;
    }

    public function load(string $tab, ReportRange $range, array $filters): array
    {
        return match ($tab) {
            'overview' => $this->overview($range),
            'collections' => $this->collections($range, $filters),
            'lots' => $this->lots($range, $filters),
            'recyclers' => $this->recyclers($filters),
            'audit' => $this->audit($range, $filters),
        };
    }

    private function overview(ReportRange $range): array
    {
        $params = [];
        $requests = $this->query('SELECT request_status AS status, COUNT(*) AS total FROM e_waste_requests WHERE 1'
            . $range->where('submitted_at', $params) . ' GROUP BY request_status', $params)->fetchAll();
        $params = [];
        $verified = $this->query("SELECT SUM(ci.actual_weight_kg) AS kg,
            COUNT(*) - COUNT(ci.actual_weight_kg) AS missing FROM schedule_collections sc
            JOIN collection_records cr USING (schedule_collection_id) JOIN collection_record_items ci USING (collection_record_id)
            WHERE sc.verification_status = 'VERIFIED' AND ci.item_result IN ('COLLECTED','PARTIAL')"
            . $range->where('sc.verified_at', $params), $params)->fetch();
        $award = $this->awardOutcomes($range, null);
        $params = [];
        $completed = $this->query("SELECT COUNT(*) FROM handover_records h JOIN recycler_bids b ON b.bid_id = h.winning_bid_id
            WHERE h.handover_status = 'COMPLETED' AND b.bid_status = 'WINNING'" . $range->where('h.handover_date', $params), $params)->fetchColumn();
        $params = [];
        $trend = $this->query("SELECT DATE_FORMAT(cr.pickup_attempted_at, '%Y-%m') AS month, COUNT(*) AS total
            FROM collection_records cr WHERE 1" . $range->where('cr.pickup_attempted_at', $params)
            . ' GROUP BY month ORDER BY month DESC LIMIT 12', $params)->fetchAll();
        $params = [];
        $categories = $this->query("SELECT c.category_name, SUM(ci.actual_weight_kg) AS kg
            FROM schedule_collections sc JOIN collection_records cr USING (schedule_collection_id)
            JOIN collection_record_items ci USING (collection_record_id) JOIN request_items ri USING (request_item_id)
            JOIN e_waste_items i USING (waste_item_id) JOIN waste_categories c ON c.category_id = i.category_id
            WHERE sc.verification_status = 'VERIFIED' AND ci.item_result IN ('COLLECTED','PARTIAL')"
            . $range->where('sc.verified_at', $params) . ' GROUP BY c.category_id, c.category_name ORDER BY kg DESC, c.category_id LIMIT 25',
            $params)->fetchAll();
        return [
            'cards' => [
                'Submitted pickup requests' => array_sum(array_column($requests, 'total')),
                'Verified collected weight (kg)' => ReportRange::decimal($verified['kg'], 3),
                'Verified items missing weight' => $verified['missing'],
                'E-Lots awarded' => array_sum(array_column($award, 'total')),
                'Completed handover events' => $completed,
            ],
            'charts' => [
                'Request submission cohort by current status' => $requests,
                'Collection attempts by month (latest 12)' => $trend,
            ],
            'tables' => [['Verified collection weight by category (top 25)', ['Category', 'Verified kg'], $categories]],
        ];
    }

    private function collections(ReportRange $range, array $filters): array
    {
        $params = [];
        $where = $range->where('cr.pickup_attempted_at', $params);
        foreach (['area' => 's.postal_area_id', 'campaign' => 's.campaign_id'] as $key => $column) {
            if ($filters[$key] !== '') {
                $where .= " AND $column = ?";
                $params[] = $filters[$key];
            }
        }
        $base = ' FROM collection_records cr JOIN schedule_collections sc USING (schedule_collection_id)
            JOIN area_collection_schedules s USING (schedule_id) JOIN monthly_campaigns m USING (campaign_id)
            JOIN postal_code_areas a USING (postal_area_id)';
        $itemJoin = ' JOIN collection_record_items ci USING (collection_record_id)
            JOIN request_items ri USING (request_item_id) JOIN e_waste_items i USING (waste_item_id)
            JOIN waste_categories c ON c.category_id = i.category_id';
        $itemParams = $params;
        $itemWhere = " WHERE ci.item_result IN ('COLLECTED','PARTIAL')" . $where;
        if ($filters['category'] !== '') {
            $itemWhere .= ' AND c.category_id = ?';
            $itemParams[] = $filters['category'];
        }
        $measure = "SUM(ci.actual_quantity) AS quantity, SUM(ci.actual_weight_kg) AS actual_kg,
            SUM(CASE WHEN sc.verification_status = 'VERIFIED' THEN ci.actual_weight_kg END) AS verified_kg,
            COUNT(*) - COUNT(ci.actual_weight_kg) AS missing";
        $totals = $this->query("SELECT $measure" . $base . $itemJoin . $itemWhere, $itemParams)->fetch();
        $group = $this->page("SELECT c.category_name, i.item_name, ci.actual_risk_level, $measure" . $base . $itemJoin . $itemWhere
            . ' GROUP BY c.category_id, c.category_name, i.waste_item_id, i.item_name, ci.actual_risk_level
                ORDER BY c.category_name, c.category_id, i.item_name, i.waste_item_id, ci.actual_risk_level', $itemParams, $filters['page']);
        $outcomes = $this->query('SELECT cr.pickup_result, COUNT(*) AS total' . $base . ' WHERE 1' . $where
            . ' GROUP BY cr.pickup_result ORDER BY cr.pickup_result', $params)->fetchAll();
        $performance = $this->query('SELECT m.campaign_name, a.area_name, COUNT(*) AS attempts,
            SUM(cr.pickup_result IN (\'COLLECTED\',\'PARTIAL\')) AS collected'
            . $base . ' WHERE 1' . $where . ' GROUP BY m.campaign_id, m.campaign_name, a.postal_area_id, a.area_name
                ORDER BY attempts DESC, m.campaign_id, a.postal_area_id LIMIT 25', $params)->fetchAll();
        return [
            'cards' => [
                'Actual items collected' => $totals['quantity'] ?? 0,
                'Actual recorded weight (kg)' => ReportRange::decimal($totals['actual_kg'], 3),
                'Verified portion (kg)' => ReportRange::decimal($totals['verified_kg'], 3),
                'Collected items missing weight' => $totals['missing'],
            ],
            'tables' => [
                ['Collected items by category and recorded risk', ['Category', 'Item', 'Collected risk', 'Quantity', 'Actual kg', 'Verified kg', 'Missing weights'], $group['rows']],
                ['Pickup outcomes across selected areas and campaigns', ['Outcome', 'Attempts'], $outcomes],
                ['Collection performance by campaign and area (top 25 by attempts)', ['Campaign', 'Area', 'Attempts', 'Collected or partial'], $performance],
            ],
            'hasNext' => $group['hasNext'],
        ];
    }

    private function awardOutcomes(ReportRange $range, ?string $category): array
    {
        $params = [];
        $where = $range->where('b.reviewed_at', $params);
        if ($category !== null && $category !== '') {
            $where .= ' AND l.category_id = ?';
            $params[] = $category;
        }
        return $this->query("SELECT COALESCE(h.handover_status, 'UNRECORDED') AS status,
            COUNT(*) AS total, SUM(b.bid_amount) AS amount FROM recycler_bids b
            JOIN e_lots l ON l.e_lot_id = b.e_lot_id LEFT JOIN handover_records h ON h.winning_bid_id = b.bid_id
            WHERE b.bid_status = 'WINNING'" . $where . ' GROUP BY status ORDER BY status', $params)->fetchAll();
    }

    private function lots(ReportRange $range, array $filters): array
    {
        $lotParams = [];
        $lotWhere = $range->where('l.created_at', $lotParams);
        $bidParams = [];
        $bidWhere = $range->where('b.submitted_at', $bidParams);
        if ($filters['category'] !== '') {
            $lotWhere .= ' AND l.category_id = ?';
            $bidWhere .= ' AND l.category_id = ?';
            $lotParams[] = $bidParams[] = $filters['category'];
        }
        $lots = $this->query('SELECT l.lot_status, COUNT(*) FROM e_lots l WHERE 1' . $lotWhere
            . ' GROUP BY l.lot_status', $lotParams)->fetchAll();
        $bids = $this->query('SELECT b.bid_status, COUNT(*) FROM recycler_bids b JOIN e_lots l USING (e_lot_id) WHERE 1'
            . $bidWhere . ' GROUP BY b.bid_status', $bidParams)->fetchAll();
        $participation = $this->query('SELECT COUNT(DISTINCT b.recycler_user_id) AS recyclers,
            COUNT(DISTINCT b.e_lot_id) AS lots FROM recycler_bids b JOIN e_lots l USING (e_lot_id) WHERE 1'
            . $bidWhere, $bidParams)->fetch();
        $awards = array_column($this->awardOutcomes($range, $filters['category']), null, 'status');
        $outcomes = [];
        foreach (['UNRECORDED', 'PENDING', 'SCHEDULED', 'COMPLETED', 'CANCELLED'] as $status) {
            $outcomes[] = [$status, $awards[$status]['total'] ?? 0, $awards[$status]['amount'] ?? '0.00'];
        }
        return [
            'cards' => ['Participating recyclers' => $participation['recyclers'], 'E-Lots receiving bids' => $participation['lots'],
                'Awarded E-Lots' => array_sum(array_column($outcomes, 1))],
            'tables' => [
                ['E-Lots created by current status', ['Lot status', 'E-Lots'], $lots],
                ['Bids submitted by current outcome', ['Bid status', 'Bids'], $bids],
                ['Awards by current handover outcome', ['Handover', 'Awards', 'Awarded value (LKR)'], $outcomes],
            ],
        ];
    }

    private function recyclers(array $filters): array
    {
        $result = $this->page("SELECT r.user_id, r.company_name, r.verification_status, u.account_status,
            lic.license_status, CASE WHEN lic.license_id IS NULL THEN 'No selection'
                WHEN lic.reviewed_by_admin_user_id IS NULL OR lic.reviewed_at IS NULL THEN 'Review missing'
                WHEN lic.expiry_date < CURRENT_DATE THEN 'Expired by date' ELSE 'Review recorded' END AS licence_review,
            lic.expiry_date,
            (SELECT COUNT(*) FROM recycler_capabilities c WHERE c.recycler_user_id = r.user_id AND c.capability_status = 'APPROVED') AS capabilities,
            (SELECT COUNT(*) FROM recycler_license_update_requests q WHERE q.recycler_user_id = r.user_id AND q.request_status = 'PENDING') AS renewals,
            (SELECT COUNT(*) FROM recycler_capability_change_requests q WHERE q.recycler_user_id = r.user_id AND q.request_status = 'PENDING') AS changes,
            (SELECT COUNT(*) FROM recycler_bids b WHERE b.recycler_user_id = r.user_id) AS bids,
            (SELECT COUNT(*) FROM recycler_bids b WHERE b.recycler_user_id = r.user_id AND b.bid_status = 'WINNING') AS awards,
            (SELECT COUNT(*) FROM recycler_bids b JOIN handover_records h ON h.winning_bid_id = b.bid_id
                WHERE b.recycler_user_id = r.user_id AND b.bid_status = 'WINNING' AND h.handover_status = 'COMPLETED') AS handovers
            FROM authorized_recyclers r JOIN users u ON u.user_id = r.user_id
            LEFT JOIN recycler_licenses lic ON lic.license_id = r.current_license_id AND lic.recycler_user_id = r.user_id
            ORDER BY r.user_id DESC", [], $filters['page']);
        return ['tables' => [['Recycler register', ['ID', 'Company', 'Registration', 'Account', 'Licence state', 'Review and date',
            'Expiry', 'Approved categories', 'Pending renewals', 'Pending changes', 'Bids', 'Awards', 'Completed handovers'], $result['rows']]],
            'hasNext' => $result['hasNext']];
    }

    private function audit(ReportRange $range, array $filters): array
    {
        $params = [];
        $where = $range->where('a.created_at', $params);
        if ($filters['action'] !== '') {
            $where .= ' AND a.action_type = ?';
            $params[] = $filters['action'];
        }
        if ($filters['q'] !== '') {
            $where .= " AND (a.action_type LIKE ? ESCAPE '!' OR a.entity_type LIKE ? ESCAPE '!' OR CAST(a.entity_id AS CHAR) = ?)";
            $term = '%' . strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            array_push($params, $term, $term, $filters['q']);
        }
        $result = $this->page("SELECT a.created_at,
            CASE WHEN a.actor_user_id IS NULL THEN 'System or unavailable'
                 ELSE CONCAT('User #', a.actor_user_id, ' · ', u.full_name) END AS actor,
            a.action_type, a.entity_type, a.entity_id
            FROM audit_logs a LEFT JOIN users u ON u.user_id = a.actor_user_id
            WHERE 1 $where ORDER BY a.created_at DESC, a.audit_id DESC", $params, $filters['page']);
        return ['tables' => [['Recorded audit events', ['Timestamp (SLT)', 'Actor (current name)', 'Action', 'Entity', 'Reference'], $result['rows']]],
            'hasNext' => $result['hasNext']];
    }

    private function page(string $sql, array $params, int $page): array
    {
        $limit = self::PAGE_SIZE + 1;
        $offset = ($page - 1) * self::PAGE_SIZE;
        $rows = $this->query("$sql LIMIT $limit OFFSET $offset", $params)->fetchAll();
        return ['rows' => array_slice($rows, 0, self::PAGE_SIZE), 'hasNext' => count($rows) === $limit];
    }
}
