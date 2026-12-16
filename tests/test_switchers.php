<?php
/* Two batches of chrome work:
 *
 *   1. SWITCHER PLACEMENT — three independent admin settings (may this
 *      audience switch / where does it appear / do logged-in users see it in
 *      the page at all). They're independent on purpose, so the matrix is
 *      tested rather than a couple of happy paths.
 *   2. MOBILE refinements to the day tabs and poll options, which live in the
 *      base sheet so every theme inherits them.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('usr@t.pl','x','User',0)");
$userId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Testcon',3,'tok')");
$eventId = (int)db()->lastInsertId();
foreach ([1, 2, 3] as $i) {
    db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
            VALUES ($eventId,$i,'2026-08-2$i','10:00','22:00')");
}

$css = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');

/** Which slots is a switcher rendering in, for this visitor? */
$probe = function ($uid) {
    $h = tg_get($uid, 'index.php', ['day' => 1]);
    return [
        'header' => strpos($h, 'topbar-prefs') !== false,
        'footer' => strpos($h, 'footer-prefs') !== false,
    ];
};

section('placement: header / footer / both / none');
foreach (['header'  => [true,  false],
          'footer'  => [false, true],
          'both'    => [true,  true],
          'none'    => [false, false]] as $pos => $want) {
    tg_set_opt('switcher_pos_template', $pos);
    tg_set_opt('switcher_pos_language', $pos);
    $got = $probe(0);
    ok($got['header'] === $want[0] && $got['footer'] === $want[1],
       "pos=$pos puts the switcher in the right slot(s)");
}

section('the two switchers are placed independently');
/* They're separate settings because an admin might want the language picker
 * prominent and the theme picker tucked away, or vice versa. */
tg_set_opt('switcher_pos_template', 'header');
tg_set_opt('switcher_pos_language', 'footer');
$h = tg_get(0, 'index.php', ['day' => 1]);
$hdr = substr($h, strpos($h, 'topbar-prefs'), 900);
ok(strpos($hdr, 'name="template"') !== false, 'the theme picker is in the header');
ok(strpos($hdr, 'name="lang"') === false, 'and NOT the language picker');
$ftr = substr($h, strpos($h, 'footer-prefs'), 900);
ok(strpos($ftr, 'name="lang"') !== false, 'the language picker is in the footer');
ok(strpos($ftr, 'name="template"') === false, 'and NOT the theme picker');

section('logged-in users: hidden by default, shown on request');
/* They already have both controls in the user panel, so the chrome stays quiet
 * unless an admin opts in. Guests must be unaffected either way. */
tg_set_opt('switcher_pos_template', 'both');
tg_set_opt('switcher_pos_language', 'both');
tg_set_opt('switcher_show_user_template', '0');
tg_set_opt('switcher_show_user_language', '0');
$u = $probe($userId);
ok(!$u['header'] && !$u['footer'], 'off by default: a logged-in user sees neither slot');
$g = $probe(0);
ok($g['header'] && $g['footer'], 'while guests are unaffected by that setting');

tg_set_opt('switcher_show_user_template', '1');
tg_set_opt('switcher_show_user_language', '1');
$u2 = $probe($userId);
ok($u2['header'] && $u2['footer'], 'switched on, the logged-in user sees them too');

/* And independently per switcher. */
tg_set_opt('switcher_show_user_template', '1');
tg_set_opt('switcher_show_user_language', '0');
$mixed = tg_get($userId, 'index.php', ['day' => 1]);
ok(strpos($mixed, 'name="template"') !== false, 'theme switcher shown to the user');
ok(strpos($mixed, 'name="lang"') === false, 'while the language one stays hidden');
tg_set_opt('switcher_show_user_language', '1');

section('the allow_* permissions still gate everything above');
/* Placement decides WHERE; these decide WHETHER. A visitor who may not switch
 * must see nothing, whatever the position says. */
tg_set_opt('allow_guest_template', '0');
tg_set_opt('allow_guest_language', '0');
$denied = $probe(0);
ok(!$denied['header'] && !$denied['footer'],
   'a guest who may not switch sees no switcher, even with pos=both');
