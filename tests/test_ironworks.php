<?php
/* The ironworks theme: an industrial railway map — dark slate panels, aged
 * brass rules, and the card's labelled bands restyled as the colour-coded
 * name-plates those maps hang on each town.
 *
 * Two jobs, the same two every theme test has:
 *   1. The theme — discovery, scoping, the quality floor, and the specific
 *      decisions this one makes.
 *   2. THE FORK. It reuses classic's card markup verbatim, so this pins the
 *      copy against classic's and against light's control set. Classic itself
 *      is the cautionary tale: it forked game_card.php and silently lost its
 *      anti-bot field, breaking commenting on that theme for months.
 */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/verify.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('iw@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('IwEvent',1,'iwtok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-09-12','16:00','23:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,weight,length_minutes,brings_name,language,comment)
        VALUES ($tableId,$eventId,$dayId,'IwGra',4,'17:00',3.9,120,'Marcin','PL','Komentarz')");
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id,name,knows_rules) VALUES ($gameId,'Ala',0)");
db_run("INSERT INTO comments (game_id,name,comment) VALUES ($gameId,'Ola','Wchodze')");
tg_set_opt('allow_discussions', '1');
tg_set_opt('allow_messaging', '1');
tg_set_opt('default_template', 'ironworks');
options_load();

$iwCss  = file_get_contents(TG_APP_ROOT . '/templates/ironworks/css/style.css');
$iwCard = file_get_contents(TG_APP_ROOT . '/templates/ironworks/game_card.php');

section('the theme is discovered and applied');
ok(in_array('ironworks', explode(',', tg_eval('echo implode(",", tpl_available());')), true),
   'the directory glob registers it, with no list to update');
$iwPage = tg_get(0, 'index.php', ['day' => 1]);
ok(preg_match('/class="tpl-ironworks\b/', $iwPage) === 1, 'the body carries the theme class');
ok(strpos($iwPage, 'templates/ironworks/css/style.css') !== false, 'its stylesheet loads');
ok(strpos($iwPage, 'templates/light/css/style.css') < strpos($iwPage, 'templates/ironworks/css/style.css'),
   "light's sheet loads first as the base");
ok(strpos($iwPage, 'IwGra') !== false, 'the game renders');
ok(preg_match('/(Fatal error|Warning|Notice):.{0,120}\bon line \d+/s', $iwPage) === 0,
   'with no PHP notices leaking into the page');

section('every selector is scoped to the theme');
/* Both stylesheets are loaded together, so the theme class is the only thing
 * separating them — an unscoped rule here would apply on all twelve themes.
 * (classic's own :root block is exactly that mistake, which is why this is
 * checked for every theme written since.) */
$iwBad = [];
/* Comments stripped first. Everything between one rule's `}` and the next `{`
 * is read as that rule's selector — so a comment sitting just above a rule was
 * read as part of it, and a comma in the comment's prose made a "selector" out
 * of each half of the sentence. A comment is not a selector. */
$iwCssSel = preg_replace('#/\*.*?\*/#s', '', $iwCss);
if (preg_match_all('/(?:^|[{}])\s*([^{}@]+?)\s*\{/s', $iwCssSel, $iwSelectors)) {
    foreach ($iwSelectors[1] as $iwSel) {
        foreach (explode(',', $iwSel) as $iwOne) {
            $iwOne = trim($iwOne);
            if ($iwOne === '' || $iwOne[0] === '@') continue;
            if (strpos($iwOne, 'tpl-ironworks') === false) $iwBad[] = $iwOne;
        }
    }
}
ok(count($iwBad) === 0, 'no unscoped selector (' . implode(' | ', array_slice($iwBad, 0, 4)) . ')');

section('the card markup is classic\'s, and stays that way');
/* Copied because tpl_file() resolves per theme and falls back only to light —
 * a theme cannot inherit another theme's partial. Compared as CODE with every
 * comment stripped through the tokeniser, so the two files' headers (which
 * should differ, and do) are not mistaken for drift while any real change is. */
