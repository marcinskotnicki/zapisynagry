<?php
/* Fixes from the security audit.
 *
 * Grouped in one suite because they share a theme rather than a subsystem:
 * each is a small gate that was missing, and each is the kind of thing that
 * silently comes undone in a later refactor precisely because nothing visible
 * breaks when it does.
 */
require __DIR__ . '/harness.php';
require_once TG_APP_ROOT . '/inc/verify.php';
require_once TG_APP_ROOT . '/inc/update.php';
tg_setup();

tg_set_opt('default_language', 'en');
options_load();

section('the updater cannot be pointed at another host');
/* The read-only "what version is upstream" check always validated the host.
 * The function that DOWNLOADS AND OVERLAYS CODE did not — it took any http(s)
 * address. The restriction was enforced for the harmless call and skipped for
 * the destructive one. */
ok(update_is_github_url('https://github.com/user/repo') === true, 'a github address is accepted');
ok(update_is_github_url('https://www.github.com/user/repo') === true, 'with or without www');
ok(update_is_github_url('https://evil.example/user/repo') === false, 'another host is refused');
/* The classic near-miss: a hostname that merely STARTS with github.com. */
ok(update_is_github_url('https://github.com.evil.example/u/r') === false,
   'and so is a lookalike hostname');
ok(update_is_github_url('http://github.com/user/repo') === false,
   'plain http is refused too, since this path deploys code');

/* An unacceptable value falls back to the built-in repo rather than being
 * used: refusing to update beats updating from somewhere unintended. */
opt_set('github_url', 'https://evil.example/user/repo');
options_load();
ok(strpos(update_repo_url(), 'evil.example') === false,
   'a tampered github_url does not reach the download path');
ok(strpos(update_zip_url(), 'evil.example') === false, 'nor the zip URL built from it');
opt_set('github_url', '');
options_load();

section('an emailed verification code cannot be brute-forced');
/* Six digits inside a thirty-minute window, with nothing counting the misses.
 * This is the gate protecting other people's entries. */
$vcTarget = 999001;
$vcMake = function () use ($vcTarget) {
    db_run('DELETE FROM verification_codes WHERE target_id = ?', [$vcTarget]);
    db_run("INSERT INTO verification_codes (target_type, target_id, email, code, expires_at)
            VALUES ('game',?,?,?,?)",
           [$vcTarget, 'vc@t.pl', '654321', gmdate('Y-m-d H:i:s', time() + 1800)]);
};

$vcMake();
ok(verify_check_code('game', $vcTarget, 'vc@t.pl', '654321') === true, 'the right code is accepted');
ok((int)db_val('SELECT COUNT(*) FROM verification_codes WHERE target_id = ?', [$vcTarget]) === 0,
   'and consumed, so it cannot be replayed');

$vcMake();
for ($vcI = 1; $vcI < VERIFY_MAX_ATTEMPTS; $vcI++) {
    verify_check_code('game', $vcTarget, 'vc@t.pl', sprintf('%06d', $vcI));
}
ok((int)db_val('SELECT attempts FROM verification_codes WHERE target_id = ?', [$vcTarget]) === VERIFY_MAX_ATTEMPTS - 1,
   'wrong guesses are counted');
/* A few retries survive, because somebody mistyping a digit from their own
 * email must not be locked out. */
ok(verify_check_code('game', $vcTarget, 'vc@t.pl', '654321') === true,
   'and the right code still works within the allowance');

$vcMake();
for ($vcI = 1; $vcI <= VERIFY_MAX_ATTEMPTS; $vcI++) {
    verify_check_code('game', $vcTarget, 'vc@t.pl', sprintf('%06d', $vcI));
}
ok((int)db_val('SELECT COUNT(*) FROM verification_codes WHERE target_id = ?', [$vcTarget]) === 0,
   'past the limit the code is destroyed outright');
/* Destroyed rather than locked out: the owner can request a fresh one by mail,
 * which is exactly what an attacker cannot do. */
ok(verify_check_code('game', $vcTarget, 'vc@t.pl', '654321') === false,
   'so even the correct code no longer opens it');

/* Guessing against the wrong email must not burn somebody else's code. */
$vcMake();
verify_check_code('game', $vcTarget, 'someone-else@t.pl', '000001');
ok((int)db_val('SELECT attempts FROM verification_codes WHERE target_id = ?', [$vcTarget]) === 0,
   'and a guess with the wrong email cannot burn a code it does not own');

section('the public forms that send mail all have a bot gate');
/* Every public form had one except these two — and these two are the ones that
 * put an address the visitor typed into an outgoing mail path. */
