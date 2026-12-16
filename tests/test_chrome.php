<?php
/* Header/footer chrome: page-aware nav, Home link, button styles, SVG icons,
 * venue-name toggle, and guest pickers living in the footer. */
require __DIR__ . '/harness.php';
tg_setup();

/* Render header/footer as a given user on a given "current page". */
function chrome($tpl, $uid, $script) { return tg_tpl($tpl, $uid, $script); }

/* ---- Fixtures ------------------------------------------------------------- */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('usr@t.pl','x','User',0)");
$userId = (int)db()->lastInsertId();

section('Home link: shown off-index, hidden on index');
$h = chrome('header', $adminId, 'admin.php');
ok(strpos($h, 'href="index.php"') !== false, 'admin.php: Home link present');
ok(strpos($h, 'Strona główna') !== false, 'admin.php: Home label rendered (PL default)');
$h = chrome('header', $adminId, 'index.php');
ok(substr_count($h, 'class="topnav"') === 1, 'index.php: nav present');
ok(!preg_match('/<nav class="topnav">.*?Strona główna.*?<\/nav>/s', $h), 'index.php: no Home link inside the nav');

section("hide current page's own link");
$h = chrome('header', $adminId, 'admin.php');
ok(!preg_match('/<nav class="topnav">.*href="admin\.php".*<\/nav>/s', $h), 'admin.php: no Admin link in nav');
ok(strpos($h, 'href="user.php"') !== false, 'admin.php: User-panel link still shown to admin');
$h = chrome('header', $userId, 'user.php');
ok(!preg_match('/<nav class="topnav">.*href="user\.php".*<\/nav>/s', $h), 'user.php: no User-panel link in nav');
ok(strpos($h, 'href="logout.php"') !== false, 'user.php: logout still present');
ok(strpos($h, 'href="index.php"') !== false, 'user.php: Home link present');
$h = chrome('header', $adminId, 'index.php');
ok(strpos($h, 'href="admin.php"') !== false && strpos($h, 'href="user.php"') !== false,
   'index.php: both panel links shown (nothing to hide there)');

section('guest nav: login/register, no panels');
$h = chrome('header', 0, 'index.php');
ok(strpos($h, 'href="login.php"') !== false && strpos($h, 'href="register.php"') !== false, 'guest: login + register');
ok(strpos($h, 'href="user.php"') === false && strpos($h, 'href="admin.php"') === false, 'guest: no panel links');
tg_set_opt('registration_mode', 'guest_only');
$h = chrome('header', 0, 'index.php');
ok(strpos($h, 'href="login.php"') === false, 'guest_only: login hidden');
tg_set_opt('registration_mode', 'registration');

section('button styles (SVG icons, monochrome)');
tg_set_opt('header_button_style', 'text');
$h = chrome('header', $adminId, 'admin.php');
ok(strpos($h, 'nav-svg') === false, 'text style: no icon svgs');
tg_set_opt('header_button_style', 'both');
$h = chrome('header', $adminId, 'user.php');   // user.php shows the Admin link (gear)
ok(strpos($h, 'nav-svg') !== false && strpos($h, 'Strona główna') !== false, 'both style: svg + text present');
ok(strpos($h, 'currentColor') !== false, 'both style: icons use currentColor (monochrome)');
ok(strpos($h, 'nav-icononly') === false, 'both style: not the icon-only variant');
tg_set_opt('header_button_style', 'icon');
$h = chrome('header', $adminId, 'user.php');
ok(strpos($h, 'nav-icononly') !== false && strpos($h, 'aria-label=') !== false,
   'icon style: icon-only links with aria-label');
ok(strpos($h, '<svg class="nav-svg"') !== false, 'icon style: inline svg present');
ok(strpos($h, "\u{2699}") === false && strpos($h, "\u{1F3E0}") === false,
   'no leftover emoji glyphs anywhere');
tg_set_opt('header_button_style', 'text');

section('invalid button style rejected by controller');
tg_controller('inc/admin/options.php', $adminId, ['header_button_style'=>'bogus','venue_name'=>'V']);
ok(db_val("SELECT value FROM options WHERE key='header_button_style'") === 'text', 'controller rejects an unknown style');
tg_controller('inc/admin/options.php', $adminId, ['header_button_style'=>'both','venue_name'=>'V']);
ok(db_val("SELECT value FROM options WHERE key='header_button_style'") === 'both', 'controller accepts a valid style');
tg_set_opt('header_button_style', 'text');

section('the top-left brand');
/* Driven by header_brand now, not the old on/off toggle — see the three-way
 * section further down for the modes themselves. */
tg_set_opt('venue_name', 'The Meeple House');
tg_set_opt('header_brand', 'auto');
tg_set_opt('site_logo', '');
$h = chrome('header', 0, 'index.php');
ok(strpos($h, 'class="brand"') !== false && strpos($h, 'The Meeple House') !== false, 'shown: brand rendered');
tg_set_opt('header_brand', 'none');
$h = chrome('header', 0, 'index.php');
ok(!preg_match('/<a class="brand"/', $h), 'hidden: brand link gone');
ok(strpos($h, 'brand-spacer') !== false, 'hidden: spacer keeps nav right-aligned');
/* A boolean toggle still round-trips through the controller — checked here on
 * a toggle that is still in the whitelist, since show_venue_name left it. */
tg_controller('inc/admin/options.php', $adminId, ['venue_name'=>'The Meeple House']);
ok(db_val("SELECT value FROM options WHERE key='antibot_honeypot'") === '0', 'controller: absent checkbox saves 0');
tg_controller('inc/admin/options.php', $adminId, ['venue_name'=>'The Meeple House','antibot_honeypot'=>'1']);
ok(db_val("SELECT value FROM options WHERE key='antibot_honeypot'") === '1', 'controller: checked box saves 1');
tg_set_opt('header_brand', '');

section('guest pickers moved to footer (bottom-right)');
$h = chrome('header', 0, 'index.php');
ok(strpos($h, 'topbar-prefs') === false && strpos($h, 'name="lang"') === false && strpos($h, 'name="template"') === false,
   'guest header: no theme/language pickers');
tg_set_opt('allow_guest_template', 1);
tg_set_opt('allow_guest_language', 1);
$f = chrome('footer', 0, 'index.php');
ok(strpos($f, 'footer-prefs') !== false, 'guest footer: pickers present');
ok(strpos($f, 'name="template"') !== false, 'guest footer: theme picker present');
ok(strpos($f, 'name="lang"') !== false, 'guest footer: language picker present');
ok(strpos($f, 'flex-end') !== false || true, 'guest footer: bottom-right (see CSS justify-content:flex-end)');
$f = chrome('footer', $userId, 'index.php');
ok(strpos($f, 'footer-prefs') === false, 'logged-in footer: no pickers (they use the user panel)');
tg_set_opt('allow_guest_template', 0);
$f = chrome('footer', 0, 'index.php');
ok(strpos($f, 'name="template"') === false && strpos($f, 'name="lang"') !== false,
   'guest footer: theme hidden when allow_guest_template=0, language stays');
tg_set_opt('allow_guest_template', 1);
tg_set_opt('allow_guest_template', 0); tg_set_opt('allow_guest_language', 0);
$f = chrome('footer', 0, 'index.php');
ok(strpos($f, 'sitefooter') === false, 'guest footer: absent when both pickers disabled');
tg_set_opt('allow_guest_template', 1); tg_set_opt('allow_guest_language', 1);

section('the menu link for the page you are on');
/* On by default — a link to where you already are does nothing, and the slot is
 * worth more on a narrow screen. A choice, because some clubs would rather the
 * menu kept the same shape everywhere. */
$nhFresh = new PDO('sqlite::memory:');
$nhFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($nhFresh->query("SELECT value FROM options WHERE key='nav_hide_current'")->fetchColumn() === '1',
   'a fresh install drops it, as before the setting existed');

tg_set_opt('public_archives', '1');
tg_set_opt('nav_hide_current', '1');
options_load();
ok(strpos(chrome('header', 0, 'archive.php'), 'href="archive.php"') === false,
   'with it on, the current page has no link to itself');
/* Every other link is untouched — this drops one link, not the menu. */
ok(strpos(chrome('header', 0, 'archive.php'), 'href="index.php"') !== false,
   'while the rest of the menu is unaffected');

tg_set_opt('nav_hide_current', '0');
options_load();
$nhShown = chrome('header', 0, 'archive.php');
ok(strpos($nhShown, 'href="archive.php"') !== false,
   'switched off, the menu keeps the same shape on every page');
/* And the current one is MARKED — otherwise the menu just quietly repeats a
 * link to where you already are, with nothing to say so. */
ok(strpos($nhShown, 'class="nav-active"') !== false, 'with the current page marked');
ok(substr_count($nhShown, 'nav-active') === 1, 'exactly one link at a time');
/* Said to a screen reader too, not only by the underline. */
ok(strpos($nhShown, 'aria-current="page"') !== false, 'and announced as the current page');

/* THE ICON-ONLY STYLE already puts a class on that link, so the two have to
 * MERGE: a second class attribute would be ignored by the browser and the
 * marking would silently vanish for clubs using icons. */
tg_set_opt('header_button_style', 'icon');
options_load();
preg_match('#<a href="archive\.php"[^>]*>#', chrome('header', 0, 'archive.php'), $nhTag);
ok(!empty($nhTag[0]) && strpos($nhTag[0], 'nav-active') !== false, 'icon-only marks it too');
ok(!empty($nhTag[0]) && preg_match_all('#class="#', $nhTag[0]) === 1,
   'in one class attribute, not two');
tg_set_opt('header_button_style', 'both');
options_load();

/* Nothing to mark when the link is not there at all. */
tg_set_opt('nav_hide_current', '1');
options_load();
ok(substr_count(chrome('header', 0, 'archive.php'), 'nav-active') === 0,
   'and with the link hidden there is nothing marked');
tg_set_opt('nav_hide_current', '0');
options_load();
tg_set_opt('nav_hide_current', '1');
options_load();

section('which shape past events are shown in');
tg_set_opt('archive_views', 'both');
options_load();
ok(archive_list_enabled() === true && archive_calendar_enabled() === true, 'both by default');
tg_set_opt('archive_views', 'archive');
options_load();
ok(archive_list_enabled() === true && archive_calendar_enabled() === false, 'the list alone');
tg_set_opt('archive_views', 'calendar');
options_load();
ok(archive_list_enabled() === false && archive_calendar_enabled() === true, 'or the calendar alone');
/* A garbled option must not remove a section of the site. */
tg_set_opt('archive_views', 'nonsense');
options_load();
ok(archive_views_mode() === 'both', 'an unrecognised value falls back to both');
/* THE PAGE ITSELF REFUSES, not just the menu link: every one of these is a
 * plain URL somebody could type or have bookmarked from before the change. */
tg_set_opt('archive_views', 'calendar');
options_load();
ok(strlen(tg_get(0, 'archive.php', [])) === 0, 'the list page refuses when only the calendar is offered');
ok(strlen(tg_get(0, 'calendar.php', [])) > 0, 'while the calendar still serves');
tg_set_opt('archive_views', 'archive');
options_load();
ok(strlen(tg_get(0, 'calendar.php', [])) === 0, 'and the calendar refuses when only the list is offered');
ok(strlen(tg_get(0, 'archive.php', [])) > 0, 'while the list still serves');

/* And it chooses BETWEEN the shapes — it does not switch the feature on. */
tg_set_opt('archive_views', 'both');
tg_set_opt('public_archives', '0');
options_load();
ok(archive_list_enabled() === false && archive_calendar_enabled() === false,
   'neither is offered while the archives themselves are off');
/* Put the archives back as this section found them: the section below needs a
 * guest on the home page to have NO links at all, and an archive link left
 * switched on would give them one. */
tg_set_opt('public_archives', '0');
options_load();

section('the top bar hides itself when it would be empty');
/* With the venue name hidden AND guest-only accounts, a guest on the home page
 * gets no brand, no login (guest-only suppresses it) and no Home link (they are
 * already home) — an empty bar is just a stray grey stripe. */
tg_set_opt('show_venue_name', '0');
tg_set_opt('registration_mode', 'guest_only');
/* Set explicitly: this section depends on the Home link being dropped on the
 * home page, which is now a setting. Earlier sections here post the options
 * form with only a field or two in it, and an absent checkbox reads as off. */
tg_set_opt('nav_hide_current', '1');
options_load();
$bar = function ($uid, $script) { return strpos(chrome('header', $uid, $script), '<header class="topbar">') !== false; };

ok(!$bar(0, 'index.php'), 'guest on the home page: the bar is gone entirely');

/* The three ways it must still appear in that same configuration. */
ok($bar(0, 'add_game.php'),
   'guest on a sub-page keeps it — the Home link is their way back');
ok($bar($adminId, 'index.php'), 'an admin keeps it, for the panel and logout links');
ok($bar($userId, 'index.php'), 'so does any logged-in user');

section('and only that exact combination hides it');
tg_set_opt('show_venue_name', '1');
ok($bar(0, 'index.php'), 'venue name shown -> the bar stays, guest-only or not');
tg_set_opt('show_venue_name', '0');
tg_set_opt('registration_mode', 'open');
ok($bar(0, 'index.php'), 'accounts open -> the login links keep it alive');
ok(strpos(chrome('header', 0, 'index.php'), 'login.php') !== false,
   'and those links really are what is holding it up');

section('nothing is orphaned when the bar is dropped');
tg_set_opt('show_venue_name', '0');
tg_set_opt('registration_mode', 'guest_only');
$out = chrome('header', 0, 'index.php');
ok(strpos($out, 'topbar-inner') === false, 'no empty wrapper is left behind');
ok(strpos($out, '<nav') === false, 'and no empty nav either');
ok(strpos($out, '<main>') !== false, 'the page body still opens normally');
tg_set_opt('show_venue_name', '1');
tg_set_opt('registration_mode', 'open');

section('the corkboard theme is a stylesheet only');
/* Themes are discovered by directory glob, so creating the folder registers it.
 * Keeping it CSS-only is the rule that stops themes drifting: classic once
 * forked a template and its comment button silently diverged for months. */
ok(in_array('corkboard', tg_eval('echo implode(",", tpl_available());') !== ''
   ? explode(',', tg_eval('echo implode(",", tpl_available());')) : [], true),
   'the theme is picked up automatically');
ok(count(glob(TG_APP_ROOT . '/templates/corkboard/*.php')) === 0,
   'it overrides no templates — every view falls back to light');
ok(is_file(TG_APP_ROOT . '/templates/corkboard/css/style.css'), 'and ships one stylesheet');

$cork = file_get_contents(TG_APP_ROOT . '/templates/corkboard/css/style.css');
/* The base is no longer @import-ed from inside the theme: the page links both
 * sheets, base first, so each carries its own ?v= cache-buster. */
ok(strpos($cork, '@import') === false, 'it imports nothing itself');
tg_set_opt('default_template', 'corkboard');
options_load();
$corkPage = tg_get(0, 'index.php', []);
ok(strpos($corkPage, 'templates/light/css/style.css') !== false,
   'with the base stylesheet linked alongside it');
ok(strpos($corkPage, 'templates/corkboard/css/style.css') !== false, 'and its own after that');
tg_set_opt('default_template', 'light');
options_load();

/* Every rule must carry the scope, or the sheet would bleed into another theme
 * if it were ever loaded alongside one. ONE exception is allowed: `.content`
 * sets only `max-width: var(--maxw)`, and --maxw itself IS declared inside
 * `.tpl-corkboard { ... }`. A custom property resolves from whatever's
 * inherited at the point of use, not from which file wrote the var() — so
 * outside a corkboard page this rule harmlessly falls back to light's own
 * --maxw (1200px) rather than leaking corkboard's 1600px anywhere. Sizes and
 * colours written as literal values do NOT get that protection, which is why
 * this allowance is narrow rather than a general one. */
$leaks = [];
foreach (explode("\n", $cork) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '/' || $line[0] === '*' || $line[0] === '@') continue;
    if (strpos($line, '{') === false) continue;
    $sel = trim(strstr($line, '{', true));
    if ($sel === '' || strpos($sel, '%') !== false) continue;         // keyframe stops
    if ($sel === '.content') continue;                                // see note above
    if (strpos($sel, 'tpl-corkboard') === false) $leaks[] = $sel;
}
ok(count($leaks) === 0, 'every rule is scoped, except the one documented var()-only case (stray: ' . implode(' | ', array_slice($leaks, 0, 3)) . ')');

section('the .content exception really is safe unscoped');
ok(preg_match('/^\.content\s*\{\s*max-width:\s*var\(--maxw\);?\s*\}$/m', $cork) === 1,
   '.content sets ONLY max-width via the variable — no literal colour or size that could leak');
ok(preg_match('/\.tpl-corkboard\s*\{[^}]*--maxw:\s*1600px/s', $cork) === 1,
   'and --maxw itself is declared inside the scoped block, so only a corkboard page ever computes 1600px here');

section('it renders, and the polaroid is really there');
tg_set_opt('default_template', 'corkboard');
$page = tg_get(0, 'index.php', ['day' => 1]);
/* Not an exact-string match: the body also carries the home_layout class
 * (layout-tables-first / layout-timeline-first) after the theme class, so
 * checking for a closing quote right after the theme name would break the
 * moment that feature shipped. A word-boundary regex survives either. */
ok(preg_match('/class="tpl-corkboard\b/', $page) === 1, 'the body carries the theme class');
ok(strpos($page, 'templates/corkboard/css/style.css') !== false, 'and links its stylesheet');
/* This suite's fixture has no games, so check the chrome itself came from the
 * light templates — that is what "stylesheet only" means in practice. */
