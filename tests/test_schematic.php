<?php
/* The schematic theme. It forks BOTH card templates, so it gets the strictest
 * pinning of the set:
 *
 *   1. The theme — discovery, scoping, assets, quality floor.
 *   2. THE COLOUR KEY and THE CAPACITY TRACK — both carry real data, so both
 *      are tested as data rather than eyeballed as styling.
 *   3. THE TWO FORKS, pinned to light's game_card AND poll_card. Classic forked
 *      one file and silently lost its anti-bot field; two forks doubles that
 *      surface.
 */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/polls.php';
require TG_APP_ROOT . '/inc/verify.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Con',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
foreach ([1, 2] as $n) {
    db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,$n)");
}
$t1 = (int)db_val("SELECT id FROM game_tables WHERE table_number = 1");
$t2 = (int)db_val("SELECT id FROM game_tables WHERE table_number = 2");
tg_set_opt('allow_polls', '1');
tg_set_opt('allow_discussions', '1');
tg_set_opt('allow_messaging', '1');
tg_set_opt('default_template', 'schematic');

$css      = file_get_contents(TG_APP_ROOT . '/templates/schematic/css/style.css');
$gameSrc  = file_get_contents(TG_APP_ROOT . '/templates/schematic/game_card.php');
$pollSrc  = file_get_contents(TG_APP_ROOT . '/templates/schematic/poll_card.php');
$lightG   = file_get_contents(TG_APP_ROOT . '/templates/light/game_card.php');
$lightP   = file_get_contents(TG_APP_ROOT . '/templates/light/poll_card.php');

section('the theme is discovered and applied');
ok(in_array('schematic', explode(',', tg_eval('echo implode(",", tpl_available());')), true),
   'the directory glob registers it');
$page = tg_get(0, 'index.php', ['day' => 1]);
/* Not an exact-string match: the body also carries the home_layout class
 * (layout-tables-first / layout-timeline-first) after the theme class, so
 * checking for a closing quote right after the theme name would break the
 * moment that feature shipped. A word-boundary regex survives either. */
ok(preg_match('/class="tpl-schematic\b/', $page) === 1, 'the body carries the theme class');
ok(strpos($page, 'templates/schematic/css/style.css') !== false, 'and links its own stylesheet');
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
    if (strpos($sel, 'tpl-schematic') === false) $leaks[] = $sel;
}
ok(count($leaks) === 0, 'no unscoped rules (stray: ' . implode(' | ', array_slice($leaks, 0, 3)) . ')');
ok(preg_match('/#[0-9a-fA-F]*[g-zG-Z]/', $css) === 0, 'every # literal is a valid hex colour');

section('the SVG assets ship and are real vectors');
foreach (['grid', 'rosette'] as $asset) {
    $p = TG_APP_ROOT . '/templates/schematic/img/' . $asset . '.svg';
    ok(is_file($p), "img/$asset.svg exists");
    ok(@simplexml_load_file($p) !== false, "img/$asset.svg parses as XML");
    ok(strpos($css, "../img/$asset.svg") !== false, 'and the stylesheet references it');
}
ok(strpos($css, 'fonts.googleapis') === false && strpos($css, '@font-face') === false,
   'no third-party web font is fetched');
/* The rosette's scale must be real geometry, not eyeballed marks. */
$ros = file_get_contents(TG_APP_ROOT . '/templates/schematic/img/rosette.svg');
ok(substr_count($ros, '<path d="M') >= 60,
   'the rosette carries a full 60-tick instrument scale, generated not drawn');
ok(strpos($ros, '<script') === false, 'and no script — the ticks are baked geometry');

section('THE COLOUR KEY: five channels, keyed by table');
/* This is the only multi-accent theme here; every other has exactly one. The
 * channel comes from the TABLE, so games sharing a table share a band and the
 * page reads as a keyed system. That is real information, not decoration. */
foreach ([1, 2, 3, 4, 5] as $n) {
    ok(strpos($css, '.tpl-schematic .sc-chan-' . $n . ' { --chan:') !== false,
       "channel $n is defined");
}
ok(strpos($gameSrc, "\$table_no ?? \$g['table_id']") !== false,
   'a game takes its channel from the table NUMBER (id only as a fallback)');
ok(strpos($pollSrc, "\$table_no ?? \$poll['table_id']") !== false,
   'and a poll from the same, so a table reads as one colour throughout');

db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($t1,$eventId,$dayId,'Voidfall',5,'16:00',180,0,4.6)");
$gameA = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($t2,$eventId,$dayId,'Lisboa',3,'18:00',120,2,3.9)");
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($t1,$eventId,$dayId,'Kanban',4,'20:00',120,1,3.8)");

$keyed = tg_get(0, 'index.php', ['day' => 1]);
preg_match_all('/sc-strip sc-chan-(\d)/', $keyed, $chm);
ok(count($chm[1]) === 3, 'every strip carries a channel');
/* Cards are grouped BY TABLE on the page, so the two table-1 games render
 * adjacently — the DOM order is [t1, t1, t2], not interleaved. Asserting the
 * mapping directly rather than by position keeps this independent of ordering. */
