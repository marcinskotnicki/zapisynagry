<?php
/* Two features added together:
 *   1. the poll form's "this poll resolves on ..." preview — the server side of
 *      it is the data-* attributes the JS reads, plus the deadline maths that
 *      the preview mirrors (including the overnight rollover fix);
 *   2. the CSRF token surviving session garbage collection via a mirror cookie,
 *      and the friendly error page shown when it genuinely doesn't match. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';

/* ---- Fixtures: one normal day and one overnight day ---------------------- */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Testcon',2,'tok')");
$eventId = (int)db()->lastInsertId();

/* DATES RELATIVE TO TODAY, not fixed.
 *
 * These were hardcoded to 2026-08-20/21, and a deadline 46 hours before that
 * start is 2026-08-18 20:00 — a moment that eventually arrived and passed. The
 * app then correctly clamped the past deadline to now+1h and two assertions
 * began failing, on a suite nobody had touched. A test that starts failing on a
 * particular calendar day is worse than no test: it looks like a regression in
 * whatever was being worked on that day.
 *
 * Far enough ahead that a 46-hour deadline is still comfortably in the future. */
$dcDay1 = date('Y-m-d', strtotime('+10 days'));
$dcDay2 = date('Y-m-d', strtotime('+11 days'));
/* The moments the assertions below expect, derived from the same day so they
 * move together: a 16:00 start on day 1 minus 46h, that same deadline after the
 * start moves to 18:00, and a 24h deadline before an 18:00 start. */
$dcDl46      = date('Y-m-d H:i:s', strtotime($dcDay1 . ' 16:00') - 46 * 3600);
$dcDl46Moved = date('Y-m-d H:i',   strtotime($dcDay1 . ' 18:00') - 46 * 3600);
$dcDl24      = date('Y-m-d H:i',   strtotime($dcDay1 . ' 18:00') - 24 * 3600);

db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'$dcDay1','10:00','22:00')");
$dayNormal = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayNormal,1)");
$tableNormal = (int)db()->lastInsertId();

db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,2,'$dcDay2','18:00','03:00')");
$dayNight = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayNight,1)");
$tableNight = (int)db()->lastInsertId();

tg_set_opt('allow_polls', '1');

/* =============================================================================
 *  1. Poll form: the data the preview script reads
 * ========================================================================== */
section('poll form exposes the day data the deadline preview needs');

/* Drive the real controller (it loads inc/events.php + inc/polls.php, which the
 * template needs) rather than rendering the template bare. */
$html = tg_get($adminId, 'add_poll.php', ['table' => $tableNormal]);

ok(strpos($html, 'data-day-date="' . $dcDay1 . '"') !== false,
   'form carries the day date the preview computes from');
ok(strpos($html, 'data-day-start="10:00"') !== false,
   "form carries the day's opening hour (for the overnight pivot)");
ok(strpos($html, 'data-grace-hours=') !== false,
   'form carries the overnight grace window');
ok(strpos($html, 'poll-deadline-preview') !== false,
   'the preview paragraph is rendered for the script to fill');
ok(strpos($html, 'id="p_deadline"') !== false && strpos($html, 'id="p_start"') !== false,
   'both inputs the preview watches are still present and named as expected');

section('the overnight day passes its own opening hour through');
$htmlNight = tg_get($adminId, 'add_poll.php', ['table' => $tableNight]);
ok(strpos($htmlNight, 'data-day-start="18:00"') !== false,
   "overnight day reports 18:00, not the other day's 10:00");
ok(strpos($htmlNight, 'data-day-date="' . $dcDay2 . '"') !== false,
   'overnight day reports its own date');

/* =============================================================================
 *  2. The deadline maths the preview mirrors
 * ========================================================================== */
section('deadline maths: normal day');

/* Mirrors add_poll.php: base midnight + day_rel_min(start) - hours. */
function deadline_for($dayDate, $dayStart, $start, $hours) {
    return trim(tg_eval(
        'require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
      . '$b = strtotime(' . var_export($dayDate . ' 00:00', true) . ');'
      . '$r = day_rel_min(' . var_export($start, true) . ', hhmm_to_min(' . var_export($dayStart, true) . '));'
      . 'echo date("Y-m-d H:i", $b + $r*60 - ' . (int)$hours . '*3600);'
    ));
}

