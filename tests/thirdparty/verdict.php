<?php

// verdict.php <junit.xml> <excluded> <PHPUnit's exit status>: fails on a failing
// test the list does not name, and on a name in the list that no longer fails.

[, $report, $list, $status] = $argv;

$excluded = [];
foreach (is_file($list) ? file($list, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
    if ($line[0] !== '#') {
        $excluded[$line] = true;
    }
}

$junit = is_file($report) ? simplexml_load_file($report) : false;
if ($junit === false || ($cases = $junit->xpath('//testcase')) === []) {
    fwrite(STDERR, "The suite wrote no results.\n");
    exit(1);
}

$failed = [];
foreach ($cases as $case) {
    if (isset($case->failure) || isset($case->error)) {
        $failed[$case['class'].'::'.$case['name']] = true;
    }
}

// PHPUnit leaves an error raised outside a test, such as in a data provider,
// out of the report.
if ($status !== '0' && $failed === []) {
    fwrite(STDERR, "PHPUnit exited with $status, but no test failed.\n");
    exit(1);
}

$findings = array_keys(array_diff_key($failed, $excluded));
$stale = array_keys(array_diff_key($excluded, $failed));

foreach ($findings as $name) {
    echo "FINDING: $name\n";
}
foreach ($stale as $name) {
    echo "EXCLUDED BUT NOT FAILING: $name\n";
}

printf("%d tests, %d failed, %d of them excluded.\n", count($cases), count($failed), count($failed) - count($findings));

exit($findings === [] && $stale === [] ? 0 : 1);
