<?php
/* The steampunk theme. Same shape as the elvish and space suites:
 *
 *   1. The theme — discovery, scoping, assets, and the quality floor.
 *   2. THE GAUGE — its needle angle is computed data, so it gets tested like
 *      data rather than eyeballed like styling.
 *   3. THE FORK, pinned to light's card. This is the fourth theme to override
 *      game_card.php and the reason the pinning exists: classic forked the
 *      same file and its comment form silently lost the anti-bot field, which
 *      broke commenting on that theme outright until it was caught.
 */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/verify.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Boiler',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
tg_set_opt('allow_discussions', '1');
tg_set_opt('allow_messaging', '1');
tg_set_opt('default_template', 'steampunk');

$css     = file_get_contents(TG_APP_ROOT . '/templates/steampunk/css/style.css');
$cardSrc = file_get_contents(TG_APP_ROOT . '/templates/steampunk/game_card.php');

section('the theme is discovered and applied');
ok(in_array('steampunk', explode(',', tg_eval('echo implode(",", tpl_available());')), true),
   'the directory glob registers it');
$page = tg_get(0, 'index.php', ['day' => 1]);
/* Not an exact-string match: the body also carries the home_layout class
 * (layout-tables-first / layout-timeline-first) after the theme class, so
 * checking for a closing quote right after the theme name would break the
 * moment that feature shipped. A word-boundary regex survives either. */
ok(preg_match('/class="tpl-steampunk\b/', $page) === 1, 'the body carries the theme class');
ok(strpos($page, 'templates/steampunk/css/style.css') !== false, 'and links its own stylesheet');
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
    if (strpos($sel, 'tpl-steampunk') === false) $leaks[] = $sel;
}
ok(count($leaks) === 0, 'no unscoped rules (stray: ' . implode(' | ', array_slice($leaks, 0, 3)) . ')');
/* css-tree reads a bad hex as a bare identifier rather than an error, so this
 * needs its own check — it caught a real typo in the space theme. */
ok(preg_match('/#[0-9a-fA-F]*[g-zG-Z]/', $css) === 0, 'every # literal is a valid hex colour');

section('the SVG assets ship and are real vectors');
foreach (['gauge', 'plate', 'cog'] as $asset) {
    $p = TG_APP_ROOT . '/templates/steampunk/img/' . $asset . '.svg';
    ok(is_file($p), "img/$asset.svg exists");
    ok(@simplexml_load_file($p) !== false, "img/$asset.svg parses as XML");
    ok(strpos($css, "../img/$asset.svg") !== false, 'and the stylesheet references it');
}
ok(strpos($css, 'fonts.googleapis') === false && strpos($css, '@font-face') === false,
   'no third-party web font is fetched');
$plate = file_get_contents(TG_APP_ROOT . '/templates/steampunk/img/plate.svg');
ok(substr_count($plate, '<use') === 4,
   'the riveted plate draws ONE corner and mirrors it, so the rivets cannot fall out of alignment');

section('SIGNATURE: the pressure gauge reads live data');
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($tableId,$eventId,$dayId,'Tzolkin',4,'16:00',120,0,3.5)");
$gameId = (int)db()->lastInsertId();

/* The dial in gauge.svg sweeps 180 degrees, lower-left to lower-right, so an
 * empty game reads -90 and a full one +90. A gauge that always showed the same
 * angle would be a picture of an instrument, not an instrument. */
$needleAt = function ($crew) use ($gameId) {
    db_run("DELETE FROM players WHERE game_id = $gameId");
    for ($i = 0; $i < $crew; $i++) {
        db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'P$i',0)");
    }
    $h = tg_get(0, 'index.php', ['day' => 1]);
    return preg_match('/sk-needle" style="transform: rotate\((-?\d+)deg\)/', $h, $m) ? (int)$m[1] : null;
};
ok($needleAt(0) === -90, 'an empty game reads at the bottom of the scale');
ok($needleAt(2) === 0,   'a half-full game reads at the top of the sweep');
ok($needleAt(4) === 90,  'a full game reads at the far end');
ok($needleAt(1) === -45, 'and it is proportional in between, not just three states');