$chanOf = function ($tableId) { return ((int)$tableId % 5) + 1; };
ok($chm[1][0] === (string)$chanOf($t1) && $chm[1][1] === (string)$chanOf($t1),
   'both games on table 1 carry table 1\'s channel');
ok($chm[1][2] === (string)$chanOf($t2), 'and the table 2 game carries a different one');
ok($chanOf($t1) !== $chanOf($t2), 'the two tables really do key to different channels');

section('SIGNATURE: the capacity track states its open seats');
db_run("INSERT INTO players (game_id,name,email,is_reserve) VALUES ($gameA,'Ola','o@t.pl',0)");
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameA,'Kuba',0)");
$tracked = tg_get(0, 'index.php', ['day' => 1]);
/* Two taken of five on game A; the other two games are empty. Counting the
 * whole page keeps this independent of card order. */
$onA = substr_count($tracked, 'sc-slot-on');
ok($onA === 2, 'a filled chip per taken seat');
ok(substr_count($tracked, 'sc-slot-off') === (5 - 2) + 3 + 4,
   'and an open chip per free seat, across every strip');

/* Reserves hold no seat, so they must not close an open chip. */
$offBefore = substr_count($tracked, 'sc-slot-off');
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameA,'Rez',1)");
$withRes = tg_get(0, 'index.php', ['day' => 1]);
ok(substr_count($withRes, 'sc-slot-off') === $offBefore,
   'a reserve does not close an open seat');
ok(strpos($withRes, 'sc-track-reserve') !== false, 'reserves get their own track below');
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameA,'Real',0)");
ok(substr_count(tg_get(0, 'index.php', ['day' => 1]), 'sc-slot-off') === $offBefore - 1,
   'but a real signup does');
db_run("DELETE FROM players WHERE name IN ('Rez','Real')");

/* A very large game must not blow the track out to hundreds of chips. */
db_run("UPDATE games SET max_players = 40 WHERE id = $gameA");
ok(substr_count(tg_get(0, 'index.php', ['day' => 1]), 'sc-slot-more') === 1,
   'an oversized table caps the track and says how many more there are');
db_run("UPDATE games SET max_players = 5 WHERE id = $gameA");

section('LAYOUT is horizontal, unlike every other theme');
/* The others are a grid of cards or a two-panel split. This is one full-width
 * strip per row: identity block, then body, read across. */
ok(preg_match('/\.tpl-schematic \.game-list \{[^}]*flex-direction: column/s', $css) === 1,
   'strips stack vertically, one per row');
ok(preg_match('/\.tpl-schematic \.sc-strip \{[^}]*width: 100%/s', $css) === 1, 'each is full width');
ok(preg_match('/\.tpl-schematic \.sc-id \{[^}]*flex: 0 0 74px/s', $css) === 1,
   'with a fixed identity block on the left');
ok(strpos($css, 'clip-path: polygon(0 0, calc(100% - 16px) 0') !== false,
   'and the chamfered corner the reference is known for, done with clip-path so it holds at any height');
/* Not a copy of the two-panel themes. */
ok(strpos($gameSrc, 'gc-info') === false && strpos($gameSrc, 'gc-players') === false,
   'it does not reuse the classic/steampunk two-panel structure');

section('BOTH forks are pinned to light\'s cards');
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($t1,$eventId,$dayId,'Ala',$adminId,'21:00',0,1)");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($pollId,'On Mars',3,4,150,4.2)");
$asAdmin = tg_get($adminId, 'index.php', ['day' => 1]);

$controls = [
    'sign_up.php'         => 'the signup control',
    'edit_game.php'       => 'the game edit button',
    'delete_game.php'     => 'the game delete button',
    'delete_player.php'   => 'the per-player remove control',
    'message.php?game='   => 'the message-all-players envelope',
    'message.php?player=' => 'the per-player message envelope',
    'add_comment.php'     => 'the comment form',
    'vote.php'            => 'the vote control',
    'edit_poll.php'       => 'the poll edit button',
    'delete_poll.php'     => 'the poll delete button',
    'add_poll_game.php'   => 'the add-candidate button',
    'message.php?poll'    => 'the poll message envelope',
];
foreach ($controls as $needle => $label) {
    ok(strpos($asAdmin, $needle) !== false, "the forks still offer $label");
}
/* The exact loss that shipped in classic — and there are TWO forks here, so
 * checking a page TOTAL is too weak: dropping the field from one fork still
 * leaves the other form's copy and a `>= 2` count passes. Verified by removing
 * it from the poll fork — the total check passed, which is why this counts the
 * forms and asserts every one of them carries all three fields. */
