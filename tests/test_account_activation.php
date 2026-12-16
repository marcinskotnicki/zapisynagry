<?php
/* How a new account becomes usable.
 *
 * Three policies: work straight away, confirm the address first, or wait for an
 * organiser. The default is the first, which is exactly how this behaved before
 * the setting existed — an upgrade must change nothing.
 */
require __DIR__ . '/harness.php';
tg_setup();

tg_set_opt('default_language', 'en');
tg_set_opt('registration_mode', 'registration');
tg_set_opt('send_emails', '1');
tg_set_opt('use_captcha', '0');
tg_set_opt('site_url', 'https://klub.example.org');
options_load();

section('nothing changes unless a club asks for it');
$aaFresh = new PDO('sqlite::memory:');
$aaFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($aaFresh->query("SELECT value FROM options WHERE key='account_activation'")->fetchColumn() === 'auto',
   'a fresh install lets accounts work straight away');
/* THE ONE THAT WOULD BE WORST TO GET WRONG: the column defaults to 1, so every
 * account already on a live install stays usable when this column arrives. A
 * default of 0 would lock a whole club out, silently, on upgrade. */
$aaFresh->exec("INSERT INTO users (email, password_hash, display_name) VALUES ('x@t.pl','h','X')");
ok((int)$aaFresh->query("SELECT is_verified FROM users")->fetchColumn() === 1,
   'and an account with nothing said about it is verified');
/* A garbled option must not lock anybody out either. */
tg_set_opt('account_activation', 'nonsense');
options_load();
ok(account_activation_mode() === 'auto', 'an unrecognised policy reads as the safe one');

section('the three policies');
foreach ([['auto', true], ['email', false], ['admin', false]] as $aaCase) {
    list($aaMode, $aaUsable) = $aaCase;
    db_run("DELETE FROM users WHERE is_admin = 0");
    tg_set_opt('account_activation', $aaMode);
    options_load();
    tg_page(0, 'register.php', [], ['name' => 'AaAla', 'email' => "aa-$aaMode@t.pl",
            'password' => 'secret123', 'password2' => 'secret123', 'consent' => '1']);
    $aaU = db_one('SELECT * FROM users WHERE email = ?', ["aa-$aaMode@t.pl"]);
    ok($aaU !== null, "$aaMode: the account is created");
    ok((int)$aaU['is_verified'] === ($aaUsable ? 1 : 0), "$aaMode: verified is set accordingly");
    /* The password is right in every case, so this is purely the policy. */
    ok(auth_login("aa-$aaMode@t.pl", 'secret123') === ($aaUsable ? true : 'unverified'),
       "$aaMode: signing in " . ($aaUsable ? 'works' : 'is refused as unverified'));
}

section('confirming by email');
db_run("DELETE FROM users WHERE is_admin = 0");
tg_set_opt('account_activation', 'email');
options_load();
tg_page(0, 'register.php', [], ['name' => 'AaVer', 'email' => 'aa-ver@t.pl',
        'password' => 'secret123', 'password2' => 'secret123', 'consent' => '1']);
$aaTok = db_val("SELECT verify_token FROM users WHERE email = 'aa-ver@t.pl'");
ok($aaTok !== null && $aaTok !== '', 'a token is issued');
tg_get(0, 'verify.php', ['token' => $aaTok]);
$aaAfter = db_one("SELECT * FROM users WHERE email = 'aa-ver@t.pl'");
ok((int)$aaAfter['is_verified'] === 1, 'clicking the link confirms the account');
ok(auth_login('aa-ver@t.pl', 'secret123') === true, 'and signing in works afterwards');
/* One-shot, so a forwarded or logged link is inert. */
ok($aaAfter['verify_token'] === null, 'the token is cleared');
ok(account_verify_by_token($aaTok) === null, 'so the same link cannot be used twice');
ok(account_verify_by_token('invented') === null, 'and an invented one confirms nothing');
ok(account_verify_by_token('') === null, 'nor an empty one');