$iwCode = function ($path) {
    $out = [];
    foreach (token_get_all(file_get_contents($path)) as $tok) {
        if (is_array($tok)) {
            if ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT) continue;
            $out[] = $tok[1];
        } else {
            $out[] = $tok;
        }
    }
    $text = preg_replace('/[ \t]+/', ' ', implode('', $out));
    return array_values(array_filter(array_map('trim', explode("\n", $text)), 'strlen'));
};
$iwMine    = $iwCode(TG_APP_ROOT . '/templates/ironworks/game_card.php');
$iwClassic = $iwCode(TG_APP_ROOT . '/templates/classic/game_card.php');
$iwDiff = array_merge(array_diff($iwClassic, $iwMine), array_diff($iwMine, $iwClassic));
ok(count($iwDiff) === 0,
   'ironworks\' card is code-identical to classic\'s (' . implode(' | ', array_slice($iwDiff, 0, 3)) . ')');
/* Dropping the leading <?php while rewriting a header lints perfectly clean and
 * prints the entire comment block onto the page — nothing else would catch it. */
ok(substr($iwCard, 0, 5) === '<?php', 'and still opens in PHP mode rather than as text');

section('the fork keeps every control light\'s card has');
/* Diffed against light rather than listed by hand, so a control added to light
 * later fails loudly here instead of passing because nobody updated a list. */
$iwKeys = function ($path) {
    $src = file_get_contents($path);
    return [
        preg_match_all("/t\('([a-z0-9_]+)'/", $src, $m) ? array_unique($m[1]) : [],
        preg_match_all('/(?:href|action)="([a-z_]+\.php)/', $src, $m2) ? array_unique($m2[1]) : [],
    ];
};
list($iwLightKeys, $iwLightHrefs) = $iwKeys(TG_APP_ROOT . '/templates/light/game_card.php');
list($iwMineKeys,  $iwMineHrefs)  = $iwKeys(TG_APP_ROOT . '/templates/ironworks/game_card.php');
/* classic words some labels differently (cl_weight for the weight band, and so
 * on), so the comparison is on CONTROLS, not on every label. */
$iwMissingHrefs = array_values(array_diff($iwLightHrefs, $iwMineHrefs));
ok(count($iwMissingHrefs) === 0,
   'it links everywhere light\'s card does (' . implode(' ', $iwMissingHrefs) . ')');
foreach ([
    'csrf_field()'            => 'the comment CSRF token',
    'antibot_field()'         => 'the anti-bot field',
    'verify_can_show_buttons' => 'the edit/delete visibility rule',
    'messaging_allowed()'     => 'the message envelopes',
    'can_signup()'            => 'the signup rule',
    'manual_link('            => 'the rules link',
    'game_link('              => 'the BGG/custom link',
    "deleted_games_display() !== 'full'" => 'the deleted-display gate',
] as $iwNeedle => $iwLabel) {
    ok(strpos($iwCard, $iwNeedle) !== false, "it keeps $iwLabel");
}

section('the bands render as name-plates, coloured in rotation');
/* The look those maps have comes from each town carrying a differently
 * coloured plate. Done with nth-child rather than a value computed per row,
 * because it is decoration — there is nothing about a game it should encode,
 * and inventing a meaning would make readers hunt for one. */
for ($iwN = 1; $iwN <= 5; $iwN++) {
    ok(strpos($iwCss, '--plate-' . $iwN . ':') !== false, "plate colour $iwN is defined");
}
ok(preg_match_all('/\.tpl-ironworks \.game-list > \.game-card:nth-child\(5n\+\d\) \.gc-name/', $iwCss) === 4,
   'four rotations are set, the fifth being the default');
ok(preg_match('/\.tpl-ironworks \.gc-name \{[^}]*background: var\(--plate-1\)/s', $iwCss) === 1,
   'with the first plate as that default');
/* The ribbon tails are ::before/::after on the plate itself, so they inherit
 * its colour and cannot fall out of step with the rotation. */
ok(preg_match('/\.tpl-ironworks \.gc-name::before,\s*\.tpl-ironworks \.gc-name::after \{[^}]*background: inherit/s', $iwCss) === 1,
   'and the ribbon tails inherit whichever colour the plate got');

section('weight still reads as a scale');
/* The plate colours are decorative, so the one band that DOES carry meaning has
 * to keep its own scale rather than joining the rotation. */
$iwWeights = [];
for ($iwN = 1; $iwN <= 5; $iwN++) {
    preg_match('/\.gc-waga\.weight-' . $iwN . ' \{ background: (#[0-9a-f]{6})/i', $iwCss, $iwM);
    $iwWeights[$iwN] = $iwM[1] ?? null;
}
ok(count(array_filter($iwWeights)) === 5, 'all five weight bands have their own colour');
ok(count(array_unique(array_filter($iwWeights))) === 5, 'and no two share one');

