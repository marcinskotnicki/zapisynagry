<?php
/* Captcha: math fallback, reCAPTCHA v2 (checkbox) vs v3 (invisible/score),
 * the admin options that select between them, and their validation. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/captcha.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();

/* Render captcha_html() in a fresh process (options + session cache per request). */
function cap_html($uid = 0) {
    return tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/captcha.php', true) . ';'
        . 'echo captcha_html();', $uid);
}
/* Read a captcha helper's value in a fresh process. */
function cap_eval($expr, $uid = 0) {
    return tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/captcha.php', true) . ';echo ' . $expr . ';', $uid);
}

section('off by default');
ok(cap_html() === '', 'use_captcha off -> no markup');
ok(cap_eval('captcha_verify() ? "1" : "0"') === '1', 'use_captcha off -> verify passes');

section('math fallback (no keys)');
tg_set_opt('use_captcha', 1);
$h = cap_html();
ok(strpos($h, 'name="captcha"') !== false, 'math: text input rendered');
ok(strpos($h, 'recaptcha') === false, 'math: no Google script');

section('v2 checkbox markup');
tg_set_opt('captcha_site_key', 'SITEKEY123');
tg_set_opt('captcha_secret_key', 'SECRET456');
tg_set_opt('captcha_version', 'v2');
$h = cap_html();
ok(strpos($h, 'class="g-recaptcha"') !== false, 'v2: checkbox container rendered');
ok(strpos($h, 'data-sitekey="SITEKEY123"') !== false, 'v2: site key embedded');
ok(strpos($h, 'api.js"') !== false && strpos($h, 'render=') === false, 'v2: plain api.js (no ?render=)');
ok(strpos($h, 'recaptcha-v3-token') === false, 'v2: no v3 hidden field');

section('v3 invisible markup');
tg_set_opt('captcha_version', 'v3');
$h = cap_html();
ok(strpos($h, 'api.js?render=SITEKEY123') !== false, 'v3: api.js loaded with ?render=<key>');
ok(strpos($h, 'class="recaptcha-v3-token"') !== false, 'v3: hidden token field rendered');
ok(strpos($h, 'name="g-recaptcha-response"') !== false, 'v3: reuses the v2 POST field name');
ok(strpos($h, 'class="g-recaptcha"') === false, 'v3: no visible checkbox widget');
ok(strpos($h, 'data-action=') !== false, 'v3: action attribute present for the JS');

section('version helper is fail-safe');
tg_set_opt('captcha_version', 'v3');
ok(cap_eval('captcha_version()') === 'v3', 'v3 selected');
tg_set_opt('captcha_version', 'v2');
ok(cap_eval('captcha_version()') === 'v2', 'v2 selected');
tg_set_opt('captcha_version', 'nonsense');
ok(cap_eval('captcha_version()') === 'v2', 'unknown value falls back to v2 (visible challenge)');
tg_set_opt('captcha_version', 'v2');

section('v3 threshold helper');
tg_set_opt('captcha_v3_threshold', '0.7');
ok(cap_eval('captcha_v3_threshold()') === '0.7', 'reads the configured threshold');
tg_set_opt('captcha_v3_threshold', '0');
ok(cap_eval('captcha_v3_threshold()') === '0.5', 'zero falls back to 0.5');
tg_set_opt('captcha_v3_threshold', '5');
ok(cap_eval('captcha_v3_threshold()') === '0.5', 'out-of-range falls back to 0.5');
tg_set_opt('captcha_v3_threshold', 'abc');
ok(cap_eval('captcha_v3_threshold()') === '0.5', 'garbage falls back to 0.5');
tg_set_opt('captcha_v3_threshold', '0.5');

section('missing token fails without calling Google');
tg_set_opt('captcha_version', 'v3');
ok(cap_eval('captcha_verify() ? "1" : "0"') === '0', 'empty g-recaptcha-response -> reject');
tg_set_opt('captcha_version', 'v2');
ok(cap_eval('captcha_verify() ? "1" : "0"') === '0', 'v2 with no token -> reject');

section('math verify round-trip');
tg_set_opt('captcha_site_key', '');
tg_set_opt('captcha_secret_key', '');
$out = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/captcha.php', true) . ';'
    . 'captcha_html();'                     // seeds the expected sum
    . '$_POST["captcha"] = (string)$_SESSION["captcha_sum"];'
    . 'echo captcha_verify() ? "1" : "0";');