/* Reserves hold no seat, so they must not move the needle. */
db_run("DELETE FROM players WHERE game_id = $gameId");
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'A',0)");
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'R',1)");
$h = tg_get(0, 'index.php', ['day' => 1]);
preg_match('/sk-needle" style="transform: rotate\((-?\d+)deg\)/', $h, $m);
ok((int)$m[1] === -45, 'a standby player does not move the needle — they hold no seat');
ok(preg_match('/sk-gauge-read">1\/4</', $h) === 1, 'and the printed reading agrees with the needle');

/* The needle must pivot at its hub. transform-origin defaulting to centre is
 * the classic way this effect goes wrong — it spins instead of sweeping. */
$needleRule = substr($css, strpos($css, '.tpl-steampunk .sk-needle {'));
$needleRule = substr($needleRule, 0, strpos($needleRule, '}'));
ok(strpos($needleRule, 'transform-origin: 50% 100%') !== false,
   'the needle pivots at its hub, so it sweeps rather than spinning about its middle');

section('LAYOUT is classic\'s, re-used rather than reinvented');
ok(strpos($cardSrc, 'gc-info') !== false && strpos($cardSrc, 'gc-players') !== false,
   'the card keeps classic\'s two-panel split');
ok(preg_match('/\.tpl-steampunk \.gc-info \{[^}]*width: 235px/s', $css) === 1, 'same 235px instrument column');
ok(preg_match('/\.tpl-steampunk \.gc-players \{[^}]*margin-left: -0\.6rem/s', $css) === 1,
   'and the players plate still overlaps it by the same amount');
ok(preg_match('/\.tpl-steampunk \.game-list > article \{ width: 550px/', $css) === 1,
   'with classic\'s 550px card width');
ok(strpos($css, '@media (max-width: 700px)') !== false && strpos($css, '@media (min-width: 701px)') !== false,
   'and classic\'s own breakpoints, so the footprint really is the same');

section('empty berths are stated, not implied');
db_run("DELETE FROM players WHERE game_id = $gameId");
db_run("INSERT INTO players (game_id,name,is_reserve) VALUES ($gameId,'Solo',0)");
$berths = tg_get(0, 'index.php', ['day' => 1]);
ok(substr_count($berths, 'sk-berth-free') >= 1, 'free berths render as their own rows');
ok(substr_count($berths, 'sk-rivet') >= 2, 'and every berth carries a rivet, filled or not');

section('THE FORK: pinned to light\'s card so it cannot silently drift');
db_run("INSERT INTO players (game_id,name,email,is_reserve) VALUES ($gameId,'Ada','ada@t.pl',0)");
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
/* The exact loss that shipped in classic: a forked comment form keeping its
 * CSRF field but losing the anti-bot one, so every comment was rejected. */
ok(strpos($asAdmin, 'name="csrf"') !== false, 'the comment form keeps its CSRF field');
ok(strpos($asAdmin, 'name="af_ts"') !== false, 'and its anti-bot timestamp — the field classic lost');
ok(strpos($asAdmin, 'name="website"') !== false, 'and the honeypot');

$lightSrc = file_get_contents(TG_APP_ROOT . '/templates/light/game_card.php');
foreach (['weight-', 'rules-', 'p-signedby', 'game-archived'] as $cls) {
    ok(strpos($cardSrc, $cls) !== false && strpos($lightSrc, $cls) !== false,
       "'$cls' is carried by both the fork and light's card");
}

section('the archived state still works');
db_run("UPDATE games SET is_archived = 1 WHERE id = $gameId");
$arch = tg_get($adminId, 'index.php', ['day' => 1]);
ok(strpos($arch, 'game-archived') !== false, 'an archived game renders its decommissioned state');
ok(strpos($arch, 'bring_back.php') !== false, 'with the bring-back button');
ok(strpos($arch, 'sk-gauge') === false, 'and no gauge — a decommissioned rig carries no pressure');
db_run("UPDATE games SET is_archived = 0 WHERE id = $gameId");

