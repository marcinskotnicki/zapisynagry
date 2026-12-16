<?php
/* Every t('...') names a string that actually exists — in BOTH languages.
 *
 * WHY THIS FILE EXISTS: a key with no entry does not fail, it renders the key.
 * A page quietly showing "pager_page" where "Page 2 of 5" belongs is not an
 * error anywhere; it is just wrong on screen until somebody notices. That is
 * exactly how it was found — by a club admin reading the page, several changes
 * after it was introduced.
 *
 * It also catches the other half: a string added to one language file and
 * forgotten in the other, which shows English text on a Polish site.
 *
 * ONLY COMPLETE LITERALS are checked. Plenty of keys are built by
 * concatenation — t('opt_' . $name), t('month_' . $n) — and their halves are
 * not keys. The pattern requires the closing quote to be followed by ',' or
 * ')', which a concatenation never is. Those dynamic families are covered by
 * the tests that render the screens using them. */
require __DIR__ . '/harness.php';
tg_setup();

$tkEn = require TG_APP_ROOT . '/languages/en.php';
$tkPl = require TG_APP_ROOT . '/languages/pl.php';

section('the language files agree with each other');
/* Checked first: if one file is missing a key the other has, every page in that
 * language shows the wrong words, and the per-call check below would blame
 * whichever call happened to use it. */
$tkOnlyEn = array_diff(array_keys($tkEn), array_keys($tkPl));
$tkOnlyPl = array_diff(array_keys($tkPl), array_keys($tkEn));
ok($tkOnlyEn === [], 'no key exists only in English (' . implode(', ', array_slice($tkOnlyEn, 0, 5)) . ')');
ok($tkOnlyPl === [], 'no key exists only in Polish (' . implode(', ', array_slice($tkOnlyPl, 0, 5)) . ')');
ok(count($tkEn) > 500, 'and there really are strings to compare');

section('every literal t() key is defined');
/* The whole app: pages, includes, admin controllers and EVERY theme — a fork
 * that references a key the base template does not use is exactly where one
 * goes unnoticed. */
$tkFiles = [];
foreach (['', 'inc', 'inc/admin'] as $tkDir) {
    foreach (glob(TG_APP_ROOT . ($tkDir === '' ? '' : '/' . $tkDir) . '/*.php') as $tkF) $tkFiles[] = $tkF;
}
foreach (glob(TG_APP_ROOT . '/templates/*/*.php') as $tkF) $tkFiles[] = $tkF;

$tkUsed = [];
foreach ($tkFiles as $tkF) {
    $tkSrc = file_get_contents($tkF);
    /* Comments are stripped first: this file's own explanation, and lang.php's
     * documentation of how t() works, both contain example calls that are not
     * real usage. */
    $tkSrc = preg_replace('#/\*.*?\*/#s', '', $tkSrc);
    $tkSrc = preg_replace('#^\s*//.*$#m', '', $tkSrc);
    preg_match_all('/\bt\(\s*[\'"]([a-zA-Z0-9_]+)[\'"]\s*[,)]/', $tkSrc, $tkM);
    foreach ($tkM[1] as $tkKey) {
        if (!isset($tkUsed[$tkKey])) $tkUsed[$tkKey] = str_replace(TG_APP_ROOT . '/', '', $tkF);
    }
}
ok(count($tkUsed) > 700, 'the scan found the app\'s keys (' . count($tkUsed) . ')');

$tkMissing = [];
foreach ($tkUsed as $tkKey => $tkWhere) {
    if (!array_key_exists($tkKey, $tkEn) || !array_key_exists($tkKey, $tkPl)) {
        $tkMissing[] = $tkKey . ' (' . $tkWhere . ')';
    }
}
ok($tkMissing === [],
   'no page names a string that does not exist' .
   ($tkMissing ? ': ' . implode('; ', array_slice($tkMissing, 0, 8)) : ''));

section('the scan would actually notice');
/* A guard that cannot fail is worse than none — it reads as coverage. This is
 * the exact shape of the bug it was written for: t('pager_page') where the real
 * key is 'pager_position'. */
$tkFake = "<?php echo t('definitely_not_a_real_key'); ?>";
preg_match_all('/\bt\(\s*[\'"]([a-zA-Z0-9_]+)[\'"]\s*[,)]/', $tkFake, $tkFakeM);
ok($tkFakeM[1] === ['definitely_not_a_real_key'], 'a bad key is picked up by the pattern');
ok(!array_key_exists('definitely_not_a_real_key', $tkEn), 'and would be reported as missing');

section('but leaves dynamically built keys alone');
/* t('opt_' . $name) is not a key and its prefix is not one either; flagging
 * those would make this test noisy enough to be ignored, which is how a guard
 * dies. */
$tkDyn = "<?php echo t('opt_' . \$name); echo t('month_' . \$n, 1); ?>";
preg_match_all('/\bt\(\s*[\'"]([a-zA-Z0-9_]+)[\'"]\s*[,)]/', $tkDyn, $tkDynM);
ok($tkDynM[1] === [], 'a concatenated key is not mistaken for a literal one');

tg_result();
