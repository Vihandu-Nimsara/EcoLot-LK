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
    /** The lot contract requires category and risk coverage, without selecting a specific activity. */
    public static function hasMatchingScope(PDO $db, int $owner, int $category, bool $highRisk): bool
    {
        try {
            (new RecyclerLicenseReviewService($db))->requireScope($owner, $category, null, (int) $highRisk, true);
            return true;
        } catch (PDOException $error) {
            throw $error;
        } catch (RuntimeException) {
            return false;
        }
    }

    /** Cache identical scope checks only within a single listing read. */
    public static function checkRows(PDO $db, int $owner, array $rows, string $flag): array
    {
        $checked = [];
        foreach ($rows as &$row) {
            if ($row[$flag]) {
                $category = (int) $row['category_id'];
                $risk = (int) $row['scope_high_risk'];
                $row[$flag] = $checked[$category][$risk] ??= self::hasMatchingScope($db, $owner, $category, (bool) $risk);
            }
            unset($row['scope_high_risk']);
        }
        unset($row);
        return $rows;
    }

}
