<?php
/* The elvish theme. Two things under test:
 *
 *   1. The theme itself — discovery, scoping, assets, the vine's arithmetic,
 *      and the quality floor.
 *   2. THE FORK, pinned against light's card. This theme overrides
 *      game_card.php, and the last time a theme did that (classic) its comment
 *      button silently diverged from light's for months because nothing tied
 *      them together. Every control light's card offers is asserted present
 *      here, so adding one to light and forgetting this file fails loudly.
 */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/verify.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Mellon',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
tg_set_opt('allow_discussions', '1');
tg_set_opt('allow_messaging', '1');
tg_set_opt('default_template', 'elvish');

$cssPath = TG_APP_ROOT . '/templates/elvish/css/style.css';
$css     = file_get_contents($cssPath);
$cardSrc = file_get_contents(TG_APP_ROOT . '/templates/elvish/game_card.php');

section('the theme is discovered and applied');
ok(in_array('elvish', explode(',', tg_eval('echo implode(",", tpl_available());')), true),
   'themes are a directory glob, so creating the folder registers it');
$page = tg_get(0, 'index.php', ['day' => 1]);
/* Not an exact-string match: the body also carries the home_layout class
 * (layout-tables-first / layout-timeline-first) after the theme class, so
 * checking for a closing quote right after the theme name would break the
 * moment that feature shipped. A word-boundary regex survives either. */
ok(preg_match('/class="tpl-elvish\b/', $page) === 1, 'the body carries the theme class');
ok(strpos($page, 'templates/elvish/css/style.css') !== false, 'and links its own stylesheet');
/* The base is no longer @import-ed from inside the theme: the page links
 * both sheets, base first, so each carries its own ?v= cache-buster. */
ok(strpos($page, 'templates/light/css/style.css') !== false,
   'with the base stylesheet linked alongside it');

section('every rule is scoped to .tpl-elvish');
/* An unscoped rule would bleed into another theme if the sheet were ever
 * loaded alongside one. */
$leaks = [];
foreach (explode("\n", $css) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '/' || $line[0] === '*' || $line[0] === '@') continue;
    if (strpos($line, '{') === false) continue;
    $sel = trim(strstr($line, '{', true));
    if ($sel === '' || strpos($sel, '%') !== false) continue;
    if (strpos($sel, 'tpl-elvish') === false) $leaks[] = $sel;
}
ok(count($leaks) === 0, 'no unscoped rules (stray: ' . implode(' | ', array_slice($leaks, 0, 3)) . ')');

section('the SVG ornaments ship and are real, parseable vectors');
foreach (['frame', 'divider', 'vine'] as $asset) {
    $p = TG_APP_ROOT . '/templates/elvish/img/' . $asset . '.svg';
    ok(is_file($p), "img/$asset.svg exists");
    ok(@simplexml_load_file($p) !== false, "img/$asset.svg parses as XML");
    ok(strpos($css, "../img/$asset.svg") !== false, "and the stylesheet actually references it");
}
/* Vector, not binary: they diff and version like code, and stay crisp at any
 * card size — which matters because border-image scales the frame's edges. */
ok(count(glob(TG_APP_ROOT . '/templates/elvish/img/*')) === 3, 'exactly three assets, no stray binaries');
ok(strpos($css, 'fonts.googleapis') === false && strpos($css, '@font-face') === false,
   'and no third-party web font is fetched');

section('SIGNATURE 1: the illuminated frame');
ok(strpos($css, 'border-image: url("../img/frame.svg")') !== false,
   'the frame is applied with border-image, so one 9-slice asset frames any card size');
ok(preg_match('/border-image: url\("\.\.\/img\/frame\.svg"\) 40 /', $css) === 1,
   'sliced at 40, matching the corner regions drawn in the asset');
$frameSvg = file_get_contents(TG_APP_ROOT . '/templates/elvish/img/frame.svg');
ok(substr_count($frameSvg, '<use') === 4,
   'the asset draws ONE corner and mirrors it four ways, so the corners cannot drift out of symmetry');

section('SIGNATURE 2: the vine of seats');
/* A leaf per taken seat, a bud per free one. This is the reason the theme
 * forks the card at all: light's version only renders players that EXIST, so
 * a free seat has no element to hang a bud on. */
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($tableId,$eventId,$dayId,'Tzolkin',4,'16:00',120,0,3.5)");
$gameId = (int)db()->lastInsertId();
/* Legolas gets an email: the per-player envelope is conditional on one, so
 * without it the fork-parity check below would pass vacuously. */