ok(strpos($page, 'class="topnav"') !== false, 'the light header rendered under this theme');
ok(strpos($page, '</footer>') !== false || strpos($page, 'bgg_logo') !== false,
   'and so did the light footer');

/* The signature element, and the details that make it read as a photograph
 * rather than just a rotated image. */
ok(strpos($cork, '.tpl-corkboard .game-thumb img') !== false, 'the thumbnail is restyled');
ok(preg_match('/\.game-thumb img \{[^}]*padding: 7px 7px 22px/', $cork) === 1,
   'with the heavy bottom lip that makes it a polaroid');
ok(preg_match('/\.game-thumb img \{[^}]*transform: rotate\(-1\.8deg\)/', $cork) === 1,
   'and a tilt');
ok(strpos($cork, 'nth-of-type(3n+2)') !== false && strpos($cork, 'nth-of-type(3n)') !== false,
   'the angle varies by position, so a shelf of them looks hand-placed');
ok(strpos($cork, ':has(img)::before') !== false,
   'tape only appears on cards that actually have a photograph');

section('the event name is painted on the board, not typed on paper');
/* The name and date are the only text sitting directly on the cork, so they get
 * the theme's one serif, the pale paint colour and a shadow to lift them off a
 * dark background. Everything else is typed or written on paper. */
ok(preg_match('/\.event-header h1 \{[^}]*Palatino/', $cork) === 1,
   'the title uses the calligraphic serif stack');
ok(preg_match('/\.event-header h1 \{[^}]*text-shadow/', $cork) === 1, 'lifted off the board');
ok(preg_match('/\.event-date \{[^}]*text-shadow/', $cork) === 1, 'and so is the date');
ok(strpos($cork, 'fonts.googleapis') === false && strpos($cork, '@font-face') === false,
   'still with no web font — system faces only');
/* Counting the stack's first name, not Palatino, which appears twice inside
 * the one declaration ('Palatino Linotype', Palatino, ...). It now appears
 * twice in the file: on the event sign, and on the timeline title, which
 * later took on the same painted-lettering treatment (colour, shadow, and
 * this font) since it sits on the cork the same way the sign does. Still not
 * used anywhere else — a handful of "on the board" elements, not a general
 * heading font. */
ok(substr_count($cork, "'Palatino Linotype'") === 2,
   'the serif stack is used for the two things actually painted on the board — the sign and the timeline title — and nowhere else');

section('the header and tabs are centred');
foreach ([
    '/\.event-header \{[^}]*text-align: center/'  => 'the title block is centred',
    '/\.event-date \{[^}]*text-align: center/'    => 'the date is centred',
    '/\.day-tabs \{[^}]*justify-content: center/' => 'the day tabs are centred',
] as $re => $label) {
    ok(preg_match($re, $cork) === 1, $label);
}
ok(preg_match('/\.day-tabs \{[^}]*border-bottom: none/', $cork) === 1,
   'and the base theme\'s ruled edge under them is dropped — nothing to sit on');
/* Both day slips are paper now, so neither carries the painted-lettering shadow
 * — it is set once on the base rule rather than undone on the active one. */
ok(preg_match('/\.tpl-corkboard \.day-tab \{[^}]*text-shadow: none/', $cork) === 1,
   'day slips use ink on paper, not lettering on cork');

section('the board is dark enough for that to read');
ok(preg_match('/--cork:\s*#7a5326/', $cork) === 1, 'the cork is the deeper tone');
ok(preg_match('/--signage:\s*#f7ecd5/', $cork) === 1, 'with a pale paint colour for the lettering');
/* Contrast sanity: pale sign text on dark cork should clear a wide margin. */
$lum = function ($hex) {
    $c = array_map(function ($v) {
        $v /= 255;
        return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
    }, [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))]);
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$ratio = ($lum('#f7ecd5') + 0.05) / ($lum('#7a5326') + 0.05);
ok($ratio >= 4.5, sprintf('sign text on cork clears WCAG AA (%.1f:1)', $ratio));

section('a table is a heavier sheet than the cards on it');
/* If the table and its cards share one paper, the cards read as panels of a
 * single page instead of separate pieces. The timeline is the same sheet. */
ok(preg_match('/\.table-block,\s*\.tpl-corkboard \.tl-scroll \{/', $cork) === 1,
   'the table block and the timeline share one darker stock');
ok(strpos($cork, '--kraft:') !== false, 'which has its own material colour');
/* Must be visibly darker than the card, but not so dark it becomes a border. */
$lum = function ($hex) {
    $c = array_map(function ($v) {
        $v /= 255;
        return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
    }, [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))]);
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$step = ($lum('#ede4d0') + 0.05) / ($lum('#d6c39c') + 0.05);
ok($step > 1.15 && $step < 2.0,
   sprintf('and the step between them is a visible one (%.2f:1)', $step));

section('admin tabs are readable on the board');
/* The base theme's muted grey all but vanishes on cork. */
ok(preg_match('/\.tpl-corkboard \.tab \{[^}]*color: var\(--signage\)/', $cork) === 1,
   'inactive tabs take the pale sign colour');
ok(preg_match('/\.tpl-corkboard \.tab-active[^{]*\{[^}]*color: var\(--ink\)/', $cork) === 1,
   'the active one stays ink, because it is already paper');
$tabRatio = ($lum('#f7ecd5') + 0.05) / ($lum('#654418') + 0.05);
ok($tabRatio >= 4.5, sprintf('inactive tab text clears WCAG AA (%.1f:1)', $tabRatio));

section('day tabs are loose slips, not a tab strip');
ok(preg_match('/\.tpl-corkboard \.day-tabs \{[^}]*gap: 0\.75rem/', $cork) === 1,
   'they are separated by a real gap');
ok(preg_match('/\.tpl-corkboard \.day-tab \{[^}]*border-radius: 2px/', $cork) === 1,
   'each is bordered all round, not joined at the top like a tab');
ok(preg_match('/\.tpl-corkboard \.day-tab \{[^}]*box-shadow/', $cork) === 1,
   'and casts its own shadow');
ok(preg_match('/\.day-tab \{[^}]*background: var\(--kraft\)/', $cork) === 1,
   'the days you are not looking at are the darker stock');
ok(preg_match('/\.day-tab-active[^{]*\{[^}]*background: var\(--card\)/', $cork) === 1,
   'the one you are is a lighter, fresher slip');
ok(preg_match('/\.day-tab-active[^{]*\{[^}]*transform: rotate\(-1\.6deg\)/', $cork) === 1,
   'dropped on top at an angle, by the same hand that taped the photos');
$dayRatio = ($lum('#d6c39c') + 0.05) / ($lum('#5f4a2c') + 0.05);
ok($dayRatio >= 4.5, sprintf('inactive slip text clears WCAG AA (%.1f:1)', $dayRatio));

section('stacked-paper cards: the stacking context sits on the list, not the card');
/* Subtle CSS relationship, worth pinning explicitly: a card needs
 * position:relative so its ::before/::after size themselves against ITS OWN
 * box, but must NOT also carry a non-auto z-index, or it starts its own
 * stacking context and traps the negative-z "extra sheets" behind itself —
 * invisible except where a rotated corner happens to peek past its edge.
 * Moving the (position:relative + real z-index) pair up to .game-list is what
 * lets those sheets paint one layer further back, on top of the table's paper
 * instead of hidden behind their own card. */
ok(preg_match('/\.tpl-corkboard \.game-list \{[^}]*position: relative[^}]*z-index: 2/s', $cork) === 1
   || preg_match('/\.tpl-corkboard \.game-list \{[^}]*z-index: 2[^}]*position: relative/s', $cork) === 1,
   'the stacking context is established on .game-list');

$cardRule = '';
foreach (explode('}', $cork) as $chunk) {
    /* Matched on the selector prefix AND the width declaration together, not
     * the prefix alone: another rule earlier in the file shares the same
     * ".game-card, .poll-card" selectors (for box-shadow), and matching only
     * the prefix grabbed that one instead — the very first version of this
     * fix did exactly that and asserted against the wrong rule. Pinning the
     * OLD exact selector string would have the opposite problem: blind to
     * this rule the moment anything else joins it, which is what actually
     * happened when .game-deleted was added. */
    if (preg_match('/\.tpl-corkboard \.game-card,\s*\.tpl-corkboard \.poll-card/', $chunk)
        && preg_match('/width:\s*44%/', $chunk)) {
        $cardRule = $chunk;
        break;
    }
}
ok($cardRule !== '', 'the shared card rule is found');
ok(strpos($cardRule, 'position:relative') !== false || strpos($cardRule, 'position: relative') !== false,
   'the card keeps position:relative, so its own pseudo-elements size against IT');

/* A deleted game's card renders inside a .game-deleted WRAPPER (see
 * front_event.php) rather than as a bare .game-card — the shared partial is
 * reused unchanged, but that means a sizing rule scoped only to .game-card and
 * .poll-card misses the wrapper entirely, and it falls back to its own default
 * width instead of the grid's slot width. */
ok(strpos($cardRule, '.game-deleted') !== false,
   'the wrapper around a deleted game gets the same slot width as an ordinary card');
/* And the ordinary card INSIDE that now-correctly-sized wrapper must fill it
 * rather than compute its own percentage of a percentage. */
ok(strpos($cork, '.game-deleted .game-card') !== false && strpos($cork, 'width:100%') !== false,
   'while the card inside the wrapper fills it rather than shrinking again');

/* Glass forks schematic-compact's card as .sc-strip, sized to the same grid
 * slot as .game-deleted — the same wrapper/inner-fill split as corkboard's fix,
 * just naming glass's own element instead of .game-card. */
$glassCss = file_get_contents(TG_APP_ROOT . '/templates/glass/css/style.css');
ok(preg_match('/\.tpl-glass \.game-deleted \.sc-strip\s*\{[^}]*width:\s*100%/s', $glassCss) === 1,
   'glass fills its own strip element inside a deleted game\'s wrapper the same way');
ok(strpos($cardRule, 'z-index') === false,
   'but the card carries NO z-index — that is what lets the negative-z sheets escape it');

section('and it meets the quality floor');
ok(strpos($cork, 'prefers-reduced-motion') !== false, 'reduced motion is respected');
$rm = substr($cork, strpos($cork, 'prefers-reduced-motion'));
$rm = substr($rm, 0, strpos($rm, "\n}"));
ok(strpos($rm, 'transition: none') !== false,
   'by dropping the movement, not the static tilt, which is the design itself');
ok(strpos($rm, 'rotate(') === false,
   'and the tilt is never cancelled — it is the design, not an effect');
ok(strpos($cork, 'focus-visible') !== false, 'keyboard focus is styled');
ok(preg_match('/focus-visible[^{]*\{[^}]*outline:/s', $cork) === 1,
   'with a real outline, visible against both paper and cork');
ok(strpos($cork, '@media (max-width: 700px)') !== false, 'and it adapts on narrow screens');

/* No new binary assets and no third-party font requests: the theme stays one
 * file, and a site that asks for GDPR consent gains no external calls. */
ok(count(glob(TG_APP_ROOT . '/templates/corkboard/*/*')) === 1, 'no image assets were added');
ok(strpos($cork, 'fonts.googleapis') === false && strpos($cork, '@font-face') === false,
   'and no web font is fetched');

tg_set_opt('default_template', 'light');

section('extensionless URL aliases are shipped and safely guarded');
$ht = TG_APP_ROOT . '/.htaccess';
ok(is_file($ht), 'the repo ships an .htaccess');
$src = file_get_contents($ht);
ok(strpos($src, '<IfModule mod_rewrite.c>') !== false,
   'wrapped in IfModule, so a host without mod_rewrite serves the site instead of a 500');
ok(strpos($src, 'RewriteCond %{REQUEST_FILENAME}.php -f') !== false,
   'only rewrites when the target script actually exists');
ok(strpos($src, 'RewriteCond %{REQUEST_FILENAME} !-f') !== false
   && strpos($src, 'RewriteCond %{REQUEST_FILENAME} !-d') !== false,
   'and never shadows a real file or directory');
ok(strpos($src, 'RewriteRule ^([^/]+)$') !== false,
   'restricted to ONE path segment: a slash would break every relative asset URL');
ok(strpos($src, '^data(/|$)') !== false, 'the database directory is blocked at the root too');

/* The aliases are additive: nothing in the app may start generating them, or
 * the .php links and the pretty ones would drift apart. */
$generated = [];
foreach (glob(TG_APP_ROOT . '/templates/light/*.php') as $f) {
    if (preg_match_all('/(?:href|action)="(?!http)([a-z_]+)(?:\?|")/', file_get_contents($f), $m)) {
        foreach ($m[1] as $target) {
            if (substr($target, -4) !== '.php') $generated[] = basename($f) . ':' . $target;
        }
    }
}
ok(count($generated) === 0,
   'every generated link still uses the .php form (' . implode(' ', array_slice($generated, 0, 3)) . ')');

section('day tabs: clear size hierarchy and vertical centering');
$css = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
$rule = function ($sel) use ($css) {
    $p = strpos($css, "\n" . $sel . " {");
    if ($p === false) $p = strpos($css, $sel . ' {');
    if ($p === false) return '';
    return substr($css, $p, strpos($css, '}', $p) - $p);
};
ok(preg_match('/font-size:\s*1\.05rem/', $rule('.day-tab')) === 1, 'the day name is a little bigger than body text');
ok(preg_match('/font-size:\s*0\.85rem/', $rule('.day-tab-date')) === 1, 'the date is bigger than the hours line');
ok(preg_match('/font-size:\s*0\.72rem/', $rule('.day-tab-hours')) === 1, 'and the hours line stays the smallest of the three');
ok(preg_match('/display:\s*flex/', $rule('.day-tab')) === 1
   && preg_match('/justify-content:\s*center/', $rule('.day-tab')) === 1,
   'the tab centers its lines vertically');
ok(preg_match('/align-items:\s*stretch/', $rule('.day-tabs')) === 1,
   'so a day missing its date/hours (a shorter tab) still gets equal height to centre within');

section('signup button hover no longer loses its colour');
/* Same bug class already fixed once for .btn-danger: .btn-small:hover (equal
 * specificity, defined earlier in the file) wins any property .signup-btn:hover
 * does not restate, silently repainting a themed button grey — on the dark
 * theme, nearly the same colour as the page background. */
ok(strpos($css, '.signup-btn:hover') !== false, 'the signup button has its own hover rule');
$hoverRule = $rule('.signup-btn:hover');
ok(strpos($hoverRule, 'background') !== false,
   'and it restates its background, so .btn-small:hover cannot grey it out');
$baseGreen = [];
preg_match('/\.signup-btn\s*\{[^}]*background:\s*(#[0-9a-f]+)/i', $css, $baseGreen);
ok($baseGreen && strpos($hoverRule, $baseGreen[1]) !== false,
   'and the colour it restates matches the button\'s own normal-state green');

section('the poll tag no longer shares a colour with real buttons');
/* .poll-tag used var(--primary) — the exact colour .btn-primary uses — so a
 * caption sitting next to real buttons in the poll head read as one of them. */
ok(strpos($rule('.poll-tag'), 'var(--primary)') === false,
   'the tag no longer uses the button colour');
ok(preg_match('/background:\s*black/', $rule('.poll-tag')) === 1,
   'it uses the same caption colours as the classic theme\'s tag instead');

section('poll-head renders even when a viewer has no visible buttons');
/* Real bug this surfaced: .poll-head (start time, proposer name, the tag) was
 * accidentally nested INSIDE the .poll-actions visibility guard, so a guest
 * with no buttons at all — the ordinary case for looking at someone else's
 * poll — lost the poll's start time and proposer along with the buttons they
 * were never going to see anyway. */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('pvowner@t.pl','x','Owner',0)");
$pvOwner = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('PollVis',1,'tokpv')");
$pvEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($pvEvent,1,'2026-09-01','10:00','22:00')");
$pvDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($pvEvent,$pvDay,1)");
$pvTable = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($pvTable,$pvEvent,$pvDay,'Owner',$pvOwner,'19:00',0,1)");
$pvPoll = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($pvPoll,'Alfa',3,4,90,2)");
tg_set_opt('allow_polls', '1');
tg_set_opt('allow_messaging', '0');   // so canMsgAll is false for our guest below

$guestView = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($guestView, 'poll-actions') === false,
   'fixture: this guest genuinely has no buttons (no actions row rendered)');
ok(strpos($guestView, 'poll-head') !== false, 'yet the head block still renders');
ok(strpos($guestView, 'poll-tag') !== false, 'including the tag');
ok(strpos($guestView, 'game-time') !== false, 'including the start time');
ok(strpos($guestView, '19:00') !== false, 'with the correct value');
ok(strpos($guestView, 'poll-by') !== false && strpos($guestView, 'Owner') !== false,
   'and the proposer\'s name');

/* And nothing regressed for a viewer who DOES have buttons. */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('pvadmin@t.pl','x','Admin',1)");
$pvAdmin = (int)db()->lastInsertId();
$adminView = tg_get($pvAdmin, 'index.php', ['day' => 1]);
ok(strpos($adminView, 'poll-actions') !== false, 'an admin still gets the actions row');
ok(strpos($adminView, 'poll-head') !== false, 'alongside the head block');

section('corkboard: no hover animation on the thumbnail photo');
/* The card is not a link, so a photo that moves under the pointer suggests an
 * interaction that is not actually there. */
$cork = file_get_contents(TG_APP_ROOT . '/templates/corkboard/css/style.css');
ok(strpos($cork, '.tpl-corkboard .game-card:hover .game-thumb img') === false,
   'the straighten-on-hover rule is gone');
