<?php
/* The games/players summary on the event lists.
 *
 * Most of this file is about WHAT COUNTS, because the counting rules are the
 * part that will look wrong to somebody later and get "fixed":
 *   - a poll is one game, and its players are the votes on its best option;
 *   - reserves are not players;
 *   - the same person in three games counts three times, because guests have no
 *     reliable identity and a per-person count would be a guess.
 * Each of those has its own section, with numbers chosen so a rule breaking
 * changes the total. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('esadm@t.pl','x','EsAdmin',1)");
$esAdmin = (int)db()->lastInsertId();

function es_event($name, $date) {
    db_run("INSERT INTO events (name,num_days,access_token) VALUES (?,1,?)",
           [$name, bin2hex(random_bytes(8))]);
    $eid = (int)db()->lastInsertId();
    db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,1,?,'10:00','22:00')",
           [$eid, $date]);
    $did = (int)db()->lastInsertId();
    db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES (?,?,1)", [$eid, $did]);
    $tid = (int)db()->lastInsertId();
    return [$eid, $did, $tid];
}
function es_game($eid, $did, $tid, $name, $start = '12:00') {
    db_run("INSERT INTO games (table_id,event_id,day_id,name,length_minutes,start_time) VALUES (?,?,?,?,60,?)",
           [$tid, $eid, $did, $name, $start]);
    return (int)db()->lastInsertId();
}
function es_player($gid, $name, $reserve = 0) {
    db_run("INSERT INTO players (game_id,name,is_reserve) VALUES (?,?,?)", [$gid, $name, $reserve]);
}

[$esE1, $esD1, $esT1] = es_event('EsAlpha', '2026-10-03');
[$esE2, $esD2, $esT2] = es_event('EsBeta',  '2026-10-17');

section('a plain event: games and the seats they filled');
$esG1 = es_game($esE1, $esD1, $esT1, 'EsGameOne', '12:00');
$esG2 = es_game($esE1, $esD1, $esT1, 'EsGameTwo', '15:00');
es_player($esG1, 'Ala');
es_player($esG1, 'Bartek');
es_player($esG2, 'Celina');
$esS = events_stats([$esE1]);
ok($esS[$esE1]['games'] === 2, 'two games');
ok($esS[$esE1]['players'] === 3, 'three seats filled');

section('reserves are not players');
/* They wanted a seat and did not get one; counting them would overstate how
 * many actually played. */
es_player($esG1, 'Darek', 1);
es_player($esG1, 'Ewa', 1);
$esS = events_stats([$esE1]);
ok($esS[$esE1]['players'] === 3, 'two reserves added, the count is unchanged');

section('the same person in several games counts several times');
/* Guests are free text with no identity, so two "Ala"s cannot be told apart
 * from one Ala in two games. This is a count of seats, which IS answerable. */
es_player($esG2, 'Ala');
$esS = events_stats([$esE1]);
ok($esS[$esE1]['players'] === 4, 'Ala in a second game adds one more');

section('a poll counts as one game');
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time) VALUES (?,?,?,'EsProposer','18:00')",
       [$esT1, $esE1, $esD1]);
$esPoll = (int)db()->lastInsertId();
$esS = events_stats([$esE1]);
ok($esS[$esE1]['games'] === 3, 'the poll is the third game');
ok($esS[$esE1]['players'] === 4, 'and adds no players while nobody has voted');

section('a poll\'s players are the votes on its BEST option, not all its votes');
db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players) VALUES (?,'EsOptA',60,2,4,3)", [$esPoll]);
$esOptA = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players) VALUES (?,'EsOptB',60,2,4,3)", [$esPoll]);
$esOptB = (int)db()->lastInsertId();
// Two people for A, one for B: the slot would seat two, not three.
foreach (['V1', 'V2'] as $esV) {
    db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,knows_rules) VALUES (?,?,?,0)", [$esOptA, $esPoll, $esV]);
}
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,knows_rules) VALUES (?,?,'V3',0)", [$esOptB, $esPoll]);
$esS = events_stats([$esE1]);
ok($esS[$esE1]['players'] === 6, 'the poll contributes 2 (its best option), not 3 (all votes)');

section('several events are answered in one call, each with its own numbers');
$esG3 = es_game($esE2, $esD2, $esT2, 'EsOther');
es_player($esG3, 'Filip');
$esBoth = events_stats([$esE1, $esE2]);
ok($esBoth[$esE1]['games'] === 3 && $esBoth[$esE1]['players'] === 6, 'the first event is unchanged');
ok($esBoth[$esE2]['games'] === 1 && $esBoth[$esE2]['players'] === 1, 'the second has its own totals');
/* An event with nothing at all still gets an entry, so the caller never has to
 * check before reading. */
