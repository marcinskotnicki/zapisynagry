<?php
/* Restricting a poll to the proposer's own library.
 *
 * A proposer who lets others add candidates can also say those candidates must
 * come from THEIR library — useful when the poll is "pick which of my games we
 * play", and the alternative is people proposing games nobody has.
 */
require __DIR__ . '/harness.php';
require_once TG_APP_ROOT . '/inc/polls.php';
tg_setup();

tg_set_opt('default_language', 'en');
tg_set_opt('allow_polls', '1');
tg_set_opt('club_library', '1');
tg_set_opt('club_shelf', '1');
tg_set_opt('club_shelf_pick', '1');
tg_set_opt('bgg_api_code', 'test-bgg-code');
tg_set_opt('allow_unregistered_add_games', '1');
tg_set_opt('verification_method', 'email_code');
options_load();

db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('plown@t.pl','x','PlOwner')");
$plOwner = (int)db()->lastInsertId();
db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('ploth@t.pl','x','PlOther')");
$plOther = (int)db()->lastInsertId();
library_add($plOwner, ['name' => 'PlOwnerGame']);
library_add($plOther, ['name' => 'PlOtherGame']);
club_shelf_add(['name' => 'PlClubGame']);

db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('PlEvent',1,'pl-tok')");
$plEv = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($plEv,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
$plDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($plEv,$plDay,1)");
$plTable = (int)db()->lastInsertId();

$plMakePoll = function ($restrict, $allowOthers = 1) use ($plTable, $plEv, $plDay, $plOwner) {
    db_run("INSERT INTO polls (table_id, event_id, day_id, proposer_name, proposer_user_id,
            proposer_email, start_time, allow_others_add, others_from_library)
            VALUES (?,?,?,?,?,?,?,?,?)",
           [$plTable, $plEv, $plDay, 'PlOwner', $plOwner, 'plown@t.pl', '17:00', $allowOthers, $restrict]);
    return (int)db()->lastInsertId();
};

section('off by default, and only where it means something');
$plFresh = new PDO('sqlite::memory:');
$plFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$plCol = null;
foreach ($plFresh->query('PRAGMA table_info(polls)') as $plC) {
    if ($plC['name'] === 'others_from_library') $plCol = $plC;
}
ok($plCol !== null && (string)$plCol['dflt_value'] === '0', 'a poll is unrestricted unless asked');

$plPoll = $plMakePoll(1);
ok(poll_others_from_library(db_one('SELECT * FROM polls WHERE id = ?', [$plPoll])) === true,
   'the restriction applies when set');
/* Restricting a door nobody may use says nothing. */
$plNoOthers = $plMakePoll(1, 0);
ok(poll_others_from_library(db_one('SELECT * FROM polls WHERE id = ?', [$plNoOthers])) === false,
   'but not when nobody else may add at all');
/* A library emptied AFTER the poll was made would leave everybody with nothing
 * to pick, which reads as the site being broken rather than as a rule — so
 * this is checked live, not trusted from the poll row. */
db_run('DELETE FROM library_games WHERE user_id = ?', [$plOwner]);
ok(poll_others_from_library(db_one('SELECT * FROM polls WHERE id = ?', [$plPoll])) === false,
   'nor once the proposer has emptied their library');
library_add($plOwner, ['name' => 'PlOwnerGame']);
ok(poll_others_from_library(db_one('SELECT * FROM polls WHERE id = ?', [$plPoll])) === true,
   'and it applies again once there is something to pick');
/* A poll proposed by a guest has no library to draw on. */
ok(poll_can_restrict_to_library(['proposer_user_id' => null], 0) === false,
   'a poll with no account behind it cannot be restricted');
ok(poll_can_restrict_to_library(null, $plOwner) === true, 'while a member with a library can');

section('what everybody else is offered');
$plSid = 'plothersess';
tg_page($plOther, 'add_poll_game.php', ['poll' => $plPoll], ['action' => 'start'], $plSid);
$plGate = tg_get($plOther, 'add_poll_game.php', [], $plSid);
ok(strpos($plGate, 'value="mine"') !== false, 'the library route is offered');
ok(strpos($plGate, 'value="bgg"') === false, 'searching BoardGameGeek is not');
ok(strpos($plGate, 'value="club"') === false, 'nor the club shelf');
ok(strpos($plGate, 'value="manual"') === false, 'nor typing one in by hand');

/* WHOSE library it reads. Reading the visitor's would let anybody add anything
 * by first putting it in their own list, which would undo the whole setting. */
$plList = tg_page($plOther, 'add_poll_game.php', [], ['go' => 'mine'], $plSid);
ok(strpos($plList, 'PlOwnerGame') !== false, "and it is the PROPOSER's library they see");
ok(strpos($plList, 'PlOtherGame') === false, 'not their own');

/* REFUSED, not merely hidden: every other route is a plain GET or POST that
 * anybody could type, so hiding the buttons would only make them harder to
 * find. */
ok(strlen(tg_page($plOther, 'add_poll_game.php', [], ['go' => 'bgg'], $plSid)) === 0,
   'asking for the BGG route anyway is refused');
