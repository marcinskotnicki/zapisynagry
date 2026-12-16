<?php
/* The starchart theme: ivory chart paper, gold orbital linework, and a
 * nebula-dark roster panel.
 *
 * It is the second theme built on classic's card, and the contrast with the
 * first is the point:
 *   IRONWORKS takes classic's markup VERBATIM and does everything in CSS, so
 *     its test pins the two files code-identical.
 *   STARCHART deliberately DIVERGES — it hoists the start time and weight out
 *     of the band stack into a departure strip, because a listing board is read
 *     for its times and burying them as the third grey band wastes the idea.
 * So this file cannot pin identity. It pins the thing that actually matters
 * instead: that no control or label was lost on the way, diffed against light's
 * card rather than listed by hand. classic itself forked game_card.php once and
 * silently lost its anti-bot field, breaking commenting for months.
 */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/verify.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('sc@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('ScEvent',1,'sctok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-09-12','16:00','23:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,weight,length_minutes,brings_name,language,comment)
        VALUES ($tableId,$eventId,$dayId,'ScGra',4,'17:30',3.4,120,'Marcin','PL','Komentarz')");
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id,name,knows_rules) VALUES ($gameId,'Ala',0)");
db_run("INSERT INTO comments (game_id,name,comment) VALUES ($gameId,'Ola','Wchodze')");
tg_set_opt('allow_discussions', '1');
tg_set_opt('allow_messaging', '1');
tg_set_opt('default_template', 'starchart');
options_load();

$scCss  = file_get_contents(TG_APP_ROOT . '/templates/starchart/css/style.css');
$scCard = file_get_contents(TG_APP_ROOT . '/templates/starchart/game_card.php');

section('the theme is discovered and applied');
ok(in_array('starchart', explode(',', tg_eval('echo implode(",", tpl_available());')), true),
   'the directory glob registers it, with no list to update');
$scPage = tg_get(0, 'index.php', ['day' => 1]);
ok(preg_match('/class="tpl-starchart\b/', $scPage) === 1, 'the body carries the theme class');
ok(strpos($scPage, 'templates/starchart/css/style.css') !== false, 'its stylesheet loads');
ok(strpos($scPage, 'templates/light/css/style.css') < strpos($scPage, 'templates/starchart/css/style.css'),
   "light's sheet loads first as the base");
ok(strpos($scPage, 'ScGra') !== false, 'the game renders');
ok(preg_match('/(Fatal error|Warning|Notice):.{0,120}\bon line \d+/s', $scPage) === 0,
   'with no PHP notices leaking into the page');
ok(substr($scCard, 0, 5) === '<?php', 'the card opens in PHP mode, not as text');

section('every selector is scoped to the theme');
/* Both stylesheets load together, so the theme class is the only thing keeping
 * this sheet off the other twelve themes. */
$scBad = [];
// Comments stripped first: prose above a rule is not part of its selector.
if (preg_match_all('/(?:^|[{}])\s*([^{}@]+?)\s*\{/s', preg_replace('#/\*.*?\*/#s', '', $scCss), $scSelectors)) {
    foreach ($scSelectors[1] as $scSel) {
        foreach (explode(',', $scSel) as $scOne) {
            $scOne = trim($scOne);
            if ($scOne === '' || $scOne[0] === '@') continue;
            if (strpos($scOne, 'tpl-starchart') === false) $scBad[] = $scOne;
        }
    }
}
ok(count($scBad) === 0, 'no unscoped selector (' . implode(' | ', array_slice($scBad, 0, 4)) . ')');

section('the departure strip: the change this theme makes to classic');
ok(strpos($scPage, 'sh-depart') !== false, 'the strip renders');
ok(strpos($scPage, 'sh-time') !== false, 'carrying the start time');
ok(strpos($scPage, 'sh-weight') !== false, 'and the weight chip');
/* Hoisting a fact means REMOVING it from where it was, or the card states the
 * same thing twice and the strip stops being a summary. */
preg_match('#<article class="game-card".*?</article>#s', $scPage, $scArticle);
$scCardHtml = $scArticle[0] ?? '';
ok(substr_count($scCardHtml, '17:30') === 1, 'the start time appears exactly once on the card');
ok(strpos($scCardHtml, 'gc-waga') === false, 'and the old weight band is gone, not merely hidden');
/* The weight chip keeps the shared 1..5 bucket classes, so its colours stay in
 * step with every other theme's reading of the same number. */
