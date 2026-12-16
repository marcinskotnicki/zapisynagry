<?php
/* The per-poll "keep voting open until the deadline" flag. By default the first
 * candidate to reach its required player count ends the poll for everybody; with
 * this set, every option keeps collecting votes until the deadline instead. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/polls.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Testcon',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();

/** A poll with two candidates; $wait sets the flag, $deadline may be null. */
function mk($tableId, $eventId, $dayId, $adminId, $wait, $deadline) {
    db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,
                               explain_rules,add_self,wait_for_deadline,deadline)
            VALUES (?,?,?,'Ala',?,'16:00',0,0,?,?)",
           [$tableId, $eventId, $dayId, $adminId, $wait, $deadline]);
    $id = (int)db()->lastInsertId();
    foreach ([['Alfa', 2], ['Beta', 4]] as [$n, $req]) {
        db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
                VALUES (?,?,?,6,90,2)", [$id, $n, $req]);
    }
    return $id;
}
/** Fill a candidate to its required count. */
function fill($pollId, $name) {
    $c = db_one("SELECT * FROM poll_games WHERE poll_id = ? AND name = ?", [$pollId, $name]);
    for ($i = 0; $i < (int)$c['required_players']; $i++) {
        db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules) VALUES (?,?,?,?,0)",
               [$c['id'], $pollId, "V$i", "v{$i}_{$c['id']}@t.pl"]);
    }
    return (int)$c['id'];
}

$future = date('Y-m-d H:i:s', time() + 86400);

section('default behaviour is unchanged: a full candidate ends the poll');
$p1 = mk($tableId, $eventId, $dayId, $adminId, 0, $future);
fill($p1, 'Alfa');
$g1 = poll_check_resolve($p1);
ok($g1 !== null, 'the poll resolved as soon as a candidate filled');
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$p1") === 0, 'and the poll is gone');
ok(db_val("SELECT name FROM games WHERE id=?", [$g1]) === 'Alfa', 'the full candidate became the game');

section('with the flag set, a full candidate does NOT end the poll');
$p2 = mk($tableId, $eventId, $dayId, $adminId, 1, $future);
fill($p2, 'Alfa');
ok(poll_check_resolve($p2) === null, 'the threshold no longer resolves it');
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$p2") === 1, 'the poll is still open');
ok((int)db_val("SELECT COUNT(*) FROM poll_games WHERE poll_id=$p2") === 2,
   'so the other option can still gather votes');

section('it still resolves when the deadline passes');
db_run("UPDATE polls SET deadline = ? WHERE id = $p2", [date('Y-m-d H:i:s', time() - 60)]);
poll_resolve_expired();
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$p2") === 0, 'the deadline sweep resolved it');
ok((int)db_val("SELECT COUNT(*) FROM games WHERE name='Alfa'") === 2,
   'the leader won (best fill ratio)');

section('and "end voting now" still works while it is held open');
$p3 = mk($tableId, $eventId, $dayId, $adminId, 1, $future);
fill($p3, 'Alfa');
ok(poll_force_resolve($p3) !== null, 'a manual end still resolves it immediately');

section('the flag is ignored when there is no deadline');
/* Otherwise the poll could never finish on its own — no threshold, no deadline.
 * Falling back to the threshold is the behaviour it would have had anyway. */
$p4 = mk($tableId, $eventId, $dayId, $adminId, 1, null);
fill($p4, 'Alfa');
ok(poll_check_resolve($p4) !== null,
   'without a deadline the threshold still applies, so the poll can end');
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$p4") === 0, 'the poll resolved');

section('the checkbox reaches the database from the add form');
tg_set_opt('allow_polls', '1');
$form = tg_get($adminId, 'add_poll.php', ['table' => $tableId]);
ok(strpos($form, 'name="wait_deadline"') !== false, 'the add form offers the checkbox');
ok(strpos($form, 'poll_wait_deadline_note') !== false || strpos($form, 'field-note') !== false,
   'with a note explaining it needs a deadline');

/* add_poll.php builds the poll in a SESSION draft (candidates are appended by a
 * separate page), so seed a ready draft and press the finish button — that
 * exercises the real "do=finish" path rather than a made-up payload. */
$draft = [
    'table_id' => $tableId, 'name' => 'Ala', 'email' => '', 'comment' => '',
    'start_time' => '16:00', 'explain_rules' => 0, 'add_self' => 0,
    'require_email' => 0, 'allow_others' => 0, 'wait_deadline' => 0,
    'deadline_hours' => 4,
    'games' => [[
        'name' => 'Gamma', 'length_minutes' => 60, 'weight' => 2, 'max_players' => 4,
        'thumbnail' => '', 'bgg_id' => 0, 'language' => '', 'required_players' => 2,
    ]],
];
tg_page_session($adminId, 'add_poll.php', ['table' => $tableId],
    ['do' => 'finish', 'name' => 'Ala', 'start_time' => '16:00',
     'deadline_hours' => '4', 'wait_deadline' => '1', 'explain_rules' => '0'],
    ['poll_draft' => $draft]);