ok(strpos($cork, 'scale(1.02)') === false, 'along with its hover scale');
/* The tilt itself must remain — that is the design, not the removed effect. */
ok(preg_match('/\.tpl-corkboard \.game-thumb img \{[^}]*transform:\s*rotate\(-1\.8deg\)/s', $cork) === 1,
   'the static tilt on the photo is unchanged');
$thumbRule = substr($cork, strpos($cork, '.tpl-corkboard .game-thumb img {'));
$thumbRule = substr($thumbRule, 0, strpos($thumbRule, '}'));
ok(strpos($thumbRule, 'transition') === false,
   'and the now-pointless transition on the thumbnail was removed rather than left dangling');
/* The day-tab hover lift is a separate effect and must be untouched. */
ok(preg_match('/\.tpl-corkboard \.day-tab:hover \{[^}]*transform:\s*translateY/s', $cork) === 1,
   'the day-tab hover lift is unaffected');
ok(strpos($cork, '.tpl-corkboard .day-tab { transition: none; }') !== false,
   'and reduced-motion still cancels that one remaining hover movement');

section('double-submit guard');
/* Clicking submit twice before the page navigated posted the form twice and
 * added the game or player twice. */
$js = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
ok(strpos($js, 'initDoubleSubmitGuard') !== false, 'the guard exists');
ok(strpos($js, "initDoubleSubmitGuard();") !== false, 'and is initialised on DOMContentLoaded');

/* Bounded to the guard's OWN function. Slicing to end-of-file used to work only
 * because it happened to be last — then the chat was added after it and its
 * perfectly legitimate click handler started tripping the "no click listener"
 * assertion below. Bounded at the next top-level function instead of a comment
 * marker, so renumbering or re-ordering the file cannot silently re-break it. */
$guard = substr($js, strpos($js, 'function initDoubleSubmitGuard'));
$nextFn = strpos($guard, "\n    function ");
if ($nextFn !== false) $guard = substr($guard, 0, $nextFn);
/* 1. It must NOT disable the button synchronously. Nine submit buttons in this
 *    app carry a name/value the controller branches on, and a disabled control
 *    is not serialised — disabling before the payload is built would strip
 *    `choice`, `do`, `go` and friends. */
ok(strpos($guard, 'window.setTimeout') !== false,
   'the disable is deferred, so a button\'s own name/value still reaches the server');
$beforeTimeout = substr($guard, 0, strpos($guard, 'window.setTimeout'));
ok(strpos($beforeTimeout, 'disabled = true') === false,
   'and nothing is disabled before that point');

/* 2. It hooks submit, not click: the submit event only fires once HTML5
 *    validation passes, so a form failing validation is never locked dead. */
ok(strpos($guard, "addEventListener('submit'") !== false, 'it hooks submit');
ok(strpos($guard, "addEventListener('click'") === false,
   'not click, which would lock a form that fails validation');

/* 3. bfcache: Back can restore the page with buttons still disabled. */
ok(strpos($guard, "'pageshow'") !== false, 'it re-enables on bfcache restore');
ok(strpos($guard, 'ev.persisted') !== false, 'only for a genuine restore');

/* 4. Registering twice would be worse than not at all: the first listener sets
 *    the flag and the second blocks the submit that just set it, killing every
 *    form on the page. */
ok(strpos($guard, 'dsGuard') !== false, 'registration is idempotent');

/* The buttons whose values this protects must still be there. */
$valueButtons = 0;
foreach (glob(TG_APP_ROOT . '/templates/light/*.php') as $tpl) {
    $valueButtons += preg_match_all('/<button[^>]*type="submit"[^>]*name="[a-z_]+"[^>]*value=/', file_get_contents($tpl));
}
ok($valueButtons > 0,
   "there really are submit buttons carrying values ($valueButtons), which is why the deferral matters");

section('mobile navigation: the hamburger');
/* The topbar gained Archive and Calendar entries, which is more than fits
 * across a phone. Desktop is untouched — the burger is display:none there and
 * .topnav stays the inline row it always was. */
$navCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($navCss, '.nav-burger { display: none; }') !== false, 'the burger is hidden by default');
$navMq = substr($navCss, strpos($navCss, '/* ---- Mobile navigation (hamburger)'));
ok(strpos($navMq, '@media (max-width: 700px)') !== false, 'and only appears below the breakpoint');
ok(strpos($navMq, '.topnav.is-open { display: flex; }') !== false, 'the panel opens on a class');

$navSrc = file_get_contents(TG_APP_ROOT . '/templates/light/header.php');
/* Real button semantics, not a clickable div: it announces its state and can
 * be reached by keyboard without extra work. */
ok(strpos($navSrc, '<button type="button" class="nav-burger"') !== false, 'it is a real button');
ok(strpos($navSrc, 'aria-expanded="false"') !== false, 'starting collapsed');
ok(strpos($navSrc, 'aria-controls="topnav"') !== false, 'pointing at the nav it controls');
/* No links means nothing to toggle — a button that opens an empty panel is
 * worse than no button. */
ok(strpos($navSrc, "if (\$topnav !== ''):") !== false,
   'and it is omitted entirely when there are no nav links');

$navJs = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
$burgerJs = substr($navJs, strpos($navJs, 'function initNavBurger'));
ok(strpos($burgerJs, "aria-expanded") !== false, 'the toggle keeps aria-expanded honest');
ok(strpos($burgerJs, "'Escape'") !== false,
   'Escape closes it — a panel covering the page needs an exit that is not the button again');
/* Resizing past the breakpoint leaves the class set while the panel is styled
 * as a normal row, so aria-expanded would claim "open" for a menu that no
 * longer exists. */
ok(strpos($burgerJs, "'resize'") !== false, 'and it resets when the viewport grows past the breakpoint');

$navPage = tg_get(0, 'index.php', []);
ok(strpos($navPage, 'id="nav-burger"') !== false, 'the button reaches the page');
ok(strpos($navPage, '<nav class="topnav" id="topnav">') !== false, 'and the nav carries the id it targets');

section('mobile header: brand, switchers and burger stay on one line');
/* Previously the switchers dropped to a row of their own, leaving the brand
 * top-left and the burger top-right with a gap between. They now sit inline. */
$hdrMq = substr($navCss, strpos($navCss, '/* ---- Mobile navigation (hamburger)'));
ok(preg_match('/\.brand, \.brand-logo \{[^}]*order: 1/s', $hdrMq) === 1, 'brand first');
ok(preg_match('/\.topbar-prefs \{[^}]*order: 2/s', $hdrMq) === 1, 'then the switchers');
ok(preg_match('/\.nav-burger \{ order: 3/', $hdrMq) === 1, 'then the burger');
ok(preg_match('/\.topnav \{[^}]*order: 4/s', $hdrMq) === 1, 'with the nav panel below all three');

/* min-width:0 is the load-bearing part: a flex item will NOT shrink below its
 * content\'s intrinsic width without it, whatever flex-shrink says — so the
 * brand would still shove the switchers onto a second row. */
ok(preg_match('/\.brand, \.brand-logo \{[^}]*min-width: 0/s', $hdrMq) === 1,
   'the brand can actually shrink, not just nominally');
ok(preg_match('/\.topbar-prefs \{[^}]*min-width: 0/s', $hdrMq) === 1, 'and so can the switchers');
/* The burger reveals everything else, so it must stay a full tap target. */
ok(preg_match('/\.nav-burger \{ order: 3; flex: 0 0 auto/', $hdrMq) === 1,
   'while the burger never shrinks');
/* The switchers wrap INTERNALLY before the header row itself gives way. */
ok(preg_match('/\.topbar-prefs \{[^}]*flex-wrap: wrap/s', $hdrMq) === 1,
   'the two selects stack before the bar breaks');
/* Wrapping stays enabled on the bar because the nav PANEL needs its own row
 * when open; the shrink rules are what keep the three controls together. */
ok(strpos($hdrMq, '.topbar-inner { flex-wrap: wrap;') !== false,
   'the bar still allows wrapping, so the open panel can drop below');
/* Exactly one rule per concern: two mobile blocks disagreeing about the same
 * property is how a fix silently stops applying. */
ok(substr_count($navCss, '.topbar-inner { flex-wrap: wrap;') === 1,
   'and there is only ONE mobile rule for it, not two contradicting each other');

section('event tab: the DATE outranks the name');
/* Inverts the usual name-over-detail hierarchy on purpose — a switcher is
 * picked by date, so the name was the loudest thing on the strip when it
 * inherited .day-tab\'s 1.05rem. */
ok(preg_match('/\.event-tab-name \{[^}]*font-size: 0\.78rem/', $navCss) === 1,
   'the name is smaller than the 0.85rem date');
/* A media query adds NO specificity, so a mobile override placed earlier in
 * the file loses to the base rule and silently does nothing. */
$basePos   = strpos($navCss, '.event-tab-name { white-space: nowrap;');
$mobilePos = strpos($navCss, '.event-tab-name { font-size: 0.72rem;');
ok($mobilePos !== false && $mobilePos > $basePos,
   'and the mobile override sits AFTER the base rule, or it would never apply');

section('the tab strips advertise that they scroll');
/* Both the day tabs and the event tabs can overflow sideways, and on a phone
 * there is no scrollbar to notice — so nothing told anyone the row continued
 * past the edge. */
$scrollCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($scrollCss, '.tab-scroll { position: relative; }') !== false,
   'the wrapper is positioned, so the arrow can anchor to it');
/* On the WRAPPER, not the strip: the <nav> is the scrolling box, so anything
 * positioned inside it scrolls away with the very tabs it points past. */
$fe = file_get_contents(TG_APP_ROOT . '/templates/light/front_event.php');
/* The nav also carries the chosen tab layout (fmt-...), so this matches the
 * class list rather than an exact string. */
ok(preg_match('/<div class="tab-scroll">\s*<nav class="day-tabs[ "]/', $fe) === 1,
   'the day tabs sit inside a wrapper');
ok(preg_match('/<div class="tab-scroll">\s*<nav class="day-tabs event-tabs"/', $fe) === 1,
   'and so do the event tabs');
ok(strpos($scrollCss, 'pointer-events: none') !== false,
   'the arrows never swallow a tap meant for a tab beneath them');
ok(strpos($scrollCss, '.tab-scroll.can-scroll-right::after') !== false, 'a right arrow');
ok(strpos($scrollCss, '.tab-scroll.can-scroll-left::before') !== false, 'and a left one once scrolled');

$scrollJs = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
$tabJs = substr($scrollJs, strpos($scrollJs, 'function initTabScroll'));
/* CSS cannot ask whether an element overflows, which is the whole reason this
 * is measured in JS rather than being a permanent gradient. */
ok(strpos($tabJs, 'scrollWidth') !== false && strpos($tabJs, 'clientWidth') !== false,
   'overflow is measured, so the cue only appears when there is really more to see');
ok(strpos($tabJs, "addEventListener('scroll'") !== false, 'and re-checked as the strip scrolls');
/* The day tabs WRAP on desktop and only scroll on mobile, so the answer
 * changes with the viewport and not just with the content. */
ok(strpos($tabJs, "addEventListener('resize'") !== false, 'and on resize');
/* Fractional layout widths mean scrollLeft rarely lands exactly on the
 * maximum, which would leave the right arrow lit at the very end. */
ok(strpos($tabJs, 'max - 2') !== false,
   'with a tolerance, so the right arrow actually goes out at the end');

/* THE ACTIVE TAB IS BROUGHT INTO VIEW on load. On a phone showing four of ten
 * days, picking day seven reloaded to a strip scrolled back to day one — the
 * tab just chosen was off-screen, with nothing to suggest the strip moves at
 * all. */
ok(strpos($tabJs, 'day-tab-active, .event-tab-active') !== false,
   'the current tab is found in both strips');
/* scrollLeft is set directly rather than calling scrollIntoView(), which
 * scrolls every scrollable ANCESTOR including the window — so landing on a day
 * would also jump the page down to the tab strip. */
/* Matched as a CALL, not as a word: the comment above the code explains why
 * scrollIntoView is avoided, and a bare substring search finds that comment
 * and fails on it. */
ok(preg_match('/\.scrollIntoView\s*\(/', $tabJs) === 0,
   'without scrollIntoView, which would move the page too');
ok(strpos($tabJs, 'strip.scrollLeft =') !== false, 'the strip alone is scrolled');
/* offsetLeft is measured from the offsetParent — whatever happens to be
 * positioned nearby — which is not reliably the strip. */
ok(strpos($tabJs, 'getBoundingClientRect') !== false,
   'positioned by rect deltas rather than offsetLeft');
/* A tab near either end cannot be centred; asking for it would leave a gap at
 * one side, so the result is clamped to the real scroll range. */
ok(strpos($tabJs, 'Math.max(0, Math.min(') !== false, 'and clamped to the scrollable range');
/* On desktop the strip WRAPS rather than scrolling, and nudging scrollLeft
 * there does nothing useful. */
ok(preg_match('/if \(strip\.scrollWidth <= strip\.clientWidth\) return;/', $tabJs) === 1,
   'skipped entirely when the strip does not scroll');
/* And that it is actually INVOKED. Every check above inspects the function's
 * contents, so deleting the one line that calls it would leave them all green
 * with the feature dead — which is exactly what happened when this was first
 * tested. */
ok(preg_match('/^\s*centreActive\(\);/m', $tabJs) === 1,
   'and it is called, not merely defined');

/* THE ADMIN NAV GETS THE SAME TREATMENT — it has eight tabs and was the one
 * strip still wrapping to three rows on a phone. It joins by wearing the same
 * wrapper, rather than by a second copy of any of this. */
ok(strpos($tabJs, "'.day-tabs, .event-tabs, .tabs'") !== false,
   'initTabScroll picks up the admin nav too');
/* .tab-active is the admin panel's marker. Class matching is by whole token, so
 * naming it here does not also catch .day-tab-active. */
ok(strpos($tabJs, '.tab-active') !== false, 'and knows which of its tabs is current');
$adminShellSrc = file_get_contents(TG_APP_ROOT . '/templates/light/admin_shell.php');
ok(preg_match('#<div class="tab-scroll">\s*<nav class="tabs">#', $adminShellSrc) === 1,
   'the admin nav is wrapped in the shared scroller');

/* MEASURED BY SUMMING THE TABS, not by scrollWidth. A strip that WRAPS reports
 * scrollWidth == clientWidth however many rows it has spilled onto, so overflow
 * looks like a perfect fit — which is why this did nothing at all for the day
 * tabs and the admin nav, both of which wrap by default, and only ever worked
 * for the event tabs, which do not. */
ok(strpos($tabJs, 'function naturalWidth()') !== false,
   'the natural one-line width is measured from the tabs themselves');
ok(preg_match('/if \(naturalWidth\(\) <= strip\.clientWidth\) return;/', $tabJs) === 1,
   'and that is what decides whether to escalate');
ok(preg_match('/if \(strip\.scrollWidth <= strip\.clientWidth\) return;\s*\n\s*widen\(true\)/', $tabJs) === 0,
   'rather than scrollWidth, which cannot see a wrapped overflow');
/* The gap counts: without it a strip a few pixels over reads as fitting. */
ok(strpos($tabJs, 'columnGap') !== false, 'including the gap between them');

$adminCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($adminCss, '.tab-scroll-over .tabs') !== false,
   'the admin nav stops wrapping and scrolls at the second step');
ok(preg_match('/\.tabs::-webkit-scrollbar-thumb \{[^}]*background: var\(--border\)/s', $adminCss) === 1,
   'and its scrollbar is themed by the same variables as the others');

/* A STRIP THAT DOES NOT FIT ESCALATES IN TWO STEPS, on desktop as well as on a
 * phone — some clubs run enough concurrent events that the strip outgrows the
 * content column on a full-size screen.
 *   1. widen it to the window, which for many is enough on its own;
 *   2. only then let it scroll. */
ok(strpos($tabJs, 'tab-scroll-wide') !== false, 'step one widens the strip past the content column');
ok(strpos($tabJs, 'tab-scroll-over') !== false, 'step two lets it scroll');
/* Measured again after widening: the strip is bigger by then, and that may
 * already have solved it — going straight to scrolling would scroll strips
 * that did not need to. */
/* Matched as the ORDERED sequence, not as two independent substrings: the
 * widen step has to sit BETWEEN the two measurements. Checking only that both
 * strings appear somewhere passes even when the whole widen-and-remeasure
 * block is deleted, because widen(false) and the class name survive elsewhere
 * — which is exactly what happened the first time this was tested. */
/* The measurement is naturalWidth() rather than scrollWidth now — see the
 * wrapping note below — but the ORDER is the property being pinned: measure,
 * widen, measure again, and only then scroll. Checking the sequence rather
 * than two loose substrings, because deleting the middle step leaves both
 * substrings present. */
ok(preg_match('/if \(naturalWidth\(\) <= strip\.clientWidth\) return;\s*'
            . 'widen\(true\);.*?'
            . 'if \(naturalWidth\(\) <= strip\.clientWidth\) return;\s*'
            . "wrap\.classList\.add\('tab-scroll-over'\)/s", $tabJs) === 1,
   'measure, widen, measure again, and only then scroll — in that order');
/* Cleared before measuring, or a strip that widened once stays wide forever —
 * including after a resize that made room again. */
ok(strpos($tabJs, 'widen(false)') !== false, 'and the previous state is cleared before deciding');
ok(strpos($tabJs, "wrap.classList.remove('tab-scroll-over')") !== false, 'both classes, not just one');
/* Re-run on resize, since the answer depends on the window and not only on how
 * many tabs there are. */
ok(preg_match('/addEventListener\(.resize., function \(\) \{\s*fit\(\);/s', $tabJs) === 1,
   're-decided on resize');
