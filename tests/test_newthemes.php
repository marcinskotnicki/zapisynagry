<?php
/* The two newest themes, covered together because they were built together and
 * make opposite structural bets:
 *
 *   BLOSSOM is CSS-only — no PHP at all. A pastel, rounded, deliberately
 *     off-grid look, achieved by restyling light's markup rather than forking
 *     it. That is the safest kind of theme: it cannot drift from the base card,
 *     because there is no copy to drift.
 *
 *   GLASS forks game_card.php and poll_card.php, but only to REUSE
 *     schematic-compact's strip layout, which was the brief. The two files are
 *     byte-identical below their header comments and this file pins them that
 *     way — otherwise the copy quietly rots the first time the strip changes.
 *
 * Both are also held to the same quality floor as every other theme: scoped
 * selectors, no stray assets, readable text.
 */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/verify.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('nt@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('NtEvent',1,'nttok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-09-12','16:00','23:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,weight,length_minutes,brings_name,comment,explain_rules,language)
        VALUES ($tableId,$eventId,$dayId,'NtGra',4,'17:00',3.2,90,'Marcin','Komentarz',0,'PL')");
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id,name,knows_rules) VALUES ($gameId,'Ala',0)");
db_run("INSERT INTO comments (game_id,name,comment) VALUES ($gameId,'Ola','Wchodze')");
tg_set_opt('allow_discussions', '1');
tg_set_opt('allow_messaging', '1');

section('both themes are discovered without a list to update');
$available = explode(',', tg_eval('echo implode(",", tpl_available());'));
ok(in_array('blossom', $available, true), 'blossom registers from its directory alone');
ok(in_array('glass', $available, true), 'glass registers too');

foreach (['blossom', 'glass'] as $ntTheme) {
    tg_set_opt('default_template', $ntTheme);
    options_load();
    $ntPage = tg_get(0, 'index.php', ['day' => 1]);
    /* Word boundary, not a closing quote: the body also carries the layout
     * class after the theme name. */
    ok(preg_match('/class="tpl-' . $ntTheme . '\b/', $ntPage) === 1, "$ntTheme: the body carries its class");
    ok(strpos($ntPage, "templates/$ntTheme/css/style.css") !== false, "$ntTheme: its stylesheet loads");
    /* Both <link>s, base first — themes no longer @import light. */
    ok(strpos($ntPage, 'templates/light/css/style.css') < strpos($ntPage, "templates/$ntTheme/css/style.css"),
       "$ntTheme: light's sheet still loads first as the base");
    ok(strpos($ntPage, 'NtGra') !== false, "$ntTheme: the game actually renders");
    ok(stripos($ntPage, 'Fatal error') === false && stripos($ntPage, 'Warning:') === false,
       "$ntTheme: no PHP notices leak into the page");
}

section('every theme selector is scoped');
/* An unscoped rule in a theme sheet applies on EVERY theme, because light's
 * stylesheet and the theme's are both loaded — the theme class is the only
 * thing separating them. */
foreach (['blossom', 'glass'] as $ntTheme) {
    $ntCss = file_get_contents(TG_APP_ROOT . '/templates/' . $ntTheme . '/css/style.css');
    /* Strip @-rule openers and the :root-equivalent block, then every remaining
     * selector must mention the theme class. */
    $ntBad = [];
    /* Match a selector list sitting immediately before a '{', anchored on a
     * brace so an @media prelude is never mistaken for one. Excluding '@' from
     * the character class drops the at-rules themselves; a naive "strip up to
     * the last )" instead swallows most of a :nth-child() selector and reports
     * the leftover ':after' as unscoped. */
    // Comments stripped first: prose above a rule is not part of its selector.
    $ntCss = preg_replace('#/\*.*?\*/#s', '', $ntCss);
    if (preg_match_all('/(?:^|[{}])\s*([^{}@]+?)\s*\{/s', $ntCss, $ntMatch)) {
        foreach ($ntMatch[1] as $ntSel) {
            foreach (explode(',', $ntSel) as $ntOne) {
                $ntOne = trim($ntOne);
                if ($ntOne === '' || $ntOne[0] === '@') continue;
                if (strpos($ntOne, 'tpl-' . $ntTheme) === false) $ntBad[] = $ntOne;
            }
        }
    }
    ok(count($ntBad) === 0, "$ntTheme: no unscoped selector (" . implode(' | ', array_slice($ntBad, 0, 4)) . ')');
}

