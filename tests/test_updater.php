<?php
/* The updater must never leave a half-overlaid tree.
 *
 * WHY THIS SUITE EXISTS: it did exactly that once. update_rcopy() called
 * `@copy()` and discarded the return value, so a file that failed to copy was
 * skipped in silence and the update still reported success. The result was a
 * server where templates/light/header.php had been replaced but
 * inc/template.php had not — and since the header calls a function that file
 * defines, and every page renders the header, the whole site fataled.
 *
 * A partial overlay is the worst available outcome: files that reference each
 * other get out of step, and the failure surfaces far from its cause.
 */
require __DIR__ . '/harness.php';
require_once TG_APP_ROOT . '/inc/update.php';
tg_setup();

/** A throwaway source tree to copy from, and somewhere to copy it to. */
function upd_fixture() {
    $base = sys_get_temp_dir() . '/tg_upd_' . bin2hex(random_bytes(4));
    @mkdir($base . '/src/inc', 0777, true);
    @mkdir($base . '/dst', 0777, true);
    file_put_contents($base . '/src/inc/template.php', str_repeat('A', 500));
    file_put_contents($base . '/src/index.php', str_repeat('B', 300));
    return $base;
}

section('a clean copy reports no failures');
$b = upd_fixture();
$failed = [];
update_rcopy($b . '/src', $b . '/dst', $failed);
ok(count($failed) === 0, 'nothing is reported when every file lands');
ok(is_file($b . '/dst/inc/template.php') && is_file($b . '/dst/index.php'),
   'and the files really are there');
ok(filesize($b . '/dst/inc/template.php') === 500, 'at their full size');
exec('rm -rf ' . escapeshellarg($b));

section('a file that cannot be written is REPORTED, not skipped silently');
/* The original bug in one line. Forced by making the destination path a
 * directory, so copy() cannot succeed regardless of privileges — a
 * permission-based fixture proves nothing when the tests run as root. */
$b = upd_fixture();
@mkdir($b . '/dst/inc/template.php', 0777, true);
$failed = [];
update_rcopy($b . '/src', $b . '/dst', $failed);
ok(count($failed) === 1, 'the failure is detected');
ok(strpos($failed[0], 'inc/template.php') !== false,
   'and NAMED, so the admin knows which file to re-upload by hand');
ok(is_file($b . '/dst/index.php'),
   'while unaffected files still copy — the report is per-file, not all-or-nothing');
exec('rm -rf ' . escapeshellarg($b));

section('a short write is caught even when copy() claims success');
/* copy() can return true having written a truncated file if the disk fills
 * mid-write, and a truncated PHP file is worse than a missing one: it parses
 * far enough to fail confusingly. */
$src = file_get_contents(TG_APP_ROOT . '/inc/update.php');
ok(strpos($src, 'filesize($src) !== @filesize($dst)') !== false,
   'the copy is size-verified, not merely assumed');

section('the run ABORTS rather than continuing past a failed copy');
/* Carrying on to migrate the schema on top of a half-overlaid tree would
 * compound the damage. */
ok(strpos($src, 'if ($failed) {') !== false, 'a non-empty failure list stops the run');
$abortBlock = substr($src, strpos($src, 'if ($failed) {'));
$abortBlock = substr($abortBlock, 0, 700);
ok(strpos($abortBlock, 'return $results;') !== false, 'it returns before the schema step');
ok(strpos($abortBlock, "t('update_failed'") !== false, 'reporting a failure, not a success');
ok(strpos($abortBlock, 'implode') !== false, 'and listing the affected files');
/* The abort must come BEFORE the schema migration in the source, or it is not
 * actually preventing anything. */
ok(strpos($src, 'if ($failed) {') < strpos($src, 'Reconcile the schema'),
   'and it sits before the schema reconciliation, not after it');

section('the archive is verified BEFORE the live tree is touched');
/* A truncated download can still open and extract its early entries happily,
 * which produces the same partial tree by a different route. Checking at this
 * point costs nothing if it fails — the app has not been modified yet. */
ok(strpos($src, 'ZipArchive::CHECKCONS') !== false,
   'the zip is opened with consistency checking');
ok(strpos($src, '$shortEntries') !== false,
   'and every entry is checked against its declared size after extraction');
