<?php
/* Editing a sign-up (edit_player.php): the option, the form, its validation,
 * and what an edit must leave alone. WHO may edit is covered combination by
 * combination in test_permissions.php. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Edycja',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,'2026-11-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight,brings_name)
        VALUES ($tableId,$eventId,$dayId,'Azul',1,'12:00',60,0,2,'Ala')");
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id,name,email,knows_rules,is_reserve,user_id,signed_up_by) VALUES ($gameId,'Ala','ala@t.pl',0,0,$alaId,NULL)");
$pAla = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id,name,email,knows_rules,is_reserve,signed_up_by) VALUES ($gameId,'Kasia',NULL,NULL,1,'Mama')");
$pRes = (int)db()->lastInsertId();
tg_set_opt('antibot_delay_form', '0');
tg_set_opt('verification_method', 'none');

$save = function ($uid, $pid, array $f) {
    return tg_page($uid, 'edit_player.php', ['player' => $pid], ['action' => 'save', 'player' => $pid] + $f);
};

section('the option');
$fresh = new PDO('sqlite::memory:');
$fresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($fresh->query("SELECT value FROM options WHERE key='allow_player_edit'")->fetchColumn() === '0', 'off by default');
$adm = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($adm, 'name="allow_player_edit"') !== false, 'a toggle on the options form');
ok(strpos($adm, 'name="allow_player_edit"') > strpos($adm, 'name="verification_method"'),
   'placed with the verification settings it follows');
ok(strpos(tg_get($adminId, 'index.php', ['day' => 1]), 'edit_player.php') === false, 'while off, not even an admin gets a pen');
tg_set_opt('allow_player_edit', '1');
$front = tg_get($adminId, 'index.php', ['day' => 1]);
ok(strpos($front, 'class="player-edit" href="edit_player.php?player=' . $pAla . '"') !== false, 'once on, the pen is there');
ok(strpos($front, '&#9998;') !== false || strpos($front, '✎') !== false, 'as a small pen icon');

section('the form shows the current values');
$f = tg_get($alaId, 'edit_player.php', ['player' => $pAla]);
ok(strpos($f, 'name="name" value="Ala"') !== false, 'name');
ok(strpos($f, 'name="email" value="ala@t.pl"') !== false, 'email');
ok(preg_match('#<option value="0" selected>#', $f) === 1, 'rules knowledge');
$f2 = tg_get($adminId, 'edit_player.php', ['player' => $pRes]);
ok(preg_match('#<option value="" disabled selected>#', $f2) === 1, 'an old sign-up with no answer gets no answer picked for it');

section('validation, same as signing up');
$save($alaId, $pAla, ['name' => '', 'email' => '', 'knows' => '1']);
ok(db_val("SELECT name FROM players WHERE id = $pAla") === 'Ala', 'an empty name is refused');
$save($alaId, $pAla, ['name' => 'Ala B', 'email' => 'nie-mail', 'knows' => '1']);
ok(db_val("SELECT name FROM players WHERE id = $pAla") === 'Ala', 'an invalid email is refused');
$save($adminId, $pRes, ['name' => 'Kasia', 'email' => '']);
ok(db_val("SELECT knows_rules FROM players WHERE id = $pRes") === null, 'the rules question must be answered');
db_run("UPDATE games SET require_email = 1 WHERE id = $gameId");
tg_set_opt('require_email', '2');
$save($adminId, $pRes, ['name' => 'Kasia', 'email' => '', 'knows' => '2']);
ok(db_val("SELECT knows_rules FROM players WHERE id = $pRes") === null, 'and an email when this game requires one');
db_run("UPDATE games SET require_email = 0 WHERE id = $gameId");
tg_set_opt('require_email', '0');

section('a valid edit saves — and touches nothing else');
$save($alaId, $pAla, ['name' => 'Ala Nowak', 'email' => 'nowak@t.pl', 'knows' => '2']);
$row = db_one("SELECT * FROM players WHERE id = $pAla");
ok($row['name'] === 'Ala Nowak' && $row['email'] === 'nowak@t.pl' && (int)$row['knows_rules'] === 2, 'name, email and rules saved');
ok((int)$row['user_id'] === $alaId && (int)$row['is_reserve'] === 0 && (int)$row['game_id'] === $gameId,
   'the account link, the seat and the game are unchanged');
$save($adminId, $pRes, ['name' => 'Kasia K', 'email' => '', 'knows' => '1']);
$res = db_one("SELECT * FROM players WHERE id = $pRes");
ok($res['name'] === 'Kasia K' && $res['email'] === null, 'an emptied email is stored as NULL');
ok((int)$res['is_reserve'] === 1 && $res['signed_up_by'] === 'Mama', 'a reserve stays a reserve, "signed up by" stays');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'player_edit'") === 2, 'each edit is logged');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'player_edit_attempt'") >= 1, 'opening the form is logged too');

section('not on archived events or games');
db_run("UPDATE events SET is_archived = 1 WHERE id = $eventId");
$save($adminId, $pAla, ['name' => 'Archiwum', 'email' => '', 'knows' => '0']);
ok(db_val("SELECT name FROM players WHERE id = $pAla") === 'Ala Nowak', 'refused on an archived event, even for an admin');
db_run("UPDATE events SET is_archived = 0 WHERE id = $eventId");

section('the pen is styled quietly in the base theme');
$css = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($css, '.player-edit {') !== false && strpos($css, 'color: inherit;') !== false, 'inherits the row colour, so every theme can read it');

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_allow_player_edit', 'opt_allow_player_edit_note', 'editplayer_title', 'editplayer_btn', 'editplayer_saved'] as $k) {
    ok(isset($pl[$k]) && isset($en[$k]), "$k in pl and en");
}

tg_result();