section('blossom forks only the two cards, and nothing else');
/* It began CSS-only. The two card partials were added deliberately, for a
 * vertical hero-band layout that light's markup cannot be restyled into — but
 * the rest of the theme still inherits from light, so the fork surface stays
 * exactly two files and is pinned control-by-control below. */
$blPhp = array_map('basename', glob(TG_APP_ROOT . '/templates/blossom/*.php'));
sort($blPhp);
ok($blPhp === ['game_card.php', 'poll_card.php'],
   'blossom overrides the two cards only (' . implode(' ', $blPhp) . ')');
ok(count(glob(TG_APP_ROOT . '/templates/blossom/*/*')) === 1, 'and no image assets — the look is pure CSS');

section('glass reuses schematic-compact\'s strip, and stays identical to it');
/* Copied because tpl_file() resolves per theme and falls back only to light —
 * a theme cannot inherit another theme's partial. So the copy has to be
 * pinned, or the two diverge silently the first time the strip is edited. */
/* Compare CODE only: strip every comment through the tokeniser, so the two
 * files' explanatory headers (which SHOULD differ) do not register as drift,
 * while any real change to the markup does. */
$ntCode = function ($path) {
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
foreach (['game_card', 'poll_card'] as $ntPart) {
    $ntGlass = TG_APP_ROOT . '/templates/glass/' . $ntPart . '.php';
    $ntSc    = TG_APP_ROOT . '/templates/schematic-compact/' . $ntPart . '.php';
    ok(is_file($ntGlass), "glass ships $ntPart.php");

    $ntA = $ntCode($ntSc);
    $ntB = $ntCode($ntGlass);
    /* Lines present in one and not the other, either way round. */
    $ntDiff = array_merge(array_diff($ntA, $ntB), array_diff($ntB, $ntA));
    /* THE SANCTIONED DIVERGENCES:
     *   - the accent channel: schematic-compact keys it off the table number,
     *     glass off difficulty ($chan).
     *   - glass drops the numeric game-id chip (sc-id-num) from the ACTIVE
     *     card's identity block, on the game_card fork only — schematic-
     *     compact's numbered console look is what that chip belongs to, and
     *     glass keeps only the start time there. The archived state keeps its
     *     '—' placeholder in both themes, since that line is identical and
     *     never appears in the diff at all.
     * Anything else differing means the copy has rotted — which is the whole
     * reason this check exists, since nothing else would notice. */
    $ntUnexpected = [];
    foreach ($ntDiff as $ntLine) {
        if (strpos($ntLine, '$chan') !== false) continue;
        if ($ntPart === 'game_card' && strpos($ntLine, 'sc-id-num') !== false
            && strpos($ntLine, "str_pad((string)(int)\$g['id']") !== false) continue;
        $ntUnexpected[] = $ntLine;
    }
    ok(count($ntUnexpected) === 0,
       "glass's $ntPart differs from schematic-compact's only in the accent key ("
       . implode(' | ', array_slice($ntUnexpected, 0, 3)) . ')');
}

section('glass keys its accent to difficulty, not to the table');
/* The point of the change: a glass panel already carries a lot of colour, and
 * spending it on the table number duplicates the heading right above the list.
 * Spent on weight it answers "is there anything light here", which is the
 * question people arrive with. */
$ntGlassCard = file_get_contents(TG_APP_ROOT . '/templates/glass/game_card.php');
ok(preg_match('/\$chan = \$bucket;/', $ntGlassCard) === 1, 'the game strip takes its channel from the weight bucket');
$ntScCard = file_get_contents(TG_APP_ROOT . '/templates/schematic-compact/game_card.php');
ok(strpos($ntScCard, '$chan = $bucket;') === false, 'while schematic-compact still keys off the table');

/* The five channel colours therefore have to READ as a scale, and match the
 * weight cells inside the same strip — otherwise a strip and the cell in it
 * would state different things about one game. */
$ntGlassCss2 = file_get_contents(TG_APP_ROOT . '/templates/glass/css/style.css');
for ($ntN = 1; $ntN <= 5; $ntN++) {
    preg_match('/--ch' . $ntN . ':\s*(#[0-9a-f]{6})/i', $ntGlassCss2, $ntChan);
    preg_match('/\.sc-cell-weight\.weight-' . $ntN . ' \{ border-left-color: (#[0-9a-f]{6})/i', $ntGlassCss2, $ntCell);
    ok(isset($ntChan[1], $ntCell[1]) && strtolower($ntChan[1]) === strtolower($ntCell[1]),
       "channel $ntN matches the weight-$ntN colour exactly");
}
/* A poll has no weight, so it must NOT borrow a hue from that scale — it would
 * be claiming a difficulty the poll does not have. */
ok(preg_match('/\.tpl-glass \.sc-poll \{ --chan: var\(--ch-poll\)/', $ntGlassCss2) === 1,
   'a poll strip takes a colour from outside the difficulty scale');

section('glass buttons keep their own colour on hover');
/* They did not: .btn:hover set the whole `background`, and outranks
 * .btn-primary / .btn-danger on specificity — so hovering a red delete button
 * replaced its red with translucent white, which over a dark page reads as
 * near-black with a stray coloured border. The hue now lives in a custom
 * property the variants set, and hover only brightens the sheen on top. */
ok(preg_match('/\.tpl-glass \.btn \{[^}]*background-color: var\(--btn-face\)/s', $ntGlassCss2) === 1,
   'the face colour comes from a variable');
ok(preg_match('/\.tpl-glass \.btn:hover \{[^}]*background-image:/s', $ntGlassCss2) === 1,
   'and hover changes only the sheen');
ok(preg_match('/\.tpl-glass \.btn:hover \{[^}]*background-color:/s', $ntGlassCss2) === 0,
   'never the face colour, which is what wiped the variant colours');
foreach (['btn-primary', 'btn-danger'] as $ntVariant) {
    ok(preg_match('/\.tpl-glass \.' . $ntVariant . ' \{[^}]*--btn-face:/s', $ntGlassCss2) === 1,
       ".$ntVariant sets its own face colour");
}

section('blossom\'s two card kinds end the same way');
/* The game card put its edit/delete row at the bottom and the poll card at the
 * top, so the same controls moved depending on which card you were looking at. */
$ntBlPoll = file_get_contents(TG_APP_ROOT . '/templates/blossom/poll_card.php');
$ntActionsAt = strpos($ntBlPoll, 'poll-actions');
$ntOptionsAt = strpos($ntBlPoll, 'poll-options');
ok($ntActionsAt !== false && $ntOptionsAt !== false && $ntActionsAt > $ntOptionsAt,
   'the poll card\'s buttons now sit below its candidates');
ok(strpos($ntBlPoll, 'class="poll-actions bl-actions"') !== false,
   'sharing the game card\'s action-row class, so both look the same');
$ntBlCss2 = file_get_contents(TG_APP_ROOT . '/templates/blossom/css/style.css');
preg_match('/\.tpl-blossom \.game-card \{[^}]*box-shadow: ([^;]+);/s', $ntBlCss2, $ntGameShadow);
preg_match('/\.tpl-blossom \.poll-card \{[^}]*box-shadow: ([^;]+);/s', $ntBlCss2, $ntPollShadow);
ok(isset($ntGameShadow[1], $ntPollShadow[1]) && trim($ntGameShadow[1]) === trim($ntPollShadow[1]),
   'and both card kinds cast the same shadow');

section('admin tabs are less rounded on both themes');
foreach (['blossom', 'glass'] as $ntTheme2) {
    $ntCss2 = file_get_contents(TG_APP_ROOT . '/templates/' . $ntTheme2 . '/css/style.css');
    ok(preg_match('/\.tpl-' . $ntTheme2 . ' \.admin \.tab \{[^}]*border-radius: 25px 25px 0 0/s', $ntCss2) === 1,
       "$ntTheme2 uses a 25px admin tab radius");
}
/* The copy must still open in PHP mode. Dropping the leading <?php while
 * rewriting the header would print the whole comment block onto the page —
 * and it lints clean either way, so nothing else would catch it. */
foreach (['game_card', 'poll_card'] as $ntPart) {
    $ntSrc = file_get_contents(TG_APP_ROOT . '/templates/glass/' . $ntPart . '.php');
    ok(substr($ntSrc, 0, 5) === '<?php', "glass's $ntPart opens in PHP mode, not as text");
}

section('glass\'s fork keeps every control light\'s card has');
/* classic forked this file and silently lost its anti-bot field, which broke
 * commenting on that theme until someone noticed. */
$ntCard = file_get_contents(TG_APP_ROOT . '/templates/glass/game_card.php');
$ntControls = [
    'csrf_field()'             => 'the comment form CSRF token',
    'antibot_field()'          => 'the anti-bot field',
    'verify_can_show_buttons'  => 'the edit/delete visibility rule',
    'messaging_allowed()'      => 'the message envelopes',
    'can_signup()'             => 'the signup button rule',
    'signup_reserve'           => 'the reserve label',
    'bring_back.php'           => 'the bring-back link',
    'move_item.php'            => 'the admin move link',
    'manual_link('             => 'the rules link',
    'game_link('               => 'the BGG/custom link',
    "deleted_games_display() !== 'full'" => 'the deleted-display gate',
];
foreach ($ntControls as $ntNeedle => $ntLabel) {
    ok(strpos($ntCard, $ntNeedle) !== false, "glass keeps $ntLabel");
}

section('the strip renders as a strip, not as light\'s card');
tg_set_opt('default_template', 'glass');
options_load();
$ntGlassPage = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($ntGlassPage, 'sc-strip') !== false, 'glass renders the strip markup');
ok(strpos($ntGlassPage, 'sc-track') !== false, 'including the capacity track');
/* And the accent channel, which is computed per row — the thing CSS alone
 * could not do and the reason the file forks at all. */
