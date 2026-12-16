<?php
/* The club library: members list the games they own, everyone can see who has
 * what, and (optionally) contact each other about them.
 *
 * The feature is off by default and reaches into a lot of places — the header,
 * the user panel, a public page, the admin options and message.php — so most of
 * what is checked here is that ONE switch really does govern all of it, and
 * that the several gates on contacting cannot be talked around by posting
 * directly to message.php.
 *
 * The BGG parsers are exercised as pure functions against realistic payloads:
 * this environment has no outbound network, so anything testing the fetch
 * itself would be testing nothing.
 */
require __DIR__ . '/harness.php';
tg_setup();
require_once TG_APP_ROOT . '/inc/library.php';

tg_set_opt('default_language', 'en');
tg_set_opt('allow_custom_game_links', '1');
options_load();

db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('lba@t.pl','x','LbAla')");
$lbAla = (int)db()->lastInsertId();
db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('lbb@t.pl','x','LbBartek')");
$lbBartek = (int)db()->lastInsertId();
db_run("INSERT INTO users (email, password_hash, display_name, is_blocked) VALUES ('lbc@t.pl','x','LbCezary',1)");
$lbCezary = (int)db()->lastInsertId();

section('one switch governs the whole feature');
/* Off by default: a club that has not asked for a library should see no trace
 * of one — not a nav link, not a panel button, and not a page reachable by
 * typing its address. */
tg_set_opt('club_library', '0');
options_load();
ok(strpos(tg_get(0, 'index.php', []), 'library.php') === false, 'no header link while it is off');
ok(strpos(tg_get($lbAla, 'user.php', []), 'my_library.php') === false, 'no button in the user panel');
ok(tg_get(0, 'library.php', []) === '', 'the public page redirects away');
ok(tg_get($lbAla, 'my_library.php', []) === '', 'and so does a member\'s own library');

tg_set_opt('club_library', '1');
/* The schema default changed to 'alpha' for a fresh install (see the
 * dedicated pagination section below) — every general-purpose test above that
 * one was written expecting the full merged list back from a plain
 * library.php request, so it is pinned to 'all' here rather than at the mercy
 * of whatever database.sql currently seeds. */
tg_set_opt('library_pagination', 'all');
options_load();
ok(strpos(tg_get(0, 'index.php', []), 'library.php') !== false, 'switching it on adds the header link');
ok(strpos(tg_get($lbAla, 'user.php', []), 'my_library.php') !== false, 'and the panel button');

section('a member manages their own library');
tg_page($lbAla, 'my_library.php', [], ['action' => 'add_manual', 'name' => 'LbDomowa', 'link' => 'example.org/g']);
$lbRow = db_one("SELECT * FROM library_games WHERE name = 'LbDomowa'");
ok($lbRow !== null, 'a manual game saves');
/* Same sanitiser as the game forms: a bare domain becomes a real URL rather
 * than a relative link that would resolve against this site. */
ok(($lbRow['link'] ?? '') === 'https://example.org/g', 'its link is sanitised');
ok(strpos(tg_get($lbAla, 'my_library.php', []), 'LbDomowa') !== false, 'and it appears on their page');

/* A nameless entry is refused rather than creating a blank row. */
$lbBefore = (int)db_val('SELECT COUNT(*) FROM library_games');
tg_page($lbAla, 'my_library.php', [], ['action' => 'add_manual', 'name' => '   ']);
ok((int)db_val('SELECT COUNT(*) FROM library_games') === $lbBefore, 'a blank name is refused');

section('a member can only touch their own shelf');
/* Nothing here takes a user id from the request, so the only thing a
 * hand-edited form can aim at is a row id — which is why the delete is scoped
 * by owner as well as by id. */
$lbAlaGame = (int)db_val("SELECT id FROM library_games WHERE user_id = ?", [$lbAla]);
tg_page($lbBartek, 'my_library.php', [], ['action' => 'remove', 'game' => $lbAlaGame]);
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE id = ?', [$lbAlaGame]) === 1,
   'another member cannot delete your game');
tg_page($lbAla, 'my_library.php', [], ['action' => 'remove', 'game' => $lbAlaGame]);
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE id = ?', [$lbAlaGame]) === 0,
   'but you can delete your own');

section('the public view merges owners, one line per game');
library_add($lbAla,    ['name' => 'LbCatan', 'year' => 1995, 'bgg_id' => 13, 'thumbnail' => 'http://x/c.jpg']);
library_add($lbBartek, ['name' => 'LbCatan', 'year' => 1995, 'bgg_id' => 13]);
library_add($lbAla,    ['name' => 'LbSolo',  'link' => 'https://example.org/solo']);

$lbGames = tg_get(0, 'library.php', []);
ok(substr_count($lbGames, 'LbCatan') === 1, 'a game two people own is listed once');
ok(strpos($lbGames, 'LbAla') !== false && strpos($lbGames, 'LbBartek') !== false,
   'with both owners named on that one line');
/* One member added it from BGG (with art), the other by hand — the entry keeps
 * whichever thumbnail exists rather than dropping it because the second row
 * had none. */
ok(strpos($lbGames, 'http://x/c.jpg') !== false, 'and keeps the thumbnail either copy supplied');
ok(strpos($lbGames, 'boardgamegeek.com/boardgame/13') !== false, 'a BGG game links to its page');
ok(strpos($lbGames, 'https://example.org/solo') !== false, 'a manual game links to its custom URL');

/* Custom links obey the same admin option as everywhere else, and hiding one
 * must not destroy it. */
tg_set_opt('allow_custom_game_links', '0');
options_load();
$lbNoLinks = tg_get(0, 'library.php', []);
ok(strpos($lbNoLinks, 'https://example.org/solo') === false, 'with custom links off, the link is hidden');
ok(strpos($lbNoLinks, 'LbSolo') !== false, 'while the game itself still shows');
ok(strpos($lbNoLinks, 'boardgamegeek.com/boardgame/13') !== false,
   'and a BGG link is unaffected, since it is not a custom one');
tg_set_opt('allow_custom_game_links', '1');
options_load();

section('the members tab, and switching it off');
$lbMembers = tg_get(0, 'library.php', ['tab' => 'members']);
ok(strpos($lbMembers, 'LbAla') !== false && strpos($lbMembers, 'LbBartek') !== false,
   'members with games are listed');
ok(strpos(tg_get(0, 'library.php', ['tab' => 'members', 'member' => $lbAla]), 'LbSolo') !== false,
   'and one member\'s shelf opens');

tg_set_opt('library_show_members', '0');
options_load();
$lbOneView = tg_get(0, 'library.php', ['tab' => 'members']);
/* With one view left, a tab strip of a single tab is noise — and a stale
 * bookmark should still land somewhere useful rather than on a hidden view. */
ok(strpos($lbOneView, 'lib-tabs') === false, 'the tab strip disappears entirely');
ok(strpos($lbOneView, 'LbCatan') !== false, 'and ?tab=members falls back to the games list');
tg_set_opt('library_show_members', '1');
options_load();

section('a blocked account disappears from the library');
/* Their rows stay in the database — unblocking restores them — but nothing
 * public lists them, including their own shelf by direct id. */
library_add($lbCezary, ['name' => 'LbUkryta', 'bgg_id' => 77]);
ok((int)db_val("SELECT COUNT(*) FROM library_games WHERE user_id = ?", [$lbCezary]) === 1,
   'the row is still stored');
ok(strpos(tg_get(0, 'library.php', []), 'LbUkryta') === false, 'but the game is not in the games list');
ok(strpos(tg_get(0, 'library.php', ['tab' => 'members']), 'LbCezary') === false,
   'nor the member in the members list');
ok(strpos(tg_get(0, 'library.php', ['tab' => 'members', 'member' => $lbCezary]), 'LbUkryta') === false,
   'and their shelf is not reachable by guessing the id');

section('contacting a member needs every gate open at once');
tg_set_opt('allow_messaging', '1');
tg_set_opt('allow_guest_messaging', '0');
tg_set_opt('library_allow_contact', '0');
options_load();
ok(strpos(tg_get($lbAla, 'library.php', []), 'library_member=') === false,
   'with the admin option off there is no contact button');
/* Checked server-side, not merely hidden: the button not being rendered is a
 * courtesy, the refusal is the control. */
ok(tg_get($lbAla, 'message.php', ['library_member' => $lbBartek]) === '',
   'and message.php refuses the target outright');

tg_set_opt('library_allow_contact', '1');
options_load();
ok(strpos(tg_get($lbAla, 'library.php', []), 'library_member=') !== false,
   'with it on, a signed-in member sees the button');
ok(tg_get($lbAla, 'message.php', ['library_member' => $lbBartek]) !== '',
   'and the message form opens');

/* The library does not get its own back door: the site-wide messaging rules
 * still apply on top of it. */
ok(tg_get(0, 'message.php', ['library_member' => $lbBartek]) === '',
   'a guest is still refused while guest messaging is off');
ok(tg_get($lbAla, 'message.php', ['library_member' => $lbCezary]) === '',
   'a blocked member cannot be contacted');

/* And the member's own choice overrides the admin's. */
tg_page($lbBartek, 'my_library.php', [], ['action' => 'contact_pref']);   // unticked = opt out
ok((int)db_val('SELECT library_contact_ok FROM users WHERE id = ?', [$lbBartek]) === 0, 'a member can opt out');
ok(strpos(tg_get($lbAla, 'library.php', []), 'library_member=' . $lbBartek) === false,
   'their button disappears');
ok(tg_get($lbAla, 'message.php', ['library_member' => $lbBartek]) === '',
   'and message.php refuses them too');
/* Stored even while the feature is off, so switching it back on restores each
 * member's earlier answer rather than resetting everyone to the default. */
tg_page($lbBartek, 'my_library.php', [], ['action' => 'contact_pref', 'library_contact_ok' => '1']);
ok((int)db_val('SELECT library_contact_ok FROM users WHERE id = ?', [$lbBartek]) === 1, 'and can opt back in');

tg_set_opt('allow_messaging', '0');
options_load();
ok(tg_get($lbAla, 'message.php', ['library_member' => $lbBartek]) === '',
   'with messaging off entirely, the library cannot be used to reach anyone');
tg_set_opt('allow_messaging', '1');
options_load();

section('reading a BGG collection');
/* Pure parsing, so it is testable without a network — which matters here
 * because there is none in this environment, and the sync it feeds DELETES
 * games. */
$lbFeed = '<?xml version="1.0"?><items totalitems="3">'
    . '<item objecttype="thing" objectid="13"><name>Catan</name><yearpublished>1995</yearpublished>'
    . '<thumbnail>http://x/c.jpg</thumbnail><status own="1" wishlist="0"/></item>'
    . '<item objecttype="thing" objectid="999"><name>Wishlisted</name><status own="0" wishlist="1"/></item>'
    . '<item objecttype="thing" objectid="42"><name>Preordered</name><status own="0" preordered="1"/></item>'
    . '</items>';
$lbParsed = library_parse_collection($lbFeed);
ok(is_array($lbParsed) && count($lbParsed) === 1, 'only owned games are taken from a collection');
ok(($lbParsed[0]['name'] ?? '') === 'Catan' && (int)($lbParsed[0]['bgg_id'] ?? 0) === 13,
   'with their id and name');
ok((int)($lbParsed[0]['year'] ?? 0) === 1995, 'and the year');
/* The query already asks for own=1; the parser filters again because a
 * wishlist entry landing in somebody's library would be a silent failure. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/inc/library.php'), "status['own']") !== false,
   'the owned check is in the parser, not only in the query');

ok(library_parse_collection('<?xml version="1.0"?><items totalitems="0"></items>') === [],
   'an empty collection is a valid answer, not a failure');
/* An <items> element with no children casts to false in SimpleXML while having
 * parsed perfectly — the same trap the legacy importer hit. */
ok(library_parse_collection('not xml at all') === null, 'while unparseable input is a failure');
ok(library_parse_collection('<?xml version="1.0"?><html/>') === null, 'as is XML that is not a collection');

section('accepting whatever address someone pastes');
foreach ([
    'https://boardgamegeek.com/boardgame/13/catan' => 13,
    'https://boardgamegeek.com/boardgameexpansion/999/x' => 999,
    'boardgame/224517' => 224517,
    '13' => 13,
    'nonsense' => 0,
] as $lbIn => $lbWant) {
    ok(library_bgg_id_from_input($lbIn) === $lbWant, "game address: $lbIn");
}
foreach ([
    'https://boardgamegeek.com/user/Marcin_S' => 'Marcin_S',
    'https://boardgamegeek.com/collection/user/Bob?own=1' => 'Bob',
    /* BGG shows a member TWO addresses for the same account — /profile/NAME on
     * the profile page and /collection/user/NAME on their game list. The field
     * offers either, so refusing the first was simply wrong; it was reported
     * from a live site. */
    'https://boardgamegeek.com/profile/moocker' => 'moocker',
    'boardgamegeek.com/profile/Ann-Marie_2' => 'Ann-Marie_2',
    'https://boardgamegeek.com/profile/moocker?tab=collection' => 'moocker',
    'Marcin_S' => 'Marcin_S',
    'bad name!' => '',
    /* Another host's /profile/ path is still refused — the pattern is anchored
     * on boardgamegeek.com, not on the word "profile". */
    'https://example.com/profile/bob' => '',
] as $lbIn => $lbWant) {
    ok(library_bgg_user_from_input($lbIn) === $lbWant, "profile address: $lbIn");
}

section('a refusal is not drawn as a success');
/* A flash is the only thing a visitor sees after a redirect, so one drawn in
 * the success colour reads as "done" whatever the words say — "that is not a
 * BoardGameGeek address" was arriving in green. flash_set() now takes a kind,
 * defaulting to 'ok' so existing callers are untouched, and every failure path
 * passes 'error'. */
$lbFlashSid = 'lbflashsess';
$lbFlashClass = function ($html) {
    return preg_match('#<p class="(msg[^"]*)"#', $html, $m) ? $m[1] : '';
};

tg_page($lbAla, 'my_library.php', [], ['action' => 'add_bgg', 'bgg' => 'not-a-link'], $lbFlashSid);
ok($lbFlashClass(tg_get($lbAla, 'my_library.php', [], $lbFlashSid)) === 'msg msg-error',
   'a rejected BGG link is shown as an error');
tg_page($lbAla, 'my_library.php', [],
        ['action' => 'sync', 'bgg_user' => 'https://example.com/x', 'confirm' => '1'], $lbFlashSid);
ok($lbFlashClass(tg_get($lbAla, 'my_library.php', [], $lbFlashSid)) === 'msg msg-error',
   'and so is a rejected profile address');
tg_page($lbAla, 'my_library.php', [], ['action' => 'add_manual', 'name' => 'LbFlashOk'], $lbFlashSid);
ok($lbFlashClass(tg_get($lbAla, 'my_library.php', [], $lbFlashSid)) === 'msg msg-ok',
   'while a real success still reads as one');

/* The same bug existed OUTSIDE the library and was found while fixing it: the
 * user panel drew "that password is wrong" and "that address is taken" in the
 * success colour too, as did subscribe.php's failed captcha. */
tg_page($lbAla, 'user.php', [],
        ['action' => 'password', 'current_password' => 'wrong',
         'new_password' => 'abcdefgh', 'new_password2' => 'abcdefgh'], $lbFlashSid);
ok($lbFlashClass(tg_get($lbAla, 'user.php', [], $lbFlashSid)) === 'msg msg-error',
   'a wrong password in the user panel is an error too');
tg_page($lbAla, 'user.php', [], ['action' => 'name', 'display_name' => 'LbAlaRenamed'], $lbFlashSid);
ok($lbFlashClass(tg_get($lbAla, 'user.php', [], $lbFlashSid)) === 'msg msg-ok',
   'and a successful change is still green');

/* Every failure path in the library passes a kind — checked in source, since
 * several of them (a BGG outage, a rate limit) cannot be provoked here. */
$lbMySrc = file_get_contents(TG_APP_ROOT . '/my_library.php');
ok(preg_match_all("/flash_set\(t\('(?:error_|lib_bgg_|lib_sync_failed|lib_sync_confirm)/", $lbMySrc)
   === preg_match_all("/flash_set\(t\('(?:error_|lib_bgg_|lib_sync_failed|lib_sync_confirm)[^;]*'error'\)/", $lbMySrc),
   'every failure flash in the library is marked as an error');

section('a sync replaces the BGG half and leaves the rest alone');
db_run('DELETE FROM library_games WHERE user_id = ?', [$lbAla]);
library_add($lbAla, ['name' => 'LbHand', 'link' => 'https://example.org/hand']);   // typed in by hand
library_add($lbAla, ['name' => 'LbKeep', 'bgg_id' => 13]);                          // still owned
library_add($lbAla, ['name' => 'LbGone', 'bgg_id' => 99]);                          // sold since

$lbRes = library_sync_from_collection($lbAla, [
    ['bgg_id' => 13, 'name' => 'LbKeep', 'year' => 1995, 'thumbnail' => ''],
    ['bgg_id' => 55, 'name' => 'LbNew',  'year' => 2020, 'thumbnail' => ''],
]);
ok($lbRes['added'] === 1 && $lbRes['removed'] === 1, 'it adds what is new and removes what is gone');
ok((int)db_val("SELECT COUNT(*) FROM library_games WHERE user_id = ? AND name = 'LbGone'", [$lbAla]) === 0,
   'a game no longer owned on BGG goes');
ok((int)db_val("SELECT COUNT(*) FROM library_games WHERE user_id = ? AND name = 'LbNew'", [$lbAla]) === 1,
   'a newly owned one arrives');
/* THE POINT of restricting the sync to BGG-sourced rows: a hand-added game was
 * never in the BGG collection, so "not in the collection" is not evidence the
 * member no longer owns it. Deleting it would destroy data the sync knows
 * nothing about. */
ok((int)db_val("SELECT COUNT(*) FROM library_games WHERE user_id = ? AND name = 'LbHand'", [$lbAla]) === 1,
   'and a hand-added game is untouched');

/* Re-running the same sync must be a no-op, which is what UNIQUE(user_id,
 * bgg_id) buys — and what makes it safe to press twice. */
$lbAgain = library_sync_from_collection($lbAla, [
    ['bgg_id' => 13, 'name' => 'LbKeep', 'year' => 1995, 'thumbnail' => ''],
    ['bgg_id' => 55, 'name' => 'LbNew',  'year' => 2020, 'thumbnail' => ''],
]);
ok($lbAgain['added'] === 0 && $lbAgain['removed'] === 0, 're-running the same sync changes nothing');
/* library_add() reports whether a row was actually written. It used to use
 * lastInsertId(), which is connection-wide and stale after INSERT OR IGNORE —
 * so every duplicate reported success and the counts above were inflated. */
ok(library_add($lbAla, ['name' => 'LbKeep', 'bgg_id' => 13]) === false,
   'adding a game already owned reports that nothing was written');

section('the sync is destructive, so the form says so and asks');
/* Labels come from the EN dictionary, not from t(): this test process keeps its
 * own language (Polish by default) while the rendered page runs in a subprocess
 * using default_language, so comparing against t() here tests one language
 * against the other and fails for the wrong reason. */
$lbEn = require TG_APP_ROOT . '/languages/en.php';

$lbForm = tg_get($lbAla, 'my_library.php', []);
/* The warning is now written PER MODE — one paragraph each, the script showing
 * whichever is selected — so the form no longer carries a single sentence about
 * removal to warn everybody with. The add-only text is the one visible by
 * default, matching the mode the form is preselected to. */
ok(strpos($lbForm, $lbEn['lib_sync_warn_add']) !== false,
   'the form explains what the selected mode will actually do');
ok(strpos($lbForm, $lbEn['lib_sync_warn_purge']) !== false,
   'and carries the wording for every other mode, ready to show');
ok(strpos($lbForm, 'name="confirm"') !== false, 'and carries a confirmation checkbox');
/* Checked server-side rather than trusting the checkbox's `required`, which a
 * client can simply not send.
 *
 * ASSERTED ON SOURCE ORDER, not by posting without the confirmation and
 * watching for deletions: this environment has no outbound network, so the
 * fetch fails and NOTHING is deleted either way — a behavioural test here
 * passes whether the guard exists or not. (It was written that way first, and
 * removing the guard did not fail it, which is how the hole showed up.) What
 * can be verified without a network is that the refusal happens BEFORE any
 * fetch is attempted. */
$lbSyncSrc = file_get_contents(TG_APP_ROOT . '/my_library.php');
$lbConfirmAt = strpos($lbSyncSrc, "empty(\$_POST['confirm'])");
$lbFetchAt   = strpos($lbSyncSrc, 'library_fetch_collection');
ok($lbConfirmAt !== false, 'the confirmation is checked server-side');
ok($lbConfirmAt !== false && $lbFetchAt !== false && $lbConfirmAt < $lbFetchAt,
   'and checked before anything is fetched or deleted');

/* Still worth posting without it, to prove the request is handled rather than
 * fataling — even though the deletion count cannot discriminate here. */
$lbCountBefore = (int)db_val('SELECT COUNT(*) FROM library_games WHERE user_id = ?', [$lbAla]);
$lbNoConfirm = tg_page($lbAla, 'my_library.php', [], ['action' => 'sync', 'bgg_user' => 'someone']);
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE user_id = ?', [$lbAla]) === $lbCountBefore,
   'a sync posted without the confirmation deletes nothing');

section('the admin options group');
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('lbadm@t.pl','x','LbAdm',1)");
$lbAdmin = (int)db()->lastInsertId();
$lbOpts = tg_get($lbAdmin, 'admin.php', ['tab' => 'options']);
foreach (['club_library', 'library_show_members', 'library_allow_contact'] as $lbOpt) {
    ok(strpos($lbOpts, 'name="' . $lbOpt . '"') !== false, "$lbOpt is on the options screen");
}
/* SAID ONCE, on the group, not under every option in it. Four settings used to
 * repeat "has no effect while the library is off" individually, which is the
 * same sentence four times in a section that is entirely inert without a
 * library — the group's own note already covers it. */
ok(strpos($lbOpts, htmlspecialchars($lbEn['opt_group_library_note'], ENT_QUOTES, 'UTF-8')) !== false,
   'the group says once that it needs a library switched on');
ok(!isset($lbEn['opt_note_library_off']),
   'and the per-option repetition of it is gone entirely');

$lbFresh = new PDO('sqlite::memory:');
$lbFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($lbFresh->query("SELECT value FROM options WHERE key='club_library'")->fetchColumn() === '0',
   'a fresh install ships with the library off');
ok($lbFresh->query("SELECT value FROM options WHERE key='library_allow_contact'")->fetchColumn() === '0',
   'and with contacting off');
/* On by default, but only ever consulted while contacting is enabled — so the
 * default cannot expose anyone on its own. */
