<?php
declare(strict_types=1);

final class ELotRecyclerAuthorization
{
    /** The caller's lot alias is l. The Recycler expression is supplied by trusted query code. */
    public static function sql(string $recycler): string
    {
        return '(' . ELotSourceRisk::validSql() . ") AND EXISTS (
            SELECT 1 FROM users u
            JOIN authorized_recyclers r ON r.user_id = u.user_id
            JOIN recycler_licenses lic ON lic.license_id = r.current_license_id AND lic.recycler_user_id = r.user_id
            JOIN recycler_capabilities cap ON cap.recycler_user_id = r.user_id AND cap.category_id = l.category_id
            WHERE u.user_id = $recycler
              AND u.role = 'RECYCLER' AND u.account_status = 'ACTIVE'
              AND r.verification_status = 'VERIFIED'
              AND lic.license_status = 'VALID' AND lic.expiry_date >= CURRENT_DATE
              AND lic.reviewed_by_admin_user_id IS NOT NULL AND lic.reviewed_at IS NOT NULL
              AND cap.capability_status = 'APPROVED'
              AND (cap.can_handle_high_risk = 1 OR NOT (" . ELotSourceRisk::highSql() . "))
        )";
    }
}
