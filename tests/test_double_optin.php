<?php
/* Double opt-in for the mailing list.
 *
 * The audit's point: subscribe.php took an address, stored it, and the venue
 * then broadcast to it — with nobody ever having shown that the address was
 * theirs. Optional, because a club collecting addresses in a public room does
 * not need the friction, while one with a form on the open web does.
 *
 * OFF by default, so no existing install changes behaviour by upgrading.
 */
require __DIR__ . '/harness.php';
require_once TG_APP_ROOT . '/inc/mailing.php';
require_once TG_APP_ROOT . '/inc/update.php';
tg_setup();

tg_set_opt('default_language', 'en');
tg_set_opt('mailing_list', '1');
tg_set_opt('send_emails', '1');
options_load();

db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('DoEvent',1,'dotok')");
$doEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($doEvent,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");

section('off by default, and nothing changes');
$doFresh = new PDO('sqlite::memory:');
$doFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($doFresh->query("SELECT value FROM options WHERE key='mailing_double_optin'")->fetchColumn() === '0',
   'a fresh install has it off');

tg_set_opt('mailing_double_optin', '0');
options_load();
$doSingle = mailing_subscribe($doEvent, 'do-single@t.pl');
ok((int)$doSingle['confirmed'] === 1, 'a single opt-in subscriber is confirmed on the spot');
ok(empty($doSingle['confirm_token']), 'with no token, because there is nothing to confirm');
ok(in_array('do-single@t.pl', mailing_subscriber_emails($doEvent), true),
   'and receives broadcasts immediately, exactly as before');

section('switched on, an address proves itself first');
tg_set_opt('mailing_double_optin', '1');
options_load();
$doPending = mailing_subscribe($doEvent, 'do-pending@t.pl');
ok((int)$doPending['confirmed'] === 0, 'a new subscriber starts unconfirmed');
ok(!empty($doPending['confirm_token']), 'and gets a token to confirm with');

/* THE WHOLE POINT. Mailing an unconfirmed address once would make the feature
 * theatre — so the filter lives in the queries, not in the callers, and a new
 * send path cannot forget it. */
ok(!in_array('do-pending@t.pl', mailing_subscriber_emails($doEvent), true),
   'an unconfirmed address receives nothing');
ok(!in_array('do-pending@t.pl', mailing_all_subscriber_emails(), true),
   'not from the all-events audience either');
/* Every audience the admin can pick runs through the same queries. */
$doSrc = file_get_contents(TG_APP_ROOT . '/inc/mailing.php');
ok(strpos($doSrc, 'const MAILING_CONFIRMED') !== false, 'the filter is defined once');
ok(strpos(file_get_contents(TG_APP_ROOT . '/inc/admin/mailing.php'), 'MAILING_CONFIRMED') !== false,
   'and the admin broadcast uses it too');

/* Somebody already on the list is unaffected by the switch: it applies to new
 * signups, not retrospectively. */
ok(in_array('do-single@t.pl', mailing_subscriber_emails($doEvent), true),
   'while an earlier subscriber keeps receiving mail');

section('the confirmation link');
$doToken = $doPending['confirm_token'];
$doConfirmed = mailing_confirm($doToken);
ok($doConfirmed !== null && (int)$doConfirmed['confirmed'] === 1, 'the link confirms the address');
ok(in_array('do-pending@t.pl', mailing_subscriber_emails($doEvent), true), 'which then receives mail');
/* One-shot: the token is cleared, so a forwarded or logged link is inert. */
ok(empty($doConfirmed['confirm_token']), 'and the token is cleared');
ok(mailing_confirm($doToken) === null, 'so the same link cannot be used twice');
ok(mailing_confirm('nonsense') === null, 'an invented token confirms nothing');
ok(mailing_confirm('') === null, 'and neither does an empty one');

section('through the actual form');
$doSid = 'dosess';
tg_page(0, 'subscribe.php', [], ['ml_email' => 'do-web@t.pl', 'day' => 1], $doSid);
$doRow = db_one("SELECT * FROM mail_subscribers WHERE email = 'do-web@t.pl'");
ok($doRow !== null, 'the form records the address');
ok((int)$doRow['confirmed'] === 0, 'unconfirmed');
$doEn = require TG_APP_ROOT . '/languages/en.php';
ok(strpos(tg_get(0, 'index.php', [], $doSid), htmlspecialchars($doEn['ml_confirm_sent'], ENT_QUOTES, 'UTF-8')) !== false,
   'and tells the visitor to check their inbox');

/* The confirmation link is a GET, because a mail client cannot POST. Safe
 * because the token IS the authorisation: unguessable, one-shot, and scoped to
 * the single subscription it belongs to. */
tg_get(0, 'subscribe.php', ['confirm' => $doRow['confirm_token']], $doSid);
ok((int)db_val("SELECT confirmed FROM mail_subscribers WHERE email = 'do-web@t.pl'") === 1,
   'clicking the link confirms it');
ok(strpos(tg_get(0, 'index.php', [], $doSid), htmlspecialchars($doEn['ml_confirmed'], ENT_QUOTES, 'UTF-8')) !== false,
   'and says so');
tg_get(0, 'subscribe.php', ['confirm' => 'nonsense'], $doSid);
ok(strpos(tg_get(0, 'index.php', [], $doSid), htmlspecialchars($doEn['ml_confirm_bad'], ENT_QUOTES, 'UTF-8')) !== false,
   'while a bad link is reported as invalid');

section('an existing install keeps its list');
/* THE ONE THAT WOULD BE WORST TO GET WRONG. The column defaults to 1, so every
 * subscriber already on a live list inherits "confirmed" and keeps receiving
 * mail. A default of 0 would silently mute an entire mailing list on upgrade,
 * with nothing visibly broken to explain it. */
$doLive = new PDO('sqlite::memory:');
$doLive->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$doLive->exec("CREATE TABLE mail_subscribers (id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_id INTEGER NOT NULL, email TEXT NOT NULL, token TEXT NOT NULL, consent_text TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now')))");
$doLive->exec("INSERT INTO mail_subscribers (event_id, email, token) VALUES (1,'do-existing@t.pl','tok')");
$doRef = new PDO('sqlite::memory:');
$doRef->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$doRef->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));

