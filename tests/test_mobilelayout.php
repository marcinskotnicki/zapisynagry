<?php
/* Mobile layout fixes, pinned so they don't quietly come undone:
 *   - tiny poll-option thumbnails in glass, schematic, schematic-compact;
 *   - glass: a poll's top buttons wrap instead of running off the screen;
 *   - schematic(-compact): the voter list gets its own wrapping line, so it no
 *     longer squeezes the game's name out of the option row on a phone;
 *   - header (base, every theme): the venue name gives way, the menu stays at
 *     the top right however long the name is;
 *   - the event title breaks a word too wide for a narrow screen.
 * Checked in a real browser (Chromium) at 320/375/414/768/1200px in all 14
 * themes, with and without the header pickers; these checks pin the rules. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('E',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,'2026-11-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time,explain_rules,add_self,show_results)
        VALUES ($tableId,$eventId,$dayId,'Ala','15:00',0,0,1)");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight,thumbnail)
        VALUES ($pollId,'ZObrazkiem',3,4,60,2,'thumbnails/no_image.jpg')");
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight,thumbnail)
        VALUES ($pollId,'BezObrazka',3,4,60,2,'')");
tg_set_opt('allow_polls', '1');

$css = function ($t) { return file_get_contents(TG_APP_ROOT . "/templates/$t/css/style.css"); };

section('tiny thumbnails on poll options');
foreach (['glass', 'schematic', 'schematic-compact'] as $t) {
    $h = tg_get(0, 'index.php', ['day' => 1], null, ['template' => $t]);
    ok(preg_match('#<div class="sc-module-head">\s*(?:<\?php[^?]*\?>\s*)?<img class="poll-opt-thumb" src="thumbnails/no_image\.jpg"#', $h) === 1,
       "[$t] an option with box art shows it in front of the name");
    preg_match('#<div class="sc-module-head">((?:(?!</div>).)*BezObrazka)#s', $h, $m);
    ok(isset($m[1]) && strpos($m[1], '<img') === false, "[$t] an option without box art shows no image");
    ok(preg_match('#\.tpl-' . preg_quote($t, '#') . ' \.sc-module-head \.poll-opt-thumb \{[^}]*width: 2\dpx; height: 2\dpx;#', $css($t)) === 1,
       "[$t] sized tiny (not the base theme's 50px)");
}

section('glass: the top buttons wrap');
$g = $css('glass');
ok(strpos($g, '.tpl-glass .sc-actions { flex-wrap: wrap; min-width: 0; max-width: 100%; }') !== false, 'the button row may wrap');
ok(strpos($g, '.tpl-glass .sc-actions .btn { white-space: nowrap; }') !== false, 'as whole buttons');

section('schematic: voter names on their own, wrapping line');
foreach (['schematic', 'schematic-compact'] as $t) {
    $c = $css($t); $T = '.tpl-' . $t;
    ok(strpos($c, "$T .sc-module { flex-wrap: wrap; }") !== false, "[$t] the option row may wrap");
    ok(strpos($c, "$T .sc-module { flex-wrap: wrap; row-gap: 0.15rem; }") !== false, "[$t] on a phone too");
    ok(strpos($c, "$T .sc-module { flex-wrap: nowrap") === false, "[$t] nothing forces it back onto one line");
    ok(strpos($c, "$T .sc-module-head { flex: 1 1 0;") !== false, "[$t] the name takes the room left, it does not push");
    ok(strpos($c, "$T .poll-opt-voters { white-space: normal;") !== false, "[$t] the voter list wraps");
}
ok(strpos($css('light'), '.poll-opt-voters { flex: 0 0 100%;') !== false, '(the base gives the voter list a full line of its own)');

section('header: the menu stays at the top right');
$l = $css('light');
ok(strpos($l, '.brand, .brand-logo { order: 1; flex: 1 1 0; min-width: 0; overflow: hidden; }') !== false,
   'the name takes only the room left beside the buttons');
ok(strpos($l, '.brand-logo { flex: 0 1 auto; }') !== false, 'a logo keeps its natural size');
ok(strpos($l, '.brand { text-overflow: ellipsis; white-space: nowrap; }') !== false, 'and the name stays on one line, ending in …');
foreach (array_map('basename', glob(TG_APP_ROOT . '/templates/*', GLOB_ONLYDIR)) as $t) {
    if ($t === 'light') continue;
    ok(preg_match('#\.brand\s*\{[^}]*flex\s*:#', $css($t)) === 0 && preg_match('#topbar-inner[^{]*\{[^}]*flex-wrap#', $css($t)) === 0,
       "[$t] does not override how the header row shares its space");
}

section('event title: a too-wide word breaks instead of widening the page');
ok(strpos($l, '.event-header h1 { overflow-wrap: break-word; }') !== false, 'overflow-wrap on the event title');

section('editing a comment on a card is never cut off');
/* The edit box used to float under the pencil, and every card that clips its
 * contents (rounded or cut corners — the classic family, and glass/schematic
 * by a few pixels on a phone) cut it off. On a card it now opens INSIDE the
 * comment and the card grows. Measured in a browser across all 15 themes when
 * it was fixed; these checks keep the rules that do it. */
$lightCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\.comment-list \.c-actions:has\(\.c-edit\[open\]\) \{[^}]*position: static;[^}]*width: 100%;/s', $lightCss) === 1,
   'open, the controls leave their corner and take the full width');
ok(preg_match('/\.comment-list \.c-edit\[open\] \{[^}]*display: block;/s', $lightCss) === 1,
   'the box is a block (flex on a <details> never reaches its form)');
ok(preg_match('/\.comment-list \.c-edit\[open\] > form \{[^}]*position: static;/s', $lightCss) === 1,
   'and the form flows in the comment instead of floating');
$themeOverride = [];
foreach (glob(TG_APP_ROOT . '/templates/*/css/style.css') as $f) {
    if (strpos($f, '/light/') === false && preg_match('/\.c-edit\[open\]\s*>\s*form\s*\{[^}]*position:\s*absolute/s', file_get_contents($f))) $themeOverride[] = $f;
}
ok($themeOverride === [], 'and no theme puts the floating panel back' . ($themeOverride ? ': ' . implode(', ', $themeOverride) : ''));

tg_result();
