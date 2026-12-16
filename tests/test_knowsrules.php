<?php
/* "Do you know the rules?" has no default any more.
 *
 * The first option in the list was "I know the rules", and a missing answer was
 * ALSO stored as that. So anyone who skipped the question was recorded as
 * knowing the game — and the person bringing it prepared to teach nobody.
 *
 * The two mistakes are not equal. Someone wrongly marked "does not know" costs
 * a few minutes of explanation they did not need; someone wrongly marked
 * "knows" can leave a table unable to start. So nothing is pre-selected, the
 * browser will not submit the form without a choice, and the server refuses it
 * too — the last one matters, because `required` is only a suggestion. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('KrEv',1,'krtok')");
$krEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($krEvent,1,'" . date('Y-m-d', time() + 30 * 86400) . "','10:00','22:00')");
$krDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($krEvent,$krDay,1)");
$krTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,length_minutes,start_time,max_players)
        VALUES ($krTable,$krEvent,$krDay,'KrGame',60,'12:00',6)");
$krGame = (int)db()->lastInsertId();

section('the name box asks for a name or a nick');
/* Consistent with the add-game form's wording. */
ok(t('signup_name') === (lang_current() === 'pl' ? 'Imię / nick' : 'Name / nickname'),
   'the sign-up label reads "name / nick"');

section('nothing is chosen until the player chooses');
$krForm = tg_get(0, 'sign_up.php', ['game' => $krGame]);
ok(strpos($krForm, 'name="knows" required') !== false, 'the question is required');
ok(preg_match('/<option value="" disabled selected>/', $krForm) === 1,
   'the placeholder is what shows at first');
/* The key regression: "I know the rules" must not be the pre-selected answer.
 * Matched on the value, since it is the first real option. */
ok(preg_match('/<option value="0" selected>/', $krForm) === 0,
   '"I know the rules" is no longer pre-selected');

section('the server refuses an unanswered question');
/* A browser that ignores `required`, or a hand-built POST, must not fall back
 * to the optimistic answer this used to assume. */
$krRefused = tg_page(0, 'sign_up.php', ['game' => $krGame],
                     ['game' => $krGame, 'name' => 'KrSkipper']);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE name = 'KrSkipper'") === 0,
   'a sign-up without an answer is not stored');
ok(strpos($krRefused, e(t('error_knows_required'))) !== false, 'and the player is told why');
/* Nonsense is not an answer either — it used to be clamped into range, which
 * turned garbage into a real answer. */
tg_page(0, 'sign_up.php', ['game' => $krGame], ['game' => $krGame, 'name' => 'KrGarbage', 'knows' => '9']);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE name = 'KrGarbage'") === 0,
   'an out-of-range answer is refused, not clamped into a real one');

section('each real answer is stored as given');
foreach ([0 => 'KrKnows', 1 => 'KrSomewhat', 2 => 'KrNotAtAll'] as $krCode => $krName) {
    tg_page(0, 'sign_up.php', ['game' => $krGame],
            ['game' => $krGame, 'name' => $krName, 'knows' => (string)$krCode]);
    ok((int)db_val("SELECT knows_rules FROM players WHERE name = ?", [$krName]) === $krCode,
       $krName . ' is stored as ' . $krCode);
}

section('a mistake elsewhere keeps the answer that was given');
/* If the name is missing the form comes back — with the rules answer still
 * chosen, rather than reset to the placeholder the player already got past. */
$krRetry = tg_page(0, 'sign_up.php', ['game' => $krGame],
                   ['game' => $krGame, 'name' => '', 'knows' => '2']);
ok(preg_match('/<option value="2" selected>/', $krRetry) === 1, 'their answer is still selected');
ok(preg_match('/<option value="" disabled selected>/', $krRetry) === 0,
   'and the placeholder is not');

section('voting asks the same way');
/* A vote also signs the person up for the game if it wins, so the same
 * question carries the same weight there. */
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time) VALUES (?,?,?,'KrProp','18:00')",
       [$krTable, $krEvent, $krDay]);
$krPoll = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players)
        VALUES (?,'KrOption',60,2,4,4)", [$krPoll]);
$krOpt = (int)db()->lastInsertId();
tg_set_opt('allow_polls', '1'); options_load();
$krVoteForm = tg_get(0, 'vote.php', ['poll_game' => $krOpt]);
ok(preg_match('/<option value="" disabled selected>/', $krVoteForm) === 1,
   'the vote form starts with nothing chosen');
tg_page(0, 'vote.php', ['poll_game' => $krOpt], ['poll_game' => $krOpt, 'name' => 'KrVoteSkip']);
ok((int)db_val("SELECT COUNT(*) FROM poll_votes WHERE name = 'KrVoteSkip'") === 0,
   'and a vote without an answer is refused');
tg_page(0, 'vote.php', ['poll_game' => $krOpt], ['poll_game' => $krOpt, 'name' => 'KrVoter', 'knows' => '1']);
ok((int)db_val("SELECT knows_rules FROM poll_votes WHERE name = 'KrVoter'") === 1,
   'while one with an answer goes through');

section('the helper says exactly what counts');
ok(knows_from_post([]) === null, 'no field is no answer');
ok(knows_from_post(['knows' => '']) === null, 'the placeholder is no answer');
ok(knows_from_post(['knows' => '0']) === 0, '"0" is a real answer, not an absent one');
ok(knows_from_post(['knows' => '3']) === null, 'and anything out of range is no answer');

tg_result();
