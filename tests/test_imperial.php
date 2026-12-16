<?php
/* The imperial theme. Same shape as the other forked-card suites:
 *
 *   1. The theme — discovery, scoping, assets, quality floor.
 *   2. THE SEAL — it stamps live data, so it is tested like data.
 *   3. THE FORK, pinned to light's card. Classic forked this same file and
 *      silently lost its anti-bot field; these assertions are what stop that
 *      recurring.
 */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/verify.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Crusade',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
tg_set_opt('allow_discussions', '1');
tg_set_opt('allow_messaging', '1');
tg_set_opt('default_template', 'imperial');

$css     = file_get_contents(TG_APP_ROOT . '/templates/imperial/css/style.css');
$cardSrc = file_get_contents(TG_APP_ROOT . '/templates/imperial/game_card.php');

section('the theme is discovered and applied');
ok(in_array('imperial', explode(',', tg_eval('echo implode(",", tpl_available());')), true),
   'the directory glob registers it');
$page = tg_get(0, 'index.php', ['day' => 1]);
/* Not an exact-string match: the body also carries the home_layout class
 * (layout-tables-first / layout-timeline-first) after the theme class, so
 * checking for a closing quote right after the theme name would break the
 * moment that feature shipped. A word-boundary regex survives either. */
ok(preg_match('/class="tpl-imperial\b/', $page) === 1, 'the body carries the theme class');
ok(strpos($page, 'templates/imperial/css/style.css') !== false, 'and links its own stylesheet');
/* The base is no longer @import-ed from inside the theme: the page links
 * both sheets, base first, so each carries its own ?v= cache-buster. */
ok(strpos($page, 'templates/light/css/style.css') !== false,
   'with the base stylesheet linked alongside it');

section('every rule is scoped, and every colour is a real colour');
$leaks = [];
foreach (explode("\n", $css) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '/' || $line[0] === '*' || $line[0] === '@') continue;
    if (strpos($line, '{') === false) continue;
    $sel = trim(strstr($line, '{', true));
    if ($sel === '' || strpos($sel, '%') !== false) continue;
    if (strpos($sel, 'tpl-imperial') === false) $leaks[] = $sel;
}
ok(count($leaks) === 0, 'no unscoped rules (stray: ' . implode(' | ', array_slice($leaks, 0, 3)) . ')');
ok(preg_match('/#[0-9a-fA-F]*[g-zG-Z]/', $css) === 0, 'every # literal is a valid hex colour');

section('the SVG assets ship and are real vectors');
/* Only the assets the theme actually USES are required to be referenced. The
 * img/ folder also holds spare devices uploaded for later — asserting a fixed
 * list broke the moment the watermark was swapped from aquila to astartes.
 * So: every asset the stylesheet references must exist and parse, and the
 * three load-bearing ones must still be there. */
preg_match_all('#\.\./img/([a-z0-9_-]+)\.svg#i', $css, $refm);
$referenced = array_unique($refm[1]);
ok(count($referenced) >= 3, 'the stylesheet references its assets (' . implode(', ', $referenced) . ')');
foreach ($referenced as $asset) {
    $p = TG_APP_ROOT . '/templates/imperial/img/' . $asset . '.svg';
    ok(is_file($p), "img/$asset.svg exists");
    ok(@simplexml_load_file($p) !== false, "img/$asset.svg parses as XML");
}
/* The two the theme's own structure depends on, whatever the watermark is. */
foreach (['seal', 'parchment'] as $core) {
    ok(in_array($core, $referenced, true), "the $core asset is still in use");
}
/* Every SVG in the folder must parse, used or not — a malformed spare would
 * fail silently the day someone wires it up. */
foreach (glob(TG_APP_ROOT . '/templates/imperial/img/*.svg') as $f) {
    ok(@simplexml_load_file($f) !== false, basename($f) . ' parses as XML');
}
ok(strpos($css, 'fonts.googleapis') === false && strpos($css, '@font-face') === false,
   'no third-party web font is fetched');
$parch = file_get_contents(TG_APP_ROOT . '/templates/imperial/img/parchment.svg');
ok(substr_count($parch, 'stitchTiles="stitch"') === 2,
   'both turbulence layers stitch, so the parchment tiles without a seam');