// The example from the feature request: 20.08.2026, start 16:00, 46h deadline.
ok(deadline_for('2026-08-20', '10:00', '16:00', 46) === '2026-08-18 18:00',
   '20.08 16:00 minus 46h = 18.08 18:00');
ok(deadline_for('2026-08-20', '10:00', '16:00', 2) === '2026-08-20 14:00',
   'a 2h deadline stays on the same day');
ok(deadline_for('2026-08-20', '10:00', '10:00', 24) === '2026-08-19 10:00',
   'a 24h deadline lands exactly one day earlier');

section('deadline maths: overnight day (the rollover fix)');
// 18:00 -> 03:00 day dated 21.08. A poll starting 01:00 is 01:00 on the 22nd.
ok(deadline_for('2026-08-21', '18:00', '01:00', 2) === '2026-08-21 23:00',
   'overnight 01:00 start minus 2h = 23:00 the PREVIOUS evening (not 23:00 on the 20th)');
ok(deadline_for('2026-08-21', '18:00', '19:00', 3) === '2026-08-21 16:00',
   'an evening start on the same overnight day is not rolled over');
ok(deadline_for('2026-08-21', '18:00', '02:30', 26) === '2026-08-21 00:30',
   'a long deadline off a post-midnight start still lands sensibly');

/* The bug this replaced: naive date+time concatenation put the post-midnight
 * start a whole day early, which pushed the deadline into the past. */
$naive = date('Y-m-d H:i', strtotime('2026-08-21 01:00') - 2 * 3600);
ok($naive === '2026-08-20 23:00' && deadline_for('2026-08-21', '18:00', '01:00', 2) !== $naive,
   'the old naive concatenation really was a day out; the fix disagrees with it');

/* =============================================================================
 *  2b. Editing a live poll: the deadline field and its recomputation
 * ========================================================================== */
section('edit form offers the deadline and its preview');

db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,explain_rules,add_self,deadline)
        VALUES ($tableNormal,$eventId,$dayNormal,'Ala',$adminId,'16:00',0,1,'$dcDl46')");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($pollId,'Alfa',3,4,90,2)");
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($pollId,'Beta',3,4,90,2)");

$edit = tg_get($adminId, 'edit_poll.php', ['poll' => $pollId]);
ok(strpos($edit, 'name="deadline_hours"') !== false, 'the edit form now has a deadline field');
ok(strpos($edit, 'poll-deadline-preview') !== false, 'and the preview paragraph');
ok(strpos($edit, 'data-day-date="' . $dcDay1 . '"') !== false, 'and the day data the preview needs');
// 20.08 16:00 minus the stored 18.08 18:00 deadline = 46 hours.
ok(preg_match('/name="deadline_hours"[^>]*value="46"/', $edit) === 1
   || preg_match('/value="46"[^>]*name="deadline_hours"/', $edit) === 1,
   'the stored deadline is shown as 46 hours before the start');

section('moving the start time carries the deadline with it');
tg_page($adminId, 'edit_poll.php', ['poll' => $pollId],
    ['action' => 'save', 'poll' => $pollId, 'start_time' => '18:00', 'deadline_hours' => '46']);
ok(db_val("SELECT start_time FROM polls WHERE id=$pollId") === '18:00', 'start time moved to 18:00');
ok(substr((string)db_val("SELECT deadline FROM polls WHERE id=$pollId"), 0, 16) === $dcDl46Moved,
   'the deadline followed it (+2h), still 46 hours before the start');

section('changing the hours alone moves the deadline');
tg_page($adminId, 'edit_poll.php', ['poll' => $pollId],
    ['action' => 'save', 'poll' => $pollId, 'start_time' => '18:00', 'deadline_hours' => '24']);
ok(substr((string)db_val("SELECT deadline FROM polls WHERE id=$pollId"), 0, 16) === $dcDl24,
   '24h before an 18:00 start on 20.08 = 19.08 18:00');

section('zero hours removes the deadline entirely');
tg_page($adminId, 'edit_poll.php', ['poll' => $pollId],
    ['action' => 'save', 'poll' => $pollId, 'start_time' => '18:00', 'deadline_hours' => '0']);
ok(db_val("SELECT deadline FROM polls WHERE id=$pollId") === null, 'deadline cleared');

section('a form without the field leaves the deadline alone');
db_run("UPDATE polls SET deadline = '$dcDl24:00' WHERE id = $pollId");
$before = db_val("SELECT deadline FROM polls WHERE id=$pollId");
tg_page($adminId, 'edit_poll.php', ['poll' => $pollId],
    ['action' => 'save', 'poll' => $pollId, 'start_time' => '18:00']);   // no deadline_hours
