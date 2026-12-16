<?php
/* The classic theme overrides game_card.php but NOT poll_card.php, so the two
 * cards drift apart easily — which is exactly what happened to the "add comment"
 * button (a pill on games, a plain link on polls). These tests pin the two
 * together: same class in the markup, one set of rules in the stylesheet. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Klasyk',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();

// One real game and one real poll on the same table, so a single page render
// puts both cards side by side exactly as a visitor sees them.
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($tableId,$eventId,$dayId,'Tzolk''in',4,'16:00',120,0,3.5)");
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Ala',$adminId,'18:00',0,1)");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($pollId,'Alfa',3,4,90,2)");

tg_set_opt('allow_discussions', '1');
tg_set_opt('default_template', 'classic');

$page = tg_get($adminId, 'index.php', ['day' => 1]);
ok(strpos($page, 'tpl-classic') !== false, 'the classic theme is actually rendering');
ok(strpos($page, 'game-card') !== false && strpos($page, 'poll-card') !== false,
   'both a game card and a poll card are on the page');

section('the add-comment button is the same control on both cards');
ok(substr_count($page, 'class="comment-add"') === 2,
   'both cards use the shared .comment-add class');
ok(strpos($page, 'gc-addcomment') === false,
   'the old game-card-only class is gone from the markup');

/* The visible caption must match too — the "+" used to be hardcoded into the
 * game card's markup only, which is half of why they looked different. */
preg_match_all('/<summary>(.*?)<\/summary>/s', $page, $m);
$summaries = array_map('trim', $m[1]);
ok(count($summaries) >= 2, 'both comment boxes render a summary');
ok(count(array_unique($summaries)) === 1,
   'the two captions are identical (no stray "+" on one of them)');
ok(strpos($page, '+ ') === false || strpos($summaries[0], '+') === false,
   'the "+" is not baked into the markup any more');

section('both cards post to the same place with the right target');
ok(preg_match('/<input type="hidden" name="game" value="' . $gameId . '">/', $page) === 1,
   'the game card comment form carries its game id');
ok(preg_match('/<input type="hidden" name="poll" value="' . $pollId . '">/', $page) === 1,
   'the poll card comment form carries its poll id');

section('the stylesheet drives both cards from one rule');
$css = file_get_contents(TG_APP_ROOT . '/templates/classic/css/style.css');
ok(strpos($css, 'gc-addcomment') === false,
   'no orphaned .gc-addcomment rules left behind');
ok(strpos($css, '.tpl-classic .comment-add summary') !== false,
   'the pill is styled on the shared class');
ok(strpos($css, '.tpl-classic .comment-add summary::before') !== false,
   'and the theme\'s "+" comes from CSS, so it reaches both cards');

section('the poll card borrows the game card\'s shell');
foreach ([
    '.tpl-classic .poll-card'            => 'the poll card is themed',
    '--gc-dark-1'                        => 'it reuses the game card gradient variables',
    '.tpl-classic .poll-option'          => 'candidate rows are themed',
    '.tpl-classic .poll-card .btn-small' => 'its buttons are themed like the game card tabs',
] as $needle => $label) {
    ok(strpos($css, $needle) !== false, $label);
}
/* Only the ACTIVE theme's stylesheet is ever linked, so an unscoped rule here
 * can't actually reach light or dark today — but the file's own convention is
 * to prefix everything with .tpl-classic, and keeping to it means these rules
 * stay correct if the sheet is ever loaded alongside another. */
$leaks = [];
foreach (explode("\n", $css) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '/' || $line[0] === '*' || strpos($line, '{') === false) continue;
    $sel = trim(strstr($line, '{', true));
    if (strpos($sel, 'poll') !== false && strpos($sel, '.tpl-classic') === false) $leaks[] = $sel;
}
ok(count($leaks) === 0, 'every poll rule keeps the .tpl-classic prefix (stray: ' . implode(' | ', $leaks) . ')');

section('the poll tag no longer imitates the delete button');
ok(strpos($css, '.tpl-classic .poll-tag') !== false, 'the tag is restyled for classic');
$tagRule = substr($css, strpos($css, '.tpl-classic .poll-tag'));
$tagRule = substr($tagRule, 0, strpos($tagRule, '}'));
ok(strpos($tagRule, 'var(--gc-red)') === false,
   'it no longer uses the same red as the game card DELETE tab');
ok(strpos($tagRule, 'background: black') !== false,
   'it now reads as a full-width black caption bar rather than a red pill');