$aq = file_get_contents(TG_APP_ROOT . '/templates/imperial/img/aquila.svg');
ok(substr_count($aq, '<use') === 2,
   'the aquila mirrors one half, so its two sides cannot drift apart');
/* Detail enough to reward a look, faint enough to stay a pressed mark. */
ok(substr_count($aq, '<path') >= 15, 'the device carries real detail (pinions, laurel, tail)');
ok(preg_match('/opacity="0\.2\d?"/', $aq) === 1,
   'faded inside the SVG — a background layer has no opacity of its own, and
    fading the body would take the page content with it');
ok(strpos($css, 'opacity: 1;') === false,
   'and no stray body opacity that would wash out the whole page');

section('the palette is parchment-forward, NOT the default grimdark black');
/* The obvious answer for this brief is a near-black page with one acid accent,
 * which is both a generic dark-theme look and not what the setting's own
 * artefacts look like. This theme is built on bone parchment and red wax
 * instead — that is the deliberate risk taken here. */
ok(strpos($css, '--vellum:      #d8cfb4') !== false, 'bone parchment is a primary material');
ok(strpos($css, '--imperial:    #8c1c13') !== false, 'with the red of wax and stamps');
ok(strpos($css, '--iron:        #1a1613') !== false,
   'and the dark is a brown-black ink tone, not neutral #000');
/* The record column is LIGHT — that is what separates this from every other
 * dark theme here, and from the obvious answer. */
$infoRule = substr($css, strpos($css, '.tpl-imperial .gc-info {'));
$infoRule = substr($infoRule, 0, strpos($infoRule, '}'));
ok(strpos($infoRule, 'background-color: var(--vellum)') !== false,
   'the record column is parchment, not another dark panel');
ok(stripos($css, '#0f0') === false && stripos($css, '#39ff') === false,
   'and there is no acid-green accent anywhere');

section('SIGNATURE: the seal stamps live data, it is not a sticker');
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($tableId,$eventId,$dayId,'Light Duty',4,'16:00',120,0,1.2)");
$lightId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($tableId,$eventId,$dayId,'Heavy Duty',4,'18:00',120,0,4.7)");
db_run("INSERT INTO players (game_id,name,email,is_reserve) VALUES ($lightId,'Cato','cato@t.pl',0)");

$sealed = tg_get(0, 'index.php', ['day' => 1]);
preg_match_all('/im-seal weight-(\d)"[^>]*>\s*<span class="im-seal-value">([^<]*)</s', $sealed, $sm, PREG_SET_ORDER);
ok(count($sm) === 2, 'every record carries a seal');
$byWeight = [];
foreach ($sm as $r) { $byWeight[$r[1]] = $r[2]; }
ok(isset($byWeight['1']) && trim($byWeight['1']) === '1,2',
   'a light game stamps its real weight into the wax');
ok(isset($byWeight['5']) && trim($byWeight['5']) === '4,7', 'and a heavy one stamps its own');
/* The wax tint uses the SHARED weight scale, so heavier games read redder in
 * the same way they do on every other theme. */
foreach ([1, 3, 5] as $n) {
    ok(strpos($css, '.tpl-imperial .im-seal.weight-' . $n . ' {') !== false,
       "bucket $n tints the wax");
}
/* The tint is a hue-rotate on the element, NOT an overlay disc. An earlier
 * version painted a flat tinted circle over the seal with ::after, which
 * covered the sheen, the rim shadow and the ribbon tops alike — that is what
 * made the layers look wrong. Rotating the hue keeps every highlight. */
ok(strpos($css, 'mix-blend-mode: multiply') === false,
   'no flat overlay disc — that flattened the seal\'s own shading');
ok(strpos($css, '.tpl-imperial .im-seal.weight-1 { filter:') !== false
   && strpos($css, 'hue-rotate(') !== false,
   'the wax is tinted by rotating its hue, so the pressed highlights survive');
/* Heaviest keeps the wax's natural red — no rotation at all. */
$w5 = substr($css, strpos($css, '.tpl-imperial .im-seal.weight-5 {'));
$w5 = substr($w5, 0, strpos($w5, '}'));
ok(strpos($w5, 'hue-rotate') === false, 'the heaviest bucket keeps the wax\'s own blood red');
/* Every bucket must keep the drop shadow, or tinting would silently drop it. */
foreach ([1, 2, 3, 4, 5] as $n) {
    $r = substr($css, strpos($css, '.tpl-imperial .im-seal.weight-' . $n . ' {'));
    $r = substr($r, 0, strpos($r, '}'));
    ok(strpos($r, 'drop-shadow') !== false, "bucket $n keeps its drop shadow");
}

section('the seal sits in the right layer and clear of the designation');
/* From a screenshot: the seal overlapped the start time, and the ribbons
 * appeared to render over the wax. Both are fixed structurally. */
$sealRule = substr($css, strpos($css, '.tpl-imperial .im-seal {'));
$sealRule = substr($sealRule, 0, strpos($sealRule, '}'));
ok(preg_match('/top: 3\.4rem/', $sealRule) === 1,
   'the seal hangs BELOW the designation line, not across it');
ok(preg_match('/z-index: 3/', $sealRule) === 1, 'and above the sheet it lies on');
ok(preg_match('/\.tpl-imperial \.gc-info \{[^}]*z-index: 2/s', $css) === 1,
   'with the record column above the roster, so the seal can overhang the join');
ok(preg_match('/\.tpl-imperial \.im-designation \{[^}]*padding-right: 2\.6rem/s', $css) === 1,
   'and the designation line reserves room so the hour never runs under it');

/* Paint order inside the SVG: ribbons must be drawn BEFORE the disc, or the
 * disc appears to sit behind them. */
$sealSvg2 = file_get_contents(TG_APP_ROOT . '/templates/imperial/img/seal.svg');
$firstRibbon = strpos($sealSvg2, 'url(#vellum)');
$discPos     = strpos($sealSvg2, 'url(#wax)');
ok($firstRibbon !== false && $discPos !== false && $firstRibbon < $discPos,
   'the ribbons are painted before the disc, so the wax sits on top of them');
ok(strpos($sealSvg2, 'url(#bounce)') !== false,
   'the wax carries a cool blue bounce, so it is not a flat red disc');
ok(strpos($sealSvg2, 'url(#sheen)') !== false, 'and a specular sheen, so it reads as domed');
ok(strpos($sealSvg2, 'ellipse cx="60" cy="48"') !== false,
   'with a cast shadow onto the ribbons beneath it');
$sealSvg = file_get_contents(TG_APP_ROOT . '/templates/imperial/img/seal.svg');
ok(substr_count($sealSvg, 'url(#vellum)') === 2,
   'the seal hangs on two parchment ribbons, as a purity seal does');

section('the designation line numbers the record');
/* A bureaucracy numbers everything it files, and this is the game's real id —
 * a reference you could actually quote, not invented decoration. */
ok(preg_match('/im-ref">M(\d{5})</', $sealed, $refM) === 1, 'each record carries a file reference');
ok((int)$refM[1] > 0, 'derived from the row id, zero-padded');
ok(substr_count($sealed, 'im-designation') === 2, 'one per record');

section('the muster roll states its vacancies');
/* The reason this theme forks the card: light renders only players that exist,
 * so an empty seat has no row to appear on. */
ok(substr_count($sealed, 'im-assigned') === 1, 'one assigned crew member');
ok(substr_count($sealed, 'im-vacant') > 0, 'and the remaining seats are listed as vacancies');
preg_match_all('/im-line-no">([^<]*)</', $sealed, $lm);
ok(in_array('01', $lm[1], true) && in_array('02', $lm[1], true),
   'the roll is numbered, so the column can be scanned');

/* Reserves hold no seat, so adding one must not fill a vacancy. */
$before = substr_count($sealed, 'im-vacant');
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($lightId,'Standby',1)");
ok(substr_count(tg_get(0, 'index.php', ['day' => 1]), 'im-vacant') === $before,
   'a reserve does not fill a vacancy — they hold no seat');
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($lightId,'Real',0)");
ok(substr_count(tg_get(0, 'index.php', ['day' => 1]), 'im-vacant') === $before - 1,
   'but assigning real crew does');
db_run("DELETE FROM players WHERE name IN ('Standby','Real')");

section('layout is the shared two-panel split, with its own departures');
ok(strpos($cardSrc, 'gc-info') !== false && strpos($cardSrc, 'gc-players') !== false,
   'it keeps the classic/steampunk two-panel structure');
ok(preg_match('/\.tpl-imperial \.gc-players \{[^}]*margin-left: -0\.8rem/s', $css) === 1,
   'with the roster overlapping the record');
/* But not an identical copy — these three are this theme's own. */
ok(strpos($cardSrc, 'im-designation') !== false, 'plus a numbered designation line');
ok(strpos($cardSrc, 'im-seal') !== false, 'the purity seal');
ok(strpos($cardSrc, 'im-vacant') !== false, 'and stated vacancies');
ok(preg_match('/\.tpl-imperial \.gc-info \{[^}]*width: 250px/s', $css) === 1,
   'and its own column width, not steampunk\'s 235px');

section('THE FORK: pinned to light\'s card so it cannot silently drift');
$controls = [
    'sign_up.php'         => 'the signup control',
    'edit_game.php'       => 'the edit button',
    'delete_game.php'     => 'the delete button',
    'delete_player.php'   => 'the per-player remove control',
    'message.php?game='   => 'the message-all-players envelope',
    'message.php?player=' => 'the per-player message envelope',
    'add_comment.php'     => 'the comment form',
];
$asAdmin = tg_get($adminId, 'index.php', ['day' => 1]);
foreach ($controls as $needle => $label) {
    ok(strpos($asAdmin, $needle) !== false, "the fork still offers $label");
}
/* The exact loss that shipped in classic. */
ok(strpos($asAdmin, 'name="csrf"') !== false, 'the comment form keeps its CSRF field');
ok(strpos($asAdmin, 'name="af_ts"') !== false, 'and its anti-bot timestamp — the field classic lost');
ok(strpos($asAdmin, 'name="website"') !== false, 'and the honeypot');

$lightSrc = file_get_contents(TG_APP_ROOT . '/templates/light/game_card.php');
foreach (['rules-', 'p-signedby', 'game-archived', 'reserve-tag'] as $cls) {
    ok(strpos($cardSrc, $cls) !== false && strpos($lightSrc, $cls) !== false,
       "'$cls' is carried by both the fork and light's card");
}

section('the delete link is the rightmost thing in a row');
/* .gc-resign is pushed right by an auto margin, so anything rendered after it
 * lands to its right. Comments stripped first — the note above that code
 * mentions the class by name. */
$crew = substr($cardSrc, strpos($cardSrc, '$p = $crew[$i] ?? null;'));
$crew = substr($crew, 0, strpos($crew, 'a vacancy on the roll'));
$crew = preg_replace('!//[^\n?]*!', '', $crew);
ok(strpos($crew, 'p-signedby') < strpos($crew, 'gc-resign'),
   '"signed up by" is rendered before the delete link');

section('the archived state still works');
db_run("UPDATE games SET is_archived = 1 WHERE id = $lightId");
$arch = tg_get($adminId, 'index.php', ['day' => 1]);
ok(strpos($arch, 'game-archived') !== false, 'a struck record renders its faded state');
ok(strpos($arch, 'bring_back.php') !== false, 'with the reinstate button');
db_run("UPDATE games SET is_archived = 0 WHERE id = $lightId");

section('the timeline poll block overrides light\'s near-white');
$pollRule = substr($css, strpos($css, '.tpl-imperial .tl-game.tl-poll {'));
$pollRule = substr($pollRule, 0, strpos($pollRule, '}'));
ok(strpos($pollRule, '#eef3fc') === false, "light's near-white is not carried over");
ok(strpos($pollRule, 'dashed') !== false, 'and it keeps the dashed edge meaning "not yet decided"');

section('the quality floor');
ok(strpos($css, 'focus-visible') !== false, 'keyboard focus is styled');
ok(preg_match('/focus-visible[^{]*\{[^}]*outline:/s', $css) === 1, 'with a real outline');
ok(strpos($css, '.tpl-imperial select option {') !== false,
   'the open dropdown is readable on this dark chrome');
ok(strpos($css, '@media (max-width: 700px)') !== false, 'and it adapts on narrow screens');
$mq = substr($css, strpos($css, '@media (max-width: 700px)'));
ok(strpos($mq, '.tpl-imperial .im-seal') !== false,
   'the seal moves inside the sheet on mobile — hanging off the edge would clip');
ok(count(glob(TG_APP_ROOT . '/templates/imperial/*.php')) === 1, 'and only ONE template is forked');

tg_result();
