<?php
/* Free-text input sanity: reject entries that are nothing but punctuation
 * ("'", "---", "???") or absurdly long, WITHOUT breaking real board game
 * titles and names that legitimately contain apostrophes or are digits-only. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';

function has($s) { return tg_eval('var_export(text_has_content(' . var_export($s, true) . '));') === 'true'; }

/* ---- Fixtures ------------------------------------------------------------- */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Ev',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,'1','2026-08-01','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,explain_rules)
        VALUES ($tableId,$eventId,$dayId,'Baseline',4,'12:00',0)");
$gameId = (int)db()->lastInsertId();
tg_set_opt('use_captcha', 0);
tg_set_opt('allow_unregistered_add_games', 1);
tg_set_opt('allow_unregistered_signup', 1);
tg_set_opt('table_names_mode', 'any');

section('helper rejects punctuation-only input');
foreach (["'", '"', '.', '---', '???', '!!!', '   ', '.,;:', '()', '/', '\\', '- - -', '***'] as $junk) {
    ok(!has($junk), 'rejected: ' . var_export($junk, true));
}

section('helper accepts real titles and names');
foreach ([
    "Tzolk'in: The Mayan Calendar",   // the classic apostrophe case
    "King's Dilemma",
    "O'Brien",
    "Assassin's Creed",
    "1830",                            // digits only
    "7 Wonders",
    "Wsiąść do Pociągu",              // Polish diacritics
    "Zażółć gęślą jaźń",
    "Shakespeare'a",                   // Polish declension of a foreign name
    "L'Aéroport",
    "D&D",
    "カタン",                          // non-Latin script
    "a",
] as $good) {
    ok(has($good), 'accepted: ' . $good);
}

section('add_game: junk name rejected, apostrophe title accepted');
tg_page(0, 'add_game.php', ['table'=>$tableId],
    ['mode'=>'save','table'=>$tableId,'name'=>"'",'start_time'=>'12:00']);
ok(db_one("SELECT id FROM games WHERE name = \"'\"") === null, "a name of just \"'\" is not saved");
tg_page(0, 'add_game.php', ['table'=>$tableId],
    ['mode'=>'save','table'=>$tableId,'name'=>'---','start_time'=>'12:00']);
ok(db_one("SELECT id FROM games WHERE name = '---'") === null, 'a name of "---" is not saved');
tg_page(0, 'add_game.php', ['table'=>$tableId],
    ['mode'=>'save','table'=>$tableId,'name'=>"Tzolk'in: The Mayan Calendar",'start_time'=>'13:00']);
ok(db_one("SELECT id FROM games WHERE name = \"Tzolk'in: The Mayan Calendar\"") !== null,
   "Tzolk'in saves fine (apostrophes inside words are not blocked)");
tg_page(0, 'add_game.php', ['table'=>$tableId],
    ['mode'=>'save','table'=>$tableId,'name'=>'1830','start_time'=>'14:00']);
ok(db_one("SELECT id FROM games WHERE name = '1830'") !== null, 'digit-only title 1830 saves fine');

section('length caps');
$long = str_repeat('a', 300);
tg_page(0, 'add_game.php', ['table'=>$tableId],
    ['mode'=>'save','table'=>$tableId,'name'=>$long,'start_time'=>'15:00']);
ok(db_val("SELECT COUNT(*) FROM games WHERE length(name) > 200") == 0, 'a 300-char name is rejected');
$okName = str_repeat('b', 200);
tg_page(0, 'add_game.php', ['table'=>$tableId],
    ['mode'=>'save','table'=>$tableId,'name'=>$okName,'start_time'=>'16:00']);
ok(db_one("SELECT id FROM games WHERE name = '$okName'") !== null, 'exactly 200 chars is allowed');
$longBody = str_repeat('x', 2500);
tg_page(0, 'add_game.php', ['table'=>$tableId],
    ['mode'=>'save','table'=>$tableId,'name'=>'Comment test','start_time'=>'17:00','comment'=>$longBody]);
ok(db_one("SELECT id FROM games WHERE name = 'Comment test'") === null, 'a 2500-char comment is rejected');
// Polish diacritics count as ONE character each, not two bytes.
$pl = str_repeat('ą', 200);
tg_page(0, 'add_game.php', ['table'=>$tableId],
    ['mode'=>'save','table'=>$tableId,'name'=>$pl,'start_time'=>'18:00']);
ok(db_one("SELECT id FROM games WHERE name = '$pl'") !== null, '200 Polish characters allowed (chars, not bytes)');

section('sign_up: junk player name rejected');
tg_page(0, 'sign_up.php', ['game'=>$gameId], ['knows'=>0, 'game'=>$gameId,'name'=>"'",'email'=>'']);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id=$gameId") === 0, "player named \"'\" not signed up");
tg_page(0, 'sign_up.php', ['game'=>$gameId], ['knows'=>0, 'game'=>$gameId,'name'=>"O'Brien",'email'=>'']);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id=$gameId AND name=\"O'Brien\"") === 1,
   "O'Brien signs up fine");

section('comments: junk dropped, real ones kept');
tg_page(0, 'add_comment.php', ['game'=>$gameId], ['game'=>$gameId,'name'=>'Anna','comment'=>'...']);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE game_id=$gameId") === 0, 'comment of "..." dropped');
tg_page(0, 'add_comment.php', ['game'=>$gameId], ['game'=>$gameId,'name'=>"'",'comment'=>'Real comment']);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE game_id=$gameId") === 0, "comment by author \"'\" dropped");
tg_page(0, 'add_comment.php', ['game'=>$gameId], ['game'=>$gameId,'name'=>'Anna','comment'=>"Let's play!"]);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE game_id=$gameId") === 1, 'a real comment is kept');

section('table names: junk becomes no name');
tg_page($adminId, 'index.php', ['day'=>1], ['action'=>'add_table','table_name'=>"'"]);
$t = db_one("SELECT table_name FROM game_tables WHERE table_number = 2");
ok($t !== null && $t['table_name'] === null, "table added, junk name \"'\" discarded");
tg_page($adminId, 'index.php', ['day'=>1], ['action'=>'add_table','table_name'=>"Stolik przy oknie"]);
$t = db_one("SELECT table_name FROM game_tables WHERE table_number = 3");
ok($t !== null && $t['table_name'] === 'Stolik przy oknie', 'a real table name is kept');

section('registration: junk display name rejected');
tg_page(0, 'register.php', [], ['name'=>"'", 'email'=>'a@b.pl', 'password'=>'secret1', 'password2'=>'secret1']);
ok(db_one("SELECT id FROM users WHERE email='a@b.pl'") === null, 'cannot register with a punctuation-only name');
tg_page(0, 'register.php', [], ['name'=>"Zażółć", 'email'=>'c@d.pl', 'password'=>'secret1', 'password2'=>'secret1']);
ok(db_one("SELECT id FROM users WHERE email='c@d.pl'") !== null, 'Polish display name registers fine');

tg_result();
