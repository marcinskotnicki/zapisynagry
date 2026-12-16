<?php
/* Deleting a table that has nothing on it.
 *
 * A tidiness feature, but a destructive one, so the interesting part is what it
 * REFUSES: anything with a game or a poll on it, and — the case that is easy to
 * miss — anything holding a soft-deleted game. Deleting a table cascades, so
 * that history would go with it, and the rendered card list hides those games,
 * which is exactly why emptiness is counted from the database instead.
 */
require __DIR__ . '/harness.php';
require_once TG_APP_ROOT . '/inc/events.php';
tg_setup();

tg_set_opt('default_language', 'en');
options_load();

db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('TdEvent',1,'tdtok')");
$tdEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($tdEvent,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
$tdDay = (int)db()->lastInsertId();

db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('td@t.pl','x','TdAdmin',1)");
$tdAdmin = (int)db()->lastInsertId();
db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('tdu@t.pl','x','TdMember')");
$tdMember = (int)db()->lastInsertId();

$tdMakeTable = function ($n) use ($tdEvent, $tdDay) {
    db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($tdEvent,$tdDay,$n)");
    return (int)db()->lastInsertId();
};
$tdEmpty   = $tdMakeTable(1);
$tdWithGame = $tdMakeTable(2);
$tdWithDeleted = $tdMakeTable(3);
$tdWithPoll = $tdMakeTable(4);

db_run("INSERT INTO games (table_id, event_id, day_id, name, max_players, start_time, weight, length_minutes)
        VALUES ($tdWithGame,$tdEvent,$tdDay,'TdGame',4,'17:00',3,90)");
db_run("INSERT INTO games (table_id, event_id, day_id, name, max_players, start_time, weight, length_minutes, is_archived)
        VALUES ($tdWithDeleted,$tdEvent,$tdDay,'TdDeletedGame',4,'18:00',3,90,1)");
db_run("INSERT INTO polls (table_id, event_id, day_id, start_time, proposer_name)
        VALUES ($tdWithPoll,$tdEvent,$tdDay,'19:00','TdProposer')");

section('what counts as empty');
ok(table_is_empty($tdEmpty) === true, 'a table with nothing on it is empty');
ok(table_is_empty($tdWithGame) === false, 'one with a game is not');
ok(table_is_empty($tdWithPoll) === false, 'nor one with a poll');
/* THE ONE THAT MATTERS. A soft-deleted game is hidden from the card list, so
 * anything reading the rendered items would call this table empty — and
 * deleting it cascades, taking the game with it. */
ok(table_is_empty($tdWithDeleted) === false, 'nor one holding a game that was deleted');
ok(table_is_empty(0) === false, 'and a nonexistent table is not "empty" either');

section('who sees the button');
$tdAdminView = tg_get($tdAdmin, 'index.php', []);
/* Exactly one: the empty table. Three others exist and must not offer it. */
ok(substr_count($tdAdminView, 'value="delete_table"') === 1, 'an admin sees it on the empty table only');
ok(strpos($tdAdminView, 'name="table_id" value="' . $tdEmpty . '"') !== false, 'and it points at that table');
ok(substr_count(tg_get($tdMember, 'index.php', []), 'value="delete_table"') === 0, 'a member sees none');
ok(substr_count(tg_get(0, 'index.php', []), 'value="delete_table"') === 0, 'nor does a guest');

section('the button is a courtesy; the check is the control');
/* Every refusal below is tested by POSTING, not by looking at the page: a
 * hidden button stops nobody who can type a request. */
tg_page($tdMember, 'index.php', [], ['action' => 'delete_table', 'table_id' => $tdEmpty]);
ok((int)db_val('SELECT COUNT(*) FROM game_tables WHERE id = ?', [$tdEmpty]) === 1,
   'a member posting the action deletes nothing');
tg_page(0, 'index.php', [], ['action' => 'delete_table', 'table_id' => $tdEmpty]);
ok((int)db_val('SELECT COUNT(*) FROM game_tables WHERE id = ?', [$tdEmpty]) === 1, 'nor does a guest');

tg_page($tdAdmin, 'index.php', [], ['action' => 'delete_table', 'table_id' => $tdWithGame]);
ok((int)db_val('SELECT COUNT(*) FROM game_tables WHERE id = ?', [$tdWithGame]) === 1,
   'an admin cannot delete a table with a game on it');
tg_page($tdAdmin, 'index.php', [], ['action' => 'delete_table', 'table_id' => $tdWithPoll]);
ok((int)db_val('SELECT COUNT(*) FROM game_tables WHERE id = ?', [$tdWithPoll]) === 1, 'nor one with a poll');

tg_page($tdAdmin, 'index.php', [], ['action' => 'delete_table', 'table_id' => $tdWithDeleted]);
ok((int)db_val('SELECT COUNT(*) FROM game_tables WHERE id = ?', [$tdWithDeleted]) === 1,
   'nor one holding a deleted game');
ok((int)db_val('SELECT COUNT(*) FROM games WHERE table_id = ?', [$tdWithDeleted]) === 1,
   'so that game survives, rather than being cascaded away');

section('and it does work');
tg_page($tdAdmin, 'index.php', [], ['action' => 'delete_table', 'table_id' => $tdEmpty]);
ok((int)db_val('SELECT COUNT(*) FROM game_tables WHERE id = ?', [$tdEmpty]) === 0, 'an admin can remove the empty table');
/* The other tables are untouched — a delete keyed on the wrong id would take
 * one of them instead. */
ok((int)db_val('SELECT COUNT(*) FROM game_tables WHERE day_id = ?', [$tdDay]) === 3,
   'leaving the other three alone');

/* A table on ANOTHER day, or an id that never existed, is refused rather than
 * reaching across the event. */
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($tdEvent,2,'" . date('Y-m-d', strtotime('+3 days')) . "','16:00','23:00')");
$tdOtherDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($tdEvent,$tdOtherDay,9)");
$tdOther = (int)db()->lastInsertId();
tg_page($tdAdmin, 'index.php', ['day' => 1], ['action' => 'delete_table', 'table_id' => $tdOther]);
ok((int)db_val('SELECT COUNT(*) FROM game_tables WHERE id = ?', [$tdOther]) === 1,
   'a table belonging to another day is out of reach');

section('it is logged, like the other table actions');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'table_delete'") >= 1,
   'deleting a table leaves a log entry');

tg_result();