ok(strpos($tagRule, 'width:100%') !== false || strpos($tagRule, 'width: 100%') !== false,
   'and spans the card, distinguishing it further from the small button pills');
/* Position is now structural rather than a classic-only override: the tag is
 * last in .poll-head and pushed right by the shared rule, and the buttons live
 * in their own .poll-actions row below. */
ok(strpos($css, '.tpl-classic .poll-actions') !== false,
   'the buttons have their own row, styled like the game card tabs');
$lightCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\.poll-tag \{[^}]*margin-left: auto/', $lightCss) === 1,
   'the tag is pushed to the right-hand end of its row');
ok(strpos($lightCss, '.poll-end-btn { margin-left: auto; }') === false,
   'the old auto margin on "end voting" is gone (it would shove the row right)');

section('two rows: buttons on top, details underneath');
ok(strpos($page, 'class="poll-head"') !== false && strpos($page, 'class="poll-actions"') !== false,
   'both rows are rendered');
ok(strpos($page, 'class="poll-actions"') < strpos($page, 'class="poll-head"'),
   'the actions row comes first in the markup');
$head    = substr($page, strpos($page, 'class="poll-head"'));
$head    = substr($head, 0, strpos($head, '</div>'));
$actions = substr($page, strpos($page, 'class="poll-actions"'));
$actions = substr($actions, 0, strpos($actions, '</div>'));
ok(strpos($head, 'poll-tag') !== false, 'the tag is on the first row');
ok(strpos($head, 'game-time') !== false, 'alongside the start time');
ok(strpos($head, 'delete_poll.php') === false && strpos($head, 'edit_poll.php') === false,
   'and no buttons share that row with it');
ok(strpos($actions, 'delete_poll.php') !== false && strpos($actions, 'edit_poll.php') !== false,
   'the buttons are on the second row');
/* Delete must come first from the left, mirroring the game card's tab order. */
ok(strpos($actions, 'delete_poll.php') < strpos($actions, 'edit_poll.php'),
   'delete is the leftmost button');
ok(strpos($head, 'poll_owner') !== false || strpos($page, 'poll_owner') === false,
   "the proposer's own envelope stays next to their name");

/* The row must not render at all when it would be empty, or every card gets a
 * stray gap. A guest can't edit/delete this account-owned poll, and messaging
 * is off in this fixture, so there is nothing for them to see. */
$guestPage = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($guestPage, 'poll-card') !== false, 'a guest still sees the poll card');
ok(strpos($guestPage, 'poll-actions') === false,
   'but no empty actions row is emitted when they have no buttons');

section('candidates carry a vote progress bar');
/* Give the fixture's candidate some votes so the bar has something to show, and
 * add two more to cover empty and over-subscribed. */
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($pollId,'Polowa',4,6,90,2)");
$half = (int)db()->lastInsertId();
for ($i = 0; $i < 2; $i++) {
    db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules) VALUES (?,?,?,?,0)",
           [$half, $pollId, "V$i", "v$i@t.pl"]);
}
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($pollId,'Pelna',2,6,90,2)");
$fullCand = (int)db()->lastInsertId();
for ($i = 0; $i < 5; $i++) {   // deliberately MORE votes than required
    db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules) VALUES (?,?,?,?,0)",
           [$fullCand, $pollId, "W$i", "w$i@t.pl"]);
}

$bars = tg_get($adminId, 'index.php', ['day' => 1]);
preg_match_all('/poll-opt-name">([^<]*)<.*?(poll-opt-bar[^"]*)"[^>]*><span style="width: (\d+)%/s', $bars, $m, PREG_SET_ORDER);
$byName = [];
foreach ($m as $r) { $byName[$r[1]] = ['cls' => $r[2], 'pct' => (int)$r[3]]; }

ok(count($byName) === 3, 'every candidate gets a bar');
ok(($byName['Alfa']['pct'] ?? null) === 0, 'no votes -> empty bar');
ok(($byName['Polowa']['pct'] ?? null) === 50, '2 of 4 votes -> half full');
ok(($byName['Pelna']['pct'] ?? null) === 100, '5 of 2 votes is capped at 100%, not 250%');
ok(strpos($byName['Pelna']['cls'] ?? '', 'is-full') !== false,
   'a candidate that met its threshold is marked full');
ok(strpos($byName['Polowa']['cls'] ?? '', 'is-full') === false,
   'one that has not is not');