$made = db_one("SELECT * FROM polls WHERE id = (SELECT MAX(id) FROM polls)");
ok($made !== null && $made['proposer_name'] === 'Ala', 'the poll was created');
ok($made !== null && (int)$made['wait_for_deadline'] === 1, 'a poll created with it ticked stores the flag');
ok($made !== null && !empty($made['deadline']), 'and it got the deadline that makes the flag effective');

/* Unticked must stay 0 — an absent checkbox is a real "no" on this form. */
$draft['games'][0]['name'] = 'Delta';
tg_page_session($adminId, 'add_poll.php', ['table' => $tableId],
    ['do' => 'finish', 'name' => 'Ala', 'start_time' => '16:00',
     'deadline_hours' => '4', 'explain_rules' => '0'],
    ['poll_draft' => $draft]);
$plain = db_one("SELECT * FROM polls WHERE id = (SELECT MAX(id) FROM polls)");
ok($plain !== null && (int)$plain['wait_for_deadline'] === 0, 'leaving it unticked stores 0').

section('the edit form can turn it off, which ends a poll that is already full');
$p5 = mk($tableId, $eventId, $dayId, $adminId, 1, $future);
fill($p5, 'Alfa');
$editForm = tg_get($adminId, 'edit_poll.php', ['poll' => $p5]);
ok(strpos($editForm, 'name="wait_deadline"') !== false, 'the edit form offers it too');
ok(preg_match('/name="wait_deadline"[^>]*checked/', $editForm) === 1, 'and shows it as ticked');

tg_page($adminId, 'edit_poll.php', ['poll' => $p5],
        ['action' => 'save', 'poll' => $p5, 'start_time' => '16:00']);   // wait_deadline absent = unticked
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$p5") === 0,
   'clearing the flag lets the waiting full candidate resolve straight away');

section('turning it on keeps a full poll open');
$p6 = mk($tableId, $eventId, $dayId, $adminId, 0, $future);
fill($p6, 'Alfa');
tg_page($adminId, 'edit_poll.php', ['poll' => $p6],
        ['action' => 'save', 'poll' => $p6, 'start_time' => '16:00', 'wait_deadline' => '1']);
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$p6") === 1,
   'the poll survives the save even though a candidate is full');
ok((int)db_val("SELECT wait_for_deadline FROM polls WHERE id=$p6") === 1, 'and the flag is stored');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='poll_edit'") > 0, 'the change is logged');

section('the edit form carries the same detail fields the game form has');
$p7 = mk($tableId, $eventId, $dayId, $adminId, 0, $future);
db_run("UPDATE polls SET proposer_name='Ala', proposer_email='ala@t.pl', explain_rules=1 WHERE id=$p7");
tg_set_opt('require_email', '2');          // mode 2: the proposer decides
$f = tg_get($adminId, 'edit_poll.php', ['poll' => $p7]);
ok(strpos($f, 'name="name"') !== false,           'proposer name field is present');
ok(strpos($f, 'name="email"') !== false,          'proposer email field is present');
ok(strpos($f, 'name="explain_rules"') !== false,  'rules explanation select is present');
ok(strpos($f, 'name="require_email"') !== false,  'per-poll email rule checkbox is present');
ok(strpos($f, 'value="ala@t.pl"') !== false,      'the stored email is prefilled');
ok(preg_match('/name="explain_rules".*?value="1" selected/s', $f) === 1,
   'the stored rules choice is preselected');

section('and saves them');
tg_page($adminId, 'edit_poll.php', ['poll' => $p7],
    ['action' => 'save', 'poll' => $p7, 'start_time' => '16:00',
     'name' => 'Basia', 'email' => 'basia@t.pl', 'explain_rules' => '2', 'require_email' => '1']);
$row = db_one("SELECT * FROM polls WHERE id=$p7");
ok($row['proposer_name'] === 'Basia',       'the name was saved');
ok($row['proposer_email'] === 'basia@t.pl', 'the email was saved');
ok((int)$row['explain_rules'] === 2,        'the rules choice was saved');
ok((int)$row['require_email'] === 1,        'the email rule was saved');

section('validation matches the game form');
tg_page($adminId, 'edit_poll.php', ['poll' => $p7],
    ['action' => 'save', 'poll' => $p7, 'start_time' => '16:00',
     'name' => 'Basia', 'email' => 'not-an-email', 'explain_rules' => '2', 'require_email' => '1']);
ok(db_val("SELECT proposer_email FROM polls WHERE id=$p7") === 'basia@t.pl',
   'a malformed email is rejected, not stored');

/* Demanding emails from voters makes the proposer's own mandatory — the same
 * rule add_poll.php enforces at creation. */
tg_page($adminId, 'edit_poll.php', ['poll' => $p7],
    ['action' => 'save', 'poll' => $p7, 'start_time' => '16:00',
     'name' => 'Basia', 'email' => '', 'explain_rules' => '2', 'require_email' => '1']);
