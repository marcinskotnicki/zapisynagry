<?php
/* The space theme. Same two jobs as tests/test_elvish.php:
 *
 *   1. The theme — discovery, scoping, assets, the manifest's arithmetic, and
 *      the quality floor.
 *   2. THE FORK, pinned to light's card. This is the second theme to override
 *      game_card.php, and classic showed what happens when a fork isn't tied
 *      to its source: it silently lost a control for months. Every control
 *      light's card offers is asserted here.
 */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/verify.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Apollo',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
tg_set_opt('allow_discussions', '1');
tg_set_opt('allow_messaging', '1');
tg_set_opt('default_template', 'space');

$css     = file_get_contents(TG_APP_ROOT . '/templates/space/css/style.css');
$cardSrc = file_get_contents(TG_APP_ROOT . '/templates/space/game_card.php');

section('the theme is discovered and applied');
ok(in_array('space', explode(',', tg_eval('echo implode(",", tpl_available());')), true),
   'the directory glob registers it, no list to update');
$page = tg_get(0, 'index.php', ['day' => 1]);
/* Not an exact-string match: the body also carries the home_layout class
 * (layout-tables-first / layout-timeline-first) after the theme class, so
 * checking for a closing quote right after the theme name would break the
 * moment that feature shipped. A word-boundary regex survives either. */
ok(preg_match('/class="tpl-space\b/', $page) === 1, 'the body carries the theme class');
ok(strpos($page, 'templates/space/css/style.css') !== false, 'and links its own stylesheet');
/* The base is no longer @import-ed from inside the theme: the page links
 * both sheets, base first, so each carries its own ?v= cache-buster. */
ok(strpos($page, 'templates/light/css/style.css') !== false,
   'with the base stylesheet linked alongside it');

section('every rule is scoped to .tpl-space');
$leaks = [];
foreach (explode("\n", $css) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '/' || $line[0] === '*' || $line[0] === '@') continue;
    if (strpos($line, '{') === false) continue;
    $sel = trim(strstr($line, '{', true));
    if ($sel === '' || strpos($sel, '%') !== false) continue;
    if (strpos($sel, 'tpl-space') === false) $leaks[] = $sel;
}
ok(count($leaks) === 0, 'no unscoped rules (stray: ' . implode(' | ', array_slice($leaks, 0, 3)) . ')');

section('no malformed colour literals');
/* css-tree parses a bad hex like #e8destroy as a bare identifier rather than
 * an error, so a typo in a colour is invisible to the parser. It needs its own
 * check — this one caught a real one while the theme was being written. */
ok(preg_match('/#[0-9a-fA-F]*[g-zG-Z]/', $css) === 0,
   'every # literal is a valid hex colour');

section('the SVG assets ship and are real vectors');
foreach (['starfield', 'planet'] as $asset) {
    $p = TG_APP_ROOT . '/templates/space/img/' . $asset . '.svg';
    ok(is_file($p), "img/$asset.svg exists");
    ok(@simplexml_load_file($p) !== false, "img/$asset.svg parses as XML");
    ok(strpos($css, "../img/$asset.svg") !== false, 'and the stylesheet references it');
}
ok(strpos($css, 'fonts.googleapis') === false && strpos($css, '@font-face') === false,
   'no third-party web font is fetched');

section('SIGNATURE: the view is a window, not wallpaper');
/* All three background layers are fixed, so content scrolls THROUGH the view
 * instead of dragging it — that is what makes it read as a window. */
$bodyRule = substr($css, strpos($css, 'body.tpl-space {'));
$bodyRule = substr($bodyRule, 0, strpos($bodyRule, '}'));
ok(strpos($bodyRule, 'planet.svg') !== false && strpos($bodyRule, 'starfield.svg') !== false,
   'the planet and starfield are both painted');
ok(substr_count($bodyRule, 'fixed') >= 1 && strpos($bodyRule, 'background-attachment') !== false,
   'and attached fixed, so they do not scroll with the content');