ok(preg_match('/sc-chan-[1-5]/', $ntGlassPage) === 1, 'and the per-table colour channel');

tg_set_opt('default_template', 'blossom');
options_load();
$ntBlossomPage = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($ntBlossomPage, 'sc-strip') === false, 'blossom uses light\'s card markup, not the strip');
ok(strpos($ntBlossomPage, 'game-card') !== false, 'rendering the standard card');

section('both clear the readability floor');
/* Same check the chat and branding suites apply across every theme, asserted
 * here too so a change to these two sheets fails in their own file. */
$ntReadVars = function ($path) {
    $out = [];
    if (preg_match_all('/--([a-z0-9-]+)\s*:\s*([^;]+);/', file_get_contents($path), $m, PREG_SET_ORDER)) {
        foreach ($m as $one) $out[$one[1]] = trim($one[2]);
    }
    return $out;
};
$ntResolve = function ($vars, $name, $depth = 0) use (&$ntResolve) {
    if ($depth > 10 || !isset($vars[$name])) return null;
    $val = $vars[$name];
    if (preg_match('/var\(\s*--([a-z0-9-]+)/', $val, $m)) return $ntResolve($vars, $m[1], $depth + 1);
    return $val;
};
$ntLum = function ($hex) {
    if (!preg_match('/^#([0-9a-fA-F]{6})$/', trim($hex), $m)) return null;
    $c = [];
    for ($i = 0; $i < 3; $i++) {
        $v = hexdec(substr($m[1], $i * 2, 2)) / 255;
        $c[] = $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
    }
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$ntBase = $ntReadVars(TG_APP_ROOT . '/templates/light/css/style.css');
foreach (['blossom', 'glass'] as $ntTheme) {
    $ntVars = array_merge($ntBase, $ntReadVars(TG_APP_ROOT . '/templates/' . $ntTheme . '/css/style.css'));
    $ntSurface = $ntLum((string)$ntResolve($ntVars, 'surface'));
    foreach (['text' => 4.5, 'text-muted' => 4.5] as $ntWhich => $ntFloor) {
        $ntFg = $ntLum((string)$ntResolve($ntVars, $ntWhich));
        if ($ntSurface === null || $ntFg === null) { ok(false, "$ntTheme: could not resolve $ntWhich"); continue; }
        $hi = max($ntSurface, $ntFg);
        $lo = min($ntSurface, $ntFg);
        $ratio = ($hi + 0.05) / ($lo + 0.05);
        ok($ratio >= $ntFloor, "$ntTheme: $ntWhich on surface is " . round($ratio, 2) . ':1');
    }
}

section('blossom\'s tilt is a decoration, not a dependency');
/* The staggered rows are transforms on nth-child. They have to switch off on a
 * narrow screen (one column, nothing to stagger against) and for anyone who
 * asked for less motion — a tilted card is still perfectly readable, but a
 * page full of them is not what "reduce motion" means. */
$ntBlossomCss = file_get_contents(TG_APP_ROOT . '/templates/blossom/css/style.css');
ok(preg_match('/@media \(max-width: 860px\)[^@]*transform: none/s', $ntBlossomCss) === 1,
   'the stagger flattens on one column');
ok(preg_match('/prefers-reduced-motion[^@]*transform: none/s', $ntBlossomCss) === 1,
   'and for reduced-motion visitors');

section('glass degrades where the blur does not exist');
/* backdrop-filter is what makes this theme legible: the panels are translucent,
 * so without the blur the text sits straight on a busy gradient. A browser
 * lacking it must get opaque panels instead. */
$ntGlassCss = file_get_contents(TG_APP_ROOT . '/templates/glass/css/style.css');
ok(strpos($ntGlassCss, '@supports not ((backdrop-filter') !== false,
   'there is a no-backdrop-filter fallback');
ok(preg_match('/@supports not[^@]*background: rgba\(27, 37, 64, \.94\)/s', $ntGlassCss) === 1,
   'and it makes the panels opaque');
ok(substr_count($ntGlassCss, '-webkit-backdrop-filter') >= 5,
   'the prefixed property is carried alongside for Safari');

section('blossom\'s cards keep everything light\'s do');
/* The standing rule for every fork in this project, after classic silently
 * lost its anti-bot field and broke commenting for months. Checked by DIFFING
 * light's file rather than listing needles by hand: a control added to light
 * later is then missing here loudly, instead of passing because nobody thought
 * to add it to the list. */
$blKeys = function ($path) {
    $src = file_get_contents($path);
    return [
        preg_match_all("/t\('([a-z0-9_]+)'/", $src, $m) ? array_unique($m[1]) : [],
        preg_match_all('/(?:href|action)="([a-z_]+\.php)/', $src, $m2) ? array_unique($m2[1]) : [],
    ];
};
foreach (['game_card', 'poll_card'] as $blPart) {
    list($blLightKeys, $blLightHrefs) = $blKeys(TG_APP_ROOT . '/templates/light/' . $blPart . '.php');
    list($blThemeKeys, $blThemeHrefs) = $blKeys(TG_APP_ROOT . '/templates/blossom/' . $blPart . '.php');
    $blMissingKeys  = array_values(array_diff($blLightKeys, $blThemeKeys));
    $blMissingHrefs = array_values(array_diff($blLightHrefs, $blThemeHrefs));
    ok(count($blMissingKeys) === 0,
       "blossom's $blPart shows every label light's does (" . implode(' ', $blMissingKeys) . ')');
    ok(count($blMissingHrefs) === 0,
       "blossom's $blPart links everywhere light's does (" . implode(' ', $blMissingHrefs) . ')');
}
$blCard = file_get_contents(TG_APP_ROOT . '/templates/blossom/game_card.php');
foreach ([
    'csrf_field()'            => 'the comment CSRF token',
    'antibot_field()'         => 'the anti-bot field',
    'verify_can_show_buttons' => 'the edit/delete visibility rule',
    "deleted_games_display() !== 'full'" => 'the deleted-display gate',
] as $blNeedle => $blLabel) {
    ok(strpos($blCard, $blNeedle) !== false, "blossom's card keeps $blLabel");
}

section('the hero band appears only when there is art to show');
/* A manual game with no thumbnail would otherwise get an empty coloured box
 * where the picture should be — worse than no band at all. */
tg_set_opt('default_template', 'blossom');
tg_set_opt('default_language', 'en');
options_load();
db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('BlEvent',1,'bltok')");
$blEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($blEvent,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
$blDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($blEvent,$blDay,1)");
$blTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,weight,length_minutes,thumbnail)
        VALUES ($blTable,$blEvent,$blDay,'BlZArtem',4,'16:00',4.3,120,'https://example.invalid/i.jpg')");
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,weight,length_minutes)
        VALUES ($blTable,$blEvent,$blDay,'BlBezArtu',4,'18:00',2.1,60)");

