<?php
/* =============================================================================
 *  tests/run.php — run every test suite and report a combined tally.
 * -----------------------------------------------------------------------------
 *  Usage:  php tests/run.php
 *
 *  Discovers every tests/test_*.php, runs each in its own PHP process (so a
 *  fatal in one suite can't abort the rest), echoes their output, and exits
 *  non-zero if any suite failed. Each suite is self-contained via harness.php.
 * ============================================================================= */

$dir    = __DIR__;
$suites = glob($dir . '/test_*.php');
sort($suites);

$totalPass = 0; $totalFail = 0; $failedSuites = [];

/* -----------------------------------------------------------------------------
 *  Structural check, run BEFORE anything else.
 *
 *  tg_result() prints the tally and exits, so a stray one in the middle of a
 *  suite silently discards every test after it — the run still reports "all
 *  passed", just with fewer assertions than anyone notices. That happened once;
 *  a whole section sat dead for two rounds of changes. Cheap to rule out.
 * -------------------------------------------------------------------------- */
$structural = [];
foreach ($suites as $suite) {
    $src = (string)file_get_contents($suite);
    $n   = preg_match_all('/\btg_result\s*\(/', $src);
    if ($n !== 1) {
        $structural[] = basename($suite) . ": expected exactly one tg_result() call, found $n";
        continue;
    }
    // Nothing but whitespace, comments or a closing tag may follow it.
    $tail = substr($src, strpos($src, 'tg_result'));
    $tail = preg_replace('/^tg_result\s*\(\s*\)\s*;/', '', $tail);
    $tail = preg_replace('!/\*.*?\*/!s', '', $tail);
    $tail = preg_replace('!//[^\n]*!', '', $tail);
    $tail = trim(str_replace('?>', '', $tail));
    if ($tail !== '') {
        $structural[] = basename($suite) . ': code after tg_result() would never run';
    }
}
if ($structural) {
    echo "\n\033[1mSTRUCTURAL PROBLEMS\033[0m\n";
    foreach ($structural as $line) echo "  FAIL  $line\n";
    echo "\nFix these first — tests below tg_result() do not run.\n";
    exit(1);
}

foreach ($suites as $suite) {
    $name = basename($suite);
    echo "\n\033[1m### $name\033[0m\n";
    $out = (string)shell_exec('php ' . escapeshellarg($suite) . ' 2>&1');
    echo $out;
    // Parse the suite's own "RESULT: X passed, Y failed" line.
    if (preg_match('/RESULT:\s*(\d+)\s*passed,\s*(\d+)\s*failed/', $out, $m)) {
        $totalPass += (int)$m[1];
        $totalFail += (int)$m[2];
        if ((int)$m[2] > 0) $failedSuites[] = $name;
    } else {
        // No result line -> the suite crashed before finishing.
        $totalFail++;
        $failedSuites[] = $name . ' (no result line — crashed?)';
    }
}

echo "\n" . str_repeat('=', 60) . "\n";
echo "TOTAL: $totalPass passed, $totalFail failed across " . count($suites) . " suite(s)\n";
if ($failedSuites) {
    echo "Failing: " . implode(', ', $failedSuites) . "\n";
}
exit($totalFail ? 1 : 0);
