<?php
/* Settings export / import.
 *
 * The point is deploying eighty clubs without re-typing fifty settings each.
 * The risk is the same file carrying things that must NOT travel — one club's
 * SMTP password or public URL landing on another's site — so most of this
 * suite is about what the file leaves out and what the importer refuses.
 */
require __DIR__ . '/harness.php';
tg_setup();
require_once TG_APP_ROOT . '/inc/update.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();

/** Settings that identify a site, or let into another's account. */
$secretsAndIdentity = [
    'email_password'     => 'SMTP-SECRET',
    'bgg_api_code'       => 'BGG-SECRET',
    'captcha_secret_key' => 'CAP-SECRET',
    'site_url'           => 'https://alfa.example',
    'venue_name'         => 'Klub Alfa',
    'default_event_name' => 'Alfa Spotkanie',
];
/** Settings that are pure behaviour and SHOULD travel. */
$portable = [
    'max_tables'         => '17',
    'default_start_time' => '11:30',
    'chat_max_messages'  => '321',
    'default_template'   => 'imperial',
    'timezone'           => 'Europe/Warsaw',
    'chat_enabled'       => '1',
    'github_url'         => 'https://github.com/forker/fork',
];
foreach ($secretsAndIdentity + $portable as $k => $v) tg_set_opt($k, $v);
options_load();

section('the export leaves out everything that must not travel');
$raw  = tg_page($adminId, 'admin.php', ['tab' => 'options'], ['action' => 'export']);
$file = json_decode($raw, true);
ok(is_array($file), 'the export is valid JSON');
ok(($file['format'] ?? '') === 'zapisynagry-options', 'stamped with a format the importer can check');
ok(isset($file['version']), 'and a version, so a future format change is detectable');

foreach (array_keys($secretsAndIdentity) as $k) {
    ok(!isset($file['options'][$k]), "$k is not in the file");
}
/* Credentials are protected TWICE over, and the layers are independent:
 *   1. structurally — they live in $OPTION_SECRETS, and neither the exporter
 *      nor the importer iterates that list at all, so there is no code path
 *      that could emit or apply one;
 *   2. explicitly — options_not_portable() names them anyway.
 * Verified by emptying the skip list in a scratch copy: the identity keys leak,
 * the credentials do not. The second layer is what states the intent, and what
 * would catch a future refactor that folded the lists together. */
$optSrcNow = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
ok(preg_match('/function options_export_data\(\) \{.*?\$OPTION_VALUES, \$OPTION_TOGGLES/s', $optSrcNow) === 1,
   'the exporter reads only the non-secret lists');
ok(strpos($optSrcNow, 'array_merge($OPTION_SECRETS,') !== false,
   'and the skip list names the credentials explicitly as well');
/* Belt and braces: not just absent as a key, but absent as TEXT — a value
 * copied into some other field would still be a leak. */
ok(strpos($raw, 'SECRET') === false, 'and no credential appears anywhere in the file');
ok(strpos($raw, 'alfa.example') === false, "nor this site's own address");

section('but it carries everything that should');
foreach ($portable as $k => $v) {
    ok(($file['options'][$k] ?? null) === $v, "$k travels (" . $v . ')');
}
/* github_url is deliberately portable: it is the same upstream on every site
 * unless someone forks, so copying it is right. */
ok(isset($file['options']['github_url']), 'including the update source');
/* Custom texts are per-language keys built at runtime, so they are in neither
 * whitelist — but re-typing six texts in two languages on eighty sites is
 * exactly the work this feature exists to avoid. */
$aCustom = custom_msg_option(custom_msg_keys()[0], 'pl');
ok(array_key_exists($aCustom, $file['options']), 'and the custom texts');

section('the export is a file, not a page');
ok(substr(ltrim($raw), 0, 1) === '{', 'the body is JSON from the first character');
ok(strpos($raw, '<html') === false, 'with no admin chrome wrapped around it');

section('import applies behaviour and refuses the rest');
/* Simulates a second site: its own identity and credentials, and a file from
 * the first that (deliberately) still contains some. */
$hostile = json_encode(['format' => 'zapisynagry-options', 'version' => 1, 'options' => [
    'max_tables'        => '17',
    'chat_max_messages' => '321',
    'default_template'  => 'imperial',
    'timezone'          => 'Europe/Warsaw',
    // Present in the file, and must be refused anyway:
    'email_password'     => 'STOLEN',
    'bgg_api_code'       => 'STOLEN',
    'site_url'           => 'https://alfa.example',
    'venue_name'         => 'Klub Alfa',
    'default_event_name' => 'Alfa Spotkanie',
    // Invalid values must be rejected, leaving the current ones:
    'default_language' => 'zz',
    'home_layout'      => 'sideways',
    'require_email'    => '9',
    // A key this version does not know:
    'some_future_option' => '1',
]]);
$siteB = [
    'venue_name'         => 'Klub Beta',
    'site_url'           => 'https://beta.example',
    'default_event_name' => 'Beta Wieczor',
    'bgg_api_code'       => 'BETA-KEY',
    'email_password'     => 'BETA-PASS',
    'home_layout'        => 'tables_first',
    'require_email'      => '0',
];
foreach ($siteB as $k => $v) tg_set_opt($k, $v);
tg_set_opt('max_tables', '4');
tg_set_opt('default_template', 'light');
options_load();