section('the page is readable, measured rather than eyeballed');
/* The card is a dark panel on a dark page while the surrounding chrome is
 * parchment, so the theme's own colours matter as much as the shared
 * --surface/--text pair the cross-theme suites check. */
$iwLum = function ($hex) {
    if (!preg_match('/^#([0-9a-fA-F]{6})$/', trim($hex), $m)) return null;
    $c = [];
    for ($i = 0; $i < 3; $i++) {
        $v = hexdec(substr($m[1], $i * 2, 2)) / 255;
        $c[] = $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
    }
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$iwRatio = function ($a, $b) use ($iwLum) {
    $la = $iwLum($a);
    $lb = $iwLum($b);
    if ($la === null || $lb === null) return 0;
    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
};
/* Parchment band text on the dark card panel. */
ok($iwRatio('#d6c9a8', '#1f2731') >= 4.5, 'band text on the card panel clears 4.5:1');
/* Plate text is parchment on each of the five plate colours. */
foreach (['#7d3b3b', '#5c4a72', '#2f4a6b', '#6b5a2a', '#3f5c50'] as $iwPlate) {
    ok($iwRatio('#e9dfc6', $iwPlate) >= 4.5, "plate $iwPlate carries readable text");
}
/* The weight bands use dark ink, since three of the five are pale. */
foreach (array_filter($iwWeights) as $iwN => $iwHex) {
    ok($iwRatio('#1a1508', $iwHex) >= 4.5, "weight band $iwN carries readable text");
}

section('the layout collapses rather than overflowing on a phone');
/* The card is two panels side by side, which cannot hold at 320px — the
 * player panel alone asks for 300px. */
ok(preg_match('/@media \(max-width: 700px\)[^@]*\.tpl-ironworks \.game-card \{[^}]*flex-direction: column/s', $iwCss) === 1,
   'the two panels stack');
ok(preg_match('/@media \(max-width: 700px\)[^@]*\.tpl-ironworks \.gc-players \{[^}]*min-width: 0/s', $iwCss) === 1,
   'and the player panel drops its minimum width, which would otherwise force a scrollbar');

section('it renders every page kind, not just the front one');
foreach ([['index.php', [], 0], ['login.php', [], 0], ['register.php', [], 0],
          ['user.php', [], $adminId], ['admin.php', ['tab' => 'options'], $adminId]] as $iwCase) {
    list($iwScript, $iwQuery, $iwUid) = $iwCase;
    $iwHtml = tg_get($iwUid, $iwScript, $iwQuery);
    ok(strlen($iwHtml) > 0, "$iwScript renders");
    ok(preg_match('/(Fatal error|Warning|Notice):.{0,120}\bon line \d+/s', $iwHtml) === 0,
       "$iwScript has no PHP diagnostics");
    ok(strpos($iwHtml, "<!-- template '") === false, "$iwScript resolves every partial it asks for");
}

section('light surfaces get dark text — the whole reason the default is inverted');
/* THE BUG, as reported: the admin panel's text was the same colour as its
 * background. The cause was not the admin panel. This theme is the first with a
 * DARK PAGE and LIGHT SURFACES, and the body colour was parchment — so every
 * surface painted with --surface (which is parchment here) rendered parchment
 * text on parchment. Measured at 1.00:1 on twelve different surfaces, the admin
 * tab body being merely the one someone opened first.
 *
 * Fixed by inverting the default: the body carries the DARK text colour, and
 * parchment is set only on the handful of genuinely dark areas. That way a
 * light surface nobody thought about — a calendar cell, a stat box, a comment —
 * is right by default rather than by having been listed.
 *
 * Checked by resolving the colours rather than by reading the file, because the
 * failure is invisible in source: both sides are just var(--something). */
$iwVars = [];
foreach ([TG_APP_ROOT . '/templates/light/css/style.css',
          TG_APP_ROOT . '/templates/ironworks/css/style.css'] as $iwFile) {
    if (preg_match_all('/--([a-z0-9-]+)\s*:\s*([^;]+);/', file_get_contents($iwFile), $iwM, PREG_SET_ORDER)) {
        foreach ($iwM as $iwOne) $iwVars[$iwOne[1]] = trim($iwOne[2]);
    }
}
$iwResolve = function ($val, $depth = 0) use (&$iwResolve, $iwVars) {
    if ($val === null || $depth > 10) return null;
    if (preg_match('/var\(\s*--([a-z0-9-]+)/', $val, $m)) {
        return isset($iwVars[$m[1]]) ? $iwResolve($iwVars[$m[1]], $depth + 1) : null;
    }
    return trim($val);
};
$iwBodyColour = null;
if (preg_match('/body\.tpl-ironworks[^{]*\{[^}]*color:\s*([^;]+)/s', $iwCss, $iwM)) {
    $iwBodyColour = trim($iwM[1]);
}
ok($iwBodyColour !== null, 'the body sets a text colour');
$iwBodyHex = $iwResolve($iwBodyColour);
$iwSurface = $iwResolve('var(--surface)');
ok($iwRatio($iwBodyHex, $iwSurface) >= 4.5,
   'inherited text on a --surface panel is readable (' . round($iwRatio($iwBodyHex, $iwSurface), 2) . ':1)');
$iwSurface2 = $iwResolve('var(--surface-2)');
ok($iwRatio($iwBodyHex, $iwSurface2) >= 4.5,
   'and on a --surface-2 panel (' . round($iwRatio($iwBodyHex, $iwSurface2), 2) . ':1)');
/* The dark areas then have to opt IN to parchment, or they would inherit the
 * dark text onto a dark panel — the same bug the other way round. */
foreach (['topbar', 'table-block', 'pager'] as $iwDark) {
    ok(preg_match('/\.tpl-ironworks \.' . $iwDark . '[^{]*\{[^}]*color: var\(--parchment\)/s', $iwCss) === 1
       || preg_match('/\.tpl-ironworks \.' . $iwDark . ',/', $iwCss) === 1,
       "the dark .$iwDark opts back into parchment text");
}
/* And the admin panel specifically, since that is where it was seen — TWICE.
 * The reported bug was .admin h1, which sits directly on the dark page rather
 * than inside .tab-body, so it never benefited from the body-default fix
 * above. Fixed by folding it into the same opt-in list as topbar/table-block/
 * pager, using --parchment directly (not --surface, which happens to equal it
 * in this theme but means "panel background", not "text colour" — using it as
 * a stand-in only works by coincidence).
 *
 * Auditing that ONE instance turned up a second: .admin .tab (the inactive tab
 * links) sets color: var(--text-muted) with no background of its own, so it
 * ALSO sits directly on the dark page — measured at 2.15:1. .tab-active is
 * unaffected; it carries its own light --surface background. Both are checked
 * by resolving the actual declared colour and computing contrast against the
 * real page background, not by checking a rule merely exists. */
$iwAdmin = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strlen($iwAdmin) > 0, 'the admin panel renders');
ok($iwRatio($iwBodyHex, $iwResolve('var(--surface)')) >= 4.5,
   'and its tab body inherits readable text');

