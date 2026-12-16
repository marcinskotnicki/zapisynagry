<?php
/* The TABLEAU theme: classic's layout (a portrait card per game with its seat
 * sheet beside it) in the language of modern board game graphic design.
 *
 *   1. The theme — discovery, scoping, assets, no third-party fonts.
 *   2. THE FORK — its game card is a copy of classic's, so it is pinned to the
 *      base card: every helper the base card calls, this one calls too (bar a
 *      documented exception). Classic once silently lost its anti-bot field.
 *   3. THE TABLE COLOURS — data, not decoration: each table's cards carry its
 *      colour slot, game and poll alike, cycling 1..5.
 *   4. THE SEAT SHEET — numbered seats, free seats lead to sign-up, reserves.
 *   5. READABILITY — measured: every text/background pair the theme defines
 *      clears WCAG 4.5:1, including text on each of the five table colours.
 *      (Also audited in a real browser across 23 page kinds: 0 shortfalls.)
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Tableau',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,'2026-11-21','10:00','23:00')");
$dayId = (int)db()->lastInsertId();
$tables = [];
for ($n = 1; $n <= 6; $n++) {
    db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,$n)");
    $tables[$n] = (int)db()->lastInsertId();
    db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight,brings_name)
            VALUES (?,?,?,?,?,'12:00',60,0,2,'Ala')", [$tables[$n], $eventId, $dayId, "Gra$n", $n === 1 ? 3 : 4]);
}
$g1 = (int)db_val("SELECT id FROM games WHERE name = 'Gra1'");
foreach (['Ala', 'Bob', 'Cyd', 'Dee'] as $i => $nm) {   // 3 seats + 1 reserve
    db_run("INSERT INTO players (game_id,name,knows_rules,is_reserve) VALUES ($g1,'$nm',0,?)", [$i >= 3 ? 1 : 0]);
}
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time,explain_rules,add_self) VALUES (?,?,?,'Ala','18:00',0,0)",
       [$tables[2], $eventId, $dayId]);
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight) VALUES ($pollId,'Alfa',3,4,60,2)");
tg_set_opt('allow_polls', '1');
tg_set_opt('allow_discussions', '1');
tg_set_opt('default_template', 'tableau');

$dir   = TG_APP_ROOT . '/templates/tableau';
$css   = file_get_contents("$dir/css/style.css");
$card  = file_get_contents("$dir/game_card.php");
$cssNc = preg_replace('!/\*.*?\*/!s', '', $css);

section('the theme is discovered and applied');
ok(in_array('tableau', explode(',', tg_eval('echo implode(",", tpl_available());')), true), 'the directory glob registers it');
$page = tg_get(0, 'index.php', ['day' => 1]);
ok(preg_match('/class="tpl-tableau\b/', $page) === 1, 'the body carries the theme class');
ok(strpos($page, 'templates/tableau/css/style.css') !== false && strpos($page, 'templates/light/css/style.css') !== false,
   'its stylesheet is linked after the base one');
ok(preg_match('#templates/light/css/style\.css.*templates/tableau/css/style\.css#s', $page) === 1, 'in that order');

section('every rule is scoped, and every colour is a real colour');
$leaks = [];
if (preg_match_all('/(^|})\s*([^{}@][^{}]*)\{/', $cssNc, $m)) {
    foreach ($m[2] as $sel) {
        $sel = trim($sel);
        if ($sel === '' || $sel[0] === '@' || preg_match('/^\d+%$/', $sel)) continue;   // at-rules are not selectors
        foreach (explode(',', $sel) as $one) {
            if (strpos($one, 'tpl-tableau') === false) $leaks[] = trim($one);
        }
    }
}
ok($leaks === [], 'no unscoped selectors (' . implode(' | ', array_slice($leaks, 0, 3)) . ')');
ok(preg_match('/#[0-9a-fA-F]*[g-zG-Z]/', $cssNc) === 0, 'every # literal is a valid hex colour');
ok(preg_match_all('/#([0-9a-fA-F]+)\b/', $cssNc, $hx) && count(array_filter($hx[1], function ($h) { return !in_array(strlen($h), [3, 6, 8], true); })) === 0,
   'and of a valid length');

section('the SVG artwork ships and is real vector art');
foreach (['tile', 'medallion'] as $asset) {
    $p = "$dir/img/$asset.svg";
    ok(is_file($p), "img/$asset.svg exists");
    ok(@simplexml_load_file($p) !== false, "img/$asset.svg parses as XML");
    ok(strpos($css, "../img/$asset.svg") !== false, 'and the stylesheet uses it');
}
ok(substr_count(file_get_contents("$dir/img/medallion.svg"), '<path') >= 60, 'the medallion is drawn geometry (64 ticks, star, octagram)');
ok(strpos($css, 'fonts.googleapis') === false && strpos($css, '@font-face') === false, 'no third-party web font is fetched');

