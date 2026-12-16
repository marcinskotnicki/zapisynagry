<?php
/* Two additions to the shelves: a picture for hand-typed games, and finding a
 * BGG game by name instead of pasting its address.
 *
 * Both apply in three places — a member's own library, an admin viewing
 * somebody else's, and the club shelf — so most checks run against more than
 * one of them.
 *
 * NO NETWORK HERE, and that takes care: this harness ships a dummy BGG code, so
 * bgg_configured() is TRUE by default and a search would really call out. The
 * one test that reaches the search handler with a non-empty query blanks the
 * code first, which short-circuits before any fetch. What is worth pinning is
 * the routing and the messages anyway, not BGG's answers. */
require __DIR__ . '/harness.php';
tg_setup();
// library.php is already loaded by bootstrap (the header asks library_enabled()
// on every page), so requiring it again here would redeclare its functions.

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('lxadm@t.pl','x','LxAdmin',1)");
$lxAdmin = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('lxmem@t.pl','x','LxMember',0)");
$lxMember = (int)db()->lastInsertId();

tg_set_opt('club_library', '1');
tg_set_opt('club_shelf', '1');      // the club shelf tab is gated on its own option
options_load();

// Two admin-uploaded pictures to choose between.
db_run("INSERT INTO predefined_thumbnails (filename) VALUES ('thumbnails/lx-one.png')");
db_run("INSERT INTO predefined_thumbnails (filename) VALUES ('thumbnails/lx-two.png')");

section('the manual add form offers the admin\'s pictures');
$lxForm = tg_get($lxMember, 'my_library.php', []);
ok(strpos($lxForm, 'name="thumbnail"') !== false, 'the picker is on the member\'s form');
ok(strpos($lxForm, 'thumbnails/lx-one.png') !== false, 'showing an uploaded picture');
$lxShelf = tg_get($lxAdmin, 'admin.php', ['tab' => 'club_shelf']);
ok(strpos($lxShelf, 'name="thumbnail"') !== false, 'and on the club shelf form');
ok(strpos($lxShelf, 'thumbnails/lx-two.png') !== false, 'showing the uploads there too');

section('a chosen picture is stored');
tg_page($lxMember, 'my_library.php', [],
        ['action' => 'add_manual', 'name' => 'LxPainted', 'year' => 2020,
         'thumbnail' => 'thumbnails/lx-one.png']);
ok(db_val("SELECT thumbnail FROM library_games WHERE name = 'LxPainted'") === 'thumbnails/lx-one.png',
   'the member\'s game keeps the picture');
tg_page($lxAdmin, 'admin.php', ['tab' => 'club_shelf'],
        ['action' => 'add_manual', 'name' => 'LxClubPainted', 'thumbnail' => 'thumbnails/lx-two.png']);
ok(db_val("SELECT thumbnail FROM club_library_games WHERE name = 'LxClubPainted'") === 'thumbnails/lx-two.png',
   'and so does the club\'s');

section('choosing "none" stores nothing, rather than an empty string');
tg_page($lxMember, 'my_library.php', [],
        ['action' => 'add_manual', 'name' => 'LxPlain', 'thumbnail' => '']);
ok(db_val("SELECT thumbnail FROM library_games WHERE name = 'LxPlain'") === null,
   'no picture means NULL');

section('a picture the admin never uploaded is refused');
/* The radio group is only a suggestion — what arrives is whatever was posted.
 * An off-site URL here would put someone else's image on a club's page, so the
 * answer is checked against the uploads rather than trusted. */
tg_page($lxMember, 'my_library.php', [],
        ['action' => 'add_manual', 'name' => 'LxEvil', 'thumbnail' => 'https://elsewhere.example/tracker.png']);
ok(db_val("SELECT thumbnail FROM library_games WHERE name = 'LxEvil'") === null,
   'an off-site URL is dropped, not stored');