$iwColourFor = function ($sel) use ($iwCss) {
    $esc = str_replace('.', '\.', $sel);
    $out = null;
    // Excludes a trailing ':' and '.' too — without them, querying the bare
    // '.tab' also matched '.tab:hover' and '.tab.tab-active', and since the
    // loop below keeps the LAST match, those rules' colours silently won over
    // the plain one's. Both variants caused a false pass here.
    if (preg_match_all('/\.tpl-ironworks[^{}]*(?:^|[\s,>+~])' . $esc . '(?![-a-z0-9:.])[^{}]*\{([^}]*)\}/is', $iwCss, $m)) {
        foreach ($m[1] as $block) {
            if (preg_match('/(?:^|;)\s*color:\s*([^;]+)/', $block, $cm)) $out = trim($cm[1]);
        }
    }
    return $out;
};
$iwPageBg = $iwResolve('var(--bg)');

/* Queried as the exact compound selector, not bare 'h1' — this theme also has
 * an UNRELATED ".tpl-ironworks h1, h2, h3 { font-family }" rule that a bare
 * 'h1' search matches too, which let a first draft of this assertion pass
 * without checking anything real. And rather than require a dedicated rule to
 * exist, this measures the colour that actually RENDERS — its own rule if it
 * has one, otherwise whatever it inherits — because a missing rule is exactly
 * how the bug happened: no error, just silent inheritance of the wrong
 * default. */