ok(strpos($src, '$shortEntries') < strpos($src, 'update_rcopy($src . \'/\' . $item'),
   'all of which happens before the overlay begins');

section('update_rcopy keeps working for callers that do not pass a list');
/* The parameter is optional so existing calls are unaffected. */
$b = upd_fixture();
update_rcopy($b . '/src', $b . '/dst');
ok(is_file($b . '/dst/index.php'), 'a two-argument call still copies normally');
exec('rm -rf ' . escapeshellarg($b));

section('the protected and skipped paths are still honoured');
/* Whatever changes here must not start overwriting config.php or shipping
 * tests/ to a live site. */
ok(in_array('config.php', update_protected_paths(), true), 'config.php stays protected');
ok(in_array('data', update_protected_paths(), true), 'and the database directory');
ok(in_array('tests', update_skipped_paths(), true), 'tests/ is still not deployed');
ok(in_array('docs', update_skipped_paths(), true), 'nor docs/');

section('an existing site gains the notify column without losing accounts');
/* The preference lives in a new users column, so every site that upgrades has
 * to grow one. Nobody may be opted IN by the upgrade: an account existed before
 * this feature did, so its holder never asked for the mail. */
$nvOld = TG_TMP . '/notify_old.sqlite';
@unlink($nvOld);
$nvLive = new PDO('sqlite:' . $nvOld);
$nvLive->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$nvLive->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL, display_name TEXT NOT NULL, is_admin INTEGER NOT NULL DEFAULT 0,
    is_blocked INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT (datetime('now')))");
$nvLive->exec("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('nvstary@t.pl','h','NvStary',1)");

$nvRef = new PDO('sqlite::memory:');
$nvRef->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$nvRef->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));

ok(!isset(update_columns($nvLive, 'users')['notify_new_event']), 'fixture: the old database lacks it');
foreach (update_columns($nvRef, 'users') as $nvName => $nvCol) {
    if (!isset(update_columns($nvLive, 'users')[$nvName])) {
        $nvLive->exec(update_addcolumn_sql('users', $nvCol));
    }
}
ok(isset(update_columns($nvLive, 'users')['notify_new_event']), 'the updater adds the column');
$nvRow = $nvLive->query("SELECT display_name, notify_new_event FROM users WHERE email='nvstary@t.pl'")->fetch();
ok($nvRow && $nvRow['display_name'] === 'NvStary', 'the existing account survives');
ok($nvRow && (int)$nvRow['notify_new_event'] === 0, 'and is not opted in by the upgrade');

section('the Update tab reports when it last ran');
tg_set_opt('default_language', 'en');
tg_set_opt('timezone', 'Europe/Warsaw');
tg_set_opt('last_update_at', '');
tg_set_opt('remote_commit_cache', '');
options_load();
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('upd@t.pl','x','Upd',1)");
$updAdmin = (int)db()->lastInsertId();

/* Never run: the line is omitted rather than saying "never", which on a fresh
 * install is noise nobody needs to read. */
/* The label is read from the EN dictionary, not from t(): this test process
 * keeps its own language (Polish by default), while the rendered page runs in
 * a subprocess using default_language — so comparing against t() here would
 * test one language against the other and pass or fail for the wrong reason. */
$updEn = require TG_APP_ROOT . '/languages/en.php';
$updLastLabel = $updEn['update_last_run'];
$updRemoteLabel = $updEn['update_remote_latest'];

db_run("DELETE FROM logs WHERE action = 'system_update'");
$updTab = tg_get($updAdmin, 'admin.php', ['tab' => 'update']);
ok(strlen($updTab) > 0, 'the tab renders');
ok(strpos($updTab, $updLastLabel) === false, 'with no "last updated" line before any run');

/* Stored UTC, shown on the venue clock — 01:30 UTC is 03:30 in Warsaw. Getting
 * this wrong would put an update two hours in the past for every Polish club. */
tg_set_opt('last_update_at', '2026-08-09 01:30:00');
options_load();
$updTab = tg_get($updAdmin, 'admin.php', ['tab' => 'update']);
ok(strpos($updTab, $updLastLabel) !== false, 'once set, the line appears');
ok(strpos($updTab, '03:30') !== false, 'converted to the venue timezone, not shown as raw UTC');
ok(strpos($updTab, '2026-08-09') !== false, 'with the date');

