<?php
declare(strict_types=1);

/** Attach a distinct collected item to a test lot using the original verified schedule. */
function addRecyclerLotSource(PDO $db, int $fromLot, int $toLot, string $requestRisk = 'HIGH', string $collectedRisk = 'HIGH'): void
{
    $source = $db->prepare('SELECT req.public_user_id, req.schedule_id, req.pickup_address, ri.waste_item_id, cr.schedule_collection_id
        FROM e_lot_items li JOIN collection_record_items ci ON ci.record_item_id = li.record_item_id
        JOIN request_items ri ON ri.request_item_id = ci.request_item_id
        JOIN e_waste_requests req ON req.request_id = ri.request_id
        JOIN collection_records cr ON cr.collection_record_id = ci.collection_record_id
        WHERE li.e_lot_id = ? ORDER BY ci.record_item_id LIMIT 1');
    $source->execute([$fromLot]);
    $row = $source->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('The source fixture lot has no collected item.');
    }
    $insert = static function (string $sql, array $params) use ($db): int {
        $db->prepare($sql)->execute($params);
        return (int) $db->lastInsertId();
    };
    $request = $insert('INSERT INTO e_waste_requests (public_user_id, schedule_id, pickup_address) VALUES (?, ?, ?)',
        [$row['public_user_id'], $row['schedule_id'], $row['pickup_address']]);
    $requestItem = $insert("INSERT INTO request_items (request_id, waste_item_id, quantity, item_condition, applied_risk_level)
        VALUES (?, ?, 1, 'DAMAGED', ?)", [$request, $row['waste_item_id'], $requestRisk]);
    $record = $insert("INSERT INTO collection_records (schedule_collection_id, request_id, pickup_result, pickup_attempted_at)
        VALUES (?, ?, 'COLLECTED', CURRENT_TIMESTAMP)", [$row['schedule_collection_id'], $request]);
    $item = $insert("INSERT INTO collection_record_items (collection_record_id, request_item_id, actual_quantity,
        actual_weight_kg, actual_condition, item_result, actual_risk_level)
        VALUES (?, ?, 1, 1, 'DAMAGED', 'COLLECTED', ?)", [$record, $requestItem, $collectedRisk]);
    $insert('INSERT INTO e_lot_items (record_item_id, e_lot_id) VALUES (?, ?)', [$item, $toLot]);
}
