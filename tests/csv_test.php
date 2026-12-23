<?php
// php tests/csv_test.php — checks that CSV exports quote cells and neutralise spreadsheet formulas.
declare(strict_types=1);

require __DIR__ . '/../lib/Service/Csv.php';

use OCA\SignMe\Service\Csv;

$fail = 0;
$check = function (string $name, $got, $want) use (&$fail) {
    if ($got === $want) {
        echo "ok   $name\n";
    } else {
        echo "FAIL $name: got " . var_export($got, true) . ', want ' . var_export($want, true) . "\n";
        $fail++;
    }
};

$check('plain text', Csv::cell('Alice'), '"Alice"');
$check('quotes doubled', Csv::cell('Say "hi"'), '"Say ""hi"""');
$check('null is empty', Csv::cell(null), '""');
$check('bool', Csv::cell(true), '"yes"');
$check('int kept', Csv::cell(-5), '"-5"');
$check('float kept', Csv::cell(-1.5), '"-1.5"');
foreach (['=1+1', '+1', '-1', '@SUM(A1)', "\t=1", "\r=1", '=HYPERLINK("http://x")'] as $f) {
    $check('formula ' . json_encode($f), Csv::cell($f), '"\'' . str_replace('"', '""', $f) . '"');
}
$check('negative number as text is escaped', Csv::cell('-3'), '"\'-3"');
$check('comma kept inside quotes', Csv::cell('a, b'), '"a, b"');

$csv = Csv::build(['name', 'n'], [['=cmd', 3], ['Bob', null]]);
$check('BOM', substr($csv, 0, 3), "\xEF\xBB\xBF");
$check('rows', substr($csv, 3), "\"name\",\"n\"\r\n\"'=cmd\",\"3\"\r\n\"Bob\",\"\"\r\n");

echo $fail ? "FAILED: $fail\n" : "ALL PASSED\n";
exit($fail ? 1 : 0);