$iwH1Colour = $iwColourFor('.admin h1');
$iwH1Effective = $iwH1Colour !== null ? $iwResolve($iwH1Colour) : $iwBodyHex;
ok($iwRatio($iwH1Effective, $iwPageBg) >= 4.5,
   'the admin h1 is readable on the page background ('
   . round($iwRatio($iwH1Effective, $iwPageBg), 2) . ':1)');

$iwTabColour = $iwColourFor('.tab');
ok($iwTabColour !== null, 'the inactive admin tab declares its own colour');
ok($iwTabColour !== null && $iwRatio($iwResolve($iwTabColour), $iwPageBg) >= 4.5,
   'and it is readable on the page background too ('
   . ($iwTabColour !== null ? round($iwRatio($iwResolve($iwTabColour), $iwPageBg), 2) : '?') . ':1)');
/* Its hover state swaps in a LIGHT background (--surface-2), so the same text
 * colour there would be light-on-light — it needs its own hover rule. */
$iwTabHoverColour = $iwColourFor('.tab:hover');
$iwHoverBg = $iwResolve('var(--surface-2)');
ok($iwTabHoverColour !== null, 'the inactive tab has its own hover colour');
ok($iwTabHoverColour !== null && $iwRatio($iwResolve($iwTabHoverColour), $iwHoverBg) >= 4.5,
   'readable against its own hover background, not the page one');

/* THE ACTIVE TAB, against ITS OWN background — the gap that let a regression
 * through. Giving the inactive '.tab' a light colour also hit '.tab-active',
 * because '.tpl-ironworks .admin .tab' (three classes) outranks light's bare
 * '.tab-active' (one), and the active tab carries BOTH classes. It sits on a
 * light --surface background, so it went to 1.24:1 while every check here
 * still passed: they all measured against the dark PAGE, which the active tab
 * never touches. Measure each state against the background it actually has. */
$iwActiveColour = $iwColourFor('.tab-active');
if ($iwActiveColour === null) $iwActiveColour = $iwColourFor('.tab.tab-active');
/* No theme rule at all means it inherits light's own .tab-active colour... but
 * only if no more-specific theme rule overrides it, which is exactly what went
 * wrong. So fall back to the theme's plain .tab colour, the one that won. */
$iwActiveEffective = $iwActiveColour !== null
    ? $iwResolve($iwActiveColour)
    : $iwResolve($iwTabColour ?? 'var(--text)');
$iwActiveBg = $iwResolve('var(--surface)');
ok($iwRatio($iwActiveEffective, $iwActiveBg) >= 4.5,
   'the ACTIVE admin tab is readable on its own light background ('
   . round($iwRatio($iwActiveEffective, $iwActiveBg), 2) . ':1)');

section('poll card comments are readable on the dark card');
/* Same shape once more: the poll card is a DARK panel that sets parchment
 * text, while light's .comment-list li paints itself with --surface — which is
 * parchment in this theme. Parchment on parchment, 1.00:1. The game card had
 * already been given a dark comment style; the poll card had not. */
$iwPollComment = null;
if (preg_match_all('/\.tpl-ironworks[^{}]*\.poll-card[^{}]*\.comment-list li[^{}]*\{([^}]*)\}/is', $iwCss, $iwPc)) {
    $iwPollComment = end($iwPc[1]);
}
ok($iwPollComment !== null, 'the poll card styles its own comment rows');
ok($iwPollComment !== null && preg_match('/background:\s*rgba\(0, 0, 0/', $iwPollComment) === 1,
   'giving them a dark background rather than inheriting the parchment one');
ok($iwPollComment !== null && strpos($iwPollComment, 'var(--parchment-2)') !== false,
   'with light text to match');

section('the active tab stays readable while hovered');
/* THE BUG: `.day-tab:hover` outranks `.day-tab-active` on specificity, so
 * hovering the CURRENT tab applied the generic hover on top of it while its
 * light text stayed put — measured at 3.80:1, i.e. barely there. Same shape as
 * the mistake that made the admin panel invisible: a rule winning on
 * specificity quietly undoing a state rule declared below it.
 *
 * Fixed by giving the active tab a hover of its own that goes DARKER rather
 * than lighter, placed after the generic one so equal specificity resolves its
 * way round. */