tg_page($lxMember, 'my_library.php', [],
        ['action' => 'add_manual', 'name' => 'LxTraversal', 'thumbnail' => '../config.php']);
ok(db_val("SELECT thumbnail FROM library_games WHERE name = 'LxTraversal'") === null,
   'and so is a path that climbs out of the thumbnails folder');
tg_page($lxAdmin, 'admin.php', ['tab' => 'club_shelf'],
        ['action' => 'add_manual', 'name' => 'LxClubEvil', 'thumbnail' => 'https://elsewhere.example/x.png']);
ok(db_val("SELECT thumbnail FROM club_library_games WHERE name = 'LxClubEvil'") === null,
   'the club shelf applies the same rule');
/* The game itself is still added — a bad picture is not a reason to lose the
 * entry, and the only way to send one is to build the POST by hand. */
ok((int)db_val("SELECT COUNT(*) FROM library_games WHERE name = 'LxEvil'") === 1,
   'the game is still added, just without the picture');

section('the same rule guards the GAME forms, not just the shelves');
/* The picker exists on the manual add-game and edit-game forms too, and those
 * stored whatever was posted. A hand-built POST there could put an off-site
 * image on a club's front page, so all of them check now. */
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('LxEv',1,'lxtok')");
$lxEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($lxEvent,'1','2026-08-01','10:00','22:00')");
$lxDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($lxEvent,$lxDay,1)");
$lxTable = (int)db()->lastInsertId();

tg_page($lxMember, 'add_game.php', ['table' => $lxTable],
        ['mode' => 'save', 'table' => $lxTable, 'source' => 'manual',
         'name' => 'LxGameEvil', 'start_time' => '12:00', 'length_minutes' => 60,
         'weight' => 2, 'max_players' => 4, 'brings_name' => 'LxMember',
         'thumbnail' => 'https://elsewhere.example/tracker.png']);
ok(db_val("SELECT thumbnail FROM games WHERE name = 'LxGameEvil'") === null,
   'add_game.php drops an off-site picture on a manual game');

tg_page($lxMember, 'add_game.php', ['table' => $lxTable],
        ['mode' => 'save', 'table' => $lxTable, 'source' => 'manual',
         'name' => 'LxGameGood', 'start_time' => '14:00', 'length_minutes' => 60,
         'weight' => 2, 'max_players' => 4, 'brings_name' => 'LxMember',
         'thumbnail' => 'thumbnails/lx-one.png']);
ok(db_val("SELECT thumbnail FROM games WHERE name = 'LxGameGood'") === 'thumbnails/lx-one.png',
   'while a real upload still goes through');

/* A BGG game's thumbnail is BGG's own image URL in a hidden field, so the
 * check must NOT touch it — that would strip the art off every BGG game. */
tg_page($lxMember, 'add_game.php', ['table' => $lxTable],
        ['mode' => 'save', 'table' => $lxTable, 'source' => 'bgg', 'bgg_id' => 13,
         'name' => 'LxGameBgg', 'start_time' => '16:00', 'length_minutes' => 60,
         'weight' => 2, 'max_players' => 4, 'brings_name' => 'LxMember',
         'thumbnail' => 'https://cf.geekdo-images.example/abc.png']);
ok(db_val("SELECT thumbnail FROM games WHERE name = 'LxGameBgg'") === 'https://cf.geekdo-images.example/abc.png',
   'but a BGG game keeps its own image URL');

section('editing keeps a picture the admin has since deleted');
/* The fallback is the stored value, not "none": removing a thumbnail from the
 * library must not strip it off the games already using it the next time
 * somebody re-saves one. */
$lxGid = (int)db_val("SELECT id FROM games WHERE name = 'LxGameGood'");
db_run("DELETE FROM predefined_thumbnails WHERE filename = 'thumbnails/lx-one.png'");
tg_page($lxMember, 'edit_game.php', ['game' => $lxGid],
        ['action' => 'save', 'game' => $lxGid, 'name' => 'LxGameGood',
         'start_time' => '14:00', 'length_minutes' => 60, 'weight' => 2,
         'max_players' => 4, 'thumbnail' => 'thumbnails/lx-one.png']);