/* An install updated BEFORE this feature existed has no option but does have an
 * audit entry — it should not claim it was never updated. */
tg_set_opt('last_update_at', '');
options_load();
db_run("INSERT INTO logs (event_id, action, detail, created_at) VALUES (NULL,'system_update','x','2026-07-01 10:00:00')");
$updTab = tg_get($updAdmin, 'admin.php', ['tab' => 'update']);
ok(strpos($updTab, '2026-07-01') !== false, 'it falls back to the newest audit entry');
/* But the option is what survives log pruning, which is why it is written at
 * all — logs age out on log_retention_days while the install stays updated. */
$updSrc = file_get_contents(TG_APP_ROOT . '/inc/update.php');
ok(strpos($updSrc, "opt_set('last_update_at'") !== false, 'and a successful run records the option');
$updDoneAt = strpos($updSrc, "\$results[] = t('update_done');");
$updStampAt = strpos($updSrc, "opt_set('last_update_at'");
ok($updStampAt !== false && $updDoneAt !== false && $updStampAt < $updDoneAt,
   'stamped at the end of a run, after the work rather than before it');

section('the upstream version lookup is allowed to fail');
/* It runs while an admin waits for a tab. No curl, no network, a host that
 * blocks outbound requests, or GitHub rate-limiting (60/hour per IP, shared
 * across every site on a shared host) all have to end in the line simply not
 * appearing. */
tg_set_opt('remote_commit_cache', '');
options_load();
$updTab = tg_get($updAdmin, 'admin.php', ['tab' => 'update']);
ok(strpos($updTab, '</html>') !== false, 'the tab still renders when the lookup cannot run');
ok(strpos($updTab, 'Fatal error') === false, 'with no error surfacing');
/* The row is ALWAYS present, so the button beside it is discoverable before
 * anyone has pressed it. Hiding the row on failure was the first design and it
 * was wrong in practice: on a live host the line simply never appeared, and
 * nothing distinguished "no outbound network" from "rate-limited" from "the
 * feature is broken". */
ok(strpos($updTab, $updRemoteLabel) !== false, 'the "newest version" row is always shown');
$updEnNever = $updEn['update_remote_never'];
ok(strpos($updTab, $updEnNever) !== false,
   'saying it has not been checked yet, rather than sitting blank');

section('opening the tab never touches the network');
/* THE POINT OF THE BUTTON. Polling on page load cost up to ten seconds — two
 * sources, five seconds each — on a host with no outbound route, for a page an
 * admin usually opens to press a different button entirely. */
tg_set_opt('remote_commit_cache', '');
options_load();
tg_get($updAdmin, 'admin.php', ['tab' => 'update']);
options_load();
ok((string)opt('remote_commit_cache') === '',
   'a plain GET leaves no trace of a lookup, because it never made one');
ok(strpos(tg_get($updAdmin, 'admin.php', ['tab' => 'update']), 'name="check"') !== false,
   'and offers the button instead');

section('the button checks, and only checks');
$updAfterCheck = tg_page($updAdmin, 'admin.php', ['tab' => 'update'], ['check' => '1']);
options_load();
ok((string)opt('remote_commit_cache') !== '', 'pressing it records the attempt');
/* In this container there is no curl extension — one of the real reasons a
 * shared host fails — so the reason shows in brackets. */
ok(preg_match('/unavailable \([^)]+\)/', $updAfterCheck) === 1, 'and reports why when it fails');

/* It must never be one mis-click from updating the site: separate form,
 * separate POST field, checked separately. */
$updLogsBefore = (int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'system_update'");
tg_page($updAdmin, 'admin.php', ['tab' => 'update'], ['check' => '1']);
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'system_update'") === $updLogsBefore,
   'checking does not run an update');
$updTpl = file_get_contents(TG_APP_ROOT . '/templates/light/admin_update.php');
ok(substr_count($updTpl, '<form method="post"') === 2, 'the two actions are separate forms');
ok(strpos($updTpl, 'name="check"') !== false && strpos($updTpl, 'name="run"') !== false,
   'posting distinct fields');

