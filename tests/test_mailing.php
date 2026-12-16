<?php
/* The per-event mailing list: the signup box, consent handling, unsubscribe
 * tokens, new-game notifications, and the four admin audiences. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/mail.php';
require TG_APP_ROOT . '/inc/mailing.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Testcon',2,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,2,'2026-08-21','10:00','22:00')");
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();

tg_set_opt('mailing_list', '1');
tg_set_opt('site_url', 'https://test.example');

section('the box only appears when the feature is on');
tg_set_opt('mailing_list', '0');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'id="mailing"') === false,
   'switched off, the homepage has no signup box');
tg_set_opt('mailing_list', '1');
$page = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($page, 'id="mailing"') !== false, 'switched on, it appears');
ok(strpos($page, 'action="subscribe.php"') !== false, 'posting to the subscribe handler');

section('the consent checkbox follows the admin text');
tg_set_opt('mailing_gdpr_text', '');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'name="ml_consent"') === false,
   'no text configured -> no checkbox');
tg_set_opt('mailing_gdpr_text', 'Zgadzam sie na przetwarzanie danych.');
$withGdpr = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($withGdpr, 'name="ml_consent"') !== false, 'text configured -> checkbox appears');
ok(strpos($withGdpr, 'Zgadzam sie na przetwarzanie danych.') !== false, 'showing that exact text');
ok(preg_match('/name="ml_consent"[^>]*required/', $withGdpr) === 1, 'and it is required');

section('subscribing');
tg_page(0, 'subscribe.php', [], ['ml_email' => 'ala@t.pl', 'ml_consent' => '1', 'day' => 1]);
ok((int)db_val("SELECT COUNT(*) FROM mail_subscribers WHERE event_id=$eventId") === 1,
   'a valid signup is stored');
$sub = db_one("SELECT * FROM mail_subscribers WHERE email='ala@t.pl'");
ok($sub['consent_text'] === 'Zgadzam sie na przetwarzanie danych.',
   'the consent wording is snapshotted, not just a boolean');
ok(preg_match('/^[a-f0-9]{32}$/', $sub['token']) === 1, 'an unsubscribe token is generated');

/* The snapshot has to survive the admin editing the wording afterwards —
 * otherwise you could never say what anyone actually agreed to. */
tg_set_opt('mailing_gdpr_text', 'Zupelnie nowa tresc zgody.');
ok(db_val("SELECT consent_text FROM mail_subscribers WHERE email='ala@t.pl'")
   === 'Zgadzam sie na przetwarzanie danych.',
   'editing the admin text does not rewrite what was already agreed to');

section('bad input is refused');
tg_page(0, 'subscribe.php', [], ['ml_email' => 'not-an-email', 'ml_consent' => '1', 'day' => 1]);
ok((int)db_val("SELECT COUNT(*) FROM mail_subscribers") === 1, 'a malformed address is rejected');
tg_page(0, 'subscribe.php', [], ['ml_email' => 'bob@t.pl', 'day' => 1]);   // no consent ticked
ok((int)db_val("SELECT COUNT(*) FROM mail_subscribers") === 1,
   'consent is enforced server-side, not just by the browser');
/* With no text configured there is nothing to consent to, so it must not block. */
tg_set_opt('mailing_gdpr_text', '');
tg_page(0, 'subscribe.php', [], ['ml_email' => 'bob@t.pl', 'day' => 1]);
ok((int)db_val("SELECT COUNT(*) FROM mail_subscribers") === 2,
   'without configured text, no consent is demanded');

section('subscribing twice does not duplicate');
tg_page(0, 'subscribe.php', [], ['ml_email' => 'ala@t.pl', 'day' => 1]);
ok((int)db_val("SELECT COUNT(*) FROM mail_subscribers WHERE email='ala@t.pl'") === 1,
   're-submitting the same address is a no-op');

section('the list is per event');
db_run("INSERT INTO events (name,num_days,access_token,is_archived) VALUES ('Inne',1,'tok2',0)");
$otherEvent = (int)db()->lastInsertId();
mailing_subscribe($otherEvent, 'cyryl@t.pl');
ok(count(mailing_subscriber_emails($eventId)) === 2, 'this event has its own two subscribers');
ok(count(mailing_subscriber_emails($otherEvent)) === 1, 'the other event has its own one');
ok(count(mailing_all_subscriber_emails()) === 3, 'and "everyone ever" spans both');