$formCount = 0;
$missing = [];
foreach (preg_split('/(?=<form\b)/', $asAdmin) as $part) {
    if (strpos($part, '<form') !== 0) continue;
    $end  = strpos($part, '</form>');
    $form = $end === false ? $part : substr($part, 0, $end);
    if (strpos($form, 'add_comment.php') === false) continue;   // the guarded ones here
    $formCount++;
    foreach (['csrf', 'af_ts', 'website'] as $field) {
        if (strpos($form, 'name="' . $field . '"') === false) $missing[] = "form $formCount:$field";
    }
}
ok($formCount >= 2, 'both forks render comment forms (found ' . $formCount . ')');
ok(count($missing) === 0,
   'and EACH carries csrf + anti-bot + honeypot (' . implode(' ', $missing) . ')');

/* Structural parity on the things that carry meaning. */
foreach (['weight-', 'rules-', 'p-signedby', 'game-archived'] as $cls) {
    ok(strpos($gameSrc, $cls) !== false && strpos($lightG, $cls) !== false,
       "'$cls' is carried by both the game fork and light's card");
}
foreach (['poll-opt-name', 'poll-opt-bar', 'poll-opt-votes', 'poll-tag'] as $cls) {
    ok(strpos($pollSrc, $cls) !== false && strpos($lightP, $cls) !== false,
       "'$cls' is carried by both the poll fork and light's card");
}

section('the poll fork copies light\'s guards rather than reinventing them');
/* "End voting now" is ACCOUNT-ONLY — a verified guest may edit and delete but
 * not force a resolve. Easy to get subtly wrong when reimplementing. */
ok(strpos($pollSrc, 'verify_can_end_poll($poll)') !== false && strpos($lightP, 'verify_can_end_poll($poll)') !== false,
   'the end-voting guard is the shared account-only one, as light\'s is');
ok(strpos($pollSrc, "\$c['votes']") !== false,
   'candidate tallies read the real field name');
ok(strpos($pollSrc, "\$c['voted']") !== false,
   'and the per-viewer voted flag the controller already resolved');
ok(strpos($pollSrc, 'poll_cancel_vote') !== false, 'using the real cancel-vote key');

section('the poll renders as side-by-side modules');
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($pollId,'Kanban',1,4,120,3.5)");
$cand2 = (int)db()->lastInsertId();
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules) VALUES ($cand2,$pollId,'V','v@t.pl',0)");
$polled = tg_get(0, 'index.php', ['day' => 1]);
ok(substr_count($polled, 'sc-module"') === 1 && substr_count($polled, 'sc-module ') >= 1,
   'each candidate is its own module');
ok(strpos($polled, 'sc-module-full') !== false,
   'and one that has met its threshold is marked');
ok(preg_match('/poll-opt-bar is-full/', $polled) === 1, 'its gauge reads full');

section('poll options are compact inline rows, not tall tiles');
/* Tiles made every option as tall as its tallest element and squeezed the
 * name. A row reads like a line in a table, which is what a candidate list
 * actually is. */
$mod = substr($css, strpos($css, '.tpl-schematic .sc-module {'));
$mod = substr($mod, 0, strpos($mod, '}'));
ok(strpos($mod, 'flex-direction: column') === false, 'the option no longer stacks vertically');
ok(strpos($mod, 'align-items: center') !== false, 'its parts sit on one line');
ok(preg_match('/\.tpl-schematic \.sc-modules \{[^}]*flex-direction: column/s', $css) === 1,
   'and the options themselves stack as full-width rows');
/* Name gives up width; the figures and the control must not wrap away. */
ok(preg_match('/\.tpl-schematic \.sc-module-head \{[^}]*text-overflow: ellipsis/s', $css) === 1,
   'a long name truncates rather than wrapping the row onto a second line');
ok(preg_match('/\.tpl-schematic \.poll-opt-meta \{[^}]*white-space: nowrap/s', $css) === 1,
   'the figures stay inline after it');
ok(strpos($css, '.tpl-schematic .sc-module > .btn,') !== false
   && strpos($css, 'margin-left: auto') !== false,
   'and the vote control is pushed to the right edge, same place on every row');
ok(strpos($mod, 'clip-path: none') !== false,
   'the chamfer is dropped on a thin row — it would just clip the text');

section('the vote gauge is back on the row\'s bottom edge');
$bar = substr($css, strpos($css, '.tpl-schematic .poll-opt-bar {'));
$bar = substr($bar, 0, strpos($bar, '}'));
ok(strpos($bar, 'position: absolute') !== false, 'the gauge is pinned, not in the flex flow');
ok(strpos($bar, 'bottom: 0') !== false, 'along the bottom edge');
ok(strpos($bar, 'left: 0') !== false && strpos($bar, 'right: 0') !== false, 'full width');
/* It can only pin to the row if the row is the positioned ancestor. */
ok(strpos($mod, 'position: relative') !== false,
   'and the option is the positioned box it pins to');
/* Room reserved so the bar never sits under the text. */
ok(preg_match('/\.sc-module \{[^}]*padding: [^;]*0\.4rem;/s', $css) === 1,
   'with bottom padding reserving it a clear strip');

section('mobile keeps the row inline instead of stacking the control');
/* The base sheet drops a poll option's vote control onto its own full-width
 * line on mobile — added when options were a stacked list. That would undo
 * this change, so the theme overrides it back. */