section('the timeline poll block overrides light\'s near-white');
$pollRule = substr($css, strpos($css, '.tpl-steampunk .tl-game.tl-poll {'));
$pollRule = substr($pollRule, 0, strpos($pollRule, '}'));
ok(strpos($pollRule, '#eef3fc') === false, "light's near-white is not carried over");
ok(strpos($pollRule, 'dashed') !== false, 'and it keeps the dashed edge meaning "not yet decided"');

section('the quality floor');
ok(strpos($css, 'focus-visible') !== false, 'keyboard focus is styled');
ok(preg_match('/focus-visible[^{]*\{[^}]*outline:/s', $css) === 1, 'with a real outline');
ok(strpos($css, '.tpl-steampunk .weight-1') === false && strpos($css, '.tpl-steampunk .weight-5') === false,
   'the weight colour scale is left alone — it encodes data shared across themes');
ok(count(glob(TG_APP_ROOT . '/templates/steampunk/*.php')) === 1, 'and only ONE template is forked');

section('the ground: grain, and gears bolted to opposite corners');
$bodyRule = substr($css, strpos($css, 'body.tpl-steampunk {'));
$bodyRule = substr($bodyRule, 0, strpos($bodyRule, "\n}"));
ok(strpos($bodyRule, '../img/grain.svg') !== false, 'a grain layer is painted');
$grain = file_get_contents(TG_APP_ROOT . '/templates/steampunk/img/grain.svg');
ok(strpos($grain, 'stitchTiles="stitch"') !== false,
   'and its turbulence stitches, so the noise tiles without a visible seam every 180px');
ok(strpos($grain, 'type="saturate" values="0"') !== false,
   'desaturated, so it reads as grit in the finish rather than coloured speckle');
ok(strpos($bodyRule, '-320px -320px') !== false && strpos($bodyRule, 'calc(100% + 210px) calc(100% + 210px)') !== false,
   'the two cogs sit half off opposite corners');

/* A background shorthand list that is SHORTER than the image list silently
 * repeats from the start rather than erroring — an easy way to lose a layer
 * without noticing. All five lists must be the same length. */
$topLevel = function ($s) {
    $d = 0; $n = 1;
    for ($i = 0, $len = strlen($s); $i < $len; $i++) {
        $ch = $s[$i];
        if ($ch === '(') $d++;
        elseif ($ch === ')') $d--;
        elseif ($ch === ',' && $d === 0) $n++;
    }
    return $n;
};
$counts = [];
foreach (['background-image', 'background-repeat', 'background-size',
          'background-position', 'background-attachment'] as $prop) {
    preg_match('/\s' . preg_quote($prop, '/') . ':(.*?);/s', $bodyRule, $v);
    $counts[$prop] = $topLevel(trim($v[1]));
}
ok(count(array_unique($counts)) === 1,
   'every background list has the same layer count (' . implode('/', $counts) . ')');
ok(reset($counts) === 4, 'four layers: grain, two cogs, and the wash');

section('the poll bar is a sight-glass, not a progress bar');
$tube = substr($css, strpos($css, '.tpl-steampunk .poll-opt-bar {'));
$tube = substr($tube, 0, strpos($tube, '}'));
ok(preg_match('/height: 14px/', $tube) === 1, 'the tube is tall enough to read as a vessel, not a rule');
/* Deliberately NOT a pill: a fully rounded bar reads as a lozenge, and the
 * collars need a squared body to clamp onto. */
ok(strpos($tube, 'border-radius: 999px') === false, 'it is not fully rounded');
ok(preg_match('/border-radius: 3px/', $tube) === 1, 'just lightly eased, so the collars have something to grip');
ok(strpos($tube, 'inset') !== false, 'an inner shadow for the glass');

