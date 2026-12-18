<?php
/* The default privacy page (GDPR / RODO), and hiding a page without deleting it.
 *
 *   - a fresh install (and an updated one: the option row arrives with the
 *     updater) gets the page ONCE, hidden, in the site's language; deleting
 *     it keeps it deleted; Admin → Texts can add the template again (hidden);
 *   - the text describes what this software keeps: the retention filled in,
 *     the club's gaps marked and flagged in the admin list; Trix-style markup;
 *   - hidden pages: out of the footer menu, their address sends visitors to
 *     the front page, admins still see them with a notice; hide/show from the
 *     list or the editor's checkbox, both logged;
 *   - expired verification codes no longer linger (the text promises it).
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();

section('created once, hidden until the club fills it in');
ok(opt('privacy_page_seeded') === '0' && (int)db_val('SELECT COUNT(*) FROM custom_pages') === 0, 'a fresh database: not yet');
$front = tg_get(0, 'index.php', []);
$page = db_one('SELECT * FROM custom_pages');
ok($page && $page['title'] === 'Polityka prywatności (RODO)', 'the first front-page view creates it, in Polish');
ok((int)$page['is_hidden'] === 1, 'HIDDEN from the start: its gaps are not for the public');
ok(strpos($front, 'page.php?id=' . $page['id']) === false && strpos($front, 'footer-pages') === false, 'so not in the footer yet');
$list0 = tg_get($adminId, 'admin.php', ['tab' => 'texts']);
ok(strpos($list0, 'page-hidden-badge') !== false && strpos($list0, 'page-todo-badge') !== false,
   'the admin finds it marked "hidden" and "to fill in"');
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'visibility', 'id' => $page['id'], 'hidden' => '0']);
ok(strpos(tg_get(0, 'index.php', []), 'href="page.php?id=' . $page['id'] . '">Polityka prywatności (RODO)</a>') !== false,
   'once shown, it is in the footer');
ok(db_val("SELECT value FROM options WHERE key = 'privacy_page_seeded'") === '1', 'and marked as done');
tg_get(0, 'index.php', []);
ok((int)db_val('SELECT COUNT(*) FROM custom_pages') === 1, 'only once');
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'delete', 'id' => $page['id']]);
tg_get(0, 'index.php', []);
ok((int)db_val('SELECT COUNT(*) FROM custom_pages') === 0, 'deleted stays deleted');

section('the text');
$body = $page['body'];
ok(strpos($body, '{LOG_') === false && substr_count($body, 'są automatycznie usuwane po 365 dniach') === 1 && strpos($body, '— 365 dni.') !== false,
   'the log retention is filled in (365 days by default)');
foreach (['Administratorem danych', 'art. 6 ust. 1 lit. b', 'art. 6 ust. 1 lit. a', 'art. 6 ust. 1 lit. f', 'adresu IP',
          'zaszyfrowany skrót', 'reCAPTCHA', 'BoardGameGeek', 'ciasteczek reklamowych', 'Prezesa Urzędu Ochrony Danych Osobowych',
          'uodo.gov.pl', '30 minut'] as $needle) {
    ok(strpos($body, $needle) !== false, "covers: $needle");
}
ok(substr_count($body, '[uzupełnij') >= 4, "the club's own details are marked to fill in");
ok(!preg_match('/<(p|h2|h3|script|style)\b/i', $body), 'only markup the editor keeps (div, h1, ul, strong, a)');
tg_set_opt('log_retention_days', '0');
$noLimit = tg_eval('echo custom_page_privacy_template("pl")["body"];');
ok(strpos($noLimit, 'po 0 dniach') === false && strpos($noLimit, 'są przechowywane bez ograniczenia czasu') !== false
   && strpos($noLimit, '— bez ograniczenia czasu.') !== false, 'retention 0 ("keep everything"): proper sentences saying so');
$noLimitEn = tg_eval('echo custom_page_privacy_template("en")["body"];');
ok(strpos($noLimitEn, 'are kept without a time limit') !== false && strpos($noLimitEn, '— no time limit.') !== false, '(in English too)');
tg_set_opt('log_retention_days', '365');
$en = tg_eval('echo json_encode(custom_page_privacy_template("en"));');
$en = json_decode($en, true);
ok($en['title'] === 'Privacy policy (GDPR)' && strpos($en['body'], '[fill in') !== false && strpos($en['body'], 'Art. 6(1)(f)') !== false,
   'an English copy for English sites');
ok(json_decode(tg_eval('echo json_encode(custom_page_privacy_template("de"));'), true)['title'] === 'Privacy policy (GDPR)',
   'any other language falls back to English');

section('adding the template again (Admin → Texts)');
$list = tg_get($adminId, 'admin.php', ['tab' => 'texts']);
ok(strpos($list, 'Dodaj wzór polityki prywatności (RODO)') !== false, 'the button is on the Texts tab');
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'add_privacy']);
$again = db_one('SELECT * FROM custom_pages ORDER BY id DESC LIMIT 1');
ok($again && $again['title'] === 'Polityka prywatności (RODO)' && (int)$again['is_hidden'] === 1, 'it comes back HIDDEN (still has gaps)');
$list = tg_get($adminId, 'admin.php', ['tab' => 'texts']);
ok(strpos($list, 'page-hidden-badge') !== false && strpos($list, '>ukryta<') !== false, 'the list marks it hidden');
ok(strpos($list, 'page-todo-badge') !== false, '…and "to fill in" while gaps remain');
tg_page(0 + $alaId, 'admin.php', ['tab' => 'texts'], ['action' => 'add_privacy']);
ok((int)db_val('SELECT COUNT(*) FROM custom_pages') === 1, 'a non-admin cannot add it');

section('hidden pages');
$hid = (int)$again['id'];
ok(strpos(tg_get(0, 'index.php', []), 'page.php?id=' . $hid) === false, 'not in the footer menu');
ok(strpos(tg_get(0, 'page.php', ['id' => $hid]), 'Administratorem danych') === false, 'its address shows visitors nothing…');
ok(strpos(tg_get($alaId, 'page.php', ['id' => $hid]), 'Administratorem danych') === false, '…nor logged-in members');
$adm = tg_get($adminId, 'page.php', ['id' => $hid]);
ok(strpos($adm, 'Administratorem danych') !== false && strpos($adm, 'Ta strona jest ukryta') !== false,
   'an admin sees it, with a notice');
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'visibility', 'id' => $hid, 'hidden' => '0']);
ok((int)db_val('SELECT is_hidden FROM custom_pages WHERE id = ?', [$hid]) === 0, '"Show" puts it back');
ok(strpos(tg_get(0, 'index.php', []), 'page.php?id=' . $hid) !== false, 'in the menu again');
ok(strpos(tg_get(0, 'page.php', ['id' => $hid]), 'Ta strona jest ukryta') === false, '(no notice once visible)');
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'visibility', 'id' => $hid, 'hidden' => '1']);
ok((int)db_val('SELECT is_hidden FROM custom_pages WHERE id = ?', [$hid]) === 1, '"Hide" takes it out again');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'page_hide'") === 1
   && (int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'page_show'") === 2, 'both logged (shown twice: here and at the start)');
tg_page($alaId, 'admin.php', ['tab' => 'texts'], ['action' => 'visibility', 'id' => $hid, 'hidden' => '0']);
ok((int)db_val('SELECT is_hidden FROM custom_pages WHERE id = ?', [$hid]) === 1, 'a non-admin cannot');

$edit = tg_get($adminId, 'admin.php', ['tab' => 'texts', 'edit' => $hid]);
ok(preg_match('/<input type="checkbox" name="is_hidden" value="1" checked>/', $edit), 'the editor has the checkbox, ticked');
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'save', 'id' => $hid, 'title' => 'Prywatność', 'body' => '<div>Gotowe</div>']);
ok((int)db_val('SELECT is_hidden FROM custom_pages WHERE id = ?', [$hid]) === 0, 'saving with it unticked shows the page');
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'save', 'id' => 0, 'title' => 'Szkic', 'body' => 'x', 'is_hidden' => '1']);
ok((int)db_val("SELECT is_hidden FROM custom_pages WHERE title = 'Szkic'") === 1, 'a new page can start hidden');
$list = tg_get($adminId, 'admin.php', ['tab' => 'texts']);
ok(strpos($list, 'page-todo-badge') === false, 'no "to fill in" once the gaps are gone');

section('expired verification codes');
db_run("INSERT INTO verification_codes (target_type,target_id,email,code,expires_at) VALUES ('player',1,'old@t.pl','111111',?)",
       [gmdate('Y-m-d H:i:s', time() - 60)]);
db_run("INSERT INTO verification_codes (target_type,target_id,email,code,expires_at) VALUES ('player',2,'new@t.pl','222222',?)",
       [gmdate('Y-m-d H:i:s', time() + 600)]);
tg_get(0, 'index.php', []);
ok((int)db_val("SELECT COUNT(*) FROM verification_codes WHERE email = 'old@t.pl'") === 0, 'an expired code is deleted');
ok((int)db_val("SELECT COUNT(*) FROM verification_codes WHERE email = 'new@t.pl'") === 1, 'a live one stays');

section('strings');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$enL = require TG_APP_ROOT . '/languages/en.php';
foreach (['texts_hide', 'texts_show', 'texts_hidden_badge', 'texts_hidden_done', 'texts_shown_done', 'texts_hidden_label',
          'texts_hidden_note', 'texts_hidden_notice', 'texts_todo_badge', 'texts_todo_title', 'texts_add_privacy',
          'texts_add_privacy_note', 'texts_privacy_added', 'logact_page_hide', 'logact_page_show'] as $k) {
    ok(isset($pl[$k], $enL[$k]) && $pl[$k] !== $enL[$k], "$k in pl and en");
}
tg_result();