ok(strpos($bars, 'poll-opt-bar') !== false && strpos($bars, 'aria-hidden="true"') !== false,
   'the bar is hidden from screen readers (the votes text already says it)');
ok(strpos($css, '.tpl-classic .poll-opt-bar') !== false, 'classic themes the bar for its light rows');
ok(preg_match('/\.tpl-classic \.poll-opt-bar > span \{[^}]*var\(--gc-red\)/', $css) === 1,
   'the fill uses the theme accent red, not a near-black that blends into the row');
ok(preg_match('/\.tpl-classic \.poll-opt-bar\.is-full > span \{[^}]*var\(--gc-green\)/', $css) === 1,
   'and a met threshold still switches it to green');

section('the tag is a little larger than it was');
ok(preg_match('/\.tpl-classic \.poll-tag \{[^}]*font-size: 0\.72rem/', $css) === 1,
   'classic tag bumped to 0.72rem');
ok(preg_match('/\.poll-tag \{[^}]*font-size: 0\.85rem/', $lightCss) === 1,
   'light tag bumped to 0.85rem');

section('the comment button is centred and the card has bottom padding');
ok(strpos($css, '.tpl-classic .poll-card .discussion { text-align: center; }') !== false,
   'the poll discussion block is centred like .gc-info');
ok(preg_match('/\.tpl-classic \.comment-add \{[^}]*padding-bottom: 0\.6rem/', $css) === 1,
   'the pill leaves the same 0.6rem below it that the game card does');
ok(preg_match('/\.tpl-classic \.comment-add form \{[^}]*text-align: left/', $css) === 1,
   'but the form inside stays left-aligned');

section('candidates show their own details under the name');
/* Give the two extra candidates distinguishable stats: one with a language and
 * a heavy weight, one lighter and with none. */
db_run("UPDATE poll_games SET weight=4.3, length_minutes=150, language='polska' WHERE poll_id=$pollId AND name='Polowa'");
db_run("UPDATE poll_games SET weight=1.2, length_minutes=90, language=NULL WHERE poll_id=$pollId AND name='Pelna'");
$meta = tg_get($adminId, 'index.php', ['day' => 1]);

ok(substr_count($meta, 'class="poll-opt-meta"') === 3, 'every candidate gets a details line');
ok(strpos($meta, 'class="poll-opt-main"') !== false,
   'the name and its details share one column, so the votes stay right');
ok(strpos($meta, 'weight-badge weight-4') !== false,
   'a 4.3 weight lands in the 4 colour bucket');
ok(strpos($meta, 'weight-badge weight-1') !== false, 'a 1.2 weight lands in bucket 1');
ok(strpos($meta, '150 min') !== false || strpos($meta, '150') !== false, 'the length is shown');
ok(strpos($meta, 'poll-opt-lang') !== false, 'a language version is shown when set');
ok(substr_count($meta, 'poll-opt-lang') === 1,
   'and omitted entirely for a candidate without one');
/* Colour buckets come from the game card's own classes, so the two agree. */
ok(strpos($lightCss, '.weight-4 {') !== false && strpos($lightCss, '.weight-1 {') !== false,
   'the badge reuses the shared weight colours rather than inventing its own');

section('classic swaps the clock glyph for a word');
ok(preg_match('/<span class="game-time" data-label="[^"]+"/', $meta) === 1,
   'the start time carries the label the theme needs');
ok(strpos($css, '.tpl-classic .poll-card .game-time::before') !== false,
   'classic overrides the pseudo-element');
$before = substr($css, strpos($css, '.tpl-classic .poll-card .game-time::before'));
$before = substr($before, 0, strpos($before, '}'));
ok(strpos($before, 'attr(data-label)') !== false,
   'using the translated label rather than a hardcoded string');
ok(strpos($lightCss, ".game-time:before {content: '") !== false,
   'while the base theme keeps its clock icon');

section('the classic game card shows game length');
ok(preg_match('/gc-row">[^<]*:\s*<strong>\s*120 min/', $meta) === 1
   || strpos($meta, '120 min') !== false,
   'length appears as a band, like the other two themes already had');
$startPos  = strpos($meta, 'gc-band gc-row');
ok($startPos !== false, 'the classic bands render');

section('the light theme is untouched');
tg_set_opt('default_template', 'light');
$light = tg_get($adminId, 'index.php', ['day' => 1]);
ok(strpos($light, 'tpl-classic') === false, 'light theme renders without the classic class');
ok(substr_count($light, 'class="comment-add"') === 2,
   'light already used one class for both, and still does');

tg_result();