/* Both collars live in ::after on purpose. ::before paints BENEATH the reagent
 * span, so a left collar there would vanish under the fluid the moment the
 * tube started filling. */
$collars = substr($css, strpos($css, '.tpl-steampunk .poll-opt-bar::after {'));
$collars = substr($collars, 0, strpos($collars, '}'));
ok(substr_count($collars, 'linear-gradient') === 2, 'two brass collars, one at each end');
ok(strpos($collars, 'left center') !== false && strpos($collars, 'right center') !== false,
   'pinned to opposite ends of the tube');
ok(strpos($css, '.tpl-steampunk .poll-opt-bar::before') === false,
   'and neither is in ::before, which would paint under the fluid and disappear');

$fluid = substr($css, strpos($css, '.tpl-steampunk .poll-opt-bar > span {'));
$fluid = substr($fluid, 0, strpos($fluid, '}'));
/* Five stops, dark at both rims and brightest above the middle — that is how a
 * cylinder of lit fluid reads. A two-stop fade looks like a painted bar, which
 * is what this was before. */
ok(substr_count($fluid, '%,') >= 3, 'the reagent is shaded like a cylinder, not a flat two-stop fade');
ok(strpos($fluid, 'var(--vial-core)') !== false, 'with a lit core where the light passes through');
ok(preg_match('/box-shadow:\s*0 0 \d+px/', $fluid) === 1, 'glowing onto the glass around it');
ok(strpos($fluid, 'inset 0 0') !== false, 'and lit from within, not merely coloured');

/* The taller tube needs room, or the base rule pins it over the option's text. */
$opt = substr($css, strpos($css, '.tpl-steampunk .poll-option {'));
$opt = substr($opt, 0, strpos($opt, '}'));
ok(strpos($opt, 'padding-bottom') !== false,
   'the option makes room at its foot so the tube does not sit on the text');

/* A full option must be tellable from a nearly-full one at a glance. */
$fullRule = substr($css, strpos($css, '.tpl-steampunk .poll-opt-bar.is-full > span {'));
$fullRule = substr($fullRule, 0, strpos($fullRule, '}'));
ok(strpos($fullRule, 'var(--glow)') !== false,
   'past the threshold the reagent runs hot orange, not merely brighter green');

section('the palette has no cool tone left in it');
/* --verdigris was the one blue-green in an otherwise warm theme and read as
 * foreign. It is gone, split by MEANING into two warm tones rather than
 * find-and-replaced: the vial green for the reagent and the rules line, the
 * orange for anything pending or at capacity. */
ok(strpos($css, 'verdigris') === false, 'the old cool tone is gone entirely');
ok(strpos($css, '#3f8378') === false, 'including its literal, anywhere');
ok(strpos($css, '--vial:') !== false && strpos($css, '--glow:') !== false,
   'replaced by the two tones that took over its jobs');
/* The rules line and the reagent share one green on purpose — that is the
 * connection the whole change was for. But only for the GOOD tone: see the
 * section below on why a flat colour here was a bug. */
ok(strpos($css, '.tpl-steampunk .gc-rules.rules-good { color: var(--vial); }') !== false,
   'a fully-explained game uses the same green as the reagent in the tube');
/* Pending states all took the orange, so "not yet decided" is one colour. */
foreach (['.tpl-steampunk .poll-tag {' => 'the poll tag',
          '.tpl-steampunk .tl-game.tl-poll {' => 'the timeline poll block'] as $sel => $label) {
    $r = substr($css, strpos($css, $sel));
    $r = substr($r, 0, strpos($r, '}'));
    ok(strpos($r, 'var(--glow)') !== false, "$label uses the orange");
}

section('rules stay TONE-CODED: green / amber / red, not one flat colour');
/* A real bug this caught: `.tpl-steampunk .gc-rules { color: ... }` has
 * specificity (0,2,0) and outranks the base `.rules-bad` (0,1,0), so setting a
 * flat colour there painted EVERY state green — including "rules not
 * explained", which must read as a warning. The fix is the classic theme's
 * shape: set the background once, let each tone carry its own colour. */