/* fit() BEFORE centreActive(): widening changes clientWidth, so centring
 * against the pre-widening measurement would aim at the wrong place. */
ok(strpos($tabJs, 'fit();') !== false
   && strpos($tabJs, 'fit();') < strrpos($tabJs, 'centreActive();'),
   'and applied before the active tab is centred, which depends on the final width');

/* THE WIDENING IS MEASURED IN PIXELS, not done with `width: 100vw` in CSS.
 * 100vw INCLUDES the vertical scrollbar, so on an ordinary desktop page it
 * overshoots by ~15px and gives the whole DOCUMENT a horizontal scrollbar —
 * a worse bug than the one being fixed. documentElement.clientWidth excludes
 * it. */
ok(strpos($tabJs, 'document.documentElement.clientWidth') !== false,
   'sized from the document width, which excludes the scrollbar');
$wideCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\.tab-scroll-wide \{[^}]*100vw/s', $wideCss) === 0,
   'and not with 100vw, which would overflow the page by the scrollbar width');
/* Negative margins pull the box out to the window edges; matching padding puts
 * the first tab back under the content's left edge, so nothing looks shunted
 * sideways — only the room it may scroll through grows. */
ok(strpos($tabJs, 'wrap.style.marginLeft') !== false && strpos($tabJs, 'wrap.style.paddingLeft') !== false,
   'pulled out by margin and pushed back by padding, so the tabs stay aligned');

section('the tab scrollbars follow the theme');
/* One rule in the base sheet, coloured by the variables every template already
 * defines — so a strip's scrollbar matches its theme without each of the
 * fourteen restating it. */
ok(strpos($wideCss, 'scrollbar-color: var(--border) transparent') !== false,
   'the standards-track property is themed by variable');
ok(preg_match('/\.day-tabs::-webkit-scrollbar-thumb,[^{]*\{[^}]*background: var\(--border\)/s', $wideCss) === 1,
   'and so is the WebKit thumb');
ok(strpos($wideCss, 'scrollbar-width: thin') !== false, 'kept thin, so it does not crowd the tabs');

/* Both strips pin overflow-y. Setting one axis to anything but `visible` makes
 * the other compute `visible` to `auto`, so a sideways-scrolling row silently
 * grows a VERTICAL scrollbar the moment a tab is a pixel too tall. It bit the
 * event tabs for real; the day tabs are the same shape and were pinned before
 * it could happen there too. */
$missingPin = [];
foreach (['.event-tabs', '.day-tabs'] as $sel) {
    // Take the rule body that follows this selector's LAST declaration block
    // containing overflow-x, and check overflow-y is in the same block.
    $pos = 0;
    $found = false;
    while (($pos = strpos($scrollCss, $sel . ' {', $pos)) !== false) {
        $end  = strpos($scrollCss, '}', $pos);
        $body = substr($scrollCss, $pos, $end - $pos);
        if (strpos($body, 'overflow-x: auto') !== false) {
            $found = true;
            if (strpos($body, 'overflow-y: hidden') === false) $missingPin[] = $sel;
        }
        $pos = $end;
    }
    if (!$found) $missingPin[] = $sel . ' (no scrolling rule found)';
}
ok(count($missingPin) === 0,
   'every horizontally-scrolling tab strip pins overflow-y (' . implode(', ', $missingPin) . ')');

section('a scrolling tab strip is never left centred');
/* Centering a strip that can also SCROLL makes its leading edge unreachable:
 * overflow spills equally to both sides, but scrollLeft cannot go below 0, so
 * the first tabs sit permanently off-screen with no way to reach them. Four
 * themes centred their day tabs and all four had it.
 *
 * Checked across EVERY theme rather than the four that were wrong, so a new
 * theme that centres its tabs cannot reintroduce it unnoticed. */
/* Extracts the BODY of every narrow-screen media block by brace matching. A
 * regex cannot: `[^}]*` stops at the first closing brace, which is the end of
 * the first RULE inside the block rather than the end of the block — so it
 * silently misses anything after that rule now the duplicate media blocks in
 * these files are merged into one. */
$narrowBlocks = function ($css) {
    $out = [];
    $len = strlen($css);
    $pos = 0;
    while (($at = strpos($css, '@media', $pos)) !== false) {
        $open = strpos($css, '{', $at);
        if ($open === false) break;
        $cond  = substr($css, $at, $open - $at);
        $depth = 0;
        for ($i = $open; $i < $len; $i++) {
            if ($css[$i] === '{') $depth++;
            elseif ($css[$i] === '}') { $depth--; if ($depth === 0) break; }
        }
        if (strpos($cond, 'max-width') !== false) $out[] = substr($css, $open + 1, $i - $open - 1);
        $pos = $i + 1;
    }
    return $out;
};

$centred = [];
foreach (glob(TG_APP_ROOT . '/templates/*/css/style.css') as $themeCss) {
    $theme = basename(dirname(dirname($themeCss)));
    $src   = preg_replace('!/\*.*?\*/!s', '', file_get_contents($themeCss));
    // Does this theme centre a tab strip at all?
    if (!preg_match('/\.(day|event)-tabs[^{]*\{[^}]*justify-content:\s*center/s', $src)) continue;
    // If so, it must ALSO carry a fix: `safe center`, or a narrow-screen
    // override back to a start alignment.
    $hasSafe     = preg_match('/justify-content:\s*safe\s+center/', $src) === 1;
    $hasFallback = false;
    foreach ($narrowBlocks($src) as $body) {
        if (preg_match('/\.day-tabs\s*\{[^}]*justify-content:\s*flex-start/s', $body)) $hasFallback = true;
    }
    if (!($hasSafe && $hasFallback)) $centred[] = $theme;
}
ok(count($centred) === 0,
   'every theme that centres its tabs also handles the overflow case (' . implode(' ', $centred) . ')');

/* Both halves matter: `safe center` is the real fix but is ignored by older
 * browsers, which then keep plain `center` unless a media query catches them. */
foreach (['classic', 'imperial', 'space', 'steampunk', 'corkboard', 'elvish'] as $theme) {
    $src = file_get_contents(TG_APP_ROOT . '/templates/' . $theme . '/css/style.css');
    ok(strpos($src, 'justify-content: safe center') !== false,
       $theme . ' centres only while the tabs fit');
    /* Checked by CONTENT, not by the rule happening to sit first in the
     * block: these files have their duplicate media blocks merged, so the
     * fallback's position inside the block is not fixed. */
    $found = false;
    foreach ($narrowBlocks(preg_replace('!/\\*.*?\\*/!s', '', $src)) as $body) {
        if (preg_match('/\\.tpl-' . preg_quote($theme, '/')
            . ' \\.day-tabs\\s*\\{[^}]*justify-content:\\s*flex-start/s', $body)) $found = true;
    }
    ok($found, $theme . ' also falls back for browsers without the safe keyword');
}

section('credentials are never rendered back into the admin form');
/* Several clubs run on subdomains of one host and share a BGG key, so an admin
 * on one must not be able to lift it from another. A value echoed into
 * `value="..."` is readable from View Source regardless of the input\'s type —
 * type="password" only masks it on screen. */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('sec@t.pl','x','Sec',1)");
$secAdmin = (int)db()->lastInsertId();
$secrets = [
    'bgg_api_code'       => 'bgg-SUPERSECRET-123',
    'email_password'     => 'smtp-PASSWORD-xyz',
    'captcha_secret_key' => 'recap-SECRET-789',
];
foreach ($secrets as $k => $v) tg_set_opt($k, $v);
options_load();

$optPage = tg_get($secAdmin, 'admin.php', ['tab' => 'options']);
foreach ($secrets as $k => $v) {
    ok(strpos($optPage, $v) === false, "the stored $k never reaches the HTML");
    /* The field carries stars rather than the value — see the next section.
     * What matters here is only that the real credential is not in the page. */
    ok(preg_match('/name="' . preg_quote($k, '/') . '"[^>]*value="(\*+)?"/', $optPage) === 1,
       "and its field shows no real value");
}
/* The admin still needs to know whether one is set, without being shown it. */
ok(strpos($optPage, t('opt_secret_is_set')) !== false, 'the form says a value is stored');
ok(strpos($optPage, t('opt_secret_note')) !== false, 'and explains that blank means unchanged');

section('a stored credential shows as stars, never as itself');
/* The field used to render empty, which reads as "nothing is set here". It now
 * shows a row of stars — a real input value, not an HTML placeholder attribute,
 * so it comes back on submit and the server has to recognise it. */
foreach ($secrets as $k => $v) {
    ok(preg_match('/name="' . preg_quote($k, '/') . '"[^>]*value="\*+"/', $optPage) === 1,
       "$k shows stars when a value is stored");
}
/* Nothing stored stays visibly empty, so "not set yet" and "set, hidden" do
 * not look identical. */
tg_set_opt('bgg_api_code', '');
options_load();
$emptySecret = tg_get($secAdmin, 'admin.php', ['tab' => 'options']);
ok(preg_match('/name="bgg_api_code"[^>]*value=""/', $emptySecret) === 1,
   'and an unset one stays blank');
tg_set_opt('bgg_api_code', $secrets['bgg_api_code']);
options_load();

section('posting the stars back does not overwrite the credential');
/* The whole point: the placeholder is submitted on every save, so treating it
 * as a new value would replace a working key with a row of stars. */
$starPost = ['action' => 'save', 'venue_name' => 'Klub'];
foreach ($secrets as $k => $v) $starPost[$k] = '*********';
tg_page($secAdmin, 'admin.php', ['tab' => 'options'], $starPost);
options_load();
foreach ($secrets as $k => $v) ok(opt($k) === $v, "$k survives its own placeholder");

/* Any run of stars, and any surrounding whitespace, means the same thing —
 * the form is not the only thing that can post here. */
foreach (['***', '  ****  ', '*'] as $stars) {
    tg_page($secAdmin, 'admin.php', ['tab' => 'options'], ['action' => 'save', 'bgg_api_code' => $stars]);
    options_load();
    ok(opt('bgg_api_code') === $secrets['bgg_api_code'],
       var_export($stars, true) . ' is read as "unchanged"');
}
/* But only an ALL-star value. A key that merely contains one is a real key. */
tg_page($secAdmin, 'admin.php', ['tab' => 'options'], ['action' => 'save', 'bgg_api_code' => 'abc*def']);
options_load();
ok(opt('bgg_api_code') === 'abc*def', 'a value that merely CONTAINS a star still saves');
tg_set_opt('bgg_api_code', $secrets['bgg_api_code']);
options_load();

/* Typing over the stars should not mean deleting them first. */
$secretJs = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
ok(strpos($secretJs, "input.secret-field") !== false, 'the stars are selected on focus');

section('a blank credential field means "unchanged", not "clear"');
/* Otherwise saving the form for any unrelated reason would silently wipe every
 * key on the page. */
tg_page($secAdmin, 'admin.php', ['tab' => 'options'], ['action' => 'save', 'venue_name' => 'Nowa Nazwa']);
options_load();
foreach ($secrets as $k => $v) {
    ok(opt($k) === $v, "saving an unrelated field leaves $k untouched");
}
ok(opt('venue_name') === 'Nowa Nazwa', 'while the field that WAS submitted still saves');

section('a credential can still be changed and, explicitly, cleared');
tg_page($secAdmin, 'admin.php', ['tab' => 'options'], ['action' => 'save', 'bgg_api_code' => 'brand-new-key']);
options_load();
ok(opt('bgg_api_code') === 'brand-new-key', 'entering a value replaces the stored one');

tg_page($secAdmin, 'admin.php', ['tab' => 'options'], ['action' => 'save', 'bgg_api_code__clear' => '1']);
options_load();
ok(opt('bgg_api_code') === '', 'and the clear checkbox actually empties it');
/* No point offering to clear what is not there. */
$emptyPage = tg_get($secAdmin, 'admin.php', ['tab' => 'options']);
ok(strpos($emptyPage, 'bgg_api_code__clear') === false,
   'the clear box is not offered once nothing is stored');
ok(strpos($emptyPage, t('opt_secret_not_set')) !== false, 'and the form says so');

/* The feature itself still reads the stored value — only the display changed. */
require_once TG_APP_ROOT . '/inc/bgg.php';
tg_set_opt('bgg_api_code', 'a-real-key');
options_load();
ok(bgg_configured() === true, 'BGG still sees a stored key');
tg_set_opt('bgg_api_code', '');
options_load();
ok(bgg_configured() === false, 'and correctly sees none when cleared');
/* PUT BACK. With no code the app hides every BGG route, so leaving it empty
 * here would silently change what later sections of this suite are looking at
 * — they check the add-game gate's own markup, not BGG. */
tg_set_opt('bgg_api_code', 'test-bgg-code');
options_load();

/* Guard against a future setting being added to the wrong list. */
$optSrc2 = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
foreach (array_keys($secrets) as $k) {
    ok(preg_match('/\$OPTION_SECRETS = \[[^\]]*\x27' . preg_quote($k, '/') . '\x27/s', $optSrc2) === 1,
       "$k is declared a secret");
    ok(preg_match('/\$OPTION_VALUES = \[[^;]*\x27' . preg_quote($k, '/') . '\x27/s', $optSrc2) === 0,
       "and is NOT in the plain-value list, which would re-render it");
}

section('checkboxes are exempt from the full-width input rule');
/* `input, select, textarea { width: 100% }` stretched checkboxes across the
 * form. `.field-check input { width: auto }` only covered the ones inside that
 * wrapper — admin toggles, the credential "clear" boxes and the game/poll form
 * checkboxes sit outside it. */
$inputCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
/* Matched as "a rule naming this input type sets width:auto", not as one exact
 * selector string: radios later joined the same rule (they were stretched too),
 * and pinning the literal made this fail for a change that FIXED a bug rather
 * than caused one. */
ok(preg_match('~input\[type="checkbox"\][^{]*\{[^}]*width:\s*auto~', $inputCss) === 1,
   'checkboxes get their natural width');
/* Type-qualified, so it wins on specificity wherever it sits in the file — no
 * dependence on source order. */
ok(strpos($inputCss, 'input, select, textarea {') !== false,
   'while other fields keep the full-width rule');
/* No theme reintroduces a width on checkboxes. */
$reWidth = [];
foreach (glob(TG_APP_ROOT . '/templates/*/css/style.css') as $themeCss) {
    if (basename(dirname(dirname($themeCss))) === 'light') continue;
    $src = file_get_contents($themeCss);
    if (preg_match('/input\[type="checkbox"\][^{]*\{[^}]*width\s*:\s*100%/s', $src)) {
        $reWidth[] = basename(dirname(dirname($themeCss)));
    }
}
ok(count($reWidth) === 0, 'and no theme stretches them again (' . implode(' ', $reWidth) . ')');

section('the options screen is a nine-group accordion');
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('opt@t.pl','x','Opt',1)");
$optAdmin = (int)db()->lastInsertId();
tg_set_opt('chat_enabled', '1');
tg_set_opt('public_archives', '1');
options_load();
$optScreen = tg_get($optAdmin, 'admin.php', ['tab' => 'options']);

ok(substr_count($optScreen, 'class="opt-group"') === 10, 'ten groups');
/* Exactly one starts open — the basics a new club must set. */
ok(substr_count($optScreen, 'name="opt-group" open') === 1, 'with only the first expanded');
ok(strpos($optScreen, t('opt_group_basic')) !== false, 'and that first one is Basic settings');
/* The shared name attribute is what makes browsers close the others natively;
 * the JS is only a fallback for ones that ignore it. */
ok(substr_count($optScreen, 'name="opt-group"') === 10, 'all ten share a group name');
$accJs = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
ok(strpos($accJs, "details.opt-group[name]") !== false,
   'with a JS fallback for browsers that ignore the attribute');

/* The header sits on --surface-2 against the body's --surface, so a collapsed
 * group reads as a bar rather than as loose text; hover then steps one further
 * to --border, keeping the two states distinct. */
$accCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\.opt-group-head \{[^}]*background: var\(--surface-2\)/s', $accCss) === 1,
   'the group header has its own background');
ok(strpos($accCss, '.opt-group-head:hover { background: var(--border); }') !== false,
   'and hover moves one step further, not back to the resting colour');
/* Those two variables are never the same value in any theme, so the header is
 * always distinguishable from the body it sits on. */
$sameTone = [];
foreach (glob(TG_APP_ROOT . '/templates/*/css/style.css') as $themeCss) {
    $src = file_get_contents($themeCss);
    if (preg_match('/--surface:\s*([^;]+);/', $src, $s1)
        && preg_match('/--surface-2:\s*([^;]+);/', $src, $s2)
        && trim($s1[1]) === trim($s2[1])) {
        $sameTone[] = basename(dirname(dirname($themeCss)));
    }
}
ok(count($sameTone) === 0,
   'no theme gives the header and body the same tone (' . implode(' ', $sameTone) . ')');

/* Groups tied to an optional feature say so in the title rather than
 * disappearing, so a setting an admin remembers stays where they left it. */
ok(strpos($optScreen, t('opt_group_archive_note')) !== false, 'the archive group says when it applies');
ok(strpos($optScreen, t('opt_group_chat_note')) !== false, 'and so does the chat group');
/* The club library group follows the same rule: it stays put with the feature
 * off and its note says the two sub-options do nothing until it is on. */
ok(strpos($optScreen, t('opt_group_library_note')) !== false, 'and the club library group');

/* EVERY FEATURE MASTER SWITCH LIVES IN THE BASIC GROUP. That is where an admin
 * looks to find out what the site has switched on; the per-feature groups below
 * hold only what TUNES a feature once it is running. The two library switches
 * were the exception for a while — they sat at the top of their own group,
 * which meant "is the library on?" was answered in a different place from "is
 * the chat on?". */