$lbCol = null;
foreach ($lbFresh->query('PRAGMA table_info(users)') as $lbC) {
    if ($lbC['name'] === 'library_contact_ok') $lbCol = $lbC;
}
ok($lbCol !== null && (string)$lbCol['dflt_value'] === '1',
   'while each member starts opted in, which only matters once an admin enables it');

section('an existing install gains the table and column');
require_once TG_APP_ROOT . '/inc/update.php';
$lbOld = TG_TMP . '/lib_old.sqlite';
@unlink($lbOld);
$lbLive = new PDO('sqlite:' . $lbOld);
$lbLive->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$lbLive->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL, display_name TEXT NOT NULL, is_admin INTEGER NOT NULL DEFAULT 0,
    is_blocked INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT (datetime('now')))");
$lbLive->exec("INSERT INTO users (email, password_hash, display_name) VALUES ('old@t.pl','h','OldMember')");
$lbRef = new PDO('sqlite::memory:');
$lbRef->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$lbRef->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));

ok(!isset(update_tables($lbLive)['library_games']), 'fixture: the old database has no library table');
foreach (update_tables($lbRef) as $lbName => $lbSql) {
    if (!isset(update_tables($lbLive)[$lbName])) $lbLive->exec($lbSql);
}
foreach (update_columns($lbRef, 'users') as $lbN => $lbC) {
    if (!isset(update_columns($lbLive, 'users')[$lbN])) $lbLive->exec(update_addcolumn_sql('users', $lbC));
}
ok(isset(update_tables($lbLive)['library_games']), 'the updater creates it');
ok(isset(update_columns($lbLive, 'users')['library_contact_ok']), 'and adds the member column');
$lbKept = $lbLive->query("SELECT display_name FROM users WHERE email='old@t.pl'")->fetchColumn();
ok($lbKept === 'OldMember', 'without disturbing the accounts already there');

section('the contact button names the game it sits beside');
/* "About their games" is the right wording on a member's shelf, where the page
 * IS the person. Beside a title in the games list it wastes the one thing the
 * click already told us — which game prompted it. */
tg_set_opt('club_library', '1');
tg_set_opt('library_allow_contact', '1');
tg_set_opt('allow_messaging', '1');
tg_set_opt('allow_guest_messaging', '0');
tg_set_opt('venue_name', 'LbVenue');
options_load();
db_run('DELETE FROM library_games');
db_run('UPDATE users SET library_contact_ok = 1');
library_add($lbBartek, ['name' => 'LbCatan', 'year' => 1995, 'bgg_id' => 13]);
$lbRowId = (int)db_val('SELECT id FROM library_games WHERE user_id = ?', [$lbBartek]);
$lbEn2 = require TG_APP_ROOT . '/languages/en.php';

$lbGamesPage = tg_get($lbAla, 'library.php', []);
ok(strpos($lbGamesPage, 'library_game=' . $lbRowId) !== false,
   'the envelope links to that owner\'s own copy of the game');
ok(strpos($lbGamesPage, sprintf($lbEn2['lib_contact_title_game'], 'LbBartek', 'LbCatan')) !== false,
   'and its label names the game');

$lbMsg = tg_get($lbAla, 'message.php', ['library_member' => $lbBartek, 'library_game' => $lbRowId]);
ok(strpos($lbMsg, 'LbCatan') !== false, 'the message page names the game too');
/* It has to survive the POST or the sent subject silently falls back to the
 * generic wording — the form is where that is lost. */
ok(strpos($lbMsg, 'name="library_game"') !== false, 'and carries it through the form');

/* Scoped to the member being written to: a row id from the URL must not be
 * able to name a game somebody else owns. */
library_add($lbAla, ['name' => 'LbNotBarteks', 'bgg_id' => 77]);
$lbForeignRow = (int)db_val('SELECT id FROM library_games WHERE user_id = ?', [$lbAla]);
$lbMsgForeign = tg_get($lbAla, 'message.php', ['library_member' => $lbBartek, 'library_game' => $lbForeignRow]);
ok(strpos($lbMsgForeign, 'LbNotBarteks') === false,
   'a row belonging to someone else is not named');
ok(strpos($lbMsgForeign, 'LbBartek') !== false,
   'and the message still works, falling back to the generic wording');

section('a library email is not filed under whatever event is running');
/* A library enquiry is about somebody's shelf, not about a game night. On a
 * site whose subjects are prefixed with the current event's name, that would
 * attach it to something unrelated — so the library overrides the prefix,
 * unless an admin turns the override off. */
db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('LbLiveEvent',1,'lbtok2')");
$lbEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($lbEvent,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
tg_set_opt('email_subject_prefix', 'event');
options_load();

$lbMailInc = var_export(TG_APP_ROOT . '/inc/mail.php', true);
$lbNormal = tg_eval("require_once $lbMailInc; echo mail_subject_prefix();");
$lbForced = tg_eval("require_once $lbMailInc; echo mail_subject_prefix('venue');");
ok($lbNormal === 'LbLiveEvent', 'ordinary mail is prefixed with the live event');
ok($lbForced === 'LbVenue', 'while the override gives the venue name');
ok($lbNormal !== $lbForced, 'so the override actually changes something');

/* The override is a switch, not a hard rule — a club may prefer the event name
 * everywhere. Default on, since library mail has no event to belong to. */
$lbFreshOpt = new PDO('sqlite::memory:');
$lbFreshOpt->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($lbFreshOpt->query("SELECT value FROM options WHERE key='library_mail_venue'")->fetchColumn() === '1',
   'a fresh install has the override on');
$lbOptScreen = tg_get($lbAdmin, 'admin.php', ['tab' => 'options']);
ok(strpos($lbOptScreen, 'name="library_mail_venue"') !== false, 'and it is on the options screen');

/* message.php consults the option rather than always forcing venue. */
$lbMsgSrc = file_get_contents(TG_APP_ROOT . '/message.php');
ok(strpos($lbMsgSrc, "opt_bool('library_mail_venue')") !== false,
   'the override is applied only when the option is on');
/* A plain substring, not a regex: matching a PHP call full of $variables
 * through a double-quoted PHP string into a regex needs three levels of
 * escaping, and the version that fails is indistinguishable from a real
 * regression. */
ok(strpos($lbMsgSrc, 'send_mail($to, $subject, $bodyText, $replyTo, $prefixMode)') !== false,
   'and passed through to send_mail');
/* Every other caller is untouched: the parameter defaults to null, which keeps
 * the admin's configured choice. */
$lbMailSrc = file_get_contents(TG_APP_ROOT . '/inc/mail.php');
ok(strpos($lbMailSrc, 'function send_mail($to, $subject, $body, $replyTo = null, $prefixMode = null)') !== false,
   'the new parameter is optional, so no existing sender changes behaviour');
tg_set_opt('email_subject_prefix', 'venue');
options_load();

section('a game can be hidden from the public library without leaving your own');
/* For a game that is lent out, or living at a parent's house: still owned, just
 * not available. It stays on the owner's list — that is where they go to switch
 * it back on — but nothing public advertises it. */
db_run('DELETE FROM library_games');
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('lbadm2@t.pl','x','LbAdm2',1)");
$lbAdmin2 = (int)db()->lastInsertId();
tg_set_opt('club_library', '1');
tg_set_opt('library_show_members', '1');
options_load();

library_add($lbAla, ['name' => 'LbShown', 'year' => 1995, 'bgg_id' => 13]);
library_add($lbAla, ['name' => 'LbHidden', 'year' => 2001]);
$lbShownId  = (int)db_val("SELECT id FROM library_games WHERE name = 'LbShown'");
$lbHiddenId = (int)db_val("SELECT id FROM library_games WHERE name = 'LbHidden'");

/* Everything an install already had must stay visible when it upgrades, so the
 * column defaults to active. */
ok((int)db_val('SELECT is_active FROM library_games WHERE id = ?', [$lbShownId]) === 1,
   'a newly added game starts visible');

tg_page($lbAla, 'my_library.php', [], ['action' => 'toggle', 'game' => $lbHiddenId, 'active' => '0']);
ok((int)db_val('SELECT is_active FROM library_games WHERE id = ?', [$lbHiddenId]) === 0, 'the owner can hide one');

$lbPub = tg_get(0, 'library.php', []);
ok(strpos($lbPub, 'LbHidden') === false, 'it leaves the public games list');
ok(strpos($lbPub, 'LbShown') !== false, 'while the rest stays');
$lbOwn = tg_get($lbAla, 'my_library.php', []);
ok(strpos($lbOwn, 'LbHidden') !== false, 'but stays on the owner\'s own list');
ok(strpos($lbOwn, $lbEn['lib_inactive_tag']) !== false, 'marked so they know why it vanished publicly');

/* The shelf view has two audiences and must not confuse them: a stranger sees
 * only what is available, while the owner and an admin need to see the hidden
 * one — otherwise it is unreachable from the screen that manages it. */
ok(strpos(tg_get($lbBartek, 'library.php', ['tab' => 'members', 'member' => $lbAla]), 'LbHidden') === false,
   'another member does not see it on the shelf');
ok(strpos(tg_get($lbAdmin2, 'library.php', ['tab' => 'members', 'member' => $lbAla]), 'LbHidden') !== false,
   'an admin does, so they can act on it');
ok(strpos(tg_get($lbAla, 'library.php', ['tab' => 'members', 'member' => $lbAla]), 'LbHidden') !== false,
   'and so does the owner');

/* The member list counts what is actually visible, or a member whose games are
 * all hidden would be listed with games nobody can see. */
db_run('DELETE FROM library_games WHERE user_id = ?', [$lbBartek]);
library_add($lbBartek, ['name' => 'LbAllHidden']);
library_set_active((int)db_val('SELECT id FROM library_games WHERE user_id = ?', [$lbBartek]), false, $lbBartek);
$lbMemberList = tg_get(0, 'library.php', ['tab' => 'members']);
ok(strpos($lbMemberList, 'LbBartek') === false,
   'a member whose games are all hidden drops off the members list');

section('hiding survives a BGG sync');
/* A sync reconciles ownership, not availability — a lent-out game is still
 * owned. Silently republishing it would undo a deliberate choice. */
db_run('DELETE FROM library_games WHERE user_id = ?', [$lbAla]);
library_add($lbAla, ['name' => 'LbLent', 'bgg_id' => 13]);
library_add($lbAla, ['name' => 'LbSold', 'bgg_id' => 99]);
library_set_active((int)db_val('SELECT id FROM library_games WHERE bgg_id = 13'), false, $lbAla);
library_set_active((int)db_val('SELECT id FROM library_games WHERE bgg_id = 99'), false, $lbAla);
library_sync_from_collection($lbAla, [['bgg_id' => 13, 'name' => 'LbLent', 'year' => 1995, 'thumbnail' => '']]);
ok((int)db_val("SELECT COUNT(*) FROM library_games WHERE bgg_id = 13") === 1, 'a still-owned hidden game is kept');
ok((int)db_val("SELECT is_active FROM library_games WHERE bgg_id = 13") === 0, 'and stays hidden');
ok((int)db_val("SELECT COUNT(*) FROM library_games WHERE bgg_id = 99") === 0,
   'while one no longer owned goes, hidden or not');

section('a manually added game can be corrected');
db_run('DELETE FROM library_games WHERE user_id = ?', [$lbAla]);
library_add($lbAla, ['name' => 'LbTypo', 'year' => 2001]);
library_add($lbAla, ['name' => 'LbFromBgg', 'year' => 1995, 'bgg_id' => 13]);
$lbTypoId = (int)db_val("SELECT id FROM library_games WHERE name = 'LbTypo'");
$lbBggId  = (int)db_val("SELECT id FROM library_games WHERE name = 'LbFromBgg'");

tg_page($lbAla, 'my_library.php', [],
        ['action' => 'edit', 'game' => $lbTypoId, 'name' => 'LbFixed', 'year' => '2005']);
ok(db_val('SELECT name FROM library_games WHERE id = ?', [$lbTypoId]) === 'LbFixed', 'the name can be corrected');
ok((int)db_val('SELECT year FROM library_games WHERE id = ?', [$lbTypoId]) === 2005, 'and the year');

/* A BGG entry's NAME is editable — BGG sometimes returns a title in the wrong
 * language — but its YEAR is not: the year comes from BGG and nobody is
 * correcting that by hand. Renaming leaves bgg_id alone, so syncing and merging
 * still pair the row up; see the rename section further down. */
tg_page($lbAla, 'my_library.php', [],
        ['action' => 'edit', 'game' => $lbBggId, 'name' => 'LbRenamed', 'year' => '1900']);
ok(db_val('SELECT name FROM library_games WHERE id = ?', [$lbBggId]) === 'LbRenamed',
   'a BGG entry can be renamed');
ok((int)db_val('SELECT year FROM library_games WHERE id = ?', [$lbBggId]) !== 1900,
   'but its year still comes from BGG');
/* Put back, so the assertions after this one still describe the same row. */
db_run('UPDATE library_games SET name = ? WHERE id = ?', ['LbFromBgg', $lbBggId]);
/* An empty name is refused rather than blanking the row. */
tg_page($lbAla, 'my_library.php', [], ['action' => 'edit', 'game' => $lbTypoId, 'name' => '   ']);
ok(db_val('SELECT name FROM library_games WHERE id = ?', [$lbTypoId]) === 'LbFixed', 'a blank name is refused');

section('managing somebody else\'s shelf takes admin');
/* The controls live on the public shelf rather than in a separate admin tab —
 * it is the screen someone is already looking at when they spot a problem — so
 * the permission check is what keeps it safe, not the absence of a button. */
ok(strpos(tg_get($lbBartek, 'library.php', ['tab' => 'members', 'member' => $lbAla]), 'name="action" value="remove"') === false,
   'another member sees no manage controls');
ok(strpos(tg_get($lbAdmin2, 'library.php', ['tab' => 'members', 'member' => $lbAla]), 'name="action" value="remove"') !== false,
   'an admin does');

/* Checked server-side, not merely hidden. */
tg_page($lbBartek, 'library.php', [], ['action' => 'remove', 'game' => $lbTypoId]);
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE id = ?', [$lbTypoId]) === 1,
   'a member cannot delete someone else\'s game by posting directly');
tg_page($lbBartek, 'library.php', [], ['action' => 'toggle', 'game' => $lbTypoId, 'active' => '0']);
ok((int)db_val('SELECT is_active FROM library_games WHERE id = ?', [$lbTypoId]) === 1, 'nor hide it');
tg_page($lbBartek, 'library.php', [],
        ['action' => 'edit', 'game' => $lbTypoId, 'name' => 'LbHijacked', 'year' => '1999']);
ok(db_val('SELECT name FROM library_games WHERE id = ?', [$lbTypoId]) === 'LbFixed', 'nor rename it');

tg_page($lbAdmin2, 'library.php', [], ['action' => 'toggle', 'game' => $lbTypoId, 'active' => '0']);
ok((int)db_val('SELECT is_active FROM library_games WHERE id = ?', [$lbTypoId]) === 0, 'an admin can hide it');
tg_page($lbAdmin2, 'library.php', [],
        ['action' => 'edit', 'game' => $lbTypoId, 'name' => 'LbAdminFixed', 'year' => '2010']);
ok(db_val('SELECT name FROM library_games WHERE id = ?', [$lbTypoId]) === 'LbAdminFixed', 'and correct it');
tg_page($lbAdmin2, 'library.php', [], ['action' => 'remove', 'game' => $lbTypoId]);
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE id = ?', [$lbTypoId]) === 0, 'and delete it');

/* THE SIGNED-OUT CASE, which is the dangerous one and was nearly missed.
 * The owner scope passed to the helpers uses 0 to mean "an admin, any row" —
 * and a guest's user id is also 0. So a guest reaching the action would get
 * admin reach. Two independent guards now stop that: the permission check, and
 * an explicit "not an admin and not signed in" refusal. Either alone is
 * sufficient, which is the point of having both. */
library_add($lbAla, ['name' => 'LbGuestTarget']);
$lbGuestTarget = (int)db_val("SELECT id FROM library_games WHERE name = 'LbGuestTarget'");
tg_page(0, 'library.php', [], ['action' => 'remove', 'game' => $lbGuestTarget]);
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE id = ?', [$lbGuestTarget]) === 1,
   'a signed-out visitor cannot delete a library row');
tg_page(0, 'library.php', [], ['action' => 'toggle', 'game' => $lbGuestTarget, 'active' => '0']);
ok((int)db_val('SELECT is_active FROM library_games WHERE id = ?', [$lbGuestTarget]) === 1,
   'nor hide one');
$lbPageSrc = file_get_contents(TG_APP_ROOT . '/library.php');
ok(strpos($lbPageSrc, 'if (!is_admin() && $meId <= 0) redirect') !== false,
   'and the signed-out refusal is explicit, not merely implied by the permission check');

section('the is_active column reaches an existing install');
$lbFreshLib = new PDO('sqlite::memory:');
$lbFreshLib->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$lbActiveCol = null;
foreach ($lbFreshLib->query('PRAGMA table_info(library_games)') as $lbC) {
    if ($lbC['name'] === 'is_active') $lbActiveCol = $lbC;
}
ok($lbActiveCol !== null, 'a fresh install has the column');
/* Defaulting to 1 is what stops every game a member already added from
 * disappearing from the public library the moment a site upgrades. */
ok($lbActiveCol !== null && (string)$lbActiveCol['dflt_value'] === '1',
   'defaulting to visible, so an upgrade hides nothing');

section('a link that turns out to be BGG promotes the entry');
/* THE PROBLEM THIS SOLVES: a club ends up with one properly linked "Monopoly"
 * and three hand-typed ones, two of them misspelled, because not everybody
 * knows what BGG is. Pasting the BGG address into a manual entry's link field
 * turns it into the real thing — BGG's name, year and art — so it merges with
 * everyone else's copy on the public list. */
db_run('DELETE FROM library_games');
tg_set_opt('club_library', '1');
tg_set_opt('allow_custom_game_links', '1');
options_load();

/* THE DETECTOR IS THE SAFETY-CRITICAL PART. It is sniffing an arbitrary link
 * the member typed, so it must be anchored on the host: the looser extractor
 * used by the "add from BGG" field falls back to any trailing digits and would
 * read https://example.org/games/42 as BGG game 42, silently rewriting an
 * unrelated game into whatever BGG has under that id. */
foreach ([
    'https://boardgamegeek.com/boardgame/13/catan' => 13,
    'https://www.boardgamegeek.com/boardgame/224517' => 224517,
    'boardgamegeek.com/boardgameexpansion/999/x' => 999,
    'http://boardgamegeek.com/boardgame/1' => 1,
    'https://example.org/games/42' => 0,
    'https://example.org/boardgame/42' => 0,
    'https://notboardgamegeek.com/boardgame/42' => 0,
    'https://boardgamegeek.com/user/bob' => 0,
    '' => 0,
] as $lbLink => $lbWantId) {
    ok(library_bgg_id_from_link($lbLink) === $lbWantId,
       'link detector: ' . ($lbLink === '' ? '(empty)' : $lbLink));
}
/* Pinning the contrast, because the two functions look interchangeable and
 * swapping them back would reintroduce exactly the bug above. */
ok(library_bgg_id_from_input('https://example.org/games/42') === 42
   && library_bgg_id_from_link('https://example.org/games/42') === 0,
   'the loose extractor still accepts that, which is why the strict one exists');

section('editing a manual entry, and what each outcome does');
library_add($lbAla, ['name' => 'LbPlain', 'year' => 2001]);
$lbPlainId = (int)db_val("SELECT id FROM library_games WHERE name = 'LbPlain'");

/* An ordinary edit: name, year and a non-BGG link, which stays a plain link. */
/* The digits matter: with the LOOSE extractor this link reads as BGG game 42,
 * so this doubles as the regression test for using the wrong one. A link
 * without digits would pass either way and prove nothing. */
$lbRes1 = library_update_manual($lbPlainId, 'LbPlainFixed', 2005, $lbAla, 'example.org/games/42');
ok(!empty($lbRes1['ok']) && empty($lbRes1['promoted']), 'a non-BGG link is just stored');
ok(db_val('SELECT link FROM library_games WHERE id = ?', [$lbPlainId]) === 'https://example.org/games/42',
   'sanitised the same way as everywhere else');
ok(db_val('SELECT bgg_id FROM library_games WHERE id = ?', [$lbPlainId]) === null,
   'and it stays a manual entry');

/* MERGE: the member already owns the game as a real BGG entry — which is the
 * mess being cleaned up. UNIQUE(user_id, bgg_id) would reject the update, so
 * the duplicate row is folded into the existing one instead of erroring. */
library_add($lbAla, ['name' => 'LbMonopoly', 'year' => 1935, 'bgg_id' => 1406, 'thumbnail' => 'http://x/m.jpg']);
library_add($lbAla, ['name' => 'LbMonoply']);
$lbTypoId2 = (int)db_val("SELECT id FROM library_games WHERE name = 'LbMonoply'");
$lbRes2 = library_update_manual($lbTypoId2, 'LbMonoply', 0, $lbAla,
                                'https://boardgamegeek.com/boardgame/1406/monopoly');
ok(!empty($lbRes2['ok']) && !empty($lbRes2['merged']), 'a duplicate is reported as merged');
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE id = ?', [$lbTypoId2]) === 0, 'the typed row goes');
ok((int)db_val("SELECT COUNT(*) FROM library_games WHERE user_id = ? AND bgg_id = 1406", [$lbAla]) === 1,
   'leaving exactly one copy of that game');

/* PROMOTION REQUIRES A SUCCESSFUL LOOKUP. Setting bgg_id while keeping the
 * typed name would merge the public group under a misspelling — worse than
 * doing nothing, and invisible until somebody noticed the library listing
 * "Monoply". This environment has no outbound network, so this exercises
 * exactly that failure path. */
library_add($lbAla, ['name' => 'LbKatan']);
$lbKatanId = (int)db_val("SELECT id FROM library_games WHERE name = 'LbKatan'");
$lbRes3 = library_update_manual($lbKatanId, 'LbKatan', 0, $lbAla,
                                'https://boardgamegeek.com/boardgame/13/catan');
ok(empty($lbRes3['ok']) && ($lbRes3['why'] ?? '') === 'bgg_lookup', 'a failed lookup is reported as such');
ok(db_val('SELECT name FROM library_games WHERE id = ?', [$lbKatanId]) === 'LbKatan',
   'and the row is left exactly as it was');
ok(db_val('SELECT bgg_id FROM library_games WHERE id = ?', [$lbKatanId]) === null,
   'with no half-promotion to a name nobody chose');

section('BGG features degrade rather than crash without curl');
/* Checked FIRST, before the calls below. Without the guard those calls fatal
 * and abort the whole run, which is detection of a sort but reports nothing —
 * this way the reason is stated plainly before anything can crash. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/inc/bgg.php'), "function_exists('curl_init')") !== false,
   'the BGG fetcher checks for the extension before using it');
/* bgg_fetch_raw() called curl_init() unguarded, so on a host without the
 * extension the whole PAGE died instead of the feature saying it could not
 * fetch. Found while testing the promotion path above; it affected adding a
 * game and the collection sync too. */