section('a Google sign-in is treated on its own terms');
/* Under 'email' it skips confirmation: the whole point of that policy is
 * proving the address belongs to whoever registered, and Google has already
 * done that. Asking twice is friction with nothing behind it. */
tg_set_opt('account_activation', 'email');
options_load();
ok(account_google_starts_verified() === true, 'email confirmation is skipped for Google');
/* Under 'admin' it does NOT: that policy is not about the address at all, it
 * is about an organiser deciding who joins. */
tg_set_opt('account_activation', 'admin');
options_load();
ok(account_google_starts_verified() === false, 'but approval is still required');
/* And the check lives on every route in, or the setting would be decorative
 * for anybody holding a Google account. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/google_auth.php'), 'account_is_usable($user)') !== false,
   'the Google route refuses an unusable account too');

section('approving from the users tab');
db_run("DELETE FROM users");
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('aadm@t.pl',?,'AaAdmin',1)",
       [password_hash('adminpass', PASSWORD_DEFAULT)]);
$aaAdmin = (int)db()->lastInsertId();
db_run("INSERT INTO users (email, password_hash, display_name, is_verified) VALUES ('aapend@t.pl',?,'AaPending',0)",
       [password_hash('secret123', PASSWORD_DEFAULT)]);
$aaPending = (int)db()->lastInsertId();

/* Set explicitly: the section above ends by exercising the modes, and the
 * approve button only exists while approval is in force. */
tg_set_opt('account_activation', 'admin');
options_load();
$aaTab = tg_get($aaAdmin, 'admin.php', ['tab' => 'users']);
ok(strpos($aaTab, 'value="verify"') !== false, 'a waiting account gets an approve button');
$aaEn = require TG_APP_ROOT . '/languages/en.php';
ok(strpos($aaTab, htmlspecialchars($aaEn['users_pending_badge'], ENT_QUOTES, 'UTF-8')) !== false,
   'and is badged, so an admin can see who is waiting');

tg_page($aaAdmin, 'admin.php', ['tab' => 'users'], ['action' => 'verify', 'user_id' => $aaPending]);
ok((int)db_val('SELECT is_verified FROM users WHERE id = ?', [$aaPending]) === 1, 'approving works');
ok(auth_login('aapend@t.pl', 'secret123') === true, 'and they can sign in');

/* The button is meaningless under 'auto', where every account already works. */
tg_set_opt('account_activation', 'auto');
options_load();
ok(strpos(tg_get($aaAdmin, 'admin.php', ['tab' => 'users']), 'value="verify"') === false,
   'with approval switched off there is no button for it');
tg_set_opt('account_activation', 'admin');
options_load();

/* Revoking is a block by another name, so it carries the same lockout guards. */
tg_page($aaAdmin, 'admin.php', ['tab' => 'users'], ['action' => 'unverify', 'user_id' => $aaAdmin]);
ok((int)db_val('SELECT is_verified FROM users WHERE id = ?', [$aaAdmin]) === 1,
   'an admin cannot revoke their own account');

section('deleting an account keeps what that person did');
db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('AaEvent',1,'aa-tok')");
$aaEv = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($aaEv,1,'2026-09-01','16:00','23:00')");
$aaDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($aaEv,$aaDay,1)");
$aaTable = (int)db()->lastInsertId();
db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('aagone@t.pl','h','AaGone')");
$aaGone = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id, event_id, day_id, name, max_players, start_time, weight,
        length_minutes, brings_name, brings_user_id) VALUES ($aaTable,$aaEv,$aaDay,'AaGame',4,'17:00',3,90,'AaGone',$aaGone)");
$aaGame = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id, name, user_id) VALUES ($aaGame,'AaGone',$aaGone)");
library_add($aaGone, ['name' => 'AaTheirGame']);

tg_page($aaAdmin, 'admin.php', ['tab' => 'users'], ['action' => 'delete_user', 'user_id' => $aaGone]);
ok(db_one('SELECT * FROM users WHERE id = ?', [$aaGone]) === null, 'the account is gone');
/* THE POINT: an event that already happened must not rewrite itself because
 * somebody left the club. */