ok(db_val("SELECT thumbnail FROM games WHERE id = ?", [$lxGid]) === 'thumbnails/lx-one.png',
   'the game keeps its picture after the upload was deleted');
// Restore it for the checks below.
db_run("INSERT INTO predefined_thumbnails (filename) VALUES ('thumbnails/lx-one.png')");

section('thumbnail_is_predefined() is the rule, stated once');
ok(thumbnail_is_predefined('thumbnails/lx-one.png') === true, 'an upload passes');
ok(thumbnail_is_predefined('') === true, '"none" passes — it is the picker\'s first option');
ok(thumbnail_is_predefined('thumbnails/never-uploaded.png') === false, 'an unknown file does not');
ok(thumbnail_is_predefined('https://elsewhere.example/x.png') === false, 'nor does a URL');

section('the search-by-name entry point is offered');
ok(strpos($lxForm, 'value="search_bgg"') !== false, 'the member\'s shelf offers a search');
ok(strpos($lxForm, 'name="q"') !== false, 'with a box to type a title into');
ok(strpos($lxShelf, 'value="search_bgg"') !== false, 'and so does the club shelf');

section('searching with nothing typed says so');
/* Three different reasons for an empty list need three different messages —
 * the same distinction the add-game search makes. */
$lxEmpty = tg_page($lxMember, 'my_library.php', [], ['action' => 'search_bgg', 'q' => '']);
ok(strpos($lxEmpty, e(t('addgame_search_empty'))) !== false,
   'an empty search is called an empty search');

section('with no BGG code, that is what it says');
/* Blank the code so the handler short-circuits instead of calling BGG — the
 * suite must not depend on the network. A missing code must also not read as
 * "no such game", which is the distinction being checked. */
tg_set_opt('bgg_api_code', '');
options_load();
$lxNoKey = tg_page($lxMember, 'my_library.php', [], ['action' => 'search_bgg', 'q' => 'Catan']);
ok(strpos($lxNoKey, e(t('addgame_search_nokey'))) !== false,
   'a missing API code is reported as a missing API code');
ok(strpos($lxNoKey, e(t('addgame_search_none'))) === false,
   'and NOT as "nothing found"');

section('an admin searching on a member\'s behalf stays on that member');
$lxOnBehalf = tg_page($lxAdmin, 'my_library.php', ['user' => $lxMember],
                      ['action' => 'search_bgg', 'q' => 'Catan', 'user' => $lxMember]);
ok(strpos($lxOnBehalf, 'my_library.php?user=' . $lxMember) !== false,
   'the way back returns to their library, not the admin\'s');
/* The member id also rides in every hit's form, so pressing one adds to THEIR
 * shelf. Pinned on the template rather than the rendered page: with no BGG code
 * there are no hits to inspect, and fetching some would mean a network call. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/templates/light/lib_bgg_search.php'),
          '<?= $csrf ?><?= $uid_field ?>') !== false,
   'and each hit carries the member id beside the CSRF field');

section('a hit posts the id into the ordinary add path');
/* The searched and the pasted routes converge: a hit sends action=add_bgg with
 * a bare id, which is what library_entry_from_bgg_input() already accepts. So
 * the edition chooser and every other rule apply to both without a second
 * implementation. */
$lxTpl = file_get_contents(TG_APP_ROOT . '/templates/light/lib_bgg_search.php');
ok(strpos($lxTpl, 'value="add_bgg"') !== false, 'each hit posts the ordinary add action');
ok(strpos($lxTpl, 'name="bgg"') !== false, 'with the id in the field a pasted link fills');
ok(strpos($lxTpl, '$csrf') !== false, 'and behind the CSRF check, since adding is a POST');

tg_result();