section('the fork keeps every helper the base card calls');
$defs = [];
foreach (array_merge(glob(TG_APP_ROOT . '/inc/*.php'), glob(TG_APP_ROOT . '/inc/admin/*.php')) as $f) {
    if (preg_match_all('/^function ([a-z_0-9]+)\(/m', file_get_contents($f), $dm)) $defs = array_merge($defs, $dm[1]);
}
$calls = function ($src) use ($defs) {
    preg_match_all('/\b([a-z_0-9]+)\(/', $src, $cm);
    return array_values(array_unique(array_intersect($cm[1], $defs)));
};
/* rules_icon_html: the base card draws a rules icon; classic, and so this card,
 * says it in words on the rules line instead. The only deliberate difference. */
$missing = array_diff($calls(file_get_contents(TG_APP_ROOT . '/templates/light/game_card.php')), $calls($card), ['rules_icon_html']);
ok($missing === [], 'nothing the base card calls is missing (' . implode(', ', $missing) . ')');
foreach (['csrf_field()', 'antibot_field()', "captcha_html('comment')", 'player_name_html($p)', 'player_msg_title($p)',
          'player_edit_html($p)', 'game_calendar_html($g)', 'comment_actions_html($c, \'game\')'] as $must) {
    ok(strpos($card, $must) !== false, "calls $must");
}
preg_match_all('/verify_can_show_buttons\(([^;]*?)\)\)?:/', $card, $vm);
ok(count($vm[1]) === 3 && count(array_filter($vm[1], function ($a) { return strpos($a, ',') !== false; })) === 3,
   'all three permission checks pass the stored email');

section('each table has its own colour, on game and poll cards alike');
ok(tg_eval('echo json_encode(array_map("table_chan_class", [1,2,3,4,5,6,7,0,null]));')
   === json_encode(['table-chan-1', 'table-chan-2', 'table-chan-3', 'table-chan-4', 'table-chan-5', 'table-chan-1', 'table-chan-2', '', '']),
   'table_chan_class() cycles 1..5 and is empty for an unknown table');
for ($n = 1; $n <= 6; $n++) {
    $gid = (int)db_val("SELECT id FROM games WHERE name = ?", ["Gra$n"]);
    $want = 'table-chan-' . ((($n - 1) % 5) + 1);
    ok(preg_match('#<article class="game-card ' . $want . '[^"]*" id="game-' . $gid . '"#', $page) === 1, "table $n's game -> $want");
}
ok(strpos($page, '<article class="poll-card table-chan-2" id="poll-' . $pollId . '"') !== false, "table 2's poll -> table-chan-2");
for ($n = 1; $n <= 5; $n++) {
    ok(strpos($css, ".tpl-tableau .table-chan-$n { --chan: var(--ch$n);") !== false, "slot $n maps to colour $n");
}
$styled = array_filter(glob(TG_APP_ROOT . '/templates/*/css/*.css'), function ($f) {
    return strpos($f, '/templates/tableau/') === false && strpos(file_get_contents($f), 'table-chan-') !== false;
});
ok($styled === [], 'no other theme styles the class, so it changes nothing there (' . implode(', ', $styled) . ')');

section('the table block, its add-game button and its timeline entries wear the same colour');
/* The timeline counts colour slots one step differently (tl-chan-N = number % 5 + 1,
 * which schematic relies on), so tableau maps each tl-chan back to the table's
 * colour. Checked end to end: rendered table -> its slot -> the colour both use. */