$flatRule = substr($css, strpos($css, '.tpl-steampunk .gc-rules {'));
$flatRule = substr($flatRule, 0, strpos($flatRule, '}'));
ok(strpos($flatRule, 'color:') === false,
   'the base .gc-rules rule sets NO colour, so it cannot outrank the tone classes');

/* All three tones, on both card types — the poll card uses .game-rules rather
 * than .gc-rules, so it needs its own set or it falls through to the base
 * theme's different green. */
/* Whitespace-normalised, because the stylesheet aligns these declarations with
 * extra spaces and the two card types use different selector shapes
 * (.gc-rules.rules-x vs .poll-card .rules-x). */
$flat = preg_replace('/\s+/', ' ', $css);
foreach ([['.gc-rules.rules-', 'the game card'],
          ['.poll-card .rules-', 'the poll card']] as $pair) {
    list($sel, $label) = $pair;
    foreach (['good' => '--vial', 'mid' => '--glow', 'bad' => '--ember-lit'] as $tone => $varName) {
        $want = '.tpl-steampunk ' . $sel . $tone . ' { color: var(' . $varName . '); }';
        ok(strpos($flat, $want) !== false, "$label: rules-$tone uses $varName");
    }
}
/* The specific regression: not-explained must be the warning colour, never the
 * same as fully-explained. Three places carry the bad tone — the two cards'
 * rules lines plus the per-player "knows the rules" tag, which had the same
 * flat-colour bug. */
ok(substr_count($flat, 'rules-bad { color: var(--ember-lit); }') === 3,
   'both cards AND the player knows-tag render "rules not explained" as a warning');
ok(strpos($flat, 'rules-bad { color: var(--vial); }') === false,
   'and none of them renders it in the good-state green');
/* The player "knows the rules" tag had the same flat-colour bug. */
$knows = substr($css, strpos($css, '.tpl-steampunk .gc-knows {'));
$knows = substr($knows, 0, strpos($knows, '}'));
ok(strpos($knows, 'color:') === false, 'the knows-the-rules tag is tone-coded too, not flat');

section('the cogs are drawn as machined gears, not as decoration');
/* Board-game people skew engineer, and square teeth are the tell that a gear
 * was drawn rather than engineered. Real involute teeth are WIDER AT THE ROOT
 * than at the tip with curved flanks — so the outline is generated from that
 * geometry rather than eyeballed. */
$cog = file_get_contents(TG_APP_ROOT . '/templates/steampunk/img/cog.svg');
preg_match('/<path d="(M [^"]+)"/', $cog, $cm);
ok(!empty($cm[1]), 'the gear body is a single generated outline');
$teethPath = $cm[1];
ok(substr_count($teethPath, 'Q ') >= 40,
   'its flanks are quadratic curves, not straight square-tooth edges (' . substr_count($teethPath, 'Q ') . ' curves)');
ok(substr_count($teethPath, 'A ') >= 40,
   'and the crowns and roots follow arcs, so teeth are rounded not flat-topped');

/* The taper is the actual geometric claim: measure the first tooth's half-width
 * at the root against the same at the tip. Root must be wider. */
preg_match('/M (-?[\d.]+) (-?[\d.]+) Q [^A]+A [\d.]+ [\d.]+ 0 0 1 (-?[\d.]+) (-?[\d.]+)/', $teethPath, $g);
ok(!empty($g), 'the first tooth is parseable');
$rootHalf = abs((float)$g[2]);          // y at the root flank
$tipHalf   = abs((float)$g[4]);          // y at the far side of the tip arc
ok($rootHalf > $tipHalf,
   sprintf('the tooth really is wider at the root than the tip (%.2f vs %.2f)', $rootHalf, $tipHalf));