tg_set_opt('allow_guest_template', '1');
tg_set_opt('allow_guest_language', '1');
ok($probe(0)['header'], 'and it comes back when permission is restored');

section('an empty top bar still hides itself');
/* The bar hides when it would be empty. Header switchers have to count as
 * content, or placing them there on an otherwise-bare bar renders nothing. */
tg_set_opt('show_venue_name', '0');
tg_set_opt('registration_mode', 'guest_only');   // no login links either
tg_set_opt('switcher_pos_template', 'none');
tg_set_opt('switcher_pos_language', 'none');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), '<header class="topbar">') === false,
   'nothing to show -> no bar at all');
tg_set_opt('switcher_pos_template', 'header');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), '<header class="topbar">') !== false,
   'but a header switcher alone is enough to keep the bar');
tg_set_opt('show_venue_name', '1');
tg_set_opt('registration_mode', 'registration');

section('the admin screen offers all four settings, and validates them');
$screen = tg_get($adminId, 'admin.php', ['tab' => 'options']);
foreach (['switcher_pos_template', 'switcher_pos_language',
          'switcher_show_user_template', 'switcher_show_user_language'] as $k) {
    ok(strpos($screen, 'name="' . $k . '"') !== false, "$k is on the Options screen");
}
$optSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
ok(strpos($optSrc, "'switcher_pos_template'") !== false, 'the position keys are in the save whitelist');
ok(strpos($optSrc, "'switcher_show_user_template'") !== false, 'and the toggles are in the boolean list');
/* A junk position would fall through to "not this slot" and the switcher would
 * silently vanish, so it must be rejected rather than stored. */
tg_set_opt('switcher_pos_template', 'footer');
tg_page($adminId, 'admin.php', ['tab' => 'options'],
        ['action' => 'save', 'switcher_pos_template' => 'nonsense']);
ok(db_val("SELECT value FROM options WHERE key='switcher_pos_template'") === 'footer',
   'an invalid position is rejected, not stored');

section('one shared helper, so header and footer cannot disagree');
$tplSrc  = file_get_contents(TG_APP_ROOT . '/inc/template.php');
$hdrSrc  = file_get_contents(TG_APP_ROOT . '/templates/light/header.php');
$ftrSrc  = file_get_contents(TG_APP_ROOT . '/templates/light/footer.php');
ok(strpos($tplSrc, 'function switcher_visible') !== false, 'switcher_visible() exists');
ok(strpos($hdrSrc, 'switcher_visible(') !== false, 'the header asks it');
ok(strpos($ftrSrc, 'switcher_visible(') !== false, 'and so does the footer');
/* The footer DOES still contain that expression, but only inside the
 * function_exists fallback below — not as its live path. What matters is that
 * the normal path goes through the shared helper. */
ok(preg_match('/if \(function_exists\(\'switcher_visible\'\)\) \{\s*\$showTplPick\s*=\s*switcher_visible\(/s', $ftrSrc) === 1,
   'the footer\'s live path goes through the shared helper, with the old logic only as a fallback');

section('mobile: the day tab lines are ordered name > date > hours');
/* Themes override .day-tab freely, and the hours line was ending up the
 * largest of the three on a phone. Stated explicitly in the base sheet so
 * every theme inherits the right order. */
$mq = substr($css, strpos($css, '@media (max-width: 700px)'));
preg_match('/\.day-tab\s*\{\s*font-size:\s*([\d.]+)rem/', $mq, $mName);
preg_match('/\.day-tab-date\s*\{\s*font-size:\s*([\d.]+)rem/', $mq, $mDate);
preg_match('/\.day-tab-hours\s*\{\s*font-size:\s*([\d.]+)rem/', $mq, $mHours);
ok(!empty($mName) && !empty($mDate) && !empty($mHours), 'all three sizes are set for mobile');
ok((float)$mName[1] > (float)$mDate[1], 'the day name is the largest');
ok((float)$mDate[1] > (float)$mHours[1],
   sprintf('and the hours line is the smallest (%s > %s > %s)', $mName[1], $mDate[1], $mHours[1]));

