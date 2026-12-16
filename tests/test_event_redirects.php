<?php
/* Coming back to the RIGHT event after an action.
 *
 * REPORTED FROM LIVE: with public archives on and more than one event running,
 * adding a game or a table on the second event redirected to day N of the
 * FIRST. The day survived the round trip; the event did not — every redirect
 * built 'index.php?day=N' by hand, and index.php then resolved the event with
 * current_event(), which is the earliest open one.
 *
 * front_url() is pure, so what it builds is testable directly; the source guard
 * below is what stops a hand-built URL creeping back in.
 */
require __DIR__ . '/harness.php';
tg_setup();

tg_set_opt('default_language', 'en');
tg_set_opt('public_archives', '1');
options_load();

db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('ErEventA',3,'er-ta')");
$erA = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($erA,1,'2026-09-01','16:00','23:00'),
               ($erA,2,'2026-09-02','16:00','23:00'),
               ($erA,3,'2026-09-03','16:00','23:00')");
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('ErEventB',3,'er-tb')");
$erB = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($erB,1,'2026-10-01','16:00','23:00'),
               ($erB,2,'2026-10-02','16:00','23:00'),
               ($erB,3,'2026-10-03','16:00','23:00')");

section('which event the front page would pick on its own');
/* The earliest still-open one — which is exactly why a redirect that names
 * only the day lands on the wrong event. */
ok((int)(current_event()['id'] ?? 0) === $erA, 'the earlier event is the current one');

section('building the return URL');
ok(front_url(2, $erB) === 'index.php?day=2&event=' . $erB,
   'an action on the OTHER event names it explicitly');
/* Kept clean where it can be: index.php would land on the current event
 * anyway, so naming it would only make links longer and uglier to share. */
ok(front_url(2, $erA) === 'index.php?day=2', 'an action on the current event does not need to');
ok(front_url(2, $erB, '#table-7') === 'index.php?day=2&event=' . $erB . '#table-7',
   'and the anchor still lands last, after the query');
ok(front_url(2, 0) === 'index.php?day=2', 'no event given, nothing added');

/* With archives off at most one event is live — creating one archives the
 * previous — so there is nothing to disambiguate. */
tg_set_opt('public_archives', '0');
options_load();
ok(front_url(2, $erB) === 'index.php?day=2', 'with archives off the plain URL is right');
tg_set_opt('public_archives', '1');
options_load();

section('and index.php honours it');
/* The other half of the round trip: naming the event has to actually reach it,
 * or front_url() would be building a URL nobody reads. */
/* Matched on the HEADING, not anywhere in the page: with archives on, the
 * other event legitimately appears as a switcher tab, so a plain search for
 * its name finds that tab and reports the wrong event as being shown. */
$erHeading = function ($html) {
    return preg_match('#<h1[^>]*>(.*?)</h1>#s', $html, $m) ? trim(strip_tags($m[1])) : '';
};
ok($erHeading(tg_get(0, 'index.php', ['day' => 2, 'event' => $erB])) === 'ErEventB',
   'the named event is the one shown');
/* Without it, the reported bug: the same day of the wrong event. */
ok($erHeading(tg_get(0, 'index.php', ['day' => 2])) === 'ErEventA',
   'while omitting it falls back to the earliest, as before');

section('no redirect builds the URL by hand any more');
/* THE GUARD. Fourteen files had this, and a fifteenth would reintroduce the
 * bug silently — the day would still be right, so it would look fine until
 * somebody ran two events at once. */
$erOffenders = [];
foreach (glob(TG_APP_ROOT . '/*.php') as $erFile) {
    $erName = basename($erFile);
    /* subscribe.php is exempt and stays that way: it resolves its event with
     * current_event() by design, so the plain URL is already correct there. */
    if ($erName === 'subscribe.php') continue;
    $erSrc = file_get_contents($erFile);
    // Comments stripped: several of these files explain the bug in prose and
    // quote the old shape, which a plain search would flag as the bug itself.
    $erCode = '';
    foreach (token_get_all($erSrc) as $erTok) {
        if (is_array($erTok)) {
            if ($erTok[0] === T_COMMENT || $erTok[0] === T_DOC_COMMENT) continue;
            $erCode .= $erTok[1];
        } else {
            $erCode .= $erTok;
        }
    }
    if (strpos($erCode, "'index.php?day='") !== false) $erOffenders[] = $erName;
}
ok($erOffenders === [], 'every page returns through front_url() (' . implode(', ', $erOffenders) . ')');

/* And they pass a real event id rather than a literal 0. */
$erZero = [];
foreach (glob(TG_APP_ROOT . '/*.php') as $erFile) {
    if (preg_match('~front_url\(\$activeDay,\s*0\s*[,)]~', file_get_contents($erFile))) {
        $erZero[] = basename($erFile);
    }
}
ok($erZero === [], 'and none of them passes a literal zero (' . implode(', ', $erZero) . ')');

/* THE ONE THAT ACTUALLY BIT, and which the check above cannot see: passing
 * $day['event_id'] looks correct at a glance, but seven of these files fetched
 * their day row with SELECT day_index alone. The expression was there, the
 * column was not, and it evaluated to 0 — so the URL came out without the
 * event and the bug survived a fix that appeared to cover it.
 *
 * Reported from live as still landing on the wrong event after signing up. */
$erThin = [];
foreach (glob(TG_APP_ROOT . '/*.php') as $erFile) {
    $erSrc = file_get_contents($erFile);
    if (strpos($erSrc, "\$day['event_id']") === false) continue;   // not this shape
    if (!preg_match_all("~db_one\('SELECT ([^']*) FROM event_days WHERE id~", $erSrc, $erM)) continue;
    foreach ($erM[1] as $erCols) {
        if ($erCols !== '*' && strpos($erCols, 'event_id') === false) {
            $erThin[] = basename($erFile) . " (SELECT $erCols)";
        }
    }
}
ok($erThin === [], 'and every day lookup feeding one actually selects event_id ('
   . implode(', ', $erThin) . ')');

tg_result();