section('unsubscribing');
$token = db_val("SELECT token FROM mail_subscribers WHERE email='bob@t.pl'");
$out = tg_get(0, 'unsubscribe.php', ['token' => $token]);
ok((int)db_val("SELECT COUNT(*) FROM mail_subscribers WHERE email='bob@t.pl'") === 0,
   'a valid token removes the row in one click, no confirmation step');
ok(strpos($out, 'bob@t.pl') !== false, 'and the page says which address went');
$again = tg_get(0, 'unsubscribe.php', ['token' => $token]);
ok(strpos($again, 'bob@t.pl') === false, 'a spent token does not report success');
ok(trim($again) !== '', 'but still renders a page rather than blowing up');
$bogus = tg_get(0, 'unsubscribe.php', ['token' => 'deadbeef']);
ok((int)db_val("SELECT COUNT(*) FROM mail_subscribers") === 2, 'an unknown token removes nothing');

section('new games notify subscribers');
tg_set_opt('notify_mode', 'always');
/* bob unsubscribed above, so top the event back up to two — with cyryl still on
 * a DIFFERENT event, the count proves the notification is event-scoped. */
mailing_subscribe($eventId, 'dawid@t.pl');
ok(count(mailing_subscriber_emails($eventId)) === 2 && count(mailing_all_subscriber_emails()) === 3,
   'fixture: two on this event, one on another');
/* The mail transport itself writes to stdout/stderr in this container ("sendmail:
 * not found"), so the tally is fenced with a marker rather than read as the whole
 * output. */
function ml_count($expr) {
    $out = tg_eval(
        'require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
      . 'require ' . var_export(TG_APP_ROOT . '/inc/mail.php', true) . ';'
      . 'require ' . var_export(TG_APP_ROOT . '/inc/mailing.php', true) . ';'
      . 'echo "<<" . ' . $expr . ' . ">>";'
    );
    return preg_match('/<<(\d+)>>/', $out, $m) ? (int)$m[1] : -1;
}
$n = ml_count('mailing_notify_new_item(' . $eventId . ', "Tzolkin", ' . $dayId . ', "16:00", "game-7")');
ok($n === 2, 'every subscriber of that event is mailed, and nobody else');

section('notifications respect both switches');
tg_set_opt('mailing_list', '0');
$off = ml_count('mailing_notify_new_item(' . $eventId . ', "X", ' . $dayId . ', "16:00", "game-8")');
ok($off === 0, 'with the feature off, nothing is sent');
tg_set_opt('mailing_list', '1');
tg_set_opt('notify_mode', 'never');
$noMail = ml_count('mailing_notify_new_item(' . $eventId . ', "X", ' . $dayId . ', "16:00", "game-9")');
ok($noMail === 0, 'and with email sending off, nothing is sent either');
tg_set_opt('notify_mode', 'always');
tg_set_opt('mailing_list', '1');

section('the notification link points at the right day and card');
options_load();   // tg_set_opt writes the DB; refresh this process's cache
ok(mailing_item_url(2, 'game-7') === 'https://test.example/index.php?day=2#game-7',
   'the deep link carries the day and the anchor to scroll to');
ok(strpos(mailing_unsub_url('abc123'), 'unsubscribe.php?token=abc123') !== false,
   'the unsubscribe link carries the token');
tg_set_opt('site_url', '');
options_load();
ok(mailing_item_url(1, 'game-1') === '' && mailing_unsub_url('abc') === '',
   'with no site URL configured, no broken links are produced');
tg_set_opt('site_url', 'https://test.example');
options_load();

section('the four admin audiences');
/* A participant who never subscribed: added a game with an email on it. */
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight,brings_email)
        VALUES ($tableId,$eventId,$dayId,'Tzolkin',4,'16:00',120,0,3.5,'gracz@t.pl')");
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id,name,email) VALUES ($gameId,'Ola','ola@t.pl')");
/* Someone who is BOTH a subscriber and a participant must be counted once. */
db_run("INSERT INTO players (game_id,name,email) VALUES ($gameId,'Ala','ALA@t.pl')");

$subs  = mailing_audience('subscribers', $eventId);
$all   = mailing_audience('all_subscribers', $eventId);
$parts = mailing_audience('participants', $eventId);
$every = mailing_audience('event_everyone', $eventId);

ok(in_array('ala@t.pl', $subs, true) && !in_array('gracz@t.pl', $subs, true),
   'subscribers: only the list');
ok(in_array('cyryl@t.pl', $all, true), 'all_subscribers: reaches other events too');
ok(in_array('gracz@t.pl', $parts, true) && in_array('ola@t.pl', $parts, true),
   'participants: game bringers and signed-up players');