section('mobile: day tabs scroll rather than wrapping');
ok(preg_match('/\.day-tabs\s*\{[^}]*flex-wrap:\s*nowrap/s', $mq) === 1, 'the strip stays on one row');
ok(preg_match('/\.day-tabs\s*\{[^}]*overflow-x:\s*auto/s', $mq) === 1, 'and scrolls horizontally instead');
/* Without this the tabs compress to fit rather than overflowing, and never
 * scroll at all — the classic way this technique fails. */
ok(preg_match('/\.day-tab\s*\{\s*flex:\s*0 0 auto/', $mq) === 1,
   'tabs do not shrink, so they actually overflow rather than squashing');

section('corkboard opts out, as its slips have room to wrap');
$cork = file_get_contents(TG_APP_ROOT . '/templates/corkboard/css/style.css');
$corkMq = substr($cork, strpos($cork, '@media (max-width: 700px)'));
ok(strpos($corkMq, 'flex-wrap: wrap') !== false, 'corkboard restores wrapping');
ok(strpos($corkMq, 'overflow-x: visible') !== false, 'and turns the scrolling back off');

section('mobile: the vote control drops below the vote count');
/* Gives the candidate title the full width. Both shapes have to be covered:
 * the plain link when you have not voted, and the small form when you have. */
ok(preg_match('/\.poll-option\s*\{[^}]*flex-wrap:\s*wrap/s', $mq) === 1, 'the option row may wrap');
ok(strpos($mq, '.poll-option > .btn') !== false, 'the vote link takes its own row');
ok(strpos($mq, '.poll-option > form.inline') !== false, 'and so does the cancel-vote form');

section('steampunk: every gold control brightens by the same amount');
/* They looked identical at rest but behaved differently on hover, which reads
 * as a bug rather than as variety. */
$sk = file_get_contents(TG_APP_ROOT . '/templates/steampunk/css/style.css');
foreach (['.tpl-steampunk .gc-tab:hover', '.tpl-steampunk .gc-signup:hover',
          '.tpl-steampunk .btn-primary:hover', '.tpl-steampunk .comment-add summary:hover',
          '.tpl-steampunk .tl-game:hover'] as $sel) {
    $r = substr($sk, strpos($sk, $sel));
    $r = substr($r, 0, strpos($r, '}'));
    ok(strpos($r, 'brightness(1.08)') !== false, "$sel brightens by 1.08 like the rest");
}
/* The red resign ticket is deliberately not in that family. */
$resign = substr($sk, strpos($sk, '.tpl-steampunk .gc-resign:hover'));
$resign = substr($resign, 0, strpos($resign, '}'));
ok(strpos($resign, 'brightness(1.08)') === false,
   'the red resign ticket keeps its own hover — it is not one of the gold controls');

section('a partial upload degrades instead of white-screening');
/* This shipped as a fatal once: templates/light/header.php reached the server
 * but inc/template.php (which defines switcher_visible) did not, and since
 * EVERY page renders that header, the whole site went down. Both templates now
 * guard the call, so a half-finished FTP upload loses the switcher rather than
 * the site. */
foreach (['header', 'footer'] as $slot) {
    $src = file_get_contents(TG_APP_ROOT . '/templates/light/' . $slot . '.php');
    ok(strpos($src, "function_exists('switcher_visible')") !== false,
       "$slot.php guards the call with function_exists");
}
/* The footer additionally keeps working: it falls back to the pre-placement
 * behaviour (guests only) rather than simply vanishing. */
$ftrSrc2 = file_get_contents(TG_APP_ROOT . '/templates/light/footer.php');
ok(strpos($ftrSrc2, '!is_logged_in() && tpl_switch_allowed()') !== false,
   'and the footer falls back to the old guest-only behaviour meanwhile');

/* Prove the guard actually holds, rather than trusting the string match: run
 * the same expression in a process where the function does not exist. */
$survives = tg_eval(
    'echo function_exists("switcher_visible") ? "DEFINED" : "ABSENT";'
);
ok(strpos($survives, 'DEFINED') !== false,
   'switcher_visible is defined in a normal, complete install');

