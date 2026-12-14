<?php
declare(strict_types=1);

final class ELotSourceRisk
{
    /** The caller's lot alias is l. A lot must have at least one complete source. */
    public static function validSql(): string
    {
        return "EXISTS (SELECT 1 FROM e_lot_items source WHERE source.e_lot_id = l.e_lot_id)
            AND NOT EXISTS (
                SELECT 1 FROM e_lot_items source
                LEFT JOIN collection_record_items ci ON ci.record_item_id = source.record_item_id
                LEFT JOIN request_items ri ON ri.request_item_id = ci.request_item_id
                LEFT JOIN e_waste_items wi ON wi.waste_item_id = ri.waste_item_id
                LEFT JOIN collection_records cr ON cr.collection_record_id = ci.collection_record_id
                LEFT JOIN e_waste_requests req ON req.request_id = cr.request_id
                LEFT JOIN schedule_collections sc ON sc.schedule_collection_id = cr.schedule_collection_id
                WHERE source.e_lot_id = l.e_lot_id AND (
                    ci.record_item_id IS NULL OR ri.request_item_id IS NULL OR wi.waste_item_id IS NULL
                    OR cr.collection_record_id IS NULL OR req.request_id IS NULL OR sc.schedule_collection_id IS NULL
                    OR ci.actual_risk_level IS NULL OR ci.actual_risk_level NOT IN ('LOW','MEDIUM','HIGH')
                    OR ri.applied_risk_level IS NULL OR ri.applied_risk_level NOT IN ('LOW','MEDIUM','HIGH')
                    OR wi.category_id <> l.category_id OR ri.request_id <> cr.request_id
                    OR req.schedule_id <> sc.schedule_id OR sc.verification_status <> 'VERIFIED'
                    OR sc.submitted_by_collector_user_id <> l.created_by_collector_user_id
                    OR ci.actual_quantity < 1 OR ci.actual_quantity > ri.quantity
                    OR ci.actual_weight_kg IS NULL OR ci.actual_weight_kg <= 0 OR ci.actual_condition IS NULL
                    OR ci.item_result <> IF(ci.actual_quantity = ri.quantity, 'COLLECTED', 'PARTIAL')
                )
            )";
    }

    /** Current authorization only distinguishes HIGH from the lower risk levels. */
    public static function highSql(): string
    {
        return "EXISTS (
            SELECT 1 FROM e_lot_items source
            JOIN collection_record_items ci ON ci.record_item_id = source.record_item_id
            JOIN request_items ri ON ri.request_item_id = ci.request_item_id
            WHERE source.e_lot_id = l.e_lot_id
              AND (ri.applied_risk_level = 'HIGH' OR ci.actual_risk_level = 'HIGH')
        )";
    }

    public static function lock(PDO $db, int $lotId): void
    {
        $statement = $db->prepare('SELECT source.record_item_id FROM e_lot_items source
            JOIN collection_record_items ci ON ci.record_item_id = source.record_item_id
            JOIN request_items ri ON ri.request_item_id = ci.request_item_id
            JOIN e_waste_items wi ON wi.waste_item_id = ri.waste_item_id
            JOIN collection_records cr ON cr.collection_record_id = ci.collection_record_id
            JOIN e_waste_requests req ON req.request_id = cr.request_id
            JOIN schedule_collections sc ON sc.schedule_collection_id = cr.schedule_collection_id
            WHERE source.e_lot_id = ? ORDER BY source.record_item_id FOR UPDATE');
        $statement->execute([$lotId]);
        $statement->fetchAll();
    }
}
