<?php
/* =============================================================================
 *  tests/harness.php — shared plumbing for the integration test suites.
 * -----------------------------------------------------------------------------
 *  These tests exercise the app end-to-end against a THROWAWAY SQLite database,
 *  driving real page scripts (index.php, add_game.php, ...) in isolated child
 *  processes so each request gets a clean bootstrap — the same way a browser
 *  request would. There's no framework dependency; run a suite with:
 *
 *      php tests/test_<name>.php
 *
 *  or run them all with tests/run.php.
 *
 *  WHAT THIS FILE PROVIDES (after tg_setup()):
 *    - a fresh DB built from database.sql at a temp path, wired via config
 *    - db()/db_run()/db_val()/opt()/... (the app's own helpers, loaded once)
 *    - ok($cond, $label)                  assertion + running tally
 *    - tg_page($uid, $script, $get, $post)   POST a page as user $uid (0=guest)
 *    - tg_get($uid, $script, $get)           GET-render a page as user $uid
 *    - tg_result()                        print the tally, exit non-zero on fail
 *    - tg_set_opt($key, $val)             convenience option write
 *
 *  ISOLATION NOTES:
 *    - Child processes get a UNIQUE session id per call (run nonce + counter),
 *      and start from an empty $_SESSION, so a guest render can never inherit a
 *      previous user. This matters because the app caches current_user()/opt()
 *      per request — only a fresh process gives a clean read.
 *    - Assertion output goes to STDOUT via fwrite (not echo) so it interleaves
 *      predictably with child-process chatter on STDERR.
 * ============================================================================= */

error_reporting(E_ALL);

/* ---- Locate the app root (parent of tests/) and a writable temp area ------ */
define('TG_APP_ROOT', dirname(__DIR__));
define('TG_TMP', sys_get_temp_dir() . '/zg_tests_' . getmypid());

$GLOBALS['tg_pass']  = 0;
$GLOBALS['tg_fail']  = 0;
$GLOBALS['tg_nonce'] = bin2hex(random_bytes(6));   // unique per run -> unique session ids
$GLOBALS['tg_seq']   = 0;

/**
 * Build a throwaway app instance: a temp copy of config pointing at a fresh DB
 * created from database.sql, then load the app's bootstrap in THIS process so
 * the suite can use db_run()/opt()/etc. directly for fixtures and assertions.
 * Child-process page renders get their own bootstrap via tg_page()/tg_get().
 */
function tg_setup() {
    @mkdir(TG_TMP, 0777, true);
    @mkdir(TG_TMP . '/data', 0777, true);

    // bootstrap.php includes config.php relative to the app root, so the test
    // config must live THERE. Refuse to clobber a real deployment's config.
    $appConfig = TG_APP_ROOT . '/config.php';
    if (file_exists($appConfig)) {
        fwrite(STDERR, "REFUSING to run: a real config.php exists at $appConfig.\n"
             . "Tests write their own config; move/remove the real one first.\n");
        exit(2);
    }
    $configBody = "<?php\n"
        . "define('DB_PATH', " . var_export(TG_TMP . '/data/database.sqlite', true) . ");\n"
        /* THESE COORDINATES MUST NOT RESOLVE TO A REAL REPOSITORY.
         *
         * They used to be 'x'/'x' as obvious placeholders — but github.com/x/x
         * is a real repo (user "x" exists), so on a machine with BOTH curl and
         * zip available, the updater tests stopped short-circuiting and did a
         * REAL download of it, then extracted it over the application root.
         * That silently replaced this project's README.md with a stranger's and
         * left _update_*.zip / _update_tmp_* debris in the working tree; it was
         * only noticed later, in a commit diff.
         *
         * A name that cannot exist makes the fetch fail closed, which is the
         * path these tests actually mean to exercise. Do not "tidy" this back
         * into something short and plausible. */
        . "define('GITHUB_USER', 'zapisynagry-tests-invalid');\n"
        . "define('GITHUB_REPO', 'no-such-repo-do-not-create');\n"
        . "define('GITHUB_BRANCH', 'main');\n"
        . "define('APP_SECRET', 'test-secret');\n";
    file_put_contents($appConfig, $configBody);
    $GLOBALS['tg_wrote_config'] = $appConfig;   // teardown removes it

    // Fresh DB from the current schema.
    $pdo = new PDO('sqlite:' . TG_TMP . '/data/database.sqlite');
    $pdo->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
    // The anti-bot minimum-fill-time check (inc/antibot.php) ships ON by
    // default (2s / 1s), unlike every other option here which defaults off or
    // neutral. Left alone, every OTHER suite's POST helpers would start
    // failing the moment that feature shipped, since none of them send the
    // af_ts field. Zeroed here so the whole harness is timing-independent by
    // default; test_antibot.php explicitly turns both back on for its own
    // fixtures, which is the one place that should actually exercise this.
    $pdo->exec("UPDATE options SET value = '0' WHERE key IN ('antibot_delay_form', 'antibot_delay_click')");
    /* A BGG API code, for the same reason as the line above: without one the
     * app now hides every BGG route — buttons, add-from-BGG, sync, relink —
     * because a site that cannot reach BGG should not offer to. Every suite
     * written before that shipped assumes the BGG UI is present, so a blank
     * code here would fail dozens of assertions that are still describing
     * correct behaviour.
     *
     * The value is nonsense on purpose: nothing here can reach the network, so
     * this only decides whether the ROUTES are offered, never whether a lookup
     * succeeds. test_bgg_optional.php clears it to exercise the other side. */
    $pdo->exec("UPDATE options SET value = 'test-bgg-code' WHERE key = 'bgg_api_code'");
    $pdo = null;

    // Load the app in-process so the suite can use db_run()/opt()/etc.
    require TG_APP_ROOT . '/inc/bootstrap.php';
}