ok(preg_match('/sh-weight weight-[1-5]/', $scCardHtml) === 1, 'the chip carries its weight bucket class');
for ($scN = 1; $scN <= 5; $scN++) {
    ok(preg_match('/\.sh-weight\.weight-' . $scN . ' \{ background:/', $scCss) === 1,
       "bucket $scN has its own chip colour");
}

section('nothing was lost in the divergence');
/* Diffed against light's card rather than listed by hand, so a control added
 * to light later fails loudly here instead of passing because nobody thought
 * to update a list. */
$scKeys = function ($path) {
    $src = file_get_contents($path);
    return [
        preg_match_all("/t\('([a-z0-9_]+)'/", $src, $m) ? array_unique($m[1]) : [],
        preg_match_all('/(?:href|action)="([a-z_]+\.php)/', $src, $m2) ? array_unique($m2[1]) : [],
    ];
};
list($scLightKeys, $scLightHrefs) = $scKeys(TG_APP_ROOT . '/templates/light/game_card.php');
list($scMineKeys,  $scMineHrefs)  = $scKeys(TG_APP_ROOT . '/templates/starchart/game_card.php');
$scMissingHrefs = array_values(array_diff($scLightHrefs, $scMineHrefs));
ok(count($scMissingHrefs) === 0,
   'it links everywhere light\'s card does (' . implode(' ', $scMissingHrefs) . ')');
/* And against CLASSIC, which is what it was built from — the divergence should
 * be structural, never a dropped label. */
list($scClassicKeys, $scClassicHrefs) = $scKeys(TG_APP_ROOT . '/templates/classic/game_card.php');
$scLostKeys = array_values(array_diff($scClassicKeys, $scMineKeys));
ok(count($scLostKeys) === 0,
   'and shows every label classic\'s does (' . implode(' ', $scLostKeys) . ')');
foreach ([
    'csrf_field()'            => 'the comment CSRF token',
    'antibot_field()'         => 'the anti-bot field',
    'verify_can_show_buttons' => 'the edit/delete visibility rule',
    'messaging_allowed()'     => 'the message envelopes',
    'can_signup()'            => 'the signup rule',
    'manual_link('            => 'the rules link',
    'game_link('              => 'the BGG/custom link',
    "deleted_games_display() !== 'full'" => 'the deleted-display gate',
] as $scNeedle => $scLabel) {
    ok(strpos($scCard, $scNeedle) !== false, "it keeps $scLabel");
}

section('the page is readable, resolved rather than eyeballed');
/* This theme is the inverse of ironworks — a LIGHT page with one DARK panel —
 * so the failure mode is the mirror image: ivory text inherited onto an ivory
 * surface. Both are invisible in source, since each side is just a var(). */
