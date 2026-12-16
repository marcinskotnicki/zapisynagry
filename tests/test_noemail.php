<?php
/* noemail_edit_mode: who may edit/delete guest entries left WITHOUT an email.
 *   'everyone' (default) — the original behaviour: nothing to verify, so anyone.
 *   'admins'             — only admins. Meant for e.g. primary-school events.
 * Entries with an email, or tied to an account, must be untouched by it. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('bob@t.pl','x','Bob',0)");
$bobId = (int)db()->lastInsertId();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Szkoła',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();

tg_set_opt('antibot_delay_click', '0');
tg_set_opt('antibot_delay_form', '0');
tg_set_opt('game_deletion', 'hard');
tg_set_opt('verification_method', 'email_match');

$mkGame = function ($email = null, $ownerId = null) use ($tableId, $eventId, $dayId) {
    db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,
            length_minutes,explain_rules,weight,brings_name,brings_email,added_by_user_id)
            VALUES ($tableId,$eventId,$dayId,'Gra',4,'16:00',120,0,3,'Ala',?,?)", [$email, $ownerId]);
    return (int)db()->lastInsertId();
};
$mkPlayer = function ($gameId, $email = null, $userId = null) {
    db_run("INSERT INTO players (game_id,name,email,user_id) VALUES (?,'Ola',?,?)", [$gameId, $email, $userId]);
    return (int)db()->lastInsertId();
};
$mkPoll = function ($email = null, $ownerId = null) use ($tableId, $eventId, $dayId) {
    db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,proposer_email,start_time,explain_rules,add_self)
            VALUES (?,?,?,'Ala',?,?,'12:00',0,0)", [$tableId, $eventId, $dayId, $ownerId, $email]);
    $id = (int)db()->lastInsertId();
    db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
            VALUES (?,'Alfa',3,4,90,2)", [$id]);
    return $id;
};
$gameExists   = function ($id) { return (int)db_val('SELECT COUNT(*) FROM games WHERE id = ?', [$id]) === 1; };
$playerExists = function ($id) { return (int)db_val('SELECT COUNT(*) FROM players WHERE id = ?', [$id]) === 1; };
$pollExists   = function ($id) { return (int)db_val('SELECT COUNT(*) FROM polls WHERE id = ?', [$id]) === 1; };

section('the option exists, defaults to the old behaviour, and is on the admin form');
$fresh = new PDO('sqlite::memory:');
$fresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($fresh->query("SELECT value FROM options WHERE key='noemail_edit_mode'")->fetchColumn() === 'everyone',
   'a fresh install seeds noemail_edit_mode = everyone');
$adminPage = tg_get($adminId, 'admin.php', ['tab' => 'options']);
$posVerify = strpos($adminPage, 'name="verification_method"');
$posNoEmail = strpos($adminPage, 'name="noemail_edit_mode"');
ok($posVerify !== false && $posNoEmail !== false && $posNoEmail > $posVerify,
   'the dropdown renders, below the verification-method dropdown');
ok(strpos($adminPage, 'value="admins"') !== false && strpos($adminPage, 'value="everyone"') !== false,
   'with both choices');

section("default 'everyone': an email-less guest game is free for anyone, as before");
$g1 = $mkGame();
$p1 = $mkPlayer($g1);
$front = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($front, 'delete_game.php?game=' . $g1) !== false, 'a guest sees the delete button');
ok(strpos($front, 'delete_player.php?player=' . $p1) !== false, 'and the resign button');
tg_page(0, 'delete_player.php', ['player' => $p1], ['player' => $p1]);
ok(!$playerExists($p1), 'a guest can remove an email-less sign-up');
tg_page(0, 'delete_game.php', ['game' => $g1], ['game' => $g1, 'choice' => 'everything']);
ok(!$gameExists($g1), 'and delete an email-less game');

section("'admins': guests and other users lose the buttons for email-less entries");
tg_set_opt('noemail_edit_mode', 'admins');
$g2 = $mkGame();
$p2 = $mkPlayer($g2);
$pl2 = $mkPoll();
foreach ([[0, 'a guest'], [$bobId, 'a logged-in user']] as [$uid, $who]) {
    $front = tg_get($uid, 'index.php', ['day' => 1]);
    ok(strpos($front, 'delete_game.php?game=' . $g2) === false, "$who sees no delete button on the game");
    ok(strpos($front, 'edit_game.php?game=' . $g2) === false, "$who sees no edit button on the game");
    ok(strpos($front, 'delete_player.php?player=' . $p2) === false, "$who sees no resign button on the sign-up");
    ok(strpos($front, 'delete_poll.php?poll=' . $pl2) === false, "$who sees no delete button on the poll");
}
$front = tg_get($adminId, 'index.php', ['day' => 1]);
ok(strpos($front, 'delete_game.php?game=' . $g2) !== false, 'an admin still sees the game buttons');
ok(strpos($front, 'delete_player.php?player=' . $p2) !== false, 'and the resign button');
ok(strpos($front, 'delete_poll.php?poll=' . $pl2) !== false, 'and the poll buttons');

section("'admins': the controllers refuse too, not just the cards");
tg_page(0, 'delete_player.php', ['player' => $p2], ['player' => $p2]);
ok($playerExists($p2), 'a guest POST cannot remove the sign-up');
tg_page($bobId, 'delete_player.php', ['player' => $p2], ['player' => $p2]);
ok($playerExists($p2), 'nor can a logged-in non-admin');
tg_page(0, 'delete_game.php', ['game' => $g2], ['game' => $g2, 'choice' => 'everything']);
ok($gameExists($g2), 'a guest POST cannot delete the game');
tg_page(0, 'edit_game.php', ['game' => $g2], ['game' => $g2, 'name' => 'Psikus', 'max_players' => 4]);
ok(db_val('SELECT name FROM games WHERE id = ?', [$g2]) === 'Gra', 'nor edit it');
$editPage = tg_get(0, 'edit_game.php', ['game' => $g2]);
ok(strpos($editPage, 'name="name"') === false, 'the edit form is not even rendered for a guest');
tg_page(0, 'delete_poll.php', ['poll' => $pl2], ['poll' => $pl2, 'choice' => 'everything']);
ok($pollExists($pl2), 'a guest POST cannot delete the poll');
tg_page(0, 'edit_poll.php', ['poll' => $pl2], ['poll' => $pl2, 'action' => 'save', 'start_time' => '12:00', 'name' => 'Psikus']);
ok(db_val('SELECT proposer_name FROM polls WHERE id = ?', [$pl2]) === 'Ala', 'nor edit it');

section("'admins': an admin still can");
tg_page($adminId, 'delete_player.php', ['player' => $p2], ['player' => $p2]);
ok(!$playerExists($p2), 'the admin removes the sign-up');
tg_page($adminId, 'delete_poll.php', ['poll' => $pl2], ['poll' => $pl2, 'choice' => 'everything']);
ok(!$pollExists($pl2), 'and deletes the poll');
tg_page($adminId, 'delete_game.php', ['game' => $g2], ['game' => $g2, 'choice' => 'everything']);
ok(!$gameExists($g2), 'and deletes the game');

section("'admins': entries WITH an email keep the chosen verification method");
$g3 = $mkGame('ala@guest.pl');
$p3 = $mkPlayer($g3, 'ola@guest.pl');
$front = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($front, 'delete_game.php?game=' . $g3) !== false, 'a guest still sees the buttons on a game with an email');
ok(strpos($front, 'delete_player.php?player=' . $p3) !== false, 'and on a sign-up with an email');
tg_page(0, 'delete_player.php', ['player' => $p3], ['player' => $p3, 'vemail' => 'wrong@guest.pl']);
ok($playerExists($p3), 'a wrong email is still refused');
tg_page(0, 'delete_player.php', ['player' => $p3], ['player' => $p3, 'vemail' => 'ola@guest.pl']);
ok(!$playerExists($p3), 'the matching email still goes through');
tg_page(0, 'delete_game.php', ['game' => $g3], ['game' => $g3, 'choice' => 'everything', 'vemail' => 'ala@guest.pl']);
ok(!$gameExists($g3), 'and the game owner can still delete with their email');

section("'admins': entries tied to an account are unaffected");
$g4 = $mkGame(null, $alaId);
$p4 = $mkPlayer($g4, null, $alaId);
$front = tg_get($alaId, 'index.php', ['day' => 1]);
ok(strpos($front, 'delete_game.php?game=' . $g4) !== false, 'the logged-in owner sees their buttons (game has no email)');
ok(strpos($front, 'delete_player.php?player=' . $p4) !== false, 'and on their own sign-up');
tg_page($alaId, 'delete_player.php', ['player' => $p4], ['player' => $p4]);
ok(!$playerExists($p4), 'the owner can resign');
tg_page($alaId, 'delete_game.php', ['game' => $g4], ['game' => $g4, 'choice' => 'everything']);
ok(!$gameExists($g4), 'and delete their game');

section("under verification 'none' the option is ignored entirely");
tg_set_opt('verification_method', 'none');
$g5 = $mkGame();
$p5 = $mkPlayer($g5);
$g6 = $mkGame('x@guest.pl');
$pl5 = $mkPoll();
$front = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($front, 'delete_game.php?game=' . $g5) !== false, 'a guest sees the buttons on an email-less game again');
ok(strpos($front, 'delete_player.php?player=' . $p5) !== false, 'and on an email-less sign-up');
ok(strpos($front, 'delete_poll.php?poll=' . $pl5) !== false, 'and on an email-less poll');
tg_page(0, 'delete_player.php', ['player' => $p5], ['player' => $p5]);
ok(!$playerExists($p5), 'a guest can remove the email-less sign-up');
tg_page(0, 'delete_game.php', ['game' => $g5], ['game' => $g5, 'choice' => 'everything']);
ok(!$gameExists($g5), 'and delete the email-less game');
tg_page(0, 'delete_game.php', ['game' => $g6], ['game' => $g6, 'choice' => 'everything']);
ok(!$gameExists($g6), 'exactly like a game with an email');
tg_page(0, 'delete_poll.php', ['poll' => $pl5], ['poll' => $pl5, 'choice' => 'everything']);
ok(!$pollExists($pl5), 'and the email-less poll');
ok(tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/polls.php', true) . '; var_export(poll_optin_relevant(null));') === 'false',
   'the poll "let others add" opt-in is hidden again, as before under "none"');

section('switching back to a real method re-applies it');
tg_set_opt('verification_method', 'email_match');
$g7 = $mkGame();
tg_page(0, 'delete_game.php', ['game' => $g7], ['game' => $g7, 'choice' => 'everything']);
ok($gameExists($g7), "with 'admins' and a real method the email-less game is locked again");
tg_set_opt('noemail_edit_mode', 'everyone');
tg_page(0, 'delete_game.php', ['game' => $g7], ['game' => $g7, 'choice' => 'everything']);
ok(!$gameExists($g7), "under 'everyone' a guest can delete it again");

section('invalid values are rejected by the options form');
$san = 'require_once TG_ROOT_PLACEHOLDER; var_export([option_sanitize("noemail_edit_mode", "kids"), option_sanitize("noemail_edit_mode", "admins")]);';
$san = str_replace('TG_ROOT_PLACEHOLDER', var_export(TG_APP_ROOT . '/inc/admin/options.php', true), $san);
$out = tg_eval($san);
ok(strpos($out, "0 => NULL") !== false, 'an unknown mode is not accepted');
ok(strpos($out, "1 => 'admins'") !== false, 'a valid one is');

tg_result();
