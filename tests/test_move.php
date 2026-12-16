<?php
/* Moving a game or poll to another table.
 *
 * Deliberately plain — a dropdown and a confirm button — because clubs report
 * needing it a handful of times a year. The interesting parts are the guards,
 * not the UI: it is an admin action that rewrites a row's parent, so "who may"
 * and "which targets are legal" both have to hold server-side.
 */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('usr@t.pl','x','Ula',0)");
$userId = (int)db()->lastInsertId();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Con',2,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$day1 = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,2,'2026-08-21','10:00','22:00')");
$day2 = (int)db()->lastInsertId();

db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$day1,1)");
$tableA = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number,table_name) VALUES ($eventId,$day1,2,'Kacik RPG')");
$tableB = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$day2,9)");
$tableOtherDay = (int)db()->lastInsertId();

db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($tableA,$eventId,$day1,'Tzolkin',4,'16:00',120,0,3)");
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($tableA,$eventId,$day1,'Ala',$adminId,'19:00',0,1)");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($pollId,'Alfa',3,4,90,2)");
tg_set_opt('allow_polls', '1');
options_load();

section('the button is admin-only');
foreach ([[0, 'a guest'], [$userId, 'a plain member']] as $case) {
    ok(strpos(tg_get($case[0], 'index.php', ['day' => 1]), 'move_item.php') === false,
       $case[1] . ' is not offered the move button');
}
ok(strpos(tg_get($adminId, 'index.php', ['day' => 1]), 'move_item.php?game=') !== false,
   'an admin is');
ok(strpos(tg_get($adminId, 'index.php', ['day' => 1]), 'move_item.php?poll=') !== false,
   'on polls as well as games');

section('the dropdown offers same-day tables only');
$form = tg_get($adminId, 'move_item.php', ['game' => $gameId]);
preg_match_all('/<option value="(\d+)"/', $form, $om);
ok(in_array((string)$tableB, $om[1], true), 'another table on the same day is offered');
/* A table belongs to a day, so moving across days would leave the row pointing
 * at a table from a different date while its own day_id said otherwise. */
ok(!in_array((string)$tableOtherDay, $om[1], true), "another DAY's table is not");
ok(!in_array((string)$tableA, $om[1], true), 'nor the table it is already on');
/* The optional table name is shown: "Table 2" alone is hard to pick out. */
ok(strpos($form, 'Kacik RPG') !== false, 'a named table shows its name in the list');

section('moving a game');
tg_page($adminId, 'move_item.php', [], ['game' => $gameId, 'choice' => 'move', 'table' => $tableB]);
ok((int)db_val("SELECT table_id FROM games WHERE id = $gameId") === $tableB, 'the game lands on the new table');
/* Same-day-only is what keeps this true without the caller managing two
 * columns by hand. */
ok((int)db_val("SELECT day_id FROM games WHERE id = $gameId") === $day1, 'and its day is untouched');
ok((int)db_val("SELECT event_id FROM games WHERE id = $gameId") === $eventId, 'as is its event');

section('moving a poll');
tg_page($adminId, 'move_item.php', [], ['poll' => $pollId, 'choice' => 'move', 'table' => $tableB]);
ok((int)db_val("SELECT table_id FROM polls WHERE id = $pollId") === $tableB, 'the poll moves too');
ok((int)db_val("SELECT COUNT(*) FROM poll_games WHERE poll_id = $pollId") === 1,
   'and keeps its candidates — the move touches only the parent table');

section('the guards hold server-side, not just in the UI');
/* Hiding a button is a courtesy; the endpoint is what actually enforces this. */
$was = (int)db_val("SELECT table_id FROM games WHERE id = $gameId");
tg_page($userId, 'move_item.php', [], ['game' => $gameId, 'choice' => 'move', 'table' => $tableA]);
ok((int)db_val("SELECT table_id FROM games WHERE id = $gameId") === $was,
   'a non-admin posting the form directly moves nothing');
tg_page(0, 'move_item.php', [], ['game' => $gameId, 'choice' => 'move', 'table' => $tableA]);
ok((int)db_val("SELECT table_id FROM games WHERE id = $gameId") === $was, 'nor does a guest');

/* The posted target is re-validated against the SAME query that built the
 * dropdown, so a hand-crafted id cannot reach another day or another event. */
tg_page($adminId, 'move_item.php', [], ['game' => $gameId, 'choice' => 'move', 'table' => $tableOtherDay]);
ok((int)db_val("SELECT table_id FROM games WHERE id = $gameId") === $was,
   "a table from another day is refused even when posted directly");
tg_page($adminId, 'move_item.php', [], ['game' => $gameId, 'choice' => 'move', 'table' => 999999]);
ok((int)db_val("SELECT table_id FROM games WHERE id = $gameId") === $was, 'as is a table that does not exist');
tg_page($adminId, 'move_item.php', [], ['game' => $gameId, 'choice' => 'move', 'table' => 0]);
ok((int)db_val("SELECT table_id FROM games WHERE id = $gameId") === $was, 'and a missing choice');