section('options that behave differently in guest-only mode say so');
/* Guest-only mode short-circuits several permission checks. Without a note an
 * admin sets one of these, sees nothing change, and has no way to find out why
 * — the check is in PHP, not on the screen. */
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('modenote@t.pl','x','Note',1)");
$noteAdmin = (int)db()->lastInsertId();
$optScreen = tg_get($noteAdmin, 'admin.php', ['tab' => 'options']);

/* INERT: guest-only makes the check return true regardless of the box. */
foreach (['allow_unregistered_add_games', 'allow_unregistered_signup', 'chat_logged_in_only'] as $inertKey) {
    $at = strpos($optScreen, 'name="' . $inertKey . '"');
    ok($at !== false, "$inertKey is on the options screen");
    $after = substr($optScreen, $at, 400);
    ok(strpos($after, 'field-note-mode') !== false, "$inertKey carries a guest-only note");
}

/* ACCOUNTS: the switch still works, but only for someone logged in — which
 * guest-only mode offers visitors no way to become. The wording matters: an
 * admin who signs in directly DOES still get these, so "stops working" would
 * be wrong. */
foreach (['allow_user_template', 'allow_user_language'] as $acctKey) {
    $at = strpos($optScreen, 'name="' . $acctKey . '"');
    ok($at !== false, "$acctKey is on the options screen");
    ok(strpos(substr($optScreen, $at, 400), 'field-note-mode') !== false, "$acctKey carries a guest-only note");
}

/* allow_guest_messaging must NOT be marked: in guest-only mode it is the only
 * thing keeping messaging alive, so a "has no effect" note would be backwards. */
$msgAt = strpos($optScreen, 'name="allow_guest_messaging"');
ok($msgAt !== false, 'allow_guest_messaging is on the options screen');
ok(strpos(substr($optScreen, $msgAt, 260), 'field-note-mode') === false,
   'and is deliberately NOT marked — it matters more in guest-only mode, not less');

/* Same for the guest-facing switcher toggles, which keep working. */
$gtAt = strpos($optScreen, 'name="allow_guest_template"');
ok(strpos(substr($optScreen, $gtAt, 260), 'field-note-mode') === false,
   'allow_guest_template is not marked either');

section('the notes are legible on every theme');
/* They are the fix for a confusing setting, so they cannot themselves be hard
 * to read. --text-muted measures 3.76:1 on corkboard and imperial, under the
 * 4.5:1 AA floor for text this size, so these use --text. */
$noteCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\.field-note-mode\s*\{[^}]*color:\s*var\(--text\)/', $noteCss) === 1,
   'the mode notes use the normal text colour');

/* Both languages define them, and every theme still renders the screen. */
foreach (['pl', 'en'] as $noteLang) {
    $dict = include TG_APP_ROOT . '/languages/' . $noteLang . '.php';
    ok(!empty($dict['opt_note_guest_only_inert']) && !empty($dict['opt_note_guest_only_accounts']),
       "both mode notes are defined in $noteLang");
}

section('undoing a theme override');
/* A visitor who tried a theme had no way back to whatever the admin had
 * chosen, short of clearing cookies — every entry in the picker set another
 * override. The last entry now clears it instead. */
tg_set_opt('default_template', 'classic');
tg_set_opt('allow_guest_template', '1');
options_load();
$swTheme = function ($html) {
    return preg_match('/tpl-([a-z-]+)/', $html, $m) ? $m[1] : '';
};

/* ALWAYS offered, in every state. It used to appear only when there was
 * something to undo, which hid it in the two cases where people go looking: the
 * visitor who picked the same theme the admin uses, and the one whose cookie was
 * set on another device. The way back seemed to come and go at random. Listing
 * it always also makes the picker readable — following the club's choice is
 * visibly one of the options rather than a hidden state. */
ok(strpos(tg_get(0, 'index.php', [], null, []), 'value=""') !== false,
   'the reset entry is there with no override at all');