ok(db_val("SELECT deadline FROM polls WHERE id=$pollId") === $before,
   'an omitted field is not read as "0 hours" and does not wipe the deadline');

section('re-saving an unchanged form is quiet');
$logsBefore = (int)db_val("SELECT COUNT(*) FROM logs WHERE action='poll_edit'");
$dlBefore   = db_val("SELECT deadline FROM polls WHERE id=$pollId");
$hoursNow   = (int)round((strtotime($dcDay1 . ' 18:00') - strtotime((string)$dlBefore)) / 3600);
tg_page($adminId, 'edit_poll.php', ['poll' => $pollId],
    ['action' => 'save', 'poll' => $pollId, 'start_time' => '18:00', 'deadline_hours' => (string)$hoursNow]);
ok(db_val("SELECT deadline FROM polls WHERE id=$pollId") === $dlBefore,
   'a no-op save does not re-clamp the deadline');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='poll_edit'") === $logsBefore,
   'and logs nothing');

section('helpers round-trip');
ok((int)tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
   . 'require ' . var_export(TG_APP_ROOT . '/inc/polls.php', true) . ';'
   . '$d = ["day_date"=>"' . $dcDay1 . '","start_time"=>"10:00"];'
   . 'echo poll_deadline_hours(["deadline"=>poll_deadline_from_hours($d,"16:00",46),"start_time"=>"16:00"], $d);') === 46,
   'hours -> deadline -> hours survives the round trip');

/* =============================================================================
 *  3. CSRF token survives a wiped session via the mirror cookie
 * ========================================================================== */
section('csrf token persists across session garbage collection');

/* A token minted with an empty session, reporting what it set the cookie to. */
$minted = tg_eval('$t = csrf_token(); echo $t;');
ok(preg_match('/^[a-f0-9]{32}$/', $minted) === 1,
   'a fresh token is still 32 hex chars');

/* Now simulate the shared-host wipe: empty $_SESSION, but the browser still
 * carries the cookie. The SAME token must come back, or every form left open
 * in a tab breaks. */
$restored = tg_eval(
    '$_COOKIE[' . var_export('csrf', true) . '] = ' . var_export($minted, true) . ';'
  . '$_SESSION = []; echo csrf_token();'
);
ok($restored === $minted,
   'an empty session restores the token from the cookie instead of minting a new one');

/* A junk cookie must not be adopted wholesale. */
$junk = tg_eval(
    '$_COOKIE[' . var_export('csrf', true) . '] = "not-a-real-token";'
  . '$_SESSION = []; echo csrf_token();'
);
ok($junk !== 'not-a-real-token' && preg_match('/^[a-f0-9]{32}$/', $junk) === 1,
   'a malformed cookie is discarded and a proper token minted instead');

/* The session copy always wins when it exists (this is what keeps the whole
 * test suite's own "tgtoken" seeding working). */
$sessionWins = tg_eval(
    '$_SESSION["csrf"] = "tgtoken";'
  . '$_COOKIE[' . var_export('csrf', true) . '] = ' . var_export($minted, true) . ';'
  . 'echo csrf_token();'
);
ok($sessionWins === 'tgtoken', 'an existing session token is never overwritten by the cookie');

section('csrf_rotate clears both copies');
$rotated = tg_eval(
    '$_SESSION["csrf"] = ' . var_export($minted, true) . ';'
  . '$_COOKIE[' . var_export('csrf', true) . '] = ' . var_export($minted, true) . ';'
  . 'csrf_rotate(); echo isset($_SESSION["csrf"]) ? "session-kept" : "cleared";'
  . 'echo isset($_COOKIE["csrf"]) ? "/cookie-kept" : "/cookie-cleared";'
);
ok($rotated === 'cleared/cookie-cleared', 'rotation drops the session copy and the cookie');

/* =============================================================================
 *  4. The friendly failure page
 * ========================================================================== */
section('expired-form page renders instead of a bare sentence');

$page = tg_tpl('csrf_error', 0, 'add_game.php', ['back' => '']);
ok(strpos($page, 'index.php') !== false, 'the page offers a link home');
ok(stripos($page, 'Invalid or expired form token. Go back and try again.') === false,
   'the old bare English sentence is gone');
