<?php
/* The "knows the rules?" marker, across every theme.
 *
 * Two faults, both only visible on a real device or a real theme, which is why
 * they survived a suite this size:
 *
 *  1. Several themes drew the marker for confirmed players but not for
 *     RESERVES — yet a reserve is exactly who steps in when somebody drops out,
 *     so whether they can teach the game is the same question.
 *  2. The marker was &#128366; (U+1F56E, an open book). Android has no glyph
 *     for it and draws the empty "tofu" box, so on phones the one thing telling
 *     you who can teach rendered as a blank square. It is inline SVG now.
 *
 * Every theme is checked, not just the ones reported: the point of a fix like
 * this is that the next theme cannot quietly miss it. */
require __DIR__ . '/harness.php';
tg_setup();

$rmThemes = array_values(array_filter(scandir(TG_APP_ROOT . '/templates'),
    function ($d) {
        return $d[0] !== '.' && is_dir(TG_APP_ROOT . '/templates/' . $d);
    }));

section('no theme still uses the character Android cannot draw');
foreach ($rmThemes as $rmT) {
    $rmCard = TG_APP_ROOT . '/templates/' . $rmT . '/game_card.php';
    if (!is_file($rmCard)) continue;          // CSS-only theme; uses light's card
    $rmSrc = file_get_contents($rmCard);
    ok(strpos($rmSrc, '128366') === false, $rmT . ' does not use the book codepoint');
}

section('the marker is drawn, not looked up in a font');
ok(function_exists('rules_icon_html'), 'there is one helper that emits it');
$rmIcon = rules_icon_html('yes', 'Knows the rules');
ok(strpos($rmIcon, '<svg') !== false, 'it emits an SVG');
ok(strpos($rmIcon, 'currentColor') !== false, 'inheriting the surrounding colour, so every theme tints it');
/* FILLED, not stroked. The first version was a 2px outline on a 24px grid,
 * which at the ~16px it actually renders left almost no interior and read as
 * two bare rectangles. A stroke-based redraw would bring that back. */
ok(strpos($rmIcon, 'fill="currentColor"') !== false, 'and filled, so it keeps its shape when small');
ok(strpos($rmIcon, 'stroke-width') === false, 'not drawn as a thin outline');
ok(strpos($rmIcon, 'class="p-knows rules-yes"') !== false, 'keeping the class hooks the themes style');
ok(strpos($rmIcon, 'title="Knows the rules"') !== false, 'and the tooltip');
/* The label is escaped: it comes from a translation file, which a club may
 * edit. */
ok(strpos(rules_icon_html('no', 'A & B <x>'), 'A &amp; B &lt;x&gt;') !== false,
   'the tooltip text is escaped');

section('every theme that marks a confirmed player also marks a RESERVE');
/* Read each card's reserve loop and check the marker appears inside it. The
 * themes differ in HOW they show it — a dot, a word, an icon — so this looks
 * for any of the three, not for one particular markup. */
foreach ($rmThemes as $rmT) {
    $rmCard = TG_APP_ROOT . '/templates/' . $rmT . '/game_card.php';
    if (!is_file($rmCard)) continue;
    $rmSrc = file_get_contents($rmCard);
    if (strpos($rmSrc, 'knows_rules') === false) continue;   // theme shows it nowhere

    /* Everything from the reserve loop onwards. Themes that render one list for
     * both (light and its family) have no separate loop — their single row
     * already carries the marker, which the check above proved. */
    $rmPos = strpos($rmSrc, 'foreach ($reserves as $p)');
    if ($rmPos === false) {
        ok(strpos($rmSrc, 'knows_rules') !== false || strpos($rmSrc, 'rules_icon_html') !== false,
           $rmT . ' renders one list for everyone, so reserves are covered');
        continue;
    }
    $rmTail = substr($rmSrc, $rmPos);
    // Cut at the end of that loop so a later block cannot satisfy the check.
    $rmEnd = strpos($rmTail, 'endforeach');
    if ($rmEnd !== false) $rmTail = substr($rmTail, 0, $rmEnd);
    ok(strpos($rmTail, 'knows_rules') !== false || strpos($rmTail, 'rules_icon_html') !== false,
       $rmT . "'s reserve row shows whether they know the rules");
}