ok(strpos($cog, 'circle r="14"') !== false && strpos($cog, 'circle r="52"') !== false,
   'with a hub and a rim, so it reads as a machined part rather than a ring of spikes');

section('the poll card spells out the start time instead of showing a clock');
/* The shared poll_card.php gets a clock emoji from the base theme's
 * `.game-time:before`. A flat pictogram sits badly against brass and slab
 * lettering, and this theme's own game card already spells the same fact out
 * as a band, so the poll card is made to match.
 *
 * The word comes from the data-label attribute the shared template already
 * carries, so it stays translated and needs no markup change. */
$clock = substr($css, strpos($css, '.tpl-steampunk .poll-card .game-time::before {'));
$clock = substr($clock, 0, strpos($clock, '}'));
ok(strpos($clock, 'attr(data-label)') !== false,
   'the label is read from the template attribute, so it stays translated');
ok(strpos($clock, 'content:') !== false, 'and replaces the base pseudo-element content');
/* Specificity: .tpl-steampunk .poll-card .game-time::before is (0,3,1) against
 * the base .game-time:before (0,1,1), and the @import puts the base earlier —
 * so this wins on both counts, not by ordering luck alone. */
ok(strpos($css, '.tpl-steampunk .poll-card .game-time::before') !== false,
   'written with both the theme and card classes, so it outranks the base rule');

section('poll buttons match the game card\'s tabs');
/* They were falling through to the generic .btn and looked like a different
 * family of control from the tabs directly above them on a game card. */
$pollBtn = substr($css, strpos($css, '.tpl-steampunk .poll-card .btn-small {'));
$pollBtn = substr($pollBtn, 0, strpos($pollBtn, '}'));
$gcTab = substr($css, strpos($css, '.tpl-steampunk .gc-tab {'));
$gcTab = substr($gcTab, 0, strpos($gcTab, '}'));
foreach (['font-size: 0.62rem', 'text-transform: uppercase', 'padding: 0.2rem 0.5rem',
          'linear-gradient(var(--brass-lit), var(--brass))'] as $prop) {
    ok(strpos($pollBtn, $prop) !== false && strpos($gcTab, $prop) !== false,
       "poll buttons and game tabs share: $prop");
}
ok(preg_match('/\.tpl-steampunk \.poll-actions \{[^}]*padding: 0\.35rem 0\.4rem 0/s', $css) === 1,
   'and the same padding off the top border as .gc-tabs');
/* Hover was the thing most likely to be forgotten. */
ok(strpos($css, '.tpl-steampunk .poll-card .btn-small:hover { filter: brightness(1.08)') !== false,
   'with the same hover as every other gold control');
ok(strpos($css, '.tpl-steampunk .poll-card .btn-danger,') !== false,
   'and delete keeps the ember, like .gc-tab-del');

section('the nameplate is engraved, not another raised button');
/* It read as clickable because it used the same raised brass as the buttons.
 * Everything here is inverted: dark-topped gradient, highlight on the BOTTOM
 * edge, and shadow above the lettering as if cut in. */
$plate = substr($css, strpos($css, '.tpl-steampunk .gc-name {'));
$plate = substr($plate, 0, strpos($plate, '}'));
ok(strpos($plate, 'linear-gradient(var(--brass-lit)') === false,
   'it no longer uses the buttons\' raised brass gradient');
ok(preg_match('/inset 0 2px 4px rgba\(0, 0, 0/', $plate) === 1,
   'a dark inset at the TOP, which is what makes a surface read as concave');
ok(strpos($plate, 'inset 0 -1px 0 rgba(234, 207, 154') !== false,
   'and the light rim moved to the bottom edge');
ok(strpos($css, '.tpl-steampunk .gc-name::before') !== false
   && strpos($css, '.tpl-steampunk .gc-name::after') !== false,
   'with corner screws, the same fitting the crew berths use');