ok($out === '1', 'correct sum accepted');
$out = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/captcha.php', true) . ';'
    . 'captcha_html();'
    . '$_POST["captcha"] = (string)($_SESSION["captcha_sum"] + 1);'
    . 'echo captcha_verify() ? "1" : "0";');
ok($out === '0', 'wrong sum rejected');

section('options controller validation');
tg_controller('inc/admin/options.php', $adminId,
    ['venue_name'=>'V','captcha_version'=>'v3','captcha_v3_threshold'=>'0.8']);
ok(db_val("SELECT value FROM options WHERE key='captcha_version'") === 'v3', 'saves v3');
ok(db_val("SELECT value FROM options WHERE key='captcha_v3_threshold'") === '0.8', 'saves the threshold');
tg_controller('inc/admin/options.php', $adminId, ['venue_name'=>'V','captcha_version'=>'v9']);
ok(db_val("SELECT value FROM options WHERE key='captcha_version'") === 'v3', 'rejects an unknown version');
tg_controller('inc/admin/options.php', $adminId,
    ['venue_name'=>'V','captcha_version'=>'v2','captcha_v3_threshold'=>'99']);
ok(db_val("SELECT value FROM options WHERE key='captcha_v3_threshold'") === '0.5', 'clamps a silly threshold to 0.5');
tg_controller('inc/admin/options.php', $adminId,
    ['venue_name'=>'V','captcha_version'=>'v2','captcha_v3_threshold'=>'0,6']);
ok(db_val("SELECT value FROM options WHERE key='captcha_v3_threshold'") === '0.6', 'accepts a comma decimal');

section('admin tab renders the new controls');
$h = tg_get($adminId, 'admin.php', ['tab'=>'options']);
ok(strpos($h, 'name="captcha_version"') !== false, 'options tab: version select present');
ok(strpos($h, 'name="captcha_v3_threshold"') !== false, 'options tab: threshold field present');

section('logged-in users skip the captcha');
tg_set_opt('use_captcha', 1);
tg_set_opt('captcha_site_key', '');
tg_set_opt('captcha_secret_key', '');
// Guest still gets the math captcha...
ok(cap_html(0) !== '', 'guest: captcha rendered');
ok(cap_eval('captcha_required() ? "1" : "0"', 0) === '1', 'guest: captcha required');
// ...but a logged-in user sees nothing and passes verification.
ok(cap_html($adminId) === '', 'logged in: no captcha markup');
ok(cap_eval('captcha_required() ? "1" : "0"', $adminId) === '0', 'logged in: not required');
ok(cap_eval('captcha_verify() ? "1" : "0"', $adminId) === '1', 'logged in: verify passes with no token');
// Same with reCAPTCHA configured (v2 and v3).
tg_set_opt('captcha_site_key', 'SITEKEY123');
tg_set_opt('captcha_secret_key', 'SECRET456');
tg_set_opt('captcha_version', 'v2');
ok(cap_html($adminId) === '', 'logged in + v2 keys: still no widget');
ok(cap_eval('captcha_verify() ? "1" : "0"', $adminId) === '1', 'logged in + v2: verify passes');
tg_set_opt('captcha_version', 'v3');
ok(cap_html($adminId) === '', 'logged in + v3 keys: no token field');
ok(cap_eval('captcha_verify() ? "1" : "0"', $adminId) === '1', 'logged in + v3: verify passes');
// Guests are unaffected by the exemption.
ok(strpos(cap_html(0), 'recaptcha-v3-token') !== false, 'guest + v3: token field still rendered');
tg_set_opt('captcha_version', 'v2');
tg_set_opt('captcha_site_key', '');
tg_set_opt('captcha_secret_key', '');

section('page level: registration is still protected');
tg_set_opt('use_captcha', 1);
/* Set explicitly, like use_captcha above: WHERE the captcha appears is a
 * per-place toggle now, and earlier sections here post the options form with
 * only a field or two in it — an absent checkbox reads as off, so those saves
 * switch every place off as a side effect. The real form posts them all. */
tg_set_opt('captcha_on_register', 1);
tg_set_opt('registration_mode', 'registration');
// Nobody is logged in while registering, so the exemption must not apply here.
$h = tg_get(0, 'register.php', []);
ok(strpos($h, 'name="captcha"') !== false, 'register.php (guest): captcha rendered');

