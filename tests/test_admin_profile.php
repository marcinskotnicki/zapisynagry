<?php
/* Admins editing another member's profile.
 *
 * The Users tab used to carry a change-email and a reset-password form in every
 * row. Both moved to the member's own profile page, which an admin now reaches
 * by clicking the name: user.php?user=N. Same page, same actions, three
 * differences — no current-password check, no theme/language card, and the
 * library button aims at that member's library.
 *
 * The important half of this file is the BOUNDARY: ?user= is honoured for
 * admins only, and ignored (not refused) for everybody else, so a member who
 * edits the URL lands on their own profile rather than learning that the id
 * exists. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('apadm@t.pl','x','ApAdmin',1)");
$apAdmin = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES (?,?,'ApMember',0)",
       ['apmem@t.pl', password_hash('memberpass', PASSWORD_DEFAULT)]);
$apMember = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES (?,?,'ApOther',0)",
       ['apoth@t.pl', password_hash('otherpass', PASSWORD_DEFAULT)]);
$apOther = (int)db()->lastInsertId();

section('the Users tab links each name to that profile, and no longer edits inline');
$apTab = tg_get($apAdmin, 'admin.php', ['tab' => 'users']);
ok(strpos($apTab, 'user.php?user=' . $apMember) !== false,
   'the member\'s name is a link to their profile');
ok(strpos($apTab, 'name="action" value="email"') === false,
   'the inline change-email form is gone from the tab');
ok(strpos($apTab, 'name="action" value="password"') === false,
   'and so is the inline reset-password form');
/* The account controls stay: this tab still manages accounts, it just no
 * longer edits the person's details. */
ok(strpos($apTab, 'name="action" value="promote"') !== false, 'promote stays on the tab');
ok(strpos($apTab, 'name="action" value="block"') !== false, 'block stays too');
ok(strpos($apTab, 'name="action" value="delete_user"') !== false, 'and delete');

section('an admin opening a member\'s profile sees THAT member');
$apView = tg_get($apAdmin, 'user.php', ['user' => $apMember]);
ok(strpos($apView, 'ApMember') !== false, 'the page names the member');
ok(strpos($apView, 'apmem@t.pl') !== false, 'and prefills their email, not the admin\'s');
ok(strpos($apView, 'apadm@t.pl') === false, 'the admin\'s own address appears nowhere on it');
ok(strpos($apView, 'admin.php?tab=users') !== false, 'with a way back to the tab');

section('the three admin-mode differences');
/* No current-password field: an admin resetting somebody else's cannot know
 * it, which is the entire point of a reset. */
ok(strpos($apView, 'name="current_password"') === false,
   'no current-password field when it is not your own account');
$apSelf = tg_get($apMember, 'user.php', []);
ok(strpos($apSelf, 'name="current_password"') !== false,
   'but a member changing their OWN password is still asked for it');
/* No theme/language card: both live in the visitor's cookie, so on somebody
 * else's profile the values would be the admin's, under another name. */
ok(strpos($apView, 'action="prefs.php"') === false,
   'the theme/language card is not rendered for an admin');
/* The library button aims at the member's library. */
/* Checked with the feature ON, so this asserts the link rather than passing
 * because the card was absent. */
tg_set_opt('club_library', '1');
options_load();
$apViewLib = tg_get($apAdmin, 'user.php', ['user' => $apMember]);
ok(strpos($apViewLib, 'my_library.php?user=' . $apMember) !== false,
   'the library button targets that member');
ok(strpos($apViewLib, e(t('lib_open_btn_other'))) !== false,
   'and is worded as another player\'s library, not "my library"');
ok(strpos(tg_get($apMember, 'user.php', []), 'href="my_library.php"') !== false,
   'while a member\'s own button is unqualified');
ok(strpos(tg_get($apMember, 'user.php', []), e(t('lib_open_btn'))) !== false,
   'and keeps the first-person wording');

section('an admin can actually change the member\'s details');
tg_page($apAdmin, 'user.php', ['user' => $apMember],
        ['action' => 'name', 'user' => $apMember, 'display_name' => 'ApRenamed']);
ok(db_val('SELECT display_name FROM users WHERE id = ?', [$apMember]) === 'ApRenamed',
   'the name is changed on the MEMBER, not on the admin');
ok(db_val('SELECT display_name FROM users WHERE id = ?', [$apAdmin]) === 'ApAdmin',
   'and the admin\'s own row is untouched');