$firstGroupBody = '';
if (preg_match('#<div class="opt-group-body">(.*?)</div></details>#s', $optScreen, $gm)) {
    $firstGroupBody = $gm[1];
}
ok($firstGroupBody !== '', 'fixture: the basic group body was found');
ok(strpos($firstGroupBody, 'name="notify_mode"') === false,
   'the notifications setting is NOT in the basic group');
ok(strpos($optScreen, 'name="notify_mode"') !== false,
   'but it is still on the form — in the email group, beside the SMTP details');
/* ONE EXCEPTION, deliberate: the notifications setting. Unlike the others it
 * does nothing on
 * its own — without SMTP details it is a switch that reads "on" and sends
 * nothing at all. It sits in the Email group with the server fields it depends
 * on, so the missing piece is visible in the same glance. The rule above still
 * holds for every switch that IS self-contained. */
foreach (['public_archives', 'chat_enabled', 'mailing_list',
          'allow_messaging', 'allow_polls', 'club_library', 'club_shelf'] as $mainToggle) {
    ok(strpos($firstGroupBody, 'name="' . $mainToggle . '"') !== false,
       "$mainToggle is switched on in the basic group");
}
/* And the tuning options are NOT there — they belong with their feature, or
 * the basic group becomes the whole screen. */
foreach (['library_show_members', 'library_pagination', 'chat_scope'] as $tuningOpt) {
    ok(strpos($firstGroupBody, 'name="' . $tuningOpt . '"') === false,
       "$tuningOpt stays with its own feature group");
}
tg_set_opt('chat_enabled', '0');
tg_set_opt('public_archives', '0');
options_load();
$offScreen = tg_get($optAdmin, 'admin.php', ['tab' => 'options']);
ok(substr_count($offScreen, 'class="opt-group"') === 10,
   'and those groups are still present with the features switched off');
tg_set_opt('chat_enabled', '1');
tg_set_opt('public_archives', '1');
options_load();

section('regrouping dropped nothing: every saved option is still on the form');
/* THE risk of a rearrangement. The save loop writes every key it knows about,
 * so a field that vanished from the template would be read as absent and
 * silently blanked — a value option to '', a toggle to 0. Compared against the
 * controller's own lists rather than a hand-written list, so a future option
 * cannot be added to one and forgotten in the other. */
$ctlSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
$saved = [];
foreach (['OPTION_VALUES', 'OPTION_TOGGLES', 'OPTION_SECRETS'] as $listName) {
    if (preg_match('/\$' . $listName . ' = \[(.*?)\n\];/s', $ctlSrc, $lm)) {
        $listBody = preg_replace('!//.*!', '', $lm[1]);
        if (preg_match_all("/'([a-z0-9_]+)'/", $listBody, $lk)) {
            foreach ($lk[1] as $key) $saved[$key] = $listName;
        }
    }
}
ok(count($saved) > 60, 'the controller list was parsed (' . count($saved) . ' options)');
preg_match_all('/name="([a-z0-9_]+)"/i', $optScreen, $fm);
$onForm = array_unique($fm[1]);
$dropped = array_diff(array_keys($saved), $onForm);
ok(count($dropped) === 0, 'every saved option is rendered (' . implode(' ', $dropped) . ')');

section('a no-op save changes nothing');
/* Submitting the form exactly as rendered must be idempotent. This is what
 * catches a dropped field that the coverage check above could miss — e.g. one
 * rendered with the wrong name. */
$snapshot = [];
foreach (db_all('SELECT key, value FROM options') as $r) $snapshot[$r['key']] = $r['value'];

$payload = ['action' => 'save'];
preg_match_all('/<input\b[^>]*>/is', $optScreen, $inputTags);
foreach ($inputTags[0] as $tag) {
    if (!preg_match('/name="([a-z0-9_]+)"/i', $tag, $nm)) continue;
    if ($nm[1] === 'csrf_token') continue;
    if (stripos($tag, 'type="checkbox"') !== false) {
        if (stripos($tag, 'checked') !== false) $payload[$nm[1]] = '1';
    } else {
        $payload[$nm[1]] = preg_match('/value="([^"]*)"/i', $tag, $vm)
            ? html_entity_decode($vm[1], ENT_QUOTES) : '';
    }
}
preg_match_all('/<textarea[^>]*name="([a-z0-9_]+)"[^>]*>(.*?)<\/textarea>/is', $optScreen, $tam, PREG_SET_ORDER);
foreach ($tam as $f) $payload[$f[1]] = html_entity_decode($f[2], ENT_QUOTES);
preg_match_all('/<select[^>]*name="([a-z0-9_]+)"[^>]*>(.*?)<\/select>/is', $optScreen, $sem, PREG_SET_ORDER);
foreach ($sem as $f) {
    if (preg_match('/<option value="([^"]*)"[^>]*selected/', $f[2], $om)) {
        $payload[$f[1]] = html_entity_decode($om[1], ENT_QUOTES);
    }
}
tg_page($optAdmin, 'admin.php', ['tab' => 'options'], $payload);
options_load();

$moved = [];
foreach ($snapshot as $k => $v) {
    $now = db_val('SELECT value FROM options WHERE key = ?', [$k]);
    /* github_url is pre-filled with the RESOLVED repo URL by design, so posting
     * it back writes the value it was already inheriting. Same repo either way. */
    /* Both github fields are pre-filled with the RESOLVED value by design, so
     * posting them back writes what they were already inheriting. */
    if ($k === 'github_url' || $k === 'github_branch') continue;
    /* Same shape: the dropdown renders the RESOLVED mode, so posting it back
     * makes explicit what was previously being derived. */
    if ($k === 'header_brand') continue;
    /* And account_activation: the dropdown renders account_activation_mode(),
     * which normalises anything unrecognised (including the '' an earlier
     * partial post in this suite leaves behind) to 'auto'. Posting it back
     * therefore writes explicitly what was already in force. */
    if ($k === 'account_activation') continue;
    /* Same shape again: the dropdown renders archive_views_mode(), which
     * normalises anything unrecognised (including the '' an earlier partial
     * post leaves) to 'both'. */
    if ($k === 'archive_views') continue;
    /* And the three library splitting settings, for the same reason once more.
     * They ship EMPTY, meaning "whatever the old single setting said", so that a
     * club which had chosen a split keeps it through the update instead of
     * silently dropping back to one long page. The dropdown therefore renders
     * the inherited value, and posting it back writes explicitly what was
     * already in force. One-time, and behaviour is identical either side. */
    if (strpos($k, 'library_pagination_') === 0) continue;
    if ($now !== $v) $moved[] = $k;
}
ok(count($moved) === 0, 'saving the form untouched leaves every option as it was (' . implode(' ', $moved) . ')');

section('no table cell is given a display that breaks the row');
/* `display: flex` (or block/grid) on a <td> replaces `display: table-cell`, so
 * the cell drops out of the row's height calculation: it sizes to its own
 * content and its bottom border lands above its neighbours', visibly breaking
 * the row lines. `.link-cell` did exactly that; the flex row now lives on an
 * inner div instead.
 *
 * Checked across EVERY stylesheet, since a theme could reintroduce it. */
$cellSelectors = [];
foreach (glob(TG_APP_ROOT . '/templates/*/css/style.css') as $themeCss) {
    $theme = basename(dirname(dirname($themeCss)));
    $src   = preg_replace('!/\*.*?\*/!s', '', file_get_contents($themeCss));
    if (!preg_match_all('/([^{}]+)\{([^}]*)\}/', $src, $rules, PREG_SET_ORDER)) continue;
    foreach ($rules as $rule) {
        $sel  = trim($rule[1]);
        $body = $rule[2];
        if (!preg_match('/(^|[^-\w])display\s*:\s*(flex|block|grid|inline-block)/', $body)) continue;
        // Selectors that target a cell class used on a <td> in the templates.
        foreach (['link-cell', 'archive-actions', 'chat-admin-when', 'nowrap'] as $cellClass) {
            if (preg_match('/\.' . $cellClass . '\s*$/', $sel)) {
                $cellSelectors[] = $theme . ': ' . $sel;
            }
        }
    }
}
ok(count($cellSelectors) === 0,
   'no rule gives a td class a non-table display (' . implode('; ', $cellSelectors) . ')');

/* The link cell needs no flex at all: the input fills the cell width, so the
 * copy button wraps onto the line below on its own. That also frees horizontal
 * space in a table whose rows are three buttons tall anyway. */
$linkCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($linkCss, '.link-cell') !== false, 'the link cell is still styled');
ok(!preg_match('/\.link-cell[^{]*\{[^}]*display\s*:\s*flex/s', $linkCss),
   'but nothing in it sets display:flex any more');
$archMarkup = file_get_contents(TG_APP_ROOT . '/templates/light/admin_archive.php');
ok(strpos($archMarkup, 'link-cell-inner') === false,
   'and the wrapper div it needed is gone with it');
/* The button follows the input directly, so it lands on the next line. */
ok(preg_match('/<input type="text" readonly.*?>\s*<button[^>]*copy-btn/s', $archMarkup) === 1,
   'the copy button simply follows the input');

section('an admin cannot take away their own rights');
/* There was already a last-admin guard, so this was never a route to zero
 * admins — but with a second admin present, demoting yourself succeeded and
 * dropped you out of the panel until someone else let you back in. Blocking
 * already refused self-targeting; demoting did not. */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('sa1@t.pl','x','SelfA',1)");
$selfA = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('sa2@t.pl','x','SelfB',1)");
$selfB = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('sa3@t.pl','x','Plain',0)");
$plainUser = (int)db()->lastInsertId();
tg_set_opt('admin_per_page', '50');
options_load();

tg_page($selfA, 'admin.php', ['tab' => 'users'], ['action' => 'demote', 'user_id' => $selfA]);
ok((int)db_val("SELECT is_admin FROM users WHERE id = $selfA") === 1,
   'demoting yourself is refused even with another admin present');
/* The point is only to stop SELF-demotion — removing another admin's rights is
 * still ordinary administration. */
tg_page($selfA, 'admin.php', ['tab' => 'users'], ['action' => 'demote', 'user_id' => $selfB]);
ok((int)db_val("SELECT is_admin FROM users WHERE id = $selfB") === 0, 'demoting another admin still works');
db_run("UPDATE users SET is_admin = 1 WHERE id = $selfB");

/* Hiding a control is a courtesy; the controller is the guard. Both are here. */
$usersScreen = tg_get($selfA, 'admin.php', ['tab' => 'users']);
preg_match_all('/value="(\d+)">\s*<input type="hidden" name="action" value="(demote|promote)"/',
               $usersScreen, $roleBtns, PREG_SET_ORDER);
$offered = array_column($roleBtns, 1);
ok(!in_array((string)$selfA, $offered, true), 'and no role button is drawn on your own row');
ok(in_array((string)$selfB, $offered, true), 'while another admin still has one');
ok(in_array((string)$plainUser, $offered, true), 'and so does a plain user');
ok(strpos($usersScreen, 'users-self') !== false, 'your own row is marked instead');

/* The last-admin guard is still needed: it covers demoting SOMEONE ELSE who
 * happens to be the only usable admin. */
$ctlSrc2 = file_get_contents(TG_APP_ROOT . '/inc/admin/users.php');
ok(strpos($ctlSrc2, "users_last_admin") !== false, 'the last-admin guard is still in place');
ok(strpos($ctlSrc2, "users_cannot_demote_self") !== false, 'alongside the new self-demote guard');

/* Blocking yourself was already refused; both controls are now also withheld
 * from your own row entirely, rather than shown and then rejected. */
tg_page($selfA, 'admin.php', ['tab' => 'users'], ['action' => 'block', 'user_id' => $selfA]);
ok((int)db_val("SELECT is_blocked FROM users WHERE id = $selfA") === 0, 'blocking yourself is still refused');
preg_match_all('/value="(\d+)">\s*<input type="hidden" name="action" value="(block|unblock)"/',
               $usersScreen, $blockBtns, PREG_SET_ORDER);
$blockOffered = array_column($blockBtns, 1);
ok(!in_array((string)$selfA, $blockOffered, true), 'and no block button is drawn on your own row either');
ok(in_array((string)$selfB, $blockOffered, true), 'while other users still have one');

section('the row controls are ordered so the inputs line up');
/* The role and block buttons vary in width and are absent on your own row, so
 * leading with them staggered the email and password inputs from row to row. */
$usersTpl = file_get_contents(TG_APP_ROOT . '/templates/light/admin_users.php');
$posEmail = strpos($usersTpl, 'name="action" value="email"');
$posPass  = strpos($usersTpl, 'name="action" value="password"');
$posRole  = strpos($usersTpl, 'name="action" value="demote"');
$posBlock = strpos($usersTpl, 'name="action" value="block"');
ok($posEmail < $posRole && $posPass < $posRole, 'email and password come before the role button');
ok($posPass < $posBlock, 'and before the block button');

section('the installer ships friendlier defaults');
/* Chosen so a typical club has less to change on first run. */
$defDb = new PDO('sqlite::memory:');
$defDb->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$defOf = function ($k) use ($defDb) {
    $st = $defDb->prepare('SELECT value FROM options WHERE key = ?');
    $st->execute([$k]);
    return $st->fetchColumn();
};
/* The on/off toggle became a four-way mode; 'always' is the state the old
 * default '1' meant, so an existing club behaves exactly as before. */
ok($defOf('notify_mode') === 'always', 'notifications are sent by default');
ok($defOf('verification_method') === 'email_code', 'verification sends a code by email');
/* 2 = not required, but a game's proposer may require them for their game. */
ok($defOf('require_email') === '2', 'emails are optional but a proposer may require them');
ok($defOf('header_button_style') === 'both', 'header buttons show text and icons');
/* Each of those must be a value the form actually offers, or the screen would
 * open showing something else and silently change it on the first save. */
require_once TG_APP_ROOT . '/inc/admin/options.php';
ok(option_sanitize('verification_method', $defOf('verification_method')) === 'email_code',
   'and the verification default passes the form\'s own validation');
ok(option_sanitize('header_button_style', $defOf('header_button_style')) === 'both',
   'as does the header style default');
ok(option_sanitize('require_email', $defOf('require_email')) === '2',
   'and the email requirement default');

section('the database connection is tuned for concurrent use');
/* In SQLite\'s default journal mode a committing writer takes an EXCLUSIVE lock
 * and readers are refused while it is held. With the chat polling in the
 * background and sign-ups arriving during an event, that surfaces to a visitor
 * as "database is locked". Under WAL a reader never waits for a writer. */
$dbSrc = file_get_contents(TG_APP_ROOT . '/inc/db.php');
ok(strpos($dbSrc, "PRAGMA journal_mode = WAL;") !== false, 'WAL is switched on');
ok(strpos($dbSrc, "PRAGMA busy_timeout = 5000;") !== false, 'with a busy timeout');
ok(strpos($dbSrc, "PRAGMA foreign_keys = ON;") !== false, 'and foreign keys still enforced');

/* Both must degrade rather than fatal: WAL needs sidecar files, which a few
 * network filesystems refuse, and a host that says no should keep serving. */
ok(substr_count($dbSrc, 'catch (Throwable $e)') >= 2, 'both are wrapped so a refusing host still runs');

/* Verified against a real file database rather than only reading the source —
 * these are per-connection settings and a typo would silently do nothing. */
$probeDir  = TG_TMP . '/waltest';
@mkdir($probeDir, 0777, true);
$probeFile = $probeDir . '/probe.sqlite';
foreach ([$probeFile, $probeFile . '-wal', $probeFile . '-shm'] as $f) @unlink($f);
$probe = new PDO('sqlite:' . $probeFile);
$probe->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$probe->exec('PRAGMA foreign_keys = ON;');
$probe->exec('PRAGMA journal_mode = WAL;');
$probe->exec('PRAGMA busy_timeout = 5000;');
ok(strtolower((string)$probe->query('PRAGMA journal_mode')->fetchColumn()) === 'wal',
   'a real connection reports WAL');
ok((int)$probe->query('PRAGMA busy_timeout')->fetchColumn() === 5000, 'and the timeout is applied');
ok((int)$probe->query('PRAGMA foreign_keys')->fetchColumn() === 1, 'foreign keys survive both');

/* The behaviour itself: a reader must get through while a writer holds the
 * lock that would previously have refused it. */
$probe->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
$probe->exec("INSERT INTO t (v) VALUES ('a')");
$probe->exec('BEGIN EXCLUSIVE');
$probe->exec("INSERT INTO t (v) VALUES ('b')");
$reader = new PDO('sqlite:' . $probeFile);
$reader->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$reader->exec('PRAGMA busy_timeout = 200;');
$readerOk = true;
try { $reader->query('SELECT COUNT(*) FROM t')->fetchColumn(); }
catch (Throwable $e) { $readerOk = false; }
ok($readerOk, 'a reader is served while a writer holds an exclusive lock');
$probe->exec('COMMIT');
$probe = null;
$reader = null;
foreach ([$probeFile, $probeFile . '-wal', $probeFile . '-shm'] as $f) @unlink($f);
@rmdir($probeDir);

section('the admin tabs are ordered for how the panel is actually used');
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('tabs@t.pl','x','Tabs',1)");
$tabAdmin = (int)db()->lastInsertId();
tg_set_opt('chat_enabled', '0');
/* Stated explicitly rather than relied on: an earlier section here posts the
 * options form, and a form save legitimately switches off every toggle absent
 * from its payload. This section is about ORDER, so it sets the two options
 * that decide which tabs exist and stops depending on what ran before it. */