ok(!in_array('cyryl@t.pl', $parts, true), 'and nobody from another event');
ok(in_array('gracz@t.pl', $every, true) && in_array('ala@t.pl', $every, true),
   'event_everyone: both groups');
ok(count($every) === count(array_unique($every)), 'with no duplicates');
ok(count(array_filter($every, function ($e) { return $e === 'ala@t.pl'; })) === 1,
   'someone who subscribed AND played is listed once, case-insensitively');

section('the admin tab');
$tab = tg_get($adminId, 'admin.php', ['tab' => 'mailing']);
ok(strpos($tab, 'name="audience"') !== false, 'the tab renders an audience picker');
foreach (['subscribers', 'all_subscribers', 'participants', 'event_everyone'] as $a) {
    ok(strpos($tab, 'value="' . $a . '"') !== false, "audience '$a' is offered");
}
ok(strpos($tab, 'name="subject"') !== false && strpos($tab, 'name="body"') !== false,
   'with subject and body fields');

section('the tab refuses to send nothing');
$before = (int)db_val("SELECT COUNT(*) FROM logs WHERE action='mailing_broadcast'");
tg_page($adminId, 'admin.php', ['tab' => 'mailing'],
        ['action' => 'send', 'audience' => 'subscribers', 'subject' => '', 'body' => '']);
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='mailing_broadcast'") === $before,
   'an empty subject or body sends nothing');

section('a normal broadcast is logged');
tg_page($adminId, 'admin.php', ['tab' => 'mailing'],
        ['action' => 'send', 'audience' => 'subscribers', 'subject' => 'Hej', 'body' => 'Tresc']);
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='mailing_broadcast'") === $before + 1,
   'a real send is recorded in the audit log');

section('only admins can reach the tab');
$asUser = tg_get(0, 'admin.php', ['tab' => 'mailing']);
ok(strpos($asUser, 'name="audience"') === false, 'a guest gets no mailing form');

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_mailing_list', 'opt_mailing_gdpr', 'ml_heading', 'ml_submit', 'ml_subscribed',
          'ml_err_email', 'ml_err_consent', 'ml_unsub_title', 'ml_unsub_done', 'ml_unsub_line',
          'ml_new_game_subject', 'ml_new_poll_subject', 'tab_mailing', 'ml_admin_send',
          'ml_aud_subscribers', 'ml_aud_all_subscribers', 'ml_aud_participants',
          'ml_aud_event_everyone'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

section('the options screen saves the new settings');
/* Both must be in inc/admin/options.php's whitelists, or the form renders but
 * silently discards what you type. */
$optSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
ok(strpos($optSrc, "'mailing_gdpr_text'") !== false, 'the consent text is in the save whitelist');
ok(strpos($optSrc, "'mailing_list'") !== false, 'the switch is in the toggle whitelist');
ok(strpos($optSrc, "'timezone'") !== false, 'and so is the timezone (it was not, before)');

section('the updater brings indexes across, not just tables');
/* Copying a CREATE TABLE does NOT copy that table's separate CREATE INDEX
 * statements, so a table added by an update used to arrive without them — and a
 * missing UNIQUE index silently drops a constraint rather than just costing
 * speed. update_indexes() closes that gap for every table, not only this one. */
require_once TG_APP_ROOT . '/inc/update.php';

$ref = new PDO('sqlite::memory:');
$ref->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$refIdx = update_indexes($ref);
ok(isset($refIdx['idx_mailsub_event_email']), 'the schema declares the unique subscriber index');
ok(isset($refIdx['idx_mailsub_token']), 'and the token lookup index');
ok(count($refIdx) > 5, 'and it finds the rest of the schema indexes too (' . count($refIdx) . ')');
ok(!isset($refIdx['sqlite_autoindex_options_1']),
   'while skipping the ones SQLite generates for itself, which have no SQL to replay');

/* Simulate the broken state: the table is there, its indexes are not. */
$live = new PDO('sqlite::memory:');
$live->exec("CREATE TABLE mail_subscribers (id INTEGER PRIMARY KEY AUTOINCREMENT,
             event_id INTEGER NOT NULL, email TEXT NOT NULL, token TEXT NOT NULL,
             consent_text TEXT, created_at TEXT)");
$live->exec("INSERT INTO mail_subscribers (event_id,email,token) VALUES (1,'a@t.pl','t1')");
ok(count(update_indexes($live)) === 0, 'fixture starts with no indexes at all');

$addedCount = 0;
$liveIdx = update_indexes($live);
foreach ($refIdx as $n => $sql) {
    if (isset($liveIdx[$n])) continue;
    // Only the ones whose table exists here; the rest belong to other tables.
    if (strpos($sql, 'mail_subscribers') === false) continue;
    $live->exec($sql);
    $addedCount++;
}
ok($addedCount === 2, 'both of the table\'s indexes are added');