tg_page($apAdmin, 'user.php', ['user' => $apMember],
        ['action' => 'email', 'user' => $apMember, 'email' => 'apnew@t.pl']);
ok(db_val('SELECT email FROM users WHERE id = ?', [$apMember]) === 'apnew@t.pl',
   'the email is changed');

/* The reset itself: no current password supplied, and it must still take. */
tg_page($apAdmin, 'user.php', ['user' => $apMember],
        ['action' => 'password', 'user' => $apMember,
         'new_password' => 'brandnew1', 'new_password2' => 'brandnew1']);
$apHash = db_val('SELECT password_hash FROM users WHERE id = ?', [$apMember]);
ok(password_verify('brandnew1', $apHash), 'the password is reset without the current one');

section('a member cannot use ?user= to reach anybody else');
/* Ignored, not refused: they simply get their own profile. */
$apSnoop = tg_get($apOther, 'user.php', ['user' => $apMember]);
ok(strpos($apSnoop, 'apnew@t.pl') === false, 'a member sees no trace of another\'s email');
ok(strpos($apSnoop, 'apoth@t.pl') !== false, 'they get their OWN profile instead');

/* And the same on POST — the dangerous half. A member posting another id must
 * edit themselves, never the target. */
tg_page($apOther, 'user.php', ['user' => $apMember],
        ['action' => 'name', 'user' => $apMember, 'display_name' => 'Hijacked']);
ok(db_val('SELECT display_name FROM users WHERE id = ?', [$apMember]) === 'ApRenamed',
   'a member posting another user\'s id does NOT edit them');
ok(db_val('SELECT display_name FROM users WHERE id = ?', [$apOther]) === 'Hijacked',
   'the write lands on their own account, as if the id were absent');

/* A member must not be able to reset somebody else's password either. */
tg_page($apOther, 'user.php', ['user' => $apMember],
        ['action' => 'password', 'user' => $apMember,
         'new_password' => 'stolen123', 'new_password2' => 'stolen123']);
ok(!password_verify('stolen123', db_val('SELECT password_hash FROM users WHERE id = ?', [$apMember])),
   'and cannot reset another member\'s password');

section('an admin editing their OWN profile is still asked for the current password');
/* $isSelf, not is_admin(): the check protects an open session, and an admin's
 * session is worth at least as much as anyone's. */
$apOwn = tg_get($apAdmin, 'user.php', []);
ok(strpos($apOwn, 'name="current_password"') !== false,
   'the field is there on the admin\'s own panel');
ok(!(tpl_switch_allowed() && count(tpl_available()) > 1)
   || strpos($apOwn, 'action="prefs.php"') !== false,
   'and so is the theme/language card (when there is anything to choose)');

section('the member\'s library, opened by an admin');
// Left on from the section above — off by default, and a skipped branch
// proves nothing.
if (library_enabled()) {
    require_once TG_APP_ROOT . '/inc/library.php';
    library_add($apMember, ['name' => 'ApMemberGame', 'bgg_id' => 90001]);
    $apLib = tg_get($apAdmin, 'my_library.php', ['user' => $apMember]);
    ok(strpos($apLib, 'ApMemberGame') !== false, 'the admin sees the member\'s games');
    ok(strpos($apLib, 'user.php?user=' . $apMember) !== false, 'with a way back to their profile');

    /* Removing through the admin route must delete the MEMBER's row. */
    $apRow = (int)db_val('SELECT id FROM library_games WHERE user_id = ? AND bgg_id = 90001', [$apMember]);
    tg_page($apAdmin, 'my_library.php', ['user' => $apMember],
            ['action' => 'remove', 'user' => $apMember, 'game' => $apRow]);
    ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE id = ?', [$apRow]) === 0,
       'and can remove one on their behalf');

    /* The boundary again: a member aiming at another member's library. */
    library_add($apMember, ['name' => 'ApKeepMe', 'bgg_id' => 90002]);
    $apKeep = (int)db_val('SELECT id FROM library_games WHERE user_id = ? AND bgg_id = 90002', [$apMember]);
    tg_page($apOther, 'my_library.php', ['user' => $apMember],
            ['action' => 'remove', 'user' => $apMember, 'game' => $apKeep]);
    ok((int)db_val('SELECT COUNT(*) FROM library_games WHERE id = ?', [$apKeep]) === 1,
       'a member cannot delete from another member\'s library');
} else {
    ok(true, 'club library is off in this configuration — library checks skipped');
}

tg_result();
