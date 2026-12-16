<?php
/* "Back" / "Cancel" while choosing a game for a poll must return to the poll —
 * the new-poll form for a draft, the poll's edit page for an existing one —
 * not to the home page (Back) or to a brand-new poll (Cancel). */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('E',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,'2026-11-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Admin',$adminId,'15:00',0,0)");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight) VALUES ($pollId,'Alfa',3,4,60,2)");

tg_set_opt('allow_polls', '1');
tg_set_opt('antibot_delay_form', '0');
tg_set_opt('antibot_delay_click', '0');

/** href of the gate's Back link (the plain .btn link after the form). */
function pb_back($html) {
    return preg_match('#<p><a class="btn" href="([^"]*)">[^<]*</a></p>\s*</div>#', $html, $m) ? html_entity_decode($m[1]) : null;
}
/** href of the candidate form's Cancel link. */
function pb_cancel($html) {
    return preg_match('#<a class="btn" href="([^"]*)">' . preg_quote(t_pl('cancel'), '#') . '</a>#u', $html, $m) ? html_entity_decode($m[1]) : null;
}
function t_pl($k) { static $pl; $pl = $pl ?? require TG_APP_ROOT . '/languages/pl.php'; return $pl[$k]; }

section('a poll being created: Back returns to the new-poll form');
$sid = 'pb' . $GLOBALS['tg_nonce'] . 'draft';
$form = tg_get($adminId, 'add_poll.php', ['table' => $tableId], $sid);
ok(strpos($form, 'add_poll.php') !== false, 'fixture: the new-poll form opens');
$gate = tg_get($adminId, 'add_poll_game.php', ['table' => $tableId], $sid);
ok(strpos($gate, 'id="gate-form"') !== false, 'fixture: "add a game to this poll" opens the game chooser');
ok(pb_back($gate) === 'add_poll.php?table=' . $tableId, 'Back goes to the new-poll form (' . pb_back($gate) . ')');
$cand = tg_page($adminId, 'add_poll_game.php', [], ['go' => 'manual', 'name' => 'Ręczna'], $sid);
ok(pb_cancel($cand) === 'add_poll.php?table=' . $tableId, 'and so does Cancel on the game form (' . pb_cancel($cand) . ')');
$again = tg_get($adminId, 'add_poll.php', ['table' => $tableId], $sid);
ok(strpos($again, 'add_poll.php') !== false && strpos($again, 'msg-error') === false, 'following it lands back on the poll form');

section('an existing poll: Back and Cancel return to that poll');
$sid2 = 'pb' . $GLOBALS['tg_nonce'] . 'live';
$gate = tg_get($adminId, 'add_poll_game.php', ['poll' => $pollId], $sid2);
ok(strpos($gate, 'id="gate-form"') !== false, 'fixture: the game chooser opens for the existing poll');
ok(pb_back($gate) === 'edit_poll.php?poll=' . $pollId, 'Back goes to the poll\'s edit page (' . pb_back($gate) . ')');
$cand = tg_page($adminId, 'add_poll_game.php', [], ['go' => 'manual', 'name' => 'Ręczna'], $sid2);
ok(pb_cancel($cand) === 'edit_poll.php?poll=' . $pollId,
   'Cancel on the game form returns to the poll too — not to a new poll on the table (' . pb_cancel($cand) . ')');

section('picking from your own library: Cancel still returns to the poll');
tg_set_opt('club_library', '1');
db_run("INSERT INTO library_games (user_id,name,is_active) VALUES ($adminId,'Azul',1)");
$libId = (int)db()->lastInsertId();
$sid3 = 'pb' . $GLOBALS['tg_nonce'] . 'lib';
tg_get($adminId, 'add_poll_game.php', ['poll' => $pollId], $sid3);
$cand = tg_get($adminId, 'add_poll_game.php', ['mine' => $libId], $sid3);
ok(strpos($cand, 'value="Azul"') !== false, 'fixture: the library game opens in the game form');
ok(pb_cancel($cand) === 'edit_poll.php?poll=' . $pollId, 'Cancel returns to the existing poll (' . pb_cancel($cand) . ')');
$sid4 = 'pb' . $GLOBALS['tg_nonce'] . 'libdraft';
tg_get($adminId, 'add_poll.php', ['table' => $tableId], $sid4);
tg_get($adminId, 'add_poll_game.php', ['table' => $tableId], $sid4);
$cand = tg_get($adminId, 'add_poll_game.php', ['mine' => $libId], $sid4);
ok(pb_cancel($cand) === 'add_poll.php?table=' . $tableId, 'and to the new-poll form for a draft (' . pb_cancel($cand) . ')');

section('an ordinary game is unchanged');
$gate = tg_get($adminId, 'add_game.php', ['table' => $tableId]);
ok(pb_back($gate) === 'index.php', 'Back from adding a game still goes to the home page');

tg_result();
