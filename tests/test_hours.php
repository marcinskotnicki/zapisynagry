<?php
/* The 'allow_start_outside_hours' toggle: clamp game/poll start times to the
 * day's own hours (server-side + the input's min/max), overnight-aware. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';

// Shims mapping the old suite's signatures onto the harness (session id arg is
// ignored — the harness picks a unique one per call).
function page($sid, $uid, $pagePath, $get, $post) { return tg_page((int)$uid, $pagePath, $get, $post); }
function get_page($sid, $uid, $pagePath, $get)     { return tg_get((int)$uid, $pagePath, $get); }
function set_opt($k, $v) { tg_set_opt($k, $v); }

/* ---- Fixtures: a normal day and an overnight day ------------------------- */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Ev',2,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,'1','2026-08-01','10:00','22:00')");
$dayNormal = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,'2','2026-08-02','18:00','03:00')");
$dayNight = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayNormal,1)");
$tblNormal = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayNight,1)");
$tblNight = (int)db()->lastInsertId();

$rowNormal = db_one("SELECT * FROM event_days WHERE id=$dayNormal");
$rowNight  = db_one("SELECT * FROM event_days WHERE id=$dayNight");

section('helper: start_within_event_hours');
// Rule ON (allow=0): fresh process so the option cache is right each call.
function within($t, $dayId) {
    return tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
        . '$d = db_one("SELECT * FROM event_days WHERE id=' . $dayId . '");'
        . 'echo start_within_event_hours(' . var_export($t, true) . ', $d) ? "1" : "0";');
}
set_opt('allow_start_outside_hours', 0);
// Normal 10:00-22:00
ok(within('10:00', $dayNormal) === '1', 'normal: 10:00 (opening) inside');
ok(within('15:00', $dayNormal) === '1', 'normal: 15:00 inside');
ok(within('22:00', $dayNormal) === '1', 'normal: 22:00 (closing) inside');
ok(within('09:59', $dayNormal) === '0', 'normal: 09:59 before opening -> outside');
ok(within('22:30', $dayNormal) === '0', 'normal: 22:30 after closing -> outside');
// Overnight 18:00-03:00
ok(within('18:00', $dayNight) === '1', 'night: 18:00 (opening) inside');
ok(within('23:30', $dayNight) === '1', 'night: 23:30 inside');
ok(within('00:30', $dayNight) === '1', 'night: 00:30 after midnight inside');
ok(within('03:00', $dayNight) === '1', 'night: 03:00 (closing) inside');
ok(within('17:30', $dayNight) === '0', 'night: 17:30 pre-opening -> outside (rule overrides grace)');
ok(within('03:30', $dayNight) === '0', 'night: 03:30 after close -> outside');
ok(within('12:00', $dayNight) === '0', 'night: 12:00 noon -> outside');
// Rule OFF (allow=1): everything passes.
set_opt('allow_start_outside_hours', 1);
ok(within('05:00', $dayNormal) === '1', 'rule off: 05:00 accepted (no clamp)');
ok(within('12:00', $dayNight) === '1', 'rule off: noon accepted on overnight day');

section('add_game server-side enforcement');
set_opt('allow_start_outside_hours', 0);
page('ag1', $adminId, 'add_game.php', ['table'=>$tblNormal],
     ['mode'=>'save','table'=>$tblNormal,'name'=>'Too early','start_time'=>'08:00']);
ok(db_one("SELECT id FROM games WHERE name='Too early'") === null, 'add: 08:00 on a 10:00 day rejected');
page('ag2', $adminId, 'add_game.php', ['table'=>$tblNormal],
     ['mode'=>'save','table'=>$tblNormal,'name'=>'On time','start_time'=>'11:00']);
ok(db_one("SELECT id FROM games WHERE name='On time'") !== null, 'add: 11:00 accepted');
// Overnight: after-midnight start accepted, out-of-window rejected.
page('ag3', $adminId, 'add_game.php', ['table'=>$tblNight],
     ['mode'=>'save','table'=>$tblNight,'name'=>'Night game','start_time'=>'01:00']);
ok(db_one("SELECT id FROM games WHERE name='Night game'") !== null, 'add: 01:00 on overnight day accepted');
page('ag4', $adminId, 'add_game.php', ['table'=>$tblNight],
     ['mode'=>'save','table'=>$tblNight,'name'=>'Noon game','start_time'=>'12:00']);
ok(db_one("SELECT id FROM games WHERE name='Noon game'") === null, 'add: noon on overnight day rejected');
// Rule OFF: the same noon start now goes through.
set_opt('allow_start_outside_hours', 1);
page('ag5', $adminId, 'add_game.php', ['table'=>$tblNight],
     ['mode'=>'save','table'=>$tblNight,'name'=>'Noon allowed','start_time'=>'12:00']);
ok(db_one("SELECT id FROM games WHERE name='Noon allowed'") !== null, 'rule off: noon start accepted');

section('edit_game server-side enforcement');
set_opt('allow_start_outside_hours', 0);
$g = db_one("SELECT * FROM games WHERE name='On time'");
page('eg1', $adminId, 'edit_game.php', ['game'=>(int)$g['id']],
     ['mode'=>'save','game'=>(int)$g['id'],'name'=>'On time','start_time'=>'23:30']);
