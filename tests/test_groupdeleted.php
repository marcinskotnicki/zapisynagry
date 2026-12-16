<?php
/* "Group deleted games below the tables" (appearance option, off by default).
 *
 *   1. Off: soft-deleted games stay at their own tables, as before.
 *   2. On: they leave their tables and are listed together in one "Usunięte
 *      gry" block below all the tables — display only, no table row — each
 *      noting the table it came from, in table order; a table left with only
 *      deleted games reads as empty; the block has no number, rename or "add
 *      a game"; with nothing deleted there is no block.
 *   3. Both ways of showing a deleted game work inside the block (name only;
 *      full card with "bring back"), and polls are not touched.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Wieczór',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,?,'10:00','23:00')", [date('Y-m-d', time() + 3 * 86400)]);
$dayId = (int)db()->lastInsertId();
$tables = [];
for ($i = 1; $i <= 3; $i++) {
    db_run("INSERT INTO game_tables (event_id,day_id,table_number,table_name) VALUES (?,?,?,?)", [$eventId, $dayId, $i, $i === 2 ? 'Duży stół' : null]);
    $tables[$i] = (int)db()->lastInsertId();
}
$gid = [];
foreach ([[1, 'GdAzul', '16:00', 0], [1, 'GdRoot', '18:00', 1], [2, 'GdBrass', '17:00', 1], [3, 'GdCascadia', '19:00', 0], [3, 'GdWingspan', '20:00', 1]] as [$tn, $n, $st, $del]) {
    db_run("INSERT INTO games (table_id,event_id,day_id,name,start_time,max_players,length_minutes,weight,is_archived,brings_name) VALUES (?,?,?,?,?,4,60,2,?,'Ala')",
           [$tables[$tn], $eventId, $dayId, $n, $st, $del]);
    $gid[$n] = (int)db()->lastInsertId();
}
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time) VALUES (?,?,?,'Ala','21:00')", [$tables[2], $eventId, $dayId]);
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players) VALUES (?,'GdPollGame',3,4)", [$pollId]);
tg_set_opt('allow_polls', '1');

/** The page split into its table blocks: [title => html]. */
function gd_blocks($uid = 0) {
    $html = tg_get($uid, 'index.php', ['day' => 1]);
    preg_match_all('#<section class="table-block[^"]*" id="(table-[^"]+)">(.*?)</section>#s', $html, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $b) $out[$b[1]] = $b[2];
    return $out;
}

section('the option');
ok(opt_bool('group_deleted_games') === false, 'off by default');
$opts = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($opts, 'name="group_deleted_games"') !== false && strpos($opts, 'Grupuj usunięte gry pod stołami') !== false,
   'on the options page, with its label');

section('off: deleted games stay at their tables');
$b = gd_blocks();
ok(!isset($b['table-deleted']), 'no deleted-games block');
ok(strpos($b['table-' . $tables[1]], 'GdRoot') !== false && strpos($b['table-' . $tables[3]], 'GdWingspan') !== false,
   'each deleted game at its own table');

section('on: together, below the tables');
tg_set_opt('group_deleted_games', '1');
$b = gd_blocks();
ok(array_key_last($b) === 'table-deleted', 'a "deleted games" block, after every table');
ok(strpos($b['table-deleted'], '<h2 class="table-title">Usunięte gry</h2>') !== false, 'titled "Usunięte gry"');
$blk = $b['table-deleted'];
ok(strpos($blk, 'GdRoot') !== false && strpos($blk, 'GdBrass') !== false && strpos($blk, 'GdWingspan') !== false,
   'holding all three deleted games');
ok(strpos($blk, 'GdRoot') < strpos($blk, 'GdBrass') && strpos($blk, 'GdBrass') < strpos($blk, 'GdWingspan'), 'in table order');
ok(strpos($blk, 'GdAzul') === false && strpos($blk, 'GdCascadia') === false && strpos($blk, 'GdPollGame') === false,
   'and nothing that is not deleted — no live game, no poll');
foreach ($tables as $n => $tid) {
    ok(strpos($b['table-' . $tid], 'GdRoot') === false && strpos($b['table-' . $tid], 'GdBrass') === false
       && strpos($b['table-' . $tid], 'GdWingspan') === false, "table $n no longer lists them");
}
ok(strpos($b['table-' . $tables[1]], 'GdAzul') !== false && strpos($b['table-' . $tables[2]], 'GdPollGame') !== false,
   'live games and polls stay where they are');
ok(substr_count($blk, 'class="deleted-game-origin muted">Stół #') === 3, 'each says the table it came from');
ok(strpos($blk, '>Stół #2<') !== false, '(by number — table names are off)');
tg_set_opt('table_names_mode', 'admin');
ok(strpos(gd_blocks()['table-deleted'], '>Stół #2 — Duży stół<') !== false, 'and with its name when table names are on');
tg_set_opt('table_names_mode', 'off');
ok(strpos($blk, 'add_game.php') === false && strpos($blk, 'rename_table') === false && strpos($blk, 'delete_table') === false,
   'it is not a table: no "add a game", rename or delete');

tg_set_opt('deleted_games_display', 'full');
$blk = gd_blocks($adminId)['table-deleted'];
ok(substr_count($blk, 'class="game-deleted"') === 3 && substr_count($blk, 'bring_back.php?game=') === 3,
   'full cards: each with its "deleted" note and "bring back" (as at a table)');
ok(strpos($blk, 'delete_game.php?game=' . $gid['GdBrass']) !== false, 'and the admin\'s "delete for good"');
tg_set_opt('deleted_games_display', 'name');

db_run('UPDATE games SET is_archived = 0');
ok(!isset(gd_blocks()['table-deleted']), 'nothing deleted: no block at all');

section('wording');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_group_deleted_games', 'opt_group_deleted_games_note', 'deleted_games_table'] as $k) {
    ok(isset($pl[$k], $en[$k]) && $pl[$k] !== $en[$k], "$k in pl and en");
}

tg_result();