$scMq = substr($css, strpos($css, '@media (max-width: 700px)'));
ok(strpos($scMq, '.tpl-schematic .sc-module > .btn,') !== false
   && strpos($scMq, 'flex: 0 0 auto') !== false,
   'the control stays on the row on a phone');
ok(strpos($scMq, 'width: auto') !== false, 'and does not stretch to full width');
ok(strpos($scMq, 'weight-badge { display: none') !== false,
   'weight is the first thing dropped when space runs out, not the tally or the control');

section('the poll tab stripe stays readable');
/* The hazard stripe marks a poll unresolved, but at .18 white it broke up the
 * time sitting on it. */
$stripe = substr($css, strpos($css, '.tpl-schematic .sc-poll .sc-id {'));
$stripe = substr($stripe, 0, strpos($stripe, '}'));
ok(preg_match('/rgba\(255, 255, 255, \.0[0-9]\)/', $stripe) === 1,
   'the white stripe is well under half opacity, so the block stays near a flat colour');
ok(strpos($stripe, '.18') === false, 'the old high-contrast value is gone');
ok(strpos($css, '.tpl-schematic .sc-poll .sc-id-time { text-shadow') !== false,
   'and the time carries its own shadow for the stripe it does cross');

section('rules stay tone-coded, never one flat colour');
/* A flat colour on the cell would outrank the shared .rules-* classes and
 * paint every state alike — the bug that shipped in the steampunk theme. */
/* Whitespace-normalised: the stylesheet aligns these three declarations with
 * extra spaces, which a literal match would miss. */
$flatCss = preg_replace('/\s+/', ' ', $css);
foreach (['good' => '#2f7f4a', 'mid' => '#9a6a12', 'bad' => '#b03060'] as $tone => $hex) {
    ok(strpos($flatCss, '.sc-cell-rules.rules-' . $tone . ' .sc-val { color: ' . $hex) !== false,
       "the $tone tone carries its own colour");
}
/* There must be NO bare `.sc-cell-rules { ... color ... }` rule — that is the
 * shape that outranks the tone classes and paints every state alike. */
ok(preg_match('/\.sc-cell-rules\s*\{/', $css) === 0,
   'and the cell itself has no flat rule that could outrank them');

section('the rail: a spine with a node per item, desktop only');
/* The connector language these boards use to show a row belongs to a track.
 * Nodes live on the strips, not the rail, because their spacing follows the
 * strips' own heights — which vary per card and cannot be a repeating
 * background. */
$railMq = substr($css, strpos($css, '@media (min-width: 701px)'));
$railMq = substr($railMq, 0, strpos($railMq, "\n}\n") + 2);
ok(strpos($railMq, '.tpl-schematic .game-list::before') !== false, 'the spine is drawn');
ok(strpos($railMq, '.tpl-schematic .game-list > .sc-strip::before') !== false, 'with a node per strip');
ok(strpos($railMq, '.tpl-schematic .game-list > .sc-strip::after') !== false, 'and a lead joining each to it');
ok(strpos($railMq, 'padding-left: 28px') !== false, 'the list reserves a gutter for it');
ok(strpos($railMq, 'background: var(--chan)') !== false,
   'the node takes the strip\'s channel colour, so the key carries into the diagram');

/* Desktop only: on a phone the gutter is width the strips need more. */
ok(strpos($css, '@media (min-width: 701px)') !== false, 'it is inside a min-width query');
$mobileMq = substr($css, strpos($css, '@media (max-width: 700px)'));
ok(strpos($mobileMq, 'game-list::before') === false, 'and never drawn on mobile');

/* Polls are nodes too, not just games — the selector must be the shared class. */
ok(strpos($railMq, '.sc-strip::before') !== false && strpos($railMq, '.game-card::before') === false,
   'the node selector is the shared strip class, so polls get one as well');

section('the chamfer moved inward so the connector is not clipped');
/* This is the load-bearing part. The chamfer used to sit on .sc-strip together
 * with overflow:hidden, which clipped anything drawn outside the strip — the
 * node and its lead would simply never have appeared. */
$stripRule = substr($css, strpos($css, '.tpl-schematic .sc-strip {'));
$stripRule = substr($stripRule, 0, strpos($stripRule, "\n}"));
ok(strpos($stripRule, 'clip-path') === false, 'the strip itself is no longer clipped');
ok(strpos($stripRule, 'overflow: hidden') === false, 'nor does it hide overflow');
ok(strpos($stripRule, 'position: relative') !== false, 'and it is the positioned host for the node');
/* The chamfer goes on whichever block is LAST. Pinned to .sc-body it appeared
 * mid-card once the art column moved in after it, with the art stranded on the
 * dark board beyond the notch. */
ok(strpos($css, '.tpl-schematic .sc-body:last-child,') !== false
   && strpos($css, '.tpl-schematic .sc-art:last-child') !== false,
   'the chamfer follows whichever block actually ends the card');
ok(preg_match('/\.tpl-schematic \.sc-body \{[^}]*background: var\(--paper\)/s', $css) === 1,
   'the body carries the paper');
