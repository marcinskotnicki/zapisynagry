<?php
/* Signing somebody else up — a parent booking a seat for a child.
 *
 * The club asked for this as a prominent feature, but a version of it already
 * existed: a LOGGED-IN member who typed a different name got "signed up by
 * <their account>" beside the entry. What was missing was the common case —
 * a GUEST doing it, where there is no account on either side to infer anything
 * from. Hence a stored column rather than a derived one.
 *
 * Off by default: an extra box on the most-used form on the site is not
 * something to inflict on clubs that do not need it.
 */
require __DIR__ . '/harness.php';
tg_setup();

tg_set_opt('default_language', 'en');
tg_set_opt('registration_mode', 'guest_only');
tg_set_opt('allow_unregistered_signup', '1');
options_load();

db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('PxEvent',1,'pxtok')");
$pxEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($pxEvent,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
$pxDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($pxEvent,$pxDay,1)");
$pxTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id, event_id, day_id, name, max_players, start_time, weight, length_minutes)
        VALUES ($pxTable,$pxEvent,$pxDay,'PxGame',8,'17:00',3,90)");
$pxGame = (int)db()->lastInsertId();

/* Labels come from the EN dictionary, not t(): this test process keeps its own
 * language (Polish by default) while the rendered page runs in a subprocess
 * using default_language, so comparing against t() tests one language against
 * the other. */
$pxEn = require TG_APP_ROOT . '/languages/en.php';

$pxLast = function () use ($pxGame) {
    return db_one('SELECT name, signed_up_by FROM players WHERE game_id = ? ORDER BY id DESC LIMIT 1', [$pxGame]);
};

section('off by default');
tg_set_opt('signup_proxy_name', '0');
options_load();
$pxOff = tg_get(0, 'sign_up.php', ['game' => $pxGame]);
ok(strpos($pxOff, 'name="player_name"') === false, 'no second name box while it is off');
/* The first field keeps its ordinary label too — with no second box, "Your
 * name" would be an odd way to ask who is playing. */
ok(strpos($pxOff, $pxEn['signup_name']) !== false,
   'and the first field keeps its ordinary label');

/* Checked server-side, not merely hidden: a form the admin switched off must
 * not be usable by posting its field anyway. */
tg_page(0, 'sign_up.php', ['game' => $pxGame],
        ['game' => $pxGame, 'name' => 'PxAla', 'player_name' => 'PxSmuggled', 'knows' => 0]);
$pxRow = $pxLast();
ok($pxRow['name'] === 'PxAla', 'a smuggled second name is ignored');
ok($pxRow['signed_up_by'] === null, 'and nothing is recorded as a proxy signup');
db_run('DELETE FROM players WHERE game_id = ?', [$pxGame]);

section('switched on');
tg_set_opt('signup_proxy_name', '1');
options_load();
$pxOn = tg_get(0, 'sign_up.php', ['game' => $pxGame]);
ok(strpos($pxOn, 'name="player_name"') !== false, 'the second box appears');
/* The first box now means "who is filling this in", so it says so. */
ok(strpos($pxOn, $pxEn['signup_your_name']) !== false, 'and the first box is relabelled');
ok(strpos($pxOn, htmlspecialchars($pxEn['signup_player_name_note'], ENT_QUOTES, 'UTF-8')) !== false,
   'with the explanation under the second');

/* LEFT BLANK, nothing changes — which matters, because this is what almost
 * every sign-up will still do. */
tg_page(0, 'sign_up.php', ['game' => $pxGame],
        ['game' => $pxGame, 'name' => 'PxSelf', 'player_name' => '', 'knows' => 0]);
$pxRow = $pxLast();
ok($pxRow['name'] === 'PxSelf', 'signing yourself up puts your name on the table');
ok($pxRow['signed_up_by'] === null, 'with nothing recorded as a proxy');

/* FILLED IN: the second name is the player, the first records who entered them.
 * Getting these round the wrong way would seat the parent and label the child
 * as the signer. */