ok(trim($page) !== '', 'the page is not blank');

$pageBack = tg_tpl('csrf_error', 0, 'add_game.php', ['back' => 'https://example.test/add_game.php?table=3']);
ok(strpos($pageBack, 'add_game.php?table=3') !== false,
   'a supplied return target is rendered as a link');
ok(strpos($pageBack, '<a') !== false && strpos($pageBack, 'index.php') !== false,
   'the home link is offered alongside it');

section('language keys exist in both languages');
foreach (['csrf_error_title', 'csrf_error_body', 'csrf_error_home',
          'poll_deadline_preview', 'poll_no_auto_deadline',
          'weekday_0', 'weekday_3', 'weekday_6'] as $key) {
    $pl = require TG_APP_ROOT . '/languages/pl.php';
    $en = require TG_APP_ROOT . '/languages/en.php';
    ok(isset($pl[$key]) && $pl[$key] !== '' && isset($en[$key]) && $en[$key] !== '',
       "'$key' is defined in pl and en");
}

section('the preview template carries its placeholders');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['pl' => $pl, 'en' => $en] as $code => $strings) {
    $s = $strings['poll_deadline_preview'];
    ok(strpos($s, '{date}') !== false && strpos($s, '{time}') !== false && strpos($s, '{weekday}') !== false,
       "$code preview string has the {date}/{weekday}/{time} tokens the script replaces");
}

/* =============================================================================
 *  5. The configurable site timezone
 * ========================================================================== */
section('the site runs on the admin-chosen clock');

tg_set_opt('timezone', 'UTC');
$utcHour = tg_eval('echo date("H");');
tg_set_opt('timezone', 'Asia/Tokyo');
$tokyoHour = tg_eval('echo date("H");');
tg_set_opt('timezone', 'Europe/Warsaw');
$warsawTz = tg_eval('echo date_default_timezone_get();');

ok($warsawTz === 'Europe/Warsaw', 'the option is actually applied to PHP');
ok($utcHour !== $tokyoHour, 'a different timezone really shifts the clock');
ok((int)tg_eval('echo (new DateTime("now", new DateTimeZone("Asia/Tokyo")))->format("H");') === (int)$tokyoHour,
   'and it matches what that zone should read');

section('a broken timezone value cannot take the site down');
tg_set_opt('timezone', 'Not/AZone');
ok(tg_eval('echo date_default_timezone_get();') === 'UTC',
   'an unknown identifier falls back to UTC instead of throwing');
ok(strpos(tg_eval('echo "alive:" . date("Y");'), 'alive:') !== false,
   'and the request still completes normally');
tg_set_opt('timezone', '');
ok(tg_eval('echo date_default_timezone_get();') === 'UTC', 'an empty value also falls back to UTC');

section('the deadline sweep runs on that same clock');
tg_set_opt('timezone', 'Europe/Warsaw');
/* A deadline one minute in the FUTURE on the venue clock must not fire; one
 * minute in the past must. This is the bug the timezone option fixes: on a
 * mismatched clock these two were hours out. */
$soon = tg_eval('echo date("Y-m-d H:i:s", time() + 60);');
$past = tg_eval('echo date("Y-m-d H:i:s", time() - 60);');
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time,explain_rules,add_self,deadline)
        VALUES ($tableNormal,$eventId,$dayNormal,'Future','16:00',0,0,?)", [$soon]);
$futurePoll = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($futurePoll,'Later',3,4,90,2)");
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time,explain_rules,add_self,deadline)
        VALUES ($tableNormal,$eventId,$dayNormal,'Past','17:00',0,0,?)", [$past]);
$duePoll = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($duePoll,'Winner',3,4,90,2)");

tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
      . 'require ' . var_export(TG_APP_ROOT . '/inc/polls.php', true) . ';'
      . 'echo poll_resolve_expired();');

ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$duePoll") === 0,
   'a poll one minute past its deadline resolved');
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$futurePoll") === 1,
   'a poll one minute short of its deadline did not');

section('the admin screen offers the setting');
tg_set_opt('timezone', 'Europe/Warsaw');
$opts = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($opts, 'name="timezone"') !== false, 'the Options tab has a timezone control');
ok(strpos($opts, 'Europe/Warsaw') !== false, 'the current value is listed');
ok(strpos($opts, 'value="UTC"') !== false, 'UTC is offered too');

tg_result();