ok(preg_match('/\.tpl-schematic \.sc-art \{[^}]*background: var\(--paper\)/s', $css) === 1,
   'and so does the art column, so it sits ON the card rather than beside it');
ok(preg_match('/\.tpl-schematic \.sc-body \{[^}]*background: var\(--paper\)/s', $css) === 1,
   'and the paper moved with it, so the shape still reads as one panel');
/* drop-shadow, not box-shadow: a filter follows the rendered alpha, so the
 * shadow traces the chamfer instead of putting a dark triangle in the notch. */
ok(strpos($stripRule, 'filter: drop-shadow') !== false,
   'the shadow is a filter, so it follows the chamfer rather than boxing it');
/* Comments stripped first: the note explaining WHY this is a drop-shadow says
 * the words "box-shadow", which a naive search finds and reads as the property
 * still being set. */
$stripDecls = preg_replace('!/\*.*?\*/!s', '', $stripRule);
ok(strpos($stripDecls, 'box-shadow') === false, 'and the square box-shadow is gone');
/* Stacked on mobile the notch would bite the middle of the card. */
ok(strpos($mobileMq, 'clip-path: none') !== false,
   'and the chamfer is squared off on mobile, where the id block sits above the body');

section('the box art has its own column at the right of the strip');
/* Moved out of the data cells so it can be large enough to recognise. The lead
 * line repeats the rail's connector language on the opposite edge. */
ok(strpos($gameSrc, 'sc-art') !== false, 'the card renders an art column');
ok(strpos($gameSrc, "!empty(\$g['thumbnail'])") !== false,
   'only when the game actually has art');
ok(strpos($gameSrc, 'sc-cell-thumb') === false,
   'and it is no longer a chip inside the data-cell row');
$artRule = substr($css, strpos($css, '.tpl-schematic .sc-art img {'));
$artRule = substr($artRule, 0, strpos($artRule, '}'));
ok(strpos($artRule, 'object-fit: contain') !== false,
   'a non-square cover keeps its proportions rather than being cropped');
/* Equal WIDTH now, not equal height — the art no longer lines up with a row
 * of controls, so a uniform column edge reads better. */
ok(strpos($artRule, 'width: 86px') !== false, 'every cover is the same width');
ok(strpos($artRule, 'height: auto') !== false,
   'with height following the image, so tall and wide boxes keep their proportions');
ok(strpos($css, '.tpl-schematic .sc-art::after') !== false, 'with a lead line out to the strip edge');

db_run("UPDATE games SET thumbnail = 'thumbnails/x.jpg' WHERE id = $gameA");
$withArt = tg_get(0, 'index.php', ['day' => 1]);
ok(substr_count($withArt, 'sc-art') === 1, 'exactly one art column for the one game with art');
ok(strpos($withArt, 'thumbnails/x.jpg') !== false, 'pointing at the right file');
db_run("UPDATE games SET thumbnail = NULL WHERE id = $gameA");
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'sc-art') === false,
   'and none at all when the game has no art');

section('the capacity readout heads the roster row');
/* Promoted out of the data cells to sit at the head of the seats it describes,
 * carrying its own fill bar. */
ok(strpos($gameSrc, 'sc-roster') !== false, 'the roster is its own row');
ok(strpos($gameSrc, 'sc-count') !== false, 'led by a capacity readout');
ok(preg_match('/\.tpl-schematic \.sc-roster \{[^}]*display: flex/s', $css) === 1,
   'readout, seats and CTA sit on one line');
ok(preg_match('/\.tpl-schematic \.sc-roster \.sc-signup/', $css) === 1,
   'the signup button moved into that row');
/* The fill bar reuses the poll gauge's treatment, so "how full is this" reads
 * the same way in both places. */
$cbar = substr($css, strpos($css, '.tpl-schematic .sc-count-bar {'));
$cbar = substr($cbar, 0, strpos($cbar, '}'));
ok(strpos($cbar, 'position: absolute') !== false && strpos($cbar, 'bottom: 0') !== false,
   'its fill bar runs along the readout\'s bottom edge');

/* The bar is data: it must track the real ratio. */
db_run("DELETE FROM players WHERE game_id = $gameA");
db_run("UPDATE games SET max_players = 5 WHERE id = $gameA");
foreach (['A', 'B'] as $n) {
    db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameA,'$n',0)");
}
$partly = tg_get(0, 'index.php', ['day' => 1]);
ok(preg_match('/sc-count-bar[^>]*>\s*<span style="width: 40%/', $partly) === 1,
   'two of five seats reads 40%');
ok(strpos($partly, 'sc-count-full') === false, 'and is not flagged as full');
ok(strpos($partly, 'sc-warn') === false, 'with no warning');

section('the roster reads as a flow: count, seats, action');
/* Three boxes in a row read as unrelated. The seats band is cut as a chevron —
 * notched where the count feeds in, pointed where it feeds the button — so the
 * row reads as one movement instead. */