section('a stored answer is shown, and dated');
/* Nothing refreshes it automatically now, so an answer from last week would
 * otherwise look current. */
opt_set('remote_commit_cache', json_encode([
    'date' => '2026-08-08 22:15:30', 'sha' => '9f8e7d6', 'fetched_at' => time() - 7200,
]));
options_load();
$updStored = tg_get($updAdmin, 'admin.php', ['tab' => 'update']);
ok(strpos($updStored, '9f8e7d6') !== false, 'a previous answer is shown on a later visit');
ok(strpos($updStored, 'checked') !== false, 'labelled with when it was taken');
/* Read from the cache, not re-fetched: the stored fetched_at must be unchanged. */
options_load();
$updCacheNow = json_decode((string)opt('remote_commit_cache'), true);
ok(is_array($updCacheNow) && (int)$updCacheNow['fetched_at'] < time() - 3000,
   'and it was read from the cache rather than refreshed behind the scenes');

/* Each failure path still reports its own reason. */
ok(tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/update.php', true)
           . '; $w = ""; update_remote_commit($w, true); echo $w !== "" ? "set" : "empty";') === 'set',
   'the lookup reports a reason on failure rather than failing silently');

/* A github_url pointed somewhere else has no API to ask, so it must not guess. */
tg_set_opt('github_url', 'https://gitlab.example.com/foo/bar');
tg_set_opt('remote_commit_cache', '');
options_load();
ok(tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/update.php', true)
           . '; echo update_remote_commit() === null ? "null" : "value";') === 'null',
   'a non-GitHub update source returns nothing rather than a wrong answer');
tg_set_opt('github_url', '');
options_load();

section('parsing the commit response');
/* Split from the fetch precisely so it can be tested without a network: the
 * transport is a few curl options, but this is where a change in GitHub's
 * response shape would silently yield a wrong date. */
require_once TG_APP_ROOT . '/inc/update.php';
$updGood = json_encode([
    'sha' => 'a1b2c3d4e5f6',
    'commit' => [
        'committer' => ['date' => '2026-08-07T12:34:56Z'],
        'author'    => ['date' => '2026-07-01T00:00:00Z'],
    ],
]);
$updParsed = update_parse_commit($updGood);
ok(is_array($updParsed), 'a well-formed response parses');
ok(($updParsed['date'] ?? '') === '2026-08-07 12:34:56', 'taking the COMMITTER date');
/* Not the author date: a commit can be authored weeks before it lands on the
 * branch, and what matters is when the code this install would pull appeared. */
ok(($updParsed['date'] ?? '') !== '2026-07-01 00:00:00', 'rather than the author date');
ok(($updParsed['sha'] ?? '') === 'a1b2c3d', 'and shortening the hash');

/* The failure shapes GitHub actually returns. */
ok(update_parse_commit('not json at all') === null, 'a non-JSON body yields nothing');
ok(update_parse_commit(json_encode(['message' => 'API rate limit exceeded'])) === null,
   'and so does a rate-limit response, rather than a bogus date');
ok(update_parse_commit(json_encode(['sha' => 'x', 'commit' => []])) === null,
   'as does a commit with no date at all');
/* Author-only is a real shape for some responses, and is better than nothing. */
$updAuthorOnly = update_parse_commit(json_encode([
    'sha' => 'ffff111', 'commit' => ['author' => ['date' => '2026-05-05T08:00:00Z']],
]));
ok(($updAuthorOnly['date'] ?? '') === '2026-05-05 08:00:00', 'author date is used when there is no committer date');

section('a failed lookup backs off instead of hammering');
/* WHY THIS EXISTS: a live site reported "HTTP 403", which is GitHub's hourly
 * limit — 60 requests per IP unauthenticated, and on shared hosting that IP is
 * shared with every other site on the box. The first implementation cached only
 * SUCCESSES, so a rate-limited host re-requested on every single render of this
 * tab, kept the limit pinned, and could never climb back under it. */