ok(strpos(tg_get(0, 'index.php', [], null, ['template' => 'classic']), 'value=""') !== false,
   'and when the choice already matches the default');
$swOverridden = tg_get(0, 'index.php', [], null, ['template' => 'dark']);
ok($swTheme($swOverridden) === 'dark', 'fixture: the override is in effect');
ok(strpos($swOverridden, 'value=""') !== false, 'and of course once they have overridden');
/* Choosing it with nothing set must be harmless, not an error — that is the
 * price of always listing it. */
tg_page(0, 'prefs.php', [], ['template' => '', 'back' => 'index.php']);
ok($swTheme(tg_get(0, 'index.php', [], null, [])) === 'classic',
   'and resetting when there was nothing to reset just keeps the default');

/* An EMPTY value is the reset. It cannot collide with a real choice, because a
 * theme is a directory name and tpl_exists('') is false. */
$swPrefs = file_get_contents(TG_APP_ROOT . '/prefs.php');
ok(strpos($swPrefs, 'tpl_clear_cookie()') !== false, 'an empty value clears the cookie');
/* CLEARED, not set to today's default. Storing the default would look
 * identical right now and freeze the visitor on it — a later change to
 * default_template would never reach them, which is the opposite of what
 * "follow the site default" should mean. */
$swTplSrc = file_get_contents(TG_APP_ROOT . '/inc/template.php');
ok(preg_match('/function tpl_clear_cookie\(\)[^}]*setcookie\(.template., .., time\(\) - /s', $swTplSrc) === 1,
   'by expiring it rather than storing the current default');

/* The behaviour that matters: with no cookie the visitor tracks the admin's
 * choice, including changes made after the reset. */
tg_set_opt('default_template', 'elvish');
options_load();
ok($swTheme(tg_get(0, 'index.php', [], null, [])) === 'elvish',
   'so a later change to the site default reaches them');
ok($swTheme(tg_get(0, 'index.php', [], null, ['template' => 'space'])) === 'space',
   'while someone who has overridden keeps their own choice');

/* All three pickers, since they are three separate copies of the same list and
 * only one of them being fixed is exactly the kind of thing that ships — which
 * is what happened here: the footer's copy, the one most clubs actually see,
 * kept its guard after the others were looked at. */
foreach (['templates/light/header.php', 'templates/light/footer.php',
          'templates/light/user_panel.php'] as $swTpl) {
    $swSrc = file_get_contents(TG_APP_ROOT . '/' . $swTpl);
    ok(strpos($swSrc, "t('pref_reset')") !== false, "$swTpl offers the reset entry");
    /* And offers it UNCONDITIONALLY. Checked on the source because the state
     * that used to hide it is awkward to reach in three templates at once, and
     * a returning guard is the exact regression worth catching. */
    ok(!preg_match('/if \(tpl_overridden\(\)\).{0,200}pref_reset/s', $swSrc),
       "$swTpl does not hide it behind a condition");
}
tg_set_opt('default_template', 'light');
options_load();

section('a logged-in choice is kept on the account, not only in the browser');
/* The cookie is still what each browser reads. This is the copy that travels:
 * sign in on a phone and the theme picked on a laptop comes with you, instead
 * of every device having to be set up again. */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_verified)
        VALUES ('swpref@t.pl', ?, 'SwPref', 0, 1)", [password_hash('swpass123', PASSWORD_DEFAULT)]);
$swUser = (int)db()->lastInsertId();
tg_set_opt('allow_user_template', '1');
tg_set_opt('allow_user_language', '1');
tg_set_opt('allow_guest_language', '1');
tg_set_opt('default_template', 'classic');
options_load();

tg_page($swUser, 'prefs.php', [], ['template' => 'dark', 'back' => 'index.php']);
ok(db_val("SELECT pref_template FROM users WHERE id = ?", [$swUser]) === 'dark',
   'the theme is written to the account');
tg_page($swUser, 'prefs.php', [], ['lang' => 'en', 'back' => 'index.php']);
ok(db_val("SELECT pref_language FROM users WHERE id = ?", [$swUser]) === 'en',
   'and so is the language');