tg_page($adminId, 'admin.php', ['tab' => 'options'], ['action' => 'import', 'import_json' => $hostile]);
options_load();

/* THE important assertion: an older or hand-edited file that still carries a
 * password must not be able to overwrite this site's. */
foreach ($siteB as $k => $v) {
    if (in_array($k, ['home_layout', 'require_email'], true)) continue;
    ok(opt($k) === $v, "$k survived the import untouched");
}
ok(opt('max_tables') === '17', 'while a portable setting was applied');
ok(opt('default_template') === 'imperial', 'including the theme');
ok(opt('timezone') === 'Europe/Warsaw', 'and the timezone');

/* Invalid values go through the SAME validation the form uses, so they are
 * refused rather than stored — the import is not a quieter way in. */
ok(opt('home_layout') === 'tables_first', 'an invalid home_layout is rejected, keeping the old value');
ok(opt('require_email') === '0', 'as is an out-of-range require_email');
ok(opt('default_language') !== 'zz', 'and an unknown language code');
ok(db_val("SELECT value FROM options WHERE key = 'some_future_option'") === null,
   'an unrecognised key is skipped, not stored');

section('import and the form share one validation implementation');
/* A second copy would drift, and the import would eventually accept something
 * the form refuses. */
$optSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
ok(strpos($optSrc, 'function option_sanitize(') !== false, 'validation lives in one function');
ok(substr_count($optSrc, 'option_sanitize(') >= 3,
   'called by both the save loop and the importer');
/* Loaded directly to exercise the function itself. It lives in the admin
 * controller, which normally runs inside admin.php's scope; a GET request
 * method means requiring it here does no saving. */
$_SERVER['REQUEST_METHOD'] = 'GET';
$csrf = csrf_field();
require_once TG_APP_ROOT . '/inc/admin/options.php';
ok(option_sanitize('home_layout', 'sideways') === null, 'it rejects what it should');
/* A CURRENT arrangement: the two legacy values still resolve at read time but
 * are deliberately not storable any more. */
ok(option_sanitize('home_layout', 'timeline_mail_tables') === 'timeline_mail_tables', 'and passes what it should');

section('a round trip changes nothing');
/* Exporting and re-importing on the SAME site should be a no-op — if it is
 * not, the two halves disagree about some value. */
$snapshot = [];
foreach (db_all('SELECT key, value FROM options') as $r) $snapshot[$r['key']] = $r['value'];
$again = tg_page($adminId, 'admin.php', ['tab' => 'options'], ['action' => 'export']);
tg_page($adminId, 'admin.php', ['tab' => 'options'], ['action' => 'import', 'import_json' => $again]);
options_load();
$drifted = [];
foreach ($snapshot as $k => $v) {
    if (db_val('SELECT value FROM options WHERE key = ?', [$k]) !== $v) $drifted[] = $k;
}
ok(count($drifted) === 0, 'export then import leaves every option as it was (' . implode(' ', $drifted) . ')');

section('malformed input is refused without damage');
$rowsBefore = (int)db_val('SELECT COUNT(*) FROM options');
foreach ([
    ['not json at all',                        'garbage'],
    ['{"format":"something-else","options":{}}', 'a file from another system'],
    ['{"format":"zapisynagry-options"}',        'a file with no options'],
    ['{"format":"zapisynagry-options","options":"nonsense"}', 'options that are not a map'],
] as $case) {
    $out = tg_page($adminId, 'admin.php', ['tab' => 'options'],
                   ['action' => 'import', 'import_json' => $case[0]]);
    ok(strpos($out, t('opt_import_bad')) !== false, $case[1] . ' is refused');
}
$out = tg_page($adminId, 'admin.php', ['tab' => 'options'], ['action' => 'import', 'import_json' => '']);
ok(strpos($out, t('opt_import_empty')) !== false, 'and an empty submission says so');
ok((int)db_val('SELECT COUNT(*) FROM options') === $rowsBefore, 'none of it changed the options table');

section('the controls live in the Advanced group, and are audited');
$screen = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($screen, 'value="export"') !== false, 'the export button is on the page');
ok(strpos($screen, 'value="import"') !== false, 'and the import button');
ok(strpos($screen, 'name="import_file"') !== false, 'with a file picker');
/* Paste is offered as well because it works where uploads are blocked — and it
 * is the path that can be tested end to end, since is_uploaded_file() only
 * returns true for a real multipart request. */
ok(strpos($screen, 'name="import_json"') !== false, 'and a paste box');
/* Import overwrites settings wholesale, so it asks first. */
ok(strpos($screen, 'onclick="return confirm(') !== false, 'import confirms before running');
/* Both buttons post the SAME form with different actions — a nested <form>
 * would be invalid HTML and the browser would drop it. */
ok(substr_count($screen, '<form method="post" action="admin.php?tab=options"') === 1,
   'there is only one form on the page');
