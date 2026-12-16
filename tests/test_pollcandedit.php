<?php
/* Editing a candidate game that is already in a live poll.
 *
 * Adding and removing options existed; changing one did not, so a proposer who
 * set the player count wrong had to delete the option (losing its votes) and
 * add it again. The editor reuses the very form the option was added with, so
 * the two can never offer different fields.
 *
 * The guard is the poll's OWNER-level one (poll_can_manage): proposer, admin,
 * or somebody who passed the poll's verification challenge this session. It is
 * deliberately tighter than the guard for ADDING — "let others add games" lets
 * a passer-by contribute an option, and must not let them rewrite one that has
 * already been voted on. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/polls.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('pcadm@t.pl','x','PcAdmin',1)");
$pcAdmin = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('pcown@t.pl','x','PcOwner',0)");
$pcOwner = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('pcoth@t.pl','x','PcOther',0)");
$pcOther = (int)db()->lastInsertId();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('PcEv',1,'pctok')");
$pcEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($pcEvent,'1','2026-08-01','10:00','22:00')");
$pcDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($pcEvent,$pcDay,1)");
$pcTable = (int)db()->lastInsertId();

/** A poll owned by $pcOwner, with two candidates. */
function pc_make_poll($tableId, $eventId, $dayId, $ownerId, $allowOthers = 0) {
    db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_email,proposer_user_id,start_time,explain_rules,add_self,allow_others_add)
            VALUES (?,?,?,'PcOwner','pcown@t.pl',?,'14:00',0,0,?)",
           [$tableId, $eventId, $dayId, $ownerId, $allowOthers]);
    $pid = (int)db()->lastInsertId();
    foreach ([['PcAlfa', 3, 4], ['PcBeta', 3, 4]] as [$n, $req, $max]) {
        db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players)
                VALUES (?,?,60,2,?,?)", [$pid, $n, $max, $req]);
    }
    return $pid;
}

$pcPoll  = pc_make_poll($pcTable, $pcEvent, $pcDay, $pcOwner);
$pcCands = db_all("SELECT * FROM poll_games WHERE poll_id = $pcPoll ORDER BY id");
$pcAlfa  = (int)$pcCands[0]['id'];
$pcBeta  = (int)$pcCands[1]['id'];

section('the poll editor offers an edit link per candidate');
$pcEdit = tg_get($pcOwner, 'edit_poll.php', ['poll' => $pcPoll]);
ok(strpos($pcEdit, 'edit=' . $pcAlfa) !== false, 'the first option has an edit link');
ok(strpos($pcEdit, 'edit=' . $pcBeta) !== false, 'and so does the second');

section('the editor opens prefilled from the stored row');
$pcForm = tg_get($pcOwner, 'add_poll_game.php', ['poll' => $pcPoll, 'edit' => $pcAlfa]);
ok(strpos($pcForm, 'value="PcAlfa"') !== false, 'the name is prefilled');
ok(strpos($pcForm, 'name="edit_cand"') !== false, 'the form carries the row it will update');
ok(strpos($pcForm, 'name="required_players"') !== false, 'and offers the same fields as adding');
ok(strpos($pcForm, 'name="max_players"') !== false, 'including the player count');

section('saving changes that row, and only that row');
tg_page($pcOwner, 'add_poll_game.php', ['poll' => $pcPoll],
        ['mode' => 'save', 'edit_cand' => $pcAlfa, 'table' => $pcTable,
         'name' => 'PcAlfa Renamed', 'length_minutes' => 90, 'weight' => 3,
         'max_players' => 6, 'required_players' => 5, 'source' => 'manual']);
$pcRow = db_one("SELECT * FROM poll_games WHERE id = ?", [$pcAlfa]);
ok($pcRow['name'] === 'PcAlfa Renamed', 'the name is updated');
ok((int)$pcRow['max_players'] === 6, 'the player count is updated');
ok((int)$pcRow['required_players'] === 5, 'and the vote threshold');
ok((int)$pcRow['length_minutes'] === 90, 'and the length');
ok((int)db_val("SELECT COUNT(*) FROM poll_games WHERE poll_id = ?", [$pcPoll]) === 2,
   'editing does not append a second row');
ok(db_val("SELECT name FROM poll_games WHERE id = ?", [$pcBeta]) === 'PcBeta',
   'the other option is untouched');

section('votes already cast survive the edit');
/* The whole reason this exists: the old workaround was delete-and-re-add,
 * which threw the votes away. */
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules) VALUES (?,?,?,?,0)",
       [$pcBeta, $pcPoll, 'PcVoter', 'pcvoter@t.pl']);
tg_page($pcOwner, 'add_poll_game.php', ['poll' => $pcPoll],
        ['mode' => 'save', 'edit_cand' => $pcBeta, 'table' => $pcTable,
         'name' => 'PcBeta Renamed', 'length_minutes' => 60, 'weight' => 2,
         'max_players' => 4, 'required_players' => 3, 'source' => 'manual']);
ok((int)db_val("SELECT COUNT(*) FROM poll_votes WHERE poll_game_id = ?", [$pcBeta]) === 1,
   'the vote on the edited option is still there');
ok(db_val("SELECT name FROM poll_games WHERE id = ?", [$pcBeta]) === 'PcBeta Renamed',
   'and the edit took');

section('an admin may edit somebody else\'s poll');
tg_page($pcAdmin, 'add_poll_game.php', ['poll' => $pcPoll],
        ['mode' => 'save', 'edit_cand' => $pcAlfa, 'table' => $pcTable,
         'name' => 'PcAdminEdited', 'length_minutes' => 45, 'weight' => 2,
         'max_players' => 4, 'required_players' => 4, 'source' => 'manual']);
