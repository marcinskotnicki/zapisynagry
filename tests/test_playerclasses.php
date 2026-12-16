<?php
/* CSS hooks on player (and poll voter) names, for clubs' custom CSS:
 *   player-name always; player-registered when the entry was made from an
 *   account; plus player-moderator / player-admin for that account's role.
 * Checked in every theme. Nothing shipped styles them. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_moderator) VALUES ('mod@t.pl','x','Moda',0,1)");
$modId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Klasy',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,'2026-11-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight,brings_name)
        VALUES ($tableId,$eventId,$dayId,'Azul',3,'12:00',60,0,2,'Ala')");
$gameId = (int)db()->lastInsertId();
// Three seats, four players: the fourth lands on the reserve list, so both of
// the lists the forked cards render are covered.
db_run("INSERT INTO players (game_id,name,knows_rules,is_reserve,user_id) VALUES ($gameId,'GoscGracz',0,0,NULL)");
db_run("INSERT INTO players (game_id,name,knows_rules,is_reserve,user_id) VALUES ($gameId,'KontoGracz',0,0,$alaId)");
db_run("INSERT INTO players (game_id,name,knows_rules,is_reserve,user_id) VALUES ($gameId,'ModGracz',0,0,$modId)");
db_run("INSERT INTO players (game_id,name,knows_rules,is_reserve,user_id) VALUES ($gameId,'AdminRezerwa',0,1,$adminId)");

db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time,explain_rules,add_self,show_results)
        VALUES ($tableId,$eventId,$dayId,'Ala','15:00',0,0,1)");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight) VALUES ($pollId,'Alfa',9,9,60,2)");
$candId = (int)db()->lastInsertId();
foreach ([['GoscGlos', 'NULL'], ['KontoGlos', $alaId], ['ModGlos', $modId], ['AdminGlos', $adminId]] as [$n, $u]) {
    db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,knows_rules,user_id) VALUES ($candId,$pollId,'$n',0,$u)");
}

$want = [
    'GoscGracz'    => 'player-name',
    'KontoGracz'   => 'player-name player-registered',
    'ModGracz'     => 'player-name player-registered player-moderator',
    'AdminRezerwa' => 'player-name player-registered player-admin',
];
$wantVotes = [
    'GoscGlos'  => 'player-name',
    'KontoGlos' => 'player-name player-registered',
    'ModGlos'   => 'player-name player-registered player-moderator',
    'AdminGlos' => 'player-name player-registered player-admin',
];

section('every theme, every kind of player — as seen by a guest');
$themes = array_map('basename', glob(TG_APP_ROOT . '/templates/*', GLOB_ONLYDIR));
foreach ($themes as $tpl) {
    $h = tg_get(0, 'index.php', ['day' => 1], null, ['template' => $tpl]);
    foreach ($want as $name => $cls) {
        ok(strpos($h, '<span class="' . $cls . '">' . $name . '</span>') !== false, "[$tpl] $name -> \"$cls\"");
    }
    foreach ($wantVotes as $name => $cls) {
        ok(strpos($h, '<span class="' . $cls . '">' . $name . '</span>') !== false, "[$tpl] voter $name -> \"$cls\"");
    }
}

section('the role follows the account');
db_run("UPDATE users SET is_moderator = 0 WHERE id = $modId");
$h = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($h, '<span class="player-name player-registered">ModGracz</span>') !== false,
   'taking the moderator role away removes the class straight away');
db_run("UPDATE users SET is_moderator = 1 WHERE id = $adminId");
$h = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($h, '<span class="player-name player-registered player-admin">AdminRezerwa</span>') !== false,
   'an admin is player-admin, never also player-moderator');
db_run("DELETE FROM users WHERE id = $alaId");
$h = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($h, '<span class="player-name">KontoGracz</span>') !== false,
   'a sign-up whose account was deleted reads as a guest entry');

section('names are still escaped');
db_run("INSERT INTO players (game_id,name,knows_rules,is_reserve) VALUES ($gameId,'<b>x</b>',0,1)");
$h = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($h, '<span class="player-name">&lt;b&gt;x&lt;/b&gt;</span>') !== false && strpos($h, '<b>x</b>') === false,
   'the name inside the span is escaped');

section('poll voter names stay private unless the poll shows results');
db_run("UPDATE polls SET show_results = 0 WHERE id = $pollId");
$h = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($h, 'KontoGlos') === false && strpos($h, 'AdminGlos') === false, 'no voter names (or roles) at all');

tg_result();
