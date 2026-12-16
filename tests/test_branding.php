<?php
/* Two small admin-facing features:
 *
 *   1. home_layout — swap the visual order of the tables list and the
 *      timeline via a body class + CSS flex order. Never removes either;
 *      purely a visual reorder.
 *   2. site_logo — an uploaded image that replaces the venue-name TEXT in the
 *      header, only when show_venue_name is also on. No logo -> unchanged
 *      behaviour, exactly as before this feature existed.
 *
 * NOTE ON WHAT ISN'T TESTED HERE: the actual HTTP upload path relies on
 * is_uploaded_file(), which only ever returns true for a file that arrived
 * through a real multipart POST — it cannot be faked by populating $_FILES in
 * a simulated request, in this process or a child one. The pre-existing site
 * ICON feature (same shape, shipped earlier) has no test coverage of its
 * upload path for the same reason. What IS fully tested here: logo_process()
 * itself (a pure function, verified below against real generated images), the
 * delete path (a plain POST, no upload involved), the upload path's rejection
 * branch (no file present), and everything the rest of the app does with the
 * result — the option, the header rendering, the protected-paths entry.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Con',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($tableId,$eventId,$dayId,'G',4,'16:00',120,0,3)");

$css = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');

/* =============================================================================
 *  Feature 1: home_layout
 * ========================================================================= */

section('home_layout: the option, its default, and its validation');
ok(opt('home_layout') === 'tables_timeline_mail', 'defaults to tables, then timeline, then the signup box');
$optSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
ok(strpos($optSrc, "'home_layout'") !== false, 'the option is in the save whitelist');
ok(strpos($optSrc, "['tables_first', 'timeline_first']") !== false, 'and validated against exactly these two values');

/* An invalid value must be rejected, not stored — same defensive shape used
 * elsewhere for enum-like options (switcher_pos_*). */
tg_page($adminId, 'admin.php', ['tab' => 'options'],
        ['action' => 'save', 'home_layout' => 'nonsense']);
ok(db_val("SELECT value FROM options WHERE key='home_layout'") === 'tables_timeline_mail',
   'an invalid value is rejected, leaving the default in place');
tg_page($adminId, 'admin.php', ['tab' => 'options'],
        ['action' => 'save', 'home_layout' => 'timeline_mail_tables']);
ok(db_val("SELECT value FROM options WHERE key='home_layout'") === 'timeline_mail_tables',
   'a valid value saves through the real admin form');
tg_set_opt('home_layout', 'tables_first');

section('home_layout: the admin screen offers the dropdown');
$screen = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($screen, 'name="home_layout"') !== false, 'the dropdown is on the Options screen');
ok(strpos($screen, 'value="tables_timeline_mail"') !== false
   && strpos($screen, 'value="tables_mail_timeline"') !== false,
   'offering every arrangement');

section('home_layout: the body class follows the setting');
/* One class per SLOT (layout-1-content, layout-2-mail, ...) rather than one
 * per layout: the CSS then needs three rules instead of a set per
 * arrangement, and a fifth arrangement would need no new CSS at all. */
foreach (['tables_timeline_mail' => 'layout-1-content',
          'timeline_mail_tables' => 'layout-3-content',
          'tables_mail_timeline' => 'layout-2-mail'] as $mode => $class) {
    tg_set_opt('home_layout', $mode);
    $html = tg_get(0, 'index.php', ['day' => 1]);
    ok(preg_match('/<body class="[^"]*\b' . preg_quote($class, '/') . '\b/', $html) === 1,
       "$mode -> body carries $class");
}
tg_set_opt('home_layout', 'tables_timeline_mail');

section('home_layout: each block is its own flex item alongside .content');
/* The timeline and the signup box were once wrapped together so they moved as
 * a unit — which also meant the box could never be placed anywhere else. They
 * are now separate items, so all three can be ordered independently. */
$html = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($html, 'class="after-content"') !== false, 'the wrapper is present when there is a timeline to show');
$footerSrc = file_get_contents(TG_APP_ROOT . '/templates/light/footer.php');
ok(strpos($footerSrc, '<div class="after-content">') !== false, 'emitted by the footer template');
ok(strpos($footerSrc, 'if (!empty($after_content))') !== false,
   'guarded so a page with no timeline never gets an empty wrapper');

/* A page with no timeline (anything but index.php) must never see the
 * wrapper — an empty flex item is harmless, but there is no reason to emit it. */