ok(strlen(tg_page($plOther, 'add_poll_game.php', [], ['go' => 'manual'], $plSid)) === 0,
   'and so is asking for the manual one');

section('the wording names whose library it is');
/* "Add from my library" is plainly wrong to everyone but the proposer when the
 * games belong to somebody else — the button and the heading both say whose. */
$plEn = require TG_APP_ROOT . '/languages/en.php';
/* Escaped for comparison: the English wording contains an apostrophe, which
 * comes out as &#039; in the page — a raw comparison silently never matches. */
ok(strpos($plGate, htmlspecialchars(sprintf($plEn['addgame_from_owner'], 'PlOwner'), ENT_QUOTES, 'UTF-8')) !== false,
   'the button names the proposer');
ok(strpos($plGate, $plEn['addgame_from_own']) === false, 'and does not call it theirs');
ok(strpos($plList, htmlspecialchars(sprintf($plEn['addgame_owner_title'], 'PlOwner'), ENT_QUOTES, 'UTF-8')) !== false,
   'as does the heading over the list');

section('the proposer is not restricted by their own rule');
/* It is their poll and their library; the setting shapes what OTHERS may add. */
$plOwnSid = 'plownsess';
tg_page($plOwner, 'add_poll_game.php', ['poll' => $plPoll], ['action' => 'start'], $plOwnSid);
$plOwnGate = tg_get($plOwner, 'add_poll_game.php', [], $plOwnSid);
ok(strpos($plOwnGate, 'value="mine"') !== false, 'they still see their library');
ok(strpos($plOwnGate, 'value="bgg"') !== false, 'and BoardGameGeek');
ok(strpos($plOwnGate, 'value="manual"') !== false, 'and the manual route');
ok(strlen(tg_page($plOwner, 'add_poll_game.php', [], ['go' => 'manual'], $plOwnSid)) > 0,
   'and can actually use it');

ok(strpos($plOwnGate, $plEn['addgame_from_own']) !== false,
   'and for them it really is "my library"');

section('an unrestricted poll is unchanged');
$plOpen = $plMakePoll(0);
$plOpenSid = 'plopensess';
tg_page($plOther, 'add_poll_game.php', ['poll' => $plOpen], ['action' => 'start'], $plOpenSid);
$plOpenGate = tg_get($plOther, 'add_poll_game.php', [], $plOpenSid);
ok(strpos($plOpenGate, 'value="bgg"') !== false, 'everyone still gets every route');
ok(strpos($plOpenGate, 'value="manual"') !== false, 'including the manual one');
/* And their OWN library, since nothing is being restricted here. */
$plOpenList = tg_page($plOther, 'add_poll_game.php', [], ['go' => 'mine'], $plOpenSid);
ok(strpos($plOpenList, 'PlOtherGame') !== false, 'reading their own library, not the proposer\'s');

section('the wording on the picker itself');
/* "Pick a game the club owns" was the borrowed wording; neither library is the
 * club's, and one of them is not even the visitor's. */
$plEnW = require TG_APP_ROOT . '/languages/en.php';
ok(strpos($plList, htmlspecialchars($plEnW['addgame_owner_intro'], ENT_QUOTES, 'UTF-8')) !== false,
   "somebody else's library says the game belongs to that player");
ok(strpos($plList, htmlspecialchars($plEnW['addgame_club_intro'], ENT_QUOTES, 'UTF-8')) === false,
   'and not that the club owns it');
$plOwnList = tg_page($plOwner, 'add_game.php', ['table' => $plTable], ['go' => 'mine']);
ok(strpos($plOwnList, htmlspecialchars($plEnW['addgame_own_intro'], ENT_QUOTES, 'UTF-8')) !== false,
   'while your own library says you own it');

section('the dependent checkbox follows its master');
/* Restricting what others may add says nothing when nobody else may add — so
 * the box is hidden until the setting above it is ticked. */
$plJs = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
ok(strpos($plJs, 'initPollOthersLibrary();') !== false, 'the handler is initialised');
ok(strpos($plJs, "input[name=\"allow_others\"]") !== false, 'and watches the setting it depends on');
/* Unticked as well as hidden: a box nobody can see must not go on carrying a
 * choice that was made and then reversed. */
ok(strpos($plJs, 'if (!master.checked) check.checked = false;') !== false,
   'clearing it when hidden');
/* AND THE SERVER DOES NOT TRUST ANY OF THAT — poll_others_from_library()
 * checks allow_others_add itself, whatever the form sent. */
ok(poll_others_from_library(db_one('SELECT * FROM polls WHERE id = ?', [$plNoOthers])) === false,
   'while the server refuses the combination regardless of the form');

section('the checkbox');
foreach (['poll_main.php', 'edit_poll.php'] as $plTpl) {
    ok(strpos(file_get_contents(TG_APP_ROOT . '/templates/light/' . $plTpl), 'name="others_library"') !== false,
       "$plTpl offers it");
}
/* Nested under "let others add": on its own it would restrict nothing. */
$plMainSrc = file_get_contents(TG_APP_ROOT . '/templates/light/poll_main.php');
ok(strpos($plMainSrc, 'field-others_library') > strpos($plMainSrc, 'field-allow_others'),
   'nested under the setting it depends on');

tg_result();