$seats = substr($css, strpos($css, '.tpl-schematic .sc-seats {'));
$seats = substr($seats, 0, strpos($seats, '}'));
ok(strpos($seats, 'var(--paper-3)') !== false, 'on a darker ground, separating it from the card');
/* Small triangles attached to their own boxes, NOT a chevron cut through the
 * band. The first version failed twice over: a clip-path chevron makes the
 * diagonals as tall as the band, and a border traces the element's box rather
 * than its clip-path, so it drew straight lines across them. */
/* Comments stripped: the note explaining WHY says the words "clip-path" and
 * "border", which a naive search reads as the properties still being set. */
$seatDecls = preg_replace('!/\*.*?\*/!s', '', $seats);
ok(strpos($seatDecls, 'clip-path') === false, 'the band is not clipped into a chevron');
ok(strpos($seatDecls, 'border-top') === false, 'and carries no border, which could not follow a diagonal anyway');
ok(strpos($css, '.tpl-schematic .sc-count::after') !== false,
   'the left arrow belongs to the readout, attached to its edge');
ok(strpos($css, '.tpl-schematic .sc-seats::after') !== false, 'and the right one to the band');
/* Two stacked shapes, because a CSS triangle IS a border and so cannot take
 * one: ::before is a pixel larger in the rule colour, ::after sits on top in
 * the fill colour, and the sliver of ::before showing along each slant is the
 * outline that carries the box's own 1px rule around the point. */
/* Both pseudo-elements share a first block for the common geometry, so a
 * plain strpos for '.sc-count::after {' finds THAT shared selector rather than
 * the standalone rule. Matching on the last occurrence gets the real one. */
$sliceLast = function ($needle) use ($css) {
    $i = strrpos($css, $needle);
    if ($i === false) return '';
    $chunk = substr($css, $i);
    return substr($chunk, 0, strpos($chunk, '}'));
};
$arrowOut = $sliceLast('.tpl-schematic .sc-count::before {');
$arrowIn  = $sliceLast('.tpl-schematic .sc-count::after {');
ok(strpos($arrowOut, 'border-width: 10px') !== false, 'the outline shape is 10px');
ok(strpos($arrowIn, 'border-width: 9px') !== false,
   'the fill is 9px - small, not the full height of the row');
ok(strpos($arrowOut, 'var(--rule)') !== false, 'the outline takes the box own rule colour');
ok(strpos($arrowIn, 'var(--paper-2)') !== false,
   'and the fill the readout colour, so that box appears to point');
/* Without the 1px pull the outline reads as a straight rule with a triangle
 * stuck on, rather than one continuous shape. */
ok(strpos($arrowIn, 'margin-left: -1px') !== false,
   'the fill covers the box own right border, so the outline is continuous');

/* The button must sit next to the seats, not be shoved to the far edge. */
ok(preg_match('/\.sc-roster \.sc-seats \{[^}]*flex: 0 1 auto/s', $css) === 1,
   'the band does not grow, so it cannot push the button away from what it acts on');
ok(strpos($seats, 'padding: 0.45rem 0.75rem') !== false,
   'and the band carries real padding around its chips');
ok(preg_match('/\.sc-roster \.sc-signup \{[^}]*margin-left: calc\(9px/s', $css) === 1,
   'and the button sits just past it, clearing the band\'s arrow');

/* Readout fixed and square; the chips are free to be shorter. */
$cnt = substr($css, strpos($css, '.tpl-schematic .sc-count {'));
$cnt = substr($cnt, 0, strpos($cnt, '}'));
ok(strpos($cnt, 'width: 58px') !== false && strpos($cnt, 'height: 56px') !== false,
   'the readout is a fixed, squarish anchor for the row');
ok(strpos($cnt, 'padding: 0.9rem') !== false,
   'with head room, so the warning icon stops landing on the label');
ok(preg_match('/\.tpl-schematic \.sc-roster \{[^}]*align-items: center/s', $css) === 1,
   'and the row centres rather than stretching, so the seat chips stay shorter than it');

/* Stacked, a chevron would point down the page at nothing. */
$scMq3 = substr($css, strpos($css, '@media (max-width: 700px)'));
ok(strpos($scMq3, '.tpl-schematic .sc-seats::after') !== false,
   'on mobile the arrows go — stacked, they would point sideways at nothing');

section('at capacity the readout warns, because the button changes meaning');
foreach (['C', 'D', 'E'] as $n) {
    db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameA,'$n',0)");
}
$full = tg_get(0, 'index.php', ['day' => 1]);
ok(preg_match('/sc-count-bar[^>]*>\s*<span style="width: 100%/', $full) === 1, 'five of five reads 100%');
ok(strpos($full, 'sc-count-full') !== false, 'the readout is flagged full');
ok(strpos($full, 'sc-warn') !== false, 'and shows a warning');
/* That is the point of the warning: the CTA is now a different action. */
ok(strpos($full, t('signup_reserve')) !== false,
   'because the button now offers the reserve list, not a seat');
