<?php
/* A single event day running past midnight (18:00 -> 03:00): ordering, timeline
 * window, next-start suggestion, the overnight_grace_hours pivot, and normal-day
 * regression. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';   // hhmm_to_min, day_rel_min, timeline_build, ...

/* day_rel_min in a FRESH process (the option cache is per-request). */
function rel($t, $start) {
    return (int)tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
        . 'echo day_rel_min(' . var_export($t, true) . ', hhmm_to_min(' . var_export($start, true) . '));');
}
function set_grace($h) { tg_set_opt('overnight_grace_hours', (string)$h); }

section('day_rel_min helper');
$open = hhmm_to_min('18:00');   // 1080
ok(day_rel_min('18:00', $open) === 1080, 'opening hour maps to itself (no shift)');
ok(day_rel_min('23:30', $open) === 1410, 'evening time unshifted');
ok(day_rel_min('00:30', $open) === 1470, '00:30 -> next morning (24:30)');
ok(day_rel_min('03:00', $open) === 1620, '03:00 -> next morning (27:00)');
$openN = hhmm_to_min('10:00');
ok(day_rel_min('09:00', $openN) === 540, '09:00 on a 10:00 day = same-day (inside the default 1h grace)');
ok(day_rel_min('10:00', $openN) === 600 && day_rel_min('22:00', $openN) === 1320,
   'normal 10:00-22:00 day: all sensible times unshifted');

/* ---- Fixtures: an 18:00 -> 03:00 day ------------------------------------- */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Nightcon',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,'1','2026-08-01','18:00','03:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
foreach ([['Evening opener','18:00',120], ['Midnight run','23:30',120], ['Night owl','00:30',60]] as [$n,$s,$l]) {
    db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules)
            VALUES ($tableId,$eventId,$dayId,'$n',4,'$s',$l,0)");
}

section('ordering on the front page');
// event_tables_full reads options; run it in a fresh process for a clean cache.
$order = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
    . '$t = event_tables_full(' . $dayId . '); echo implode(",", array_map(fn($it)=>$it["data"]["name"], $t[0]["items"]));');
ok($order === 'Evening opener,Midnight run,Night owl',
   'after-midnight game sorts LAST, not first (got: ' . $order . ')');

section('timeline');
$tlJson = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
    . '$d = db_one("SELECT * FROM event_days WHERE id=' . $dayId . '");'
    . 'echo json_encode(timeline_build($d, event_tables_full(' . $dayId . '), 0));');
$tl = json_decode($tlJson, true);
ok($tl !== null, 'timeline builds (no negative-window collapse)');
$labels = array_column($tl['hours'], 'label');
ok(in_array('00:00', $labels) && in_array('03:00', $labels), 'hour labels run past midnight up to 03:00');
$byName = [];
foreach ($tl['tables'][0]['lanes'] as $lane) foreach ($lane as $b) $byName[$b['name']] = $b;
ok(isset($byName['Night owl'], $byName['Midnight run']) && $byName['Night owl']['left'] > $byName['Midnight run']['left'],
   'after-midnight block plots to the RIGHT of the evening blocks');
ok($byName['Night owl']['left'] >= 0 && $byName['Night owl']['left'] <= 100, 'after-midnight block is on-canvas (0-100%)');
ok(end($labels) === '03:00', 'window honours the 03:00 end');

section('next-start suggestion');
ok(event_next_start_time($tableId, '18:00') === '01:30', 'after the 00:30+60min game the suggestion is 01:30');
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules)
        VALUES ($tableId,$eventId,$dayId,'Final round',4,'01:30',90,0)");
$order = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
    . '$t = event_tables_full(' . $dayId . '); echo implode(",", array_map(fn($it)=>$it["data"]["name"], $t[0]["items"]));');
ok(substr($order, -11) === 'Final round', 'a 01:30 game entered via the suggestion sorts last');
ok(event_next_start_time($tableId, '18:00') === '03:00', 'next suggestion after 01:30+90min is 03:00');

section('max-end beats latest-start');
db_run("DELETE FROM games WHERE table_id=$tableId");
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules)
        VALUES ($tableId,$eventId,$dayId,'Marathon',6,'19:00',480,0)");   // ends 03:00
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules)
        VALUES ($tableId,$eventId,$dayId,'Quickie',2,'22:00',30,0)");     // ends 22:30