$iwHoverAt  = strpos($iwCss, '.tpl-ironworks .day-tab:hover');
$iwActiveAt = strpos($iwCss, '.tpl-ironworks .day-tab-active:hover');
ok($iwActiveAt !== false, 'the active tab has a hover state of its own');
ok($iwHoverAt !== false && $iwActiveAt > $iwHoverAt,
   'declared after the generic hover, so it wins at equal specificity');
ok(preg_match('/\\.tpl-ironworks \\.day-tab-active:hover,\\s*\\.tpl-ironworks \\.event-tab-active:hover \\{[^}]*background:/s', $iwCss) === 1,
   'and sets its own background rather than inheriting the light one');
preg_match('/\\.tpl-ironworks \\.day-tab-active:hover,[^{]*\\{([^}]*)\\}/s', $iwCss, $iwHoverBlock);
ok(preg_match('/color:\\s*(#[0-9a-f]{6}|var\\(--[a-z-]+\\))/i', $iwHoverBlock[1] ?? '') === 1,
   'and pins the text colour too, rather than leaving it to the generic hover');

section('the card buttons do not touch what follows them');
ok(preg_match('/\\.tpl-ironworks \\.gc-tabs \\{[^}]*margin-bottom:\\s*[0-9.]+rem/s', $iwCss) === 1,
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
 * triad rather than one shared set: #2d353f and #d6c9a8 below. */
foreach (['gc-rules', 'gc-knows'] as $iwPart) {
    foreach (['good', 'mid', 'bad'] as $iwTone) {
        ok(preg_match('/\\.tpl-ironworks \\.' . $iwPart . '\\.rules-' . $iwTone . '\\s*\\{[^}]*color:/s', $iwCss) === 1,
           "$iwPart has its own colour for rules-$iwTone");
    }
}
/* Distinct, or the coding conveys nothing. */
foreach (['gc-rules', 'gc-knows'] as $iwPart) {
    $iwSeen = [];
    foreach (['good', 'mid', 'bad'] as $iwTone) {
        if (preg_match('/\\.tpl-ironworks \\.' . $iwPart . '\\.rules-' . $iwTone . '\\s*\\{[^}]*color:\\s*([^;]+)/s', $iwCss, $iwM)) {
            $iwSeen[] = strtolower(trim($iwM[1]));
        }
    }
    ok(count($iwSeen) === 3 && count(array_unique($iwSeen)) === 3,
       "$iwPart uses three different colours, so the coding actually distinguishes");
    /* Readable against the background that element actually has. */
    foreach ($iwSeen as $iwColour) {
        $iwBg = $iwPart === 'gc-rules' ? '#2d353f' : '#d6c9a8';
        ok($iwRatio($iwResolve($iwColour), $iwBg) >= 4.5,
           "$iwPart $iwColour is readable on its own background ("
           . round($iwRatio($iwResolve($iwColour), $iwBg), 2) . ':1)');
    }
}
/* The poll card repeats the same classes on a background of its own. */
foreach (['good', 'mid', 'bad'] as $iwTone) {
    ok(preg_match('/\\.tpl-ironworks \\.poll-card \\.rules-' . $iwTone . '\\s*\\{[^}]*color:\\s*([^;]+)/s', $iwCss, $iwPM) === 1,
       "the poll card colours rules-$iwTone too");
    if (isset($iwPM[1])) {
        ok($iwRatio($iwResolve(trim($iwPM[1])), '#1e2530') >= 4.5,
           "and readably (" . round($iwRatio($iwResolve(trim($iwPM[1])), '#1e2530'), 2) . ':1)');
    }
}

section('the poll card matches the game card');
/* Two mismatches that only show side by side: the rules line rendered in a
 * different size and weight (light's .game-rules at 0.92rem versus the game
 * card's .gc-band at 0.82rem with letter-spacing), and the action buttons kept
 * light's generic .btn look instead of the small brass tabs the game card
 * uses. Both are style-only — the markup is shared. */
ok(preg_match('/\\.tpl-ironworks \\.poll-card \\.game-rules \\{[^}]*font-size: 0\\.82rem/s', $iwCss) === 1,
   'the poll card rules line takes the game card font size');
ok(preg_match('/\\.tpl-ironworks \\.poll-card \\.game-rules \\{[^}]*letter-spacing: 0\\.03em/s', $iwCss) === 1,
   'and its letter spacing');
ok(preg_match('/\\.tpl-ironworks \\.poll-card \\.poll-actions \\.btn \\{[^}]*font-size: 0\\.6rem/s', $iwCss) === 1,
   'the poll card buttons take the game card button size');
ok(preg_match('/\\.tpl-ironworks \\.poll-card \\.poll-actions \\.btn \\{[^}]*text-transform: uppercase/s', $iwCss) === 1,
   'and its uppercase treatment');
ok(preg_match('/\\.tpl-ironworks \\.poll-card \\.poll-actions \\.btn \\{[^}]*padding: 0\\.2rem 0\\.55rem/s', $iwCss) === 1,
   'and its padding');

/* Matching them surfaced that the ORIGINAL was under the floor: the game
 * card button hover measured 4.41:1 at 0.6rem. Fixed on both rather than
 * copied across. */
preg_match('/\\.tpl-ironworks \\.gc-tab:hover \\{[^}]*background:\\s*(#[0-9a-f]{6})/i', $iwCss, $iwHov);
ok(isset($iwHov[1]) && $iwRatio('#fff6dd', $iwHov[1]) >= 4.5,
   'the game card button hover is readable (' . round($iwRatio('#fff6dd', $iwHov[1] ?? '#000000'), 2) . ':1)');
preg_match('/\\.tpl-ironworks \\.poll-card \\.poll-actions \\.btn:hover \\{[^}]*background:\\s*(#[0-9a-f]{6})/i', $iwCss, $iwPHov);
ok(isset($iwPHov[1]) && $iwRatio('#fff6dd', $iwPHov[1]) >= 4.5,
   'and so is the poll card one (' . round($iwRatio('#fff6dd', $iwPHov[1] ?? '#000000'), 2) . ':1)');
ok(isset($iwHov[1], $iwPHov[1]) && strtolower($iwHov[1]) === strtolower($iwPHov[1]),
   'both hovers use the same colour, which is the point of matching them');

section('the table title/name and the archived-game note are readable');
/* THE SAME BUG, a third time in this theme: light's base CSS sets an EXPLICIT
 * color: var(--text-muted) directly on .table-title, .table-name and
 * .game-deleted-note. A direct declaration on the element wins over mere
 * inheritance from .table-block's parchment colour, so it did not matter that
 * .table-block was already on the "opt into light text" list — these three
 * classes needed their own line regardless, and had none.
 *
 * Measured against .table-block's actual composited background rather than
 * asserted against a rule existing, since the whole failure mode here is
 * invisible in source (both sides are just var(--something)). */
foreach (['table-title', 'table-name', 'game-deleted-note'] as $iwNote) {
    ok(preg_match('/\.tpl-ironworks \.' . $iwNote . '\b[^{]*\{[^}]*color:\s*([^;]+)/s', $iwCss, $iwNoteM) === 1,
       "$iwNote declares its own colour");
    if (isset($iwNoteM[1])) {
        ok($iwRatio($iwResolve(trim($iwNoteM[1])), $iwResolve('var(--bg)')) >= 4.5,
           "$iwNote is readable (" . round($iwRatio($iwResolve(trim($iwNoteM[1])), $iwResolve('var(--bg)')), 2) . ':1)');
    }
}

/* Rendered, not just resolved from CSS: a named table plus a game shown
 * archived-in-place exercises all three at once. */
tg_set_opt('table_names_mode', 'optional');
tg_set_opt('deleted_games_display', 'full');
options_load();
db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('IwNoteEvent',1,'iwnotetok')");
$iwNoteEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($iwNoteEvent,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
$iwNoteDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id, day_id, table_number, table_name)
        VALUES ($iwNoteEvent,$iwNoteDay,1,'IwKacik')");
$iwNoteTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id, event_id, day_id, name, max_players, start_time, weight, length_minutes, is_archived)
        VALUES ($iwNoteTable,$iwNoteEvent,$iwNoteDay,'IwStara',4,'17:00',3.0,90,1)");

$iwNotePage = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($iwNotePage, 'IwKacik') !== false, 'the named table renders');
ok(strpos($iwNotePage, 'class="game-deleted-note"') !== false, 'and the archived-game note renders');
ok(preg_match('/(Fatal error|Warning|Notice):.{0,120}\bon line \d+/s', $iwNotePage) === 0,
   'with no PHP diagnostics');
tg_set_opt('table_names_mode', 'off');
tg_set_opt('deleted_games_display', 'name');
options_load();

tg_result();