ok((int)db_val('SELECT COUNT(*) FROM games WHERE id = ?', [$aaGame]) === 1, 'the game they proposed stays');
ok(db_val('SELECT brings_name FROM games WHERE id = ?', [$aaGame]) === 'AaGone',
   'still under their name, as an unregistered person');
ok(db_val('SELECT brings_user_id FROM games WHERE id = ?', [$aaGame]) === null, 'with the account detached');
ok(db_val('SELECT name FROM players WHERE game_id = ?', [$aaGame]) === 'AaGone', 'and their seat is kept too');
/* What only means anything while the account exists goes with it. */
ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE user_id = ?', [$aaGone]) === 0,
   'while their own library goes');
/* Same lockout guards as blocking: this is the most final way to lose access. */
$aaBefore = (int)db_val('SELECT COUNT(*) FROM users WHERE id = ?', [$aaAdmin]);
tg_page($aaAdmin, 'admin.php', ['tab' => 'users'], ['action' => 'delete_user', 'user_id' => $aaAdmin]);
ok((int)db_val('SELECT COUNT(*) FROM users WHERE id = ?', [$aaAdmin]) === $aaBefore,
   'and an admin cannot delete themselves');

section('a members-only site');
/* Off by default: a club that never touches this sees no change. */
$rlFresh = new PDO('sqlite::memory:');
$rlFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($rlFresh->query("SELECT value FROM options WHERE key='require_login'")->fetchColumn() === '0',
   'a fresh install shows the site to everybody');

db_run("DELETE FROM users WHERE is_admin = 0");
db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('rl@t.pl',?,'RlMember')",
       [password_hash('secret123', PASSWORD_DEFAULT)]);
$rlMember = (int)db()->lastInsertId();
db_run("INSERT INTO custom_pages (title, body) VALUES ('RlRules','the rules')");
tg_set_opt('require_login', '1');
tg_set_opt('public_archives', '1');
options_load();

/* SHUT: a visitor who is not signed in gets the login page instead. */
foreach (['index.php', 'library.php', 'archive.php', 'calendar.php',
          'add_game.php', 'sign_up.php', 'my_library.php', 'message.php'] as $rlShut) {
    ok(strlen(tg_get(0, $rlShut, [])) === 0, "$rlShut is hidden from a visitor");
}
/* And a member still sees the site — the point is to hide it from strangers,
 * not to break it. */
ok(strlen(tg_get($rlMember, 'index.php', [])) > 0, 'while a signed-in member sees it normally');

/* OPEN: everything somebody needs in order to BECOME able to sign in. Pinned
 * at source, because several of these redirect for their own reasons — an
 * empty response cannot tell "the gate blocked it" from "it did its job and
 * redirected", so behaviour alone would prove nothing. */
$rlBoot = file_get_contents(TG_APP_ROOT . '/inc/bootstrap.php');
foreach (['login.php', 'register.php', 'recover.php', 'verify.php',
          'google_auth.php', 'page.php', 'prefs.php', 'unsubscribe.php', 'logout.php'] as $rlOpen) {
    ok(strpos($rlBoot, "'" . $rlOpen . "'") !== false, "$rlOpen stays reachable");
}
/* The two that are easy to forget and would each break something outright:
 * without google_auth.php a club using Google sign-in has no way in at all,
 * and without page.php the rules and privacy policy vanish exactly when
 * somebody is deciding whether to register. */
ok(strlen(tg_get(0, 'login.php', [])) > 0, 'the login page really is served to a visitor');
ok(strpos(tg_get(0, 'page.php', ['id' => (int)db_val('SELECT id FROM custom_pages')]), 'RlRules') !== false,
   'and an admin-written page really is readable');

/* Where they were going is carried, so signing in lands them there. */
ok(strpos($rlBoot, "login.php?next=") !== false, 'and the destination is carried to the login page');

tg_set_opt('require_login', '0');
options_load();
ok(strlen(tg_get(0, 'index.php', [])) > 0, 'switching it off shows the site again');

tg_result();