ok(db_val("SELECT proposer_email FROM polls WHERE id=$p7") === 'basia@t.pl',
   'clearing the email while requiring one is refused');

section('the email-rule box is left alone when the mode hides it');
tg_set_opt('require_email', '0');          // mode 0: the box is not rendered
$f2 = tg_get($adminId, 'edit_poll.php', ['poll' => $p7]);
ok(strpos($f2, 'name="require_email"') === false, 'the checkbox is hidden in this mode');
tg_page($adminId, 'edit_poll.php', ['poll' => $p7],
    ['action' => 'save', 'poll' => $p7, 'start_time' => '16:00',
     'name' => 'Basia', 'email' => 'basia@t.pl', 'explain_rules' => '2']);
ok((int)db_val("SELECT require_email FROM polls WHERE id=$p7") === 1,
   'a save with the box absent does not wipe the stored value');
tg_set_opt('require_email', '2');

section('a save without the detail fields leaves them alone');
/* An absent text field is not an empty one — a partial POST must not blank the
 * proposer out. This is the same rule the checkboxes follow. */
/* require_email is cleared too: unlike the text fields, that checkbox IS on the
 * form in this mode, so its absence legitimately means "unticked" and would be a
 * real change. This test is about the text fields. */
db_run("UPDATE polls SET proposer_name='Ala', proposer_email='ala@t.pl', explain_rules=1, require_email=0 WHERE id=$p7");
$logsBefore = (int)db_val("SELECT COUNT(*) FROM logs WHERE action='poll_edit'");
tg_page($adminId, 'edit_poll.php', ['poll' => $p7],
    ['action' => 'save', 'poll' => $p7, 'start_time' => '16:00']);   // no name/email/explain_rules
$kept = db_one("SELECT * FROM polls WHERE id=$p7");
ok($kept['proposer_name'] === 'Ala',        'the name survives');
ok($kept['proposer_email'] === 'ala@t.pl',  'the email survives');
ok((int)$kept['explain_rules'] === 1,       'the rules choice survives');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='poll_edit'") === $logsBefore,
   'and nothing is logged, since nothing changed');

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['poll_wait_deadline', 'poll_wait_deadline_note',
          'ntf_pollchg_wait_on', 'ntf_pollchg_wait_off'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

section('the club can stop offering it');
/* On by default, so no club loses the option by updating. */
ok(opt_bool('allow_poll_wait') === true, 'offered by default');
tg_set_opt('allow_poll_wait', '0'); options_load();
ok(strpos(tg_get($adminId, 'add_poll.php', ['table' => $tableId]), 'name="wait_deadline"') === false,
   'switched off, the new-poll form no longer shows it');

/* And the server agrees: a hand-built POST cannot switch on what the form no
 * longer offers. */
$draft['games'][0]['name'] = 'Epsilon';
tg_page_session($adminId, 'add_poll.php', ['table' => $tableId],
    ['do' => 'finish', 'name' => 'Ala', 'start_time' => '16:00',
     'deadline_hours' => '4', 'wait_deadline' => '1', 'explain_rules' => '0'],
    ['poll_draft' => $draft]);
$forced = db_one("SELECT * FROM polls WHERE id = (SELECT MAX(id) FROM polls)");
ok($forced !== null && (int)$forced['wait_for_deadline'] === 0,
   'a posted tick is ignored while the option is off');

section('switching it off does not change polls already running');
/* Changing the rules of a vote while people are voting would surprise all of
 * them — so a poll that already chose to wait keeps waiting. */
$pWaiting = mk($tableId, $eventId, $dayId, $adminId, 1, $future);
ok(strpos(tg_get($adminId, 'edit_poll.php', ['poll' => $pWaiting]), 'name="wait_deadline"') === false,
   'the edit form hides the box too');
/* THE TRAP: with the box hidden it is never in the POST, and the edit handler
 * used to read that as "unticked". Correcting anything else on the poll would
 * then have quietly switched its waiting off. */
tg_page($adminId, 'edit_poll.php', ['poll' => $pWaiting],
        ['action' => 'save', 'poll' => $pWaiting, 'start_time' => '17:00']);
ok((int)db_val("SELECT wait_for_deadline FROM polls WHERE id = ?", [$pWaiting]) === 1,
   'saving an unrelated edit leaves a waiting poll waiting');
ok(db_val("SELECT start_time FROM polls WHERE id = ?", [$pWaiting]) === '17:00',
   'while the edit itself still saved');

section('and switching it back on restores everything');
tg_set_opt('allow_poll_wait', '1'); options_load();
ok(strpos(tg_get($adminId, 'edit_poll.php', ['poll' => $pWaiting]), 'name="wait_deadline"') !== false,
   'the box is back on the edit form');
tg_page($adminId, 'edit_poll.php', ['poll' => $pWaiting],
        ['action' => 'save', 'poll' => $pWaiting, 'start_time' => '17:00']);
ok((int)db_val("SELECT wait_for_deadline FROM polls WHERE id = ?", [$pWaiting]) === 0,
   'and unticking it there works as before');

tg_result();