ok(strpos($bodyRule, 'bottom center') !== false, 'the limb is anchored to the foot of the frame');
/* The starfield must tile seamlessly: stars are points with no stroke crossing
 * an edge, so the only requirement is that none sits on one. */
$stars = file_get_contents(TG_APP_ROOT . '/templates/space/img/starfield.svg');
preg_match_all('/c[xy]="(\d+)"/', $stars, $m);
$tooClose = array_filter($m[1], function ($v) { return (int)$v < 8 || (int)$v > 212; });
ok(count($tooClose) === 0, 'no star sits within 8px of a tile edge, so tiles never show a seam');

section('the palette avoids the default space-theme look');
/* A near-black ground with one acid-green accent is where space themes land by
 * default. This one is blue-violet with two accents drawn from the subject. */
ok(strpos($css, '--void:       #080d1a') !== false, 'the ground is blue-violet, not pure black');
ok(strpos($css, '--worm:       #fc3d21') !== false, "NASA's own signal red is the primary accent");
ok(strpos($css, '--azure:      #58a6e8') !== false, 'with instrument blue as the second');
ok(stripos($css, '#0f0') === false && stripos($css, '#00ff') === false,
   'and no terminal-green anywhere');

section('type splits by role, the way mission displays do');
ok(strpos($css, '--font-sp:') !== false && strpos($css, '--font-tele:') !== false,
   'two stacks: condensed technical for lettering, monospace for numbers');
ok(strpos($css, 'Bahnschrift') !== false && strpos($css, 'DIN Alternate') !== false,
   'the lettering stack leads with the aerospace-signage faces');
ok(strpos($css, 'tabular-nums') !== false,
   'and figures are tabular, so a value does not shift its column as it changes');
/* The monospace belongs on data only — putting it on prose would be costume. */
$teleRule = substr($css, strpos($css, '.tpl-space .game-time, '));
$teleRule = substr($teleRule, 0, strpos($teleRule, '}'));
ok(strpos($teleRule, 'game-comment') === false && strpos($teleRule, 'game-name') === false,
   'the monospace is on readouts, never on prose or headings');

section('CREW MANIFEST: numbered slots, filled and open');
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($tableId,$eventId,$dayId,'Tzolkin',4,'16:00',120,0,3.5)");
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id,name,email,is_reserve) VALUES ($gameId,'Armstrong','arm@t.pl',0)");
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'Aldrin',0)");
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'Collins',1)");

$m = tg_get(0, 'index.php', ['day' => 1]);
ok(substr_count($m, 'sp-slot-filled') === 3, '3 filled slots: 2 crew + 1 standby');
ok(substr_count($m, 'sp-slot-open') === 2, '2 open slots: max 4 minus 2 crew');
preg_match_all('/<span class="sp-num">([^<]*)</', $m, $nums);
ok(implode(',', $nums[1]) === '01,02,03,04,R1',
   'crew seats number 01-04 continuously across filled and open; standby is R1');
ok(strpos($m, 'sp-standby') !== false, 'standby crew sit in their own block, not mixed into the roster');

/* The open count must track SEATS, not rows — a standby crew member holds no
 * seat, so adding one must not close a slot. */
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'Lovell',1)");
ok(substr_count(tg_get(0, 'index.php', ['day' => 1]), 'sp-slot-open') === 2,
   'adding STANDBY crew does not close an open slot');
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'Haise',0)");
ok(substr_count(tg_get(0, 'index.php', ['day' => 1]), 'sp-slot-open') === 1,
   'but adding real crew does');
db_run("DELETE FROM players WHERE name IN ('Lovell','Haise')");

section('the status lamp encodes a real fact');
/* A lamp that always shows the same thing is decoration. This one means the
 * same thing the signup button's label means. */