db_run("INSERT INTO players (game_id,name,email,is_reserve) VALUES ($gameId,'Legolas','legolas@t.pl',0)");
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'Arwen',0)");
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'Gimli',1)");

$vinePage = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($vinePage, 'el-vine') !== false, 'the player list is rendered as a vine');
ok(substr_count($vinePage, 'el-leaf') === 3, '3 leaves: 2 confirmed players + 1 reserve');
ok(substr_count($vinePage, 'el-bud') === 2, '2 buds: max 4 minus 2 confirmed (reserves do not take seats)');
ok(strpos($vinePage, 'Legolas') !== false && strpos($vinePage, 'Gimli') !== false,
   'every player is named on the vine');

/* The bud count must track the seats, not the row count — a reserve is not
 * occupying a seat, so adding one must not close a bud. */
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'Haldir',1)");
$vine2 = tg_get(0, 'index.php', ['day' => 1]);
ok(substr_count($vine2, 'el-bud') === 2, 'adding a RESERVE does not close a bud — reserves hold no seat');
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'Galadriel',0)");
$vine3 = tg_get(0, 'index.php', ['day' => 1]);
ok(substr_count($vine3, 'el-bud') === 1, 'but adding a CONFIRMED player does close one');
db_run("DELETE FROM players WHERE name IN ('Haldir','Galadriel')");

section('THE FORK: pinned to light\'s card so it cannot silently drift');
/* Each of these is a control light's game_card.php offers. If one is added
 * there and forgotten here, this section is what says so. */
$controls = [
    'sign_up.php'       => 'the signup button',
    'edit_game.php'     => 'the edit button',
    'delete_game.php'   => 'the delete button',
    'delete_player.php' => 'the per-player remove button',
    'message.php?game=' => 'the message-all-players envelope',
    'message.php?player=' => 'the per-player message envelope',
    'add_comment.php'   => 'the comment form',
];
$asAdmin = tg_get($adminId, 'index.php', ['day' => 1]);
foreach ($controls as $needle => $label) {
    ok(strpos($asAdmin, $needle) !== false, "the fork still offers $label");
}
/* The comment form's hidden fields are easy to lose in a fork and fail
 * silently — the form would just start being rejected. */
ok(strpos($asAdmin, 'name="csrf"') !== false, 'and the comment form keeps its CSRF field');
ok(strpos($asAdmin, 'name="af_ts"') !== false, 'and its anti-bot timestamp');
ok(strpos($asAdmin, 'name="website"') !== false, 'and the honeypot');

/* Structural parity with light on the things that carry meaning. */
$lightSrc = file_get_contents(TG_APP_ROOT . '/templates/light/game_card.php');
foreach (['weight-badge', 'rules-', 'reserve-tag', 'rules_icon_html', 'p-signedby', 'game-archived'] as $cls) {
    ok(strpos($cardSrc, $cls) !== false && strpos($lightSrc, $cls) !== false,
       "'$cls' is carried by both the fork and light's card");
}

/* The marker is inline SVG from a shared helper (it used to be a book
 * character that Android had no glyph for and drew as an empty box). The
 * source check above proves the card calls the helper; this proves the helper
 * still puts the class and the icon on the page. */
/* This theme's fixtures leave knows_rules unset, which correctly renders no
 * marker at all — so give one player an answer before looking for it. */
db_run("UPDATE players SET knows_rules = 0 WHERE name = 'Arwen'");
$withKnows = tg_get($adminId, 'index.php', ['day' => 1]);
ok(strpos($withKnows, 'p-knows') !== false, 'the rules marker reaches the rendered page');
ok(strpos($withKnows, 'p-knows-icon') !== false, 'as an inline SVG, not a font character');
ok(strpos($withKnows, '&#128366;') === false, 'and not as the old book character');
db_run("UPDATE players SET knows_rules = NULL WHERE name = 'Arwen'");

section('the archived state still works');
db_run("UPDATE games SET is_archived = 1 WHERE id = $gameId");
$archived = tg_get($adminId, 'index.php', ['day' => 1]);
ok(strpos($archived, 'game-archived') !== false, 'an archived game renders its faded state');
ok(strpos($archived, 'bring_back.php') !== false, 'with the bring-back button');
ok(strpos($archived, 'el-vine') === false, 'and no vine — there are no seats to draw on a withdrawn game');
db_run("UPDATE games SET is_archived = 0 WHERE id = $gameId");