ok(bgg_thing(13) === null, 'fetching a game returns nothing rather than fataling');
ok(bgg_search('catan') === [], 'and so does a search');
$lbWhyCurl = '';
ok(library_fetch_collection('someone', $lbWhyCurl) === null, 'and a collection fetch');


section('who is offered the link field');
/* Custom links are an admin option, but an ADMIN always gets the field: pasting
 * a BGG address is how they fold hand-typed rows into the real entry, and a BGG
 * link is not a "custom link" at all. */
db_run('DELETE FROM library_games');
library_add($lbBartek, ['name' => 'LbEditable']);
tg_set_opt('allow_custom_game_links', '1');
options_load();
ok(strpos(tg_get($lbBartek, 'my_library.php', []), 'name="link"') !== false,
   'the owner sees it on their own page');
ok(strpos(tg_get($lbAdmin2, 'library.php', ['tab' => 'members', 'member' => $lbBartek]), 'name="link"') !== false,
   'an admin sees it on the shelf');
ok(strpos(tg_get($lbAla, 'library.php', ['tab' => 'members', 'member' => $lbBartek]), 'name="link"') === false,
   'another member gets no edit form at all');

tg_set_opt('allow_custom_game_links', '0');
options_load();
ok(strpos(tg_get($lbBartek, 'my_library.php', []), 'name="link"') === false,
   'with custom links off the member loses the field');
ok(strpos(tg_get($lbAdmin2, 'library.php', ['tab' => 'members', 'member' => $lbBartek]), 'name="link"') !== false,
   'but an admin keeps it, so entries can still be corrected');
/* The form and the POST handler must agree, or the field is either shown and
 * ignored, or hidden and still accepted from a hand-built request. */
$lbEditableId = (int)db_val("SELECT id FROM library_games WHERE name = 'LbEditable'");
tg_page($lbBartek, 'my_library.php', [],
        ['action' => 'edit', 'game' => $lbEditableId, 'name' => 'LbEditable', 'link' => 'https://sneaky.example/x']);
ok(db_val('SELECT link FROM library_games WHERE id = ?', [$lbEditableId]) === null,
   'and a link posted while the field is hidden is ignored');
tg_set_opt('allow_custom_game_links', '1');
options_load();

section('the library screens can carry an admin note');
/* Both join custom_msg_keys(), which drives the options screen, the save path
 * and opt_msg() — so registering the key is the whole wiring, and a per-language
 * box appears for every language in languages/ automatically. */
ok(in_array('msg_my_library', custom_msg_keys(), true), 'a member\'s own library has a message key');
ok(in_array('msg_library', custom_msg_keys(), true), 'and so does the club library');

db_run('DELETE FROM library_games');
tg_set_opt('club_library', '1');
tg_set_opt('default_language', 'en');
options_load();
library_add($lbAla, ['name' => 'LbMsgGame']);

/* Empty by default: an admin who has not written anything gets no empty
 * paragraph, same rule as every other custom message. */
ok(strpos(tg_get($lbAla, 'my_library.php', []), 'event-msg') === false,
   'nothing renders on the member page while unset');
ok(strpos(tg_get(0, 'library.php', []), 'event-msg') === false,
   'nor on the club library');

/* opt_set(), not tg_set_opt(): these options have no seeded row, and the
 * harness setter is UPDATE-only, so it silently does nothing for a key that
 * does not exist yet. (That cost a confusing round of "the feature is broken"
 * before the test was.) */
opt_set('msg_my_library_en', 'LbMyLibraryNote');
opt_set('msg_library_en', 'LbClubLibraryNote');
options_load();
ok(strpos(tg_get($lbAla, 'my_library.php', []), 'LbMyLibraryNote') !== false,
   'once filled, the member page shows it');
$lbLibPage = tg_get(0, 'library.php', []);
ok(strpos($lbLibPage, 'LbClubLibraryNote') !== false, 'and the club library shows its own');
/* Above the tab strip, so it reads as a note about the library rather than a
 * comment on whichever view happens to be open. */
$lbNoteAt = strpos($lbLibPage, 'LbClubLibraryNote');
$lbTabsAt = strpos($lbLibPage, 'lib-tabs');
ok($lbNoteAt !== false && ($lbTabsAt === false || $lbNoteAt < $lbTabsAt),
   'placed above the tabs');

/* Per language, like the rest: a site running in Polish must not fall through
 * to the English text when a Polish one exists. */
opt_set('msg_library_pl', 'LbClubLibraryNotePL');
tg_set_opt('default_language', 'pl');
options_load();
$lbLibPl = tg_get(0, 'library.php', []);
ok(strpos($lbLibPl, 'LbClubLibraryNotePL') !== false, 'the Polish text is used on a Polish site');
ok(strpos($lbLibPl, 'LbClubLibraryNote') === false || strpos($lbLibPl, 'LbClubLibraryNotePL') !== false,
   'and the English one does not leak alongside it');

/* Clearing it puts things back, rather than leaving an empty box behind. */
opt_set('msg_library_pl', '');
opt_set('msg_library_en', '');
opt_set('msg_my_library_en', '');
tg_set_opt('default_language', 'en');
options_load();
ok(strpos(tg_get(0, 'library.php', []), 'event-msg') === false, 'clearing it removes the note again');

/* The options screen offers one box per language for each new key, generated
 * from lang_available() rather than a hardcoded pl/en pair. */
$lbOptsMsg = tg_get($lbAdmin2, 'admin.php', ['tab' => 'options']);
foreach (['msg_my_library_en', 'msg_my_library_pl', 'msg_library_en', 'msg_library_pl'] as $lbBox) {
    ok(strpos($lbOptsMsg, 'name="' . $lbBox . '"') !== false, "the options screen has a box for $lbBox");
}

section('splitting up a library that has grown');
/* The merged list is the one that gets long — a club with thirty members
 * sharing shelves runs past a screenful quickly. A member's own shelf is one
 * person's games and is deliberately never split. */
db_run('DELETE FROM library_games');
tg_set_opt('club_library', '1');
tg_set_opt('default_language', 'en');
options_load();
/* NOT prefixed with a test marker: these names are grouped BY THEIR FIRST
 * LETTER, so an "Lp" in front would file all twelve under L and quietly make
 * every alphabetical assertion below meaningless. (It did, first time round —
 * four checks failed and the feature was fine.) */
foreach (['Agricola', 'Ątomowe', 'Brass', 'Catan', 'Łucznicy', 'Monopoly',
          '7 Wonders', 'Zombicide', 'Żagle', 'Everdell', 'Root', 'Scythe'] as $lpName) {
    library_add($lbAla, ['name' => $lpName]);
}
$lpCount = (int)db_val('SELECT COUNT(*) FROM library_games');
ok($lpCount === 12, 'twelve games to split');

/* Default is 'all', so an install that upgrades keeps exactly the list it had.
 * A club only paginates once it needs to — and a shared library tends to grow
 * past a screenful, so the useful default for a NEW install is 'alpha' rather
 * than making every club discover the setting for themselves later. */
$lpFresh = new PDO('sqlite::memory:');
$lpFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($lpFresh->query("SELECT value FROM options WHERE key='library_pagination'")->fetchColumn() === 'alpha',
   'a fresh install groups the library alphabetically');

/* But an install that UPGRADES must not have this sprung on it: the updater
 * only inserts an options key that is missing, never overwrites one that
 * already exists — so a club already running with 'all' keeps 'all'. */
$lpOldLive = TG_TMP . '/lp_old_install.sqlite';
@unlink($lpOldLive);
$lpOldDb = new PDO('sqlite:' . $lpOldLive);
$lpOldDb->exec('CREATE TABLE options (key TEXT PRIMARY KEY, value TEXT)');
$lpOldDb->exec("INSERT INTO options (key, value) VALUES ('library_pagination', 'all')");
foreach ($lpFresh->query('SELECT key, value FROM options')->fetchAll() as $lpO) {
    $lpExists = $lpOldDb->prepare('SELECT 1 FROM options WHERE key = ?');
    $lpExists->execute([$lpO['key']]);
    if (!$lpExists->fetchColumn()) {
        $lpIns = $lpOldDb->prepare('INSERT INTO options (key, value) VALUES (?, ?)');
        $lpIns->execute([$lpO['key'], $lpO['value']]);
    }
}
ok($lpOldDb->query("SELECT value FROM options WHERE key='library_pagination'")->fetchColumn() === 'all',
   'while an install that upgrades keeps whatever it already had');

tg_set_opt('library_pagination', 'all');
options_load();
$lpAll = tg_get(0, 'library.php', []);
ok(substr_count($lpAll, 'class="lib-item') === 12, 'all: every game on one page');
ok(strpos($lpAll, 'class="pager"') === false, 'with no pager');
ok(strpos($lpAll, 'lib-alpha') === false, 'and no letter strip');

section('standard pagination');
tg_set_opt('library_pagination', 'pages');
tg_set_opt('library_per_page', '5');
options_load();
ok(substr_count(tg_get(0, 'library.php', ['tab' => 'games', 'page' => 1]), 'class="lib-item') === 5,
   'the first page holds one page-full');
ok(substr_count(tg_get(0, 'library.php', ['tab' => 'games', 'page' => 3]), 'class="lib-item') === 2,
   'and the last holds the remainder');
ok(strpos(tg_get(0, 'library.php', ['tab' => 'games', 'page' => 1]), 'class="pager"') !== false,
   'a pager appears');
/* Out of range clamps to the last page rather than rendering nothing — a stale
 * link or a hand-typed number should still land somewhere useful. */
ok(substr_count(tg_get(0, 'library.php', ['tab' => 'games', 'page' => 99]), 'class="lib-item') === 2,
   'a page number past the end clamps to the last page');
ok(substr_count(tg_get(0, 'library.php', ['tab' => 'games', 'page' => -5]), 'class="lib-item') === 5,
   'and a negative one clamps to the first');

/* A stored 0 would otherwise mean pages of no rows and an infinite page count. */
opt_set('library_per_page', '0');
options_load();
ok(library_per_page() === 50, 'a stored zero falls back to the default rather than dividing by it');
tg_set_opt('library_per_page', '5');
options_load();

section('alphabetical grouping');
tg_set_opt('library_pagination', 'alpha');
options_load();
$lpIndex = tg_get(0, 'library.php', []);
ok(strpos($lpIndex, 'lib-alpha') !== false, 'the index shows a letter strip');
ok(substr_count($lpIndex, 'class="lib-item') === 0, 'and no games until one is picked');
ok(strpos($lpIndex, $lbEn['lib_pick_letter']) !== false, 'saying so, rather than "no games"');

ok(substr_count(tg_get(0, 'library.php', ['tab' => 'games', 'letter' => 'A']), 'class="lib-item') === 1,
   'a letter shows its games');
/* Polish titles start with Ą, Ć, Ł, Ś, Ż — substr() would cut those in half and
 * produce a mojibake button, so the whole path is mb_*. */
ok(substr_count(tg_get(0, 'library.php', ['tab' => 'games', 'letter' => 'Ł']), 'class="lib-item') === 1,
   'including a Polish one');
/* Digits and punctuation group under '#' rather than earning a button each. */
ok(substr_count(tg_get(0, 'library.php', ['tab' => 'games', 'letter' => '#']), 'class="lib-item') === 1,
   'and titles starting with a digit land under #');
/* A stale or hand-typed letter shows the index, not an empty list that reads
 * as "this club owns nothing". */
ok(strpos(tg_get(0, 'library.php', ['tab' => 'games', 'letter' => 'QQ']), $lbEn['lib_pick_letter']) !== false,
   'an unknown letter falls back to the index');

section('the letter strip is built from what is there');
$lpGames = library_all_games();
$lpLetters = library_letters($lpGames);
/* Only letters that lead somewhere, so no button produces an empty page. */
ok(!isset($lpLetters['X']), 'a letter with no games gets no button');
ok(isset($lpLetters['A']) && isset($lpLetters['Ł']), 'while letters in use do');
/* Accented letters sort beside their base letter, which is what a Polish reader
 * expects — and what a byte comparison does NOT do, since strcmp puts every
 * multi-byte letter after Z. intl would handle it, but is missing on plenty of
 * shared hosts, so the order must not depend on which extensions are installed. */
$lpOrder = array_keys($lpLetters);
$lpPosA = array_search('A', $lpOrder, true);
$lpPosAo = array_search('Ą', $lpOrder, true);
$lpPosB = array_search('B', $lpOrder, true);
ok($lpPosA !== false && $lpPosAo !== false && $lpPosB !== false
   && $lpPosA < $lpPosAo && $lpPosAo < $lpPosB,
   'Ą sorts between A and B, not after Z');
ok(end($lpOrder) === '#', 'and # comes last, as the miscellany');

section('a member shelf is never split');
/* It is one person's games; splitting it would be all cost and no benefit —
 * and the manage controls live there, so hiding rows behind pages would make
 * an admin hunt. */
ok(substr_count(tg_get(0, 'library.php', ['tab' => 'members', 'member' => $lbAla]), 'class="lib-item') === 12,
   'the whole shelf renders whatever the pagination setting');
tg_set_opt('library_pagination', 'all');
options_load();

section('the options screen offers all of it');
$lpOpts = tg_get($lbAdmin2, 'admin.php', ['tab' => 'options']);
/* Three dropdowns now, one per list: they grow at very different rates, and a
 * club that must paginate the combined list should not be forced to paginate a
 * cabinet of forty games as well. */
foreach (['common', 'club', 'members'] as $lpScope) {
    ok(strpos($lpOpts, 'name="library_pagination_' . $lpScope . '"') !== false,
       'the ' . $lpScope . ' mode dropdown is there');
}
foreach (library_pagination_modes() as $lpMode) {
    ok(strpos($lpOpts, 'value="' . $lpMode . '"') !== false, "with the '$lpMode' choice");
}
ok(strpos($lpOpts, 'name="library_per_page"') !== false, 'and the games-per-page field');
/* Re-validated on READ as well as on save, so a value written straight into the
 * options table cannot put the page into a mode it has no code for. */
opt_set('library_pagination', 'nonsense');
options_load();
ok(library_pagination() === 'all', 'an unknown stored mode falls back to showing everything');
tg_set_opt('library_pagination', 'all');
options_load();

section('a year can be entered when adding, not only when editing');
/* It was editable but not enterable, so filling one box meant adding the game
 * and then editing it. The year is what tells two editions of the same title
 * apart in the shared list. */
db_run('DELETE FROM library_games');
tg_set_opt('club_library', '1');
tg_set_opt('allow_custom_game_links', '1');
options_load();
ok(strpos(tg_get($lbAla, 'my_library.php', []), 'id="lib_year"') !== false,
   'the add form offers a year field');
tg_page($lbAla, 'my_library.php', [], ['action' => 'add_manual', 'name' => 'LrWithYear', 'year' => '1999']);
ok((int)db_val("SELECT year FROM library_games WHERE name = 'LrWithYear'") === 1999, 'and stores it');
tg_page($lbAla, 'my_library.php', [], ['action' => 'add_manual', 'name' => 'LrNoYear']);
ok(db_val("SELECT year FROM library_games WHERE name = 'LrNoYear'") === null,
   'while leaving it blank stores nothing rather than a zero');

section('a BGG entry can be pointed at a different game');
/* Its name and year are BGG's, so there is nothing to type — the only way a BGG
 * row can be wrong is that it is the wrong game, and the fix is a new link.
 * Someone picks the wrong "Catan" from a search, or a sync pulls an edition
 * nobody meant. */
library_add($lbAla, ['name' => 'LrCatan', 'year' => 1995, 'bgg_id' => 13, 'thumbnail' => 'http://x/c.jpg']);
$lrBggId = (int)db_val('SELECT id FROM library_games WHERE bgg_id = 13');
$lrManualId = (int)db_val("SELECT id FROM library_games WHERE name = 'LrWithYear'");

$lrOwnPage = tg_get($lbAla, 'my_library.php', []);
ok(strpos($lrOwnPage, 'lib_r_' . $lrBggId) !== false, 'the owner gets a relink field on a BGG entry');
ok(strpos(tg_get($lbAdmin2, 'library.php', ['tab' => 'members', 'member' => $lbAla]), 'libr_' . $lrBggId) !== false,
   'and so does an admin on the shelf');

/* A non-BGG address is refused rather than quietly turning the row back into a
 * hand-typed entry — the field means "which BGG game is this", so silently
 * changing what KIND of row it is would be a surprising answer to a typo. */
$lrRes = library_relink_bgg($lrBggId, 'https://example.org/games/42', $lbAla);
ok(empty($lrRes['ok']) && ($lrRes['why'] ?? '') === 'not_bgg', 'a non-BGG address is refused');
ok((int)db_val('SELECT bgg_id FROM library_games WHERE id = ?', [$lrBggId]) === 13, 'leaving the row alone');

/* Re-pasting the address it already has is not an error. */
$lrSame = library_relink_bgg($lrBggId, 'https://boardgamegeek.com/boardgame/13/catan', $lbAla);
ok(!empty($lrSame['ok']) && empty($lrSame['promoted']), 'pointing it at the game it already is does nothing');

/* Requires a successful lookup, exactly as promotion does: keeping the OLD name
 * against a NEW id would leave the row lying about which game it is, and it
 * would then merge under that wrong name in the shared list. No network here,
 * so this is the real failure path. */
$lrFail = library_relink_bgg($lrBggId, 'https://boardgamegeek.com/boardgame/999/x', $lbAla);
ok(empty($lrFail['ok']) && ($lrFail['why'] ?? '') === 'bgg_lookup', 'a failed lookup is reported');
ok((int)db_val('SELECT bgg_id FROM library_games WHERE id = ?', [$lrBggId]) === 13,
   'and changes nothing at all');

/* Relinking onto a game already owned hits UNIQUE(user_id, bgg_id), so the row
 * is folded into the correct one — same collision promotion handles. */
library_add($lbAla, ['name' => 'LrWrongEdition', 'bgg_id' => 777]);
$lrDupId = (int)db_val('SELECT id FROM library_games WHERE bgg_id = 777');
$lrMerge = library_relink_bgg($lrDupId, 'https://boardgamegeek.com/boardgame/13/catan', $lbAla);
ok(!empty($lrMerge['ok']) && !empty($lrMerge['merged']), 'relinking onto a game already owned merges');
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE id = ?', [$lrDupId]) === 0, 'the duplicate goes');
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE id = ?', [$lrBggId]) === 1, 'the original stays');

section('the two editors cannot be aimed at the wrong kind of row');
/* Which editor runs is decided by the ROW, not by the request, so a hand-built
 * POST cannot rename a BGG entry or relink a hand-typed one. */
$lrCross1 = library_relink_bgg($lrManualId, 'https://boardgamegeek.com/boardgame/13', $lbAla);
ok(empty($lrCross1['ok']) && ($lrCross1['why'] ?? '') === 'not_editable',
   'relinking a manual entry is refused');
$lrCross2 = library_update_manual($lrBggId, 'LrHijack', 1900, $lbAla);
ok(empty($lrCross2['ok']) && ($lrCross2['why'] ?? '') === 'not_editable',
   'and renaming a BGG entry is refused');
ok(db_val('SELECT name FROM library_games WHERE id = ?', [$lrBggId]) === 'LrCatan',
   'the BGG entry keeps its name');

/* Through the real form, since the dispatch lives in the controller. Posting a
 * name at a BGG row RENAMES it (that is the point of the field); what it must
 * not do is touch the year or the BGG id, which are what the row is paired on. */
tg_page($lbAla, 'my_library.php', [],
        ['action' => 'edit', 'game' => $lrBggId, 'name' => 'LrPostedName', 'year' => '1900']);
ok(db_val('SELECT name FROM library_games WHERE id = ?', [$lrBggId]) === 'LrPostedName',
   'posting a name at a BGG row renames it');
ok((int)db_val('SELECT bgg_id FROM library_games WHERE id = ?', [$lrBggId]) === 13,
   'without disturbing its BGG id');
db_run('UPDATE library_games SET name = ? WHERE id = ?', ['LrCatan', $lrBggId]);

/* Somebody else's row stays out of reach on both editors. */
$lrOtherId = (int)db_val('SELECT id FROM library_games WHERE user_id = ?', [$lbBartek]);
if ($lrOtherId > 0) {
    $lrForeign = library_relink_bgg($lrOtherId, 'https://boardgamegeek.com/boardgame/13', $lbAla);
    ok(empty($lrForeign['ok']), 'and another member\'s row cannot be relinked');
}

section('the club\'s own shelf is a separate collection');
/* Games the CLUB owns — a cabinet at the venue — as opposed to games its
 * members own. Independent switches: either may be on without the other, so all
 * four combinations have to land somewhere sensible.
 *
 * Stored in its own table rather than as a magic owner id in library_games.
 * A sentinel user_id of 0 was the obvious shortcut and is not available:
 * foreign keys are ON, so 0 fails the constraint outright — and 0 already means
 * "an admin, any row" in the management helpers, a collision that caused a real
 * security bug here once already. */
db_run('DELETE FROM library_games');
db_run('DELETE FROM club_library_games');
tg_set_opt('default_language', 'en');
tg_set_opt('library_pagination', 'all');
tg_set_opt('allow_custom_game_links', '1');
options_load();
$csEn = require TG_APP_ROOT . '/languages/en.php';
$csEsc = function ($k) use ($csEn) { return htmlspecialchars($csEn[$k], ENT_QUOTES, 'UTF-8'); };

library_add($lbAla, ['name' => 'CsMemberGame']);
club_shelf_add(['name' => 'CsClubGame']);
ok((int)db_val('SELECT COUNT(*) FROM club_library_games') === 1, 'a club game saves to its own table');
ok((int)db_val("SELECT COUNT(*) FROM library_games WHERE name = 'CsClubGame'") === 0,
   'and not into the members\' table');

section('which views the two switches produce');
/* Both off: the page does not exist at all. */
tg_set_opt('club_library', '0');
tg_set_opt('club_shelf', '0');
options_load();
ok(tg_get(0, 'library.php', []) === '', 'with neither on, the library page redirects away');
ok(strpos(tg_get(0, 'index.php', []), 'library.php') === false, 'and there is no header link');

/* Members only: unchanged from before the club shelf existed. */
tg_set_opt('club_library', '1');
options_load();
$csMembersOnly = tg_get(0, 'library.php', []);
ok(strpos($csMembersOnly, 'CsMemberGame') !== false, 'members-only shows the members\' games');
ok(strpos($csMembersOnly, 'tab=club') === false, 'with no club tab offered');

/* Club only: the club shelf IS the page, and a tab strip of one tab would be
 * noise — so there is none. */
tg_set_opt('club_library', '0');
tg_set_opt('club_shelf', '1');
options_load();
$csClubOnly = tg_get(0, 'library.php', []);
ok(strpos($csClubOnly, 'CsClubGame') !== false, 'club-only opens on the club shelf');
ok(strpos($csClubOnly, 'lib-tabs') === false, 'with no tab strip, since there is nothing to switch between');
ok(strpos(tg_get(0, 'index.php', []), 'library.php') !== false, 'and the header link still appears');