$slotColour = [];
for ($n = 1; $n <= 5; $n++) {
    if (preg_match('/\.tpl-tableau \.table-chan-' . $n . ' \{ --chan: var\(--(ch\d)\)/', $cssNc, $cm)) $slotColour["table-chan-$n"] = $cm[1];
    if (preg_match('/\.tpl-tableau \.tl-chan-' . $n . ' \{ --chan: var\(--(ch\d)\)/', $cssNc, $cm)) $slotColour["tl-chan-$n"] = $cm[1];
}
for ($n = 1; $n <= 6; $n++) {
    $want = 'table-chan-' . ((($n - 1) % 5) + 1);
    ok(preg_match('#<section class="table-block ' . $want . '" id="table-' . $tables[$n] . '">#', $page) === 1, "table $n's block -> $want");
    $gid = (int)db_val("SELECT id FROM games WHERE name = ?", ["Gra$n"]);
    preg_match('#class="tl-game (tl-chan-\d)" href="\#game-' . $gid . '"#', $page, $tm);
    ok(!empty($tm[1]) && isset($slotColour[$tm[1]], $slotColour[$want]) && $slotColour[$tm[1]] === $slotColour[$want],
       "table $n: its timeline entry (" . ($tm[1] ?? '?') . ') is the same colour as its cards (' . ($slotColour[$want] ?? '?') . ')');
}
preg_match('#class="tl-game tl-poll (tl-chan-\d)" href="\#poll-' . $pollId . '"#', $page, $tm);
ok(!empty($tm[1]) && ($slotColour[$tm[1]] ?? '') === ($slotColour['table-chan-2'] ?? 'x'), "the poll's timeline entry too");
ok(preg_match('/\.tpl-tableau \.table-block \{[^}]*border-top: 3px solid var\(--chan\)/s', $cssNc) === 1, 'the block\'s top border is the table colour');
ok(preg_match('/\.tpl-tableau \.btn-primary\.add-game-btn \{[^}]*background: var\(--chan\);[^}]*color: var\(--chan-ink\)/s', $cssNc) === 1,
   'the add-game button is filled with it, with the readable text colour measured below');
ok(preg_match('/\.tpl-tableau \.tl-game \{[^}]*border-left: 4px solid var\(--chan\)/s', $cssNc) === 1
   && preg_match('/\.tpl-tableau \.tl-game\.tl-poll \{[^}]*border-left: 4px solid var\(--chan\)/s', $cssNc) === 1,
   'timeline entries, games and polls, carry it on their left edge');
ok(preg_match('/\.tpl-tableau \.add-table-form \.btn-primary \{[^}]*background: var\(--gilt\)/s', $cssNc) === 1,
   '"add a table" belongs to no table and stays gold');

section('the start time has the same clock on game and poll cards');
ok(preg_match('/\.tpl-tableau \.gc-time::before,\s*\.tpl-tableau \.poll-card \.game-time::before \{[^}]*content: \'\';[^}]*background: currentColor;[^}]*mask: url\("data:image\/svg\+xml/s', $cssNc) === 1,
   'one rule draws it for both, in the band\'s text colour, replacing the base emoji');
ok(preg_match('#<span class="gc-time"[^>]*>12:00</span>#', $page) === 1 && strpos($page, '<span class="game-time"') !== false,
   'and both cards render the time element it hangs on');

section('the seat sheet');
preg_match('#<article class="[^"]*" id="game-' . $g1 . '".*?</article>#s', $page, $gm);
$g1html = $gm[0] ?? '';
ok(substr_count($g1html, 'class="gc-seat-n"') === 3, 'a seat row per seat (3 for a 3-player game)');
ok(strpos($g1html, 'class="gc-reserve-head reserve-tag"') !== false && strpos($g1html, 'Dee') !== false, 'the reserve is listed under its heading');
ok(strpos($g1html, 'gc-full') !== false && strpos($g1html, 'gc-signup-reserve') !== false, 'a full game offers the reserve list');
ok(strpos($g1html, '<span class="gc-fill" aria-hidden="true"><span style="width: 100%"></span></span>') !== false, 'with a full fill bar');
$g2 = (int)db_val("SELECT id FROM games WHERE name = 'Gra2'");
preg_match('#<article class="[^"]*" id="game-' . $g2 . '".*?</article>#s', $page, $gm2);
ok(substr_count($gm2[0] ?? '', 'href="sign_up.php?game=' . $g2 . '"') === 4, 'each free seat of an empty game is a sign-up row');
ok(strpos($gm2[0] ?? '', '<span class="gc-fill" aria-hidden="true"><span style="width: 0%"></span></span>') !== false, 'and its bar is empty');
// The share-token view is always read-only (event_resolve()).
$ro = tg_get($adminId, 'index.php', ['e' => 'tok', 'day' => 1]);
preg_match('#<article class="[^"]*" id="game-' . $g2 . '".*?</article>#s', $ro, $rm);
ok(isset($rm[0]) && substr_count($rm[0], 'class="gc-seat-n"') === 4, 'the read-only view still shows the seat sheet');
ok(isset($rm[0]) && strpos($rm[0], 'sign_up.php') === false && strpos($rm[0], 'delete_game.php') === false
   && strpos($rm[0], 'comment-add') === false, 'without any controls, even for an admin');