tg_set_opt('remote_commit_cache', '');
options_load();
$updWhy1 = '';
$updFirst = update_remote_commit($updWhy1);
ok($updWhy1 !== '', 'a failure reports a reason');
$updCacheAfterFail = json_decode((string)opt('remote_commit_cache'), true);
ok(is_array($updCacheAfterFail) && !empty($updCacheAfterFail['failed_at']),
   'and the failure itself is recorded, so the next visit does not re-request');
ok(is_array($updCacheAfterFail) && ($updCacheAfterFail['why'] ?? '') === $updWhy1,
   'along with why, so the tab can keep saying it while backed off');

/* A previous success must survive the failure: a transient outage should show
 * the last known date rather than replacing it with nothing. */
opt_set('remote_commit_cache', json_encode([
    'date' => '2026-08-01 09:00:00', 'sha' => 'abc1234', 'fetched_at' => time() - 7200,
]));
options_load();
$updWhy2 = '';
$updStale = update_remote_commit($updWhy2);
ok(is_array($updStale) && $updStale['date'] === '2026-08-01 09:00:00',
   'an expired success is still returned when the refresh fails');
ok(strpos((string)opt('remote_commit_cache'), '2026-08-01') !== false,
   'and is not thrown away by the failure note');

section('the Atom feed is the fallback when the API is rate-limited');
/* github.com serves a commit feed that is NOT subject to the API's hourly
 * limit, and it lives on the host the updater already downloads releases from
 * — so a host that can update at all can almost certainly read it. */
$updSrc2 = file_get_contents(TG_APP_ROOT . '/inc/update.php');
ok(strpos($updSrc2, '.atom') !== false, 'the feed is tried as a second source');
ok(strpos($updSrc2, 'update_parse_commit_atom') !== false, 'with its own parser');
$updApiAt  = strpos($updSrc2, 'api.github.com/repos/');
$updAtomAt = strpos($updSrc2, "'https://github.com/' . \$owner");
ok($updApiAt !== false && $updAtomAt !== false && $updApiAt < $updAtomAt,
   'the API is tried FIRST, since it gives the committer date and a clean sha');

$updFeed = '<?xml version="1.0" encoding="UTF-8"?>'
    . '<feed xmlns="http://www.w3.org/2005/Atom"><title>Recent Commits</title>'
    . '<entry><id>tag:github.com,2008:Grit::Commit/9f8e7d6c5b4a3f2e1d0c</id>'
    . '<updated>2026-08-08T22:15:30Z</updated><title>Fix</title></entry>'
    . '<entry><id>tag:github.com,2008:Grit::Commit/1111111111</id>'
    . '<updated>2026-08-01T10:00:00Z</updated></entry></feed>';
$updAtom = update_parse_commit_atom($updFeed);
ok(is_array($updAtom), 'a well-formed feed parses');
ok(($updAtom['date'] ?? '') === '2026-08-08 22:15:30', 'taking the NEWEST entry, which the feed lists first');
ok(($updAtom['sha'] ?? '') === '9f8e7d6', 'and pulling the sha out of the entry id');

ok(update_parse_commit_atom('not xml at all') === null, 'a non-XML body yields nothing');
/* An empty <feed> casts to false while having parsed perfectly — the same
 * SimpleXML trap the legacy XML importer hit, so it is checked explicitly. */
ok(update_parse_commit_atom('<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"></feed>') === null,
   'and a feed with no entries does too, rather than tripping over SimpleXML');

section('a rate limit is named as such');
/* "HTTP 403" sends an admin hunting for a permissions problem that is not
 * there; the hourly limit clears on its own. */
ok(strpos($updSrc2, 'GitHub rate limit') !== false, 'a 403 mentioning a rate limit says so plainly');

section('running the updater redirects, rather than rendering in the same request');
/* A LIVE SITE CRASHED because inc/template.php gained custom_css_block(),
 * called from every page's header.php in the SAME release. The very first
 * page render after clicking Update — the results page itself — called a
 * function that, in THIS process, had never been defined: PHP had already
 * require_once'd the OLD inc/template.php during bootstrap, at the top of the
 * very request that was about to overwrite it on disk. Overwriting a file
 * cannot retroactively add a symbol to a process that already required it;
 * only a fresh process (a fresh request) is guaranteed to see the new code.
 * opcache_reset() does not help here — it resets the compile cache for OTHER
 * requests, not the symbol table this one already built.
 *
 * The exercise below runs the REAL controller end to end. The updater will
 * fail in this test environment (no outbound network) — that does not matter:
 * what is being proven is that a run POST never renders inline, regardless of
 * outcome, and that the result lines still reach the admin afterward. */
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('updrun@t.pl','x','UpdRun',1)");
$updRunAdmin = (int)db()->lastInsertId();
$updSid = 'updrunsession';