$adminPage = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($adminPage, 'class="after-content"') === false,
   'confirmed absent on a page index.php never touches');

section('home_layout: the CSS only reorders, it never hides anything');
ok(preg_match('/^main \{ display: flex; flex-direction: column; \}/m', $css) === 1,
   'main becomes a column flex container');
foreach (['content', 'timeline', 'mail'] as $block) {
    $sel = $block === 'content' ? '.content' : ($block === 'timeline' ? '.after-content' : '.mailing-block');
    for ($slot = 1; $slot <= 3; $slot++) {
        ok(strpos($css, 'body.layout-' . $slot . '-' . $block . ' ' . $sel . ' { order: ' . $slot . '; }') !== false,
           "$block can take slot $slot");
    }
}
/* The signup box has its own wrapper now, or it could not be ordered at all. */
$footerSrc2 = file_get_contents(TG_APP_ROOT . '/templates/light/footer.php');
ok(strpos($footerSrc2, '<div class="mailing-block">') !== false, 'the signup box is its own element');
ok(strpos($footerSrc2, 'if (!empty($mailing_block))') !== false, 'guarded like the timeline wrapper');
/* Nothing in the default (unclassed) state sets an order — the browser's
 * initial value (0 for both) already preserves source order, so the base
 * .content/.after-content rules deliberately carry no order property. */
ok(preg_match('/^\.content \{[^}]*order:/m', $css) === 0,
   'the base .content rule sets no order of its own — default position is source order, not a forced 1');

/* No theme overrides main's display — it would silently break the column
 * layout for every page, not just index.php. */
$badThemes = [];
foreach (glob(TG_APP_ROOT . '/templates/*/css/style.css') as $themeCss) {
    if ($themeCss === TG_APP_ROOT . '/templates/light/css/style.css') continue;
    // \b alone is not enough: a hyphen isn't a "word" character, so \bmain\b
    // also matches inside ".game-main" (a real class from an earlier upload).
    // Excluding a preceding "-" or "." rules out class-name suffixes like that.
    if (preg_match('/(?<![-.\w])main\s*\{/', file_get_contents($themeCss))) $badThemes[] = basename(dirname(dirname($themeCss)));
}
ok(count($badThemes) === 0, 'no theme touches the bare main element (' . implode(' ', $badThemes) . ')');

/* =============================================================================
 *  Feature 2: site_logo
 * ========================================================================= */

section('site_logo: logo_process() against real images');
/* A pure function — no app dependencies, no DB, no options — so it is tested
 * directly with real GD-generated fixtures rather than through the upload
 * controller (see the file header for why the controller's upload BRANCH
 * itself cannot be exercised the same way). */
$_SERVER['REQUEST_METHOD'] = 'GET';
$APP_ROOT = sys_get_temp_dir() . '/logo_test_' . uniqid();
@mkdir($APP_ROOT, 0777, true);
$csrf = csrf_field();
require TG_APP_ROOT . '/inc/admin/thumbnails.php';
ok(function_exists('logo_process'), 'the function loads without needing a POST body');

$fxDir = $APP_ROOT . '/fixtures';
@mkdir($fxDir, 0777, true);

// A wide, non-square PNG with real transparency.
$wide = imagecreatetruecolor(1000, 200);
imagealphablending($wide, false);
imagesavealpha($wide, true);
$clear = imagecolorallocatealpha($wide, 0, 0, 0, 127);
imagefill($wide, 0, 0, $clear);
$red = imagecolorallocate($wide, 255, 0, 0);
imagefilledrectangle($wide, 100, 50, 900, 150, $red);
imagepng($wide, $fxDir . '/wide.png');
imagedestroy($wide);

$outDir1 = $APP_ROOT . '/out1';
ok(logo_process($fxDir . '/wide.png', $outDir1) === true, 'processes a valid wide PNG');
$info = getimagesize($outDir1 . '/logo.png');
ok(abs($info[0] / $info[1] - 5.0) < 0.01, 'the aspect ratio (5:1) survives the resize exactly');
ok(max($info[0], $info[1]) <= 800, 'and the longest edge is capped');
ok($info[2] === IMAGETYPE_PNG, 'written as PNG, not flattened to JPG like a game thumbnail would be');