foreach ([['recover.php', 'password reset request'],
          ['subscribe.php', 'mailing list signup']] as $sgPair) {
    list($sgFile, $sgWhat) = $sgPair;
    ok(strpos(file_get_contents(TG_APP_ROOT . '/' . $sgFile), "antibot_check('form')") !== false,
       "$sgWhat is gated");
}
/* The form has to carry the field, or the check refuses every real visitor. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/templates/light/recover.php'), 'antibot_field()') !== false,
   'and the reset form carries the field');
ok(strpos(file_get_contents(TG_APP_ROOT . '/templates/light/mailing_form.php'), 'antibot_field()') !== false,
   'as does the signup form');
/* subscribe.php's only previous gate was a captcha that defaults to OFF, so a
 * stock install had nothing at all. */
$sgFresh = new PDO('sqlite::memory:');
$sgFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($sgFresh->query("SELECT value FROM options WHERE key='use_captcha'")->fetchColumn() === '0',
   'fixture: the captcha really is off by default, which is why this mattered');

section('database errors are logged, not shown');
/* A PDO message names tables, columns and constraints — a free description of
 * the schema, handed to whoever provoked the error, and meaningless to the
 * visitor either way. */
foreach (['add_game.php', 'add_poll.php'] as $exFile) {
    $exSrc = file_get_contents(TG_APP_ROOT . '/' . $exFile);
    ok(strpos($exSrc, '$error = $ex->getMessage();') === false,
       "$exFile does not show the exception message");
    ok(strpos($exSrc, "log_action('error', 'save failed: ' . \$ex->getMessage())") !== false,
       "$exFile logs it instead, so the detail is not lost");
}

section('the session cookie is hardened in code');
/* The remember-me and CSRF cookies always set these flags; the session cookie
 * itself was left to php.ini, which on shared hosting frequently ships with
 * HttpOnly off — handing the session id to any script on the page. */
$scSrc = file_get_contents(TG_APP_ROOT . '/inc/auth.php');
/* Comments stripped first: the note explaining this ordering mentions
 * session_start() several lines ABOVE the call, so a plain search finds the
 * prose and measures the wrong distance — it reported the code as wrong when
 * it was right. */
$scCode = '';
foreach (token_get_all($scSrc) as $scTok) {
    if (is_array($scTok)) {
        if ($scTok[0] === T_COMMENT || $scTok[0] === T_DOC_COMMENT) continue;
        $scCode .= $scTok[1];
    } else {
        $scCode .= $scTok;
    }
}
$scPos = strpos($scCode, 'session_set_cookie_params');
ok($scPos !== false, 'the cookie parameters are set explicitly');
/* BEFORE session_start(), or they do nothing at all — the cookie is emitted by
 * that call and cannot be changed afterwards. */
ok($scPos < strpos($scCode, 'session_start()'), 'and before the session starts, where they still apply');
ok(strpos($scCode, "'httponly' => true") !== false, 'HttpOnly is on');
ok(strpos($scCode, "'samesite' => 'Lax'") !== false, 'SameSite is set');
/* Secure must be conditional: forcing it on a plain-HTTP install means the
 * browser never sends the cookie and nobody can log in. */
ok(strpos($scCode, "'secure'   => !empty(\$_SERVER['HTTPS'])") !== false,
   'and Secure follows HTTPS rather than being forced on');

section('security headers');
$hdSrc = file_get_contents(TG_APP_ROOT . '/inc/bootstrap.php');
foreach (['X-Content-Type-Options: nosniff',
          'X-Frame-Options: SAMEORIGIN',
          'Referrer-Policy: strict-origin-when-cross-origin'] as $hdName) {
    ok(strpos($hdSrc, $hdName) !== false, 'sends ' . explode(':', $hdName)[0]);
}
/* Guarded, because bootstrap also runs from CLI in tests and cron. */
ok(strpos($hdSrc, 'if (!headers_sent())') !== false, 'without warning when headers have already gone');

section('the database exposure self-test');
/* The DB sits in the web root behind an .htaccess that only Apache honours.
 * Nginx, Caddy and IIS ignore it silently, and a misconfigured deployment
 * looked exactly like a correct one. This does not fix that — only moving the
 * file does — but it makes it visible. */
ok(in_array(db_exposure_state(), ['exposed', 'blocked', 'unknown'], true),
   'the check reports one of the three states');
/* In this environment there is no reachable site, so it cannot tell. */
ok(db_exposure_state() === 'unknown', 'fixture: it cannot tell from here');
/* AND SAYS NOTHING when it cannot tell. Crying wolf at an admin who cannot
 * reproduce it is how a real warning gets ignored later. */
