<?php
/* Running with NO BoardGameGeek code at all.
 *
 * The club library made this worth doing: a site can now keep its own list of
 * games, so BGG stops being load-bearing. Without a code every BGG route is
 * HIDDEN rather than left to fail — a button that always errors is worse than
 * no button, and it used to be indistinguishable from "that game isn't on BGG".
 *
 * Everything not involving BGG must keep working exactly as before, which is
 * most of what this suite checks.
 */
require __DIR__ . '/harness.php';
tg_setup();

tg_set_opt('default_language', 'en');
tg_set_opt('club_library', '1');
tg_set_opt('club_shelf', '1');
tg_set_opt('club_shelf_pick', '1');
tg_set_opt('game_version_pick', '1');
tg_set_opt('registration_mode', 'guest_only');
tg_set_opt('allow_unregistered_add_games', '1');
/* The harness configures a code by default (every older suite assumes the BGG
 * UI is there). This suite is the one that takes it away. */
tg_set_opt('bgg_api_code', '');
options_load();

db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('BoEvent',1,'botok')");
$boEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($boEvent,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
$boDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($boEvent,$boDay,1)");
$boTable = (int)db()->lastInsertId();
club_shelf_add(['name' => 'BoClubGame']);
$boClubRow = (int)db_val("SELECT id FROM club_library_games WHERE name = 'BoClubGame'");

db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('bo@t.pl','x','BoMember')");
$boMember = (int)db()->lastInsertId();
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('boa@t.pl','x','BoAdmin',1)");
$boAdmin = (int)db()->lastInsertId();
$boEn = require TG_APP_ROOT . '/languages/en.php';

section('the app knows it has no code');
ok(bgg_configured() === false, 'bgg_configured() reports it');
/* Asked while rendering ordinary pages, so it must not require the BGG client
 * — that is why it lives in helpers.php rather than bgg.php. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/inc/helpers.php'), 'function bgg_configured') !== false,
   'and lives where every page can ask it without loading the BGG client');

section('adding a game to a table');
$boGate = tg_get(0, 'add_game.php', ['table' => $boTable]);
ok(strpos($boGate, 'value="bgg"') === false, 'no add-from-BGG button');
/* The name box exists ONLY to feed that search, so it goes with it rather than
 * asking for a name with nowhere to send it. */
ok(strpos($boGate, 'id="game_name"') === false, 'and no search box left stranded');
/* THE POINT: the other two routes are untouched. */
ok(strpos($boGate, 'value="manual"') !== false, 'adding a game by hand still offered');
ok(strpos($boGate, 'value="club"') !== false, 'as is picking one from the club shelf');

$boClubList = tg_page(0, 'add_game.php', ['table' => $boTable], ['go' => 'club']);
ok(strpos($boClubList, 'BoClubGame') !== false, 'the club picker still lists games');
ok(strpos(tg_get(0, 'add_game.php', ['table' => $boTable, 'club' => $boClubRow]), 'name="length_minutes"') !== false,
   'and picking one opens the ordinary form');
ok(strpos(tg_page(0, 'add_game.php', ['table' => $boTable], ['go' => 'manual']), 'name="length_minutes"') !== false,
   'while the manual route reaches the same form');

section('the libraries');
$boMyLib = tg_get($boMember, 'my_library.php', []);
ok(strpos($boMyLib, htmlspecialchars($boEn['lib_add_bgg'], ENT_QUOTES, 'UTF-8')) === false,
   'a member is not offered add-from-BGG');
ok(strpos($boMyLib, htmlspecialchars($boEn['lib_sync'], ENT_QUOTES, 'UTF-8')) === false,
   'nor a sync with a collection there is no way to fetch');
ok(strpos($boMyLib, htmlspecialchars($boEn['lib_add_manual'], ENT_QUOTES, 'UTF-8')) !== false,
   'while adding a game by hand still works');

$boShelf = tg_get($boAdmin, 'admin.php', ['tab' => 'club_shelf']);
ok(strpos($boShelf, htmlspecialchars($boEn['lib_add_bgg'], ENT_QUOTES, 'UTF-8')) === false,
   'and the club shelf is the same');
ok(strpos($boShelf, htmlspecialchars($boEn['lib_sync'], ENT_QUOTES, 'UTF-8')) === false, 'no sync there either');
ok(strpos($boShelf, htmlspecialchars($boEn['lib_add_manual'], ENT_QUOTES, 'UTF-8')) !== false,
   'but the club can still list its own games');

section('editing an entry that came from BGG earlier');
/* A site that HAD a code and lost it still has BGG-sourced rows. Renaming one
 * touches nothing but the stored name, so it keeps working; swapping it to a
 * different game needs a lookup, so it does not. */
library_add($boMember, ['name' => 'BoOldBggRow', 'bgg_id' => 13]);
$boRow = (int)db_val('SELECT id FROM library_games WHERE bgg_id = 13 AND user_id = ?', [$boMember]);
$boRes = library_relink_bgg($boRow, 'https://boardgamegeek.com/boardgame/99/x', $boMember);
ok(empty($boRes['ok']) && ($boRes['why'] ?? '') === 'bgg_off', 'relinking is refused');
/* Checked in the function, not only hidden in the template, so a stale form
 * cannot half-apply it. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/inc/library.php'), "return ['ok' => false, 'why' => 'bgg_off'];") !== false,
   'and refused server-side rather than merely hidden');
$boRenamed = library_relink_bgg($boRow, '', $boMember, 'BoRenamedByHand');
ok(!empty($boRenamed['ok']), 'while renaming it still works');
ok(db_val('SELECT name FROM library_games WHERE id = ?', [$boRow]) === 'BoRenamedByHand', 'and takes effect');

section('the edition chooser');
/* It lists editions from BGG, so the option alone cannot switch it on. */
ok(game_version_pick_enabled() === false, 'stays off however the option is set');
ok(game_pick_versions(210274) === [], 'and offers nothing to choose from');

section('with a code, nothing changes');
tg_set_opt('bgg_api_code', 'test-bgg-code');
options_load();
ok(bgg_configured() === true, 'the code is seen');
$boBack = tg_get(0, 'add_game.php', ['table' => $boTable]);
ok(strpos($boBack, 'value="bgg"') !== false, 'the BGG button comes back');
ok(strpos($boBack, 'id="game_name"') !== false, 'with its search box');
ok(strpos(tg_get($boMember, 'my_library.php', []), htmlspecialchars($boEn['lib_sync'], ENT_QUOTES, 'UTF-8')) !== false,
   'and the libraries offer BGG again');
ok(game_version_pick_enabled() === true, 'as does the edition chooser');

tg_result();