$reread = imagecreatefrompng($outDir1 . '/logo.png');
$corner = imagecolorat($reread, 2, 2);
ok((($corner >> 24) & 0x7F) === 127, 'the transparent background survives — a logo needs to sit on any theme');
$centre = imagecolorat($reread, (int)($info[0] / 2), (int)($info[1] / 2));
ok((($centre >> 24) & 0x7F) === 0, 'while the opaque artwork itself stays opaque');
imagedestroy($reread);

// A small image must never be upscaled.
$small = imagecreatetruecolor(50, 20);
imagepng($small, $fxDir . '/small.png');
$outDir3 = $APP_ROOT . '/out3';
logo_process($fxDir . '/small.png', $outDir3);
$info3 = getimagesize($outDir3 . '/logo.png');
ok($info3[0] === 50 && $info3[1] === 20, 'a smaller-than-cap image is left at its own size, never enlarged');

// A second upload overwrites rather than accumulating — there is only ever one logo.
logo_process($fxDir . '/small.png', $outDir1);
ok(count(glob($outDir1 . '/*')) === 1, 'a repeat upload overwrites logo.png rather than leaving old files behind');

// Not an image at all.
file_put_contents($fxDir . '/notimage.txt', 'not an image');
ok(logo_process($fxDir . '/notimage.txt', $APP_ROOT . '/out4') === false, 'a non-image file is rejected');

section('site_logo: protected from being overwritten by an update');
/* Same reasoning as icons/thumbnails: the release tree does not know about an
 * admin's uploaded logo, so it must never be part of the overlay. */
require_once TG_APP_ROOT . '/inc/update.php';
ok(in_array('logo', update_protected_paths(), true), "'logo' is on the updater's protected-paths list");

section('site_logo: the delete action, fully exercised (no file upload needed)');
$logoDir = TG_APP_ROOT . '/logo';
@mkdir($logoDir, 0777, true);
file_put_contents($logoDir . '/logo.png', 'placeholder bytes');
tg_set_opt('site_logo', '12345');
tg_page($adminId, 'admin.php', ['tab' => 'thumbnails'], ['action' => 'logo_delete']);
ok(opt('site_logo') === '', 'the option is cleared');
ok(!is_file($logoDir . '/logo.png'), 'and the file is removed from disk');

section('site_logo: an upload with no file present is rejected cleanly');
/* Exercises the real controller's rejection branch — the one part of the
 * upload path that does NOT require is_uploaded_file() to succeed. */
$before = opt('site_logo');
tg_page($adminId, 'admin.php', ['tab' => 'thumbnails'], ['action' => 'logo_upload']);
ok(opt('site_logo') === $before, 'no file present -> the option is left untouched, not corrupted');

section('site_logo: the header — the full show_venue_name x site_logo matrix');
/* Four combinations. Only ONE of them should ever show the <img>; the other
 * three must behave exactly as they did before this feature existed. */
foreach ([
    ['show' => '1', 'logo' => '',      'wantImg' => false, 'wantText' => true,  'label' => 'name shown, no logo -> text (unchanged behaviour)'],
    ['show' => '1', 'logo' => '999',   'wantImg' => true,  'wantText' => false, 'label' => 'name shown, logo set -> image REPLACES the text'],
    ['show' => '0', 'logo' => '999',   'wantImg' => false, 'wantText' => false, 'label' => 'name hidden, logo set -> neither (hiding wins)'],
    ['show' => '0', 'logo' => '',      'wantImg' => false, 'wantText' => false, 'label' => 'name hidden, no logo -> neither'],
] as $case) {
    tg_set_opt('show_venue_name', $case['show']);
    tg_set_opt('site_logo', $case['logo']);
    $html = tg_get(0, 'index.php', ['day' => 1]);
    $hasImg  = strpos($html, 'class="brand brand-logo"') !== false && strpos($html, 'logo/logo.png') !== false;
    $hasText = preg_match('/<a class="brand" href="index\.php">/', $html) === 1;
    ok($hasImg === $case['wantImg'] && $hasText === $case['wantText'], $case['label']);
}
tg_set_opt('show_venue_name', '1');
tg_set_opt('site_logo', '');

section('site_logo: the version stamp busts the browser cache, same convention as the icon');
tg_set_opt('site_logo', '424242');
$html = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($html, 'logo/logo.png?v=424242') !== false, 'the ?v= query carries the stamp, so a replacement upload is not served stale');
tg_set_opt('site_logo', '');

