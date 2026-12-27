<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/Core/MobileNumber.php';
require_once dirname(__DIR__) . '/app/Services/StaffAccountRequestCsvImporter.php';

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("FAIL: {$message}; expected " . var_export($expected, true)
            . ', got ' . var_export($actual, true));
    }
}

$importer = new StaffAccountRequestCsvImporter();
$sample = dirname(__DIR__) . '/docs/samples/staff-account-requests-sample.csv';
$data = $importer->preview($sample);
assertSameValue([], $data['errors'], 'sample should be valid');
assertSameValue(2, count($data['records']), 'sample row count');
assertSameValue('94770000101', $data['records'][0]['mobile_number'], 'mobile normalized');
assertSameValue('MUNICIPAL_OFFICER', $data['records'][0]['requested_role'], 'officer role mapped');
assertSameValue('COLLECTOR', $data['records'][1]['requested_role'], 'collector role mapped');

$tmp = tempnam(sys_get_temp_dir(), 'ecolot_staff_csv_');
if ($tmp === false) throw new RuntimeException('tempnam failed');
try {
    $content = file_get_contents($sample);
    if ($content === false) throw new RuntimeException('Could not read sample');
    $lines = explode("\n", trim($content));
    file_put_contents($tmp, $content . $lines[1] . "\n");
    $duplicates = $importer->preview($tmp);
    assertSameValue(2, count($duplicates['records']), 'same row imported once');
    assertSameValue(1, $duplicates['duplicates_in_file'], 'repeated row detected');

    $invalid = str_replace('2026-11-22 09:30:00', '22/11/2026 09:30:00', $content);
    file_put_contents($tmp, $invalid);
    $result = $importer->preview($tmp);
    assertSameValue(1, count($result['errors']), 'ambiguous date rejected');
    assertSameValue(1, count($result['records']), 'other row still parsed');

    $badRole = str_replace('Municipal Officer', 'Administrator', $content);
    file_put_contents($tmp, $badRole);
    assertSameValue(1, count($importer->preview($tmp)['errors']), 'unauthorized role rejected');

    $bom = "\xEF\xBB\xBF" . $content;
    file_put_contents($tmp, $bom);
    assertSameValue([], $importer->preview($tmp)['errors'], 'UTF-8 BOM handled');
} finally {
    @unlink($tmp);
}
echo "PASS: staff request CSV format, roles, mobile normalization, deduplication, validation and BOM\n";