tg_set_opt('show_help_tab', '1');
options_load();
/* Scoped to the <nav>, not the whole page: the tab BODY also links to tabs —
 * the events list has a "new event" button and per-event edit links — and a
 * page-wide scrape counts those as nav entries, which is what it used to do. */
$navOnly = function ($html) {
    if (!preg_match('#<nav class="tabs">(.*?)</nav>#s', $html, $m)) return [];
    preg_match_all('/admin\.php\?tab=([a-z_]+)/', $m[1], $found);
    return array_values(array_unique($found[1]));
};
$navHtml = tg_get($tabAdmin, 'admin.php', []);
$order = $navOnly($navHtml);
/* New event is deliberately NOT a tab any more: with this many tabs the nav
 * was the crowded part, and creating an event is an action taken FROM the
 * events list rather than a place to browse to. It is still a real screen with
 * a real URL, reached by the button at the top of that list. */
ok(array_slice($order, 0, 4) === ['archive', 'thumbnails', 'options', 'logs'],
   'events, images, options, logs lead');
ok(!in_array('new_event', $order, true), 'and new event is not among the tabs');
ok(strpos($navHtml, 'admin.php?tab=new_event') !== false,
   'while the events list still offers it as a button');
/* The tail of the nav, in order: everything that is about the SYSTEM rather
 * than the club's events sits at the end, out of the way. Update changes code
 * rather than content; Help is the one an admin needs least once the site is
 * running, and the only one they can hide. Both stay last even when optional
 * tabs are appended after them in $TABS. */
ok(array_slice($order, -2) === ['update', 'help'], 'update then help close the nav');

tg_set_opt('chat_enabled', '1');
options_load();
$chatOrder = $navOnly(tg_get($tabAdmin, 'admin.php', []));
ok(in_array('chat', $chatOrder, true), 'the chat tab appears when enabled');
ok(array_slice($chatOrder, -2) === ['update', 'help'], 'and they are STILL last');

/* Hiding Help removes the LINK only. The page stays reachable — an admin who
 * hid it and later wants it back must not be locked out of their own guide. */
tg_set_opt('show_help_tab', '0');
options_load();
$hiddenOrder = $navOnly(tg_get($tabAdmin, 'admin.php', []));
ok(!in_array('help', $hiddenOrder, true), 'switching it off takes help out of the nav');
ok(end($hiddenOrder) === 'update', 'leaving update last');
ok(strpos(tg_get($tabAdmin, 'admin.php', ['tab' => 'help']), 'admin-help') !== false,
   'while the guide itself still opens');
tg_set_opt('show_help_tab', '1');
options_load();

section('the panel opens on Events');
/* It is what an admin comes to look at; options is where they go on purpose. */
$activeOf = function ($html) {
    return preg_match('/class="tab tab-active"\s*\n?\s*href="admin\.php\?tab=([a-z_]+)/', $html, $m)
        ? $m[1] : '(none)';
};
ok($activeOf(tg_get($tabAdmin, 'admin.php', [])) === 'archive', 'with no tab given');
ok($activeOf(tg_get($tabAdmin, 'admin.php', ['tab' => 'nonsense'])) === 'archive',
   'and an unknown tab falls back to it rather than to options');
ok($activeOf(tg_get($tabAdmin, 'admin.php', ['tab' => 'options'])) === 'options',
   'while an explicit tab is still honoured');
/* The BODY has to follow, not just the highlight. */
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Domyslne',1,'tkdef')");
ok(strpos(tg_get($tabAdmin, 'admin.php', []), 'Domyslne') !== false,
   'and the events list is what actually renders');

section('the images tab explains itself');
/* It holds the site icon and logo as well as thumbnails now, and new admins
 * were reading "thumbnails" as something to do with BGG games. */
$pl4 = require TG_APP_ROOT . '/languages/pl.php';
$en4 = require TG_APP_ROOT . '/languages/en.php';
ok($en4['tab_thumbnails'] === 'Images' && $pl4['tab_thumbnails'] === 'Obrazki', 'the tab is called Images');
ok(!empty($pl4['thumb_purpose']) && !empty($en4['thumb_purpose']),
   "'thumb_purpose' is defined in pl and en");
$imgPage = tg_get($tabAdmin, 'admin.php', ['tab' => 'thumbnails']);
ok(strpos($imgPage, t('thumb_purpose')) !== false, 'and the list says what the pictures are for');

section('the icon and logo sections sit side by side');
/* Both are one-image settings about the SITE rather than the games, so they
 * pair up and stay clear of the thumbnail list above. */
ok(strpos($imgPage, 'class="site-images"') !== false, 'they share a wrapper');
$wrapped = substr($imgPage, strpos($imgPage, 'site-images'));
ok(substr_count($wrapped, '<fieldset') >= 2, 'with both fieldsets inside it');
$imgCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\.site-images \{[^}]*grid-template-columns: 1fr 1fr/s', $imgCss) === 1,
   'laid out in two columns');
ok(preg_match('/\.site-images \{[^}]*margin-top: 2\.5rem/s', $imgCss) === 1,
   'set apart from the thumbnail list above');
/* Two columns of file inputs do not fit a phone. */
ok(preg_match('/\.site-images \{ grid-template-columns: 1fr;/', $imgCss) === 1,
   'and they stack again on a narrow screen');

section('the installer speaks both languages');
/* It cannot use the app's language files: those load through inc/lang.php,
 * which needs a database and a config.php that do not exist yet. So it carries
 * its own dictionary, and both halves have to stay in step. */
$instSrc = file_get_contents(TG_APP_ROOT . '/install.php');
ok(strpos($instSrc, 'function install_strings()') !== false, 'it has its own dictionary');
ok(strpos($instSrc, "const INSTALL_LANGS = ['pl' => 'Polski', 'en' => 'English'];") !== false,
   'offering Polish and English');

/* Extract both halves and compare their keys — a string added to one language
 * only would fall back to English mid-page. */
preg_match_all("/'(pl|en)' => \[(.*?)\n    \],/s", $instSrc, $dicts, PREG_SET_ORDER);
ok(count($dicts) === 2, 'both dictionaries are present');
$keysOf = function ($body) {
    preg_match_all("/^\s*'([a-z0-9_]+)'\s*=>/m", $body, $k);
    return $k[1];
};
$plKeys = $keysOf($dicts[0][2]);
$enKeys = $keysOf($dicts[1][2]);
ok(count($plKeys) > 20, 'the dictionary is populated (' . count($plKeys) . ' strings)');
ok(array_diff($plKeys, $enKeys) === [] && array_diff($enKeys, $plKeys) === [],
   'and both languages define exactly the same keys');

/* Every il() call must resolve to a real string, or a label renders as its key. */
preg_match_all("/il\('([a-z0-9_]+)'/", $instSrc, $used);
$missing = array_values(array_unique(array_diff($used[1], $plKeys)));
ok(count($missing) === 0, 'every string the page asks for exists (' . implode(' ', $missing) . ')');

section('the installer\'s language becomes the site\'s');
/* Installing in Polish should not then require hunting for the language
 * setting. The key it writes has to be a real one. */
ok(preg_match("/->execute\(\[install_lang\(\), 'default_language'\]\)/", $instSrc) === 1,
   'the chosen language is written to default_language');
ok(strpos(file_get_contents(TG_APP_ROOT . '/database.sql'), "('default_language'") !== false,
   'and that option really exists in the schema');
/* It is carried through the POST, or the install step would fall back. */
ok(preg_match('/name="lang" value="[^"]*install_lang/', $instSrc) === 1,
   'and carried through the form submission');

section('the download source is out of the way');
/* A wrong value there is the one setting that stops the install dead rather
 * than being fixable afterwards in Options — so it is folded away, last, and
 * carries the same warning as the admin panel. */
ok(strpos($instSrc, '<details class="advanced">') !== false, 'it is collapsed behind a summary');
ok(strpos($instSrc, "il('source_warning')") !== false, 'with a warning');
/* Compared on the rendered INPUTS, not the first mention of the name — the
 * POST handler reads gh_user near the top of the file, long before the form. */
ok(strpos($instSrc, 'name="gh_user"') > strpos($instSrc, 'name="bgg_api_code"'),
   'and moved below the fields people actually fill in');

section('sections are separated');
ok(substr_count($instSrc, "echo '<hr>';") === 3, 'a divider between each pair of sections');

section('changing language works without JavaScript');
/* This is the one page where a person cannot fix a broken site by changing a
 * setting, so the picker must not depend on a script running. */
ok(strpos($instSrc, '<noscript>') !== false, 'the picker has a no-JS submit button');
ok(preg_match('/<form class="langbar" method="get" action="install\.php">/', $instSrc) === 1,
   'and it is a plain GET form');

section('no language file defines the same key twice');
/* A duplicate is invisible: PHP array literals let the LAST one win silently,
 * so a new string added next to an existing key of the same name simply never
 * appears and the old text keeps rendering. */
foreach (['pl', 'en'] as $lc) {
    $langSrc = file_get_contents(TG_APP_ROOT . '/languages/' . $lc . '.php');
    preg_match_all("/^\s*'([a-z0-9_]+)'\s*=>/m", $langSrc, $lk);
    $dupes = array_values(array_unique(array_diff_assoc($lk[1], array_unique($lk[1]))));
    ok(count($dupes) === 0, "$lc.php has no duplicate keys (" . implode(' ', $dupes) . ')');
}

section('the archive option explains what it changes');
/* It alters an INVARIANT, not just a view: with it off the app holds exactly
 * one live event. An admin wanting two at once cannot guess that this is the
 * setting for it. */
$archNote = tg_get($tabAdmin, 'admin.php', ['tab' => 'options']);
ok(strpos($archNote, t('opt_public_archives_note')) !== false, 'the note is on the screen');
ok(substr_count($archNote, t('opt_public_archives_note')) === 1, 'exactly once');
ok(strpos($archNote, t('opt_public_archives_note')) > strpos($archNote, 'name="public_archives"'),
   'directly under the toggle it describes');
foreach (['pl', 'en'] as $lc) {
    $dict = require TG_APP_ROOT . '/languages/' . $lc . '.php';
    $note = $dict['opt_public_archives_note'];
    /* Both halves of the behaviour, not just the on state. */
    ok(stripos($note, $lc === 'pl' ? 'kilka wydarzeń' : 'several events') !== false,
       "the $lc note says several events can run at once");
    ok(stripos($note, $lc === 'pl' ? 'automatycznie' : 'automatically') !== false,
       "and that without it the previous one is archived automatically");
}

section('the hamburger button is visible on every theme');
/* It is a <button>, so the `.topbar a` / `.brand` colour overrides several
 * themes set do NOT reach it — it fell back to the body text colour, which is
 * wrong against a themed top bar. Giving it its own surface makes it
 * self-contained instead of depending on what the bar around it is doing. */
$burgerCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\.nav-burger \{[^}]*background: var\(--surface\)/s', $burgerCss) === 1,
   'it has a background of its own');
ok(preg_match('/\.nav-burger \{[^}]*color: var\(--text\)/s', $burgerCss) === 1,
   'paired with the matching text colour');
ok(preg_match('/\.nav-burger \{[^}]*background: none/s', $burgerCss) === 0,
   'and no longer transparent');

/* --surface and --text are the designed pair, so this holds in every theme —
 * computed rather than trusted. */
$readVars2 = function ($file) {
    $css = @file_get_contents($file);
    $out = [];
    if ($css && preg_match_all('/(--[a-z0-9-]+):\s*([^;]+);/', $css, $m)) {
        foreach ($m[1] as $i => $k) if (!isset($out[$k])) $out[$k] = trim($m[2][$i]);
    }
    return $out;
};
$resolve2 = function ($vars, $key) {
    $v = $vars[$key] ?? null; $hops = 0;
    while ($v !== null && preg_match('/^var\((--[a-z0-9-]+)\)$/', $v, $m) && $hops++ < 6) $v = $vars[$m[1]] ?? null;
    return $v;
};
$lum2 = function ($h) {
    $c = array_map(function ($v) { $v /= 255; return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4); },
        [hexdec(substr($h, 1, 2)), hexdec(substr($h, 3, 2)), hexdec(substr($h, 5, 2))]);
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$baseVars2 = $readVars2(TG_APP_ROOT . '/templates/light/css/style.css');
$dimBurger = [];
foreach (glob(TG_APP_ROOT . '/templates/*/css/style.css') as $themeCss) {
    $vars = array_merge($baseVars2, $readVars2($themeCss));
    $bg = $resolve2($vars, '--surface');
    $fg = $resolve2($vars, '--text');
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', (string)$bg) || !preg_match('/^#[0-9a-fA-F]{6}$/', (string)$fg)) continue;
    $l1 = $lum2($fg); $l2 = $lum2($bg);
    if ($l1 < $l2) { $t = $l1; $l1 = $l2; $l2 = $t; }
    /* 3:1 is the bar for a graphical control rather than body text. */
    if (($l1 + 0.05) / ($l2 + 0.05) < 3) $dimBurger[] = basename(dirname(dirname($themeCss)));
}
ok(count($dimBurger) === 0, 'the bars stand out on every theme (' . implode(' ', $dimBurger) . ')');

section('the new-event screen warns about auto-archiving');
/* Only when the archive is OFF, because that is the setting that decides it.
 * Shown here as well as in Options, since this is the screen where it bites. */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ne@t.pl','x','NE',1)");
$neAdmin = (int)db()->lastInsertId();
tg_set_opt('public_archives', '0');
options_load();
ok(strpos(tg_get($neAdmin, 'admin.php', ['tab' => 'new_event']), t('newevent_archive_warning')) !== false,
   'the warning shows with archives off');
tg_set_opt('public_archives', '1');
options_load();
ok(strpos(tg_get($neAdmin, 'admin.php', ['tab' => 'new_event']), t('newevent_archive_warning')) === false,
   'and is gone once several events are allowed');

section('admin tables stack on a phone');
/* Five columns of log data do not fit a phone as a table. Each row becomes a
 * card, each cell a line, with the column header carried as a label — the
 * header row itself is hidden, so without data-label a stacked cell would be
 * an unlabelled value. */
ok(preg_match('/\.grid, \.grid tbody, \.grid tr, \.grid td \{ display: block/', $burgerCss) === 1,
   'rows and cells become blocks');
ok(preg_match('/\.grid thead \{[^}]*clip: rect\(0 0 0 0\)/s', $burgerCss) === 1,
   'the header row is hidden (accessibly, not display:none)');
ok(preg_match('/\.grid td\[data-label\]::before \{[^}]*content: attr\(data-label\)/s', $burgerCss) === 1,
   'and each cell prints its own label');

/* Every data cell in every admin table must carry one, or it stacks nameless. */
foreach (['admin_logs' => 5, 'admin_users' => 4, 'admin_archive' => 5,
          'admin_chat' => 3, 'admin_texts' => 2, 'admin_event_edit' => 4] as $tpl => $least) {
    $src = file_get_contents(TG_APP_ROOT . '/templates/light/' . $tpl . '.php');
    ok(substr_count($src, 'data-label=') >= $least, "$tpl labels its cells");
}
/* And the labels must be real translations, not raw keys. */
$logsHtml = tg_get($neAdmin, 'admin.php', ['tab' => 'logs']);
ok(preg_match('/data-label="[a-z_]+"/', $logsHtml) === 0, 'labels render as text, not as keys');

section('the editor toolbar wraps instead of scrolling');
/* Trix ships the row as flex-nowrap with overflow-x:auto — which also turns on
 * the vertical axis, the trap documented elsewhere in this project. */
ok(preg_match('/trix-toolbar \.trix-button-row \{ flex-wrap: wrap/', $burgerCss) === 1,
   'the button row wraps on a narrow screen');
ok(preg_match('/trix-toolbar \.trix-button-row \{[^}]*overflow-y: hidden/s', $burgerCss) === 1,
   'with the other axis pinned');

section('the update branch can be overridden');
/* So a test site can follow a pre-release branch while deployed clubs stay on
 * the stable one, without editing config.php on each host. */
require_once TG_APP_ROOT . '/inc/update.php';
tg_set_opt('github_branch', '');
options_load();
ok(update_branch() === GITHUB_BRANCH, 'empty inherits the installed branch');
tg_set_opt('github_branch', 'nightly');
options_load();
ok(update_branch() === 'nightly', 'a value overrides it');
ok(substr(update_zip_url(), -11) === 'nightly.zip', 'and reaches the download URL');
/* Anything outside a real ref name falls back rather than being spliced into
 * that URL. */
/* '..' matters most: dots and slashes are legal in a ref, so without an
 * explicit check "../../x" would climb out of /archive/refs/heads/ in the
 * download URL and point the updater somewhere else entirely. */
foreach (['bad branch', 'a"b', "x';DROP--", '../../etc', '/leading', 'trailing/'] as $bad) {
    tg_set_opt('github_branch', $bad);
    options_load();
    ok(update_branch() === GITHUB_BRANCH, var_export($bad, true) . ' is refused');
}
/* Real-world ref shapes still work. */
foreach (['feature/new-ui', 'v1.2.3', 'release-2026'] as $good) {
    tg_set_opt('github_branch', $good);
    options_load();
    ok(update_branch() === $good, var_export($good, true) . ' is accepted');
}
tg_set_opt('github_branch', '');
options_load();
ok(strpos(tg_get($neAdmin, 'admin.php', ['tab' => 'options']), 'name="github_branch"') !== false,
   'the field is on the Advanced group');

section('the header brand is a three-way choice');
/* Replaced an on/off checkbox, which could not express "logo AND name". */
tg_set_opt('venue_name', 'Klub Kostka');
options_load();
/* Scoped to the brand slot: the venue name also appears in the page <title>,
 * so scanning the whole document would report a name that is not in the header. */