section('cancelling changes nothing');
tg_page($adminId, 'move_item.php', [], ['game' => $gameId, 'choice' => 'back', 'table' => $tableA]);
ok((int)db_val("SELECT table_id FROM games WHERE id = $gameId") === $was,
   '"back" returns without moving, even with a valid table posted');

section('an archived event cannot be reorganised');
db_run("UPDATE events SET is_archived = 1 WHERE id = $eventId");
tg_page($adminId, 'move_item.php', [], ['game' => $gameId, 'choice' => 'move', 'table' => $tableA]);
ok((int)db_val("SELECT table_id FROM games WHERE id = $gameId") === $was,
   'moving is refused on an archived event, like every other edit');
db_run("UPDATE events SET is_archived = 0 WHERE id = $eventId");

section('nothing to move to');
/* An empty dropdown with a live button would be a control that cannot work.
 *
 * Move the game and poll OFF tableB before deleting it: game_tables cascades
 * to games and polls, so deleting the table they are sitting on destroys them
 * along with it. (It did, and took the rest of this suite's fixture with it.) */
db_run("UPDATE games SET table_id = $tableA WHERE id = $gameId");
db_run("UPDATE polls SET table_id = $tableA WHERE id = $pollId");
db_run("DELETE FROM game_tables WHERE id IN ($tableB, $tableOtherDay)");
$lonely = tg_get($adminId, 'move_item.php', ['game' => $gameId]);
ok(strpos($lonely, t('move_no_tables')) !== false, 'it says so plainly');
ok(strpos($lonely, 'value="move"') === false, 'and offers no submit button at all');

section('the move is audited');
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$day1,5)");
$tableC = (int)db()->lastInsertId();
$before = (int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'game_move'");
tg_page($adminId, 'move_item.php', [], ['game' => $gameId, 'choice' => 'move', 'table' => $tableC]);
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'game_move'") === $before + 1,
   'a move leaves an audit entry — it rewrites data an admin may need to explain');

section('the card really renders under its new table afterwards');
$page = tg_get($adminId, 'index.php', ['day' => 1]);
$tablePos = strpos($page, 'table-' . $tableC);
$gamePos  = strpos($page, 'Tzolkin');
ok($tablePos !== false && $gamePos > $tablePos, 'the game now appears beneath the destination table');
ok(strpos($page, '</html>') !== false, 'and the page renders cleanly');

section('every theme offers the button — no fork left behind');
/* Eight game_card forks and three poll_card forks. A control that only lands in
 * light's copy is exactly the drift this project has shipped twice before. */
$missingGame = [];
$missingPoll = [];
foreach (glob(TG_APP_ROOT . '/templates/*/game_card.php') as $f) {
    if (strpos(file_get_contents($f), 'move_item.php?game=') === false) {
        $missingGame[] = basename(dirname($f));
    }
}
foreach (glob(TG_APP_ROOT . '/templates/*/poll_card.php') as $f) {
    if (strpos(file_get_contents($f), 'move_item.php?poll=') === false) {
        $missingPoll[] = basename(dirname($f));
    }
}
ok(count($missingGame) === 0, 'every game card has it (' . implode(' ', $missingGame) . ')');
ok(count($missingPoll) === 0, 'every poll card has it (' . implode(' ', $missingPoll) . ')');
/* Guarded by is_admin() in the markup too, so the button is not merely styled
 * away for other visitors. */
foreach (glob(TG_APP_ROOT . '/templates/*/game_card.php') as $f) {
    $src = file_get_contents($f);
    $pos = strpos($src, 'move_item.php?game=');
    $before = substr($src, max(0, $pos - 400), min($pos, 400));
    if (strpos($before, 'is_admin()') === false) $missingGame[] = basename(dirname($f)) . ':unguarded';
}
ok(count($missingGame) === 0, 'and each is wrapped in an is_admin() check');

section('it renders in every theme');
$broken = [];
foreach (['light', 'dark', 'classic', 'corkboard', 'elvish', 'space',
          'steampunk', 'imperial', 'schematic', 'schematic-compact'] as $theme) {
    tg_set_opt('default_template', $theme);
    $html = tg_get($adminId, 'move_item.php', ['game' => $gameId]);
    if (strpos($html, '</html>') === false) $broken[] = $theme;
}
ok(count($broken) === 0, 'the confirm screen renders in all ten themes (' . implode(' ', $broken) . ')');
tg_set_opt('default_template', 'light');

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['move_title', 'move_btn', 'move_target', 'move_confirm',
          'move_no_tables', 'move_invalid'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

tg_result();