/* The point of the unique one: it has to actually reject a duplicate. */
$dupRejected = false;
try {
    $live->exec("INSERT INTO mail_subscribers (event_id,email,token) VALUES (1,'a@t.pl','t2')");
} catch (PDOException $e) {
    $dupRejected = true;
}
ok($dupRejected, 'and the UNIQUE one is genuinely enforced afterwards');

/* Idempotent: an update that runs twice must not fail on the second pass. */
$secondPass = 0;
$liveIdx = update_indexes($live);
foreach ($refIdx as $n => $sql) {
    if (!isset($liveIdx[$n]) && strpos($sql, 'mail_subscribers') !== false) $secondPass++;
}
ok($secondPass === 0, 'running it again adds nothing');

section('email subject prefix follows the admin setting');
require_once TG_APP_ROOT . '/inc/mail.php';
tg_set_opt('venue_name', 'Klub Kostka');
db_run("UPDATE events SET name = 'Sierpniowka' WHERE id = $eventId");
db_run("UPDATE events SET is_archived = 1 WHERE id <> $eventId");   // one live event

tg_set_opt('email_subject_prefix', 'venue');
options_load();
ok(mail_subject_prefix() === 'Klub Kostka', "'venue' uses the venue name");

tg_set_opt('email_subject_prefix', 'event');
options_load();
ok(mail_subject_prefix() === 'Sierpniowka', "'event' uses the event name instead");

section('and falls back rather than sending a bare subject');
/* Picking "event" with no live event (all archived, or none created yet) would
 * otherwise produce unrecognisable subjects — worse than the name not picked. */
tg_set_opt('email_subject_prefix', 'event');
tg_set_opt('venue_name', 'Klub Kostka');
$noEvent = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/mail.php', true) . ';'
    . 'db_run("UPDATE events SET is_archived = 1");'
    . 'echo "<<" . mail_subject_prefix() . ">>";');
ok(preg_match('/<<(.*)>>/', $noEvent, $m) && $m[1] === 'Klub Kostka',
   'no live event -> falls back to the venue name');

tg_set_opt('email_subject_prefix', 'venue');
$noVenue = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/mail.php', true) . ';'
    . 'db_run("UPDATE events SET is_archived = 0 WHERE id = ' . $eventId . '");'
    . 'opt_set("venue_name", ""); options_load();'
    . 'echo "<<" . mail_subject_prefix() . ">>";');
ok(preg_match('/<<(.*)>>/', $noVenue, $m) && $m[1] === 'Sierpniowka',
   'no venue name -> falls back to the event name (the old behaviour)');

db_run("UPDATE events SET is_archived = 0 WHERE id = $eventId");
tg_set_opt('venue_name', 'Klub Kostka');
tg_set_opt('email_subject_prefix', 'venue');
options_load();

section('the setting is offered and actually saved');
$opts = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($opts, 'name="email_subject_prefix"') !== false, 'the Options tab offers it');
ok(strpos($opts, 'value="venue"') !== false && strpos($opts, 'value="event"') !== false,
   'with both choices');
/* Must be in the save whitelist, or the field renders but silently discards. */
$optSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
ok(strpos($optSrc, "'email_subject_prefix'") !== false, 'and it is in the save whitelist');
ok(strpos($optSrc, "in_array(\$val, ['venue', 'event'], true)") !== false,
   'with a whitelist check, so a junk value cannot be stored');

section('the updater does not deploy repo-only folders');
/* docs/ and tests/ live in the repository but have no business in a live web
 * root — publicly readable, and the test suite would be actively undesirable
 * there. Kept as its OWN list, separate from the protected paths, because the
 * two mean opposite things: protected = the server's, skipped = not shipped. */
$skip = update_skipped_paths();
ok(in_array('docs', $skip, true), 'docs/ is excluded from deployment');
ok(in_array('tests', $skip, true), 'tests/ is too');
ok(!in_array('docs', update_protected_paths(), true),
   'and it is NOT muddled into the protected list, which means something else');