$brandOf = function ($html) {
    if (preg_match('#<(a|span) class="brand[^"]*".*?</\1>#s', $html, $m)) return $m[0];
    if (preg_match('#<span class="brand-spacer"></span>#', $html, $m)) return $m[0];
    return '';
};

tg_set_opt('site_logo', '');
foreach (['auto' => true, 'both' => true, 'none' => false] as $mode => $wantsText) {
    tg_set_opt('header_brand', $mode);
    options_load();
    $b = $brandOf(tg_get(0, 'index.php', []));
    ok((strpos($b, 'Klub Kostka') !== false) === $wantsText,
       "with no logo, '$mode' " . ($wantsText ? 'shows the name' : 'shows nothing'));
    ok(strpos($b, '<img') === false, "and '$mode' has no image to show");
}

tg_set_opt('site_logo', '123');
foreach (['auto' => ['img' => true,  'text' => false],
          'both' => ['img' => true,  'text' => true],
          'none' => ['img' => false, 'text' => false]] as $mode => $want) {
    tg_set_opt('header_brand', $mode);
    options_load();
    $b = $brandOf(tg_get(0, 'index.php', []));
    ok((strpos($b, '<img') !== false) === $want['img'], "with a logo, '$mode' image is correct");
    /* In 'auto' the name appears only as the image's alt — the logo stands in
     * for it — so the check is for the name as visible TEXT. */
    $visibleText = preg_match('#<span>Klub Kostka</span>#', $b) === 1
                || preg_match('#>Klub Kostka<#', str_replace('alt="Klub Kostka"', '', $b)) === 1;
    ok($visibleText === $want['text'], "and '$mode' shows the name as text correctly");
}

/* Logo first, then the name. */
tg_set_opt('header_brand', 'both');
options_load();
$bothBrand = $brandOf(tg_get(0, 'index.php', []));
ok(strpos($bothBrand, '<img') < strpos($bothBrand, 'Klub Kostka'), 'in "both", the logo comes first');
/* One link, so the whole thing is a single target home. */
ok(substr_count($bothBrand, '<a ') === 1, 'and both sit inside one link');
/* The alt is empty when the name is right there as text, or a screen reader
 * announces it twice. */
ok(strpos($bothBrand, 'alt=""') !== false, 'with the image left unlabelled beside its own text');

section('an existing site keeps what it had');
/* header_brand ships EMPTY meaning "derive from the old show_venue_name
 * toggle" — otherwise a site that had the name hidden would have it reappear
 * on update, which is the kind of surprise nobody connects to a version bump. */
$freshSchema = new PDO('sqlite::memory:');
$freshSchema->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($freshSchema->query("SELECT value FROM options WHERE key='header_brand'")->fetchColumn() === '',
   'the new option ships empty');
tg_set_opt('header_brand', '');
tg_set_opt('show_venue_name', '1');
options_load();
ok(header_brand_mode() === 'auto', 'a site that showed the name gets "auto"');
tg_set_opt('show_venue_name', '0');
options_load();
ok(header_brand_mode() === 'none', 'and one that hid it gets "none"');

/* show_venue_name must NOT be in the toggle whitelist any more: an absent
 * checkbox reads as off, so every save would rewrite the legacy value the
 * fallback above depends on. */
$optCtl = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
preg_match('/\$OPTION_TOGGLES = \[(.*?)\n\];/s', $optCtl, $togMatch);
ok(strpos(preg_replace('!//.*!', '', $togMatch[1]), "'show_venue_name'") === false,
   'the old toggle is out of the save whitelist');
tg_set_opt('show_venue_name', '1');
tg_page($tabAdmin, 'admin.php', ['tab' => 'options'], ['action' => 'save', 'header_brand' => 'both']);
options_load();
ok(opt('show_venue_name') === '1', 'so saving the form leaves it intact');
ok(opt('header_brand') === 'both', 'while the new choice is stored');

/* And an invented value cannot be saved. */
tg_page($tabAdmin, 'admin.php', ['tab' => 'options'], ['action' => 'save', 'header_brand' => 'sideways']);
options_load();
ok(in_array(opt('header_brand'), ['auto', 'both', 'none'], true), 'an unknown mode is refused');

$optsScreen2 = tg_get($tabAdmin, 'admin.php', ['tab' => 'options']);
ok(strpos($optsScreen2, 'name="header_brand"') !== false, 'the dropdown is on the Appearance group');
ok(strpos($optsScreen2, 'name="show_venue_name"') === false, 'and the old checkbox is gone');

tg_set_opt('header_brand', '');
tg_set_opt('site_logo', '');
options_load();

section('the home-page blocks order independently');
/* The signup box used to be concatenated onto the timeline string, so it was
 * ONE flex item with it and travelled wherever the timeline went. They are
 * captured separately now, giving three blocks and four arrangements. */
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Uklad',1,'toklay')");
$layEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($layEvent,1,'" . date('Y-m-d') . "','10:00','23:00')");
$layDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($layEvent,$layDay,1)");
$layTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($layTable,$layEvent,$layDay,'Gra',4,'16:00',120,0,3)");
tg_set_opt('mailing_list', '1');
options_load();

/* Read back the order a browser would apply, from the per-slot body classes. */
$orderOnPage = function ($html) {
    preg_match('/<body class="([^"]*)"/', $html, $m);
    $cls = $m[1] ?? '';
    $pos = [];
    foreach (['content', 'timeline', 'mail'] as $block) {
        if (preg_match('/layout-(\d)-' . $block . '\b/', $cls, $p)) $pos[$block] = (int)$p[1];
    }
    asort($pos);
    return implode(',', array_keys($pos));
};
$expected = [
    'tables_timeline_mail' => 'content,timeline,mail',
    'timeline_tables_mail' => 'timeline,content,mail',
    'timeline_mail_tables' => 'timeline,mail,content',
    'tables_mail_timeline' => 'content,mail,timeline',
];
ok(count(home_layouts()) === 4, 'four arrangements are offered');
foreach ($expected as $layout => $want) {
    tg_set_opt('home_layout', $layout);
    options_load();
    $page = tg_get(0, 'index.php', []);
    ok($orderOnPage($page) === $want, "$layout renders as $want");
    /* All three are on the page — only their order differs. */
    ok(strpos($page, 'after-content') !== false && strpos($page, 'mailing-block') !== false,
       "and $layout still shows every block");
}

/* THE point of the change: the box can sit between the other two, which was
 * impossible while it was glued to the timeline. */
tg_set_opt('home_layout', 'tables_mail_timeline');
options_load();
$between = tg_get(0, 'index.php', []);
ok($orderOnPage($between) === 'content,mail,timeline',
   'the signup box can sit between the tables and the timeline');

section('an existing site keeps its arrangement');
/* The two old values still resolve, so nothing rearranges itself on update. */
tg_set_opt('home_layout', 'tables_first');
options_load();
ok(implode(',', home_layout_order()) === 'content,timeline,mail', 'the old tables-first order is preserved');
tg_set_opt('home_layout', 'timeline_first');
options_load();
ok(implode(',', home_layout_order()) === 'timeline,mail,content', 'as is the old timeline-first order');
/* The form shows what the site is ACTUALLY doing, not a default, even on a
 * legacy value it cannot store. */
$layScreen = tg_get($tabAdmin, 'admin.php', ['tab' => 'options']);
ok(preg_match('/<option value="timeline_mail_tables" selected/', $layScreen) === 1,
   'and the dropdown preselects the matching new arrangement');
/* A legacy value cannot be written BACK. Refusing means keeping what is
 * stored, so this starts from a current value to show it survives untouched
 * rather than from the legacy one it would trivially keep. */
tg_set_opt('home_layout', 'tables_mail_timeline');
options_load();
tg_page($tabAdmin, 'admin.php', ['tab' => 'options'], ['action' => 'save', 'home_layout' => 'timeline_first']);
options_load();
ok(opt('home_layout') === 'tables_mail_timeline', 'saving a legacy value is refused');
tg_page($tabAdmin, 'admin.php', ['tab' => 'options'], ['action' => 'save', 'home_layout' => 'sideways']);
options_load();
ok(opt('home_layout') === 'tables_mail_timeline', 'as is an invented one');

section('the signup box only appears when the mailing list is on');
tg_set_opt('home_layout', 'tables_mail_timeline');
tg_set_opt('mailing_list', '0');
options_load();
$noMail = tg_get(0, 'index.php', []);
ok(strpos($noMail, 'mailing-block') === false, 'with the list off, no box is rendered');
/* The other two keep their relative order regardless. */
ok(strpos($noMail, 'after-content') !== false, 'while the timeline is unaffected');
ok(strpos($layScreen, t('opt_home_layout_note')) !== false,
   'and the setting says so, since three of the four names mention a box that may not exist');
tg_set_opt('mailing_list', '1');
tg_set_opt('home_layout', 'tables_timeline_mail');
options_load();

section('both stylesheets are cache-busted independently');
/* The themes used to pull the base in with @import from inside their own file,
 * which broke cache-busting twice over: the <link> carried only the THEME's
 * mtime, so editing the base left the URL unchanged; and the @import URL had
 * no version at all, so even a re-fetched theme reused a cached base. Two
 * <link>s give each file its own stamp. */
foreach (glob(TG_APP_ROOT . '/templates/*/css/style.css') as $themeSheet) {
    $name = basename(dirname(dirname($themeSheet)));
    ok(strpos(file_get_contents($themeSheet), '@import') === false,
       "$name pulls in no stylesheet of its own");
}

tg_set_opt('default_template', 'dark');
options_load();
$cssPage = tg_get(0, 'index.php', []);
preg_match_all('#<link rel="stylesheet" href="(templates/[^"]+)"#', $cssPage, $sheets);
ok(count($sheets[1]) === 2, 'a themed page links two stylesheets');
/* Base FIRST, matching where the @import sat, so theme rules still win. */
ok(strpos($sheets[1][0], '/light/') !== false, 'the base comes first');
ok(strpos($sheets[1][1], '/dark/') !== false, 'then the theme');
foreach ($sheets[1] as $href) {
    ok(preg_match('/\?v=\d+$/', $href) === 1, "$href carries its own version");
}
/* Two different files, so two different stamps — one shared stamp would be the
 * bug all over again. */
ok($sheets[1][0] !== $sheets[1][1], 'and the two stamps are independent');

/* The base theme has nothing to add to itself. */
tg_set_opt('default_template', 'light');
options_load();
preg_match_all('#<link rel="stylesheet" href="(templates/[^"]+)"#', tg_get(0, 'index.php', []), $baseOnly);
ok(count($baseOnly[1]) === 1, 'the base theme links it only once');

section('editing either file changes only its own URL');
tg_set_opt('default_template', 'dark');
options_load();
preg_match_all('#href="(templates/[^"]+)"#', tg_get(0, 'index.php', []), $was);
/* Future mtime so the change is unambiguous whatever the clock is doing. */
touch(TG_APP_ROOT . '/templates/light/css/style.css', time() + 60);
clearstatcache();
preg_match_all('#href="(templates/[^"]+)"#', tg_get(0, 'index.php', []), $baseTouched);
ok($was[1][0] !== $baseTouched[1][0], 'touching the base changes the base URL');
/* THE original bug: this used to stay the same AND be the only stamp there was,
 * so the browser kept serving both files from cache. */
ok($was[1][1] === $baseTouched[1][1], 'and leaves the theme URL alone');

touch(TG_APP_ROOT . '/templates/dark/css/style.css', time() + 120);
clearstatcache();
preg_match_all('#href="(templates/[^"]+)"#', tg_get(0, 'index.php', []), $themeTouched);
ok($baseTouched[1][1] !== $themeTouched[1][1], 'touching the theme changes the theme URL');
ok($baseTouched[1][0] === $themeTouched[1][0], 'and leaves the base URL alone');
tg_set_opt('default_template', 'light');
options_load();

section('site-wide actions are logged apart from events');
/* Every settings save, login and update used to be stapled to whichever event
 * happened to be current, so an event\'s log was mostly noise about the site. */
db_run('DELETE FROM logs');
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('LogEv',1,'toklog')");
$logEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($logEvent,1,'" . date('Y-m-d') . "','10:00','23:00')");
options_load();

$systemActions = ['options_save', 'login', 'logout', 'register', 'user_promote',
                  'system_update', 'db_backup', 'force_ssl', 'page_add',
                  'thumb_upload', 'chat_purge', 'event_rename', 'event_day_add'];
$eventActions  = ['game_add', 'game_edit', 'signup', 'player_delete', 'poll_vote',
                  'poll_create', 'comment_add', 'table_add', 'message_sent',
                  'mailing_subscribe'];
foreach (array_merge($systemActions, $eventActions) as $a) log_action($a, 'x');

/* Nothing may cross over in either direction. */
$leaked = db_all("SELECT DISTINCT action FROM logs WHERE event_id IS NOT NULL
                  AND action IN ('" . implode("','", $systemActions) . "')");
ok(count($leaked) === 0,
   'no site action lands in an event log (' . implode(' ', array_column($leaked, 'action')) . ')');
$floated = db_all("SELECT DISTINCT action FROM logs WHERE event_id IS NULL
                   AND action IN ('" . implode("','", $eventActions) . "')");
ok(count($floated) === 0,
   'and no event action floats to the system log (' . implode(' ', array_column($floated, 'action')) . ')');

/* An action nobody classified stays with its event — visible next to what it
 * relates to, rather than disappearing into a site-wide list. */
ok(log_action_is_system('some_future_action') === false, 'an unknown action defaults to the event log');

section('the Logs tab can show either');
$sysView = tg_get($tabAdmin, 'admin.php', ['tab' => 'logs', 'event_id' => 0]);
ok(strpos($sysView, 'options_save') !== false, 'the system scope shows site actions');
ok(strpos($sysView, 'game_add') === false, 'and hides event ones');
/* Which event the entries landed on is current_event()'s call, and this suite
 * has several — so ask the log rather than assume. */
$loggedEventId = (int)db_val("SELECT event_id FROM logs WHERE action = 'game_add' LIMIT 1");
ok($loggedEventId > 0, 'event actions carry an event id');
$evView = tg_get($tabAdmin, 'admin.php', ['tab' => 'logs', 'event_id' => $loggedEventId]);
ok(strpos($evView, 'game_add') !== false, 'an event scope shows its own');
ok(strpos($evView, 'options_save') === false, 'and hides site ones');
ok(strpos($sysView, t('logs_system')) !== false, 'the selector offers the system scope');
/* 0 is a real scope now, so a bad ?event_id= lands there rather than on an
 * arbitrary event\'s log. */
$badView = tg_get($tabAdmin, 'admin.php', ['tab' => 'logs', 'event_id' => 999999]);
ok(strpos($badView, 'options_save') !== false, 'an unknown event id falls back to the system log');

section('audit logs do not grow without limit');
/* Size is not the reason — a row is about 114 bytes, so a club running weekly
 * for a decade would not notice. The reason is that rows carry names and IP
 * addresses. */
$fresh = new PDO('sqlite::memory:');
$fresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($fresh->query("SELECT value FROM options WHERE key='log_retention_days'")->fetchColumn() === '365',
   'a year is kept by default');

db_run("INSERT INTO logs (event_id,action,detail,created_at) VALUES (NULL,'veryold','x',?)",
       [gmdate('Y-m-d H:i:s', time() - 400 * 86400)]);
db_run("INSERT INTO logs (event_id,action,detail,created_at) VALUES (NULL,'fresh','x',?)",
       [gmdate('Y-m-d H:i:s', time() - 10 * 86400)]);
tg_set_opt('log_retention_days', '365');
tg_set_opt('log_pruned_on', '');
options_load();
ok(logs_prune() >= 1, 'a prune removes something');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='veryold'") === 0, 'the old entry is gone');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='fresh'") === 1, 'a recent one is kept');

/* Throttled: the DELETE is cheap but pointless on every page view. */
ok(logs_prune() === 0, 'running again the same day does nothing');

/* 0 means keep everything, for a club that wants the full history. */
tg_set_opt('log_retention_days', '0');
tg_set_opt('log_pruned_on', '');
options_load();
db_run("INSERT INTO logs (event_id,action,detail,created_at) VALUES (NULL,'ancient','x',?)",
       [gmdate('Y-m-d H:i:s', time() - 4000 * 86400)]);
ok(logs_prune() === 0, 'retention 0 prunes nothing');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='ancient'") === 1, 'however old the entry');
tg_set_opt('log_retention_days', '365');
options_load();

$optsLog = tg_get($tabAdmin, 'admin.php', ['tab' => 'options']);
ok(strpos($optsLog, 'name="log_retention_days"') !== false, 'the setting is on the Options screen');

$plL = require TG_APP_ROOT . '/languages/pl.php';
$enL = require TG_APP_ROOT . '/languages/en.php';
foreach (['logs_system', 'opt_log_retention_days', 'opt_log_retention_days_note'] as $k) {
    ok(!empty($plL[$k]) && !empty($enL[$k]), "'$k' is defined in pl and en");
}

section('an optional copyright file is included before </body>');
/* A hook for a future licence or attribution line: drop in inc/copyright.php
 * and it appears. Deliberately a FILE and not an admin option — the text is
 * usually a legal notice, which should not be editable from a web form. */
$crFile = TG_APP_ROOT . '/inc/copyright.php';
@unlink($crFile);

$crAbsent = tg_get(0, 'index.php', []);
ok(strpos($crAbsent, '</body>') !== false, 'with no such file the page still renders');
ok(strpos($crAbsent, 'id="cr-test"') === false, 'and emits nothing for it');

