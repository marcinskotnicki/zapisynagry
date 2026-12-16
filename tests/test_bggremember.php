<?php
/* The BGG link a collection was synced from is remembered and pre-filled.
 *
 *   - a member's library: on their account (users.bgg_collection), even when
 *     an admin runs the sync for them — it is the LIBRARY's link;
 *   - the club shelf: in the club_bgg_collection setting;
 *   - remembered as typed, as soon as it is a usable BGG user — even when BGG
 *     then fails to answer (as it always does here: no outbound network), so a
 *     retry does not mean finding it again; something unusable is not stored.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
tg_set_opt('club_library', '1');
tg_set_opt('club_shelf', '1');

$link = 'https://boardgamegeek.com/collection/user/AlaGra?own=1';
$val = function ($html, $id) {
    return preg_match('/<input type="text" id="' . $id . '" name="bgg_user"[^>]*value="([^"]*)"/', $html, $m) ? html_entity_decode($m[1]) : null;
};

section('the schema');
$fresh = new PDO('sqlite::memory:');
$fresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$uc = array_column($fresh->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
ok(in_array('bgg_collection', $uc, true), 'users.bgg_collection exists');
ok($fresh->query("SELECT value FROM options WHERE key = 'club_bgg_collection'")->fetchColumn() === '', 'club_bgg_collection, empty to begin with');

section("a member's library");
ok($val(tg_get($alaId, 'my_library.php'), 'bgg_user') === '', 'nothing filled in before the first sync');
tg_page($alaId, 'my_library.php', [], ['action' => 'sync', 'mode' => 'add', 'bgg_user' => "  $link  "]);
ok(db_val("SELECT bgg_collection FROM users WHERE id = $alaId") === $link, 'synced (BGG did not even answer): the link is remembered, as typed, trimmed');
ok($val(tg_get($alaId, 'my_library.php'), 'bgg_user') === $link, 'and filled in next time');
tg_page($alaId, 'my_library.php', [], ['action' => 'sync', 'mode' => 'add', 'bgg_user' => 'AlaNowa']);
ok(db_val("SELECT bgg_collection FROM users WHERE id = $alaId") === 'AlaNowa', 'a new one (a bare username) replaces it');
tg_page($alaId, 'my_library.php', [], ['action' => 'sync', 'mode' => 'add', 'bgg_user' => 'not a <bgg> link!']);
ok(db_val("SELECT bgg_collection FROM users WHERE id = $alaId") === 'AlaNowa', 'something that is not a BGG user is not stored over it');
ok($val(tg_get($alaId, 'my_library.php'), 'bgg_user') === 'AlaNowa', '(the last good one stays filled in)');

tg_page($adminId, 'my_library.php', ['user' => $alaId], ['action' => 'sync', 'mode' => 'add', 'user' => $alaId, 'bgg_user' => $link]);
ok(db_val("SELECT bgg_collection FROM users WHERE id = $alaId") === $link, "an admin syncing Ala's library: saved on Ala's account");
ok(db_val("SELECT bgg_collection FROM users WHERE id = $adminId") === null, "not on the admin's own");
ok($val(tg_get($adminId, 'my_library.php', ['user' => $alaId]), 'bgg_user') === $link, "and Ala's link is what the admin sees there");
ok($val(tg_get($adminId, 'my_library.php'), 'bgg_user') === '', "while the admin's own library stays empty");

section('the club shelf');
ok($val(tg_get($adminId, 'admin.php', ['tab' => 'club_shelf']), 'cs_bgg_user') === '', 'nothing filled in before the first sync');
$clubLink = 'https://boardgamegeek.com/profile/KlubPlanszowy';
tg_page($adminId, 'admin.php', ['tab' => 'club_shelf'], ['action' => 'sync', 'mode' => 'add', 'bgg_user' => $clubLink]);
ok(db_val("SELECT value FROM options WHERE key = 'club_bgg_collection'") === $clubLink, 'synced: remembered in the club setting');
ok($val(tg_get($adminId, 'admin.php', ['tab' => 'club_shelf']), 'cs_bgg_user') === $clubLink, 'and filled in next time');
ok(db_val("SELECT bgg_collection FROM users WHERE id = $adminId") === null, "(it is the club's, not the admin's own library link)");
tg_page($adminId, 'admin.php', ['tab' => 'club_shelf'], ['action' => 'sync', 'mode' => 'add', 'bgg_user' => '"><script>']);
ok(db_val("SELECT value FROM options WHERE key = 'club_bgg_collection'") === $clubLink, 'an unusable entry does not replace it');
db_run("UPDATE options SET value = ? WHERE key = 'club_bgg_collection'", ['https://boardgamegeek.com/user/a"b']);
$h = tg_get($adminId, 'admin.php', ['tab' => 'club_shelf']);
ok(strpos($h, 'value="https://boardgamegeek.com/user/a&quot;b"') !== false, 'a stored value is escaped in the form');

tg_result();
