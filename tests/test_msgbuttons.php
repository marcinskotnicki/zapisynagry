<?php
/* Message-envelope buttons: distinct captions for "one person" vs "everyone",
 * and the extra .msg-icon-all styling hook on the group ones. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/polls.php';

/* ---- Fixtures: a game with a player, and a poll with a proposer ---------- */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Ev',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,'1','2026-08-01','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,explain_rules,brings_name,brings_email)
        VALUES ($tableId,$eventId,$dayId,'Gra testowa',4,'12:00',0,'Anna','anna@t.pl')");
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id,name,email,knows_rules,is_reserve) VALUES ($gameId,'Wojtek','wojtek@t.pl',0,0)");
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_email,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Kasia','kasia@t.pl',NULL,'15:00',0,0)");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players)
        VALUES ($pollId,'Kandydat',60,2,4,3)");
tg_set_opt('allow_messaging', 1);
tg_set_opt('allow_guest_messaging', 1);
tg_set_opt('allow_polls', 1);

$page = tg_get($adminId, 'index.php', ['day'=>1]);

section('captions are distinct (light theme)');
ok(strpos($page, 'Wyślij wiadomość do tego gracza') !== false, 'player button: "do tego gracza"');
ok(strpos($page, 'Wyślij wiadomość do wszystkich w tej grze') !== false, 'game button: "do wszystkich w tej grze"');
ok(strpos($page, 'Wyślij wiadomość do wszystkich w tej ankiecie') !== false, 'poll button: "do wszystkich w tej ankiecie"');
ok(strpos($page, 'Wyślij wiadomość do osoby, która zaproponowała ankietę') !== false, 'poll owner button has its own caption');
// The old generic caption is gone from the cards.
ok(!preg_match('/title="Wyślij wiadomość"/', $page), 'no button still says just "Wyślij wiadomość"');

section('the "everyone" buttons carry the extra class');
ok(preg_match('/class="msg-icon msg-icon-all"[^>]*message\.php\?game=/', $page) === 1,
   'game-wide envelope has .msg-icon-all');
ok(preg_match('/class="msg-icon msg-icon-all"[^>]*message\.php\?poll=/', $page) === 1,
   'poll-wide envelope has .msg-icon-all');
ok(preg_match('/class="msg-icon"[^>]*message\.php\?player=/', $page) === 1,
   'per-player envelope does NOT get the extra class');
ok(preg_match('/class="msg-icon"[^>]*message\.php\?poll_owner=/', $page) === 1,
   'poll-proposer envelope does NOT get the extra class');

section('accessible label matches the tooltip');
ok(substr_count($page, 'aria-label="Wyślij wiadomość do tego gracza"') >= 1, 'player button has an aria-label');
ok(substr_count($page, 'aria-label="Wyślij wiadomość do wszystkich w tej grze"') >= 1, 'game button has an aria-label');

section('classic theme gets the same treatment');
tg_set_opt('default_template', 'classic');
$classic = tg_get($adminId, 'index.php', ['day'=>1]);
ok(strpos($classic, 'tpl-classic') !== false, 'classic theme is actually rendering');
ok(strpos($classic, 'Wyślij wiadomość do tego gracza') !== false, 'classic: player caption');
ok(strpos($classic, 'Wyślij wiadomość do wszystkich w tej grze') !== false, 'classic: game caption');
ok(preg_match('/class="msg-icon msg-icon-all"[^>]*message\.php\?game=/', $classic) === 1,
   'classic: game envelope has .msg-icon-all');
ok(preg_match('/class="msg-icon"[^>]*message\.php\?player=/', $classic) === 1,
   'classic: player envelope unchanged');
tg_set_opt('default_template', 'light');

section('English captions exist too');
tg_set_opt('default_language', 'en');
$en = tg_get($adminId, 'index.php', ['day'=>1]);
ok(strpos($en, 'Send a message to this player') !== false, 'EN: player caption');
ok(strpos($en, 'Send a message to everyone in this game') !== false, 'EN: game caption');
ok(strpos($en, 'Send a message to everyone in this poll') !== false, 'EN: poll caption');
tg_set_opt('default_language', 'pl');

section('language files have no duplicate keys');
// A duplicate silently overrides its twin (PHP array literals: last wins), which
// is how the first cut of these captions clobbered the message-form headings.
foreach (['en', 'pl'] as $lang) {
    $src = file_get_contents(TG_APP_ROOT . '/languages/' . $lang . '.php');
    preg_match_all("/^\\s*'([a-z0-9_]+)'\\s*=>/m", $src, $m);
    $counts = array_count_values($m[1]);
    $dupes  = array_keys(array_filter($counts, function ($c) { return $c > 1; }));
    ok($dupes === [], $lang . '.php: no duplicate keys' . ($dupes ? ' (found: ' . implode(', ', $dupes) . ')' : ''));
}
// The pre-existing message-form headings must still be the %s versions.
ok(strpos(tg_eval('$L = require ' . var_export(TG_APP_ROOT . '/languages/pl.php', true) . '; echo $L["msg_to_player"];'), '%s') !== false,
   'msg_to_player is still the message-form heading with %s');

tg_result();
