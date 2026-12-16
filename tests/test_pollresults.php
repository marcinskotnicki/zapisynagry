<?php
/* Showing who voted, and recording the final tally.
 *
 * Off by default: a poll is a small vote among people who know each other, and
 * publishing who wanted what is not something to switch on for a club without
 * asking.
 */
require __DIR__ . '/harness.php';
require_once TG_APP_ROOT . '/inc/polls.php';
tg_setup();

tg_set_opt('default_language', 'en');
tg_set_opt('allow_polls', '1');
options_load();

db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('PrEvent',1,'pr-tok')");
$prEv = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($prEv,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
$prDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($prEv,$prDay,1)");
$prTable = (int)db()->lastInsertId();

/* A poll with two candidates and votes spread across both. */
$prMake = function ($show) use ($prTable, $prEv, $prDay) {
    db_run("INSERT INTO polls (table_id, event_id, day_id, proposer_name, start_time, show_results, allow_others_add)
            VALUES (?,?,?,?,?,?,0)", [$prTable, $prEv, $prDay, 'PrMarcin', '17:00', $show]);
    $id = (int)db()->lastInsertId();
    foreach ([['PrAura', 2], ['PrBrass', 3]] as $cand) {
        db_run("INSERT INTO poll_games (poll_id, name, max_players, required_players, length_minutes, weight)
                VALUES (?,?,4,?,90,3)", [$id, $cand[0], $cand[1]]);
    }
    return $id;
};

section('off by default');
$prFresh = new PDO('sqlite::memory:');
$prFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$prCol = null;
foreach ($prFresh->query('PRAGMA table_info(polls)') as $prC) {
    if ($prC['name'] === 'show_results') $prCol = $prC;
}
ok($prCol !== null, 'the column exists');
ok((string)$prCol['dflt_value'] === '0', 'and a poll keeps its votes private unless asked');

section('who voted, while the poll runs');
$prPoll = $prMake(1);
$prCands = db_all('SELECT * FROM poll_games WHERE poll_id = ? ORDER BY id', [$prPoll]);
foreach ([['PrAla', 0], ['PrBartek', 0], ['PrCelina', 1]] as $prVote) {
    db_run('INSERT INTO poll_votes (poll_game_id, poll_id, name) VALUES (?,?,?)',
           [$prCands[$prVote[1]]['id'], $prPoll, $prVote[0]]);
}
$prFull = poll_full(db_one('SELECT * FROM polls WHERE id = ?', [$prPoll]));
ok($prFull['games'][0]['voters'] === ['PrAla', 'PrBartek'], 'each candidate carries its own voters');
ok($prFull['games'][1]['voters'] === ['PrCelina'], 'in the order they voted');
$prPage = tg_get(0, 'index.php', []);
ok(strpos($prPage, 'PrAla') !== false && strpos($prPage, 'PrCelina') !== false,
   'and the names appear on the poll card');
/* Labelled, and the label in its own span so it can be styled apart from the
 * names later without touching five forked templates again. */
ok(strpos($prPage, 'poll-opt-voters-label') !== false, 'behind a "votes:" label');
$prEn = require TG_APP_ROOT . '/languages/en.php';
ok(strpos($prPage, $prEn['poll_voters_label']) !== false, 'which reads as such');

/* NOT FETCHED AT ALL when it is off, rather than fetched and hidden: names left
 * sitting in the render data are names a template can leak by accident, and
 * this is the one part of a poll that is nobody else's business by default. */
$prQuiet = $prMake(0);
$prQCands = db_all('SELECT * FROM poll_games WHERE poll_id = ? ORDER BY id', [$prQuiet]);
db_run('INSERT INTO poll_votes (poll_game_id, poll_id, name) VALUES (?,?,?)',
       [$prQCands[0]['id'], $prQuiet, 'PrHidden']);
$prQFull = poll_full(db_one('SELECT * FROM polls WHERE id = ?', [$prQuiet]));
ok($prQFull['games'][0]['voters'] === [], 'with it off the names are never loaded');
ok(strpos(tg_get(0, 'index.php', []), 'PrHidden') === false, 'so they cannot reach the page');
/* The COUNT is still shown either way — that was always public, and hiding it
 * would change what the poll looks like rather than what it discloses. */
ok((int)$prQFull['games'][0]['votes'] === 1, 'while the vote count is unaffected');

section('the final tally, on the game the poll becomes');
poll_resolve_candidate(
    db_one('SELECT * FROM polls WHERE id = ?', [$prPoll]),
    db_one('SELECT * FROM poll_games WHERE id = ?', [$prCands[0]['id']]));
$prGame = (int)db_val('SELECT id FROM games ORDER BY id DESC LIMIT 1');
$prFirst = db_one('SELECT * FROM comments WHERE game_id = ? ORDER BY id LIMIT 1', [$prGame]);
ok($prFirst !== null, 'a comment is written');
/* Written as a COMMENT rather than into the game card because all fourteen
 * themes fork that card: a new field would be fourteen edits and fourteen
 * chances to get one wrong, for a few lines of text. */
ok(strpos($prFirst['comment'], 'PrAura') !== false && strpos($prFirst['comment'], 'PrBrass') !== false,
   'listing every candidate, not just the winner');
ok(preg_match('/PrAura\\D+2/', $prFirst['comment']) === 1, 'with its vote count');
/* Ordered by votes, so the result reads as a result. */
ok(strpos($prFirst['comment'], 'PrAura') < strpos($prFirst['comment'], 'PrBrass'),
   'most votes first');
/* THE HEADING LIVES IN THE NAME FIELD. A blank name left the templates
 * printing the separator that normally follows one, so the comment opened with
 * a stray ": " — and hiding that with CSS would have hidden it on every
 * ordinary comment too, since there is no class distinguishing this one.
 *
 * Putting the heading where a name goes fixes it without a special case in
 * fourteen forked templates: it reads as "Poll results: Aura — 2". */
/* Compared against t(), not a language file read by hand: the resolution runs
 * in this process with whatever language is loaded here, and hard-coding the
 * English wording made the test fail against perfectly correct Polish output. */
ok((string)$prFirst['name'] === t('poll_results_heading'),
   'the heading stands where a commenter name would');
/* And the body opens with a newline so the heading gets a line to itself: the
 * templates print the name and then the body on the same line, which ran the
 * first result straight on from "Poll results:". */
ok(substr((string)$prFirst['comment'], 0, 1) === "\n", 'with the results starting on the next line');
/* The heading carries NO colon of its own — the template adds one after the
 * name, and two would read as "Poll results::". */
ok(substr(t('poll_results_heading'), -1) !== ':', 'without a colon of its own');
/* Still nobody's: attributing it to the proposer would put words in their
 * mouth, and a real account would make it editable as theirs. */
ok($prFirst['user_id'] === null, 'and tied to no account');
/* Rendered, the stray separator is gone. */
$prRendered = tg_get(0, 'index.php', []);
ok(strpos($prRendered, '">:') === false, 'and nothing renders a bare leading colon');
/* FIRST in the thread: the discussion from the poll is moved across after it,
 * so the result heads the thread instead of being buried under it. */
$prSrc = file_get_contents(TG_APP_ROOT . '/inc/polls.php');
ok(strpos($prSrc, "poll_results_heading") < strpos($prSrc, 'FROM poll_comments WHERE poll_id'),
   'and written before the discussion is moved across, so it comes first');

/* Nothing at all when the proposer did not ask for it. */
$prBefore = (int)db_val('SELECT COUNT(*) FROM comments');
poll_resolve_candidate(
    db_one('SELECT * FROM polls WHERE id = ?', [$prQuiet]),
    db_one('SELECT * FROM poll_games WHERE id = ?', [$prQCands[0]['id']]));
ok((int)db_val('SELECT COUNT(*) FROM comments') === $prBefore,
   'a poll with it switched off records no tally');

section('every theme that forks the poll card shows them');
/* Five themes keep their own poll_card.php. The live names have to be added to
 * each — which is precisely why the final TALLY goes in a comment instead:
 * that renders everywhere from one place, and a fork cannot forget it. */
$prForks = glob(TG_APP_ROOT . '/templates/*/poll_card.php');
ok(count($prForks) > 1, 'fixture: the poll card really is forked');
$prMissing = [];
foreach ($prForks as $prF) {
    $prFsrc = file_get_contents($prF);
    if (strpos($prFsrc, 'poll-opt-voters') === false
     || strpos($prFsrc, 'poll-opt-voters-label') === false) {
        $prMissing[] = basename(dirname($prF));
    }
}
ok($prMissing === [], 'each fork renders the voters (' . implode(', ', $prMissing) . ')');
/* And each gates on the flag, so none of them leaks names from a poll whose
 * proposer did not ask for it. */
$prUngated = [];
foreach ($prForks as $prF) {
    $prSrcF = file_get_contents($prF);
    if (strpos($prSrcF, 'poll-opt-voters') === false) continue;
    if (strpos($prSrcF, "!empty(\$poll['show_results'])") === false) {
        $prUngated[] = basename(dirname($prF));
    }
}
ok($prUngated === [], 'and gates it on the setting (' . implode(', ', $prUngated) . ')');

section('the conclusion email says when');
/* Somebody at a club running several events may have voted in more than one
 * poll; "the game X is now scheduled" does not say which evening to turn up
 * for. */
$prNotify = file_get_contents(TG_APP_ROOT . '/inc/notify.php');
ok(strpos($prNotify, 'ntf_poll_body_when') !== false, 'a dated wording exists');
/* Falls back rather than producing a sentence with a hole in it, so a caller
 * with no date to give still sends something that reads properly. */
ok(strpos($prNotify, "\$when !== ''") !== false, 'used only when there is a date');
ok(strpos($prNotify, "t('ntf_poll_body', \$gameName)") !== false, 'with the shorter wording otherwise');
$prPollSrc = file_get_contents(TG_APP_ROOT . '/inc/polls.php');
/* Checked as "the date is the third argument", not as the exact call: the
 * resolver now also passes the new game's id, so the calendar links can go into
 * this email. Pinning the whole argument list would fail on every addition that
 * leaves the date exactly where it was. */
/* Two calls now — the voters', and the proposer's own copy with why it ended
 * — and both must carry the date. */
ok(preg_match_all('/notify_poll_concluded\(\$\w+, \$cand\[\'name\'\], \$whenText/', $prPollSrc) === 1
   && preg_match_all('/notify_poll_concluded\(\[\$proposerEmail\], \$cand\[\'name\'\], \$whenText/', $prPollSrc) === 1,
   'and the resolution passes it, to the voters and to the proposer');
/* Built defensively: a missing day row must not fatal on the way to sending. */
/* (The text is built by poll_when_text(), shared with the per-vote mails;
 * checked by behaviour rather than by its source line.) */
ok(tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/polls.php', true) . ';'
   . ' echo json_encode(poll_when_text(["day_id" => 999999, "start_time" => "18:00"]));') === '""',
   'defaulting to empty when the day is unknown');

section('the checkbox is on both forms');
foreach (['poll_main.php', 'edit_poll.php'] as $prTpl) {
    ok(strpos(file_get_contents(TG_APP_ROOT . '/templates/light/' . $prTpl), 'name="show_results"') !== false,
       "$prTpl offers it");
}
/* Independent of who may add candidates: the two settings answer different
 * questions, so this one is outside that block and offered either way. */
$prMainSrc = file_get_contents(TG_APP_ROOT . '/templates/light/poll_main.php');
ok(strpos($prMainSrc, 'field-show_results') > strpos($prMainSrc, '<?php endif; ?>'),
   'and does not depend on the allow-others setting');

tg_result();