/* Simulate the overlay against a fake release and confirm what lands. */
$rel = sys_get_temp_dir() . '/tg_rel_' . getmypid();
$dst = sys_get_temp_dir() . '/tg_dst_' . getmypid();
@mkdir($rel . '/docs', 0777, true);
@mkdir($rel . '/tests', 0777, true);
@mkdir($rel . '/inc', 0777, true);
@mkdir($dst, 0777, true);
file_put_contents($rel . '/docs/TECHNICAL.md', 'dev docs');
file_put_contents($rel . '/tests/harness.php', 'test harness');
file_put_contents($rel . '/inc/db.php', 'real code');
file_put_contents($rel . '/index.php', 'real page');
file_put_contents($rel . '/config.php', 'RELEASE CONFIG — must not land');
file_put_contents($dst . '/config.php', 'the live settings');

$skipAll = array_merge(update_protected_paths(), update_skipped_paths());
foreach (scandir($rel) as $item) {
    if ($item === '.' || $item === '..') continue;
    if (in_array($item, $skipAll, true)) continue;
    update_rcopy($rel . '/' . $item, $dst . '/' . $item);
}

ok(!is_dir($dst . '/docs'),  'docs/ did not reach the server');
ok(!is_dir($dst . '/tests'), 'tests/ did not either');
ok(is_file($dst . '/index.php') && is_file($dst . '/inc/db.php'),
   'while the actual application was copied');
ok(file_get_contents($dst . '/config.php') === 'the live settings',
   'and the existing config survived, as protected paths must');
update_rrmdir($rel); update_rrmdir($dst);

section('no implicitly-nullable parameters anywhere (PHP 8.4 deprecation)');
/* `array &$failed = null` is an implicitly-nullable typed parameter, which
 * PHP 8.4 deprecates — it printed a Deprecated notice on every update run.
 * The explicit `?array` form is valid from PHP 7.1, so it is safe against this
 * app's 7.4 floor. Scanned across the whole codebase rather than just the one
 * function, since the same shape anywhere else would warn identically. */
$offenders = [];
foreach (array_merge(glob(TG_APP_ROOT . '/*.php'),
                     glob(TG_APP_ROOT . '/inc/*.php'),
                     glob(TG_APP_ROOT . '/inc/admin/*.php')) as $f) {
    foreach (file($f) as $no => $line) {
        // A typed parameter defaulting to null, where the type is NOT prefixed
        // with the explicit nullable marker.
        if (preg_match('/function\s+\w+\s*\([^)]*(?<!\?)(array|string|int|float|bool|callable|iterable|object)\s+&?\$\w+\s*=\s*null/i', $line)) {
            $offenders[] = basename($f) . ':' . ($no + 1);
        }
    }
}
ok(count($offenders) === 0,
   'every nullable typed parameter uses the explicit ?type form (' . implode(' ', $offenders) . ')');

/* And the specific function, both ways it is actually called. */
/* Checks the PROPERTY (every nullable typed param is explicit), not one exact
 * signature string — the signature legitimately gained a second out-parameter
 * when the updater learned to list changed files, and pinning the literal made
 * that a false failure. */
preg_match('/function update_rcopy\(([^)]*)\)/', file_get_contents(TG_APP_ROOT . '/inc/update.php'), $sigM);
ok(!empty($sigM), 'update_rcopy is declared');
ok(substr_count($sigM[1], '= null') === substr_count($sigM[1], '?array'),
   'every one of its null-defaulted typed params is explicitly ?array (' . trim($sigM[1]) . ')');

section('the updater lists which files it changed');
/* It used to blind-copy the whole release and report "done", so an admin could
 * not tell whether anything moved. Comparing before writing gives a real list
 * AND skips untouched files, which on a routine update means a handful of
 * writes instead of the whole tree. */
$rcSrc = TG_TMP . '/rc_src';
$rcDst = TG_TMP . '/rc_dst';
foreach ([$rcSrc, $rcDst] as $d) { @mkdir($d . '/sub', 0777, true); }
file_put_contents($rcSrc . '/same.php',    "<?php // unchanged\n");
file_put_contents($rcDst . '/same.php',    "<?php // unchanged\n");
file_put_contents($rcSrc . '/mod.php',     "<?php // NEW\n");
file_put_contents($rcDst . '/mod.php',     "<?php // old\n");
file_put_contents($rcSrc . '/sub/new.php', "<?php // brand new\n");
/* Same SIZE, different content — a size-only comparison would call these
 * identical and silently skip a real update. */
file_put_contents($rcSrc . '/tricky.php', 'AAAA');
file_put_contents($rcDst . '/tricky.php', 'BBBB');

$rcFailed = []; $rcChanged = [];
update_rcopy($rcSrc, $rcDst, $rcFailed, $rcChanged);
ok(count($rcFailed) === 0, 'the copy itself succeeds');
ok(count($rcChanged) === 3, 'exactly the three differing files are reported, not all four');