ok(event_next_start_time($tableId, '18:00') === '03:00', "long early game's end wins over a later short one");

section('normal day regression');
db_run("DELETE FROM games; DELETE FROM game_tables; DELETE FROM event_days; DELETE FROM events;");
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Daycon',1,'tok2')");
$e2 = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($e2,'1','2026-08-02','10:00','22:00')");
$d2 = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($e2,$d2,1)");
$t2 = (int)db()->lastInsertId();
foreach ([['A','10:00',60], ['B','14:00',120], ['C','20:00',90]] as [$n,$s,$l]) {
    db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules)
            VALUES ($t2,$e2,$d2,'$n',4,'$s',$l,0)");
}
$order = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
    . '$t = event_tables_full(' . $d2 . '); echo implode(",", array_map(fn($it)=>$it["data"]["name"], $t[0]["items"]));');
ok($order === 'A,B,C', 'normal day: order unchanged');
$tlJson = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
    . '$d = db_one("SELECT * FROM event_days WHERE id=' . $d2 . '");'
    . 'echo json_encode(timeline_build($d, event_tables_full(' . $d2 . '), 1));');
$tl = json_decode($tlJson, true);
$labels = array_column($tl['hours'], 'label');
ok($labels[0] === '10:00' && end($labels) === '23:00', 'normal day: window 10:00 -> 22:00 + 1h extension');
ok(event_next_start_time($t2, '10:00') === '21:30', 'normal day: next-start suggestion unchanged (21:30)');

section('grace window (overnight_grace_hours)');
set_grace(1);
ok(rel('17:30', '18:00') === 1050, 'grace 1h: 17:30 = same-day setup slot (1050)');
ok(rel('17:00', '18:00') === 1020, 'grace 1h: 17:00 = exactly the pivot, still same day');
ok(rel('16:59', '18:00') === 1019 + 1440, 'grace 1h: 16:59 flips to next day');
ok(rel('00:30', '18:00') === 1470, 'grace 1h: after-midnight unchanged (24:30)');
set_grace(0);
ok(rel('17:30', '18:00') === 1050 + 1440, 'grace 0: 17:30 flips (old pivot-at-opening behaviour)');
set_grace(3);
ok(rel('15:00', '18:00') === 900, 'grace 3h: 15:00 same day');
ok(rel('14:59', '18:00') === 899 + 1440, 'grace 3h: 14:59 flips');
set_grace(1);

section('grace items sort + plot');
db_run("DELETE FROM games; DELETE FROM game_tables; DELETE FROM event_days; DELETE FROM events;");
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Nightcon2',1,'tok3')");
$e3 = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($e3,'1','2026-08-03','18:00','03:00')");
$d3 = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($e3,$d3,1)");
$t3 = (int)db()->lastInsertId();
foreach ([['Setup','17:30',30], ['Opener','18:00',120], ['Owl','00:30',60]] as [$n,$s,$l]) {
    db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules)
            VALUES ($t3,$e3,$d3,'$n',4,'$s',$l,0)");
}
$order = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
    . 'echo implode(",", array_map(fn($it)=>$it["data"]["name"], event_tables_full(' . $d3 . ')[0]["items"]));');
ok($order === 'Setup,Opener,Owl', "17:30 setup sorts first, owl last (got: $order)");
$tlJson = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
    . '$d = db_one("SELECT * FROM event_days WHERE id=' . $d3 . '");'
    . 'echo json_encode(timeline_build($d, event_tables_full(' . $d3 . '), 0));');
$tl = json_decode($tlJson, true);
$byName = [];
foreach ($tl['tables'][0]['lanes'] as $lane) foreach ($lane as $b) $byName[$b['name']] = $b;
ok(isset($byName['Setup']) && $byName['Setup']['left'] >= 0 && $byName['Setup']['left'] < $byName['Opener']['left'],
   'setup block plots ON-canvas, left of the opener');
ok(end(array_column($tl['hours'], 'label')) === '03:00', 'window still runs to 03:00');

section('options controller: clamp');
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('a2@t.pl','x','A2',1)");
$aid = (int)db()->lastInsertId();
tg_controller('inc/admin/options.php', $aid, ['overnight_grace_hours' => '99', 'venue_name' => 'V']);
ok(db_val("SELECT value FROM options WHERE key='overnight_grace_hours'") === '12', 'controller clamps 99 -> 12');

tg_result();