ok(!isset(update_columns($doLive, 'mail_subscribers')['confirmed']), 'fixture: the old table lacks the column');
foreach (update_columns($doRef, 'mail_subscribers') as $doN => $doC) {
    if (!isset(update_columns($doLive, 'mail_subscribers')[$doN])) {
        $doLive->exec(update_addcolumn_sql('mail_subscribers', $doC));
    }
}
ok(isset(update_columns($doLive, 'mail_subscribers')['confirmed']), 'the updater adds it');
ok((int)$doLive->query("SELECT confirmed FROM mail_subscribers WHERE email='do-existing@t.pl'")->fetchColumn() === 1,
   'and every existing subscriber stays confirmed, so no live list goes silent');

section('the admin can see what is pending');
/* The audience counts exclude unconfirmed addresses, so without stating the
 * number an admin seeing fewer recipients than signups has no explanation. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/inc/admin/mailing.php'), "'pending'") !== false,
   'the mailing tab counts them');
ok(strpos(file_get_contents(TG_APP_ROOT . '/templates/light/admin_mailing.php'), 'ml_admin_pending') !== false,
   'and says so on screen');

section('the admin mailing tab exists only while the feature does');
/* Used to sit in the whitelist unconditionally, with the screen itself saying
 * "not enabled" when an admin clicked it — the same pattern chat and
 * club_shelf had already moved away from, and the one this brings mailing
 * into line with. */
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('domod@t.pl','x','DoMod',1)");
$doModId = (int)db()->lastInsertId();

tg_set_opt('mailing_list', '0');
options_load();
$doNoTab = tg_get($doModId, 'admin.php', ['tab' => 'options']);
ok(strpos($doNoTab, 'tab=mailing') === false, 'no tab in the nav when mailing is off');
/* Dropped from the WHITELIST, not merely hidden — otherwise the compose screen
 * would still render for anyone who typed the URL, showing a "not enabled"
 * message where a page that simply did not exist would be more honest. */
$doDirect = tg_get($doModId, 'admin.php', ['tab' => 'mailing']);
ok(strpos($doDirect, $doEn['ml_admin_title']) === false,
   'and the URL falls back to the default tab rather than rendering it');
ok(strpos($doDirect, $doEn['ml_admin_disabled']) === false,
   'with no "not enabled" message either — there is nothing to click through to');

tg_set_opt('mailing_list', '1');
options_load();
$doWithTab = tg_get($doModId, 'admin.php', ['tab' => 'options']);
ok(strpos($doWithTab, 'tab=mailing') !== false, 'the tab returns once mailing is on');
ok(strpos(tg_get($doModId, 'admin.php', ['tab' => 'mailing']), $doEn['ml_admin_title']) !== false,
   'and the compose screen renders');

/* Switching mailing off between a form loading and being submitted must not
 * send anything. The WHITELIST is what actually stops it: with mailing off,
 * admin.php drops the tab, $tab falls back to the default, and
 * inc/admin/mailing.php is never loaded — so the send branch is never reached.
 *
 * This asserts that OUTCOME. It does not exercise the controller's own
 * mailing_enabled() check, which is unreachable over HTTP for exactly that
 * reason; that one is pinned at source below. */
$doRaceSid = 'doracesess';
tg_get($doModId, 'admin.php', ['tab' => 'mailing'], $doRaceSid);
tg_set_opt('mailing_list', '0');
options_load();
tg_page($doModId, 'admin.php', ['tab' => 'mailing'],
        ['action' => 'send', 'audience' => 'subscribers', 'subject' => 'DoSubj', 'body' => 'DoBody'],
        $doRaceSid);
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'mailing_broadcast'") === 0,
   'a send mid-flight when the feature just got switched off is refused');
tg_set_opt('mailing_list', '1');
options_load();

/* Kept as belt and braces, matching inc/admin/chat.php's identical POST-time
 * check. Neither is reachable while its whitelist entry is conditional — both
 * exist so that a future change to the whitelist cannot silently turn a
 * disabled feature back into a working send. Checked at source because no HTTP
 * request can get past the whitelist to reach it. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/inc/admin/mailing.php'), 'if (!mailing_enabled()) {') !== false,
   'and the controller keeps its own check, as the chat tab does');

/* And nothing else that plain-`require`s inc/mailing.php breaks: admin.php now
 * loads it early with require_once specifically because it must, and the
 * file's own header explains why a require_once anywhere else would make a
 * page's plain require of it fatal on redeclaration. */
ok(strlen(tg_get(0, 'index.php', [])) > 0, 'and an ordinary page still renders fine');

tg_result();