ok(db_exposure_is_exposed() === false, 'an uncertain answer raises no alarm');

db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('dbx@t.pl','x','DbxAdmin',1)");
$dbxAdmin = (int)db()->lastInsertId();
ok(strpos(tg_get($dbxAdmin, 'admin.php', ['tab' => 'options']), 'admin-dbwarn') === false,
   'so the admin panel stays quiet');

/* Confirmed exposure, on the other hand, is shown on every admin screen and
 * cannot be dismissed: it means every password hash on the site is fetchable. */
opt_set('db_exposure_cache', json_encode(['state' => 'exposed', 'at' => time()]));
options_load();
ok(strpos(tg_get($dbxAdmin, 'admin.php', ['tab' => 'options']), 'admin-dbwarn') !== false,
   'a confirmed exposure warns on the options screen');
ok(strpos(tg_get($dbxAdmin, 'admin.php', ['tab' => 'logs']), 'admin-dbwarn') !== false,
   'and on every other screen too');
$dbxEn = require TG_APP_ROOT . '/languages/en.php';
ok(strpos($dbxEn['admin_db_exposed'], 'Apache') !== false,
   'and the wording names the reason, since the fix is a server-config one');

/* Cached, because it is an outbound HTTP request and must not run on every
 * admin page load. */
opt_set('db_exposure_cache', '');
options_load();
db_exposure_is_exposed();
$dbxCache = json_decode((string)opt('db_exposure_cache'), true);
ok(is_array($dbxCache) && isset($dbxCache['state'], $dbxCache['at']),
   'the result is cached with a timestamp');
/* A timestamp rather than a bare flag, so a fixed install stops warning by
 * itself at the next check instead of needing anything cleared by hand. */
ok((int)$dbxCache['at'] > 0, 'so a fixed install clears itself on the next check');

section('crawlers are kept away from the controls');
/* REPORTED FROM LIVE: something was walking the site and clicking delete
 * links, and members were getting verification emails for deletions they never
 * started. Most of that traffic is not malicious — a crawler follows every
 * link it finds, and every delete, edit and vote control here IS a link. */
ok(is_file(TG_APP_ROOT . '/robots.txt'), 'robots.txt exists');
$crRobots = file_get_contents(TG_APP_ROOT . '/robots.txt');
/* Disallow the whole site: there is nothing on a club's sign-up board that
 * anybody searches for, so there is nothing to weigh against the risk. */
ok(preg_match('~^Disallow:\s*/\s*$~m', $crRobots) === 1, 'and asks crawlers to stay out entirely');
foreach (['delete_game.php', 'delete_player.php', 'vote.php', 'edit_game.php'] as $crPath) {
    ok(strpos($crRobots, $crPath) !== false, "naming $crPath for a crawler that only reads the parts it likes");
}

/* robots.txt ASKS; the meta tag tells one that fetched the page anyway, and
 * nofollow stops it walking outward from here. */
$crPage = tg_get(0, 'index.php', []);
ok(strpos($crPage, 'name="robots" content="noindex, nofollow"') !== false,
   'every page carries a noindex tag');

/* AND EVERY DESTRUCTIVE LINK IS MARKED, in every forked template — this is the
 * one that actually stops the emails, since it is the link being followed. */
/* Matched line by line rather than with one <a ...> pattern: these templates
 * embed <?= ... ?> INSIDE attributes, so a [^>]* run stops at the first '>' of
 * a PHP close tag and never reaches the rel that follows it. The first version
 * of this check reported seven correctly-marked files as unmarked. */
$crUnmarked = [];
foreach (glob(TG_APP_ROOT . '/templates/*/*.php') as $crF) {
    foreach (preg_split('~\r\n|\r|\n~', (string)file_get_contents($crF)) as $crLine) {
        if (strpos($crLine, 'href="delete_game.php') === false
         && strpos($crLine, 'href="delete_player.php') === false
         && strpos($crLine, 'href="delete_poll.php') === false
         && strpos($crLine, 'href="end_poll.php') === false
         && strpos($crLine, 'href="vote.php') === false
         && strpos($crLine, 'href="bring_back.php') === false) continue;
        if (strpos($crLine, 'rel="nofollow"') !== false) continue;
        $crUnmarked[] = basename(dirname($crF)) . '/' . basename($crF);
        break;
    }
}
ok($crUnmarked === [], 'no destructive link is left followable (' . implode(', ', $crUnmarked) . ')');

tg_result();