[$esE3] = es_event('EsEmpty', '2026-10-24');
$esEmpty = events_stats([$esE3]);
ok($esEmpty[$esE3] === ['games' => 0, 'players' => 0], 'an empty event is zeroed, not missing');
ok(events_stats([]) === [], 'and no ids asked for means nothing returned');

section('nothing is shown while the option is off');
tg_set_opt('public_archives', '1');
tg_set_opt('archive_views', 'both');
options_load();
ok(event_stats_enabled() === false, 'the summary is off by default');
ok(strpos(tg_get(0, 'archive.php', []), 'event-stats') === false, 'the archive list has no summary');
tg_set_opt('home_event_list', '1');
options_load();
ok(strpos(tg_get(0, 'index.php', []), 'event-stats') === false, 'and neither has the landing page');

section('switched on, both lists carry it');
tg_set_opt('event_stats', '1');
options_load();
$esArch = tg_get(0, 'archive.php', []);
ok(strpos($esArch, 'event-stats') !== false, 'the archive list shows the summary');
ok(strpos($esArch, 'event-stat-icon') !== false, 'with icons');
$esHome = tg_get(0, 'index.php', []);
ok(strpos($esHome, 'event-stats') !== false, 'and so does the landing page');
/* The numbers themselves reach the page — the same 3 and 6 asserted above. */
ok(preg_match('/event-stat-n">\s*3\s*</', $esArch) === 1, 'the game count is rendered');
ok(preg_match('/event-stat-n">\s*6\s*</', $esArch) === 1, 'and the player count');

section('day mode: one row per day, ordered by date across every event');
/* The scenario from the request: event A on 5+6 Sep, event B on 3, 8 and 20
 * Sep, event C on 4 Sep. Expected order is by DATE, not by event:
 *   B(03) C(04) A(05) A(06) B(08) B(20). */
db_run("DELETE FROM event_days");
db_run("DELETE FROM events");
[$esA] = es_event('EsDayA', '2026-11-05');
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,2,'2026-11-06','10:00','22:00')", [$esA]);
[$esB] = es_event('EsDayB', '2026-11-03');
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,2,'2026-11-08','10:00','22:00')", [$esB]);
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,3,'2026-11-20','10:00','22:00')", [$esB]);
[$esC] = es_event('EsDayC', '2026-11-04');

$esDays = events_active_days();
$esOrder = [];
foreach ($esDays as $esR) $esOrder[] = $esR['name'] . '@' . $esR['date_from'];
ok($esOrder === ['EsDayB@2026-11-03', 'EsDayC@2026-11-04', 'EsDayA@2026-11-05',
                 'EsDayA@2026-11-06', 'EsDayB@2026-11-08', 'EsDayB@2026-11-20'],
   'six rows, in date order across all three events');
ok((int)$esDays[0]['id'] === $esB, 'a day row carries its own event id');
ok(isset($esDays[0]['day_id'], $esDays[0]['day_index']), 'and the day it belongs to');
/* date_from == date_to on a day row, which is what makes event_date_label()
 * print one date instead of a range without needing a second formatter. */
ok($esDays[2]['date_from'] === $esDays[2]['date_to'], 'a day row is its own single date');
ok(event_date_label($esDays[2]) === '05.11.2026', 'so the label is that one date');

section('day mode renders a row per day, each linking to its own day');
tg_set_opt('home_event_list', '1');
tg_set_opt('event_list_by_day', '1');
options_load();
$esDayPage = tg_get(0, 'index.php', []);
ok(substr_count($esDayPage, 'event-list-row') === 6, 'six rows on the page');
ok(strpos($esDayPage, 'day=2&amp;event=' . $esA) !== false
   || strpos($esDayPage, 'day=2&event=' . $esA) !== false,
   'the second day of an event links to day 2, not to the event');
/* Order on the PAGE, not just from the helper. */
ok(strpos($esDayPage, 'EsDayB') < strpos($esDayPage, 'EsDayC'),
   'the earliest date is first even though its event was created second');

section('and the multi-day event appears once per day, not once');
ok(substr_count($esDayPage, '>EsDayB<') === 3, 'the three-day event has three rows');
ok(substr_count($esDayPage, '>EsDayA<') === 2, 'the two-day event has two');
ok(substr_count($esDayPage, '>EsDayC<') === 1, 'and the one-day event has one');