$updRunBody = tg_page($updRunAdmin, 'admin.php', ['tab' => 'update'], ['run' => '1'], $updSid);
ok($updRunBody === '', 'a run POST renders nothing inline — the redirect body is empty');

$updAfterRun = tg_get($updRunAdmin, 'admin.php', ['tab' => 'update'], $updSid);
ok(strpos($updAfterRun, 'update-log') !== false,
   'the FOLLOWING request — a fresh one — shows the result lines');
ok(strlen($updAfterRun) > 0 && strpos($updAfterRun, 'Fatal error') === false,
   'and does so without a fatal error, which is the whole point');

/* One-shot: a second load of the same tab must not keep repeating the result
 * of a run from earlier in the session. */
$updSecondLoad = tg_get($updRunAdmin, 'admin.php', ['tab' => 'update'], $updSid);
ok(strpos($updSecondLoad, 'update-log') === false,
   'reloading the tab again does not show the same result a second time');

/* The mechanism, not just the outcome: results travel through the session. */
$updCtrlSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/update.php');
ok(strpos($updCtrlSrc, "redirect('admin.php?tab=update')") !== false,
   'the controller redirects back to the same tab after a run');
ok(strpos($updCtrlSrc, "\$_SESSION['update_run_results']") !== false,
   'carrying the results through the session, which a GET cannot otherwise do');

/* The 'check' action is deliberately NOT redirected: it only reads from
 * GitHub and writes a plain option value, never a .php file the process might
 * already have required, so the hazard above does not apply to it. */
$updCheckAt = strpos($updCtrlSrc, "!empty(\$_POST['check'])");
$updRunRedirectAt = strpos($updCtrlSrc, "redirect('admin.php?tab=update')");
ok($updCheckAt !== false && $updRunRedirectAt !== false && $updCheckAt > $updRunRedirectAt,
   'only the run branch redirects; check still answers in the same request');

section('a missing curl extension degrades a page, not crashes the site');
/* update_remote_commit() already guarded curl_init() (see above); the download
 * step had the identical call with no guard at all, which is what let this
 * environment's missing curl extension surface as a FATAL rather than a
 * result line while writing the test above. Same fix, same reasoning, applied
 * to the other unguarded call. */
$updLibSrc = file_get_contents(TG_APP_ROOT . '/inc/update.php');
ok(preg_match("/function update_download\([^)]*\)\s*\{\s*(?:\/\/[^\n]*\n\s*)*if \(!function_exists\('curl_init'\)\)/", $updLibSrc) === 1,
   'update_download() also refuses gracefully when curl is unavailable');

section('the header.php call site degrades rather than fatals');
/* Defence in depth for what the redirect above cannot reach: a host whose
 * OPcache does not share memory across workers, where a SIBLING worker can
 * keep serving a stale compile of this file for a moment after another
 * worker's request updated it. header.php runs on every page, so this is the
 * one call site in the app where "just make sure it can't happen" earns a
 * function_exists() guard rather than trusting the process is current. */
$updHeaderSrc = file_get_contents(TG_APP_ROOT . '/templates/light/header.php');
ok(strpos($updHeaderSrc, "function_exists('custom_css_block')") !== false,
   'header.php checks the function exists before calling it');
tg_set_opt('custom_css', 'body{color:red}');
tg_set_opt('default_template', 'light');
options_load();
ok(strpos(tg_get(0, 'index.php', []), 'body{color:red}') !== false,
   'and the feature still works normally when the function is, as usual, defined');

