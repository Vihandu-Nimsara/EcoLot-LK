<?php
declare(strict_types=1);

require_once __DIR__ . '/support/bootstrap.php';
require_once __DIR__ . '/support/CollectionReviewFixture.php';

Session::start();
$db = Database::connection();
$original = $db->query('SELECT DATABASE()')->fetchColumn();
$name = 'ecolot_officer_report_test_' . bin2hex(random_bytes(6));
$db->exec("CREATE DATABASE `$name`");
try {
    $db->exec("USE `$name`");
    TestDatabase::loadSchema($db);
    $model = new OfficerReport($db);
    verify(array_sum($model->summary(1, null)['metrics']) === 0, 'Empty report has totals');

    CollectionReviewFixture::seed($db);
    (new ScheduleCollection($db))->decide(1, 1, 'VERIFIED', 'Report fixture');
    $db->exec("INSERT INTO complaint_feedback (public_user_id, request_id, feedback_type, message, feedback_status) VALUES
        (2, 1, 'COMPLAINT', 'Linked', 'CLOSED'),
        (2, NULL, 'SUGGESTION', 'General', 'OPEN'),
        (2, (SELECT request_id FROM e_waste_requests WHERE schedule_id = 5), 'COMPLAINT', 'Other officer', 'OPEN')");
    $db->exec("INSERT INTO e_lots (lot_code, created_by_collector_user_id, category_id, title, lot_status)
        VALUES ('REPORT-1', 3, 1, 'Report lot', 'PENDING_VERIFICATION')");
    $db->exec("INSERT INTO e_lot_items (record_item_id, e_lot_id)
        SELECT ci.record_item_id, 1 FROM collection_record_items ci
        JOIN collection_records cr USING (collection_record_id)
        WHERE cr.schedule_collection_id = 1 AND ci.actual_quantity > 0");

    $report = $model->summary(1, 1);
    verify($report['metrics']['verifiedCollections'] === 3, 'Successful verified pickups were counted incorrectly');
    verify($report['metrics']['totalWeightKg'] === 4.625, 'Verified weights were duplicated, rounded, or omitted');
    verify($report['metrics']['scheduledAreas'] === 1 && count($report['performance']) === 25, 'Areas or officer-owned schedules were counted incorrectly');
    verify($report['feedback'] === ['OPEN' => 0, 'IN_REVIEW' => 0, 'RESOLVED' => 1], 'Campaign feedback scope is incorrect');
    verify($model->summary(1, null)['feedback']['OPEN'] === 1, 'All campaigns did not include general feedback');
    verify(count($report['elots']) === 1 && $report['elots'][0]['weightKg'] === 3.625, 'Campaign lot weight is incorrect');
    verify($model->summary(4, 1)['elots'] === [], 'A lot leaked to another officer');
    verify(array_sum($model->summary(1, 2)['metrics']) === 0 && $model->summary(1, 2)['elots'] === [], 'Campaign filter leaked results');

    Session::put('auth_user', ['id' => 1, 'role' => 'MUNICIPAL_OFFICER']);
    $controller = new MunicipalOfficerController();
    $get = static function (array $query) use ($controller): array {
        $_GET = $query;
        http_response_code(200);
        ob_start();
        $controller->reports();
        return [http_response_code(), ob_get_clean()];
    };
    [$status, $html] = $get(['campaign' => '1']);
    verify($status === 200 && str_contains($html, 'value="1" selected>&lt;b&gt;Campaign&lt;/b&gt;'), 'Campaign selection was not rendered or escaped');
    verify(preg_match('/data-report-data>(.*?)<\/script>/s', $html, $matches) === 1, 'Live report data was not rendered');
    verify(json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR)['metrics']['totalWeightKg'] === 4.625, 'View received incorrect report data');
    verify($get(['campaign' => []])[0] === 400 && $get(['campaign' => '999999'])[0] === 404, 'Invalid campaign handling failed');

    echo "PASS: live municipal report, verified weights, campaign filtering, officer scope, and view\n";
} finally {
    $db->exec("USE `$original`");
    $db->exec("DROP DATABASE `$name`");
}
