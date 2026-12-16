<?php
/* The MODERATOR role: an ordinary member who may also delete anyone's
 * comments and chat messages, and set/rename tables where that is admin-only —
 * and nothing else. Checked from both sides: every granted power works, and
 * every admin power stays out of reach. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_moderator) VALUES ('mod@t.pl','x','Moda',0,1)");
$modId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('bob@t.pl','x','Bob',0)");
$bobId = (int)db()->lastInsertId();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Mod',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,'2026-11-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight,brings_name,brings_email,added_by_user_id)
        VALUES ($tableId,$eventId,$dayId,'Azul',4,'12:00',60,0,2,'Ala','ala@t.pl',$alaId)");
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Ala',$alaId,'15:00',0,0)");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight) VALUES ($pollId,'Alfa',3,4,60,2)");

tg_set_opt('chat_enabled', '1');
tg_set_opt('allow_discussions', '1');
tg_set_opt('antibot_delay_click', '0');
tg_set_opt('antibot_delay_form', '0');

$mkComment = function ($kind, $userId, $text) use ($gameId, $pollId) {
    if ($kind === 'poll') {
        db_run('INSERT INTO poll_comments (poll_id,name,user_id,comment) VALUES (?,?,?,?)', [$pollId, 'Ala', $userId, $text]);
    } else {
        db_run('INSERT INTO comments (game_id,name,user_id,comment) VALUES (?,?,?,?)', [$gameId, 'Ala', $userId, $text]);
    }
    return (int)db()->lastInsertId();
};
$commentExists = function ($kind, $id) {
    return (int)db_val('SELECT COUNT(*) FROM ' . ($kind === 'poll' ? 'poll_comments' : 'comments') . ' WHERE id = ?', [$id]) === 1;
};
$mkChat = function ($text) {
    db_run("INSERT INTO chat_messages (user_id,name,message) VALUES (NULL,'Gość',?)", [$text]);
    return (int)db()->lastInsertId();
};

$EV = 'require_once ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . '; ';

section('the role itself');
$fresh = new PDO('sqlite::memory:');
$fresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$cols = array_column($fresh->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'dflt_value', 'name');
ok(array_key_exists('is_moderator', $cols) && $cols['is_moderator'] === '0', 'users.is_moderator exists, defaulting to 0');
ok(tg_eval('var_export([is_moderator(), can_moderate()]);', $modId) === "array (\n  0 => true,\n  1 => true,\n)", 'a moderator is a moderator');
ok(tg_eval('var_export([is_moderator(), can_moderate()]);', $alaId) === "array (\n  0 => false,\n  1 => false,\n)", 'a member is not');
db_run("UPDATE users SET is_moderator = 1 WHERE id = $adminId");
ok(tg_eval('var_export([is_moderator(), can_moderate()]);', $adminId) === "array (\n  0 => false,\n  1 => true,\n)",
   'an admin is never counted as a moderator, but can moderate');
db_run("UPDATE users SET is_moderator = 0 WHERE id = $adminId");

section('admins assign the role in the Users tab');
$users = tg_get($adminId, 'admin.php', ['tab' => 'users']);
ok(strpos($users, '>Moderator<') !== false || strpos($users, 'Moderator') !== false, 'the role column says Moderator');
ok(strpos($users, 'value="mod_off"') !== false && strpos($users, 'value="mod_on"') !== false, 'with buttons to give and take it');
tg_page($adminId, 'admin.php', ['tab' => 'users'], ['action' => 'mod_on', 'user_id' => $bobId]);
ok((int)db_val("SELECT is_moderator FROM users WHERE id = $bobId") === 1, 'mod_on makes Bob a moderator');
tg_page($adminId, 'admin.php', ['tab' => 'users'], ['action' => 'mod_off', 'user_id' => $bobId]);
ok((int)db_val("SELECT is_moderator FROM users WHERE id = $bobId") === 0, 'mod_off takes it away');
tg_page($adminId, 'admin.php', ['tab' => 'users'], ['action' => 'mod_on', 'user_id' => $adminId]);
ok((int)db_val("SELECT is_moderator FROM users WHERE id = $adminId") === 0, 'an admin is not flagged as moderator');
tg_page($adminId, 'admin.php', ['tab' => 'users'],
        ['action' => 'create', 'email' => 'nowy@t.pl', 'display_name' => 'Nowy', 'password' => 'secret12', 'is_moderator' => '1']);
ok((int)db_val("SELECT is_moderator FROM users WHERE email = 'nowy@t.pl'") === 1, 'a new account can be created as a moderator');
$nowyId = (int)db_val("SELECT id FROM users WHERE email = 'nowy@t.pl'");
tg_page($adminId, 'admin.php', ['tab' => 'users'], ['action' => 'promote', 'user_id' => $nowyId]);
ok(db_one("SELECT is_admin, is_moderator FROM users WHERE id = $nowyId") == ['is_admin' => 1, 'is_moderator' => 0],
   'promoting to admin clears the moderator flag');
tg_page($adminId, 'admin.php', ['tab' => 'users'], ['action' => 'demote', 'user_id' => $nowyId]);
ok(db_one("SELECT is_admin, is_moderator FROM users WHERE id = $nowyId") == ['is_admin' => 0, 'is_moderator' => 0],
   'so demoting leaves an ordinary member');

section('the moderator\'s panel: the Messages tab and nothing else');
$front = tg_get($modId, 'index.php', ['day' => 1]);
ok(strpos($front, 'href="admin.php?tab=chat"') !== false && strpos($front, 'Moderacja') !== false,
   'the header has a Moderacja link');
ok(strpos(tg_get($alaId, 'index.php', ['day' => 1]), 'admin.php') === false, 'a member has no panel link');
$panel = tg_get($modId, 'admin.php', ['tab' => 'chat']);
ok(strpos($panel, 'Moderacja') !== false && strpos($panel, 'class="tabs"') !== false, 'the moderator gets the panel');
ok(preg_match_all('#class="tab( tab-active)?"\s+href=#', $panel) === 1, 'with exactly one tab');
ok(strpos($panel, 'value="purge"') === false, 'but no "clear the whole chat" button');
foreach (['options', 'users', 'archive', 'logs', 'update', 'new_event', 'thumbnails', 'texts'] as $t) {
    $p = tg_get($modId, 'admin.php', ['tab' => $t]);
    $leak = ['options' => 'name="verification_method"', 'users' => 'value="promote"', 'archive' => 'tab=new_event',
             'logs' => 'name="event_id"', 'update' => 'name="check"', 'new_event' => 'name="num_days"',
             'thumbnails' => 'thumb_file', 'texts' => 'tab=texts&amp;new=1'][$t];
    ok(strpos(tg_get($adminId, 'admin.php', ['tab' => $t]), $leak) !== false, "(marker '$leak' really is on the admin's $t screen)");
    ok(strpos($p, $leak) === false, "?tab=$t does not reach the $t screen");
}
$blocked = tg_get($alaId, 'admin.php', ['tab' => 'chat']);
ok(strpos($blocked, 'class="tabs"') === false, 'an ordinary member is still refused the panel');

section('admin actions posted by a moderator change nothing');
tg_page($modId, 'admin.php', ['tab' => 'users'], ['action' => 'promote', 'user_id' => $modId]);
ok((int)db_val("SELECT is_admin FROM users WHERE id = $modId") === 0, 'cannot promote themselves');
tg_page($modId, 'admin.php', ['tab' => 'options'], ['verification_method' => 'none']);
ok(db_val("SELECT value FROM options WHERE key='verification_method'") !== 'none', 'cannot change options');
$c1 = $mkChat('zostaje');
tg_page($modId, 'admin.php', ['tab' => 'chat'], ['action' => 'purge']);
ok((int)db_val('SELECT COUNT(*) FROM chat_messages') >= 1, 'cannot clear the whole chat');

section('deleting chat messages');
$c2 = $mkChat('spam');
$panel = tg_get($modId, 'admin.php', ['tab' => 'chat']);
ok(strpos($panel, 'spam') !== false && strpos($panel, 'name="id" value="' . $c2 . '"') !== false, 'the moderator sees each message with a delete button');
tg_page($modId, 'admin.php', ['tab' => 'chat'], ['action' => 'delete', 'id' => $c2]);
ok((int)db_val("SELECT COUNT(*) FROM chat_messages WHERE id = $c2") === 0, 'and deletes one');
ok((int)db_val("SELECT COUNT(*) FROM chat_messages WHERE id = $c1") === 1, 'leaving the rest');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'chat_delete'") >= 1, 'logged');
$c3 = $mkChat('nie ruszaj');
tg_page($alaId, 'admin.php', ['tab' => 'chat'], ['action' => 'delete', 'id' => $c3]);
ok((int)db_val("SELECT COUNT(*) FROM chat_messages WHERE id = $c3") === 1, 'a member cannot');

section('deleting comments — anyone\'s, but not editing them');
foreach (['game', 'poll'] as $kind) {
    $other = $mkComment($kind, $alaId, "Komentarz Ali ($kind)");
    $guest = $mkComment($kind, null, "Komentarz gościa ($kind)");
    $front = tg_get($modId, 'index.php', ['day' => 1]);
    ok(strpos($front, 'name="comment" value="' . $other . '"') !== false, "$kind: the moderator gets controls on someone else's comment");
    ok(strpos($front, 'c-edit-btn') === false, "$kind: but no edit control on others' comments");
    tg_page($modId, 'edit_comment.php', [], ['comment' => $other, 'kind' => $kind, 'comment_text' => 'przerobione']);
    ok(db_val('SELECT comment FROM ' . ($kind === 'poll' ? 'poll_comments' : 'comments') . " WHERE id = $other") === "Komentarz Ali ($kind)",
       "$kind: editing someone else's comment is refused");
    tg_page($bobId, 'delete_comment.php', [], ['comment' => $other, 'kind' => $kind]);
    ok($commentExists($kind, $other), "$kind: a member cannot delete it");
    tg_page($modId, 'delete_comment.php', [], ['comment' => $other, 'kind' => $kind]);
    ok(!$commentExists($kind, $other), "$kind: the moderator deletes a member's comment");
    tg_page($modId, 'delete_comment.php', [], ['comment' => $guest, 'kind' => $kind]);
    ok(!$commentExists($kind, $guest), "$kind: and a guest's comment");
}
$own = $mkComment('game', $modId, 'mój');
tg_page($modId, 'edit_comment.php', [], ['comment' => $own, 'kind' => 'game', 'comment_text' => 'mój poprawiony']);
ok(db_val("SELECT comment FROM comments WHERE id = $own") === 'mój poprawiony', 'their OWN comment they can still edit, like any member');
$listed = $mkComment('game', $alaId, 'na liście');
$list = tg_get($modId, 'admin.php', ['tab' => 'chat', 'sub' => 'comments']);
ok(strpos($list, 'na liście') !== false && strpos($list, 'action="delete_comment.php"') !== false, 'the comments list offers delete');
ok(strpos($list, 'action="edit_comment.php"') === false, 'but not edit');

section('table names where only admins may set them');
foreach (['admin', 'add_any'] as $mode) {
    tg_set_opt('table_names_mode', $mode);
    tg_page($alaId, 'index.php', ['day' => 1], ['action' => 'rename_table', 'table_id' => $tableId, 'table_name' => 'Psikus']);
    ok(db_val("SELECT table_name FROM game_tables WHERE id = $tableId") !== 'Psikus', "[$mode] a member cannot rename a table");
    tg_page($modId, 'index.php', ['day' => 1], ['action' => 'rename_table', 'table_id' => $tableId, 'table_name' => "Stół $mode"]);
    ok(db_val("SELECT table_name FROM game_tables WHERE id = $tableId") === "Stół $mode", "[$mode] the moderator can");
    ok(tg_eval($EV . 'var_export(table_names_can_edit());', $modId) === 'true', "[$mode] table_names_can_edit() agrees");
}
tg_set_opt('table_names_mode', 'admin');
ok(tg_eval($EV . 'var_export(table_names_can_set());', $modId) === 'true', 'in admin-only mode the moderator may also name a NEW table');
ok(tg_eval($EV . 'var_export(table_names_can_set());', $alaId) === 'false', 'a member may not');
tg_set_opt('table_names_mode', 'off');
ok(tg_eval($EV . 'var_export([table_names_can_set(), table_names_can_edit()]);', $modId) === "array (\n  0 => false,\n  1 => false,\n)",
   'with table names off, nobody may');

section('otherwise an ordinary member');
tg_set_opt('verification_method', 'registered');
$front = tg_get($modId, 'index.php', ['day' => 1]);
ok(strpos($front, 'delete_game.php?game=' . $gameId) === false, 'no delete button on someone else\'s game');
tg_page($modId, 'delete_game.php', ['game' => $gameId], ['game' => $gameId, 'choice' => 'everything']);
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $gameId") === 1, 'and deleting it is refused');
ok(strpos($front, 'end_poll.php?poll=' . $pollId) === false, 'nor can they end someone else\'s poll');

section('with neither chat nor comments on, there is no panel for moderators');
tg_set_opt('chat_enabled', '0');
tg_set_opt('allow_discussions', '0');
ok(strpos(tg_get($modId, 'index.php', ['day' => 1]), 'admin.php') === false, 'no header link');
ok(strpos(tg_get($modId, 'admin.php', ['tab' => 'chat']), 'class="tabs"') === false, 'and the panel refuses them');

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['users_moderator', 'users_mod_on', 'users_mod_off', 'users_make_mod', 'users_mod_note', 'mod_panel', 'nav_moderation'] as $k) {
    ok(isset($pl[$k]) && isset($en[$k]), "$k in pl and en");
}

tg_result();