section('with the option off, it is one row per event again');
tg_set_opt('event_list_by_day', '0');
options_load();
$esEvPage = tg_get(0, 'index.php', []);
ok(substr_count($esEvPage, 'event-list-row') === 3, 'three rows, one per event');
ok(strpos($esEvPage, '03.11.2026 – 20.11.2026') !== false,
   'and a multi-day event shows its range again');

section('day-mode statistics count only that day');
/* A game on each of an event's two days: the event total is 2, but each day's
 * row must say 1. */
$esD1row = db_one("SELECT * FROM event_days WHERE event_id = ? AND day_index = 1", [$esA]);
$esD2row = db_one("SELECT * FROM event_days WHERE event_id = ? AND day_index = 2", [$esA]);
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES (?,?,9)", [$esA, (int)$esD2row['id']]);
$esT2b = (int)db()->lastInsertId();
$esTb1 = (int)db_val("SELECT id FROM game_tables WHERE day_id = ?", [(int)$esD1row['id']]);
$esGa = es_game($esA, (int)$esD1row['id'], $esTb1, 'EsDay1Game');
es_player($esGa, 'P1');
es_player($esGa, 'P2');
$esGb = es_game($esA, (int)$esD2row['id'], $esT2b, 'EsDay2Game');
es_player($esGb, 'P3');

$esWhole = events_stats([$esA]);
ok($esWhole[$esA] === ['games' => 2, 'players' => 3], 'the whole event has two games and three players');
$esPerDay = event_days_stats([(int)$esD1row['id'], (int)$esD2row['id']]);
ok($esPerDay[(int)$esD1row['id']] === ['games' => 1, 'players' => 2], 'day one counts only its own');
ok($esPerDay[(int)$esD2row['id']] === ['games' => 1, 'players' => 1], 'and day two only its own');

section('a poll counts on its own day too');
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time) VALUES (?,?,?,'EsP','18:00')",
       [$esT2b, $esA, (int)$esD2row['id']]);
$esDayPoll = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players) VALUES (?,'EsDayOpt',60,2,4,3)", [$esDayPoll]);
$esDayOpt = (int)db()->lastInsertId();
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,knows_rules) VALUES (?,?,'PV1',0)", [$esDayOpt, $esDayPoll]);
$esPerDay = event_days_stats([(int)$esD1row['id'], (int)$esD2row['id']]);
ok($esPerDay[(int)$esD2row['id']] === ['games' => 2, 'players' => 2],
   'the poll adds one game and its best option\'s votes, to that day only');
ok($esPerDay[(int)$esD1row['id']] === ['games' => 1, 'players' => 2], 'the other day is untouched');

section('the numbers reach a day-mode page');
tg_set_opt('event_list_by_day', '1');
tg_set_opt('event_stats', '1');
options_load();
$esDayStats = tg_get(0, 'index.php', []);
ok(substr_count($esDayStats, 'event-stats') === 6, 'every day row carries a summary');

section('a day\'s label shows under the event name, in day mode only');
db_run("UPDATE event_days SET day_name = 'Turniej' WHERE event_id = ? AND day_index = 2", [$esA]);
tg_set_opt('use_day_names', '1');
tg_set_opt('event_list_by_day', '1');
options_load();
ok(strpos(tg_get(0, 'index.php', []), 'Turniej') !== false, 'the label is on the day row');
/* Not in event mode: a row covering a whole event has no single day to name. */
tg_set_opt('event_list_by_day', '0');
options_load();
ok(strpos(tg_get(0, 'index.php', []), 'Turniej') === false,
   'but not when a row is a whole event');
/* And not at all when the club does not use labels. */
tg_set_opt('event_list_by_day', '1');
tg_set_opt('use_day_names', '0');
options_load();
ok(strpos(tg_get(0, 'index.php', []), 'Turniej') === false,
   'nor when day names are switched off');
tg_set_opt('use_day_names', '1');
options_load();

section('a day added to an existing event can be named as it is added');
/* The field was on the create wizard and on the edit-a-day row, but not on the
 * add-a-day form — so a new day could only be named by adding it, then editing
 * it. */
$esAddForm = tg_get($esAdmin, 'admin.php', ['tab' => 'archive', 'event' => $esA]);
ok(strpos($esAddForm, 'new_day_name') !== false, 'the add-a-day form offers the name');
tg_page($esAdmin, 'admin.php', ['tab' => 'archive', 'event' => $esA],
        ['action' => 'day_add', 'event' => $esA, 'day_date' => '2026-11-09',
         'day_start' => '10:00', 'day_end' => '22:00', 'day_name' => 'Finaly']);