ok(strpos($css, '.tpl-schematic .sc-count-full .sc-count-bar > span') !== false,
   'the bar changes colour too, so it is not carried by the icon alone');
/* The figure above already states the count — the bar must not repeat it to
 * a screen reader. */
ok(strpos($gameSrc, 'sc-count-bar" aria-hidden="true"') !== false,
   'the bar is hidden from assistive tech, which reads the figure instead');
db_run("DELETE FROM players WHERE game_id = $gameA");

section('a full set of poll controls wraps on mobile');
/* A logged-in admin sees four (delete / edit / end / add). .sc-actions is a
 * nowrap inline-flex that will not shrink, so they ran off the side of the
 * card on a phone. */
$scMq2 = substr($css, strpos($css, '@media (max-width: 700px)'));
$actMq = substr($scMq2, strpos($scMq2, '.tpl-schematic .sc-actions {'));
$actMq = substr($actMq, 0, strpos($actMq, '}'));
ok(strpos($actMq, 'flex-wrap: wrap') !== false, 'they may wrap onto a second row');
ok(strpos($actMq, 'flex: 1 1 100%') !== false, 'on their own full-width line');
/* Desktop keeps them inline on the head row. */
ok(preg_match('/\.tpl-schematic \.sc-actions \{ display: inline-flex[^}]*flex: 0 0 auto/', $css) === 1,
   'while the desktop rule still keeps them inline beside the title');

section('the archived state still works');
db_run("UPDATE games SET is_archived = 1 WHERE id = $gameA");
$arch = tg_get($adminId, 'index.php', ['day' => 1]);
ok(strpos($arch, 'game-archived') !== false, 'an archived game renders its faded state');
ok(strpos($arch, 'bring_back.php') !== false, 'with the bring-back button');
db_run("UPDATE games SET is_archived = 0 WHERE id = $gameA");

section('the timeline poll block overrides light\'s near-white');
$pollRule = substr($css, strpos($css, '.tpl-schematic .tl-game.tl-poll {'));
$pollRule = substr($pollRule, 0, strpos($pollRule, '}'));
ok(strpos($pollRule, '#eef3fc') === false, "light's near-white is not carried over");
ok(strpos($pollRule, 'dashed') !== false, 'and it keeps the dashed edge meaning "not yet decided"');

section('the quality floor');
ok(strpos($css, 'focus-visible') !== false, 'keyboard focus is styled');
ok(preg_match('/focus-visible[^{]*\{[^}]*outline:/s', $css) === 1, 'with a real outline');
ok(strpos($css, '.tpl-schematic select option {') !== false, 'the open dropdown is readable');
ok(strpos($css, '@media (max-width: 700px)') !== false, 'and it adapts on narrow screens');
$mq = substr($css, strpos($css, '@media (max-width: 700px)'));
ok(strpos($mq, 'flex-direction: column') !== false,
   'the strip stacks on mobile — the side tab would squeeze the body to nothing');
ok(strpos($css, '.tpl-schematic .weight-1') === false,
   'the weight colour scale is left alone — it encodes data shared across themes');
ok(count(glob(TG_APP_ROOT . '/templates/schematic/*.php')) === 2,
   'exactly two templates are forked, both deliberately');

section('the timeline band matches its strip, and the key cycles');
/* LAST in the file on purpose: it rebuilds the tables from scratch to test
 * cycling past five, which orphans the fixtures the earlier sections use.
 *
 * The channel comes from the table NUMBER, which is the one value BOTH the
 * card and the timeline can derive — so they agree by construction rather than
 * by coincidence. (It used to be table_id on the cards, which the timeline has
 * no access to at all.) */
db_run("DELETE FROM games");
db_run("DELETE FROM game_tables");
for ($n = 1; $n <= 7; $n++) {
    db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,$n)");
    $tb = (int)db()->lastInsertId();
    db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
            VALUES ($tb,$eventId,$dayId,'G$n',4,'12:00',90,0,2.5)");
}
$seven = tg_get(0, 'index.php', ['day' => 1]);
preg_match_all('/game-card sc-strip sc-chan-(\d)/', $seven, $cardCh);
preg_match_all('/tl-game tl-chan-(\d)/', $seven, $tlCh);
ok(count($cardCh[1]) === 7, 'seven tables render seven strips');
ok(count($tlCh[1]) === 7, 'and seven timeline blocks');
ok(implode(',', $cardCh[1]) === implode(',', $tlCh[1]),
   'every timeline band matches its strip (' . implode(',', $cardCh[1]) . ')');

/* Five colours for unbounded tables: the key CYCLES rather than flattening. */
ok($cardCh[1][5] === $cardCh[1][0], 'table 6 reuses table 1\'s colour — the key cycles');
ok(count(array_unique(array_slice($cardCh[1], 0, 5))) === 5,
   'and the first five are all different, so adjacent tables never collide');

/* Why not nth-child, which is the obvious idea. */
ok(strpos($css, 'nth-child') === false || strpos($css, '.tl-lane:nth-child') === false,
   'the timeline is not keyed by nth-child');