$scVars = [];
foreach ([TG_APP_ROOT . '/templates/light/css/style.css',
          TG_APP_ROOT . '/templates/starchart/css/style.css'] as $scFile) {
    if (preg_match_all('/--([a-z0-9-]+)\s*:\s*([^;]+);/', file_get_contents($scFile), $scM, PREG_SET_ORDER)) {
        foreach ($scM as $scOne) $scVars[$scOne[1]] = trim($scOne[2]);
    }
}
$scResolve = function ($val, $depth = 0) use (&$scResolve, $scVars) {
    if ($val === null || $depth > 10) return null;
    if (preg_match('/var\(\s*--([a-z0-9-]+)/', $val, $m)) {
        return isset($scVars[$m[1]]) ? $scResolve($scVars[$m[1]], $depth + 1) : null;
    }
    return trim($val);
};
$scLum = function ($hex) {
    if (!preg_match('/^#([0-9a-fA-F]{6})$/', trim((string)$hex), $m)) return null;
    $c = [];
    for ($i = 0; $i < 3; $i++) {
        $v = hexdec(substr($m[1], $i * 2, 2)) / 255;
        $c[] = $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
    }
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$scRatio = function ($a, $b) use ($scLum) {
    $la = $scLum($a);
    $lb = $scLum($b);
    if ($la === null || $lb === null) return 0;
    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
};
$scBodyColour = null;
if (preg_match('/body\.tpl-starchart[^{]*\{[^}]*color:\s*([^;]+)/s', $scCss, $scM)) {
    $scBodyColour = $scResolve(trim($scM[1]));
}
ok($scBodyColour !== null, 'the body sets a text colour');
ok($scRatio($scBodyColour, $scResolve('var(--surface)')) >= 4.5,
   'inherited text on a --surface panel is readable ('
   . round($scRatio($scBodyColour, $scResolve('var(--surface)')), 2) . ':1)');
ok($scRatio($scBodyColour, $scResolve('var(--surface-2)')) >= 4.5,
   'and on a --surface-2 panel ('
   . round($scRatio($scBodyColour, $scResolve('var(--surface-2)')), 2) . ':1)');
/* The dark panels then have to opt IN to light text, or they inherit the dark
 * default onto a dark background — the same bug the other way round, which is
 * exactly what was reported on ironworks. */
foreach (['gc-players', 'sh-depart', 'chat-panel', 'topbar'] as $scDark) {
    ok(preg_match('/\.tpl-starchart \.' . $scDark . '[^{]*\{[^}]*color:\s*var\(--ivory\)/s', $scCss) === 1,
       "the dark .$scDark sets its own light text");
}
/* Small text on colour: the resign chip is 0.6rem uppercase and started at
 * 3.94:1 on the bright magenta, so it carries a deeper one. */
preg_match('/\.tpl-starchart \.gc-resign \{[^}]*background:\s*(#[0-9a-f]{6})/si', $scCss, $scResign);
ok(isset($scResign[1]) && $scRatio('#ffffff', $scResign[1]) >= 4.5,
   'the resign chip carries readable text (' . round($scRatio('#ffffff', $scResign[1] ?? '#000000'), 2) . ':1)');

section('the layout collapses rather than overflowing on a phone');
ok(preg_match('/@media \(max-width: 700px\)[^@]*\.tpl-starchart \.game-card \{[^}]*flex-direction: column/s', $scCss) === 1,
   'the two panels stack');
/* The roster's mobile width is intentionally 90%, not 0 — starchart insets and
 * centres it rather than running it edge to edge, matching the centred look
 * used elsewhere in this theme. What has to hold regardless of that choice is
 * the reason this block exists: on a 320px phone, --surface's roster must not
 * demand a FIXED width wider than the screen and force a horizontal
 * scrollbar. A relative min-width can't do that; a fixed px one (the original
 * bug used 300px) can. */
ok(preg_match('/@media \(max-width: 700px\)[^@]*\.tpl-starchart \.gc-players \{([^}]*)\}/s', $scCss, $scMobilePlayers) === 1,
   'the roster has its own mobile rule');
ok(isset($scMobilePlayers[1]) && strpos($scMobilePlayers[1], 'min-width: 90%') !== false,
   'sized to a share of the card rather than left at its desktop floor');
ok(!isset($scMobilePlayers[1]) || preg_match('/min-width:\s*\d+px/', $scMobilePlayers[1]) !== 1,
   'and not pinned to a fixed pixel width, which is what could force a scrollbar');

section('it renders every page kind, not just the front one');
foreach ([['index.php', [], 0], ['login.php', [], 0], ['register.php', [], 0],
          ['user.php', [], $adminId], ['admin.php', ['tab' => 'options'], $adminId]] as $scCase) {
    list($scScript, $scQuery, $scUid) = $scCase;
    $scHtml = tg_get($scUid, $scScript, $scQuery);
    ok(strlen($scHtml) > 0, "$scScript renders");
    ok(preg_match('/(Fatal error|Warning|Notice):.{0,120}\bon line \d+/s', $scHtml) === 0,
       "$scScript has no PHP diagnostics");
    ok(strpos($scHtml, "<!-- template '") === false, "$scScript resolves every partial it asks for");
}

section('the active tab stays readable while hovered');
/* THE BUG: `.day-tab:hover` outranks `.day-tab-active` on specificity, so
 * hovering the CURRENT tab applied the generic hover on top of it while its
 * light text stayed put — measured at 1.26:1, i.e. barely there. Same shape as
 * the mistake that made the admin panel invisible: a rule winning on
 * specificity quietly undoing a state rule declared below it.
 *
 * Fixed by giving the active tab a hover of its own that goes DARKER rather
 * than lighter, placed after the generic one so equal specificity resolves its
 * way round. */
$scHoverAt  = strpos($scCss, '.tpl-starchart .day-tab:hover');
$scActiveAt = strpos($scCss, '.tpl-starchart .day-tab-active:hover');
ok($scActiveAt !== false, 'the active tab has a hover state of its own');
ok($scHoverAt !== false && $scActiveAt > $scHoverAt,
   'declared after the generic hover, so it wins at equal specificity');
ok(preg_match('/\\.tpl-starchart \\.day-tab-active:hover,\\s*\\.tpl-starchart \\.event-tab-active:hover \\{[^}]*background:/s', $scCss) === 1,
   'and sets its own background rather than inheriting the light one');
preg_match('/\\.tpl-starchart \\.day-tab-active:hover,[^{]*\\{([^}]*)\\}/s', $scCss, $scHoverBlock);
ok(preg_match('/color:\\s*(#[0-9a-f]{6}|var\\(--[a-z-]+\\))/i', $scHoverBlock[1] ?? '') === 1,
   'and pins the text colour too, rather than leaving it to the generic hover');

section('the card buttons do not touch what follows them');
ok(preg_match('/\\.tpl-starchart \\.gc-tabs \\{[^}]*margin-bottom:\\s*[0-9.]+rem/s', $scCss) === 1,
   'the edit/delete row keeps a gap below it');

section('the rules answers are colour-coded, and readable where they sit');
/* THE BUG: this theme sets its own '.gc-rules { color }' and '.gc-knows
 * { color }', two classes each, which outrank light's single-class
 * '.rules-good/.rules-mid/.rules-bad'. So every answer rendered in one colour —
 * "knows the rules" and "does not know them" looked identical. classic hit this
 * first and carries the same overrides; these two themes copied the base rule
 * without them.
 *
 * The two elements sit on OPPOSITE backgrounds, which is why each needs its own
 * triad rather than one shared set: #e4efdd and #473576 below. */
foreach (['gc-rules', 'gc-knows'] as $scPart) {
    foreach (['good', 'mid', 'bad'] as $scTone) {
        ok(preg_match('/\\.tpl-starchart \\.' . $scPart . '\\.rules-' . $scTone . '\\s*\\{[^}]*color:/s', $scCss) === 1,
           "$scPart has its own colour for rules-$scTone");
    }
}
/* Distinct, or the coding conveys nothing. */
foreach (['gc-rules', 'gc-knows'] as $scPart) {
    $scSeen = [];
    foreach (['good', 'mid', 'bad'] as $scTone) {
        if (preg_match('/\\.tpl-starchart \\.' . $scPart . '\\.rules-' . $scTone . '\\s*\\{[^}]*color:\\s*([^;]+)/s', $scCss, $scM)) {
            $scSeen[] = strtolower(trim($scM[1]));
        }
    }
    ok(count($scSeen) === 3 && count(array_unique($scSeen)) === 3,
       "$scPart uses three different colours, so the coding actually distinguishes");
    /* Readable against the background that element actually has. */
    foreach ($scSeen as $scColour) {
        $scBg = $scPart === 'gc-rules' ? '#e4efdd' : '#473576';
        ok($scRatio($scResolve($scColour), $scBg) >= 4.5,
           "$scPart $scColour is readable on its own background ("
           . round($scRatio($scResolve($scColour), $scBg), 2) . ':1)');
    }
}
/* The poll card repeats the same classes on a background of its own. */
foreach (['good', 'mid', 'bad'] as $scTone) {
    ok(preg_match('/\\.tpl-starchart \\.poll-card \\.rules-' . $scTone . '\\s*\\{[^}]*color:\\s*([^;]+)/s', $scCss, $scPM) === 1,
       "the poll card colours rules-$scTone too");
    if (isset($scPM[1])) {
        ok($scRatio($scResolve(trim($scPM[1])), '#fbf6e4') >= 4.5,
           "and readably (" . round($scRatio($scResolve(trim($scPM[1])), '#fbf6e4'), 2) . ':1)');
    }
}

tg_result();