ok(db_val("SELECT day_name FROM event_days WHERE event_id = ? AND day_date = '2026-11-09'", [$esA]) === 'Finaly',
   'and the name is stored with the new day');

section('an unnamed new day stores NULL, not an empty string');
tg_page($esAdmin, 'admin.php', ['tab' => 'archive', 'event' => $esA],
        ['action' => 'day_add', 'event' => $esA, 'day_date' => '2026-11-10',
         'day_start' => '10:00', 'day_end' => '22:00', 'day_name' => '']);
ok(db_val("SELECT day_name FROM event_days WHERE event_id = ? AND day_date = '2026-11-10'", [$esA]) === null,
   'one value for "no label", not two');

section('with day names off, a posted name is ignored');
/* The field is not rendered then, so accepting it would let a hand-built POST
 * set a label the form does not offer. */
tg_set_opt('use_day_names', '0');
options_load();
tg_page($esAdmin, 'admin.php', ['tab' => 'archive', 'event' => $esA],
        ['action' => 'day_add', 'event' => $esA, 'day_date' => '2026-11-11',
         'day_start' => '10:00', 'day_end' => '22:00', 'day_name' => 'Sneaky']);
ok(db_val("SELECT day_name FROM event_days WHERE event_id = ? AND day_date = '2026-11-11'", [$esA]) === null,
   'the name is dropped');
ok((int)db_val("SELECT COUNT(*) FROM event_days WHERE event_id = ? AND day_date = '2026-11-11'", [$esA]) === 1,
   'while the day itself is still added');
tg_set_opt('use_day_names', '1');
options_load();

section('a URL naming a DAY is not swallowed by the event list');
/* front_url() leaves the event id out when the target IS the current event, so
 * every PRG after adding a game, signing up, voting or ending a poll arrives at
 * index.php?day=N with no event. The list must not answer those: the person
 * would be bounced to the index instead of the card they just acted on. */
tg_set_opt('home_event_list', '1');
tg_set_opt('event_list_by_day', '1');
options_load();
$esCur = current_event();
ok(!empty($esCur['id']), 'there is a current event to land on');
$esDayOnly = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($esDayOnly, e(t('evlist_title'))) === false,
   '?day=1 alone opens the event, not the list');
/* And the plain front page still IS the list. */
ok(strpos(tg_get(0, 'index.php', []), e(t('evlist_title'))) !== false,
   'while the bare front page is still the list');
/* The exact shape front_url() produces for the CURRENT event — this is the
 * URL the bug was reported against, and the reason the fix is needed at all. */
ok(front_url(1, (int)$esCur['id']) === 'index.php?day=1',
   'front_url omits the event id when the target is the current event');
/* A day of a DIFFERENT event keeps its id, and must still open that event. */
[$esOtherEv] = es_event('EsOtherEvent', '2026-12-01');
ok(strpos(front_url(1, $esOtherEv), 'event=' . $esOtherEv) !== false,
   'but keeps it for any other event');
ok(strpos(tg_get(0, 'index.php', ['day' => 1, 'event' => $esOtherEv]), e(t('evlist_title'))) === false,
   'and that link opens its event too');

section('hiding past days keeps yesterday');
/* Yesterday, not today: an event running past midnight is still the session
 * people are looking for at 01:00. */
db_run("DELETE FROM event_days");
db_run("DELETE FROM events");
[$esP] = es_event('EsPast', date('Y-m-d', strtotime('-5 day')));
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,2,?,'10:00','22:00')",
       [$esP, date('Y-m-d', strtotime('-1 day'))]);
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,3,?,'10:00','22:00')",
       [$esP, date('Y-m-d')]);
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,4,?,'10:00','22:00')",
       [$esP, date('Y-m-d', strtotime('+3 day'))]);

ok(count(events_active_days()) === 4, 'all four days without a cutoff');
$esKept = events_active_days(date('Y-m-d', strtotime('-1 day')));
$esDates = array_column($esKept, 'date_from');
ok(count($esKept) === 3, 'three days survive the cutoff');
ok(in_array(date('Y-m-d', strtotime('-1 day')), $esDates, true), 'yesterday is KEPT');
ok(in_array(date('Y-m-d'), $esDates, true), 'today is kept');
ok(in_array(date('Y-m-d', strtotime('+3 day')), $esDates, true), 'and the future day');
ok(!in_array(date('Y-m-d', strtotime('-5 day')), $esDates, true), 'the old day is gone');

section('and the option drives it end to end');
tg_set_opt('hide_past_days', '0');
options_load();
ok(substr_count(tg_get(0, 'index.php', []), 'event-list-row') === 4, 'off: all four days listed');
tg_set_opt('hide_past_days', '1');
options_load();
ok(substr_count(tg_get(0, 'index.php', []), 'event-list-row') === 3, 'on: the old day is dropped');

