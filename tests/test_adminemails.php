<?php
/* 'admin_show_player_emails': for ADMINS only, the "message this player"
 * envelope's tooltip also shows the address. Nobody else may ever get an
 * address in their page — checked in every theme, for every kind of viewer. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_moderator) VALUES ('mod@t.pl','x','Moda',0,1)");
$modId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Koperty',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,'2026-11-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight,brings_name)
        VALUES ($tableId,$eventId,$dayId,'Azul',1,'12:00',60,0,2,'Ala')");
$gameId = (int)db()->lastInsertId();
// One confirmed and one reserve, so both lists the forked cards have are covered.
db_run("INSERT INTO players (game_id,name,email,knows_rules,is_reserve) VALUES ($gameId,'Kasia','zmyslony.adres@przyklad.pl',0,0)");
db_run("INSERT INTO players (game_id,name,email,knows_rules,is_reserve) VALUES ($gameId,'Tomek','rezerwa@przyklad.pl',1,1)");

// Envelopes on for everyone, so "no address" is checked where an envelope IS shown.
tg_set_opt('allow_messaging', '1');
tg_set_opt('allow_guest_messaging', '1');

$THEMES = array_map('basename', glob(TG_APP_ROOT . '/templates/*', GLOB_ONLYDIR));
$VIEWERS = ['guest' => 0, 'member' => $alaId, 'moderator' => $modId, 'admin' => $adminId];
$page = function ($uid, $tpl) { return tg_get($uid, 'index.php', ['day' => 1], null, ['template' => $tpl]); };

section('the option');
$fresh = new PDO('sqlite::memory:');
$fresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($fresh->query("SELECT value FROM options WHERE key='admin_show_player_emails'")->fetchColumn() === '0', 'off by default');
ok(strpos(tg_get($adminId, 'admin.php', ['tab' => 'options']), 'name="admin_show_player_emails"') !== false, 'a toggle on the options form');

section('while off: nobody sees an address, admins included');
foreach ($VIEWERS as $who => $uid) {
    $h = $page($uid, 'light');
    ok(strpos($h, 'message.php?player=') !== false, "fixture: $who sees the envelopes");
    ok(strpos($h, 'zmyslony.adres@przyklad.pl') === false && strpos($h, 'rezerwa@przyklad.pl') === false, "$who: no address in the page");
}

section('when on: the admin sees it in the tooltip, in every theme');
tg_set_opt('admin_show_player_emails', '1');
foreach ($THEMES as $tpl) {
    $h = $page($adminId, $tpl);
    ok(strpos($h, 'title="Wyślij wiadomość do tego gracza (zmyslony.adres@przyklad.pl)"') !== false,
       "[$tpl] the confirmed player's envelope names the address");
    ok(strpos($h, '(rezerwa@przyklad.pl)"') !== false, "[$tpl] and so does the reserve's");
}

section('when on: still nobody else, in any theme');
foreach ($THEMES as $tpl) {
    foreach (['guest' => 0, 'member' => $alaId, 'moderator' => $modId] as $who => $uid) {
        $h = $page($uid, $tpl);
        ok(strpos($h, 'message.php?player=') !== false
           && strpos($h, 'zmyslony.adres@przyklad.pl') === false && strpos($h, 'rezerwa@przyklad.pl') === false,
           "[$tpl] $who: envelope shown, address not");
    }
}

section('the screen-reader label stays the plain one');
$h = $page($adminId, 'light');
ok(strpos($h, 'aria-label="Wyślij wiadomość do tego gracza"') !== false, 'aria-label does not read the address out');

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_admin_show_player_emails', 'opt_admin_show_player_emails_note'] as $k) {
    ok(isset($pl[$k]) && isset($en[$k]), "$k in pl and en");
}

tg_result();