$marks = [];
foreach ($rcChanged as $c) { $marks[basename(substr($c, 1))] = $c[0]; }
ok(($marks['mod.php'] ?? '') === '~', 'a modified file is marked ~');
ok(($marks['new.php'] ?? '') === '+', 'a file that did not exist is marked +');
ok(!isset($marks['same.php']), 'and an identical file is not listed at all');
ok(($marks['tricky.php'] ?? '') === '~',
   'same-size different-content is caught — a size-only check would have missed it');

/* The skip must not skip the actual write. */
ok(trim(file_get_contents($rcDst . '/mod.php')) === '<?php // NEW',
   'the changed file really was overwritten');
ok(file_get_contents($rcDst . '/tricky.php') === 'AAAA', 'and so was the same-size one');

/* Idempotent: running again with nothing new reports nothing. */
$rcFailed2 = []; $rcChanged2 = [];
update_rcopy($rcSrc, $rcDst, $rcFailed2, $rcChanged2);
ok(count($rcChanged2) === 0, 're-running with no new release reports nothing to do');

/* Backwards compatible: the two new params are optional, and older two-arg
 * callers must keep working. */
$rcFailed3 = [];
update_rcopy($rcSrc, $rcDst, $rcFailed3);
ok(count($rcFailed3) === 0, 'the two-argument call signature still works');

section('the report distinguishes "nothing to do" from "done"');
$updSrc2 = file_get_contents(TG_APP_ROOT . '/inc/update.php');
ok(strpos($updSrc2, "t('update_files_current')") !== false,
   '"already up to date" is its own message, not silence');
ok(strpos($updSrc2, "t('update_files_count'") !== false, 'and a changed count is reported');
ok(strpos($updSrc2, 'UPDATE_LIST_LIMIT') !== false,
   'with a cap, so a first run does not bury the schema results under the whole tree');
$plU = require TG_APP_ROOT . '/languages/pl.php';
$enU = require TG_APP_ROOT . '/languages/en.php';
foreach (['update_files_current', 'update_files_count', 'update_files_more'] as $k) {
    ok(!empty($plU[$k]) && !empty($enU[$k]), "'$k' is defined in pl and en");
}

section('the updater reports what it did');$updSrc = file_get_contents(TG_APP_ROOT . '/inc/update.php');
ok(strpos($updSrc, "t('update_added_index'") !== false, 'each added index is reported to the admin');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
ok(!empty($pl['update_added_index']) && !empty($en['update_added_index']),
   'and that message exists in both languages');

section('the mailing tab asks WHICH event when more than one is running');
/* "Current event" was an adequate answer when clubs ran one at a time. With
 * several open at once it silently picks the soonest, and the admin has no way
 * to tell which list they just wrote to. */
tg_set_opt('mailing_list', '1');
tg_set_opt('notify_mode', 'always');
options_load();
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('mlsel@t.pl','x','MlSel',1)");
$mlAdmin = (int)db()->lastInsertId();

$mkEvent = function ($name, $date, $archived = 0) {
    db_run('INSERT INTO events (name, num_days, access_token, is_archived) VALUES (?,1,?,?)',
           [$name, bin2hex(random_bytes(8)), $archived]);
    $id = (int)db()->lastInsertId();
    db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time) VALUES (?,1,?,'16:00','23:00')",
           [$id, $date]);
    return $id;
};
$mlSub = function ($eventId, $email) {
    db_run('INSERT INTO mail_subscribers (event_id, email, token) VALUES (?,?,?)',
           [$eventId, $email, bin2hex(random_bytes(8))]);
};

/* Earlier sections in this file leave their own events lying around, and
 * "how many are active" is exactly what this section is testing — so start
 * from a known state rather than assuming a clean one. */
db_run('UPDATE events SET is_archived = 1');
$evAlfa = $mkEvent('MlAlfa', date('Y-m-d', strtotime('+3 days')));
$evBeta = $mkEvent('MlBeta', date('Y-m-d', strtotime('+10 days')));
$evOld  = $mkEvent('MlStare', date('Y-m-d', strtotime('-30 days')), 1);
$mlSub($evAlfa, 'mla1@t.pl'); $mlSub($evAlfa, 'mla2@t.pl');
$mlSub($evBeta, 'mlb1@t.pl');
$mlSub($evOld, 'mlo1@t.pl'); $mlSub($evOld, 'mlo2@t.pl'); $mlSub($evOld, 'mlo3@t.pl');