section('site_logo: the admin UI reflects both states');
/* Also pins a real bug found while building this: both fieldsets were
 * originally nested inside the empty($thumbs) branch's `else`, so the site
 * icon (and then the logo, added right beside it) were UNREACHABLE whenever
 * zero predefined thumbnails existed — a favicon has nothing to do with
 * whether any thumbnails have been uploaded. This fixture has zero
 * thumbnails on purpose, so a re-nesting regresses this immediately. */
ok(empty(db_all("SELECT id FROM predefined_thumbnails")), 'fixture check: no predefined thumbnails exist');
tg_set_opt('site_logo', '');
$noLogo = tg_get($adminId, 'admin.php', ['tab' => 'thumbnails']);
ok(strpos($noLogo, 'class="icon-section"') !== false,
   'the site icon section renders with zero thumbnails uploaded');
ok(strpos($noLogo, t('logo_none')) !== false, 'no logo -> the "none set" note');
ok(strpos($noLogo, 'name="logo"') !== false, 'and an upload field');
ok(strpos($noLogo, 'name="action" value="logo_delete"') === false, 'with no delete button to remove nothing');

tg_set_opt('site_logo', '555');
$hasLogo = tg_get($adminId, 'admin.php', ['tab' => 'thumbnails']);
ok(strpos($hasLogo, 'logo/logo.png?v=555') !== false, 'with a logo set -> a preview at the current version');
ok(strpos($hasLogo, 'name="action" value="logo_delete"') !== false, 'and a delete button');
tg_set_opt('site_logo', '');

section('site_logo: language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['logo_section', 'logo_hint', 'logo_upload', 'logo_delete',
          'logo_saved', 'logo_deleted', 'logo_invalid', 'logo_none'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

section('the CSS sizes the logo sensibly without a fixed pixel guess at the source resolution');
ok(preg_match('/\.brand-logo img \{[^}]*max-height: 70px/', $css) === 1,
   'height is capped, so any uploaded logo fits the topbar');
ok(preg_match('/\.brand-logo img \{[^}]*width: auto/', $css) === 1,
   'width follows the image, so any aspect ratio the admin uploads fits');
/* A phone's topbar has far less room than a desktop one. */
$mqLogo = substr($css, strpos($css, '@media (max-width: 700px)'));
ok(preg_match('/\.brand-logo img \{[^}]*max-height: 40px/', $mqLogo) === 1,
   'and mobile caps it smaller again');

/* =============================================================================
 *  Feature 3: allow_polls — the option already existed and gated CREATING a
 *  poll; this covers it end to end, including the display gap that made
 *  "disabled" not actually look disabled.
 * ========================================================================= */

section('allow_polls: switching it off hides polls, it does not delete them');
require_once TG_APP_ROOT . '/inc/polls.php';
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Ala',$adminId,'19:00',0,1)");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($pollId,'Alfa',3,4,90,2)");

tg_set_opt('allow_polls', '1');
options_load();
$pollsOn = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($pollsOn, 'poll-card') !== false, 'on: an existing poll shows on the page');
ok(strpos($pollsOn, 'tl-poll') !== false, 'on: and in the timeline');

tg_set_opt('allow_polls', '0');
options_load();
$pollsOff = tg_get(0, 'index.php', ['day' => 1]);
/* The option originally blocked only the CREATE path, so an admin who turned
 * polls off still saw every poll already in flight — not "disabled" in any
 * sense a visitor would recognise. */
ok(strpos($pollsOff, 'poll-card') === false, 'off: the poll is gone from the page');
ok(strpos($pollsOff, 'tl-poll') === false, 'off: and from the timeline');
ok(strpos($pollsOff, 'G') !== false && strpos($pollsOff, 'game-card') !== false,
   'off: while ordinary games are untouched');
ok((int)db_val("SELECT COUNT(*) FROM polls") === 1,
   'off: and the poll row is still in the database — hidden, not destroyed');

/* Creating one must stay blocked, as it already was. */
$gate = tg_get($adminId, 'add_game.php', ['table' => $tableId]);
ok(strpos($gate, 'add_poll.php') === false, 'off: the "start a poll" entry point is not offered');

tg_set_opt('allow_polls', '1');
options_load();
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'poll-card') !== false,
   'turning it back on brings the same poll straight back');

/* =============================================================================
 *  Feature 4: github_url — override the update source, for a fork.
 * ========================================================================= */