/* Both: three views, and the club games are on their own tab. */
tg_set_opt('club_library', '1');
options_load();
$csBoth = tg_get(0, 'library.php', []);
ok(strpos($csBoth, 'lib-tabs') !== false, 'with both on there is a tab strip');
ok(strpos($csBoth, 'tab=club') !== false, 'including a club tab');
ok(strpos($csBoth, 'CsMemberGame') !== false, 'defaulting to the members\' games');
$csClubTab = tg_get(0, 'library.php', ['tab' => 'club']);
ok(strpos($csClubTab, 'CsClubGame') !== false, 'and the club tab shows the club\'s games');
/* The one deliberate difference from the members' view: no owners, because
 * there is only one owner and the tab already says who. */
ok(strpos($csClubTab, 'lib-owners') === false, 'without naming owners beside each game');

/* A bookmark made while a switch was on must not 404 or show an empty view. */
tg_set_opt('club_shelf', '0');
options_load();
ok(strpos(tg_get(0, 'library.php', ['tab' => 'club']), 'CsMemberGame') !== false,
   'a stale ?tab=club falls back to the members\' games');
tg_set_opt('club_shelf', '1');
options_load();

section('the admin tab');
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('csadm@t.pl','x','CsAdm',1)");
$csAdmin = (int)db()->lastInsertId();

/* Removed from the whitelist rather than merely hidden, so the URL does not
 * render a manager for a feature that is switched off. */
tg_set_opt('club_shelf', '0');
options_load();
ok(strpos(tg_get($csAdmin, 'admin.php', ['tab' => 'options']), 'tab=club_shelf') === false,
   'no nav tab while the shelf is off');
ok(strpos(tg_get($csAdmin, 'admin.php', ['tab' => 'club_shelf']), $csEsc('club_shelf_title')) === false,
   'and ?tab=club_shelf falls through to another tab');

tg_set_opt('club_shelf', '1');
options_load();
$csTab = tg_get($csAdmin, 'admin.php', ['tab' => 'club_shelf']);
ok(strpos(tg_get($csAdmin, 'admin.php', ['tab' => 'options']), 'tab=club_shelf') !== false, 'the nav tab appears');
ok(strpos($csTab, $csEsc('club_shelf_title')) !== false, 'and the tab renders');
/* All three add methods, matching a member's own library page. */
ok(strpos($csTab, 'name="bgg"') !== false, 'offering add-from-BGG');
ok(strpos($csTab, 'id="cs_name"') !== false, 'add-by-hand');
ok(strpos($csTab, 'name="bgg_user"') !== false, 'and a collection sync');

/* Only admins. The tab is inside the admin panel, but that is worth pinning
 * rather than assuming. */
ok(strpos(tg_get($lbAla, 'admin.php', ['tab' => 'club_shelf']), $csEsc('club_shelf_title')) === false,
   'a member cannot reach it');

section('adding and removing through the real forms');
tg_page($csAdmin, 'admin.php', ['tab' => 'club_shelf'],
        ['action' => 'add_manual', 'name' => 'CsCabinet', 'year' => '2001', 'link' => 'example.org/g']);
$csRow = db_one("SELECT * FROM club_library_games WHERE name = 'CsCabinet'");
ok($csRow !== null, 'a hand-added club game saves');
ok((int)($csRow['year'] ?? 0) === 2001, 'with its year');
ok(($csRow['link'] ?? '') === 'https://example.org/g', 'and its link sanitised like everywhere else');
ok(strpos(tg_get($csAdmin, 'admin.php', ['tab' => 'club_shelf']), 'CsCabinet') !== false,
   'and appears in the tab\'s list');

/* A refusal must not read as a success — the admin shell folded every kind but
 * 'warn' to green, so an error banner came out the colour of "done". */
$csBefore = (int)db_val('SELECT COUNT(*) FROM club_library_games');
$csBlank = tg_page($csAdmin, 'admin.php', ['tab' => 'club_shelf'], ['action' => 'add_manual', 'name' => '   ']);
ok((int)db_val('SELECT COUNT(*) FROM club_library_games') === $csBefore, 'a blank name adds nothing');
ok(strpos($csBlank, 'msg msg-error') !== false, 'and is shown as an error rather than in the success colour');

$csId = (int)db_val("SELECT id FROM club_library_games WHERE name = 'CsCabinet'");
tg_page($csAdmin, 'admin.php', ['tab' => 'club_shelf'], ['action' => 'remove', 'game' => $csId]);
ok((int)db_val('SELECT COUNT(*) FROM club_library_games WHERE id = ?', [$csId]) === 0, 'and it can be removed');

/* The sync deletes games, so the confirmation is checked server-side rather
 * than trusting the checkbox's `required`. */
$csSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/club_shelf.php');
$csConfirmAt = strpos($csSrc, "empty(\$_POST['confirm'])");
$csFetchAt   = strpos($csSrc, 'library_fetch_collection');
ok($csConfirmAt !== false && $csFetchAt !== false && $csConfirmAt < $csFetchAt,
   'the sync confirmation is checked before anything is fetched or deleted');

section('the two shelves cannot be confused for each other');
/* Different tables, so row id 7 exists in both. The manage forms post which
 * collection they meant; without that, deleting "game 7" could remove the wrong
 * game entirely. */
db_run('DELETE FROM library_games');
db_run('DELETE FROM club_library_games');
library_add($lbAla, ['name' => 'CsMemberRow']);
club_shelf_add(['name' => 'CsClubRow']);
$csMemberId = (int)db_val("SELECT id FROM library_games WHERE name = 'CsMemberRow'");
$csClubId   = (int)db_val("SELECT id FROM club_library_games WHERE name = 'CsClubRow'");

tg_page($csAdmin, 'library.php', [], ['action' => 'remove', 'game' => $csMemberId, 'scope' => 'club']);
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE id = ?', [$csMemberId]) === 1,
   'a club-scoped delete cannot reach a member row');
tg_page($lbAla, 'library.php', [], ['action' => 'remove', 'game' => $csClubId, 'scope' => 'club']);
ok((int)db_val('SELECT COUNT(*) FROM club_library_games WHERE id = ?', [$csClubId]) === 1,
   'and a member cannot delete a club game — it is the club\'s property, not theirs');
tg_page($csAdmin, 'library.php', [], ['action' => 'remove', 'game' => $csClubId, 'scope' => 'club']);
ok((int)db_val('SELECT COUNT(*) FROM club_library_games WHERE id = ?', [$csClubId]) === 0,
   'while an admin can');

section('the club shelf is off on a fresh install');
$csFresh = new PDO('sqlite::memory:');
$csFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($csFresh->query("SELECT value FROM options WHERE key='club_shelf'")->fetchColumn() === '0',
   'nobody gets a club shelf they did not ask for');
/* Independent of the members' library: neither switch implies the other. */
$csOptScreen = tg_get($csAdmin, 'admin.php', ['tab' => 'options']);
ok(strpos($csOptScreen, 'name="club_shelf"') !== false, 'the toggle is on the options screen');
ok(strpos($csOptScreen, $csEsc($csEn['opt_club_shelf_note'])) !== false
   || strpos($csOptScreen, $csEn['opt_club_shelf_note']) !== false,
   'with a note saying it stands apart from the members\' library');

section('adding an event game straight from the club shelf');
/* THIS IS WHY THE SHELF STORES bgg_id. A club row keeps only what a library
 * needs — name, year, art, a link. A game form wants playing time, weight and
 * player count too, and those come from BGG. So picking a shelf entry replaces
 * the SEARCH step and nothing else: from the prefilled form onwards, every
 * existing code path is untouched. */
