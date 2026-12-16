<?php
/* How long a name may be.
 *
 * A person's name and a game's name used to share one 200-character limit. In a
 * seat list a name sits on one line beside the rules answer and a couple of
 * buttons, so 200 characters was enough for a single entry to pull a card's
 * layout apart for everyone looking at it. People now get their own, much
 * shorter limit; games, tables, events and library entries keep the long one,
 * because "Terraforming Mars: Ares Expedition" is a real title.
 *
 * The half of this file that matters most is the second: proving the short
 * limit was NOT applied to the things that legitimately need room. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('nladm@t.pl','x','NlAdmin',1)");
$nlAdmin = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('NlEv',1,'nltok')");
$nlEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($nlEvent,1,'2026-09-19','10:00','22:00')");
$nlDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($nlEvent,$nlDay,1)");
$nlTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,length_minutes,start_time,max_players)
        VALUES ($nlTable,$nlEvent,$nlDay,'NlGame',60,'12:00',6)");
$nlGame = (int)db()->lastInsertId();

$nlFits = str_repeat('a', TEXT_PERSON_MAX);          // exactly on the limit
$nlLong = str_repeat('b', TEXT_PERSON_MAX + 1);      // one over

section('the two limits are separate, and the person one is much shorter');
ok(TEXT_PERSON_MAX === 25, 'a person may use 25 characters');
ok(TEXT_NAME_MAX > TEXT_PERSON_MAX, 'while a game name may still be far longer');

section('signing up');
tg_page(0, 'sign_up.php', ['game' => $nlGame],
        ['knows'=>0, 'game' => $nlGame, 'name' => $nlFits, 'knows_rules' => 0]);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id = ? AND name = ?", [$nlGame, $nlFits]) === 1,
   'a name exactly on the limit is accepted');
tg_page(0, 'sign_up.php', ['game' => $nlGame],
        ['knows'=>0, 'game' => $nlGame, 'name' => $nlLong, 'knows_rules' => 0]);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id = ? AND name = ?", [$nlGame, $nlLong]) === 0,
   'one character more is refused');
/* Refused, not silently truncated: a person whose name was cut in half would
 * not know it happened. */
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id = ? AND name LIKE 'bbb%'", [$nlGame]) === 0,
   'and not quietly shortened either');

section('signing somebody else up');
tg_set_opt('allow_signup_for_other', '1');
options_load();
tg_page(0, 'sign_up.php', ['game' => $nlGame],
        ['knows'=>0, 'game' => $nlGame, 'name' => 'NlBooker', 'player_name' => $nlLong, 'knows_rules' => 0]);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id = ? AND name = ?", [$nlGame, $nlLong]) === 0,
   'the OTHER person\'s name is held to the same limit');

section('the form stops the typing too');
/* The server check is what enforces it; maxlength just saves a wasted submit. */
$nlForm = tg_get(0, 'sign_up.php', ['game' => $nlGame]);
ok(strpos($nlForm, 'maxlength="' . TEXT_PERSON_MAX . '"') !== false,
   'the sign-up field carries the limit');

section('accounts, comments and chat use it as well');
/* All three render in the same lists as a player, so a long one costs the same
 * layout. */
tg_page($nlAdmin, 'admin.php', ['tab' => 'users'],
        ['action' => 'create', 'email' => 'nllong@t.pl', 'display_name' => $nlLong, 'password' => 'secret123']);
ok((int)db_val("SELECT COUNT(*) FROM users WHERE display_name = ?", [$nlLong]) === 0,
   'an admin cannot create an account with an over-long display name');
tg_page($nlAdmin, 'admin.php', ['tab' => 'users'],
        ['action' => 'create', 'email' => 'nlfits@t.pl', 'display_name' => $nlFits, 'password' => 'secret123']);
ok((int)db_val("SELECT COUNT(*) FROM users WHERE display_name = ?", [$nlFits]) === 1,
   'but one within it is fine');

section('and the profile page cannot be used to get around it');
/* This was the one route left open: register within the limit, then widen the
 * name afterwards on your own profile. A display name shows up in seat lists
 * exactly like a player's does. */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('nlmem@t.pl','x','NlMember',0)");
$nlMember = (int)db()->lastInsertId();
tg_page($nlMember, 'user.php', [], ['action' => 'name', 'display_name' => $nlLong]);
ok(db_val("SELECT display_name FROM users WHERE id = ?", [$nlMember]) === 'NlMember',
   'an over-long display name is refused');
tg_page($nlMember, 'user.php', [], ['action' => 'name', 'display_name' => $nlFits]);
ok(db_val("SELECT display_name FROM users WHERE id = ?", [$nlMember]) === $nlFits,
   'while one within the limit still saves');
/* An admin editing somebody else's profile goes through the same handler, so
 * it is closed there too. */
tg_page($nlAdmin, 'user.php', ['user' => $nlMember],
        ['action' => 'name', 'user' => $nlMember, 'display_name' => $nlLong]);
ok(db_val("SELECT display_name FROM users WHERE id = ?", [$nlMember]) === $nlFits,
   'and an admin cannot set an over-long one either');
ok(strpos(tg_get($nlMember, 'user.php', []), 'maxlength="' . TEXT_PERSON_MAX . '"') !== false,
   'the profile field carries the limit as well');

section('THINGS THAT ARE NOT PEOPLE keep the long limit');
/* The point of a separate constant. If this section fails, the short limit has
 * been applied too widely and real game titles start being refused. */
$nlTitle = str_repeat('T', 120);     // longer than a person may be, well under 200
tg_page($nlAdmin, 'add_game.php', ['table' => $nlTable],
        ['mode' => 'save', 'table' => $nlTable, 'source' => 'manual',
         'name' => $nlTitle, 'start_time' => '18:00', 'length_minutes' => 60,
         'weight' => 2, 'max_players' => 4, 'brings_name' => 'NlAdmin']);
ok((int)db_val("SELECT COUNT(*) FROM games WHERE name = ?", [$nlTitle]) === 1,
   'a 120-character GAME title is still accepted');
tg_page($nlAdmin, 'admin.php', ['tab' => 'archive', 'event' => $nlEvent],
        ['action' => 'rename', 'event' => $nlEvent, 'name' => $nlTitle]);
ok(db_val("SELECT name FROM events WHERE id = ?", [$nlEvent]) === $nlTitle,
   'and so is a long EVENT name');

section('names already stored are left alone');
/* Lowering a limit must not make an existing member unusable — the check runs
 * when a name is entered, not when one is read. */
db_run("INSERT INTO players (game_id,name,knows_rules) VALUES (?,?,0)",
       [$nlGame, str_repeat('L', 80)]);
$nlPage = tg_get($nlAdmin, 'index.php', ['day' => 1]);
ok(strpos($nlPage, str_repeat('L', 80)) !== false,
   'a long name from before the change still renders');

tg_result();