ok(db_val("SELECT start_time FROM games WHERE id={$g['id']}") === '11:00', 'edit: moving to 23:30 (out) rejected, time unchanged');
page('eg2', $adminId, 'edit_game.php', ['game'=>(int)$g['id']],
     ['mode'=>'save','game'=>(int)$g['id'],'name'=>'On time','start_time'=>'12:30']);
ok(db_val("SELECT start_time FROM games WHERE id={$g['id']}") === '12:30', 'edit: moving to 12:30 (in) accepted');

section('poll finish server-side enforcement');
set_opt('allow_start_outside_hours', 0);
set_opt('allow_polls', 1);
$mkPollFinish = function($sid, $startTime) use ($tblNight) {
    $draft = [
        'table_id' => $tblNight, 'name' => 'P', 'email' => '', 'comment' => '',
        'start_time' => $startTime, 'explain_rules' => 0, 'add_self' => 0,
        'require_email' => 0, 'deadline_hours' => 0,
        'games' => [[ 'name' => 'Cand', 'length_minutes' => 60, 'weight' => 2.0,
                      'max_players' => 4, 'required_players' => 2, 'thumbnail' => '',
                      'bgg_id' => 0, 'language' => '', 'source' => 'manual' ]],
    ];
    return tg_page_session(0, 'add_poll.php', ['table'=>$tblNight],
        ['do'=>'finish','table'=>$tblNight,'name'=>'P','start_time'=>$startTime,'deadline_hours'=>0],
        ['poll_draft'=>$draft]);
};
$mkPollFinish('pf1', '12:00');
ok(db_one("SELECT id FROM polls") === null, 'poll: noon start on overnight day rejected');
$mkPollFinish('pf2', '20:00');
ok(db_one("SELECT id FROM polls WHERE start_time='20:00'") !== null, 'poll: 20:00 start accepted');

section('render: min/max attributes + hint');
set_opt('allow_start_outside_hours', 0);
$html = page('r1', $adminId, 'add_game.php', ['table'=>$tblNight], ['go'=>'manual','name'=>'']);
ok(strpos($html, 'min="18:00"') !== false && strpos($html, 'max="03:00"') !== false,
   'add-game form: start input carries min=18:00 max=03:00 (overnight)');
ok(strpos($html, 'Dozwolone między 18:00 a 03:00') !== false, '...and the PL range hint');
$html = page('r2', $adminId, 'add_game.php', ['table'=>$tblNormal], ['go'=>'manual','name'=>'']);
ok(strpos($html, 'min="10:00"') !== false && strpos($html, 'max="22:00"') !== false,
   'add-game form: min/max match a normal day');
set_opt('allow_start_outside_hours', 1);
$html = page('r3', $adminId, 'add_game.php', ['table'=>$tblNormal], ['go'=>'manual','name'=>'']);
ok(preg_match('/id="start_time"[^>]*\bmin=/', $html) === 0,
   'rule off: no min/max on the start input');
// options tab shows the toggle.
$html = get_page('r4', $adminId, 'admin.php', ['tab'=>'options']);
ok(strpos($html, 'name="allow_start_outside_hours"') !== false, 'options tab renders the new toggle');

section('opening hours are shown on the home page');
/* Venues often run different hours from one event (or one day) to the next, and
 * that was previously invisible without opening a game. */
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Wielodniowka',3,'tokhrs')");
$hEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($hEvent,1,'2026-09-10','10:00','22:00')");
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($hEvent,2,'2026-09-11','18:00','03:00')");
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($hEvent,3,'2026-09-12','12:00','20:00')");
db_run("UPDATE events SET is_archived = 1 WHERE id <> $hEvent");

$page = tg_get(0, 'index.php', ['day' => 1]);
preg_match_all('#<span class="day-tab-hours">([^<]*)</span>#', $page, $m);
ok(count($m[1]) === 3, 'every day tab carries its own hours');
ok($m[1][0] === '10:00 – 22:00' && $m[1][2] === '12:00 – 20:00',
   'and they differ per day, which is the whole point');
ok($m[1][1] === '18:00 – 03:00',
   'an overnight day reads back as stored — exactly the fact worth surfacing');

section('single-day events show them under the date');
db_run("UPDATE events SET num_days = 1 WHERE id = $hEvent");
db_run("DELETE FROM event_days WHERE event_id = $hEvent AND day_index > 1");
$single = tg_get(0, 'index.php', ['day' => 1]);
ok(preg_match('#<p class="event-hours">([^<]*)</p>#', $single, $one) === 1
   && $one[1] === '10:00 – 22:00', 'the hours line renders under the date');
ok(strpos($single, 'day-tab') === false, 'and no day tabs appear for a one-day event');

section('an incomplete day renders nothing rather than a stray dash');
db_run("UPDATE event_days SET end_time = '' WHERE event_id = $hEvent");
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'event-hours') === false,
   'a missing end time skips the element entirely');