section('the delete button is always the rightmost thing in a berth');
/* .gc-resign carries margin-left:auto, so anything rendered AFTER it lands to
 * its right — which is exactly what "signed up by X" was doing. */
/* Scope to the CREW berth specifically: the reserve berth further down has its
 * own delete link and no "signed up by" line at all. And strip comments first —
 * the explanatory note above this very code mentions .gc-resign by name, which
 * a naive search finds before the real markup and reads the order backwards. */
$cardSrc2 = file_get_contents(TG_APP_ROOT . '/templates/steampunk/game_card.php');
$crewBlock = substr($cardSrc2, strpos($cardSrc2, '$p = $crew[$i] ?? null;'));
$crewBlock = substr($crewBlock, 0, strpos($crewBlock, 'an empty berth'));
$crewBlock = preg_replace('!//[^\n?]*!', '', $crewBlock);   // drop // comments
$posSigned = strpos($crewBlock, 'p-signedby');
$posDelete = strpos($crewBlock, 'gc-resign');
ok($posSigned !== false && $posDelete !== false && $posSigned < $posDelete,
   '"signed up by" is rendered BEFORE the delete link, so delete stays rightmost');

section('the weight indicator bulb');
/* The band kept its brass, so weight was previously invisible on the game card
 * while the poll card showed it. The bulb takes the SHARED weight-N classes so
 * the scale matches every theme rather than inventing a second one. */
ok(strpos($cardSrc2, 'sk-bulb weight-') !== false, 'the band carries a bulb classed by weight bucket');
ok(strpos($cardSrc2, 'aria-hidden="true"') !== false,
   'hidden from screen readers — the number beside it already says this');
$bulb = substr($css, strpos($css, '.tpl-steampunk .sk-bulb {'));
$bulb = substr($bulb, 0, strpos($bulb, '}'));
ok(strpos($bulb, 'border-radius: 50%') !== false, 'it is round');
ok(strpos($bulb, 'currentColor') !== false,
   'and glows in its own colour via currentColor, rather than five repeated shadows');
foreach ([1, 5] as $n) {
    ok(strpos($css, '.tpl-steampunk .sk-bulb.weight-' . $n . ' { color:') !== false,
       "bucket $n drives its own glow colour");
}
/* The scale itself must stay the shared one. */
ok(strpos($css, '.tpl-steampunk .sk-bulb.weight-1 { color: #2e9e5b; }') !== false
   && strpos($css, '.tpl-steampunk .sk-bulb.weight-5 { color: #cf3b2e; }') !== false,
   'green for light games through red for heavy, matching the shared scale');

section('dark themes: the open dropdown is readable');
/* The <select> control was styled dark but its OPEN list is painted by the OS
 * and stayed light-on-light. Styling <option> is the only lever; it works on
 * Windows/Linux and macOS falls back to its own legible list. */
foreach (['dark' => '.tpl-dark', 'elvish' => '.tpl-elvish',
          'space' => '.tpl-space', 'steampunk' => '.tpl-steampunk'] as $theme => $scope) {
    $sheet = file_get_contents(TG_APP_ROOT . '/templates/' . $theme . '/css/style.css');
    ok(strpos($sheet, $scope . ' select option {') !== false,
       "$theme: dropdown rows get a dark background");
    ok(strpos($sheet, $scope . ' select option:hover') !== false,
       "$theme: and a themed highlight for the row under the pointer");
}

section('the dark theme\'s input rule is scoped');
/* It was a bare `input, select, textarea` selector, which applied to every
 * theme rather than just this one. Only the active sheet is ever loaded so it
 * caused no visible bug, but it broke the file's own convention. */
$darkSheet = file_get_contents(TG_APP_ROOT . '/templates/dark/css/style.css');
ok(preg_match('/^input, select, textarea\s*\{/m', $darkSheet) === 0,
   'no unscoped input rule remains');
ok(strpos($darkSheet, '.tpl-dark input, .tpl-dark select, .tpl-dark textarea') !== false,
   'it carries the theme class now');

tg_result();