$mlTab = tg_get($mlAdmin, 'admin.php', ['tab' => 'mailing']);
ok(strpos($mlTab, '<select id="ml_event"') !== false, 'two active events -> a selector appears');
ok(strpos($mlTab, 'MlAlfa') !== false && strpos($mlTab, 'MlBeta') !== false, 'both active events are offered');
/* Archived events are excluded on purpose: writing to the subscribers of an
 * event that has already happened is not something to make easy by accident. */
ok(strpos($mlTab, 'MlStare') === false, 'an archived event is not offered');

/* The counts have to follow the selection. A recipient count belonging to a
 * different event is worse than showing none. */
$mlAlfaTab = tg_get($mlAdmin, 'admin.php', ['tab' => 'mailing', 'event_id' => $evAlfa]);
$mlBetaTab = tg_get($mlAdmin, 'admin.php', ['tab' => 'mailing', 'event_id' => $evBeta]);
ok(strpos($mlAlfaTab, '(2)') !== false, 'selecting one event shows its own subscriber count');
ok(strpos($mlBetaTab, '(1)') !== false, 'selecting the other shows a different count');

section('the chosen event decides who is actually mailed');
$mlSendTo = function ($eventId) use ($mlAdmin) {
    tg_page($mlAdmin, 'admin.php', ['tab' => 'mailing'],
        ['action' => 'send', 'audience' => 'subscribers', 'subject' => 'S', 'body' => 'B',
         'event_id' => $eventId]);
    $row = db_one("SELECT detail FROM logs WHERE action='mailing_broadcast' ORDER BY id DESC LIMIT 1");
    return (string)($row['detail'] ?? '');
};
ok(strpos($mlSendTo($evAlfa), '2 recipient') !== false, 'sending to one event reaches its 2 subscribers');
ok(strpos($mlSendTo($evBeta), '1 recipient') !== false, 'sending to the other reaches its 1');
ok(strpos($mlSendTo($evAlfa), '[MlAlfa]') !== false, 'and the log line names the event');

/* The id is a form field, so it is whatever was posted. Validating it against
 * the ACTIVE list is what stops a hand-edited request mailing an archived
 * event's list — three addresses that never agreed to hear about a new one. */
$mlForged = $mlSendTo($evOld);
ok(strpos($mlForged, '3 recipient') === false, 'a posted archived id does not reach that list');
ok(strpos($mlForged, '[MlAlfa]') !== false, 'it falls back to the first active event');
ok(strpos($mlSendTo(999999), '[MlAlfa]') !== false, 'as does an id that does not exist');

section('the selector is skipped when there is nothing to choose');
db_run('UPDATE events SET is_archived = 1 WHERE id = ?', [$evBeta]);
$mlOne = tg_get($mlAdmin, 'admin.php', ['tab' => 'mailing']);
ok(strpos($mlOne, '<select id="ml_event"') === false, 'one active event -> no selector');
/* Still say WHICH event, so "subscribers" is unambiguous even here. */
ok(strpos($mlOne, 'MlAlfa') !== false, 'but the event is still named');
ok(preg_match('/type="hidden" name="event_id" value="' . $evAlfa . '"/', $mlOne) === 1,
   'and the send form still carries its id');

db_run('UPDATE events SET is_archived = 1');
$mlNone = tg_get($mlAdmin, 'admin.php', ['tab' => 'mailing']);
ok(strpos($mlNone, 'name="audience"') !== false, 'with no active event the form still works');
/* 'all_subscribers' is not event-scoped, so it remains genuinely useful. */
tg_page($mlAdmin, 'admin.php', ['tab' => 'mailing'],
    ['action' => 'send', 'audience' => 'all_subscribers', 'subject' => 'S', 'body' => 'B', 'event_id' => 0]);
$mlAll = db_one("SELECT detail FROM logs WHERE action='mailing_broadcast' ORDER BY id DESC LIMIT 1");
ok(strpos((string)$mlAll['detail'], 'all_subscribers') !== false,
   'and a site-wide send still goes out');

section('accounts can ask to hear about new events');
/* Separate from the per-event mailing list: that is opt-in per event by any
 * email address, this is a standing preference on an ACCOUNT. So it has its own
 * admin switch, and no unsubscribe token — the way off is the checkbox itself. */
tg_set_opt('notify_new_event', '1');
tg_set_opt('notify_mode', 'always');
tg_set_opt('default_language', 'en');
options_load();

$neFresh = new PDO('sqlite::memory:');
$neFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$neCol = null;
foreach ($neFresh->query('PRAGMA table_info(users)') as $c) {
    if ($c['name'] === 'notify_new_event') $neCol = $c;
}
ok($neCol !== null, 'users carries the preference column');
/* Nobody is signed up to anything by having an account, and an existing site
 * upgrading must not start mailing its members. */