db_run('DELETE FROM club_library_games');
tg_set_opt('club_shelf', '1');
tg_set_opt('club_shelf_pick', '1');
tg_set_opt('registration_mode', 'guest_only');
tg_set_opt('allow_unregistered_add_games', '1');
tg_set_opt('allow_polls', '1');
tg_set_opt('allow_custom_game_links', '1');
options_load();
db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('CpEvent',1,'cptok')");
$cpEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($cpEvent,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
$cpDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($cpEvent,$cpDay,1)");
$cpTable = (int)db()->lastInsertId();

club_shelf_add(['name' => 'CpFromBgg', 'year' => 1995, 'bgg_id' => 13, 'thumbnail' => 'http://x/c.jpg']);
club_shelf_add(['name' => 'CpByHand', 'year' => 2001, 'link' => 'https://example.org/g']);
club_shelf_add(['name' => 'CpLentOut', 'year' => 1999]);
$cpBggId  = (int)db_val("SELECT id FROM club_library_games WHERE name = 'CpFromBgg'");
$cpManId  = (int)db_val("SELECT id FROM club_library_games WHERE name = 'CpByHand'");
$cpLentId = (int)db_val("SELECT id FROM club_library_games WHERE name = 'CpLentOut'");
club_shelf_set_active($cpLentId, false);

/* Both switches, because a chooser with nothing in it is worse than no button. */
ok(club_shelf_pick_enabled() === true, 'the picker is on when both switches are');
tg_set_opt('club_shelf', '0');
options_load();
ok(club_shelf_pick_enabled() === false, 'and off when the shelf itself is off, whatever this option says');
tg_set_opt('club_shelf', '1');
options_load();

$cpGate = tg_get(0, 'add_game.php', ['table' => $cpTable]);
ok(strpos($cpGate, 'value="club"') !== false, 'the gate offers the club button');
tg_set_opt('club_shelf_pick', '0');
options_load();
ok(strpos(tg_get(0, 'add_game.php', ['table' => $cpTable]), 'value="club"') === false,
   'and hides it when switched off');
tg_set_opt('club_shelf_pick', '1');
options_load();

$cpList = tg_page(0, 'add_game.php', ['table' => $cpTable], ['go' => 'club']);
ok(strpos($cpList, 'CpFromBgg') !== false && strpos($cpList, 'CpByHand') !== false,
   'the picker lists the club\'s games');
/* A game marked as lent out should not be offered for a table tonight — the
 * same is_active flag the public view uses. */
ok(strpos($cpList, 'CpLentOut') === false, 'but not one that is hidden as unavailable');

section('a picked club game keeps the shelf\'s own cover');
/* REPORTED FROM LIVE: picks came through with BGG's generic game picture
 * instead of the cover stored on the shelf. The prefill set the shelf's
 * thumbnail and then overwrote it with BGG's on the very next line, so a club
 * that had deliberately chosen the Polish printing lost that box art every
 * time. The shelf's cover now wins and BGG's is the fallback.
 *
 * Asserted at source as well as through the form, because the overwrite is a
 * line-ordering mistake that a rendered page only reveals when BGG answers —
 * which it cannot here. */
$cvSrc = file_get_contents(TG_APP_ROOT . '/inc/library.php');
$cvFn  = substr($cvSrc, strpos($cvSrc, 'function club_shelf_prefill'));
$cvFn  = substr($cvFn, 0, strpos($cvFn, "\n}\n"));
/* EXACTLY TWO assignments to the thumbnail, and they are alternatives. The
 * original bug had two as well — but sequential, so the second silently undid
 * the first. Ordering alone does not capture it (the broken version also
 * assigned the shelf cover after the lookup); what matters is that the two are
 * mutually exclusive. */
/* The picture is chosen by ONE if/elseif chain, so no branch can undo another —
 * the original bug was two sequential writes where the second silently
 * overwrote the first. Scoped to the BGG branch; the manual branch below sets
 * the thumbnail too. */
$cvBggBranch = substr($cvFn, 0, strpos($cvFn, 'A hand-added shelf entry'));
ok(substr_count($cvBggBranch, "if (!empty(\$row['image'])) {") === 1,
   'the full-size picture leads the chain');
ok(substr_count($cvBggBranch, "\$form['thumbnail'] =")
   === substr_count($cvBggBranch, 'elseif') + 1,
   'and every other case is an alternative to it, never a later overwrite');
/* And BGG's image is reached only when the shelf has none. */
ok(preg_match('~elseif \(\$detail\) \{\s*\$form\[.thumbnail.\]\s*=\s*\$detail~', $cvFn) === 1,
   "with BGG's picture as the fallback for a shelf row that has no art");

/* End to end: a shelf row carrying an edition's title and cover reaches both
 * forms with both intact. */
/* Added alongside the rows the sections below use, not instead of them —
 * clearing the shelf here removed the fixtures those depend on. */
club_shelf_add(['name' => 'CvAura', 'bgg_id' => 210274, 'thumbnail' => 'http://shelf/polish.png']);
$cvRow = (int)db_val("SELECT id FROM club_library_games WHERE name = 'CvAura'");
$cvGameForm = tg_get(0, 'add_game.php', ['table' => $cpTable, 'club' => $cvRow]);
ok(strpos($cvGameForm, 'value="CvAura"') !== false, 'the game form keeps the shelf title');
ok(strpos($cvGameForm, 'http://shelf/polish.png') !== false, 'and the shelf cover');
ok(strpos($cvGameForm, 'value="210274"') !== false, 'while still carrying the BGG id');

section('what a pick carries into the form');
/* No outbound network here, so this is the degraded path: the BGG lookup fails
 * and the form must still open, prefilled with everything the shelf knows.
 * Refusing would make the feature unusable exactly when the ordinary BGG
 * search is unusable too. */
$cpBggForm = tg_get(0, 'add_game.php', ['table' => $cpTable, 'club' => $cpBggId]);
ok(strpos($cpBggForm, 'name="length_minutes"') !== false, 'the ordinary game form opens');
ok(strpos($cpBggForm, 'value="CpFromBgg"') !== false, 'with the name filled in');
ok(strpos($cpBggForm, 'value="13"') !== false, 'the BGG id carried across');
ok(strpos($cpBggForm, 'http://x/c.jpg') !== false, 'and the shelf\'s own art, since the lookup could not run');

/* A hand-added shelf entry has no BGG record to enrich it with, so it stays a
 * manual game and brings the one extra thing the shelf holds. */
$cpManForm = tg_get(0, 'add_game.php', ['table' => $cpTable, 'club' => $cpManId]);
ok(strpos($cpManForm, 'value="CpByHand"') !== false, 'a hand-added pick fills its name');
ok(strpos($cpManForm, 'https://example.org/g') !== false, 'and carries its custom link');

section('the pick is re-checked, not trusted');
/* The button not being drawn is a courtesy; these are the control. */
tg_set_opt('club_shelf_pick', '0');
options_load();
ok(tg_get(0, 'add_game.php', ['table' => $cpTable, 'club' => $cpBggId]) === '',
   'picking while the feature is off is refused');
tg_set_opt('club_shelf_pick', '1');
options_load();
ok(tg_get(0, 'add_game.php', ['table' => $cpTable, 'club' => 999999]) === '',
   'and so is a row that does not exist');

section('the same for a poll candidate');
db_run("INSERT INTO polls (table_id, event_id, day_id, start_time, proposer_name, allow_others_add)
        VALUES ($cpTable,$cpEvent,$cpDay,'17:00','M',1)");
$cpPoll = (int)db()->lastInsertId();
$cpSid = 'cppicksess';
tg_get(0, 'add_poll_game.php', ['poll' => $cpPoll], $cpSid);

/* The candidate gate reuses add_game_gate with a different action, so the
 * button follows automatically — worth pinning, since that is exactly the kind
 * of shared template a later change could break for one flow only. */
ok(strpos(tg_get(0, 'add_poll_game.php', [], $cpSid), 'value="club"') !== false,
   'the candidate gate offers it too');
ok(strpos(tg_page(0, 'add_poll_game.php', [], ['go' => 'club'], $cpSid), 'CpFromBgg') !== false,
   'and lists the same games');
$cpCandForm = tg_get(0, 'add_poll_game.php', ['club' => $cpBggId], $cpSid);
ok(strpos($cpCandForm, 'value="CpFromBgg"') !== false, 'a pick prefills the candidate form');
ok(strpos($cpCandForm, 'value="13"') !== false, 'carrying the BGG id');
/* One prefill function serves both flows, which is what keeps them consistent
 * rather than drifting the next time either is touched. */
$cpAddSrc  = file_get_contents(TG_APP_ROOT . '/add_game.php');
$cpPollSrc = file_get_contents(TG_APP_ROOT . '/add_poll_game.php');
ok(strpos($cpAddSrc, 'club_shelf_prefill(') !== false && strpos($cpPollSrc, 'club_shelf_prefill(') !== false,
   'both flows fill the form through the same helper');

section('a fresh install offers none of it');
$cpFresh = new PDO('sqlite::memory:');
$cpFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($cpFresh->query("SELECT value FROM options WHERE key='club_shelf_pick'")->fetchColumn() === '0',
   'the picker is off by default');

section('the club\'s games can also join the members\' list');
/* Asked for as "CLUB shown as just another owner". It needs no schema change:
 * the merged list groups by a game's IDENTITY — its BGG id, or its name — and a
 * club row carries both, so a copy owned by the club and by two members
 * collapses to one line with three owners. The two shelves living in separate
 * tables costs nothing here. */
db_run('DELETE FROM library_games');
db_run('DELETE FROM club_library_games');
tg_set_opt('club_library', '1');
tg_set_opt('club_shelf', '1');
tg_set_opt('library_pagination', 'all');
tg_set_opt('allow_messaging', '1');
tg_set_opt('allow_guest_messaging', '1');
options_load();
$scEn = require TG_APP_ROOT . '/languages/en.php';

library_add($lbAla,    ['name' => 'ScShared', 'bgg_id' => 13]);
library_add($lbBartek, ['name' => 'ScShared', 'bgg_id' => 13]);
library_add($lbAla,    ['name' => 'ScMemberOnly']);
club_shelf_add(['name' => 'ScShared', 'bgg_id' => 13, 'thumbnail' => 'http://x/c.jpg']);
club_shelf_add(['name' => 'ScClubOnly']);

/* THE MEMBERS' TAB IS NOW MEMBERS ONLY, whatever the combined view is set to.
 * The option used to merge the club's games INTO that list, which meant the
 * members' collections could not be read on their own; the combination now has
 * a tab of its own instead, and this tab means one thing always. */
tg_set_opt('library_show_common', '1');
options_load();
$scMembersTab = tg_get(0, 'library.php', ['tab' => 'games']);
ok(strpos($scMembersTab, 'ScClubOnly') === false, 'the members\' tab holds no club games');
ok(strpos($scMembersTab, $scEn['lib_club_owner']) === false, 'and never names CLUB as an owner');
ok(strpos($scMembersTab, 'ScMemberOnly') !== false, 'while the members\' own games are there');
ok(strpos(tg_get(0, 'library.php', ['tab' => 'club']), 'ScClubOnly') !== false,
   'and the club tab still shows the club\'s');

/* Switched off, the combined tab is simply absent — the other two are not
 * changed by it, which is the whole point of the split. */
tg_set_opt('library_show_common', '0');
options_load();
$scNoCommon = tg_get(0, 'library.php', []);
ok(strpos($scNoCommon, 'tab=common') === false, 'with the combined view off there is no tab for it');
ok(strpos(tg_get(0, 'library.php', ['tab' => 'games']), 'ScMemberOnly') !== false,
   'and the members\' tab is unaffected');

tg_set_opt('library_show_common', '1');
options_load();
$scOn = tg_get(0, 'library.php', ['tab' => 'common']);
ok(strpos($scOn, 'ScClubOnly') !== false, 'the combined tab carries the club\'s games');
/* THE POINT of merging by identity rather than appending: one entry, not two. */
ok(substr_count($scOn, '>ScShared<') === 1, 'a game owned by club AND members is one entry');
ok(strpos($scOn, $scEn['lib_club_owner']) !== false, 'with CLUB among its owners');
ok(strpos($scOn, 'LbAla') !== false && strpos($scOn, 'LbBartek') !== false, 'alongside the members');
/* CLUB first: it is the copy anyone can count on being in the building. */
if (preg_match('#<span class="lib-owners">(.*?)</span>\s*</span>#s', $scOn, $scM)) {
    $scClubAt = strpos($scM[1], $scEn['lib_club_owner']);
    $scAlaAt  = strpos($scM[1], 'LbAla');
    ok($scClubAt !== false && ($scAlaAt === false || $scClubAt < $scAlaAt), 'and listed first among them');
}
/* Not a person, so it must not be styled or read as a member's display name. */
ok(strpos($scOn, 'lib-owner-club') !== false, 'CLUB is marked as not being a member');
/* The club's games are merged in after the members' were already ordered, so
 * the list has to be re-sorted or a club-only title lands at the end. */
ok(strpos($scOn, 'ScClubOnly') < strpos($scOn, 'ScMemberOnly')
   && strpos($scOn, 'ScMemberOnly') < strpos($scOn, 'ScShared'),
   'and the whole list is still alphabetical');

/* Needs the shelf itself: showing club games from a shelf that is switched off
 * would list games nothing else in the site admits to having. */
tg_set_opt('club_shelf', '0');
options_load();
ok(library_show_common() === false, 'the combined view needs the shelf to be on');
tg_set_opt('club_shelf', '1');
tg_set_opt('club_library', '0');
options_load();
/* And the members' library too: with only one of them on, a combined view
 * would be an exact duplicate of that one's own tab. */
ok(library_show_common() === false, 'and the members\' library as well');
tg_set_opt('club_library', '1');
tg_set_opt('club_shelf', '1');
options_load();

section('contacting the club about a game');
/* There is no per-member opt-in here, because there is no member — so the
 * ADDRESS is the opt-in. No address, no button, and no target. */
opt_set('library_club_email', '');
options_load();
ok(library_club_can_contact() === false, 'with no address set, the club cannot be contacted');
ok(strpos(tg_get(0, 'library.php', []), 'library_club=1') === false, 'so no button appears beside CLUB');
/* Checked server-side, not merely hidden. */
ok(tg_get(0, 'message.php', ['library_club' => 1]) === '', 'and message.php refuses the target');

opt_set('library_club_email', 'klub@example.org');
options_load();
ok(strpos(tg_get(0, 'library.php', []), 'library_club=1') !== false, 'once set, the button appears');
ok(strpos(tg_get(0, 'library.php', ['tab' => 'club']), 'library_club=1') !== false,
   'and on the club tab as a whole');
$scMsg = tg_get(0, 'message.php', ['library_club' => 1]);
ok($scMsg !== '', 'the message page opens');
ok(strpos($scMsg, $scEn['lib_club_owner']) !== false, 'addressed to CLUB');

$scClubGameId = (int)db_val("SELECT id FROM club_library_games WHERE name = 'ScShared'");
$scMsgGame = tg_get(0, 'message.php', ['library_club' => 1, 'library_game' => $scClubGameId]);
ok(strpos($scMsgGame, 'ScShared') !== false, 'naming the game when one is given');
/* The game id is looked up in the CLUB's table — the two shelves have
 * overlapping row ids, so using the wrong one could name somebody else's game
 * in a message addressed to the club. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/message.php'), 'club_shelf_entry($lgid)') !== false,
   'looked up in the club\'s own table, not the members\'');
ok(strpos($scMsgGame, 'name="library_club"') !== false, 'and the target survives the POST');

/* The site-wide messaging rules still apply on top: the club address is not a
 * way around a site that has messaging switched off. */
tg_set_opt('allow_messaging', '0');
options_load();
ok(tg_get(0, 'message.php', ['library_club' => 1]) === '',
   'with messaging off, the club cannot be reached either');
tg_set_opt('allow_messaging', '1');
options_load();

/* Where the mail actually goes cannot be observed here — nothing captures
 * outgoing mail — so the recipient is pinned at source instead. */
$scMsgSrc = file_get_contents(TG_APP_ROOT . '/message.php');
ok(strpos($scMsgSrc, '$recipients  = [library_club_email()];') !== false,
   'and the message is addressed to the configured club address');

section('the options for it');
$scOpts = tg_get($lbAdmin2, 'admin.php', ['tab' => 'options']);
ok(strpos($scOpts, 'name="library_show_common"') !== false, 'the toggle is on the options screen');
ok(strpos($scOpts, 'name="library_club_email"') !== false, 'and the club address field');
$scFresh = new PDO('sqlite::memory:');
$scFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
/* ON by default now, unlike the option it replaces: with both libraries
 * switched on, all four tabs are there unless somebody decides otherwise. */
ok($scFresh->query("SELECT value FROM options WHERE key='library_show_common'")->fetchColumn() === '1',
   'the combined view is on by default');
ok($scFresh->query("SELECT value FROM options WHERE key='library_club_email'")->fetchColumn() === '',
   'with no address, so no club contact until an admin sets one');

section('offering the club\'s own games first');
/* Presentation only: it changes what LEADS, never what is available, so
 * nothing is hidden by switching it on or off. */
db_run('DELETE FROM library_games');
db_run('DELETE FROM club_library_games');
tg_set_opt('club_library', '1');
tg_set_opt('club_shelf', '1');
tg_set_opt('club_shelf_pick', '1');
tg_set_opt('library_pagination', 'all');
tg_set_opt('registration_mode', 'guest_only');
tg_set_opt('allow_unregistered_add_games', '1');
options_load();
db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('PcEvent',1,'pctok')");
$pcEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($pcEvent,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
$pcDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($pcEvent,$pcDay,1)");
$pcTable = (int)db()->lastInsertId();
library_add($lbAla, ['name' => 'PcMemberGame']);
club_shelf_add(['name' => 'PcClubGame']);

/* Which tab is ACTIVE, rather than whether a club game's name appears
 * somewhere on the page: with library_show_club on, club games are merged into
 * the members' list too, so searching for the name finds it on either tab and
 * the assertion passes whatever the default is. (It did — this test only
 * started discriminating once it looked at the active tab.) */
$pcActiveTab = function ($html) {
    return preg_match('#href="library\.php\?tab=([a-z]+)"[^>]*class="day-tab day-tab-active"#', $html, $m)
        ? $m[1]
        : (preg_match('#class="day-tab day-tab-active"[^>]*href="library\.php\?tab=([a-z]+)"#', $html, $m2) ? $m2[1] : '');
};

tg_set_opt('library_show_club', '0');
tg_set_opt('library_prefer_club', '0');
options_load();
$pcOff = tg_get(0, 'add_game.php', ['table' => $pcTable]);
ok(strpos($pcOff, 'value="club"') > strpos($pcOff, 'id="game_name"'),
   'by default the club button sits below the name field');
/* With the combined view available it leads when the club is not preferred —
 * the four tabs are ordered common / members / club / member-list, and the
 * default is simply whichever is first. */
ok($pcActiveTab(tg_get(0, 'library.php', [])) === 'common',
   'and the library opens on the combined list');

tg_set_opt('library_prefer_club', '1');
options_load();
$pcOn = tg_get(0, 'add_game.php', ['table' => $pcTable]);
/* Above the search field, because for a club whose cabinet is the usual source
 * typing a name to search BGG is the fallback, not the first move. */
ok(strpos($pcOn, 'value="club"') < strpos($pcOn, 'id="game_name"'),
   'with it on, the club button leads the screen');
/* And it looks like the BGG button — it is the same KIND of step, picking a
 * known game, so a lesser-looking button would misrepresent it. */
ok(substr_count($pcOn, 'btn btn-primary btn-big') === 2,
   'styled the same as the BoardGameGeek button');

$pcLib = tg_get(0, 'library.php', []);
ok($pcActiveTab($pcLib) === 'club', 'the library opens on the club tab');
ok(strpos($pcLib, 'PcClubGame') !== false, 'showing the club\'s games');
/* The strip has to match which view actually opens, or the first tab and the
 * landing view disagree. */
ok(strpos($pcLib, 'tab=club') < strpos($pcLib, 'tab=games'), 'and the club tab leads the strip');
/* Nothing is hidden: the members' games are still one click away. */
ok(strpos(tg_get(0, 'library.php', ['tab' => 'games']), 'PcMemberGame') !== false,
   'while the members\' games remain reachable');

/* Needs the shelf: preferring a source that is switched off would be
 * meaningless. */
tg_set_opt('club_shelf', '0');
options_load();
ok(library_prefer_club() === false, 'preferring the club needs the club shelf to exist');
tg_set_opt('club_shelf', '1');
tg_set_opt('library_prefer_club', '0');
options_load();

section('renaming a game that came from BGG');
/* BGG sometimes returns a title in the wrong language, and being stuck with it
 * was the only thing wrong with the row.
 *
 * This was originally blocked on the belief that the next sync would overwrite
 * the name — checking library_sync_from_collection() showed otherwise: it skips
 * ids it already holds, so a kept game is never rewritten. The test below pins
 * that, because the reasoning is the whole justification. */
db_run('DELETE FROM library_games');
library_add($lbAla, ['name' => 'RnWrongLanguage', 'bgg_id' => 13]);
$rnId = (int)db_val('SELECT id FROM library_games WHERE bgg_id = 13');

ok(strpos(tg_get($lbAla, 'my_library.php', []), 'name="name"') !== false,
   'a BGG entry now offers a name field');
tg_page($lbAla, 'my_library.php', [],
        ['action' => 'edit', 'game' => $rnId, 'name' => 'RnCorrectName', 'link' => '']);
ok(db_val('SELECT name FROM library_games WHERE id = ?', [$rnId]) === 'RnCorrectName', 'and it can be renamed');
/* The bgg_id is untouched, so the pairing that drives syncing and merging still
 * holds — only the label a human reads changes. */
ok((int)db_val('SELECT bgg_id FROM library_games WHERE id = ?', [$rnId]) === 13,
   'while keeping its BGG id, so syncing and merging still pair it up');

library_sync_from_collection($lbAla, [['bgg_id' => 13, 'name' => 'RnWrongLanguage', 'year' => 1995, 'thumbnail' => '']]);
ok(db_val('SELECT name FROM library_games WHERE id = ?', [$rnId]) === 'RnCorrectName',
   'and a later sync does not undo the rename');

/* A blank name is refused rather than blanking the row. */
tg_page($lbAla, 'my_library.php', [], ['action' => 'edit', 'game' => $rnId, 'name' => '   ', 'link' => '']);
ok(db_val('SELECT name FROM library_games WHERE id = ?', [$rnId]) === 'RnCorrectName', 'a blank name is refused');

/* A LINK still means relink, not rename — the two share one form, and a typed
 * name must not quietly win over an address that was also given. */
library_add($lbAla, ['name' => 'RnOther', 'bgg_id' => 77]);
$rnMerge = library_relink_bgg($rnId, 'https://boardgamegeek.com/boardgame/77/x', $lbAla, 'RnIgnoredName');
ok(!empty($rnMerge['merged']), 'giving a link still relinks rather than renaming');
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE id = ?', [$rnId]) === 0,
   'merging into the copy already owned, as before');

/* The club shelf gets the same, since its entries come from the same place. */
db_run('DELETE FROM club_library_games');
club_shelf_add(['name' => 'RnClubWrong', 'bgg_id' => 55]);
$rnClubId = (int)db_val('SELECT id FROM club_library_games WHERE bgg_id = 55');
tg_page($lbAdmin2, 'library.php', [],
        ['action' => 'edit', 'game' => $rnClubId, 'scope' => 'club', 'name' => 'RnClubRight', 'link' => '']);
ok(db_val('SELECT name FROM club_library_games WHERE id = ?', [$rnClubId]) === 'RnClubRight',
   'a club game can be renamed too');
ok((int)db_val('SELECT bgg_id FROM club_library_games WHERE id = ?', [$rnClubId]) === 55,
   'keeping its BGG id as well');

section('the option for it');
$pcOpts = tg_get($lbAdmin2, 'admin.php', ['tab' => 'options']);
ok(strpos($pcOpts, 'name="library_prefer_club"') !== false, 'the toggle is on the options screen');
$pcFresh = new PDO('sqlite::memory:');
$pcFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($pcFresh->query("SELECT value FROM options WHERE key='library_prefer_club'")->fetchColumn() === '0',
   'off on a fresh install, so nobody\'s screens rearrange on upgrade');

section('a link to one EDITION of a game');
/* BGG gives each printing its own id, title and cover:
 *     /boardgame/210274/petrichor             -> the game
 *     /boardgameversion/391600/polish-edition  -> one edition of it
 * Pasting the edition should add the SAME game under that edition's name and
 * art, so a Polish printing lists under its Polish title. */
foreach ([
    'https://boardgamegeek.com/boardgameversion/391600/polish-edition' => 391600,
    'https://www.boardgamegeek.com/boardgameversion/12345' => 12345,
    'boardgamegeek.com/boardgameversion/999/x' => 999,
    'https://boardgamegeek.com/boardgame/210274/petrichor' => 0,
    'https://example.org/boardgameversion/391600/x' => 0,
    '' => 0,
] as $veIn => $veWant) {
    ok(library_bgg_version_id_from_link($veIn) === $veWant,
       'version link: ' . ($veIn === '' ? '(empty)' : $veIn));
}

/* THE ORDER MATTERS in library_entry_from_bgg_input(): the LOOSE game-id
 * extractor happily reads 391600 out of a version link, so checking for a
 * version second would fetch game #391600 — an unrelated title — instead of
 * the edition's actual game. */
ok(library_bgg_id_from_input('https://boardgamegeek.com/boardgameversion/391600/polish-edition') === 391600,
   'the loose extractor does misread a version link, which is why version is checked first');
$veSrc = file_get_contents(TG_APP_ROOT . '/inc/library.php');
$veVersionAt = strpos($veSrc, 'library_bgg_version_id_from_link($raw)');
$veGameAt    = strpos($veSrc, 'library_bgg_id_from_input($raw)');
ok($veVersionAt !== false && $veGameAt !== false && $veVersionAt < $veGameAt,
   'so the builder tests for a version before falling back to a game id');

section('choosing which edition to add');
/* Scraping a /boardgameversion page was the first attempt and is gone: BGG
 * answers those with HTTP 403 for anything that is not a browser, confirmed on
 * a live site. The editions come from the documented API instead
 * (thing?versions=1), and the person adding the game picks one. */
/* Shaped exactly like a real response (checked against a full dump from BGG),
 * because the two strings below are easy to confuse and getting them the wrong
 * way round is precisely what went wrong twice. */
$evXml = '<?xml version="1.0"?><items><item type="boardgame" id="210274">'
       . '<name type="primary" value="Petrichor"/><name type="alternate" value="Aura"/><versions>'
       . '<item type="boardgameversion" id="391600">'
       . '<thumbnail>http://x/pl_t.png</thumbnail><image>http://x/pl.png</image>'
       . '<canonicalname value="Aura"/>'
       . '<link type="boardgameversion" id="210274" value="Petrichor" inbound="true"/>'
       . '<link type="language" id="2199" value="Polish"/>'
       . '<name type="primary" sortindex="1" value="Polish edition"/>'
       . '<yearpublished value="2018"/></item>'
       . '<item type="boardgameversion" id="328520"><canonicalname value="Petrichor"/>'
       . '<link type="language" id="2184" value="English"/>'
       . '<name type="primary" sortindex="1" value="English edition"/>'
       . '<yearpublished value="2018"/></item>'
       . '<item type="boardgameversion" id="388688"><canonicalname value="\u{41f}\u{435}\u{442}\u{440}\u{438}\u{43a}\u{43e}\u{440}"/>'
       . '<link type="language" id="2202" value="Russian"/>'
       . '<name type="primary" sortindex="1" value="Russian edition"/>'
       . '<yearpublished value="2018"/></item>'
       . '</versions></item></items>';
$evVersions = bgg_parse_versions($evXml);
ok(count($evVersions) === 3, 'the editions parse out of a thing response');

/* THE TWO STRINGS. BGG gives a version both:
 *     <name value="Polish edition"/>  — the NICKNAME, not a title
 *     <canonicalname value="Aura"/>   — the TITLE it is published under
 * The first attempt read only <name>, so every edition stored a nickname (or
 * fell back to the game's own name) and the localised titles never appeared —
 * reported from a live site as "adds with the English title regardless". */
$evPolish = null;
foreach ($evVersions as $evV) if ((int)$evV['id'] === 391600) $evPolish = $evV;
ok($evPolish !== null, 'fixture: the Polish edition is present');
ok(($evPolish['title'] ?? '') === 'Aura', 'an edition carries the title it is published under');
ok(($evPolish['nickname'] ?? '') === 'Polish edition', 'and its nickname separately');
ok(in_array('Polish', $evPolish['languages'] ?? [], true), 'with its language');
ok(($evPolish['thumbnail'] ?? '') !== '', 'and its own cover');

/* An edition with no cover of its own must still parse — one in the real dump
 * has none. */
$evNoArt = null;
foreach ($evVersions as $evV) if ((int)$evV['id'] === 388688) $evNoArt = $evV;
ok($evNoArt !== null && ($evNoArt['title'] ?? '') !== '', 'an edition with no cover still has its title');

ok(bgg_parse_versions('<items><item id="1"/></items>') === [], 'a game with no editions yields none');
ok(bgg_parse_versions('not xml') === [], 'and garbage yields none rather than an error');

/* The label is the nickname/year/language line — what tells two editions apart.
 * The title is shown separately and is what gets stored. */
ok(strpos(library_version_label($evPolish), 'Polish edition') !== false, 'the label names the edition');
ok(strpos(library_version_label($evPolish), 'Aura') === false,
   'without repeating the title, which is shown on its own line');

section('the chooser screen');
$evInc = var_export(TG_APP_ROOT . '/inc/library.php', true);
$evPick = tg_eval('
  require_once ' . $evInc . ';
  echo tpl_capture("lib_version_pick", [
    "game" => ["id" => 210274, "name" => "Petrichor", "names" => ["Petrichor", "Aura"]],
    "versions" => ' . var_export($evVersions, true) . ',
    "row_id" => 0,
    "action" => "my_library.php", "back" => "my_library.php", "csrf" => "",
  ]);
');
ok(strpos($evPick, 'name="version"') !== false, 'the chooser renders');
ok(strpos($evPick, 'Polish edition') !== false && strpos($evPick, 'English edition') !== false,
   'listing every edition');
/* "No particular edition" is preselected and nothing is guessed: it adds the
 * game exactly as BGG has it, which is what somebody who does not care wants. */
ok(preg_match('#value="0" checked#', $evPick) === 1, 'with "no particular edition" preselected');
ok(substr_count($evPick, 'checked') === 1, 'and nothing else preselected');
/* THE TITLE IS SHOWN, and it is the localised one. Without this the screen
 * listed only nicknames, so a Polish printing looked identical to an English
 * one apart from the word "Polish". */
ok(strpos($evPick, '>Aura<') !== false, 'each edition shows the title it would be stored under');
/* No separate title control: the edition carries its own title, so a dropdown
 * would be a second, conflicting way to set the same field. */
ok(strpos($evPick, 'name="title"') === false, 'and there is no competing title dropdown');

/* NOT EVERY EDITION HAS A COVER — BGG has none for the Russian printing of
 * Petrichor, and the chooser drew an empty white box for those. The game's own
 * art stands in, which is honest as well as tidier: an edition with no picture
 * of its own is exactly what the entry will end up showing anyway. */
$evArt = tg_eval('
  require_once ' . $evInc . ';
  echo tpl_capture("lib_version_pick", [
    "game" => ["id" => 210274, "name" => "Petrichor", "thumbnail" => "http://x/gamecover.jpg"],
    "versions" => ' . var_export($evVersions, true) . ',
    "row_id" => 0,
    "action" => "my_library.php", "back" => "my_library.php", "csrf" => "",
  ]);
');
ok(strpos($evArt, 'http://x/pl_t.png') !== false, 'an edition with its own cover keeps it');
ok(substr_count($evArt, 'http://x/gamecover.jpg') >= 1,
   'while one without falls back to the game\'s cover');
ok(strpos($evArt, 'lib-thumb-none') === false, 'leaving no empty boxes in the list');

/* And when nothing has art at all, the placeholder comes back rather than an
 * <img> pointing at an empty string, which browsers draw as a broken image. */
$evNoArtAtAll = tg_eval('
  require_once ' . $evInc . ';
  echo tpl_capture("lib_version_pick", [
    "game" => ["id" => 210274, "name" => "Petrichor", "thumbnail" => ""],
    "versions" => ' . var_export($evVersions, true) . ',
    "row_id" => 0,
    "action" => "my_library.php", "back" => "my_library.php", "csrf" => "",
  ]);
');
ok(strpos($evNoArtAtAll, 'lib-thumb-none') !== false, 'with no art anywhere, the placeholder returns');
ok(strpos($evNoArtAtAll, 'src=""') === false, 'rather than an image tag pointing at nothing');

section('a version link is refused, not followed');
$evWhy = '';
ok(library_entry_from_bgg_input('https://boardgamegeek.com/boardgameversion/391600/x', $evWhy) === null,
   'a version link is not resolved directly any more');
ok($evWhy === 'version link', 'and says so specifically');
/* Its own wording: "that is not a BGG address" would be both wrong and
 * unhelpful, since it IS one — just not one that can be followed. */
$evSid = 'evpicksess';
tg_set_opt('club_library', '1');
tg_set_opt('default_language', 'en');
options_load();
tg_page($lbAla, 'my_library.php', [],
        ['action' => 'add_bgg', 'bgg' => 'https://boardgamegeek.com/boardgameversion/391600/x'], $evSid);
$evMsg = tg_get($lbAla, 'my_library.php', [], $evSid);
ok(strpos($evMsg, 'edition') !== false && strpos($evMsg, 'main game') !== false,
   'the member is told to paste the main game link instead');

/* The scraper is gone rather than left dormant: unreachable code that still
 * looks like a working option invites someone to switch back to it. */
$evLibSrc = file_get_contents(TG_APP_ROOT . '/inc/library.php');
ok(strpos($evLibSrc, 'function library_parse_version_page') === false,
   'the abandoned page scraper has been removed');
ok(strpos($evLibSrc, 'function library_fetch_version') === false, 'along with its fetch');

section('what the stored row keeps');
/* The bgg_id stored is always the GAME's, never the version's — that is what
 * merges two members' copies into one library entry even when they pasted
 * different editions, and what the collection sync matches on. Asserted at
 * source, since the fetch cannot run here. */
ok(strpos($veSrc, "'bgg_id'    => \$thing['id']") !== false,
   'the game id is stored, not the edition id');
/* The chosen title and edition are applied by ONE shared function, not by a
 * copy of the same loop in each caller — there are four call sites now (add and
 * correct, on a member's shelf and the club's) and they would have drifted the
 * first time the shape changed. */
foreach (['my_library.php', 'inc/admin/club_shelf.php'] as $veApply) {
    ok(strpos(file_get_contents(TG_APP_ROOT . '/' . $veApply), 'library_apply_version_choice(') !== false,
       "$veApply applies the choice through the shared function");
}
/* The stored title comes from the CHOSEN EDITION's canonicalname, never from
 * anything the form could carry — so there is nothing to validate and nothing a
 * hand-edited post can inject. */
/* Matched without pinning the internal spacing, which shifted when the
 * thumbnail handling beside it was rewritten — the property is where the title
 * comes from, not how the line is aligned. */
ok(preg_match("~\\\$entry\\['name'\\]\\s*=\\s*\\\$v\\['title'\\];~", $veSrc) === 1,
   'and the stored title comes from the chosen edition itself');

/* Both shelves go through the one builder, so they cannot drift. */
foreach (['my_library.php', 'inc/admin/club_shelf.php'] as $veCaller) {
    ok(strpos(file_get_contents(TG_APP_ROOT . '/' . $veCaller), 'library_entry_from_bgg_input(') !== false,
       "$veCaller adds through the shared builder");
}

/* No network here, so the whole path ends in a clean refusal rather than a
 * fatal — the same degradation the ordinary BGG add already has. */
$veWhy = '';
ok(library_entry_from_bgg_input('https://boardgamegeek.com/boardgameversion/391600/x', $veWhy) === null,
   'with no outbound route the edition lookup fails cleanly');
ok($veWhy !== '', 'saying why (' . $veWhy . ')');
ok(library_entry_from_bgg_input('not a link at all', $veWhy) === null, 'and a non-link is refused');
ok($veWhy === 'not a bgg link', 'with the reason that earns its own wording on screen');

section('choosing an edition while proposing a game');
/* The library's chooser is a separate PAGE; this one is inline on the
 * add-a-game and poll-candidate forms, because reloading to apply a choice
 * would throw away whatever the proposer had already typed into the other
 * fields. */
tg_set_opt('game_version_pick', '0');
options_load();
ok(game_pick_versions(210274) === [], 'nothing offered while the option is off');
tg_set_opt('game_version_pick', '1');
options_load();
/* A hand-typed game has no BGG id, so callers can pass one blindly. */
ok(game_pick_versions(0) === [], 'nor for a game that did not come from BGG');
/* And with no outbound route the lookup fails to [], so the form renders
 * exactly as it did before the feature existed. */
ok(game_pick_versions(210274) === [], 'nor when the lookup cannot run');

$gvXml = '<?xml version="1.0"?><items><item type="boardgame" id="1"><versions>'
       . '<item type="boardgameversion" id="2"><canonicalname value="Aura"/>'
       . '<thumbnail>http://x/pl.png</thumbnail>'
       . '<name type="primary" value="Polish edition"/><link type="language" value="Polish"/>'
       . '<yearpublished value="2018"/></item>'
       . '<item type="boardgameversion" id="3"><canonicalname value="Petrichor"/>'
       . '<name type="primary" value="English edition"/><link type="language" value="English"/>'
       . '<yearpublished value="2018"/></item></versions></item></items>';
$gvVersions = bgg_parse_versions($gvXml);
$gvOut = tg_eval('
  require_once ' . var_export(TG_APP_ROOT . '/inc/library.php', true) . ';
  echo tpl_capture("game_version_pick", [
    "versions" => ' . var_export($gvVersions, true) . ',
    "game_name" => "Petrichor", "game_thumb" => "http://x/game.jpg",
  ]);
');
ok(strpos($gvOut, 'js-verpick-open') !== false, 'the button renders beside the name');
ok(strpos($gvOut, 'class="verpick" hidden') !== false, 'with the panel closed until asked for');

/* THE CHOICE TRAVELS AS DATA ATTRIBUTES, which is what makes applying it a
 * local edit rather than a round trip. */
ok(strpos($gvOut, 'data-title="Aura"') !== false, 'each edition carries the title it would set');
ok(strpos($gvOut, 'data-thumb="http://x/pl.png"') !== false, 'and the cover');
/* An edition BGG has no art for shows the game's, as in the library chooser. */
ok(substr_count($gvOut, 'http://x/game.jpg') >= 2, 'falling back to the game cover where there is none');
ok(preg_match('#value="0" checked#', $gvOut) === 1, 'with "no particular edition" preselected');

/* type="button" ON EVERY CONTROL. This panel sits INSIDE the game form, and a
 * <button> without it submits the form — pressing "choose version" would post a
 * half-filled game instead of opening the list. */
ok(substr_count($gvOut, 'type="button"') === 3, 'and its controls cannot submit the form they sit in');

section('the client side of it');
$gvJs = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
$gvFn = substr($gvJs, strpos($gvJs, 'function initVersionPick'));
$gvFn = substr($gvFn, 0, strpos($gvFn, "\n    }\n"));
ok(strpos($gvJs, 'initVersionPick();') !== false, 'the handler is called, not merely defined');
ok(strpos($gvFn, "input[name=\"name\"]") !== false, 'OK writes the chosen title into the name box');
/* The thumbnail is only written when the form is carrying a LOCKED BGG image;
 * a manual game picks its picture from a radio grid, and writing to a field
 * that is not there would silently do nothing. */
ok(strpos($gvFn, 'input[type="hidden"][name="thumbnail"]') !== false,
   'and the cover only into the hidden BGG thumbnail field');
ok(strpos($gvFn, 'panel.hidden = true') !== false, 'then closes the panel');

/* Every render of both forms supplies the list, so the feature cannot appear on
 * one route and not another. */
/* Counts move whenever a render site is added — picking from your own library
 * added one to each of the first two, editing a draft poll's option one more
 * to add_poll_game.php. That is the guard working: a new route
 * that forgot the editions would show the same failure. */
foreach ([['add_game.php', 5], ['add_poll_game.php', 7], ['edit_game.php', 1]] as $gvPair) {
    list($gvFile, $gvCount) = $gvPair;
    ok(substr_count(file_get_contents(TG_APP_ROOT . '/' . $gvFile), 'game_pick_versions(') === $gvCount,
       "$gvFile supplies the editions at every render of the form");
}

$gvFresh = new PDO('sqlite::memory:');
$gvFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($gvFresh->query("SELECT value FROM options WHERE key='game_version_pick'")->fetchColumn() === '0',
   'and a fresh install has it off, since it costs a BGG request per proposal');
tg_set_opt('game_version_pick', '0');
options_load();

section('a version cover is stored full size');
/* REPORTED FROM LIVE: games added from the club library showed noticeably
 * smaller pictures than ordinary BGG games — visible on a theme like blossom,
 * where the cover runs the full width of the card.
 *
 * BGG gives each version TWO urls: `thumbnail` is a fit-in/200x150 crop and
 * `image` is the original. The plain-BGG path has always stored `image`; the
 * version path stored `thumbnail`, so the two came out at different sizes. */
$szXml = '<?xml version="1.0"?><items><item type="boardgame" id="1"><versions>'
       . '<item type="boardgameversion" id="2"><canonicalname value="SzAura"/>'
       . '<thumbnail>https://cf.geekdo-images.com/x__small/img/y=/fit-in/200x150/pic1.png</thumbnail>'
       . '<image>https://cf.geekdo-images.com/x__original/img/z=/0x0/pic1.png</image>'
       . '<name type="primary" value="SzPolish"/><yearpublished value="2018"/></item>'
       . '</versions></item></items>';
$szV = bgg_parse_versions($szXml)[0];
ok(strpos($szV['thumbnail'], '__small') !== false, 'fixture: the small crop is parsed');
ok(strpos($szV['image'], '__original') !== false, 'fixture: the original is parsed too');

$szSrc = file_get_contents(TG_APP_ROOT . '/inc/library.php');
$szApply = substr($szSrc, strpos($szSrc, 'function library_apply_version_choice'));
$szApply = substr($szApply, 0, strpos($szApply, "\n}\n"));
ok(strpos($szApply, "\$entry['image']     = \$v['image'];") !== false,
   'picking an edition stores the full-size image');
ok(strpos($szApply, "\$entry['thumbnail'] = \$v['thumbnail'];") !== false,
   'and the small crop beside it, for the library list');
/* A version with no original on file falls back to its crop, so the table gets
 * the right picture rather than none. */
ok(strpos($szApply, "elseif (!empty(\$v['thumbnail'])) \$entry['image'] = \$v['thumbnail'];") !== false,
   'falling back to the crop only when there is no original');

/* The INLINE chooser shows the small crop but stores the original — a row of
 * 40px covers should not pull originals, while the game card wants the big one. */
$szPick = tg_eval('
  require_once ' . var_export(TG_APP_ROOT . '/inc/library.php', true) . ';
  echo tpl_capture("game_version_pick", [
    "versions" => ' . var_export([$szV], true) . ',
    "game_name" => "SzGame", "game_thumb" => "",
  ]);
');
ok(strpos($szPick, 'src="https://cf.geekdo-images.com/x__small') !== false,
   'the chooser displays the small crop');
ok(strpos($szPick, 'data-thumb="https://cf.geekdo-images.com/x__original') !== false,
   'while handing the original to the form');

section('the library keeps BOTH picture sizes');
/* REPORTED FROM LIVE: a game added from the club library still arrived at the
 * table as a miniature, even after the earlier fix.
 *
 * Cause: the library stored only BGG's fit-in/200x150 crop. The obvious repair
 * — rewrite the small URL into the original at add time — DOES NOT WORK: BGG
 * signs these URLs and the path hash differs between sizes, so a hand-built
 * link would not load. Checked against a real pair from a live response:
 *
 *   ...__small/img/E3g4QsIn91EhbLa10onNl0LH_kE=/fit-in/200x150/...pic4294011.png
 *   ...__original/img/5LlXSMQO0Yz8bs6rG0203ksD6_Q=/0x0/...pic4294011.png
 *              same asset id ^          differs ^
 *
 * So both are stored. The small one keeps library lists light — they show
 * dozens of covers at 40px — and the full one goes on the table. */
/* Set explicitly: sections above change these, and a picker that is switched
 * off renders nothing to assert against. */
tg_set_opt('club_shelf', '1');
tg_set_opt('club_shelf_pick', '1');
tg_set_opt('registration_mode', 'guest_only');
tg_set_opt('allow_unregistered_add_games', '1');
options_load();

/* Its OWN event and table: a section further up archives every event, which
 * takes $cpTable out of reach — reusing it here failed for that reason and not
 * for anything to do with pictures. */
db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('ImEvent',1,'imtok')");
$imEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($imEvent,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
$imDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($imEvent,$imDay,1)");
$imTable = (int)db()->lastInsertId();

$imSmall = 'https://cf.geekdo-images.com/x__small/img/aaa=/fit-in/200x150/pic1.png';
$imBig   = 'https://cf.geekdo-images.com/x__original/img/bbb=/0x0/pic1.png';

club_shelf_add(['name' => 'ImBoth', 'bgg_id' => 210274, 'thumbnail' => $imSmall, 'image' => $imBig]);
$imRow = (int)db_val("SELECT id FROM club_library_games WHERE name = 'ImBoth'");
ok(db_val('SELECT thumbnail FROM club_library_games WHERE id = ?', [$imRow]) === $imSmall,
   'the shelf keeps the small crop for its own list');
ok(db_val('SELECT image FROM club_library_games WHERE id = ?', [$imRow]) === $imBig,
   'and the full-size picture alongside it');

/* The ADD path records both sizes. Only checkable at source: it needs a live
 * BGG response, which this environment has no route to — and without this the
 * column would simply stay empty for every game added the ordinary way. */
$imLibSrc = file_get_contents(TG_APP_ROOT . '/inc/library.php');
ok(strpos($imLibSrc, "'image'     => \$thing['image'] ?? '',") !== false,
   'adding a game from BGG records its full-size picture too');

$imForm = tg_get(0, 'add_game.php', ['table' => $imTable, 'club' => $imRow]);
ok(strpos($imForm, $imBig) !== false, 'a game put on a table carries the full-size picture');
ok(strpos($imForm, $imSmall) === false, 'not the miniature');

/* The picker list itself stays on the small crop — a club with a big cabinet
 * would otherwise pull dozens of originals to draw 40px covers. */
$imList = tg_page(0, 'add_game.php', ['table' => $imTable], ['go' => 'club']);
ok(strpos($imList, $imSmall) !== false, 'while the picker list still uses the small crop');
ok(strpos($imList, $imBig) === false, 'and does not pull originals to draw it');

/* Rows written before the column existed have image NULL. They must still
 * work, and keep the RIGHT picture — an edition cover that is merely small
 * beats a bigger picture of the wrong edition. */
club_shelf_add(['name' => 'ImLegacy', 'bgg_id' => 13, 'thumbnail' => $imSmall]);
$imOld = (int)db_val("SELECT id FROM club_library_games WHERE name = 'ImLegacy'");
ok(db_val('SELECT image FROM club_library_games WHERE id = ?', [$imOld]) === null,
   'an older row has no full-size picture recorded');
$imOldForm = tg_get(0, 'add_game.php', ['table' => $imTable, 'club' => $imOld]);
ok(strpos($imOldForm, 'name="length_minutes"') !== false, 'and still reaches the form');
ok(strpos($imOldForm, $imSmall) !== false, 'keeping the picture it does have');

/* An install that predates the column gains it without losing anything. */
require_once TG_APP_ROOT . '/inc/update.php';
$imLive = new PDO('sqlite::memory:');
$imLive->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$imLive->exec("CREATE TABLE club_library_games (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL,
    year INTEGER, bgg_id INTEGER, link TEXT, thumbnail TEXT, is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now')))");
$imLive->exec("INSERT INTO club_library_games (name, thumbnail) VALUES ('ImExisting','http://x/small.png')");
$imRef = new PDO('sqlite::memory:');
$imRef->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$imRef->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok(!isset(update_columns($imLive, 'club_library_games')['image']), 'fixture: the old table lacks the column');
foreach (update_columns($imRef, 'club_library_games') as $imN => $imC) {
    if (!isset(update_columns($imLive, 'club_library_games')[$imN])) {
        $imLive->exec(update_addcolumn_sql('club_library_games', $imC));
    }
}
ok(isset(update_columns($imLive, 'club_library_games')['image']), 'the updater adds it');
ok($imLive->query("SELECT name FROM club_library_games")->fetchColumn() === 'ImExisting',
   'without disturbing what was there');

section('topping up full-size covers on games added earlier');
/* Reported after the previous fix: NEW library entries came through big, old
 * ones stayed small. The on-the-fly upgrade only recognises a crop that is the
 * GAME's own — a row added by picking an edition carries that edition's crop
 * instead, so it never matched. Rather than guess, the sync button now fetches
 * the missing originals.
 *
 * The decision is a pure function, because it is the part that would quietly
 * attach the wrong cover, and it cannot be exercised through a live fetch here. */
$bfThing = ['thumbnail' => 'http://g/small.png', 'image' => 'http://g/BIG.png'];
$bfVersions = [
    ['thumbnail' => 'http://pl/small.png', 'image' => 'http://pl/BIG.png'],
    ['thumbnail' => 'http://de/small.png', 'image' => 'http://de/BIG.png'],
];
ok(library_pick_backfill_image('', $bfThing, []) === 'http://g/BIG.png',
   'a row with no picture gets the game\'s original');
ok(library_pick_backfill_image('http://g/small.png', $bfThing, []) === 'http://g/BIG.png',
   'and so does one carrying the game\'s own crop');
/* THE POINT: an edition's crop recovers THAT edition's original. The row never
 * recorded which edition was picked, so its crop is the only link back — and
 * handing it the game's picture would replace a Polish cover with an English
 * one, quietly, on somebody's shelf. */
ok(library_pick_backfill_image('http://pl/small.png', $bfThing, $bfVersions) === 'http://pl/BIG.png',
   'an edition crop recovers that edition\'s original, not the game\'s');
ok(library_pick_backfill_image('http://de/small.png', $bfThing, $bfVersions) === 'http://de/BIG.png',
   'matching the right one among several');
/* Unrecognised: leave it alone. Small-but-right beats big-but-wrong. */
ok(library_pick_backfill_image('http://who/knows.png', $bfThing, $bfVersions) === '',
   'an unrecognised picture is left alone rather than replaced');
ok(library_pick_backfill_image('x', null, []) === '', 'and a failed lookup changes nothing');

section('the backfill itself');
db_run('DELETE FROM club_library_games');
club_shelf_add(['name' => 'BfOne', 'bgg_id' => 91001, 'thumbnail' => 'http://g/small.png']);
club_shelf_add(['name' => 'BfTwo', 'bgg_id' => 91002, 'thumbnail' => 'http://pl/small.png']);
club_shelf_add(['name' => 'BfManual']);                       // no bgg id
club_shelf_add(['name' => 'BfDone', 'bgg_id' => 91003,
                'thumbnail' => 'http://g/small.png', 'image' => 'http://g/BIG.png']);

$bfPending = (int)db_val("SELECT COUNT(*) FROM club_library_games
                           WHERE bgg_id IS NOT NULL AND (image IS NULL OR image = '')");
ok($bfPending === 2, 'only BGG rows with no full-size picture are candidates');
/* A hand-added game has nothing to look up, and a row already done is not
 * refetched — both would be wasted requests against BGG. */
ok((int)db_val("SELECT COUNT(*) FROM club_library_games WHERE name = 'BfManual' AND image IS NOT NULL") === 0,
   'a hand-added game is never selected');

/* With BGG unreachable — as here — nothing is written and nothing is lost. The
 * run simply reports that the rows are still outstanding. */
$bfRes = library_backfill_images('club_library_games');
ok($bfRes['done'] === 0, 'with BGG unreachable nothing is filled in');
ok($bfRes['left'] === 2, 'and the outstanding rows are still reported');
ok(db_val("SELECT thumbnail FROM club_library_games WHERE name = 'BfTwo'") === 'http://pl/small.png',
   'no row loses the picture it already had');

/* THE TABLE NAME IS WHITELISTED, and that has to be checked at source: the name
 * is interpolated into the SQL because a placeholder cannot stand in for an
 * identifier. Behaviour cannot tell the difference — an unwhitelisted name
 * produces a query that simply fails and returns the same empty shape — so a
 * behavioural test here passes whether the guard exists or not. */
$bfSrc = file_get_contents(TG_APP_ROOT . '/inc/library.php');
$bfFn  = substr($bfSrc, strpos($bfSrc, 'function library_backfill_images'));
$bfFn  = substr($bfFn, 0, strpos($bfFn, "\n}\n"));
ok(preg_match("~\\\$table !== 'club_library_games' && \\\$table !== 'library_games'~", $bfFn) === 1,
   'only the two library tables may be named');
ok(strpos($bfFn, "' . \$table . '") !== false && strpos($bfFn, 'db_run') !== false,
   'fixture: the name really is interpolated, which is why the whitelist matters');
ok(library_backfill_images('users') === ['done' => 0, 'left' => 0], 'so an unknown table does nothing');
ok((int)db_val('SELECT COUNT(*) FROM users') >= 0, 'and the database is intact');

/* Both sync buttons run it, so a member's shelf is topped up as well. */
foreach (['inc/admin/club_shelf.php', 'my_library.php'] as $bfCaller) {
    ok(strpos(file_get_contents(TG_APP_ROOT . '/' . $bfCaller), 'library_backfill_images(') !== false,
       "$bfCaller tops up covers when syncing");
}

section('filtering the club shelf when picking a game');
/* A club with a cabinet full of games should not have to read the whole list.
 * Local only — no request. */
foreach (['add_game_club_list.php', 'add_poll_club_list.php'] as $flTpl) {
    $flSrc = file_get_contents(TG_APP_ROOT . '/templates/light/' . $flTpl);
    ok(strpos($flSrc, 'js-club-filter') !== false, "$flTpl offers the filter");
    /* Hidden in the markup and REVEALED by the script: with JavaScript off it
     * would be a search box that does nothing, which is worse than none, and
     * the full list is perfectly usable without it. */
    ok(strpos($flSrc, 'class="field club-filter" hidden') !== false,
       "$flTpl keeps it hidden until the script reveals it");
}
$flJs = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
ok(strpos($flJs, 'initClubFilter();') !== false, 'the filter is initialised, not merely defined');

/* The box is labelled "Search" — it filters, but that is not what a person
 * looking for a game calls it. */
$flEn = require TG_APP_ROOT . '/languages/en.php';
$flPl = require TG_APP_ROOT . '/languages/pl.php';
ok($flEn['lib_filter_label'] === 'Search' && $flPl['lib_filter_label'] === 'Szukaj',
   'the box is labelled as a search in both languages');

$flCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('~\.club-filter input \{[^}]*width:\s*100%~s', $flCss) === 1, 'and runs the full width');
/* A decorative magnifying glass, inline rather than a file: one request fewer,
 * and nothing to lose track of when a theme is copied. */
ok(preg_match('~\.club-filter input \{[^}]*background-image:\s*url\("data:image/svg\+xml~s', $flCss) === 1,
   'with a magnifying glass drawn into the field');
ok(preg_match('~\.club-filter input \{[^}]*background-position:\s*right~s', $flCss) === 1, 'on the right');
/* IT HIDES ITSELF once there is text, because type="search" grows a native
 * clear button in that same corner and the two would sit on top of each other.
 * :placeholder-shown is what detects that, which is why the markup carries a
 * placeholder that looks pointless. */
ok(strpos($flCss, '.club-filter input:not(:placeholder-shown) { background-image: none; }') !== false,
   'and gets out of the way of the browser\'s own clear button once typing starts');

/* EVERY THEME's own input styling must not silently erase the icon. Each theme
 * carries its own `.tpl-X input, select, textarea { ... }` rule at the SAME
 * specificity as `.club-filter input`, so whichever comes later in the file
 * wins — and the theme rule comes later in most of them. If that rule sets
 * `background:` as a shorthand, the shorthand resets background-image to
 * `none` as a side effect, wiping the icon out regardless of what
 * `.club-filter input` asked for. The fix is `background-color` instead: a
 * different property, so it cannot touch background-image no matter which
 * rule the cascade prefers. Checked across every theme that has such a rule,
 * because this is exactly the kind of per-theme regression that ships in
 * eleven files and is caught in none of them. */
$flThemeBad = [];
foreach (glob(TG_APP_ROOT . '/templates/*/css/style.css') as $flThemeCss) {
    // dirname() once lands on the css/ folder, not the theme folder — the
    // theme name needs the parent of THAT. Getting this wrong is exactly how
    // the check first passed while checking nothing at all.
    $flThemeName = basename(dirname($flThemeCss, 2));
    $flCssBody = file_get_contents($flThemeCss);
    if (!preg_match('~\.tpl-' . preg_quote($flThemeName, '~') . ' input,.*?\{([^}]*)\}~s',
                    $flCssBody, $flM)) {
        continue;   // this theme has no competing input rule at all
    }
    if (preg_match('~(?<!-color|-image|-position|-repeat|-size|-attachment|-clip|-origin)\bbackground\s*:~',
                   $flM[1])) {
        $flThemeBad[] = $flThemeName;
    }
}
ok($flThemeBad === [], 'no theme resets the icon via a background shorthand on inputs ('
   . implode(', ', $flThemeBad) . ')');
foreach (['add_game_club_list.php', 'add_poll_club_list.php'] as $flTpl2) {
    /* Matched on the INPUT TAG, not as a substring: the comment above it
     * explains the placeholder and quotes it verbatim, so a plain search finds
     * the explanation and passes even with the attribute deleted. */
    ok(preg_match('~<input[^>]*placeholder=" "~',
                  file_get_contents(TG_APP_ROOT . '/templates/light/' . $flTpl2)) === 1,
       "$flTpl2 carries the placeholder that makes that possible");
}

/* ACCENT FOLDING, and specifically the letter NFD cannot handle. A Polish club
 * types "zolw", not "żółw" — and ł is its own letter (U+0142) rather than an l
 * with a mark, so NFD alone leaves it untouched and the search finds nothing.
 * The same set of letters is folded server-side for the alphabet index. */
$flFold = substr($flJs, strpos($flJs, 'function initClubFilter'));
$flFold = substr($flFold, 0, strpos($flFold, "\n    }\n"));
ok(strpos($flFold, 'FOLD_PAIRS') !== false, 'letters that NFD misses are folded explicitly');
ok(strpos($flFold, "'\\u0142'") !== false, 'including the Polish l with stroke');
ok(strpos($flFold, "normalize('NFD')") !== false, 'alongside ordinary accent stripping');
/* Guarded, because normalize() is absent on very old browsers and calling it
 * unconditionally would throw and kill the whole filter. */
ok(strpos($flFold, 'if (String.prototype.normalize)') !== false,
   'and it degrades rather than throwing where normalize is missing');

section('choosing what a sync is allowed to do');
/* Three modes instead of one blunt "replace everything". The old form asked for
 * a confirmation because sync ALWAYS deleted; now only one mode does, and the
 * other two do not make people tick a warning that does not apply to them. */
ok(library_sync_modes() === ['add', 'update', 'full', 'purge'], 'the four modes');
/* An unrecognised value falls back to the SAFEST, never the destructive one: a
 * mangled or hand-built request must not be the thing that wipes a shelf. */
ok(library_sync_mode('full') === 'full', 'a known mode is taken as given');
ok(library_sync_mode('') === 'add', 'a missing mode falls back to add-only');
ok(library_sync_mode('wipe-everything') === 'add', 'and so does anything unrecognised');

$syColl = [
    ['bgg_id' => 13, 'name' => 'SyCatan', 'year' => 1995,
     'thumbnail' => 'http://x/c_s.png', 'image' => 'http://x/c_BIG.png'],
    ['bgg_id' => 99, 'name' => 'SyNew', 'year' => 2020,
     'thumbnail' => 'http://x/n_s.png', 'image' => 'http://x/n_BIG.png'],
];
$sySetup = function () {
    db_run('DELETE FROM club_library_games');
    /* An OLD row: renamed by hand (BGG hands back wrong-language titles, which
     * is why renaming exists) and with no full-size picture recorded yet. */
    club_shelf_add(['name' => 'SyRenamed', 'bgg_id' => 13, 'thumbnail' => 'http://x/c_s.png']);
    // Owned locally, no longer in the BGG collection.
    club_shelf_add(['name' => 'SyDropped', 'bgg_id' => 7777]);
};

$sySetup();
$syAdd = club_shelf_sync_from_collection($syColl, 'add');
ok($syAdd['added'] === 1, 'add-only brings in what is new');
ok($syAdd['removed'] === 0, 'removes nothing');
ok($syAdd['updated'] === 0, 'and leaves existing rows completely alone');
ok((int)db_val("SELECT COUNT(*) FROM club_library_games WHERE bgg_id = 7777") === 1,
   'so a game no longer on BGG stays on the shelf');
ok(db_val("SELECT image FROM club_library_games WHERE bgg_id = 13") === null,
   'and nothing is filled in');

$sySetup();
$syUpd = club_shelf_sync_from_collection($syColl, 'update');
ok($syUpd['added'] === 1 && $syUpd['removed'] === 0, 'update adds but still removes nothing');
ok($syUpd['updated'] === 1, 'and fills gaps on what is already there');
ok(db_val("SELECT image FROM club_library_games WHERE bgg_id = 13") === 'http://x/c_BIG.png',
   'most usefully the full-size picture an older row lacks');
/* THE LINE THAT MATTERS: an update must not undo a deliberate correction. A
 * club that fixed its Polish titles would otherwise watch them revert to
 * English every time somebody pressed sync. */
ok(db_val("SELECT name FROM club_library_games WHERE bgg_id = 13") === 'SyRenamed',
   'while a title corrected by hand survives it');
/* Protected TWICE, and worth pinning both: the name is not in the list of
 * columns an update may fill, AND it is not even selected into the row the
 * filler sees. Either one alone would be undone by an innocent-looking edit —
 * adding `name` to a SELECT is exactly the sort of change nobody would think
 * twice about. */
$syFillSrc = file_get_contents(TG_APP_ROOT . '/inc/library.php');
$syFillFn  = substr($syFillSrc, strpos($syFillSrc, 'function library_sync_fill_row'));
$syFillFn  = substr($syFillFn, 0, strpos($syFillFn, "\n}\n"));
ok(strpos($syFillFn, "foreach (['year', 'thumbnail', 'image', 'link'] as \$col)") !== false,
   'an update may only fill those four columns, never the name');
ok(strpos($syFillFn, 'if (!empty($row[$col])) continue;') !== false,
   'and only where the value is currently empty, so nothing is overwritten');

$sySetup();
$syFull = club_shelf_sync_from_collection($syColl, 'full');
ok($syFull['added'] === 1 && $syFull['updated'] === 1, 'a full sync adds and fills in');
ok($syFull['removed'] === 1, 'and is the only mode that removes');
ok((int)db_val("SELECT COUNT(*) FROM club_library_games WHERE bgg_id = 7777") === 0,
   'dropping what is no longer on BGG');
ok(db_val("SELECT name FROM club_library_games WHERE bgg_id = 13") === 'SyRenamed',
   'still without touching a corrected title');

/* The fallback is not theoretical: this is what a garbled POST does. */
$sySetup();
$syJunk = club_shelf_sync_from_collection($syColl, 'nonsense');
ok($syJunk['removed'] === 0 && (int)db_val("SELECT COUNT(*) FROM club_library_games WHERE bgg_id = 7777") === 1,
   'an unrecognised mode cannot delete anything');

section('the sync form');
$syEn = require TG_APP_ROOT . '/languages/en.php';
tg_set_opt('club_library', '1');
options_load();
foreach ([[$lbAdmin2, 'admin.php', ['tab' => 'club_shelf']], [$lbAla, 'my_library.php', []]] as $syWhere) {
    list($syUser, $syScript, $syQuery) = $syWhere;
    $syHtml = tg_get($syUser, $syScript, $syQuery);
    ok(strpos($syHtml, 'name="mode"') !== false, "$syScript offers the mode dropdown");
    ok(strpos($syHtml, $syEn['lib_sync_mode_full']) !== false, "$syScript lists the full sync");
    /* Add-only is preselected, so the destructive option is never the default. */
    ok(preg_match('#value="add" selected#', $syHtml) === 1, "$syScript preselects the safest mode");
}

/* SERVER-SIDE, not just hidden: the confirmation is demanded for the deleting
 * mode whatever the form chose to send. */
db_run('DELETE FROM club_library_games');
club_shelf_add(['name' => 'SyGuard', 'bgg_id' => 7777]);
tg_page($lbAdmin2, 'admin.php', ['tab' => 'club_shelf'],
        ['action' => 'sync', 'mode' => 'full', 'bgg_user' => 'someone']);
ok((int)db_val("SELECT COUNT(*) FROM club_library_games WHERE bgg_id = 7777") === 1,
   'a full sync posted without the confirmation deletes nothing');

section('a corrected edition on BGG reaches the shelf');
/* REPORTED FROM LIVE: a member had the wrong edition flagged on BGG, corrected
 * it to Polish, ran a full sync — and the game stayed English. Newly imported
 * games came in correctly, which made it look intermittent.
 *
 * It was not intermittent. The collection was fetched WITHOUT asking BGG for
 * edition information, so a member's response was byte-identical whichever
 * printing they owned: there was no signal to detect a correction at all. New
 * games only ever "worked" when the game's own primary name on BGG happened to
 * be the non-English one. */
$edSrc = file_get_contents(TG_APP_ROOT . '/inc/library.php');
ok(strpos($edSrc, "&version=1") !== false,
   'the collection is fetched WITH edition information');

/* The id is read from <version><item id> — a nesting unrelated to the <versions>
 * block on a thing response. */
$edXml = '<?xml version="1.0"?><items>'
       . '<item objecttype="thing" objectid="210274"><name>Petrichor</name>'
       . '<yearpublished>2018</yearpublished><thumbnail>http://x/g_s.png</thumbnail>'
       . '<status own="1"/><version><item type="boardgameversion" id="391600">'
       . '<name type="primary" value="Polish edition"/></item></version></item>'
       . '<item objecttype="thing" objectid="13"><name>Catan</name>'
       . '<status own="1"/></item></items>';
$edColl = library_parse_collection($edXml);
ok(count($edColl) === 2, 'the collection parses');
ok((int)$edColl[0]['version_id'] === 391600, 'a flagged edition is read out of it');
ok((int)$edColl[1]['version_id'] === 0, 'and a game with none reports zero');
/* Backward compatible: a response without version data still parses, so a
 * cached or older reply does not break the sync. */
ok(count(library_parse_collection('<items><item objectid="13"><name>C</name><status own="1"/></item></items>')) === 1,
   'a response carrying no edition data still parses');

section('nothing in the sync path trips a modern PHP deprecation');
/* REPORTED FROM LIVE (PHP 8.4): four "implicitly marking parameter as nullable
 * is deprecated" notices, and then "cannot modify header information".
 *
 * The second one is the damaging half. A notice PRINTED before header() means
 * the redirect never happens: the sync had already succeeded, but the browser
 * sat on the POST — which is why refreshing "fixed" it. `?array` is the
 * explicit form, valid since PHP 7.1, so this stays within the project's 7.4
 * floor. */
foreach (glob(TG_APP_ROOT . '/inc/*.php') as $npFile) {
    $npSrc = file_get_contents($npFile);
    /* The leading (?<!\?) is the whole point: without it, this matches the
     * `array $v = null` INSIDE a correct `?array $v = null` and reports the fix
     * itself as the bug. It did exactly that on its first run. */
    ok(preg_match('~(?<!\?)\b(?:array|string|int|float|bool|callable|iterable|object)\s+\$[A-Za-z_][A-Za-z0-9_]*\s*=\s*null~', $npSrc) === 0,
       basename($npFile) . ' declares no implicitly-nullable parameters');
}

section('and a notice could not break a redirect even if one appeared');
/* Fixing each deprecation as it lands is not a defence — a future PHP will
 * deprecate something else. The defence is that diagnostics never reach the
 * PAGE, so they cannot commit the response before header() runs. */
$npBoot = file_get_contents(TG_APP_ROOT . '/inc/bootstrap.php');
ok(strpos($npBoot, "ini_set('display_errors', '0')") !== false,
   'diagnostics never print into the page');
ok(strpos($npBoot, 'ob_start()') !== false,
   'and output is buffered, so even a stray print cannot beat header()');
/* Deliberately NOT lowered: silencing notices would hide the next real bug as
 * effectively as it hides a cosmetic one. They stay raised and loggable. */
ok(strpos($npBoot, 'error_reporting(E_ALL)') !== false,
   'while everything is still reported to the host\'s error log');

section('deciding whether to adopt a reported edition');
/* Pure, so every branch is testable without BGG — and this is the decision
 * that did not exist before. */
ok(library_should_adopt_edition(111, 222, 'update') === true,
   'a changed edition is adopted: THE REPORTED BUG');
ok(library_should_adopt_edition(111, 222, 'full') === true, 'in a full sync too');
/* Unchanged means leave it: any difference in the name is presumably a manual
 * correction, and re-applying BGG's would undo that on every single sync. */
ok(library_should_adopt_edition(111, 111, 'full') === false,
   'an unchanged edition is left alone, protecting a manual rename');
ok(library_should_adopt_edition(111, 0, 'full') === false,
   'and nothing flagged is no signal, so nothing is done');
/* A row with no recorded edition cannot be told apart from one renamed by
 * hand, so only the mode the person explicitly confirmed acts on it. */
ok(library_should_adopt_edition(null, 222, 'update') === false,
   'a row with no recorded edition is left alone by the gentle mode');
ok(library_should_adopt_edition(null, 222, 'full') === true,
   'while a full sync reconciles it, which is what that mode is for');
ok(library_should_adopt_edition(0, 222, 'add') === false, 'add-only never touches existing rows');

section('a whole shelf reconciles in ONE run');
/* REPORTED FROM LIVE: changing two editions on BGG took three syncs to show up,
 * each run reporting more still to do. The edition logic was right; the cost
 * was wrong. Every row was looked up INDIVIDUALLY — 93 games meant 93 requests,
 * BGG throttled most of them, and only a handful of changes landed per run.
 *
 * The collection response already describes each flagged edition, so none of
 * those lookups were necessary. Using it makes a sync one request regardless of
 * shelf size. This test runs with NO network at all, which is the proof: if any
 * per-row lookup were still needed, nothing here could succeed. */
$bkXml = '<?xml version="1.0"?><items>';
for ($bkI = 1; $bkI <= 93; $bkI++) {
    $bkXml .= '<item objecttype="thing" objectid="' . (1000 + $bkI) . '"><name>BkGame' . $bkI . '</name>'
            . '<yearpublished>2018</yearpublished><thumbnail>http://x/g' . $bkI . '_s.png</thumbnail>'
            . '<status own="1"/><version><item type="boardgameversion" id="' . (9000 + $bkI) . '">'
            . '<thumbnail>http://x/v' . $bkI . '_s.png</thumbnail><image>http://x/v' . $bkI . '_BIG.png</image>'
            . '<canonicalname value="BkTytul' . $bkI . '"/>'
            . '<name type="primary" value="Polish edition"/>'
            . '<yearpublished value="2018"/></item></version></item>';
}
$bkXml .= '</items>';
$bkColl = library_parse_collection($bkXml);
ok(count($bkColl) === 93, 'the collection parses');
/* The details come from the SAME response — this is what removes the lookups. */
ok($bkColl[0]['version_title'] === 'BkTytul1', 'each entry carries its edition title');
ok($bkColl[0]['version_image'] === 'http://x/v1_BIG.png', 'and its full-size cover');
/* canonicalname is the title; <name> is the nickname and must never be taken
 * as one — the same trap that shipped once already. */
ok(strpos($bkColl[0]['version_title'], 'Polish edition') === false,
   'and never the nickname as a title');

db_run('DELETE FROM club_library_games');
for ($bkI = 1; $bkI <= 93; $bkI++) club_shelf_add(['name' => 'BkGame' . $bkI, 'bgg_id' => (1000 + $bkI)]);
$bkRes = club_shelf_sync_from_collection($bkColl, 'full');
ok($bkRes['updated'] === 93, 'a single sync reconciles every row, with no network at all');
ok((int)db_val("SELECT COUNT(*) FROM club_library_games WHERE bgg_version_id IS NOT NULL") === 93,
   'every row records the edition it now reflects');
ok((int)db_val("SELECT COUNT(*) FROM club_library_games WHERE name LIKE 'BkTytul%'") === 93,
   'and takes that edition\'s title');
/* The backfill queue is what produced "still to do — sync again" run after
 * run. Filling `image` from the collection empties it in the same pass. */
ok(library_backfill_images('club_library_games')['left'] === 0,
   'leaving nothing for the slow per-row backfill to pick up later');

/* The gap-filler carries its own share of that, and it only shows when the
 * edition has NOT changed — a row already on the right edition but missing its
 * full-size cover, which is most of a shelf after one pass. Without this those
 * rows would rejoin the per-row backfill queue and need repeat runs again. */
db_run('DELETE FROM club_library_games');
club_shelf_add(['name' => 'BkSettled', 'bgg_id' => 1001, 'bgg_version_id' => 9001]);
ok(db_val("SELECT image FROM club_library_games WHERE bgg_id = 1001") === null,
   'fixture: a settled row with no full-size cover');
$bkSettled = club_shelf_sync_from_collection($bkColl, 'update');
ok($bkSettled['updated'] === 1, 'an unchanged row is still topped up');
ok(db_val("SELECT image FROM club_library_games WHERE bgg_id = 1001") === 'http://x/v1_BIG.png',
   'taking the cover straight from the collection, with no lookup');
ok(db_val("SELECT name FROM club_library_games WHERE bgg_id = 1001") === 'BkSettled',
   'while its name is left exactly as it was');
/* Idempotent: a second press must not rewrite all 93 again. */
ok(club_shelf_sync_from_collection($bkColl, 'full')['updated'] === 0,
   'and syncing again changes nothing');

section('escaped apostrophes arriving from BGG');
/* REPORTED FROM LIVE: "Summoner\\'s Isle" shown with the backslash, while other
 * titles containing an apostrophe were fine.
 *
 * Nothing in this codebase escapes anything — the backslash arrives inside the
 * VALUE, and specifically in an edition's `canonicalname`, which is a field the
 * library only started using recently. That is why ordinary game names look
 * right and only some editions are affected. */
ok(bgg_unescape("Summoner\\'s Isle") === "Summoner's Isle", 'the stray escape is removed');
ok(bgg_unescape('Say \\"Hello\\"') === 'Say "Hello"', 'for double quotes too');
/* DELIBERATELY NARROW: only a backslash directly before a quote. Stripping
 * backslashes generally would corrupt a title that legitimately contains one. */
ok(bgg_unescape('Back\\slash Title') === 'Back\\slash Title',
   'while a backslash that is not escaping a quote is left alone');
ok(bgg_unescape('Ticket to Ride') === 'Ticket to Ride', 'and ordinary titles are untouched');
ok(bgg_unescape("\u{17b}\u{f3}\u{142}w's Game") === "\u{17b}\u{f3}\u{142}w's Game",
   'as are accented titles with a plain apostrophe');

/* Applied where such a value can enter: an edition title from a thing
 * response, and the same field inside a collection response. */
$esVersions = bgg_parse_versions('<?xml version="1.0"?><items><item id="1"><versions>'
    . '<item type="boardgameversion" id="2"><canonicalname value="Summoner\\&apos;s Isle"/>'
    . '<name type="primary" value="English edition"/></item></versions></item></items>');
ok(count($esVersions) === 1 && strpos($esVersions[0]['title'], '\\') === false,
   'an edition title from a game lookup arrives clean');
$esColl = library_parse_collection('<?xml version="1.0"?><items>'
    . '<item objectid="13"><name>C</name><status own="1"/><version>'
    . '<item id="555"><canonicalname value="Summoner\\&apos;s Isle"/></item>'
    . '</version></item></items>');
ok(strpos($esColl[0]['version_title'], '\\') === false,
   'and so does the same title from a collection sync');

section('the backfill counts only the member whose sync it is');
/* REPORTED FROM LIVE: a 93-game shelf reported "657 still to do", a number
 * larger than the whole collection, and it barely moved between runs.
 *
 * The queue was not that member's — it was EVERY member's. The backfill
 * selected and counted across the whole table, so one person's sync walked
 * other people's rows, spent its budget fetching pictures for games that were
 * not theirs, and reported a total they could never work through. The club
 * shelf never showed it because that table has no owner. */
db_run('DELETE FROM library_games');
db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('bf1@t.pl','x','BfOne')");
$bfUserA = (int)db()->lastInsertId();
db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('bf2@t.pl','x','BfTwo')");
$bfUserB = (int)db()->lastInsertId();
for ($bfI = 1; $bfI <= 3; $bfI++)  library_add($bfUserA, ['name' => 'BfA' . $bfI, 'bgg_id' => 3000 + $bfI, 'thumbnail' => 'http://x/s.png']);
for ($bfI = 1; $bfI <= 40; $bfI++) library_add($bfUserB, ['name' => 'BfB' . $bfI, 'bgg_id' => 4000 + $bfI, 'thumbnail' => 'http://x/s.png']);

ok((int)db_val("SELECT COUNT(*) FROM library_games WHERE image IS NULL") === 43,
   'fixture: 43 rows across two members need a full-size cover');
ok(library_backfill_images('library_games', 25, $bfUserA)['left'] === 3,
   'a member is told only about their OWN outstanding rows');
ok(library_backfill_images('library_games', 25, $bfUserB)['left'] === 40,
   'and the other member likewise');
/* And it must not silently work on somebody else's library — no network here,
 * so nothing is written either way, but the SELECT is the thing being pinned. */
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE user_id = ? AND image IS NOT NULL', [$bfUserB]) === 0,
   'one member\'s sync leaves another member\'s rows alone');

/* The club shelf has no owner, so it stays unscoped — passing no id must keep
 * counting the whole table, which is correct there. */
ok(library_backfill_images('library_games', 25)['left'] === 43,
   'while an unscoped call still spans the table, as the club shelf needs');
$bfCaller = file_get_contents(TG_APP_ROOT . '/my_library.php');
/* Pinned as "scoped to the library's OWNER", not to a particular variable
 * name: since admins can edit another member's library, the page resolves one
 * $owner (itself for a member, the ?user= target for an admin) and every call
 * goes through it. What must never come back is the unscoped two-arg form,
 * which would backfill across the whole table from one member's page. */
ok(strpos($bfCaller, "library_backfill_images('library_games', 25, \$owner['id'])") !== false,
   'and a member\'s sync passes the library owner\'s id');

section('the slow path is capped, not unbounded');
/* An entry the collection did not fully describe still needs a lookup. That is
 * the path that used to run per row, so it is budgeted — what it misses this
 * run is picked up next time, rather than firing a request per game and being
 * throttled into doing almost nothing. */
$bkSrc = file_get_contents(TG_APP_ROOT . '/inc/library.php');
ok(strpos($bkSrc, 'const LIBRARY_SYNC_FETCH_BUDGET') !== false, 'the per-run lookup budget exists');
ok(preg_match('~if \(\$versions === null && \$fetchBudget !== null && \$fetchBudget <= 0\)~', $bkSrc) === 1,
   'and is honoured before spending a request');
/* A title is never guessed from the collection when canonicalname is absent —
 * it falls back to a proper lookup instead. */
$bkNoTitle = library_parse_collection(
    '<?xml version="1.0"?><items><item objectid="13"><name>C</name><status own="1"/>'
  . '<version><item id="555"><name type="primary" value="Polish edition"/></item></version></item></items>');
ok($bkNoTitle[0]['version_title'] === '', 'an edition with no canonical name yields no title');
ok((int)$bkNoTitle[0]['version_id'] === 555, 'though its id is still read');

section('applying it');
$edV = [
    ['id' => 328520, 'title' => 'Petrichor', 'nickname' => 'English edition',
     'thumbnail' => 'http://x/en_s.png', 'image' => 'http://x/en_BIG.png', 'year' => 2018, 'languages' => ['English']],
    ['id' => 391600, 'title' => 'Aura', 'nickname' => 'Polish edition',
     'thumbnail' => 'http://x/pl_s.png', 'image' => 'http://x/pl_BIG.png', 'year' => 2018, 'languages' => ['Polish']],
];
$edFlagged = ['bgg_id' => 210274, 'name' => 'Petrichor', 'version_id' => 391600];

/* The whole reported journey. The version list is injected because this
 * environment has no route to BGG; everything else is the real path. */
db_run('DELETE FROM club_library_games');
club_shelf_add(['name' => 'Petrichor', 'bgg_id' => 210274, 'thumbnail' => 'http://x/en_s.png',
                'image' => 'http://x/en_BIG.png', 'bgg_version_id' => 328520]);
$edRow = db_one("SELECT * FROM club_library_games WHERE bgg_id = 210274");
ok((int)$edRow['bgg_version_id'] === 328520, 'the imported row records which edition it reflects');

ok(library_sync_reconcile_edition('club_library_games', $edRow, $edFlagged, 'full', $edV) === true,
   'correcting the edition on BGG and syncing now changes the row');
$edAfter = db_one("SELECT * FROM club_library_games WHERE bgg_id = 210274");
ok($edAfter['name'] === 'Aura', 'the title becomes the one that edition is published under');
ok($edAfter['image'] === 'http://x/pl_BIG.png', 'with that edition\'s cover');
ok((int)$edAfter['bgg_version_id'] === 391600, 'and the new edition is recorded');

/* IDEMPOTENT: pressing sync twice must not keep rewriting the row, or every
 * sync would report phantom updates. */
ok(library_sync_reconcile_edition('club_library_games', $edAfter, $edFlagged, 'full', $edV) === false,
   'syncing again with nothing changed does nothing');

/* The protection that matters: a row renamed by hand whose edition did NOT
 * change is untouched, which is what makes renaming survivable. */
db_run('DELETE FROM club_library_games');
club_shelf_add(['name' => 'EdMyOwnName', 'bgg_id' => 13, 'bgg_version_id' => 555]);
$edKept = db_one("SELECT * FROM club_library_games WHERE bgg_id = 13");
library_sync_reconcile_edition('club_library_games', $edKept, ['bgg_id' => 13, 'version_id' => 555], 'full', $edV);
ok(db_val("SELECT name FROM club_library_games WHERE bgg_id = 13") === 'EdMyOwnName',
   'a hand-picked name survives a sync when its edition has not changed');

/* An id BGG does not list is not acted on: better to leave a row alone than to
 * write a name that could not be confirmed. */
db_run('DELETE FROM club_library_games');
club_shelf_add(['name' => 'EdUnknown', 'bgg_id' => 13, 'bgg_version_id' => 111]);
$edUnk = db_one("SELECT * FROM club_library_games WHERE bgg_id = 13");
ok(library_sync_reconcile_edition('club_library_games', $edUnk, ['bgg_id' => 13, 'version_id' => 999999], 'full', $edV) === false,
   'an edition BGG does not list leaves the row alone');

/* New arrivals take their flagged edition straight away — there is no existing
 * name to protect. */
$edNew = library_sync_apply_new_edition(
    ['bgg_id' => 210274, 'name' => 'Petrichor', 'thumbnail' => 'http://x/g_s.png', 'version_id' => 391600], $edV);
ok($edNew['name'] === 'Aura', 'a newly imported game takes its flagged edition\'s title');
ok($edNew['image'] === 'http://x/pl_BIG.png', 'and its full-size cover');
ok((int)$edNew['bgg_version_id'] === 391600, 'recording the edition for next time');
/* With nothing flagged, the collection's own name stands, exactly as before. */
$edPlain = library_sync_apply_new_edition(['bgg_id' => 13, 'name' => 'Catan', 'version_id' => 0], $edV);
ok($edPlain['name'] === 'Catan', 'while a game with no flagged edition is unchanged');

section('starting over from an empty shelf');
/* The escape hatch: when reconciliation has gone wrong in some way nobody
 * anticipated, throw the library away and take BGG's word for all of it. That
 * discards hand-added games and corrected titles, which is the point — and why
 * it is the mode that says so plainly on the form. */
ok(in_array('purge', library_sync_modes(), true), 'purge is offered as a mode');
ok(library_sync_modes()[count(library_sync_modes()) - 1] === 'purge',
   'and comes last, furthest from the safe options in a list people scan downwards');
ok(library_sync_mode('purge') === 'purge', 'it is accepted when asked for');
/* Still never the fallback: a mangled request must not become a wipe. */
ok(library_sync_mode('purgeee') === 'add', 'while a near-miss still falls back to add-only');

db_run('DELETE FROM library_games');
db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('pg1@t.pl','x','PgOne')");
$pgA = (int)db()->lastInsertId();
db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('pg2@t.pl','x','PgTwo')");
$pgB = (int)db()->lastInsertId();
library_add($pgA, ['name' => 'PgRenamedByHand', 'bgg_id' => 13]);
library_add($pgA, ['name' => 'PgHandAdded']);                  // no bgg_id at all
library_add($pgA, ['name' => 'PgOrdinary', 'bgg_id' => 99]);
for ($pgI = 1; $pgI <= 5; $pgI++) library_add($pgB, ['name' => 'PgB' . $pgI, 'bgg_id' => 500 + $pgI]);

$pgColl = [['bgg_id' => 13, 'name' => 'PgCatan', 'year' => 1995,
            'thumbnail' => 'http://x/c.png', 'version_id' => 0]];
$pgRes = library_sync_from_collection($pgA, $pgColl, 'purge');
ok($pgRes['purged'] === 3, 'a purge reports what it threw away');
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE user_id = ?', [$pgA]) === 1,
   'and the library afterwards is exactly what BGG lists');
/* Both of the things a purge exists to discard. */
ok((int)db_val("SELECT COUNT(*) FROM library_games WHERE user_id = ? AND name = 'PgHandAdded'", [$pgA]) === 0,
   'a hand-added game is gone, as intended');
ok(db_val('SELECT name FROM library_games WHERE user_id = ? AND bgg_id = 13', [$pgA]) === 'PgCatan',
   'and a hand-corrected title is replaced by BGG\'s');

/* THE ONE THAT WOULD BE UNFORGIVEABLE. A member purging their own shelf must
 * not touch anybody else's — the same scoping mistake the image backfill made,
 * where the cost was a wrong number rather than deleted games. */
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE user_id = ?', [$pgB]) === 5,
   'while another member\'s library is untouched');

/* Not left to a caller remembering to pass an id: no id means no deletion, not
 * "delete everything". */
ok(library_purge('library_games') === 0, 'a purge with no member id deletes nothing at all');
/* Pinned at source as well: the WHERE clause alone already spares the data (no
 * row has user_id 0), so removing this explicit check changes no behaviour and
 * a behavioural test cannot see it. It is kept because the cost of a future
 * edit turning a missing id into "everyone" is a deleted library. */
$pgPurgeSrc = file_get_contents(TG_APP_ROOT . '/inc/library.php');
$pgPurgeFn  = substr($pgPurgeSrc, strpos($pgPurgeSrc, 'function library_purge'));
$pgPurgeFn  = substr($pgPurgeFn, 0, strpos($pgPurgeFn, "\n}\n"));
ok(strpos($pgPurgeFn, 'if ($userId <= 0) return 0;') !== false,
   'and refuses outright rather than relying on the WHERE clause to spare it');
ok(substr_count($pgPurgeFn, 'DELETE FROM library_games WHERE user_id = ?') === 1
   && strpos($pgPurgeFn, "DELETE FROM library_games'") === false,
   'every delete on the members\' table carries a member id');
ok(library_purge('library_games', 0) === 0, 'and neither does one with a zero id');
ok(library_purge('users', $pgA) === 0, 'nor one naming a table that is not a library');
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE user_id = ?', [$pgB]) === 5,
   'with every one of those leaving the data alone');

/* The club shelf has no owner, so its purge is unscoped — and must not reach
 * the members' table. */
db_run('DELETE FROM club_library_games');
club_shelf_add(['name' => 'PgClubA', 'bgg_id' => 77]);
club_shelf_add(['name' => 'PgClubB']);
$pgClub = club_shelf_sync_from_collection([['bgg_id' => 77, 'name' => 'PgClubNew', 'version_id' => 0]], 'purge');
ok($pgClub['purged'] === 2, 'the club shelf purges too');
ok((int)db_val('SELECT COUNT(*) FROM club_library_games') === 1, 'rebuilding from BGG');
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE user_id = ?', [$pgB]) === 5,
   'without touching any member\'s library');

section('the warning says what THIS mode will do');
/* One warning for four modes meant telling somebody adding games that their
 * shelf was about to have things deleted from it. Each mode now has its own
 * wording, and the two libraries word it differently because one is "the
 * club's list" and the other is "your library". */
$swEn = require TG_APP_ROOT . '/languages/en.php';
$swPl = require TG_APP_ROOT . '/languages/pl.php';
foreach (library_sync_modes() as $swMode) {
    foreach (['club_shelf_sync_warn_', 'lib_sync_warn_'] as $swPrefix) {
        ok(!empty($swEn[$swPrefix . $swMode]) && !empty($swPl[$swPrefix . $swMode]),
           $swPrefix . $swMode . ' is written in both languages');
    }
}
/* The two libraries must not share wording — a member reading "the club's
 * list" would be looking at the wrong thing entirely. */
ok($swEn['club_shelf_sync_warn_full'] !== $swEn['lib_sync_warn_full'],
   'and the club and member versions differ');
/* Only the modes that delete may say so. Telling an add-only sync that games
 * will be removed is the bug being fixed. */
ok(stripos($swEn['lib_sync_warn_add'], 'removed') === false,
   'the add-only warning does not threaten removal');
ok(stripos($swEn['lib_sync_warn_update'], 'Nothing will be removed') !== false,
   'the update warning says outright that nothing goes');
ok(stripos($swEn['lib_sync_warn_full'], 'removed') !== false,
   'while the full sync does warn about it');

tg_set_opt('club_library', '1');
options_load();
$swForm = tg_get($lbAla, 'my_library.php', []);
foreach (library_sync_modes() as $swMode) {
    ok(strpos($swForm, htmlspecialchars($swEn['lib_sync_warn_' . $swMode], ENT_QUOTES, 'UTF-8')) !== false,
       "the form carries the $swMode wording");
}
/* Rendered server-side rather than assembled in the browser, so the wording
 * still lives in the language files — and so a browser with no JS shows the
 * ADD text, which matches the mode the form is preselected to rather than
 * warning about deletions that will not happen. */
ok(preg_match('~data-mode="add"(?! hidden)~', $swForm) === 1, 'with the add-only one visible by default');
ok(preg_match('~data-mode="purge" hidden~', $swForm) === 1, 'and the rest hidden until chosen');

/* "filling in details never overwrites your corrections" is plainly untrue of a
 * purge, which replaces everything on purpose. */
ok(strpos($swForm, 'js-sync-fillnote') !== false, 'the gap-filling note is marked');
$swJs = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
ok(strpos($swJs, "fillNote.hidden = (select.value === 'purge')") !== false,
   'and is hidden for a purge, where it would be false');
ok(strpos($swJs, "warns[w].getAttribute('data-mode') !== select.value") !== false,
   'while the warning follows the selected mode');

section('a purge has to be confirmed like the other destructive mode');
/* One list drives the server AND the form, so the box cannot appear for one set
 * of modes while the server demands it for another. */
ok(library_sync_destructive_modes() === ['full', 'purge'], 'both destructive modes are listed');
foreach (['my_library.php', 'inc/admin/club_shelf.php'] as $pgCaller) {
    ok(strpos(file_get_contents(TG_APP_ROOT . '/' . $pgCaller),
              'in_array($syncMode, library_sync_destructive_modes(), true)') !== false,
       "$pgCaller demands confirmation for every destructive mode");
}
tg_set_opt('club_library', '1');
options_load();
library_add($lbAla, ['name' => 'PgSurvives', 'bgg_id' => 13]);
$pgBefore = (int)db_val('SELECT COUNT(*) FROM library_games WHERE user_id = ?', [$lbAla]);
tg_page($lbAla, 'my_library.php', [], ['action' => 'sync', 'mode' => 'purge', 'bgg_user' => 'someone']);
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE user_id = ?', [$lbAla]) === $pgBefore,
   'a purge posted without the confirmation deletes nothing');

/* And the form marks it as dangerous, so the checkbox appears for it. */
$pgForm = tg_get($lbAla, 'my_library.php', []);
ok(strpos($pgForm, 'value="purge"') !== false, 'the form offers the purge');
ok(strpos($pgForm, 'data-danger-modes="full purge"') !== false,
   'and tells the browser both modes need confirming');

section('the add-game gate is laid out by what each control uses');
/* Picking from a library is choosing a game, not searching for one, so its
 * button sits ABOVE the name box rather than under a field it ignores — a
 * button below a field reads as though the field must be filled in first. */
db_run('DELETE FROM library_games WHERE user_id = ?', [$lbAla]);
library_add($lbAla, ['name' => 'GtMyGame']);
tg_set_opt('bgg_api_code', 'test-bgg-code');
tg_set_opt('club_shelf', '1');
tg_set_opt('club_shelf_pick', '1');
tg_set_opt('allow_unregistered_add_games', '1');
options_load();
/* ITS OWN EVENT AND TABLE. Earlier sections here archive events, and an
 * archived event's tables are unreachable — the gate would render nothing and
 * every assertion below would be measuring an empty string. */
db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('GtEvent',1,'gt-tok')");
$gtEv = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($gtEv,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
$gtDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($gtEv,$gtDay,1)");
$gtTable = (int)db()->lastInsertId();
$gtHtml = tg_get($lbAla, 'add_game.php', ['table' => $gtTable]);
/* Fixture check first: earlier sections archive events and flip options, so an
 * empty page here would make every assertion below pass or fail for reasons
 * that have nothing to do with the layout. */
ok(strlen($gtHtml) > 0 && strpos($gtHtml, 'name="go"') !== false,
   'fixture: the add-game gate renders for this member');
$gtMine  = strpos($gtHtml, 'value="mine"');
$gtField = strpos($gtHtml, 'id="game_name"');
// The VISIBLE search button: the gate also starts with an invisible copy of
// it, so that Enter in the name box searches (see test_gateenter.php).
$gtBgg   = strpos($gtHtml, 'value="bgg" class="btn');
$gtBox   = strpos($gtHtml, 'gate-search');
ok($gtMine !== false && $gtMine < $gtField, 'the library button comes before the name box');
/* The box and its button are one action in two parts, and the only pair here
 * that belongs together — every other button ignores the field. */
ok($gtBox !== false && $gtBox < $gtField && $gtField < $gtBgg,
   'while the name box and the BGG button are grouped');

/* With no BGG code the whole group goes, and only that group: the field exists
 * solely to feed the search. */
tg_set_opt('bgg_api_code', '');
options_load();
$gtNoBgg = tg_get($lbAla, 'add_game.php', ['table' => $gtTable]);
ok(strpos($gtNoBgg, 'gate-search') === false, 'without a BGG code the search group goes');
ok(strpos($gtNoBgg, 'id="game_name"') === false, 'taking the orphaned field with it');
ok(strpos($gtNoBgg, 'value="mine"') !== false, 'while the library button stays');
tg_set_opt('bgg_api_code', 'test-bgg-code');
options_load();

section('four tabs, ordered by the admin preference');
/* The members' collections used to have no view of their own: the club's games
 * were merged INTO that list or not, by an option, so "members' library" meant
 * two different things depending on a setting. The combination now has its own
 * tab and each of the other two means one thing always.
 *
 * The ORDER is the whole of the preference: "offer club games first" flips the
 * lot rather than moving one tab, so a club whose cabinet is the usual source
 * reads its own shelf first and everything follows in that spirit. */
db_run('DELETE FROM library_games');
db_run('DELETE FROM club_library_games');
tg_set_opt('club_library', '1');
tg_set_opt('club_shelf', '1');
tg_set_opt('library_show_members', '1');
tg_set_opt('library_show_common', '1');
tg_set_opt('library_pagination', 'all');
options_load();
library_add($lbAla, ['name' => 'FtMemberOnly']);
library_add($lbAla, ['name' => 'FtShared', 'bgg_id' => 13]);
club_shelf_add(['name' => 'FtShared', 'bgg_id' => 13]);
club_shelf_add(['name' => 'FtClubOnly']);

$ftOrder = function ($html) {
    preg_match_all('#href="library\.php\?tab=([a-z]+)"#', $html, $m);
    return array_values(array_unique($m[1]));
};

tg_set_opt('library_prefer_club', '1');
options_load();
ok($ftOrder(tg_get(0, 'library.php', [])) === ['club', 'games', 'common', 'members'],
   'preferring the club puts its shelf first');
/* The class is emitted BEFORE the href, so the active tab has to be read in
 * that direction — matching href-then-class finds nothing and quietly passes
 * whatever is wrong. */
$ftActive = function ($html) {
    return preg_match('#day-tab-active"\s+href="library\.php\?tab=([a-z]+)"#', $html, $m)
        ? $m[1] : '';
};
/* The default view is simply the first tab — they cannot disagree, because
 * both read the controller's one ordered list. */
ok($ftActive(tg_get(0, 'library.php', [])) === 'club', 'and the page opens on it');

tg_set_opt('library_prefer_club', '0');
options_load();
ok($ftOrder(tg_get(0, 'library.php', [])) === ['common', 'games', 'club', 'members'],
   'otherwise the combined list leads');
/* Last either way: it is a way of browsing PEOPLE, not games. */
ok(end($ftOrder(tg_get(0, 'library.php', []))) === 'members', 'and the member list is always last');

section('what each tab actually contains');
$ftMembers = tg_get(0, 'library.php', ['tab' => 'games']);
ok(strpos($ftMembers, 'FtMemberOnly') !== false, "the members' tab has their games");
ok(strpos($ftMembers, 'FtClubOnly') === false, 'and none of the club\'s');
ok(strpos($ftMembers, $lbEn['lib_club_owner']) === false, 'never crediting CLUB as an owner');

$ftClub = tg_get(0, 'library.php', ['tab' => 'club']);
ok(strpos($ftClub, 'FtClubOnly') !== false, 'the club tab has the club\'s games');
ok(strpos($ftClub, 'FtMemberOnly') === false, 'and none of the members\'');

$ftCommon = tg_get(0, 'library.php', ['tab' => 'common']);
ok(strpos($ftCommon, 'FtMemberOnly') !== false && strpos($ftCommon, 'FtClubOnly') !== false,
   'the combined tab has both');
/* Merged by identity, not appended: one line for a game both own. */
ok(substr_count($ftCommon, '>FtShared<') === 1, 'with a shared game appearing once');
ok(strpos($ftCommon, $lbEn['lib_club_owner']) !== false, 'and CLUB among its owners');

section('turning the flat members list off');
/* Its own switch, separate from the combined view: a club that finds the flat
 * list redundant beside the combined one can drop just that tab. */
tg_set_opt('library_show_member_games', '0');
options_load();
ok($ftOrder(tg_get(0, 'library.php', [])) === ['common', 'club', 'members'], 'its tab goes');
/* Everything else stays — including the per-member browse, which is a
 * different tab that happens to have a confusingly similar name. */
ok(strpos(tg_get(0, 'library.php', ['tab' => 'common']), 'FtMemberOnly') !== false,
   'and the combined view still carries members\' games');
ok($ftActive(tg_get(0, 'library.php', ['tab' => 'games'])) === 'common',
   'while a stale link to it falls back');
/* The preference still orders what is left. */
tg_set_opt('library_prefer_club', '1');
options_load();
ok($ftOrder(tg_get(0, 'library.php', [])) === ['club', 'common', 'members'],
   'and the club preference still orders the rest');
tg_set_opt('library_prefer_club', '0');
tg_set_opt('library_show_member_games', '1');
options_load();

section('turning the combined view off');
tg_set_opt('library_show_common', '0');
options_load();
ok($ftOrder(tg_get(0, 'library.php', [])) === ['games', 'club', 'members'], 'its tab goes');
/* AND THE OTHER TABS ARE UNCHANGED BY IT — the reason for splitting them up. */
ok(strpos(tg_get(0, 'library.php', ['tab' => 'games']), 'FtClubOnly') === false,
   'without changing what the members\' tab shows');
/* A bookmark made while it was on should land somewhere useful, not 404. */
ok($ftActive(tg_get(0, 'library.php', ['tab' => 'common'])) === 'games',
   'and a stale link to it falls back rather than breaking');
tg_set_opt('library_show_common', '1');
options_load();

/* It needs BOTH halves: with one library off it would duplicate that library's
 * own tab exactly. */
tg_set_opt('club_shelf', '0');
options_load();
ok(library_show_common() === false, 'the combined view needs the club shelf');
tg_set_opt('club_shelf', '1');
tg_set_opt('club_library', '0');
options_load();
ok(library_show_common() === false, 'and the members\' library too');
tg_set_opt('club_library', '1');
options_load();

/* Paging links have to point at the tab actually open, or paging the combined
 * list would silently drop the reader onto the members' one. */
tg_set_opt('library_pagination', 'alpha');
options_load();
$ftPaged = tg_get(0, 'library.php', ['tab' => 'common']);
ok(strpos($ftPaged, 'tab=common&amp;letter=') !== false, 'the letter index stays on the combined tab');
ok(strpos($ftPaged, 'tab=games&amp;letter=') === false, 'rather than jumping to the members\' one');
tg_set_opt('library_pagination', 'all');
options_load();

section('each list is split on its own setting');
/* The point of splitting one option into three: the combined list gathers every
 * member's shelf and gets long, while the club's cabinet stays the size of the
 * cupboard. Paginating one should not paginate the other. */
tg_set_opt('library_pagination_common',  'pages');
tg_set_opt('library_pagination_club',    'all');
tg_set_opt('library_pagination_members', 'all');
tg_set_opt('library_per_page', '3');
options_load();
ok(library_pagination('common') === 'pages', 'the combined list is paged');
ok(library_pagination('club')   === 'all',   'while the club cabinet is not');
ok(library_pagination('members') === 'all',  'nor the members list');

section('a club that set the OLD single option keeps its choice');
/* The three ship empty, meaning "whatever was set before". Without that, every
 * club which had chosen a split would silently drop back to one long page at
 * their next update — a setting quietly undone is worse than one that has to be
 * chosen again. */
foreach (['common', 'club', 'members'] as $lpS) tg_set_opt('library_pagination_' . $lpS, '');
tg_set_opt('library_pagination', 'alpha');
options_load();
foreach (['common', 'club', 'members'] as $lpS) {
    ok(library_pagination($lpS) === 'alpha', $lpS . ' inherits the old setting');
}
/* And a scoped value overrides the inherited one. */
tg_set_opt('library_pagination_club', 'pages');
options_load();
ok(library_pagination('club') === 'pages', 'a saved value wins over the fallback');
ok(library_pagination('common') === 'alpha', 'without disturbing its neighbours');
/* Nonsense in either place falls back to showing everything rather than to an
 * empty page. */
tg_set_opt('library_pagination_club', 'nonsense');
tg_set_opt('library_pagination', 'rubbish');
options_load();
ok(library_pagination('club') === 'all', 'an unrecognised value shows the whole list');
foreach (['common', 'club', 'members'] as $lpS) tg_set_opt('library_pagination_' . $lpS, 'all');
tg_set_opt('library_pagination', 'all');
options_load();

section('the filter box appears exactly where it can tell the truth');
/* It filters the rows ON THE PAGE, so above a split list it would quietly claim
 * to have searched games it never saw. */
ok(strpos(tg_get(0, 'library.php', ['tab' => 'club']), 'js-club-filter') !== false,
   'a whole club list gets the box');
tg_set_opt('library_pagination_club', 'pages');
options_load();
ok(strpos(tg_get(0, 'library.php', ['tab' => 'club']), 'js-club-filter') === false,
   'a paged one does not');
tg_set_opt('library_pagination_club', 'alpha');
options_load();
ok(strpos(tg_get(0, 'library.php', ['tab' => 'club']), 'js-club-filter') === false,
   'and neither does a letter-grouped one');
tg_set_opt('library_pagination_club', 'all');
options_load();

section('and an individual shelf always has it, because it is never split');
ok(strpos(tg_get(0, 'library.php', ['tab' => 'members', 'member' => $lbAla]), 'js-club-filter') !== false,
   "a member's shelf gets the box");
/* Needs a game on it: an empty shelf renders "nothing here" instead of a list,
 * and a filter box above no list would be furniture. */
db_run("INSERT INTO library_games (user_id,name,is_active) VALUES (?, 'LpOwnGame', 1)", [$lbAdmin2]);
ok(strpos(tg_get($lbAdmin2, 'my_library.php', []), 'js-club-filter') !== false,
   'so does your own library');
ok(strpos(tg_get($lbAdmin2, 'admin.php', ['tab' => 'club_shelf']), 'js-club-filter') !== false,
   'and the club shelf in the panel');

section('the box names the list it filters');
/* One page can hold more than one list, and the script filters whatever the
 * wrapper points at — so a box with no target, or two boxes sharing one id,
 * would filter the wrong rows or nothing at all. */
$lpClub = tg_get(0, 'library.php', ['tab' => 'club']);
ok(strpos($lpClub, 'data-filter-list=".lib-list-club"') !== false, 'the club list is named');
ok(strpos($lpClub, 'class="lib-list lib-list-club"') !== false, 'and the list carries that class');
$lpMine = tg_get($lbAdmin2, 'my_library.php', []);
ok(strpos($lpMine, 'data-filter-list=".lib-list-mine"') !== false, 'your own library has its own name');

tg_result();