section('the captcha appears where the club asks, not everywhere');
/* One switch used to mean everywhere, which forced a club wanting a captcha on
 * registration to put one in front of signing up for a game too — the action
 * people take most often, and where friction costs the most. */
ok(captcha_contexts() === ['register', 'add_game', 'signup', 'message', 'comment', 'mailing', 'verify', 'restore'],
   'every place is listed in one place');

$cxFresh = new PDO('sqlite::memory:');
$cxFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
foreach (captcha_contexts() as $cxC) {
    /* 'verify' is the exception, deliberately: it guards the step BEFORE a
     * verification code is emailed, which already sits behind a deliberate
     * click, CSRF and the timing check. Most clubs will never need it — it is
     * there for a site being walked by something that ignores robots.txt. */
    /* 'restore' defaults ON like the rest: bringing a game back is a write by
     * a stranger, the same shape as adding one. Only 'verify' is off, because
     * it guards a step already behind a deliberate click and a timing check. */
    $cxWant = $cxC === 'verify' ? '0' : '1';
    ok($cxFresh->query("SELECT value FROM options WHERE key='captcha_on_$cxC'")->fetchColumn() === $cxWant,
       $cxC === 'verify' ? 'verify is off by default' : "$cxC is protected by default");
}

tg_set_opt('use_captcha', 1);
foreach (captcha_contexts() as $cxC) tg_set_opt('captcha_on_' . $cxC, 1);
options_load();
ok(cap_eval("captcha_required('signup') ? '1' : '0'") === '1', 'a place left on asks for one');
tg_set_opt('captcha_on_signup', 0);
options_load();
ok(cap_eval("captcha_required('signup') ? '1' : '0'") === '0', 'a place switched off does not');
/* And switching one off must not touch the others. */
ok(cap_eval("captcha_required('register') ? '1' : '0'") === '1', 'without affecting the rest');
tg_set_opt('captcha_on_signup', 1);
options_load();

/* The master switch still wins over all of them. */
tg_set_opt('use_captcha', 0);
options_load();
ok(cap_eval("captcha_required('register') ? '1' : '0'") === '0', 'the master switch still turns everything off');
tg_set_opt('use_captcha', 1);
options_load();

/* A place with NO option row counts as ON: opt() returns '' for a missing key,
 * and reading that as "off" would leave a newly added form quietly
 * unprotected on an install that had not been reseeded. Only '0' switches one
 * off, and the failure direction matters more than the tidiness. */
ok(cap_eval("captcha_required('some_future_form') ? '1' : '0'") === '1',
   'an unseeded place is protected rather than silently open');

section('every rendered field has a matching check');
/* A field rendered where nothing verifies it is decoration; a check with no
 * field refuses every real visitor. These must be scoped to the same place. */
foreach ([['register.php', 'register'], ['add_game.php', 'add_game'],
          ['message.php', 'message'], ['subscribe.php', 'mailing'],
          ['sign_up.php', 'signup'], ['vote.php', 'signup'],
          ['add_comment.php', 'comment']] as $cxPair) {
    list($cxFile, $cxCtx) = $cxPair;
    $cxSrc = file_get_contents(TG_APP_ROOT . '/' . $cxFile);
    ok(strpos($cxSrc, "captcha_verify('" . $cxCtx . "')") !== false,
       "$cxFile verifies for '$cxCtx'");
}
/* Nothing may verify or render without saying where: an unscoped call would
 * ignore the club's choice and behave like the old single switch. */
$cxUnscoped = [];
foreach (glob(TG_APP_ROOT . '/*.php') as $cxF) {
    /* Comments stripped first: several of these files EXPLAIN the rule in
     * prose and name the bare calls while doing so, which a plain search reads
     * as the violation itself. (It did — delete_game.php was reported for a
     * comment describing which helpers it loads.) */
    $cxS = '';
    foreach (token_get_all((string)file_get_contents($cxF)) as $cxTok) {
        if (is_array($cxTok)) {
            if ($cxTok[0] === T_COMMENT || $cxTok[0] === T_DOC_COMMENT) continue;
            $cxS .= $cxTok[1];
        } else {
            $cxS .= $cxTok;
        }
    }
    if (preg_match('~captcha_(?:verify|html|required)\(\s*\)~', $cxS)) $cxUnscoped[] = basename($cxF);
}
ok($cxUnscoped === [], 'no page calls the captcha without naming a place ('
   . implode(', ', $cxUnscoped) . ')');

tg_result();