section('github_url: empty means inherit config.php, not "broken"');
require_once TG_APP_ROOT . '/inc/update.php';
tg_set_opt('github_url', '');
options_load();
/* Seeding a literal default into the database would be wrong for anyone who
 * entered their own coordinates during install — it would silently point their
 * updater at the original repo. Empty-means-inherit avoids that entirely. */
ok(update_repo_url() === 'https://github.com/' . GITHUB_USER . '/' . GITHUB_REPO,
   'with no override, the repo URL comes from the install-time constants');
ok(update_zip_url() === update_repo_url() . '/archive/refs/heads/' . GITHUB_BRANCH . '.zip',
   'and the zip URL appends the configured branch');

section('github_url: an override wins, and is normalised');
tg_page($adminId, 'admin.php', ['tab' => 'options'],
        ['action' => 'save', 'github_url' => 'https://github.com/forker/myfork/']);
options_load();
ok(opt('github_url') === 'https://github.com/forker/myfork',
   'a trailing slash is stripped on save, so the built URL never doubles it');
ok(update_zip_url() === 'https://github.com/forker/myfork/archive/refs/heads/' . GITHUB_BRANCH . '.zip',
   'and the updater would fetch from the fork');

section('github_url: junk is refused, leaving the working value in place');
/* The updater fetches this. A malformed value would fail as an opaque
 * "download failed" rather than anything that points at the cause, so it is
 * rejected at save time instead. */
foreach (['javascript:alert(1)', 'not a url at all', 'ftp://x.test/repo'] as $junk) {
    tg_page($adminId, 'admin.php', ['tab' => 'options'],
            ['action' => 'save', 'github_url' => $junk]);
    options_load();
    ok(opt('github_url') === 'https://github.com/forker/myfork',
       "'" . $junk . "' is rejected, the previous value survives");
}

section('github_url: clearing it goes back to inheriting');
tg_page($adminId, 'admin.php', ['tab' => 'options'], ['action' => 'save', 'github_url' => '']);
options_load();
ok(opt('github_url') === '', 'empty is storable — it is a meaningful value, not a failed save');
ok(update_repo_url() === 'https://github.com/' . GITHUB_USER . '/' . GITHUB_REPO,
   'and the constants take over again');

section('github_url: the field is pre-filled with the effective source');
/* A fresh install should show where it actually updates from, not an empty
 * box the admin has to guess at. */
$optScreen = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(preg_match('/name="github_url"[^>]*value="([^"]*)"/', $optScreen, $ghm) === 1,
   'the field is on the Options screen');
ok($ghm[1] === update_repo_url(), 'pre-filled with the effective repo URL, even when the option is empty');

section('github_url: the constants are read in exactly one place');
/* Before this, update_run() built the URL inline. Keeping the fallback in one
 * helper is what stops a second copy drifting out of step with the option. */
$updSrc = file_get_contents(TG_APP_ROOT . '/inc/update.php');
ok(substr_count($updSrc, 'GITHUB_USER') === 2,
   'GITHUB_USER appears once in code and once in the comment explaining it');
ok(strpos($updSrc, '$url = update_zip_url();') !== false,
   'update_run() asks the helper rather than rebuilding the URL itself');

$pl2 = require TG_APP_ROOT . '/languages/pl.php';
$en2 = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_github_url', 'opt_github_url_note'] as $k) {
    ok(!empty($pl2[$k]) && !empty($en2[$k]), "'$k' is defined in pl and en");
}

/* =============================================================================
 *  Feature 5: the installer registers thumbnails that ship with the release.
 * ========================================================================= */

section('bundled thumbnails: the scan logic, against real files');
/* The admin panel lists predefined thumbnails from the DATABASE, never by
 * scanning the folder — so an image that arrives with the release (or over
 * FTP) is on disk and web-servable but invisible in the panel and unusable as
 * a fallback until a row points at it. That gap is what this scan closes.
 *
 * Tested as the logic rather than by running install.php: that script
 * downloads a release zip over the network and rebuilds the whole database,
 * neither of which belongs in a test run. The block below mirrors the
 * installer's exactly; the assertion further down pins them together so they
 * cannot drift apart silently. */
$scanRoot = TG_TMP . '/thumbscan_' . uniqid();
@mkdir($scanRoot . '/thumbnails', 0777, true);

$sp = new PDO('sqlite::memory:');
$sp->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sp->exec('CREATE TABLE predefined_thumbnails (id INTEGER PRIMARY KEY AUTOINCREMENT, filename TEXT NOT NULL)');