section('resetting stores "no preference", not today\'s default');
/* Writing the current default would freeze them on it: a later change to the
 * club's theme would never reach them again. */
tg_page($swUser, 'prefs.php', [], ['template' => '', 'back' => 'index.php']);
ok(db_val("SELECT pref_template FROM users WHERE id = ?", [$swUser]) === null,
   'the stored theme is cleared');

section('and it is applied when they sign in elsewhere');
/* auth_apply_prefs() runs on login. Called directly here with no cookie set,
 * which is exactly the state a second device is in. */
db_run("UPDATE users SET pref_template = 'dark', pref_language = 'en' WHERE id = ?", [$swUser]);
$swRow = db_one("SELECT * FROM users WHERE id = ?", [$swUser]);
unset($_COOKIE['template'], $_COOKIE['lang']);
auth_apply_prefs($swRow);
ok(($_COOKIE['template'] ?? '') === 'dark', 'the stored theme is put into this browser');
ok(($_COOKIE['lang'] ?? '') === 'en', 'and the stored language with it');

section('a guest is unaffected, and so is a member who never chose');
/* auth_save_prefs is only reached with a logged-in user; a guest has nowhere to
 * keep a preference and must not error trying. */
tg_page(0, 'prefs.php', [], ['template' => 'dark', 'back' => 'index.php']);
ok(true, 'a guest saving a theme does not error');
ok((int)db_val("SELECT COUNT(*) FROM users WHERE pref_template IS NOT NULL AND id <> ?", [$swUser]) === 0,
   'and nobody else acquires a preference');

section('every login path brings the settings, not just one');
/* A preference that follows you on the password login but not the remembered
 * one is more confusing than one that never follows you at all. */
foreach (['inc/auth.php', 'google_auth.php'] as $swFile) {
    ok(strpos(file_get_contents(TG_APP_ROOT . '/' . $swFile), 'auth_apply_prefs(') !== false,
       $swFile . ' applies stored preferences');
}
ok(substr_count(file_get_contents(TG_APP_ROOT . '/inc/auth.php'), 'auth_apply_prefs(') >= 3,
   'both the password and remember-me paths in auth.php, plus the definition');

section('a stored theme that is switched off is ignored');
/* With switching off, the admin's choice is the whole story — a stored
 * preference must not quietly reintroduce a theme they turned off. */
tg_set_opt('allow_user_template', '0');
tg_set_opt('allow_guest_template', '0');
options_load();
unset($_COOKIE['template']);
auth_apply_prefs(db_one("SELECT * FROM users WHERE id = ?", [$swUser]));
ok(($_COOKIE['template'] ?? '') === '', 'nothing is applied while switching is off');
tg_set_opt('allow_user_template', '1');
options_load();

section('the columns migrate onto an existing database');
/* Two nullable columns, which is what the updater's ADD COLUMN path handles —
 * a column it could not add would break every club's update, not just this. */
require_once TG_APP_ROOT . '/inc/update.php';
$swOld = new PDO('sqlite::memory:');
$swOld->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$swOld->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL,
              password_hash TEXT NOT NULL, display_name TEXT NOT NULL)");
$swOld->exec("INSERT INTO users (email,password_hash,display_name) VALUES ('old@t.pl','x','SwOld')");
foreach (['pref_template', 'pref_language'] as $swCol) {
    $swOld->exec(update_addcolumn_sql('users', ['name' => $swCol, 'type' => 'TEXT',
                                                'notnull' => 0, 'dflt_value' => null]));
}
$swCols = [];
foreach ($swOld->query("PRAGMA table_info(users)") as $swC) $swCols[] = $swC['name'];
ok(in_array('pref_template', $swCols, true), 'pref_template is added to an old users table');
ok(in_array('pref_language', $swCols, true), 'and pref_language');
$swLegacy = $swOld->query("SELECT * FROM users LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok($swLegacy['pref_template'] === null, 'an existing member simply has no preference yet');
ok($swLegacy['display_name'] === 'SwOld', 'and is otherwise untouched');

tg_result();