$blPage = tg_get(0, 'index.php', ['day' => 1]);
preg_match_all('#<article class="game-card bl-card".*?</article>#s', $blPage, $blCards);
ok(count($blCards[0]) === 2, 'both games render as blossom cards');
$blByName = [];
foreach ($blCards[0] as $blOne) {
    /* Anchored on the exact class: 'game-name' also matches inside the
     * wrapping 'game-name-row', which captures whitespace instead of a name. */
    preg_match('/class="game-name"\s*>(?:<a[^>]*>)?([^<]*)/', $blOne, $blN);
    $blByName[trim($blN[1] ?? '')] = $blOne;
}
ok(substr_count($blByName['BlZArtem'] ?? '', 'class="bl-hero"') === 1, 'the game with art gets a hero band');
ok(substr_count($blByName['BlBezArtu'] ?? '', 'class="bl-hero"') === 0, 'the one without art gets none');
/* The badge moves onto the art when there is art, so it must never appear
 * twice on one card nor vanish from the other. */
ok(substr_count($blByName['BlZArtem'] ?? '', 'weight-badge') === 1, 'the art card shows its weight once');
ok(substr_count($blByName['BlBezArtu'] ?? '', 'weight-badge') === 1, 'and so does the plain one');

section('the card stripe follows whatever corner radius the card has');
/* It used to be a ::before bar with a FIXED radius, while each nth-child sets
 * its own asymmetric corners — so the bar matched exactly one card in four and
 * overhung the rest. As a background it is clipped by the card's own radius,
 * whatever that happens to be. */