tg_page(0, 'sign_up.php', ['game' => $pxGame],
        ['game' => $pxGame, 'name' => 'PxParent', 'player_name' => 'PxChild', 'knows' => 0]);
$pxRow = $pxLast();
ok($pxRow['name'] === 'PxChild', 'the person playing is the one named in the second box');
ok($pxRow['signed_up_by'] === 'PxParent', 'and the first box records who signed them up');

section('restricting it to signed-in members');
/* For clubs happy to let their own people book a seat for a child, but not to
 * have passers-by adding arbitrary names to a table. */
db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('px@t.pl','x','PxMember')");
$pxMember = (int)db()->lastInsertId();
$pxHasField = function ($html) { return strpos($html, 'name="player_name"') !== false; };

tg_set_opt('signup_proxy_members', '0');
options_load();
ok($pxHasField(tg_get(0, 'sign_up.php', ['game' => $pxGame])), 'unrestricted, a guest sees the box');
ok($pxHasField(tg_get($pxMember, 'sign_up.php', ['game' => $pxGame])), 'and so does a member');

tg_set_opt('signup_proxy_members', '1');
options_load();
ok(!$pxHasField(tg_get(0, 'sign_up.php', ['game' => $pxGame])), 'restricted, a guest does not');
ok($pxHasField(tg_get($pxMember, 'sign_up.php', ['game' => $pxGame])), 'while a member still does');

/* Server-side, not merely hidden: the same gate answers the form and the POST
 * handler, so a field that is not offered cannot be used by posting it. */
tg_page(0, 'sign_up.php', ['game' => $pxGame],
        ['game' => $pxGame, 'name' => 'PxGuest', 'player_name' => 'PxSneaked', 'knows' => 0]);
$pxRow = $pxLast();
ok($pxRow['name'] === 'PxGuest', 'and a guest posting the field anyway is ignored');
ok($pxRow['signed_up_by'] === null, 'with nothing recorded');

/* A member is unaffected by the restriction. */
tg_page($pxMember, 'sign_up.php', ['game' => $pxGame],
        ['game' => $pxGame, 'name' => 'PxMember', 'player_name' => 'PxKid', 'knows' => 0]);
$pxRow = $pxLast();
ok($pxRow['name'] === 'PxKid' && $pxRow['signed_up_by'] === 'PxMember',
   'while a member can still sign somebody up');

/* The master switch wins: restricting a feature that is off changes nothing. */
tg_set_opt('signup_proxy_name', '0');
options_load();
ok(!$pxHasField(tg_get($pxMember, 'sign_up.php', ['game' => $pxGame])),
   'and turning the feature off beats the restriction');
tg_set_opt('signup_proxy_name', '1');
tg_set_opt('signup_proxy_members', '0');
options_load();
db_run('DELETE FROM players WHERE game_id = ?', [$pxGame]);
tg_page(0, 'sign_up.php', ['game' => $pxGame],
        ['game' => $pxGame, 'name' => 'PxParent', 'player_name' => 'PxChild', 'knows' => 0]);

section('how the table shows it');
$pxFront = tg_get(0, 'index.php', []);
ok(strpos($pxFront, 'PxChild') !== false, 'the child appears at the table');
ok(strpos($pxFront, sprintf($pxEn['player_signed_by'], 'PxParent')) !== false,
   'with "signed up by" beside them');
/* Only where it applies: an ordinary sign-up gets no marker. */
ok(substr_count($pxFront, 'p-signedby') === 1, 'while an ordinary sign-up gets no such marker');

section('the same wording as the older path');
/* A logged-in member typing a different name already produced "signed up by
 * <account>" before this feature existed, and rows written that way are still
 * in every live database. Both routes go through one function so the two cannot
 * drift, and so the twelve forked game cards do not each need the logic. */