section('the check button actually checks, even with a fresh success cached');
/* THE REPORTED BUG: an admin pressed "check for the newest version" and got
 * back the SAME date and the SAME "checked at" time as thirty minutes
 * earlier — because the button pressed allowFetch=true straight into the
 * same 1-hour freshness window meant for the PASSIVE render path, and that
 * window's early return sat before the allowFetch check even ran. Pressing
 * the button was therefore a complete no-op whenever a success already
 * existed within the last hour: it returned the old cached answer, old
 * fetched_at included, so the tab looked like it had just checked when
 * nothing had been requested at all.
 *
 * A stale success from 30 minutes ago — deliberately OUTSIDE the old 60-second
 * dedupe window this fix introduces, so this exercises the real fetch path,
 * not the double-click guard. */
tg_set_opt('remote_commit_cache', json_encode([
    'date' => '2026-08-09 01:09:00', 'sha' => '58bd641', 'fetched_at' => time() - 1800,
]));
options_load();

$updCheckWhy1 = '';
$updBeforeCheckAt = time();
update_remote_commit($updCheckWhy1, true);
options_load();
$updCacheAfterCheck = json_decode((string)opt('remote_commit_cache'), true);
/* The attempt itself is what matters here, not whether it succeeds — this
 * container has no curl, so it fails, exactly like a passive render would
 * report. What must NOT happen is silence: a fresh attempt time either way. */
ok(is_array($updCacheAfterCheck) && !empty($updCacheAfterCheck['failed_at']),
   'pressing check with a 30-minute-old success still attempts a fresh check');
ok(is_array($updCacheAfterCheck) && (int)$updCacheAfterCheck['failed_at'] >= $updBeforeCheckAt,
   'recording a NEW attempt time, not repeating the old one');
/* The stale, still-useful answer survives the failed refresh. */
ok(is_array($updCacheAfterCheck) && ($updCacheAfterCheck['date'] ?? '') === '2026-08-09 01:09:00',
   'while the last known good date is preserved rather than discarded');

section('but a literal double-click within the dedupe window does not double-fetch');
$updCacheBeforeDupe = json_decode((string)opt('remote_commit_cache'), true);
$updWhy2 = '';
update_remote_commit($updWhy2, true);
options_load();
$updCacheAfterDupe = json_decode((string)opt('remote_commit_cache'), true);
ok(($updCacheAfterDupe['failed_at'] ?? null) === ($updCacheBeforeDupe['failed_at'] ?? null),
   'a second press moments later reuses the just-made attempt rather than firing another');

section('the passive render path is unaffected — it never re-checks regardless of age');
tg_set_opt('remote_commit_cache', json_encode([
    'date' => '2026-08-09 01:09:00', 'sha' => '58bd641', 'fetched_at' => time() - 1800,
]));
options_load();
$updPassiveBefore = (string)opt('remote_commit_cache');
$updWhy3 = '';
$updPassive = update_remote_commit($updWhy3, false);
ok((string)opt('remote_commit_cache') === $updPassiveBefore,
   'a plain GET still makes no network attempt at all, however old the cache');
ok(($updPassive['date'] ?? '') === '2026-08-09 01:09:00', 'and shows the stored answer unchanged');

section('the fix visible end to end, through the real admin controller');
tg_set_opt('remote_commit_cache', json_encode([
    'date' => '2026-08-09 01:09:00', 'sha' => '58bd641', 'fetched_at' => time() - 1800,
]));
options_load();
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('updchk@t.pl','x','UpdChk',1)");
$updChkAdmin = (int)db()->lastInsertId();

$updGetTab = tg_get($updChkAdmin, 'admin.php', ['tab' => 'update']);
preg_match('/checked ([^)<]+)\)/', $updGetTab, $updM1);
$updCheckedAtBefore = trim($updM1[1] ?? '');
ok($updCheckedAtBefore !== '', 'the tab shows when it was last checked');

sleep(1);   // so a fresh attempt's timestamp is textually distinguishable
$updAfterPress = tg_page($updChkAdmin, 'admin.php', ['tab' => 'update'], ['check' => '1']);
preg_match('/checked ([^)<]+)\)/', $updAfterPress, $updM2);
$updCheckedAtAfter = trim($updM2[1] ?? '');
ok($updCheckedAtAfter !== '', 'and after pressing the button, still shows a checked-at time');
ok($updCheckedAtAfter !== $updCheckedAtBefore,
   'which has moved forward — the reported bug was this staying frozen at the old value');

tg_result();