ok(day_hours_label(['start_time' => '10:00', 'end_time' => '']) === '', 'and the helper agrees');
ok(day_hours_label(null) === '', 'as it does for no day at all');

section('the range separator comes from the language files');
/* Not every language punctuates a range the same way, so it is a key, not a
 * hardcoded dash. */
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
ok(!empty($pl['day_hours']) && !empty($en['day_hours']), "'day_hours' is defined in pl and en");
ok(substr_count($pl['day_hours'], '%s') === 2 && substr_count($en['day_hours'], '%s') === 2,
   'and takes both ends as placeholders');

section('the timeline draws alternating hour stripes');
/* Bands are real positioned boxes, not a repeating gradient: the hour edges are
 * percentages of a span that changes with the day, and a gradient would need
 * both its tile width and its start offset fed in — with background-position
 * percentages meaning the wrong thing when image and container are the same
 * width. Boxes land where the labels land, by construction. */
require_once TG_APP_ROOT . '/inc/events.php';
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Bands',1,'tokband')");
$bEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($bEvent,1,'2026-09-20','16:00','22:00')");
$bDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($bEvent,$bDay,1)");
$bTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($bTable,$bEvent,$bDay,'Band',4,'16:00',120,0,3)");

$bandsFor = function ($start, $end) use ($bDay) {
    db_run("UPDATE event_days SET start_time = ?, end_time = ? WHERE id = $bDay", [$start, $end]);
    $day = db_one("SELECT * FROM event_days WHERE id = $bDay");
    $tl  = timeline_build($day, event_tables_full($day['id'], false), 0);
    return $tl ? $tl['bands'] : [];
};

$plain = $bandsFor('16:00', '22:00');
ok(count($plain) === 6, 'a six-hour day gets six bands');
ok(abs($plain[0]['width'] - 100 / 6) < 0.01, 'each one hour wide');
ok($plain[0]['left'] == 0, 'the first starts at the left edge');

/* The clamping is the part that would silently break the alignment: a day
 * starting at 17:30 opens with a HALF-hour band, and a span rarely ends on the
 * hour either. Unclamped, the stripes would run past the right edge and every
 * hour after the first would sit out of step with its label. */
foreach ([['16:00', '22:00', 'on the hour'],
          ['16:00', '22:20', 'ending mid-hour'],
          ['18:00', '03:00', 'running overnight']] as $case) {
    list($from, $to, $label) = $case;
    $bands = $bandsFor($from, $to);
    $last  = end($bands);
    ok(abs(($last['left'] + $last['width']) - 100) < 0.02,
       "$label: the bands end exactly at 100%, neither overflowing nor leaving a gap");
    $overlap = false;
    for ($i = 1; $i < count($bands); $i++) {
        if (abs($bands[$i]['left'] - ($bands[$i-1]['left'] + $bands[$i-1]['width'])) > 0.02) $overlap = true;
    }
    ok(!$overlap, "$label: and they tile without gaps or overlaps");
}
db_run("UPDATE event_days SET start_time = '16:00', end_time = '22:00' WHERE id = $bDay");

section('the stripes render, sit behind the content, and are decorative only');
tg_set_opt('default_template', 'light');
$tlPage = tg_get(0, 'index.php', ['day' => 1]);
ok(substr_count($tlPage, 'class="tl-band"') > 0, 'the bands reach the page');
ok(strpos($tlPage, '<div class="tl-bands" aria-hidden="true">') !== false,
   'and the layer is hidden from assistive tech — the hour labels already say this');

$css = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($css, '.tl-band:nth-child(odd)') !== false, 'alternate bands are tinted');
/* Translucent, not a named colour: every theme inherits this file, so a tint
 * that darkens whatever is underneath works on parchment, graphite and cork
 * alike without nine overrides. */
ok(preg_match('/\.tl-band:nth-child\(odd\) \{ background: rgba\(/', $css) === 1,
   'with a translucent tint, so every theme inherits something sensible');
/* An absolutely positioned child resolves against the PADDING box while the
 * hour labels sit in the content box — the shared variable is what keeps the
 * two in step. */
ok(strpos($css, '--tl-pad') !== false, 'the layer is inset by the same padding the labels use');
ok(preg_match('/\.tl-bands \{[^}]*left: var\(--tl-pad\)/s', $css) === 1,
   'via a shared variable rather than a repeated literal');
/* A static box with a background paints BELOW positioned siblings, so the
 * table-number bar would vanish behind the stripes without this. */
ok(preg_match('/\.tl-hours, \.tl-lane, \.tl-table-no \{[^}]*z-index: 1/s', $css) === 1,
   'and the content is lifted above the band layer');

section('every theme inherits the stripes');
$noBands = [];
foreach (['light', 'dark', 'classic', 'corkboard', 'elvish', 'space',
          'steampunk', 'imperial', 'schematic', 'schematic-compact'] as $theme) {
    tg_set_opt('default_template', $theme);
    if (strpos(tg_get(0, 'index.php', ['day' => 1]), 'class="tl-band"') === false) $noBands[] = $theme;
}
ok(count($noBands) === 0, 'no theme is missing them (' . implode(' ', $noBands) . ')');
tg_set_opt('default_template', 'light');

tg_result();
