<?php
/* Deleting a poll: who is offered the button, who is actually allowed through
 * (the button only hides — the controller has to re-check), and that the
 * candidates and votes go with it. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('bob@t.pl','x','Bob',0)");
$bobId = (int)db()->lastInsertId();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Testcon',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();

/** A poll owned by $ownerId (NULL = created by a guest — the schema's FK to
 *  users means a guest poll stores NULL, not 0), with two candidates and a vote. */
function make_poll($tableId, $eventId, $dayId, $ownerId, $email = null) {
    db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,proposer_email,start_time,explain_rules,add_self)
            VALUES (?,?,?,'Ala',?,?,'16:00',0,1)", [$tableId, $eventId, $dayId, $ownerId, $email]);
    $id = (int)db()->lastInsertId();
    foreach (['Alfa', 'Beta'] as $n) {
        db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
                VALUES (?,?,3,4,90,2)", [$id, $n]);
    }
    $cand = (int)db_val("SELECT id FROM poll_games WHERE poll_id = ? ORDER BY id", [$id]);
    db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules) VALUES (?,?,'Wojtek','w@t.pl',0)",
           [$cand, $id]);
    return $id;
}

section('the button is offered to the owner and to admins only');
$pollId = make_poll($tableId, $eventId, $dayId, $alaId);

$asOwner = tg_get($alaId,   'index.php', ['day' => 1]);
$asAdmin = tg_get($adminId, 'index.php', ['day' => 1]);
$asOther = tg_get($bobId,   'index.php', ['day' => 1]);
$asGuest = tg_get(0,        'index.php', ['day' => 1]);

$link = 'delete_poll.php?poll=' . $pollId;
ok(strpos($asOwner, $link) !== false, 'the poll owner sees a delete button');
ok(strpos($asAdmin, $link) !== false, 'an admin sees it');
ok(strpos($asOther, $link) === false, 'another logged-in user does NOT');
ok(strpos($asGuest, $link) === false, 'a guest does NOT (this poll belongs to an account)');

section('and the controller enforces it, not just the card');
tg_page($bobId, 'delete_poll.php', ['poll' => $pollId],
        ['poll' => $pollId, 'choice' => 'everything']);
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$pollId") === 1,
   'a POST from a user who never saw the button does nothing');
tg_page(0, 'delete_poll.php', ['poll' => $pollId],
        ['poll' => $pollId, 'choice' => 'everything']);
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$pollId") === 1, 'nor does one from a guest');

section('the confirm screen appears before anything is deleted');
$confirm = tg_get($alaId, 'delete_poll.php', ['poll' => $pollId]);
ok(strpos($confirm, 'name="choice"') !== false, 'the owner gets a confirm form');
ok(strpos($confirm, 'value="everything"') !== false, 'with a delete button');
ok(strpos($confirm, 'value="back"') !== false, 'and a way out');
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$pollId") === 1,
   'merely opening the page deletes nothing');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='poll_delete_attempt'") === 1,
   'the attempt is logged straight away');

section('"back" is a genuine no-op');
tg_page($alaId, 'delete_poll.php', ['poll' => $pollId], ['poll' => $pollId, 'choice' => 'back']);
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$pollId") === 1, 'the poll survives');

section('confirming removes the poll, its candidates and its votes');
$candCount = (int)db_val("SELECT COUNT(*) FROM poll_games WHERE poll_id=$pollId");
$voteCount = (int)db_val("SELECT COUNT(*) FROM poll_votes WHERE poll_id=$pollId");
ok($candCount === 2 && $voteCount === 1, 'fixture really has candidates and a vote');

tg_page($alaId, 'delete_poll.php', ['poll' => $pollId], ['poll' => $pollId, 'choice' => 'everything']);
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$pollId") === 0, 'the poll is gone');
ok((int)db_val("SELECT COUNT(*) FROM poll_games WHERE poll_id=$pollId") === 0, 'candidates cascaded away');
ok((int)db_val("SELECT COUNT(*) FROM poll_votes WHERE poll_id=$pollId") === 0, 'votes cascaded away');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='poll_delete'") === 1, 'the deletion is logged');

section('an admin can delete someone else\'s poll');
$pollB = make_poll($tableId, $eventId, $dayId, $alaId);
tg_page($adminId, 'delete_poll.php', ['poll' => $pollB], ['poll' => $pollB, 'choice' => 'everything']);
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$pollB") === 0, 'admin delete works');

section('a guest-created poll follows the verification tree');
/* proposer_user_id = 0 and an email on file -> the guest is challenged to retype
 * it, exactly as editing such a poll does. */
tg_set_opt('verification_method', 'email_match');
$pollC = make_poll($tableId, $eventId, $dayId, null, 'ala@guest.pl');
$guestView = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($guestView, 'delete_poll.php?poll=' . $pollC) !== false,
   'a guest-created poll does show the button to guests');

tg_page(0, 'delete_poll.php', ['poll' => $pollC],
        ['poll' => $pollC, 'choice' => 'everything', 'vemail' => 'wrong@guest.pl']);
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$pollC") === 1, 'the wrong email deletes nothing');

tg_page(0, 'delete_poll.php', ['poll' => $pollC],
        ['poll' => $pollC, 'choice' => 'everything', 'vemail' => 'ala@guest.pl']);
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$pollC") === 0, 'the right email goes through');

section('a poll on an archived event cannot be deleted');
$pollD = make_poll($tableId, $eventId, $dayId, $alaId);
db_run("UPDATE events SET is_archived = 1 WHERE id = $eventId");
tg_page($adminId, 'delete_poll.php', ['poll' => $pollD], ['poll' => $pollD, 'choice' => 'everything']);
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$pollD") === 1,
   'even an admin is bounced on an archived event');
db_run("UPDATE events SET is_archived = 0 WHERE id = $eventId");

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['poll_delete', 'delpoll_title', 'delpoll_confirm', 'delpoll_note',
          'delpoll_back', 'delpoll_everything', 'ntf_polldel_subject', 'ntf_polldel_body'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

tg_result();