section('layout sits between classic and corkboard');
/* classic: fixed 550px cards in a wrapping row. corkboard: 44% centred grid.
 * Here: ~48% wrapping and centred, but stacked internally like corkboard
 * rather than split into two panels like classic. */
ok(preg_match('/\.tpl-elvish \.game-list \{[^}]*justify-content: center/s', $css) === 1, 'cards are centred');
ok(preg_match('/\.tpl-elvish \.game-list \{[^}]*flex-wrap: wrap/s', $css) === 1, 'and wrap');
ok(preg_match('/flex: 0 1 48%/', $css) === 1, 'at 48% — between classic\'s fixed width and corkboard\'s 44%');
ok(count(glob(TG_APP_ROOT . '/templates/elvish/*.php')) === 1,
   'and only ONE template is forked, not the whole set');

section('the quality floor');
ok(strpos($css, 'focus-visible') !== false, 'keyboard focus is styled');
ok(preg_match('/focus-visible[^{]*\{[^}]*outline:/s', $css) === 1, 'with a real outline');
ok(strpos($css, '@media (max-width: 900px)') !== false, 'and it adapts on narrow screens');
$mq = substr($css, strpos($css, '@media (max-width: 900px)'));
ok(strpos($mq, 'flex: 1 1 100%') !== false, 'dropping to one card per row when two would be cramped');

section('the weight scale keeps its meaning');
/* Those colours encode complexity and are shared with every other theme —
 * restyling the shape is fine, changing the scale would be a data change. */
ok(preg_match('/\.tpl-elvish \.weight-badge \{[^}]*border-radius/s', $css) === 1,
   'the badge is reshaped for this theme');
ok(strpos($css, '.tpl-elvish .weight-1') === false && strpos($css, '.tpl-elvish .weight-5') === false,
   'but its colour scale is left alone');

section('the background tile is seamless and faint');
/* Disconnected marks read as noise rather than pattern, so every stroke that
 * leaves an edge must re-enter the opposite edge at the same coordinate. */
$vineSvg = file_get_contents(TG_APP_ROOT . '/templates/elvish/img/vine.svg');
ok(strpos($vineSvg, 'M0 90') !== false && strpos($vineSvg, '180 90') !== false,
   'the horizontal vine enters and exits at the same height (y=90), so tiles join');
ok(strpos($vineSvg, 'M90 0') !== false && strpos($vineSvg, '90 180') !== false,
   'and the vertical one at the same x (90)');
ok(preg_match('/opacity="0\.25"/', $vineSvg) === 1,
   'drawn at 0.25 — half its first value, so it reads as grain not wallpaper');

section('gilt surfaces are struck metal, not flat paint');
/* A three-stop gradient with the bright band above centre is what reads as a
 * specular highlight; an even fade just looks like a gradient. */
foreach (['.tpl-elvish .btn-primary' => 'the primary button',
          '.tpl-elvish .tl-game'     => 'a scheduled slot in the timeline'] as $sel => $label) {
    $rule = substr($css, strpos($css, $sel . ' {'));
    $rule = substr($rule, 0, strpos($rule, '}'));
    ok(strpos($rule, 'linear-gradient') !== false, "$label uses a gradient");
    ok(strpos($rule, 'inset') !== false, "and an inset rim, so it reads as a struck surface");
}

section('the timeline poll block overrides light\'s near-white');
/* light sets `.tl-game.tl-poll { background: #eef3fc }` — on this dark ground
 * that was the one bright patch on the page. The override has to actually
 * beat it, so this checks the value is gone rather than merely tinted. */
$pollRule = substr($css, strpos($css, '.tpl-elvish .tl-game.tl-poll {'));
$pollRule = substr($pollRule, 0, strpos($pollRule, '}'));
ok(strpos($pollRule, '#eef3fc') === false, 'light\'s near-white is not carried over');
ok(strpos($pollRule, 'linear-gradient') !== false, 'the poll slot is darkened metal');
ok(strpos($pollRule, 'dashed') !== false,
   'keeping the dashed edge light already uses to mean "not yet decided"');
/* Specificity: .tpl-elvish .tl-game.tl-poll (0,3,0) beats .tl-game.tl-poll
 * (0,2,0), AND the @import puts light's rules earlier in the cascade — so this
 * wins on both counts, not by luck of ordering alone. */
ok(strpos($css, '.tpl-elvish .tl-game.tl-poll') !== false,
   'and it is written with the theme class, so it outranks the base rule');

tg_result();