$tlSrc = file_get_contents(TG_APP_ROOT . '/templates/light/timeline.php');
ok(substr_count($tlSrc, 'tl-chan-') === 2,
   'both block types carry the channel class instead (games and polls)');
ok(strpos($tlSrc, "\$tbl['number']") !== false,
   'derived from the table number, the same source the card uses');

/* The render var is additive and inert elsewhere. */
$feSrc = file_get_contents(TG_APP_ROOT . '/templates/light/front_event.php');
/* Games now go through game_item.php (shared with the deleted-games group),
 * which hands the number on to the card. */
$giSrc = file_get_contents(TG_APP_ROOT . '/templates/light/game_item.php');
// [^;]* — to the end of the statement (the arrays hold $item['data'], so not [^\]]).
ok(preg_match("/tpl_render\('poll_card', [^;]*'table_no'/", $feSrc) === 1
   && preg_match_all("/tpl_render\('game_item', [^;]*'table_no'/", $feSrc) === 2
   && preg_match("/tpl_render\('game_card', [^;]*'table_no' => \(int\)\\\$table_no/", $giSrc) === 1,
   'front_event passes table_no to both card types (games via game_item, in tables and in the deleted group)');
ok(strpos($gameSrc, "\$table_no ?? ") !== false,
   'and the card falls back to the row id if the var is ever absent');

section('the comment toggle reads as a count, not an invitation');
/* It used to say "Add a comment (2)", which reads as an action even when the
 * point is that two comments are already there. The label is now the noun and
 * the count sits with it. */
db_run("DELETE FROM comments");
db_run("UPDATE games SET is_archived = 0");
tg_set_opt('allow_discussions', '1');
tg_set_opt('default_template', 'schematic');
$plain = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($plain, t('comments_toggle')) !== false, 'the toggle carries the plural label');
ok(strpos($plain, t('comment_add')) === false,
   'and no longer the "add a comment" wording');

/* The extra class only when there is something to show, so CSS can flag it. */
preg_match_all('/<summary class="([^"]*)">/', $plain, $sm);
ok(count($sm[1]) > 0, 'the toggles render');
$withNone = array_filter($sm[1], function ($c) { return strpos($c, 'has-comments') !== false; });
ok(count($withNone) === 0, 'with no comments, none carries has-comments');

$firstGame = (int)db_val("SELECT id FROM games ORDER BY id LIMIT 1");
db_run("INSERT INTO comments (game_id,name,comment) VALUES ($firstGame,'Ola','one')");
db_run("INSERT INTO comments (game_id,name,comment) VALUES ($firstGame,'Kuba','two')");
$withSome = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($withSome, 'class="sc-comments has-comments"') !== false,
   'once a game has comments its toggle gains has-comments');
ok(preg_match('/has-comments">' . preg_quote(t('comments_toggle'), '/') . ' \(2\)</', $withSome) === 1,
   'and shows the real count beside the label');

/* Both card types, not just games. */
$pollSrc2 = file_get_contents(TG_APP_ROOT . '/templates/schematic/poll_card.php');
ok(strpos($pollSrc2, 'has-comments') !== false, 'the poll card carries the same treatment');

section('the class is actually wired to something visible');
/* A hook nothing uses is just markup: the theme gives it a glyph and an accent
 * border, which is the point of flagging it. */
ok(strpos($css, '.has-comments::before') !== false, 'a marker is prepended when there are comments');
ok(strpos($css, 'summary.has-comments { border-color') !== false,
   'plus a colour change, so the cue does not rest on a glyph alone');

/* The glyph takes the card's own channel colour, so the marker belongs to its
 * card rather than floating free of the key. */
ok(strpos($css, '.has-comments::before { content: "\\1F5E9  "; color: var(--chan); }') !== false,
   'the glyph is tinted to the card colour');
/* But NOT on hover: the summary inverts to a dark ground there, and three of
 * the five channels fall under 3:1 against it (purple 2.21, blue 2.26,
 * magenta 2.53). Reverting to the inherited colour keeps it legible. */
ok(strpos($css, 'summary.has-comments:hover::before { color: inherit; }') !== false,
   'and reverts on hover, where three channels would be too dark to read');
$lum = function ($hex) {
    $c = array_map(function ($v) {
        $v /= 255;
        return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
    }, [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))]);
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$ratio = function ($a, $b) use ($lum) {
    $l1 = $lum($a); $l2 = $lum($b);
    if ($l1 < $l2) { $t = $l1; $l1 = $l2; $l2 = $t; }
    return ($l1 + 0.05) / ($l2 + 0.05);
};
/* Every channel must clear 3:1 in the REST state, which is where the glyph is
 * actually tinted. */
$weak = [];
foreach (['#c2562a', '#2f7f7a', '#6a4b8c', '#2b5c96', '#b03060'] as $chan) {
    if ($ratio($chan, '#ded8c8') < 3) $weak[] = $chan;
}
ok(count($weak) === 0,
   'every channel clears 3:1 against the toggle at rest (' . implode(' ', $weak) . ')');

tg_result();