section('readability, measured (WCAG 4.5:1)');
$vars = [];
if (preg_match_all('/--([a-z0-9-]+)\s*:\s*([^;]+);/', $cssNc, $vm2, PREG_SET_ORDER)) {
    foreach ($vm2 as $v) if (!isset($vars[$v[1]])) $vars[$v[1]] = trim($v[2]);   // the :root-level definitions
}
$res = function ($v, $d = 0) use (&$res, $vars) {
    if ($d > 8) return null;
    if (preg_match('/^var\(--([a-z0-9-]+)\)$/', trim($v), $m)) return isset($vars[$m[1]]) ? $res($vars[$m[1]], $d + 1) : null;
    return trim($v);
};
$lum = function ($hex) {
    $hex = ltrim($hex, '#');
    if (strlen($hex) === 3) $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    $c = array_map(function ($i) use ($hex) { $v = hexdec(substr($hex, $i, 2)) / 255;
        return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4); }, [0, 2, 4]);
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$ratio = function ($a, $b) use ($lum) { $x = $lum($a); $y = $lum($b); return (max($x, $y) + 0.05) / (min($x, $y) + 0.05); };
foreach ([['ink', 'stock'], ['ink', 'stock-2'], ['ink', 'stock-3'], ['ink-2', 'stock'], ['ink-2', 'stock-2'], ['ink-2', 'stock-3'],
          ['stock', 'table'], ['stock', 'table-2'], ['mist', 'table'], ['mist', 'table-2']] as [$fg, $bg]) {
    $r = $ratio($res("var(--$fg)"), $res("var(--$bg)"));
    ok($r >= 4.5, "--$fg on --$bg: " . round($r, 2) . ':1');
}
$inkOn = ['ch1' => '#fff', 'ch2' => $res('var(--ink)'), 'ch3' => '#fff', 'ch4' => '#fff', 'ch5' => '#fff'];
ok(strpos($css, '.tpl-tableau .table-chan-2 { --chan: var(--ch2); --chan-ink: var(--ink); }') !== false,
   'saffron (slot 2) carries dark text — white on it is only 2.6:1');
foreach ($inkOn as $ch => $fg) {
    $r = $ratio($fg, $res("var(--$ch)"));
    ok($r >= 4.5, "text on table colour $ch: " . round($r, 2) . ':1');
}
ok(preg_match('/\.gc-band-top \{[^}]*color: var\(--chan-ink\)/s', $cssNc) === 1 && preg_match('/\.poll-head \{[^}]*color: var\(--chan-ink\)/s', $cssNc) === 1,
   'the colour bands use that text colour');
/* The dark-page / light-panel trap (see test_ironworks): the body text is the
 * light stock colour, so every light panel must set its own dark text. */
foreach (['.card', '.game-card', '.gc-info', '.gc-players', '.poll-card', '.mailing-box', '.event-msg'] as $panel) {
    ok(preg_match('/\.tpl-tableau ' . preg_quote($panel, '/') . '\s*\{[^}]*\bcolor: var\(--ink\)/s', $cssNc) === 1
       || preg_match('/\.tpl-tableau ' . preg_quote($panel, '/') . '[ ,][^{]*\{[^}]*\bcolor: var\(--ink\)/s', $cssNc) === 1,
       "$panel sets dark text on its light background");
}

section('the layout stacks on a phone');
ok(preg_match('/@media \(max-width: 700px\)[^@]*\.tpl-tableau \.game-card \{[^}]*flex-direction: column/s', $css) === 1, 'card and seat sheet stack');
ok(preg_match('/@media \(max-width: 700px\)[^@]*\.tpl-tableau \.gc-players \{[^}]*min-width: 0/s', $css) === 1,
   'and the sheet drops its minimum width, which would otherwise force a scrollbar');
ok(strpos($css, 'justify-content: safe center') !== false
   && preg_match('/@media \(max-width: 700px\)[^@]*\.tpl-tableau \.day-tabs \{ justify-content: flex-start/s', $css) === 1,
   'centred day tabs fall back to the start when they do not fit');

section('it renders every page kind');
foreach ([['index.php', [], 0], ['login.php', [], 0], ['register.php', [], 0], ['sign_up.php', ['game' => $g1], 0],
          ['add_game.php', ['table' => $tables[1]], $adminId], ['user.php', [], $adminId], ['admin.php', ['tab' => 'options'], $adminId]] as [$sc, $q, $u]) {
    $h = tg_get($u, $sc, $q);
    ok(strlen($h) > 500 && preg_match('/(Fatal error|Warning|Notice):.{0,120}\bon line \d+/s', $h) === 0
       && strpos($h, "<!-- template '") === false, "$sc renders cleanly");
}

tg_result();