section('the cutoff does nothing outside day mode');
/* A whole event is shown until it is archived — which is what "active" means. */
tg_set_opt('event_list_by_day', '0');
options_load();
ok(substr_count(tg_get(0, 'index.php', []), 'event-list-row') === 1,
   'the event still appears despite having old days');

section('one shared partial, so the two lists cannot drift');
$esTpl = TG_APP_ROOT . '/templates/light/event_stats.php';
ok(is_file($esTpl), 'the summary lives in its own template');
foreach (['archive_list', 'front_event_list'] as $esUser) {
    ok(strpos(file_get_contents(TG_APP_ROOT . '/templates/light/' . $esUser . '.php'),
              "tpl_render('event_stats'") !== false,
       $esUser . ' renders that partial rather than its own copy');
}

section('two events on the same date are ordered by when they start');
/* Clubs run an afternoon session and an evening one on the same Saturday. They
 * used to come out in whichever order they had been created, because the sort
 * stopped at the date. */
db_run("DELETE FROM event_days"); db_run("DELETE FROM events");
/* Created in the WRONG order on purpose: if the tie-break is missing, the
 * evening event comes first and this section fails. */
/* A date always ahead of today: the landing page's day list leaves out days
 * that have gone by, so a fixed date (this was 2026-12-05) made the last check
 * here fail once that day had passed. */
$esSameDay = date('Y-m-d', time() + 30 * 86400);
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('EsEvening',1,'estok1')");
$esEve = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,1,?,'18:00','23:00')", [$esEve, $esSameDay]);
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('EsAfternoon',1,'estok2')");
$esAft = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,1,?,'13:00','17:00')", [$esAft, $esSameDay]);

$esNames = array_column(events_active(), 'name');
ok($esNames === ['EsAfternoon', 'EsEvening'], 'the afternoon one comes first');
/* And the tabs on the front page follow the same order. */
tg_set_opt('public_archives', '1'); tg_set_opt('home_event_list', '0');
options_load();
/* Scoped to the tab bar. A page-wide comparison would be measuring the wrong
 * thing: the ACTIVE event's name also appears in the heading and the title, so
 * whichever event happens to be open would look "first" wherever it sat in the
 * tabs. */
$esTabs = tg_get(0, 'index.php', []);
$esTabOrder = [];
if (preg_match('#<nav class="day-tabs event-tabs".*?</nav>#s', $esTabs, $esNav)) {
    preg_match_all('/event-tab-name">([^<]+)</', $esNav[0], $esFound);
    $esTabOrder = $esFound[1];
}
ok($esTabOrder === ['EsAfternoon', 'EsEvening'], 'and so do the event tabs');

section('and so is the landing page, in day mode');
tg_set_opt('home_event_list', '1');
tg_set_opt('event_list_by_day', '1');
options_load();
$esDayList = tg_get(0, 'index.php', []);
ok(strpos($esDayList, 'EsAfternoon') < strpos($esDayList, 'EsEvening'),
   'the earlier start is listed first');
tg_set_opt('event_list_by_day', '0');
options_load();

section('the archive list keeps its own direction');
/* Newest first there, so within one date the LATEST start leads — the same
 * tie-break, reversed with the rest of the list. */
tg_set_opt('archive_views', 'both');
options_load();
$esArch = tg_get(0, 'archive.php', []);
ok(strpos($esArch, 'EsEvening') < strpos($esArch, 'EsAfternoon'),
   'newest first means the evening one leads');

section('two days on one date are ordered by start time too');
/* Rarer, but it happens: a morning and an evening session entered as separate
 * days of the same event. */
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('EsTwoDay',2,'estok3')");
$esTwo = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,1,?,'19:00','23:00')", [$esTwo, date('Y-m-d', time() + 30 * 86400)]);
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,2,?,'09:00','13:00')", [$esTwo, date('Y-m-d', time() + 30 * 86400)]);
$esTimes = array_column(event_days($esTwo), 'start_time');
ok($esTimes === ['09:00', '19:00'], 'the morning session comes first');

section('an event with no days at all still lists');
/* The tie-break is a subselect that returns NULL for an event with no days —
 * it must sort those to the end rather than dropping them, or a half-created
 * event would vanish from the admin's own list. */
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('EsNoDays',1,'estok4')");
ok(in_array('EsNoDays', array_column(events_active(), 'name'), true),
   'an event without dates is still there');

tg_result();