ok($neCol !== null && (string)$neCol['dflt_value'] === '0', 'and it defaults to off');

db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('ne1@t.pl','x','Ne1',0)");
$neUser = (int)db()->lastInsertId();

section('the checkbox appears only when it would do something');
tg_set_opt('notify_new_event', '0');
options_load();
ok(strpos(tg_get($neUser, 'user.php', []), 'name="notify_new_event"') === false,
   'feature off -> no checkbox');
tg_set_opt('notify_new_event', '1');
tg_set_opt('notify_mode', 'never');
options_load();
/* A checkbox that silently does nothing is worse than no checkbox: the user
 * ticks it, expects mail, and none can be sent. */
ok(strpos(tg_get($neUser, 'user.php', []), 'name="notify_new_event"') === false,
   'email sending off -> no checkbox either');
tg_set_opt('notify_mode', 'always');
options_load();
ok(strpos(tg_get($neUser, 'user.php', []), 'name="notify_new_event"') !== false,
   'both on -> the checkbox is offered');

ok((int)db_val('SELECT notify_new_event FROM users WHERE id = ?', [$neUser]) === 0, 'it starts unticked');
tg_page($neUser, 'user.php', [], ['action' => 'notify', 'notify_new_event' => '1']);
ok((int)db_val('SELECT notify_new_event FROM users WHERE id = ?', [$neUser]) === 1, 'ticking it saves');
ok(preg_match('/name="notify_new_event"[^>]*checked/', tg_get($neUser, 'user.php', [])) === 1,
   'and it comes back ticked');
/* An unticked box posts nothing, so absence is the answer, not "unsubmitted". */
tg_page($neUser, 'user.php', [], ['action' => 'notify']);
ok((int)db_val('SELECT notify_new_event FROM users WHERE id = ?', [$neUser]) === 0, 'unticking saves too');

section('only the right accounts are mailed about a new event');
db_run('UPDATE users SET notify_new_event = 1 WHERE id = ?', [$neUser]);
db_run("INSERT INTO users (email, password_hash, display_name, is_admin, notify_new_event) VALUES ('ne2@t.pl','x','Ne2',0,0)");
/* A blocked account cannot log in, so it could not reach the panel to stop the
 * mail — it must not keep receiving it. */
db_run("INSERT INTO users (email, password_hash, display_name, is_admin, notify_new_event, is_blocked) VALUES ('ne3@t.pl','x','Ne3',0,1,1)");

db_run("INSERT INTO events (name, num_days, access_token) VALUES ('NeNowe',1,'netok')");
$neEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time) VALUES (?,1,'2026-09-12','16:00','23:00')",
       [$neEvent]);

ok(ml_count('mailing_notify_new_event(' . $neEvent . ')') === 1,
   'only the opted-in, unblocked account is mailed');

tg_set_opt('notify_new_event', '0');
options_load();
ok(ml_count('mailing_notify_new_event(' . $neEvent . ')') === 0, 'nothing sent with the feature off');
tg_set_opt('notify_new_event', '1');
tg_set_opt('notify_mode', 'never');
options_load();
/* send_emails means "this site does not send mail" and has to outrank every
 * individual feature. */
ok(ml_count('mailing_notify_new_event(' . $neEvent . ')') === 0, 'nor with email sending off');
tg_set_opt('notify_mode', 'always');
options_load();

/* Independent of the mailing LIST: a club can notify its members without
 * running a public per-event list. */
tg_set_opt('mailing_list', '0');
options_load();
ok(ml_count('mailing_notify_new_event(' . $neEvent . ')') === 1,
   'it works with the public mailing list switched off');
tg_set_opt('mailing_list', '1');
options_load();

section('creating an event actually triggers it');
/* The call sits AFTER the commit: a mail cannot be rolled back, so announcing
 * an event whose creation then failed would be unfixable. */
$neSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/new_event.php');
ok(strpos($neSrc, 'mailing_notify_new_event(') !== false, 'event creation calls the notifier');
ok(strpos($neSrc, "require_once __DIR__ . '/../mail.php'") !== false,
   'and loads send_mail(), which it would otherwise fatal without');
$neCommit = strpos($neSrc, 'db()->commit();');
/* Match the CALL, not the require line's comment further up the file — the
 * first occurrence of the bare function name is that comment. */
$neCall = strpos($neSrc, 'mailing_notify_new_event($eventId);');
ok($neCommit !== false && $neCall !== false && $neCall > $neCommit,
   'the send happens after the transaction commits');

tg_result();