/** Remove the temp instance and the config.php we wrote into the app root. */
function tg_teardown() {
    if (!empty($GLOBALS['tg_wrote_config']) && is_file($GLOBALS['tg_wrote_config'])) {
        @unlink($GLOBALS['tg_wrote_config']);
        $GLOBALS['tg_wrote_config'] = null;
    }
    tg_check_app_root_clean();
    $dir = TG_TMP;
    if (!is_dir($dir)) return;
    rmdir_r($dir);
}

/**
 * TRIPWIRE: did anything write the updater's working files into the SOURCE
 * TREE during this run?
 *
 * Tests are supposed to touch only TG_TMP. The updater is the one component
 * whose whole job is to overwrite the application in place, and it takes its
 * root from the running app — so if it ever actually runs here, it unpacks a
 * download over these very files. That is not hypothetical: it happened, with
 * placeholder repo coordinates that turned out to name a real repository, and
 * it went unnoticed until the damage showed up in a commit diff.
 *
 * The coordinates are unreachable now, so this should never fire. It exists
 * because the failure is silent, destructive and easy to reintroduce — and a
 * loud complaint on stderr costs nothing when everything is fine. The debris is
 * removed as well as reported: leaving it would mean the next run inherits it.
 */
function tg_check_app_root_clean() {
    $junk = glob(TG_APP_ROOT . '/_update_*') ?: [];
    if (!$junk) return;
    fwrite(STDERR, "\n*** THE UPDATER RAN AGAINST THE SOURCE TREE ***\n"
         . "Files were unpacked into " . TG_APP_ROOT . ", which can overwrite\n"
         . "tracked files (this once replaced README.md with another project's).\n"
         . "Check `git status` before committing. Debris removed:\n");
    foreach ($junk as $j) {
        fwrite(STDERR, "  - " . basename($j) . "\n");
        is_dir($j) ? rmdir_r($j) : @unlink($j);
    }
}
function rmdir_r($dir) {
    foreach (glob($dir . '/*') ?: [] as $p) { is_dir($p) ? rmdir_r($p) : @unlink($p); }
    @rmdir($dir);
}

/** Assertion: record pass/fail and print a line. */
function ok($cond, $label) {
    if ($cond) { $GLOBALS['tg_pass']++; fwrite(STDOUT, "  ok  $label\n"); }
    else       { $GLOBALS['tg_fail']++; fwrite(STDOUT, "FAIL  $label\n"); }
}

/**
 * Fail the run on a PHP fatal inside a child process, wherever it happened.
 *
 * WHY THIS EXISTS: a fatal part-way through a render still returns everything
 * echoed BEFORE it. A test asserting on an early substring therefore passes on
 * the output of a page that is actually dying — which is exactly how a missing
 * `require inc/captcha.php` reached production: the mailing box's markup was
 * already flushed by the time captcha_required() blew up near the end of the
 * template. Any assertion made against such output is meaningless, so the error
 * is raised as its own failure rather than left to chance.
 *
 * @param string $out   Captured child output (stdout+stderr).
 * @param string $what  Human label for the failure message.
 * @return string       $out unchanged, so callers can wrap their return.
 */
function tg_guard($out, $what) {
    $out = (string)$out;
    if (preg_match('/(?:PHP )?(?:Fatal error|Parse error|Uncaught [A-Za-z]*(?:Error|Exception))/',
                   $out, $m, PREG_OFFSET_CAPTURE)) {
        $line = trim(strtok(substr($out, $m[0][1]), "\n"));
        ok(false, "PHP error in $what -> " . substr($line, 0, 170));
    }
    return $out;
}