ok(player_signed_up_by(['name' => 'PxChild', 'signed_up_by' => 'PxParent']) === 'PxParent',
   'a stored proxy name is used');
ok(player_signed_up_by(['name' => 'PxKid', 'signed_up_by' => null,
                        'user_id' => 7, 'account_name' => 'PxAccount']) === 'PxAccount',
   'and the older account-name path still works for rows written before the box existed');
/* The stored value wins: it is what somebody actually typed, where the account
 * name is only an inference. */
ok(player_signed_up_by(['name' => 'PxKid', 'signed_up_by' => 'PxTyped',
                        'user_id' => 7, 'account_name' => 'PxAccount']) === 'PxTyped',
   'with the typed name preferred over the account it was entered from');
/* Signing yourself up while logged in is NOT a proxy signup, however the name
 * is capitalised. */
ok(player_signed_up_by(['name' => 'PxAccount', 'signed_up_by' => null,
                        'user_id' => 7, 'account_name' => 'pxaccount']) === '',
   'and no marker when the names match but for case');

section('every theme shows it');
/* TWELVE themes fork game_card.php and all twelve render this marker. The
 * decision lives in one function precisely so a fix does not have to be pasted
 * into each — which is how forked cards drift. */
$pxCards = glob(TG_APP_ROOT . '/templates/*/game_card.php');
ok(count($pxCards) >= 12, 'fixture: the card is forked by many themes (' . count($pxCards) . ')');
$pxStale = [];
foreach ($pxCards as $pxCard) {
    $pxSrc = file_get_contents($pxCard);
    if (strpos($pxSrc, 'p-signedby') === false) continue;      // theme does not show it
    if (strpos($pxSrc, 'player_signed_up_by(') === false) $pxStale[] = basename(dirname($pxCard));
}
ok(count($pxStale) === 0, 'each one asks the shared function (' . implode(' ', $pxStale) . ')');

section('an existing install gains the column');
require_once TG_APP_ROOT . '/inc/update.php';
$pxOld = TG_TMP . '/px_old.sqlite';
@unlink($pxOld);
$pxLive = new PDO('sqlite:' . $pxOld);
$pxLive->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pxLive->exec("CREATE TABLE players (id INTEGER PRIMARY KEY AUTOINCREMENT, game_id INTEGER NOT NULL,
    name TEXT NOT NULL, email TEXT, knows_rules INTEGER, is_reserve INTEGER NOT NULL DEFAULT 0,
    user_id INTEGER, created_at TEXT NOT NULL DEFAULT (datetime('now')))");
$pxLive->exec("INSERT INTO players (game_id, name) VALUES (1,'PxExisting')");
$pxRef = new PDO('sqlite::memory:');
$pxRef->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pxRef->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));

ok(!isset(update_columns($pxLive, 'players')['signed_up_by']), 'fixture: the old table lacks it');
foreach (update_columns($pxRef, 'players') as $pxN => $pxC) {
    if (!isset(update_columns($pxLive, 'players')[$pxN])) $pxLive->exec(update_addcolumn_sql('players', $pxC));
}
ok(isset(update_columns($pxLive, 'players')['signed_up_by']), 'the updater adds it');
ok($pxLive->query("SELECT name FROM players")->fetchColumn() === 'PxExisting', 'without disturbing existing sign-ups');
/* NULL, so every entry already in a live database keeps behaving exactly as it
 * did — the older account-name path still governs those. */
ok($pxLive->query("SELECT signed_up_by FROM players")->fetchColumn() === null,
   'leaving them unmarked, as they were');

$pxFresh = new PDO('sqlite::memory:');
$pxFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($pxFresh->query("SELECT value FROM options WHERE key='signup_proxy_name'")->fetchColumn() === '0',
   'and a fresh install has the feature off');
ok($pxFresh->query("SELECT value FROM options WHERE key='signup_proxy_members'")->fetchColumn() === '0',
   'with the members-only restriction off too, so switching the feature on is one decision');

tg_result();