ok(strpos($m, 'sp-lamp') !== false && strpos($m, 'sp-lamp-full') === false,
   'seats remain -> the lamp is in its normal state');
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'Duke',0)");
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'Young',0)");
$full = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($full, 'sp-lamp-full') !== false, 'at capacity -> the lamp switches to caution');
ok(substr_count($full, 'sp-slot-open') === 0, 'and no open slots remain');
db_run("DELETE FROM players WHERE name IN ('Duke','Young')");

section('THE FORK: pinned to light\'s card so it cannot silently drift');
$controls = [
    'sign_up.php'         => 'the signup button',
    'edit_game.php'       => 'the edit button',
    'delete_game.php'     => 'the delete button',
    'delete_player.php'   => 'the per-player remove button',
    'message.php?game='   => 'the message-all-players envelope',
    'message.php?player=' => 'the per-player message envelope',
    'add_comment.php'     => 'the comment form',
];
$asAdmin = tg_get($adminId, 'index.php', ['day' => 1]);
foreach ($controls as $needle => $label) {
    ok(strpos($asAdmin, $needle) !== false, "the fork still offers $label");
}
ok(strpos($asAdmin, 'name="csrf"') !== false, 'the comment form keeps its CSRF field');
ok(strpos($asAdmin, 'name="af_ts"') !== false, 'and its anti-bot timestamp');
ok(strpos($asAdmin, 'name="website"') !== false, 'and the honeypot');

$lightSrc = file_get_contents(TG_APP_ROOT . '/templates/light/game_card.php');
foreach (['weight-badge', 'rules-', 'rules_icon_html', 'p-signedby', 'game-archived'] as $cls) {
    ok(strpos($cardSrc, $cls) !== false && strpos($lightSrc, $cls) !== false,
       "'$cls' is carried by both the fork and light's card");
}

section('the archived state still works');
db_run("UPDATE games SET is_archived = 1 WHERE id = $gameId");
$arch = tg_get($adminId, 'index.php', ['day' => 1]);
ok(strpos($arch, 'game-archived') !== false, 'an archived game renders its scrubbed state');
ok(strpos($arch, 'bring_back.php') !== false, 'with the bring-back button');
ok(strpos($arch, 'sp-slots') === false, 'and no manifest — a scrubbed mission has no crew to list');
db_run("UPDATE games SET is_archived = 0 WHERE id = $gameId");

section('the timeline poll block overrides light\'s near-white');
$pollRule = substr($css, strpos($css, '.tpl-space .tl-game.tl-poll {'));
$pollRule = substr($pollRule, 0, strpos($pollRule, '}'));
ok(strpos($pollRule, '#eef3fc') === false, "light's near-white is not carried over");
ok(strpos($pollRule, 'dashed') !== false, 'and it keeps the dashed edge meaning "not yet decided"');

section('layout is loosely corkboard\'s');
ok(preg_match('/\.tpl-space \.game-list \{[^}]*justify-content: center/s', $css) === 1, 'cards are centred');
ok(preg_match('/\.tpl-space \.game-list \{[^}]*flex-wrap: wrap/s', $css) === 1, 'and wrap');
ok(preg_match('/flex: 0 1 46%/', $css) === 1, 'at 46%, near corkboard\'s 44%');
ok(strpos($css, '@media (max-width: 1120px)') !== false, 'sharing corkboard\'s 1120px breakpoint');
ok(count(glob(TG_APP_ROOT . '/templates/space/*.php')) === 1, 'and only ONE template is forked');

section('the quality floor');
ok(strpos($css, 'focus-visible') !== false, 'keyboard focus is styled');
ok(preg_match('/focus-visible[^{]*\{[^}]*outline:/s', $css) === 1, 'with a real outline');
ok(strpos($css, '@media (max-width: 700px)') !== false, 'and a small-screen breakpoint');
ok(strpos($css, '.tpl-space .weight-1') === false && strpos($css, '.tpl-space .weight-5') === false,
   'the weight colour scale is left alone — it encodes data shared across themes');

tg_result();