ok(db_val("SELECT name FROM poll_games WHERE id = ?", [$pcAlfa]) === 'PcAdminEdited',
   'the admin\'s edit took');

section('but an unrelated member may not — even with "let others add" on');
/* The permission asymmetry that matters: adding is open to them, editing is
 * not. Verification is left at its default here, so a plain member has no
 * owner claim on this poll. */
db_run("UPDATE polls SET allow_others_add = 1 WHERE id = ?", [$pcPoll]);
$pcBefore = db_val("SELECT name FROM poll_games WHERE id = ?", [$pcAlfa]);
tg_page($pcOther, 'add_poll_game.php', ['poll' => $pcPoll],
        ['mode' => 'save', 'edit_cand' => $pcAlfa, 'table' => $pcTable,
         'name' => 'PcHijacked', 'length_minutes' => 10, 'weight' => 1,
         'max_players' => 2, 'required_players' => 1, 'source' => 'manual']);
ok(db_val("SELECT name FROM poll_games WHERE id = ?", [$pcAlfa]) === $pcBefore,
   'a member who may only ADD cannot rewrite an existing option');
/* And they still CAN add, so the refusal above is specifically about editing
 * rather than about having been locked out of the poll altogether. Without
 * this, the check above would pass just as happily if the member had been
 * refused at the door for some unrelated reason. */
$pcCountBefore = (int)db_val("SELECT COUNT(*) FROM poll_games WHERE poll_id = ?", [$pcPoll]);
tg_page($pcOther, 'add_poll_game.php', ['poll' => $pcPoll],
        ['mode' => 'save', 'table' => $pcTable,
         'name' => 'PcAddedByOther', 'length_minutes' => 60, 'weight' => 2,
         'max_players' => 4, 'required_players' => 3, 'source' => 'manual']);
ok((int)db_val("SELECT COUNT(*) FROM poll_games WHERE poll_id = ?", [$pcPoll]) === $pcCountBefore + 1,
   'the same member CAN still add an option, so the refusal is about editing');

section('the guard helpers say what they mean');
$pcPollRow = db_one("SELECT * FROM polls WHERE id = ?", [$pcPoll]);
ok(function_exists('poll_can_manage'), 'poll_can_manage() exists');
/* Called with no session and no logged-in user: an anonymous passer-by is not
 * a manager, whatever allow_others_add says. */
ok(poll_can_manage($pcPollRow) === false, 'an anonymous visitor cannot manage the poll');

section('a candidate id from ANOTHER poll does not resolve');
$pcPoll2  = pc_make_poll($pcTable, $pcEvent, $pcDay, $pcOwner);
$pcOther2 = (int)db_val("SELECT id FROM poll_games WHERE poll_id = ? ORDER BY id LIMIT 1", [$pcPoll2]);
$pcName2  = db_val("SELECT name FROM poll_games WHERE id = ?", [$pcOther2]);
tg_page($pcOwner, 'add_poll_game.php', ['poll' => $pcPoll],
        ['mode' => 'save', 'edit_cand' => $pcOther2, 'table' => $pcTable,
         'name' => 'PcCrossPoll', 'length_minutes' => 60, 'weight' => 2,
         'max_players' => 4, 'required_players' => 3, 'source' => 'manual']);
ok(db_val("SELECT name FROM poll_games WHERE id = ?", [$pcOther2]) === $pcName2,
   'an edit aimed at another poll\'s option is refused');

section('lowering the threshold can resolve the poll on the spot');
/* required_players is the vote threshold, so dropping it below the votes an
 * option already has means it has won — the same re-check edit_poll.php runs
 * after removing an option. */
$pcPoll3  = pc_make_poll($pcTable, $pcEvent, $pcDay, $pcOwner);
$pcCand3  = (int)db_val("SELECT id FROM poll_games WHERE poll_id = ? ORDER BY id LIMIT 1", [$pcPoll3]);
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules) VALUES (?,?,?,?,0)",
       [$pcCand3, $pcPoll3, 'PcV1', 'pcv1@t.pl']);
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules) VALUES (?,?,?,?,0)",
       [$pcCand3, $pcPoll3, 'PcV2', 'pcv2@t.pl']);
$pcGamesBefore = (int)db_val("SELECT COUNT(*) FROM games WHERE table_id = ?", [$pcTable]);
tg_page($pcOwner, 'add_poll_game.php', ['poll' => $pcPoll3],
        ['mode' => 'save', 'edit_cand' => $pcCand3, 'table' => $pcTable,
         'name' => 'PcWinner', 'length_minutes' => 60, 'weight' => 2,
         'max_players' => 4, 'required_players' => 2, 'source' => 'manual']);
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id = ?", [$pcPoll3]) === 0,
   'the poll resolved and is gone');
ok((int)db_val("SELECT COUNT(*) FROM games WHERE table_id = ?", [$pcTable]) === $pcGamesBefore + 1,
   'its winner became a real game');
ok(db_val("SELECT name FROM games WHERE table_id = ? ORDER BY id DESC LIMIT 1", [$pcTable]) === 'PcWinner',
   'carrying the edited name, not the old one');
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id = (SELECT id FROM games WHERE table_id = ? ORDER BY id DESC LIMIT 1)", [$pcTable]) === 2,
   'and both voters became its players');

section('the edit is logged');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'poll_cand_edited'") >= 3,
   'each candidate edit leaves a log line');

tg_result();