$im = imagecreatetruecolor(60, 40);
imagejpeg($im, $scanRoot . '/thumbnails/no_image.jpg');
imagepng($im, $scanRoot . '/thumbnails/sample.png');
imagedestroy($im);
/* Things that must NOT be registered: a broken <img> in the panel and in
 * every game card is worse than a missing sample image. */
file_put_contents($scanRoot . '/thumbnails/README.txt', 'not an image');
file_put_contents($scanRoot . '/thumbnails/.htaccess', 'Require all denied');
file_put_contents($scanRoot . '/thumbnails/broken.jpg', 'truncated garbage, not a jpeg');
@mkdir($scanRoot . '/thumbnails/subdir');

$runScan = function () use ($scanRoot, $sp) {
    $thumbDir = $scanRoot . '/thumbnails';
    $seen = [];
    foreach ($sp->query('SELECT filename FROM predefined_thumbnails') as $r) $seen[$r['filename']] = true;
    $ins = $sp->prepare('INSERT INTO predefined_thumbnails (filename) VALUES (?)');
    $found = 0;
    foreach (is_dir($thumbDir) ? scandir($thumbDir) : [] as $item) {
        if ($item === '.' || $item === '..') continue;
        $abs = $thumbDir . '/' . $item;
        if (!is_file($abs)) continue;
        if (@getimagesize($abs) === false) continue;
        $rel = 'thumbnails/' . $item;
        if (isset($seen[$rel])) continue;
        $ins->execute([$rel]);
        $seen[$rel] = true;
        $found++;
    }
    return $found;
};

ok($runScan() === 2, 'exactly the two real images are registered');
$rows = [];
foreach ($sp->query('SELECT filename FROM predefined_thumbnails ORDER BY filename') as $r) $rows[] = $r['filename'];
ok($rows === ['thumbnails/no_image.jpg', 'thumbnails/sample.png'],
   'stored in the same "thumbnails/<name>" shape thumb_process() returns');
ok(!in_array('thumbnails/README.txt', $rows, true), 'a text file is skipped');
ok(!in_array('thumbnails/.htaccess', $rows, true), 'and a .htaccess');
ok(!in_array('thumbnails/broken.jpg', $rows, true),
   'and a file that merely LOOKS like an image by extension — getimagesize actually reads it');
ok(!in_array('thumbnails/subdir', $rows, true), 'and a directory');

section('bundled thumbnails: re-running never duplicates');
/* The table is empty at install time, but the guard has to hold if this is
 * ever reused against a non-empty install. */
ok($runScan() === 0, 'a second pass finds nothing new');
ok((int)$sp->query('SELECT COUNT(*) FROM predefined_thumbnails')->fetchColumn() === 2,
   'and the row count is unchanged');

section('bundled thumbnails: the installer really contains this logic');
/* Pins the tested block to the shipped one — without this, the test above
 * would keep passing even if the installer lost the feature entirely. */
$instSrc = file_get_contents(TG_APP_ROOT . '/install.php');
ok(strpos($instSrc, "INSERT INTO predefined_thumbnails (filename) VALUES (?)") !== false,
   'install.php inserts the rows');
ok(strpos($instSrc, '@getimagesize($abs) === false') !== false,
   'validating each file is a readable image first');
ok(strpos($instSrc, "'thumbnails/' . \$item") !== false,
   'and builds the same relative path the uploader does');
/* Non-fatal on purpose: a usable install without its sample images beats no
 * install at all. */
ok(strpos($instSrc, 'Skipped bundled thumbnails') !== false,
   'a failure here is reported and skipped, never fatal to the install');

section('bundled thumbnails: a registered row is actually usable in the app');
/* The point of the whole feature — not just that a row exists, but that the
 * row makes the image reachable where it matters. */
db_run("INSERT INTO predefined_thumbnails (filename) VALUES ('thumbnails/no_image.jpg')");
$thumbTab = tg_get($adminId, 'admin.php', ['tab' => 'thumbnails']);
ok(strpos($thumbTab, 'thumbnails/no_image.jpg') !== false, 'it shows in the admin panel');
ok(strpos($thumbTab, 'value="delete"') !== false, 'with a delete button, like any uploaded one');
$addForm = tg_page($adminId, 'add_game.php', ['table' => $tableId], ['go' => 'manual']);
ok(strpos($addForm, 'thumbnails/no_image.jpg') !== false,
   'and is offered as a fallback image when adding a game');

tg_result();