/** Section header in the output. */
function section($title) { fwrite(STDOUT, "== $title ==\n"); }

/** Convenience option write. */
function tg_set_opt($key, $val) { db_run('UPDATE options SET value = ? WHERE key = ?', [(string)$val, $key]); }

/**
 * Render a page script in a fresh child process.
 * @param string $method 'GET' or 'POST'
 * @param int    $uid    user id to log in as (0 = guest)
 * @param string $script e.g. 'index.php' or 'admin.php'
 * @param array  $get    $_GET payload
 * @param array  $post   $_POST payload (csrf is added automatically for POST)
 * @return string        captured page output (stdout+stderr)
 */
function tg_render($method, $uid, $script, array $get = [], array $post = [], $sid = null, array $cookies = [], array $server = []) {
    $shared = ($sid !== null);   // explicit id -> keep prior session state
    // PHP session ids allow only [A-Za-z0-9,-]; underscores/others silently
    // break session_start(), so map anything else to '-'.
    if ($sid !== null) $sid = preg_replace('/[^A-Za-z0-9,-]/', '-', (string)$sid);
    if ($sid === null) $sid = 'tg' . $GLOBALS['tg_nonce'] . (++$GLOBALS['tg_seq']);
    $seedUser = $uid ? ' $_SESSION["user_id"]=' . (int)$uid . ';' : '';
    // For POST, mirror how the app expects csrf: we set a fixed token in the
    // session and echo it back in $_POST['csrf'].
    $csrfLine = ($method === 'POST') ? ' $_SESSION["csrf"]="tgtoken";' : '';
    $postCsrf = ($method === 'POST') ? ' $_POST["csrf"]="tgtoken";' : '';
    // Fresh call -> empty session (a guest can't inherit a prior user); a shared
    // call (explicit $sid) keeps whatever's there, for multi-step flows.
    $reset = $shared ? '' : ' $_SESSION=[];';

    $code =
        'session_id(' . var_export($sid, true) . '); session_start();' . $reset . $seedUser . $csrfLine
        . ' session_write_close(); session_id(' . var_export($sid, true) . ');'
        . ' $_SERVER["REQUEST_METHOD"]=' . var_export($method, true) . ';'
        . ' $_SERVER["SCRIPT_NAME"]="/" . ' . var_export($script, true) . ';'
        . ' $_SERVER["REQUEST_URI"]="/" . ' . var_export($script, true) . ';'
        . ' $_SERVER["REMOTE_ADDR"]="10.0.0.9";'
        // $server overrides, e.g. another REMOTE_ADDR ("the same network?").
        . ' $_SERVER=array_merge($_SERVER,' . var_export($server, true) . ');'
        . ' $_GET=' . var_export($get, true) . ';'
        . ' $_POST=' . var_export($post, true) . ';' . $postCsrf
        . ' $_COOKIE=' . var_export($cookies, true) . ';'
        . ' $_REQUEST=array_merge($_GET,$_POST);'
        . ' require ' . var_export(TG_APP_ROOT . '/' . $script, true) . ';';

    // No retry-on-empty here: a redirect (the normal result of a successful
    // POST) legitimately produces an empty body, and re-running would double
    // any side effect (e.g. insert the game twice).
    return tg_guard(shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1'), $script);
}

function tg_page($uid, $script, array $get = [], array $post = [], $sid = null) {
    return tg_render('POST', $uid, $script, $get, $post, $sid);
}
function tg_get($uid, $script, array $get = [], $sid = null, array $cookies = []) {
    return tg_render('GET', $uid, $script, $get, [], $sid, $cookies);
}

/**
 * Like tg_page() but pre-seeds extra keys into the child's session before the
 * request runs — for flows that read session state built up over prior steps
 * (e.g. the poll draft in add_poll.php). $session is a plain array merged into
 * $_SESSION alongside the user id and csrf token.
 */
function tg_page_session($uid, $script, array $get, array $post, array $session) {
    $sid = 'tg' . $GLOBALS['tg_nonce'] . (++$GLOBALS['tg_seq']);
    $seedUser = $uid ? ' $_SESSION["user_id"]=' . (int)$uid . ';' : '';
    $seedExtra = '';
    foreach ($session as $k => $v) {
        $seedExtra .= ' $_SESSION[' . var_export($k, true) . ']=' . var_export($v, true) . ';';
    }
    $code =
        'session_id(' . var_export($sid, true) . '); session_start(); $_SESSION=[];' . $seedUser
        . ' $_SESSION["csrf"]="tgtoken";' . $seedExtra
        . ' session_write_close(); session_id(' . var_export($sid, true) . ');'
        . ' $_SERVER["REQUEST_METHOD"]="POST";'
        . ' $_SERVER["SCRIPT_NAME"]="/" . ' . var_export($script, true) . ';'
        . ' $_SERVER["REQUEST_URI"]="/" . ' . var_export($script, true) . ';'
        . ' $_SERVER["REMOTE_ADDR"]="10.0.0.9";'
        . ' $_GET=' . var_export($get, true) . ';'
        . ' $_POST=' . var_export($post, true) . '; $_POST["csrf"]="tgtoken";'
        . ' $_REQUEST=array_merge($_GET,$_POST);'
        . ' require ' . var_export(TG_APP_ROOT . '/' . $script, true) . ';';
    return tg_guard(shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1'), $script);   // no retry: POST side effects
}

/**
 * Render a template (header/footer/etc.) in a fresh child process, as a given
 * user and "current page". Used by the chrome tests.
 */
function tg_tpl($tpl, $uid, $script, array $vars = []) {
    $sid = 'tg' . $GLOBALS['tg_nonce'] . (++$GLOBALS['tg_seq']);
    $seedUser = $uid ? ' $_SESSION["user_id"]=' . (int)$uid . ';' : '';
    $code =
        'session_id(' . var_export($sid, true) . '); session_start(); $_SESSION=[];' . $seedUser
        . ' session_write_close(); session_id(' . var_export($sid, true) . ');'
        . ' require ' . var_export(TG_APP_ROOT . '/inc/bootstrap.php', true) . ';'
        . ' $_SERVER["SCRIPT_NAME"]="/" . ' . var_export($script, true) . ';'
        . ' $_SERVER["REQUEST_URI"]="/" . ' . var_export($script, true) . ';'
        . ' tpl_render(' . var_export($tpl, true) . ', ' . var_export($vars, true) . ');';
    $out = (string)shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1');
    if ($out === '') $out = (string)shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1');
    tg_guard($out, $tpl . ' template');
    return $out;
}

/** Run a controller (admin tab) in a child process as an admin, return output. */
function tg_controller($ctlPath, $uid, array $post) {
    $sid = 'tg' . $GLOBALS['tg_nonce'] . (++$GLOBALS['tg_seq']);
    $code =
        'session_id(' . var_export($sid, true) . '); session_start(); $_SESSION=[]; $_SESSION["user_id"]=' . (int)$uid . ';'
        . ' session_write_close(); session_id(' . var_export($sid, true) . ');'
        . ' require ' . var_export(TG_APP_ROOT . '/inc/bootstrap.php', true) . ';'
        . ' $_SERVER["REQUEST_METHOD"]="POST"; $_POST=' . var_export($post, true) . ';'
        . ' $APP_ROOT=' . var_export(TG_APP_ROOT, true) . ';'
        . ' require ' . var_export(TG_APP_ROOT . '/' . $ctlPath, true) . ';'
        . ' echo "\n__FLASH__:" . ($flash ?? "");';
    return tg_guard(shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1'), $ctlPath);
}

/** Evaluate a tiny snippet in a fresh app process; returns trimmed output. */
function tg_eval($phpExpr, $uid = 0) {
    // bootstrap.php includes config.php itself — don't include it here too, or
    // PHP warns "Constant already defined" and pollutes the captured output.
    // Pass $uid to evaluate the snippet as a logged-in user (fresh session).
    $pre = '';
    if ($uid) {
        $sid = 'tg' . $GLOBALS['tg_nonce'] . (++$GLOBALS['tg_seq']);
        $pre = 'session_id(' . var_export($sid, true) . '); session_start(); $_SESSION=[];'
             . ' $_SESSION["user_id"]=' . (int)$uid . '; session_write_close();'
             . ' session_id(' . var_export($sid, true) . ');';
    }
    $code = $pre . ' require ' . var_export(TG_APP_ROOT . '/inc/bootstrap.php', true) . ';'
          . ' ' . $phpExpr;
    return trim(tg_guard(shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1'), 'tg_eval snippet'));
}

/** Print the tally and exit with a status suitable for CI. */
function tg_result() {
    fwrite(STDOUT, "\nRESULT: {$GLOBALS['tg_pass']} passed, {$GLOBALS['tg_fail']} failed\n");
    tg_teardown();
    exit($GLOBALS['tg_fail'] ? 1 : 0);
}

// Always clean up, even on a fatal.
register_shutdown_function('tg_teardown');
