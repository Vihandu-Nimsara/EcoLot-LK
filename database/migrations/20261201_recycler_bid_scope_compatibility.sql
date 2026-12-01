-- Install after the canonical bid eligibility, winner and revision triggers.
-- Pause application and worker writes throughout replacement and verification.
-- DDL can commit partially. On failure, keep writes paused, inspect both trigger
-- definitions, and repair forward or reinstall the verified pre-change definitions.
-- This SQL verifies scope metadata. The application validates the PDF bytes and hash.

DELIMITER $$
DROP TRIGGER IF EXISTS trg_recycler_bid_coverage_bi$$
CREATE TRIGGER trg_recycler_bid_coverage_bi BEFORE INSERT ON recycler_bids
FOR EACH ROW FOLLOWS trg_recycler_bids_one_winner_bi
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM e_lots l
    JOIN authorized_recyclers r ON r.user_id = NEW.recycler_user_id
    JOIN recycler_licenses lic
      ON lic.license_id = r.current_license_id AND lic.recycler_user_id = r.user_id
    JOIN recycler_license_scopes s ON s.license_id = lic.license_id AND s.category_id = l.category_id
    JOIN waste_categories c ON c.category_id = l.category_id AND c.category_status = 'ACTIVE'
    JOIN recycler_authorized_activities a
      ON a.recycler_user_id = r.user_id AND a.activity_type = s.activity_type AND a.activity_status = 'APPROVED'
    WHERE l.e_lot_id = NEW.e_lot_id AND ((EXISTS (SELECT 1 FROM e_lot_items source WHERE source.e_lot_id = l.e_lot_id)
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
            )) AND EXISTS (
            SELECT 1 FROM users u
            JOIN authorized_recyclers r ON r.user_id = u.user_id
            JOIN recycler_licenses lic ON lic.license_id = r.current_license_id AND lic.recycler_user_id = r.user_id
            JOIN recycler_capabilities cap ON cap.recycler_user_id = r.user_id AND cap.category_id = l.category_id
            WHERE u.user_id = NEW.recycler_user_id
              AND u.role = 'RECYCLER' AND u.account_status = 'ACTIVE'
              AND r.verification_status = 'VERIFIED'
              AND lic.license_status = 'VALID' AND lic.expiry_date >= CURRENT_DATE
              AND lic.reviewed_by_admin_user_id IS NOT NULL AND lic.reviewed_at IS NOT NULL
              AND cap.capability_status = 'APPROVED'
              AND (cap.can_handle_high_risk = 1 OR NOT (EXISTS (
            SELECT 1 FROM e_lot_items source
            JOIN collection_record_items ci ON ci.record_item_id = source.record_item_id
            JOIN request_items ri ON ri.request_item_id = ci.request_item_id
            WHERE source.e_lot_id = l.e_lot_id
              AND (ri.applied_risk_level = 'HIGH' OR ci.actual_risk_level = 'HIGH')
        )))
        ))
      AND s.scope_status = 'VERIFIED'
      AND BINARY s.license_number = BINARY lic.license_number
      AND s.expiry_date = lic.expiry_date
      AND BINARY s.document_path = BINARY lic.document_path
      AND (s.covers_high_risk = 1 OR NOT (EXISTS (
            SELECT 1 FROM e_lot_items source
            JOIN collection_record_items ci ON ci.record_item_id = source.record_item_id
            JOIN request_items ri ON ri.request_item_id = ci.request_item_id
            WHERE source.e_lot_id = l.e_lot_id
              AND (ri.applied_risk_level = 'HIGH' OR ci.actual_risk_level = 'HIGH')
        )))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Current verified licence scope is required for bidding';
  END IF;
END$$

DROP TRIGGER IF EXISTS trg_recycler_bid_coverage_bu$$
CREATE TRIGGER trg_recycler_bid_coverage_bu BEFORE UPDATE ON recycler_bids
FOR EACH ROW FOLLOWS trg_recycler_bids_rules_bu
BEGIN
  IF NEW.bid_amount <> OLD.bid_amount AND NOT EXISTS (
    SELECT 1 FROM e_lots l
    JOIN authorized_recyclers r ON r.user_id = NEW.recycler_user_id
    JOIN recycler_licenses lic
      ON lic.license_id = r.current_license_id AND lic.recycler_user_id = r.user_id
    JOIN recycler_license_scopes s ON s.license_id = lic.license_id AND s.category_id = l.category_id
    JOIN waste_categories c ON c.category_id = l.category_id AND c.category_status = 'ACTIVE'
    JOIN recycler_authorized_activities a
      ON a.recycler_user_id = r.user_id AND a.activity_type = s.activity_type AND a.activity_status = 'APPROVED'
    WHERE l.e_lot_id = NEW.e_lot_id AND ((EXISTS (SELECT 1 FROM e_lot_items source WHERE source.e_lot_id = l.e_lot_id)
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
            )) AND EXISTS (
            SELECT 1 FROM users u
            JOIN authorized_recyclers r ON r.user_id = u.user_id
            JOIN recycler_licenses lic ON lic.license_id = r.current_license_id AND lic.recycler_user_id = r.user_id
            JOIN recycler_capabilities cap ON cap.recycler_user_id = r.user_id AND cap.category_id = l.category_id
            WHERE u.user_id = NEW.recycler_user_id
              AND u.role = 'RECYCLER' AND u.account_status = 'ACTIVE'
              AND r.verification_status = 'VERIFIED'
              AND lic.license_status = 'VALID' AND lic.expiry_date >= CURRENT_DATE
              AND lic.reviewed_by_admin_user_id IS NOT NULL AND lic.reviewed_at IS NOT NULL
              AND cap.capability_status = 'APPROVED'
              AND (cap.can_handle_high_risk = 1 OR NOT (EXISTS (
            SELECT 1 FROM e_lot_items source
            JOIN collection_record_items ci ON ci.record_item_id = source.record_item_id
            JOIN request_items ri ON ri.request_item_id = ci.request_item_id
            WHERE source.e_lot_id = l.e_lot_id
              AND (ri.applied_risk_level = 'HIGH' OR ci.actual_risk_level = 'HIGH')
        )))
        ))
      AND s.scope_status = 'VERIFIED'
      AND BINARY s.license_number = BINARY lic.license_number
      AND s.expiry_date = lic.expiry_date
      AND BINARY s.document_path = BINARY lic.document_path
      AND (s.covers_high_risk = 1 OR NOT (EXISTS (
            SELECT 1 FROM e_lot_items source
            JOIN collection_record_items ci ON ci.record_item_id = source.record_item_id
            JOIN request_items ri ON ri.request_item_id = ci.request_item_id
            WHERE source.e_lot_id = l.e_lot_id
              AND (ri.applied_risk_level = 'HIGH' OR ci.actual_risk_level = 'HIGH')
        )))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Current verified licence scope is required for bidding';
  END IF;
END$$
DELIMITER ;