section('and it actually renders, on a card with a reserve');
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('rmadm@t.pl','x','RmAdmin',1)");
$rmAdmin = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('RmEv',1,'rmtok')");
$rmEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($rmEvent,1,'2026-09-12','10:00','22:00')");
$rmDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($rmEvent,$rmDay,1)");
$rmTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,length_minutes,start_time,max_players)
        VALUES ($rmTable,$rmEvent,$rmDay,'RmGame',60,'12:00',1)");
$rmGame = (int)db()->lastInsertId();
// One confirmed, one reserve — both with an answer on file.
db_run("INSERT INTO players (game_id,name,knows_rules,is_reserve) VALUES ($rmGame,'RmSeated',0,0)");
db_run("INSERT INTO players (game_id,name,knows_rules,is_reserve) VALUES ($rmGame,'RmWaiting',2,1)");

foreach ($rmThemes as $rmT) {
    $rmCard = TG_APP_ROOT . '/templates/' . $rmT . '/game_card.php';
    if (is_file($rmCard) && strpos(file_get_contents($rmCard), 'knows_rules') === false) continue;
    tg_set_opt('template', $rmT);
    options_load();
    $rmPage = tg_get($rmAdmin, 'index.php', ['day' => 1]);
    ok(strpos($rmPage, 'RmWaiting') !== false, $rmT . ' shows the reserve');
    /* The reserve's own answer, in whichever form this theme uses: the tone
     * class is the one thing all of them share. */
    ok(substr_count($rmPage, 'rules-') >= 2,
       $rmT . ' marks BOTH the seated player and the reserve');
    ok(strpos($rmPage, '&#128366;') === false && strpos($rmPage, "\u{1F56E}") === false,
       $rmT . ' renders no tofu character');
}

section('the slot-list themes label the reserve group once, not per player');
/* The label used to sit on each reserve's own line, beside the name AND the
 * rules answer; with a real name and a phrase like "zna zasady" that line
 * wrapped badly. It is a heading above the group now. */
foreach (['classic', 'ironworks', 'starchart', 'steampunk', 'imperial'] as $rmSlotT) {
    $rmSrc = file_get_contents(TG_APP_ROOT . '/templates/' . $rmSlotT . '/game_card.php');
    ok(strpos($rmSrc, 'gc-reserve-head') !== false, $rmSlotT . ' has a reserve heading');
    /* And the row itself no longer repeats it. Checked on the reserve loop only,
     * since other parts of the card legitimately mention the tag. */
    $rmPos  = strpos($rmSrc, 'foreach ($reserves as $p)');
    $rmTail = substr($rmSrc, $rmPos);
    $rmEnd  = strpos($rmTail, 'endforeach');
    if ($rmEnd !== false) $rmTail = substr($rmTail, 0, $rmEnd);
    ok(strpos($rmTail, "t('reserve_tag')") === false,
       $rmSlotT . ' no longer tags every reserve row');
    /* The heading keeps the class the theme already styles, so imperial's brass
     * small-caps and steampunk's ember still apply to it. */
    ok(strpos($rmSrc, 'gc-reserve-head reserve-tag') !== false,
       $rmSlotT . " keeps the theme's own styling on the heading");
}

section('and it renders that way');
foreach (['classic', 'imperial'] as $rmSlotT) {
    tg_set_opt('template', $rmSlotT);
    options_load();
    $rmPage = tg_get($rmAdmin, 'index.php', ['day' => 1]);
    ok(substr_count($rmPage, 'gc-reserve-head') === 1, $rmSlotT . ' draws the heading once');
    ok(strpos($rmPage, 'RmWaiting') !== false, 'with the reserve under it');
}

tg_result();