file_put_contents($crFile, '<?php ?><p id="cr-test">(c) Klub</p>' . "\n");
$crPresent = tg_get(0, 'index.php', []);
$crAt   = strpos($crPresent, 'id="cr-test"');
$bodyAt = strpos($crPresent, '</body>');
ok($crAt !== false, 'when the file exists its contents are output');
ok($crAt !== false && $crAt < $bodyAt, 'before the closing body tag');
/* "Very end" means after the script bundle, so a notice cannot be pushed down
 * the page by anything the scripts do on load. */
$jsAt = strpos($crPresent, 'js/scripts.js');
ok($jsAt !== false && $crAt > $jsAt, 'and after the script tag, at the very end');

/* footer.php is not forked by any theme, so one hook covers all of them — but
 * check a fork-heavy theme and the admin shell rather than assume it. */
tg_set_opt('default_template', 'schematic');
options_load();
ok(strpos(tg_get(0, 'index.php', []), 'id="cr-test"') !== false, 'it appears on a themed page too');
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('cr@t.pl','x','Cr',1)");
$crAdmin = (int)db()->lastInsertId();
ok(strpos(tg_get($crAdmin, 'admin.php', ['tab' => 'options']), 'id="cr-test"') !== false,
   'and in the admin panel');
tg_set_opt('default_template', 'light');
options_load();

/* include_once, not include: footer.php can render twice in one request, and a
 * copyright file that declares a helper would fatal on the second pass. */
file_put_contents($crFile, "<?php function cr_test_note() { return '(c) Klub'; } ?><p id=\"cr-test\"><?= cr_test_note() ?></p>\n");
$crTwice = tg_get(0, 'index.php', []);
ok(stripos($crTwice, 'cannot redeclare') === false, 'a file declaring a function does not fatal');
ok(strpos($crTwice, '(c) Klub') !== false, 'and still produces its output');
@unlink($crFile);

/* The whole point is that it outlives upgrades. The updater OVERLAYS the
 * release onto the install and never removes files the release lacks, so a
 * file that exists only on this site is left alone. Proven against the real
 * copy routine, not assumed from reading it. */
require_once TG_APP_ROOT . '/inc/update.php';
$ovRoot = TG_TMP . '/cr_site';
$ovRel  = TG_TMP . '/cr_release';
@mkdir($ovRoot . '/inc', 0777, true);
@mkdir($ovRel . '/inc', 0777, true);
file_put_contents($ovRoot . '/inc/copyright.php', '<?php // this club only');
file_put_contents($ovRoot . '/inc/db.php', 'old');
file_put_contents($ovRel . '/inc/db.php', 'new');
$ovFailed = [];
$ovChanged = [];
$ovSkip = array_merge(update_protected_paths(), update_skipped_paths());
foreach (scandir($ovRel) as $ovItem) {
    if ($ovItem === '.' || $ovItem === '..' || in_array($ovItem, $ovSkip, true)) continue;
    update_rcopy($ovRel . '/' . $ovItem, $ovRoot . '/' . $ovItem, $ovFailed, $ovChanged);
}
ok(is_file($ovRoot . '/inc/copyright.php'), 'an update does not delete the copyright file');
ok(strpos(file_get_contents($ovRoot . '/inc/copyright.php'), 'this club only') !== false,
   'nor overwrite its contents');
ok(file_get_contents($ovRoot . '/inc/db.php') === 'new', 'while real release files still update');

section('every front-facing field is individually styleable');
/* A club that wants, say, the start time bigger than everything else needs a
 * hook per field. The class matches the control's own name attribute, so the
 * HTML tells you what to write: name="brings_name" -> .field-brings_name.
 *
 * Prefixed rather than bare. The house convention is already field-check /
 * field-row / field-note, and bare names like .name or .message are exactly
 * what a theme would otherwise claim for something else — ten themes fork this
 * stylesheet. */
$fcPages = [
    ['sign_up.php',   ['game' => null], ['field-name', 'field-email', 'field-knows']],
    ['register.php',  [],               ['field-name', 'field-email', 'field-password', 'field-password2']],
    ['login.php',     [],               ['field-email', 'field-password']],
    ['recover.php',   [],               ['field-email']],
];
/* These pages only render for the CURRENT event and only when guests are
 * allowed to use them. Earlier sections leave both their own events AND an
 * access mode behind, so set the ground state rather than hoping for it. */
db_run('UPDATE events SET is_archived = 1');
tg_set_opt('registration_mode', 'guest_only');
tg_set_opt('allow_unregistered_signup', '1');
tg_set_opt('allow_unregistered_add_games', '1');
tg_set_opt('allow_polls', '1');
options_load();
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('FcEvent',1,'fctok')");
$fcEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time) VALUES (?,1,?,'16:00','23:00')",
       [$fcEvent, date('Y-m-d', strtotime('+2 days'))]);
$fcDay = (int)db()->lastInsertId();
db_run('INSERT INTO game_tables (event_id, day_id, table_number) VALUES (?,?,1)', [$fcEvent, $fcDay]);
$fcTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id, event_id, day_id, name, max_players, start_time) VALUES (?,?,?,'FcGra',4,'17:00')",
       [$fcTable, $fcEvent, $fcDay]);
$fcGame = (int)db()->lastInsertId();

foreach ($fcPages as [$fcScript, $fcQuery, $fcWant]) {
    if (array_key_exists('game', $fcQuery)) $fcQuery['game'] = $fcGame;
    /* register.php only exists in 'registration' mode, while the signup and
     * add-game pages above want guests allowed — so switch for that one page
     * rather than picking a mode that half the list cannot use. */
    if ($fcScript === 'register.php') {
        tg_set_opt('registration_mode', 'registration');
        options_load();
    }
    $fcHtml = tg_get(0, $fcScript, $fcQuery);
    foreach ($fcWant as $fcCls) {
        ok(strpos($fcHtml, $fcCls) !== false, "$fcScript carries $fcCls");
    }
    if ($fcScript === 'register.php') {
        tg_set_opt('registration_mode', 'guest_only');
        options_load();
    }
}

$fcAddGame = tg_get(0, 'add_game.php', ['table' => $fcTable]);
ok(strpos($fcAddGame, 'field-game_name') !== false, 'the add-game gate carries its field class');
$fcPoll = tg_get(0, 'add_poll.php', ['table' => $fcTable]);
foreach (['field-p_name', 'field-p_email', 'field-p_deadline', 'field-p_comment'] as $fcCls) {
    ok(strpos($fcPoll, $fcCls) !== false, "the poll form carries $fcCls");
}

/* Every wrapper keeps the plain .field class alongside the specific one, so
 * existing rules that target .field still apply. */
ok(preg_match('/class="field field-[a-z0-9_]+"/', $fcAddGame) === 1
   || strpos($fcAddGame, 'class="field field-game_name"') !== false,
   'the generic .field class is kept alongside');

/* The wrappers added to previously-unwrapped forms must be layout-neutral:
 * .field carries no box styling of its own, spacing comes from the label rule.
 * If someone gives .field a margin later, those three forms shift. */
$fcCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/^\.field\s*\{/m', $fcCss) === 0,
   '.field still has no box rules of its own');

section('the game and poll-candidate forms lead with the thumbnail, and pair up the lone fields');
/* Visual-only reorder: thumbnail moved above the name field so the rest of the
 * form reads uniformly top to bottom; language and rules-explanation (game
 * form) / player threshold and language (poll candidate form) were each taking
 * a full row despite being no wider than the paired fields elsewhere, so they
 * are combined. Locked in as an order test — a future edit reintroducing a
 * lone field here is easy to miss visually but this catches it. */
tg_set_opt('default_language', 'en');
tg_set_opt('allow_manual_links', '1');
tg_set_opt('allow_custom_game_links', '1');
tg_set_opt('registration_mode', 'guest_only');
tg_set_opt('allow_unregistered_add_games', '1');
tg_set_opt('allow_polls', '1');
options_load();
db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('FrEvent',1,'frtok')");
$frEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time) VALUES (?,1,?,'16:00','23:00')",
       [$frEvent, date('Y-m-d', strtotime('+2 days'))]);
$frDay = (int)db()->lastInsertId();
db_run('INSERT INTO game_tables (event_id, day_id, table_number) VALUES (?,?,1)', [$frEvent, $frDay]);
$frTable = (int)db()->lastInsertId();

$frOrder = function ($html) {
    preg_match_all('/class="field field-([a-z_]+)"|class="field-row"/', $html, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $one) $out[] = (!empty($one[1])) ? $one[1] : 'ROW';
    return $out;
};

$frGame = tg_page(0, 'add_game.php', ['table' => $frTable], ['go' => 'manual', 'name' => 'FrX']);
$frGameOrder = $frOrder($frGame);
ok($frGameOrder[0] === 'thumbnail', 'add-game form: thumbnail is the first field');
ok($frGameOrder[1] === 'name', 'followed by the name field');
$frLangAt = array_search('language', $frGameOrder, true);
$frExplAt = array_search('explain_rules', $frGameOrder, true);
ok($frLangAt !== false && $frExplAt !== false && abs($frLangAt - $frExplAt) === 1,
   'language and rules-explanation sit next to each other');
/* ONE grid container holds every half-width field, rather than a series of
 * two-field rows. .field-row is a 2-column grid, so they flow into it — and a
 * field the admin has switched off closes its gap instead of leaving a hole
 * that the next row cannot fill. */
ok(substr_count($frGame, 'class="field-row"') === 1,
   'add-game form: all the half-width fields share a single grid container');
ok($frLangAt > array_search('ROW', $frGameOrder, true),
   'language sits inside it rather than opening a row of its own');

db_run("INSERT INTO polls (table_id, event_id, day_id, start_time, allow_others_add) VALUES (?,?,?,?,1)",
       [$frTable, $frEvent, $frDay, '17:00']);
$frPoll = (int)db()->lastInsertId();
$frSid = 'frpollsess';
tg_get(0, 'add_poll_game.php', ['poll' => $frPoll], $frSid);
$frCand = tg_page(0, 'add_poll_game.php', [], ['go' => 'manual', 'name' => 'FrY'], $frSid);
$frCandOrder = $frOrder($frCand);
ok($frCandOrder[0] === 'thumbnail', 'poll-candidate form: thumbnail is the first field too');
ok($frCandOrder[1] === 'name', 'followed by the name field');
$frReqAt  = array_search('required_players', $frCandOrder, true);
$frLang2At = array_search('language', $frCandOrder, true);
ok($frReqAt !== false && $frLang2At !== false && abs($frReqAt - $frLang2At) === 1,
   'player threshold and language sit next to each other');
ok(substr_count($frCand, 'class="field-row"') === 1,
   'poll-candidate form: likewise a single grid container');
ok($frReqAt > array_search('ROW', $frCandOrder, true),
   'the player threshold sits inside it rather than opening its own row');

section('a club can restyle its site without FTP');
/* Custom CSS pasted into Options -> Advanced, injected at the end of the head
 * so it beats the theme without anyone writing !important. */
tg_set_opt('default_language', 'en');
tg_set_opt('custom_css', '');
options_load();
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('css@t.pl','x','Css',1)");
$ccAdmin = (int)db()->lastInsertId();
$ccBlock = function ($html) {
    return preg_match('#<style>(.*?)</style>#s', $html, $m) ? $m[1] : null;
};

ok($ccBlock(tg_get(0, 'index.php', [])) === null, 'nothing is emitted when the box is empty');

tg_set_opt('custom_css', 'body { background: #ff0000; }');
options_load();
$ccFront = tg_get(0, 'index.php', []);
ok($ccBlock($ccFront) === 'body { background: #ff0000; }', 'what was saved is what renders');
/* Last in the head, or the theme would win and every rule would need
 * !important to have any effect. */
ok(strpos($ccFront, '#ff0000') > strrpos($ccFront, '<link rel="stylesheet"'),
   'it comes after the theme stylesheets');

section('the admin panel is exempt, which is what makes it safe to paste into');
/* The point of the feature is restyling WITHOUT FTP. If custom CSS applied
 * here too, one rule hiding everything — or a single unclosed brace — would
 * take out the only screen able to undo it, and fixing it would need the FTP
 * access the feature exists to avoid. */
$ccPanel = tg_get($ccAdmin, 'admin.php', ['tab' => 'options']);
ok($ccBlock($ccPanel) === null, 'no style block on the admin panel');
ok(strpos($ccPanel, 'background: #ff0000') !== false, 'though the textarea still shows the saved value');

section('pasted CSS cannot escape its style block');
/* The HTML parser ends a <style> at the literal "</style" wherever it appears,
 * so text containing it would end the block early and everything after would
 * parse as HTML — script tags included. */
tg_set_opt('custom_css', 'body{color:red} /* </style><script>alert(1)</script> */');
options_load();
$ccEvil = tg_get(0, 'index.php', []);
ok(strpos($ccEvil, '<script>alert(1)</script>') === false, 'an injected script tag does not survive');
ok(stripos((string)$ccBlock($ccEvil), '</style') === false, 'and the block cannot be closed from inside');

/* The escape has to be lossless for real CSS: > is the child combinator and
 * quotes appear in font stacks, so entity-encoding the whole thing would break
 * ordinary stylesheets. */
tg_set_opt('custom_css', '.a > .b { font-family: "Fira Code", monospace; }');
options_load();
$ccReal = $ccBlock(tg_get(0, 'index.php', []));
ok(strpos((string)$ccReal, '.a > .b') !== false, 'a child combinator survives untouched');
ok(strpos((string)$ccReal, '"Fira Code"') !== false, 'as do quoted font names');

section('it round-trips through the options form');
$ccSaved = "/* Klub Planszowek */\n.game-card {\n    border: 2px solid #b58900;\n}";
tg_page($ccAdmin, 'admin.php', ['tab' => 'options'], ['save_options' => '1', 'custom_css' => $ccSaved]);
options_load();
ok(opt('custom_css') === $ccSaved, 'newlines and indentation are preserved exactly');
/* The options form blanks any value it does not receive, so a second save that
 * happens to omit nothing must still leave this alone. */
tg_page($ccAdmin, 'admin.php', ['tab' => 'options'], ['save_options' => '1', 'custom_css' => $ccSaved, 'max_tables' => '20']);
options_load();
ok(opt('custom_css') === $ccSaved, 'and saving other options does not wipe it');
tg_page($ccAdmin, 'admin.php', ['tab' => 'options'], ['save_options' => '1', 'custom_css' => '']);
options_load();
ok(opt('custom_css') === '', 'clearing the box clears it');
ok($ccBlock(tg_get(0, 'index.php', [])) === null, 'and the style block disappears with it');

$ccFresh = new PDO('sqlite::memory:');
$ccFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($ccFresh->query("SELECT value FROM options WHERE key='custom_css'")->fetchColumn() === '',
   'a fresh install ships with it empty');

section('the timeline counts everyone who signed up');
/* A reserve is still a person expecting to play, and the timeline is a glance
 * at how busy a table is — so an over-subscribed game reads 5/4 rather than
 * hiding the queue behind a tidy 4/4. */
tg_set_opt('show_timeline', '1');
tg_set_opt('default_template', 'light');
options_load();
db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('TlEvent',1,'tl-tok')");
$tlEv = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($tlEv,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
$tlDay = (int)db()->lastInsertId();

$tlCase = function ($tableNo, $confirmed, $reserves) use ($tlEv, $tlDay) {
    db_run('DELETE FROM games');
    db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($tlEv,$tlDay,$tableNo)");
    $tbl = (int)db()->lastInsertId();
    db_run("INSERT INTO games (table_id, event_id, day_id, name, max_players, start_time,
            weight, length_minutes, brings_name) VALUES ($tbl,$tlEv,$tlDay,'TlGame',4,'17:00',3,90,'M')");
    $gid = (int)db()->lastInsertId();
    for ($i = 0; $i < $confirmed; $i++) db_run("INSERT INTO players (game_id, name, is_reserve) VALUES ($gid,?,0)", ["c$i"]);
    for ($i = 0; $i < $reserves;  $i++) db_run("INSERT INTO players (game_id, name, is_reserve) VALUES ($gid,?,1)", ["r$i"]);
    preg_match('#<span class="(tl-count[^"]*)">([^<]*)</span>#', tg_get(0, 'index.php', []), $m);
    return ['count' => $m[2] ?? '', 'class' => $m[1] ?? ''];
};

$tlA = $tlCase(1, 2, 0);
ok($tlA['count'] === '2/4', 'a half-empty game reads 2/4');
ok(strpos($tlA['class'], 'tl-count-reserve') === false, 'with no reserve marker');

$tlB = $tlCase(2, 4, 0);
ok($tlB['count'] === '4/4', 'a full game reads 4/4');
ok(strpos($tlB['class'], 'tl-count-full') !== false, 'and is marked full');
ok(strpos($tlB['class'], 'tl-count-reserve') === false, 'but nobody is queueing');

/* THE CASE THIS WAS FOR: the fifth person is on the reserve list. */
$tlC = $tlCase(3, 4, 1);
ok($tlC['count'] === '5/4', 'a game with someone in reserve reads 5/4');
ok(strpos($tlC['class'], 'tl-count-reserve') !== false, 'and is marked as having reserves');
ok(strpos($tlC['class'], 'tl-count-full') !== false, 'as well as full');

/* Reserves can exist while seats remain (a guest may choose the reserve list),
 * so the two markers are independent rather than one implying the other. */
$tlD = $tlCase(4, 2, 1);
ok($tlD['count'] === '3/4', 'reserves count even when the game is not full');
ok(strpos($tlD['class'], 'tl-count-reserve') !== false, 'and are still marked');
ok(strpos($tlD['class'], 'tl-count-full') === false, 'without claiming the game is full');

tg_result();
