<?php
declare(strict_types=1);
/** No database mutation: view rendering and default-off staging guard. */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require $root . '/app/autoload.php';
putenv('ECOLOT_TEST_STAFF_ACTIVATION');
$controller = new StaffActivationController();
ob_start();
$controller->show();
$html = (string) ob_get_clean();
foreach (['name="activation_code"', 'name="mobile_number"', 'name="new_password"', 'name="confirm_password"', 'name="_csrf_token"', '/staff/activate'] as $marker) {
    if (!str_contains($html, $marker)) throw new RuntimeException('Missing form marker: ' . $marker);
}
$_POST = ['_csrf_token' => Csrf::token(), 'mobile_number' => '0770000999', 'activation_code' => str_repeat('a', 32), 'new_password' => 'VeryLongTestPassword!77', 'confirm_password' => 'VeryLongTestPassword!77'];
ob_start();
$controller->submit();
$blocked = (string) ob_get_clean();
if (http_response_code() !== 503 || !str_contains($blocked, 'not yet available')) {
    throw new RuntimeException('Activation endpoint failed its default-off safety gate.');
}
$routes = file_get_contents($root . '/routes/web.php');
if (!str_contains((string) $routes, "'/staff/activate', 'StaffActivationController@show'") || !str_contains((string) $routes, "'/staff/activate', 'StaffActivationController@submit'")) {
    throw new RuntimeException('Missing activation routes.');
}
putenv('ECOLOT_TEST_STAFF_ACTIVATION=1');
putenv('DB_DATABASE=ecolot_lk');
http_response_code(200);
ob_start();
$controller->submit();
$productionBlocked = (string) ob_get_clean();
if (http_response_code() !== 503 || !str_contains($productionBlocked, 'isolated test environment')) {
    throw new RuntimeException('Production database was not blocked when test flag was set.');
}
putenv('ECOLOT_TEST_STAFF_ACTIVATION');
putenv('DB_DATABASE');
echo "PASS: Staff activation form and CSRF rendered\n";
echo "PASS: Activation POST disabled by default; no database accessed\n";
echo "PASS: Real database remains blocked even with test flag enabled\n";
echo "PASS: Activation routes registered\nALL STAFF ACTIVATION ROUTE CONTRACT TESTS PASSED.\n";