ok(strpos($screen, 'enctype="multipart/form-data"') !== false, 'which accepts a file upload');

ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'options_export'") > 0, 'exports are logged');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'options_import'") > 0, 'and imports');

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_transfer_title', 'opt_transfer_note', 'opt_export', 'opt_import',
          'opt_import_file', 'opt_import_paste', 'opt_import_paste_note',
          'opt_import_confirm', 'opt_import_empty', 'opt_import_bad', 'opt_import_done'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

section('a whole-database backup can be downloaded');
/* Distinct from the settings export above: that one is deliberately portable
 * and strips credentials, this one is a complete copy of THIS site meant for
 * restoring it. */
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Kopia',1,'tokbk')");
$bkEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($bkEvent,1,'2026-12-01','10:00','22:00')");
$bkDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($bkEvent,$bkDay,1)");
$bkTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($bkTable,$bkEvent,$bkDay,'Gloomhaven',4,'16:00',120,0,3)");
$bkGame = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id,name,email) VALUES ($bkGame,'Ola','ola@t.pl')");
tg_set_opt('venue_name', 'Klub Kopia');
options_load();

$dump = tg_page($adminId, 'admin.php', ['tab' => 'options'], ['action' => 'backup']);
ok(substr($dump, 0, 15) === 'SQLite format 3', 'the download is a SQLite database file');
ok(strpos($dump, '<html') === false, 'with no admin chrome wrapped around it');
ok(strlen($dump) > 4096, 'and it is not an empty stub');

section('the backup is complete and actually restorable');
/* The point of a backup is that it opens somewhere else and has everything in
 * it — so it is opened and queried rather than just size-checked. */
$restorePath = TG_TMP . '/restored-backup.sqlite';
file_put_contents($restorePath, $dump);
$restored = new PDO('sqlite:' . $restorePath);
$restored->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
ok($restored->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'it passes an integrity check');
ok((int)$restored->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn() > 15,
   'every table is present');
ok($restored->query("SELECT name FROM events WHERE id = $bkEvent")->fetchColumn() === 'Kopia', 'events survive');
ok($restored->query("SELECT name FROM games WHERE id = $bkGame")->fetchColumn() === 'Gloomhaven', 'games survive');
ok($restored->query("SELECT name FROM players WHERE game_id = $bkGame")->fetchColumn() === 'Ola', 'sign-ups survive');
ok($restored->query("SELECT value FROM options WHERE key='venue_name'")->fetchColumn() === 'Klub Kopia',
   'and settings survive');
/* VACUUM INTO writes a self-contained file — a copy needing a -wal sidecar
 * alongside it would be a trap, since only the one file gets downloaded. */
ok(!is_file($restorePath . '-wal'), 'the file stands alone, with no sidecar needed');
$restored = null;
@unlink($restorePath);

section('taking a backup changes nothing');
/* It shares the Options form with Save, so the wrong branch would blank every
 * setting on the page. */
tg_set_opt('venue_name', 'Zachowana');
tg_set_opt('max_tables', '7');
options_load();
tg_page($adminId, 'admin.php', ['tab' => 'options'], ['action' => 'backup']);
options_load();
ok(opt('venue_name') === 'Zachowana', 'a backup does not fall through to a settings save');
ok(opt('max_tables') === '7', 'leaving the other options alone too');

section('only an admin can take one');
/* It contains every email address and password hash on the site. */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('plain@t.pl','x','Plain',0)");
$plainId = (int)db()->lastInsertId();
$denied = tg_page($plainId, 'admin.php', ['tab' => 'options'], ['action' => 'backup']);
ok(substr($denied, 0, 15) !== 'SQLite format 3', 'a non-admin gets no database');
/* And it is audited, because it removes a full copy of the data from the site. */
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'db_backup'") > 0, 'backups are logged');

section('the snapshot is taken safely, not copied');
/* Under WAL the live file is only half the story — recent commits sit in the
 * -wal sidecar — so a plain copy can miss data or be torn mid-write. */
$dbSrc2 = file_get_contents(TG_APP_ROOT . '/inc/db.php');
ok(strpos($dbSrc2, 'VACUUM INTO') !== false, 'it asks SQLite for the snapshot');
ok(strpos($dbSrc2, 'wal_checkpoint(TRUNCATE)') !== false,
   'with a checkpoint-then-copy fallback for SQLite older than 3.27');
/* Never inside the webroot: a stray copy under the document root would be
 * downloadable by anyone who guessed the name. */
$optSrc3 = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
ok(strpos($optSrc3, 'sys_get_temp_dir()') !== false, 'staged outside the webroot');
ok(strpos($optSrc3, '@unlink($tmp);') !== false, 'and removed once sent');

section('the backup strings exist in both languages');
$plB = require TG_APP_ROOT . '/languages/pl.php';
$enB = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_backup_title', 'opt_backup', 'opt_backup_note', 'opt_backup_failed'] as $k) {
    ok(!empty($plB[$k]) && !empty($enB[$k]), "'$k' is defined in pl and en");
}

tg_result();