$blCss = file_get_contents(TG_APP_ROOT . '/templates/blossom/css/style.css');
ok(strpos($blCss, '.tpl-blossom .game-card::before') === false, 'the separate stripe element is gone');
ok(preg_match('/\.tpl-blossom \.game-card \{[^}]*background-image: linear-gradient/s', $blCss) === 1,
   'the stripe is painted as a background instead');
ok(preg_match('/\.tpl-blossom \.game-card \{[^}]*background-size: 100% \d+px/s', $blCss) === 1,
   'sized to a band across the top');

section('tab text is not pushed into the corners');
/* The reported problem: a pill radius on a tall multi-line tab curves the
 * corners in through the text. Both themes now pad enough to clear it. */
foreach (['blossom' => '/\.tpl-blossom \.day-tab,\s*\.tpl-blossom \.event-tab \{[^}]*padding: ([0-9.]+)rem ([0-9.]+)rem/s',
          'glass'   => '/\.tpl-glass \.day-tab,\s*\.tpl-glass \.event-tab \{[^}]*padding: ([0-9.]+)rem ([0-9.]+)rem/s'] as $blTheme => $blRe) {
    $blThemeCss = file_get_contents(TG_APP_ROOT . '/templates/' . $blTheme . '/css/style.css');
    ok(preg_match($blRe, $blThemeCss, $blPad) === 1, "$blTheme sets its own tab padding");
    ok(isset($blPad[2]) && (float)$blPad[2] >= 1.2, "$blTheme pads the sides clear of the curve");
}
/* Each theme resolves the strip's underline differently, and both are valid:
 * glass drops the line so its pills float; blossom keeps the line and squares
 * the tabs' bottom corners so they sit ON it like real tabs. */
$blGlassCss = file_get_contents(TG_APP_ROOT . '/templates/glass/css/style.css');
ok(preg_match('/\.tpl-glass \.day-tabs,\s*\.tpl-glass \.event-tabs \{[^}]*border-bottom: none/s', $blGlassCss) === 1,
   'glass removes the rule under its floating pills');
ok(preg_match('/\.tpl-blossom \.day-tab,\s*\.tpl-blossom \.event-tab \{[^}]*border-radius: \d+px \d+px 0 0/s', $blCss) === 1,
   'blossom squares the bottom corners so the tabs meet the line');

tg_result();
