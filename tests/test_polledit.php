<?php
/* Editing a live poll (start time, add/remove candidates) with verification and
 * voter notifications, plus the guest name/email prefill cookie. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/polls.php';

/* ---- Fixtures: a poll with two candidates and one voter ------------------ */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Ev',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,'1','2026-08-01','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();

function make_poll($tableId, $eventId, $dayId, $email = null, $userId = null) {
    db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_email,proposer_user_id,start_time,explain_rules,add_self)
            VALUES (?,?,?,?,?,?,'14:00',0,0)", [$tableId,$eventId,$dayId,'Prop',$email,$userId]);
    $pid = (int)db()->lastInsertId();
    foreach ([['Alfa',3], ['Beta',3]] as [$n,$req]) {
        db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players)
                VALUES (?,?,60,2,4,?)", [$pid,$n,$req]);
    }
    return $pid;
}
$pollId = make_poll($tableId, $eventId, $dayId, null, $adminId);   // owned by the admin account
$cands  = db_all("SELECT * FROM poll_games WHERE poll_id = $pollId ORDER BY id");
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules) VALUES (?,?,?,?,0)",
       [$cands[0]['id'], $pollId, 'Wojtek', 'wojtek@t.pl']);

section('edit gate: owner/admin goes straight in');
$h = tg_get($adminId, 'edit_poll.php', ['poll'=>$pollId]);
ok(strpos($h, 'name="start_time"') !== false, 'admin sees the edit form directly');
ok(strpos($h, 'Alfa') !== false && strpos($h, 'Beta') !== false, 'both candidates listed');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='poll_edit_attempt'") === 1, 'opening edit logs an attempt');

section('change the start time');
tg_page($adminId, 'edit_poll.php', ['poll'=>$pollId],
    ['action'=>'save','poll'=>$pollId,'start_time'=>'16:30']);
ok(db_val("SELECT start_time FROM polls WHERE id=$pollId") === '16:30', 'start time updated');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='poll_edit'") === 1, 'the change is logged');
// An invalid time is refused and leaves the poll alone.
tg_page($adminId, 'edit_poll.php', ['poll'=>$pollId],
    ['action'=>'save','poll'=>$pollId,'start_time'=>'not-a-time']);
ok(db_val("SELECT start_time FROM polls WHERE id=$pollId") === '16:30', 'invalid time rejected');
// And the event-hours rule still applies when it's switched on.
tg_set_opt('allow_start_outside_hours', 0);
tg_page($adminId, 'edit_poll.php', ['poll'=>$pollId],
    ['action'=>'save','poll'=>$pollId,'start_time'=>'23:30']);
ok(db_val("SELECT start_time FROM polls WHERE id=$pollId") === '16:30', 'out-of-hours start refused');
tg_set_opt('allow_start_outside_hours', 1);

section('remove a candidate');
$before = (int)db_val("SELECT COUNT(*) FROM poll_games WHERE poll_id=$pollId");
tg_page($adminId, 'edit_poll.php', ['poll'=>$pollId],
    ['action'=>'remove','poll'=>$pollId,'cand'=>$cands[1]['id']]);
ok((int)db_val("SELECT COUNT(*) FROM poll_games WHERE poll_id=$pollId") === $before - 1, 'candidate removed');
ok(db_one("SELECT id FROM poll_games WHERE id={$cands[1]['id']}") === null, 'the right one went');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='poll_cand_removed'") === 1, 'removal is logged');
// The last remaining option cannot be removed (it would orphan the poll).
tg_page($adminId, 'edit_poll.php', ['poll'=>$pollId],
    ['action'=>'remove','poll'=>$pollId,'cand'=>$cands[0]['id']]);
ok((int)db_val("SELECT COUNT(*) FROM poll_games WHERE poll_id=$pollId") === 1, 'cannot remove the last option');
// Removing a candidate takes its votes with it (FK cascade).
db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players)
        VALUES ($pollId,'Gamma',60,2,4,3)");
$gamma = (int)db()->lastInsertId();
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules) VALUES (?,?,?,?,0)",
       [$gamma, $pollId, 'Kasia', 'kasia@t.pl']);
tg_page($adminId, 'edit_poll.php', ['poll'=>$pollId], ['action'=>'remove','poll'=>$pollId,'cand'=>$gamma]);
ok((int)db_val("SELECT COUNT(*) FROM poll_votes WHERE poll_game_id=$gamma") === 0, 'its votes cascade away');

section('adding a candidate to a live poll');
// edit_poll.php parks the target, then add_poll_game.php writes it for real.
tg_get($adminId, 'edit_poll.php', ['poll'=>$pollId]);   // parks poll_live_edit
$sid = 'liveadd';
tg_get($adminId, 'edit_poll.php', ['poll'=>$pollId], $sid);
tg_page($adminId, 'add_poll_game.php', [],
    ['mode'=>'save','name'=>'Delta','length_minutes'=>90,'weight'=>3,'max_players'=>5,
     'required_players'=>2,'source'=>'manual'], $sid);
$delta = db_one("SELECT * FROM poll_games WHERE poll_id=$pollId AND name='Delta'");
ok($delta !== null, 'the new candidate was written to the poll');
ok((int)($delta['required_players'] ?? 0) === 2, '...with its threshold');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action='poll_cand_added'") === 1, 'the addition is logged');
// Junk names are refused here too.
tg_get($adminId, 'edit_poll.php', ['poll'=>$pollId], $sid);
tg_page($adminId, 'add_poll_game.php', [],
    ['mode'=>'save','name'=>"'",'required_players'=>2,'source'=>'manual'], $sid);
ok(db_one("SELECT id FROM poll_games WHERE poll_id=$pollId AND name=\"'\"") === null, 'junk candidate name refused');

section('guest-created poll needs verification');
tg_set_opt('verification_method', 'email_match');
$gPoll = make_poll($tableId, $eventId, $dayId, 'owner@t.pl', null);   // no account
$h = tg_get(0, 'edit_poll.php', ['poll'=>$gPoll]);
ok(strpos($h, 'name="start_time"') === false, 'guest does not get the edit form straight away');
ok(strpos($h, 'action="verify"') !== false || strpos($h, 'value="verify"') !== false,
   'the verification challenge is shown instead');
// A wrong answer changes nothing...
tg_page(0, 'edit_poll.php', ['poll'=>$gPoll],
    ['action'=>'save','poll'=>$gPoll,'start_time'=>'09:00']);
ok(db_val("SELECT start_time FROM polls WHERE id=$gPoll") === '14:00', 'unverified save is ignored');
// ...the right one unlocks it for the rest of the session.
$vsid = 'pollverify';
tg_page(0, 'edit_poll.php', ['poll'=>$gPoll], ['action'=>'verify','poll'=>$gPoll,'vemail'=>'owner@t.pl'], $vsid);
tg_page(0, 'edit_poll.php', ['poll'=>$gPoll], ['action'=>'save','poll'=>$gPoll,'start_time'=>'17:45'], $vsid);
ok(db_val("SELECT start_time FROM polls WHERE id=$gPoll") === '17:45', 'verified guest can edit');
tg_set_opt('verification_method', 'none');

section('voters are notified of changes');
tg_set_opt('send_emails', 1);
$emails = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/notify.php', true) . ';'
    . 'echo implode(",", notify_poll_voter_emails(' . $pollId . '));');
ok(strpos($emails, 'wojtek@t.pl') !== false, 'voter emails are gathered for the notification');
ok(strpos($emails, 'kasia@t.pl') === false, 'a removed candidate\'s voter is no longer listed');
tg_set_opt('send_emails', 0);

section('guest identity prefill cookie');
$mk = tg_eval('echo guest_identity_remember("Wojtek", "wojtek@t.pl") === null ? "set" : "set";');
ok($mk === 'set', 'remember runs without error for a guest');
// A cookie round-trip: what guest_identity() reads back out of a valid cookie.
$read = tg_eval('$_COOKIE[GUEST_ID_COOKIE] = json_encode(["n"=>"Wojtek","e"=>"wojtek@t.pl"]);'
    . '$g = guest_identity(); echo $g["name"], "|", $g["email"];');
ok($read === 'Wojtek|wojtek@t.pl', 'a stored cookie is read back');
// Corrupt / forged cookies degrade to blank rather than blowing up.
foreach (['not json', '{"n":', '[]', str_repeat('x', 2000)] as $bad) {
    $r = tg_eval('$_COOKIE[GUEST_ID_COOKIE] = ' . var_export($bad, true) . ';'
        . '$g = guest_identity(); echo $g["name"], "|", $g["email"];');
    ok($r === '|', 'corrupt cookie ignored: ' . substr($bad, 0, 12));
}
// Logged-in users ignore the cookie entirely (their account wins).
$r = tg_eval('$_COOKIE[GUEST_ID_COOKIE] = json_encode(["n"=>"Ktos","e"=>"ktos@t.pl"]);'
    . '$g = guest_identity(); echo $g["name"], "|", $g["email"];', $adminId);
ok($r === '|', 'logged-in user gets no prefill from the cookie');

section('vote form prefills a returning guest');
$vcand = db_one("SELECT id FROM poll_games WHERE poll_id=$pollId ORDER BY id LIMIT 1");
$h = tg_get(0, 'vote.php', ['poll_game'=>(int)$vcand['id']], null,
    ['guest_id' => json_encode(['n'=>'Wojtek','e'=>'wojtek@t.pl'])]);
ok(strpos($h, 'value="Wojtek"') !== false, 'name prefilled on the vote form');
ok(strpos($h, 'value="wojtek@t.pl"') !== false, 'email prefilled on the vote form');

section('allow-others-add opt-in');
// Verification must be ON for this to mean anything: with method 'none' the app
// already lets anyone edit anyone's content, so verify_decision says 'allow' to
// everybody and the opt-in is moot by design.
tg_set_opt('verification_method', 'email_match');
tg_set_opt('allow_unregistered_add_games', 1);
tg_set_opt('allow_polls', 1);
// A guest-owned poll with the opt-in OFF (the default).
$closed = make_poll($tableId, $eventId, $dayId, 'owner2@t.pl', null);
ok((int)db_val("SELECT allow_others_add FROM polls WHERE id=$closed") === 0, 'defaults to off');
$can = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/polls.php', true) . ';'
    . '$p = db_one("SELECT * FROM polls WHERE id=' . $closed . '");'
    . 'echo poll_can_add_candidate($p) ? "1" : "0";');
ok($can === '0', 'closed poll: a stranger may not add');
// The card offers no add button either.
$page = tg_get(0, 'index.php', ['day'=>1]);
ok(strpos($page, 'add_poll_game.php?poll=' . $closed) === false, 'closed poll: no add button on the card');
// Trying anyway is refused.
tg_page(0, 'add_poll_game.php', ['poll'=>$closed],
    ['mode'=>'save','name'=>'Nieproszona','required_players'=>2,'source'=>'manual']);
ok(db_one("SELECT id FROM poll_games WHERE poll_id=$closed AND name='Nieproszona'") === null,
   'closed poll: a direct POST is refused');

// Now switch the opt-in ON.
db_run("UPDATE polls SET allow_others_add = 1 WHERE id = $closed");
$can = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/polls.php', true) . ';'
    . '$p = db_one("SELECT * FROM polls WHERE id=' . $closed . '");'
    . 'echo poll_can_add_candidate($p) ? "1" : "0";');
ok($can === '1', 'open poll: a stranger may add');
$page = tg_get(0, 'index.php', ['day'=>1]);
ok(strpos($page, 'add_poll_game.php?poll=' . $closed) !== false, 'open poll: the add button appears');
tg_page(0, 'add_poll_game.php', ['poll'=>$closed],
    ['mode'=>'save','name'=>'Od goscia','length_minutes'=>60,'weight'=>2,'max_players'=>4,
     'required_players'=>2,'source'=>'manual']);
ok(db_one("SELECT id FROM poll_games WHERE poll_id=$closed AND name='Od goscia'") !== null,
   'open poll: a stranger\'s game is added');

// ...but a stranger still cannot REMOVE anything (owner keeps the final say).
$victim = db_one("SELECT id FROM poll_games WHERE poll_id=$closed ORDER BY id LIMIT 1");
tg_page(0, 'edit_poll.php', ['poll'=>$closed], ['action'=>'remove','poll'=>$closed,'cand'=>$victim['id']]);
ok(db_one("SELECT id FROM poll_games WHERE id={$victim['id']}") !== null,
   'open poll: a stranger cannot remove a candidate');
// The owner can, after verifying.
$osid = 'ownerremove';
tg_page(0, 'edit_poll.php', ['poll'=>$closed], ['action'=>'verify','poll'=>$closed,'vemail'=>'owner2@t.pl'], $osid);
tg_page(0, 'edit_poll.php', ['poll'=>$closed], ['action'=>'remove','poll'=>$closed,'cand'=>$victim['id']], $osid);
ok(db_one("SELECT id FROM poll_games WHERE id={$victim['id']}") === null,
   'the proposer can remove a game someone else added');
tg_set_opt('verification_method', 'none');

section('the toggle is editable later');
// The checkbox is only rendered (and therefore only honoured) when the opt-in
// is meaningful, so verification has to be on for this section.
tg_set_opt('verification_method', 'email_match');
$togsid = 'toggle1';
tg_get($adminId, 'edit_poll.php', ['poll'=>$pollId], $togsid);
tg_page($adminId, 'edit_poll.php', ['poll'=>$pollId],
    ['action'=>'save','poll'=>$pollId,'start_time'=>'16:30','allow_others'=>'1'], $togsid);
ok((int)db_val("SELECT allow_others_add FROM polls WHERE id=$pollId") === 1, 'toggling it on saves');
tg_page($adminId, 'edit_poll.php', ['poll'=>$pollId],
    ['action'=>'save','poll'=>$pollId,'start_time'=>'16:30'], $togsid);
ok((int)db_val("SELECT allow_others_add FROM polls WHERE id=$pollId") === 0, 'unchecking it saves too');

section('the opt-in checkbox hides when it would be meaningless');
function optin_relevant($pollId = null) {
    $arg = $pollId === null ? 'null' : 'db_one("SELECT * FROM polls WHERE id=' . $pollId . '")';
    return tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/polls.php', true) . ';'
        . 'echo poll_optin_relevant(' . $arg . ') ? "1" : "0";');
}
// A normal, owned poll with verification ON: the checkbox is relevant.
tg_set_opt('verification_method', 'email_match');
ok(optin_relevant() === '1', 'creation form: relevant when verification is on');
ok(optin_relevant($pollId) === '1', 'edit form: relevant for an owned poll');
// Verification off -> everyone can already add, so the box would mislead.
tg_set_opt('verification_method', 'none');
ok(optin_relevant() === '0', "creation form: hidden when verification is 'none'");
ok(optin_relevant($pollId) === '0', "edit form: hidden when verification is 'none'");
tg_set_opt('verification_method', 'email_match');

// An OWNERLESS poll (no account, no email) is editable by anyone regardless.
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_email,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Anon',NULL,NULL,'11:00',0,0)");
$orphan = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players)
        VALUES ($orphan,'Sierota',60,2,4,3)");
ok(optin_relevant($orphan) === '0', 'ownerless poll: checkbox hidden (nothing to verify against)');
$dec = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/verify.php', true) . ';'
    . '$p = db_one("SELECT * FROM polls WHERE id=' . $orphan . '");'
    . 'echo verify_decision($p["proposer_user_id"], $p["proposer_email"]);');
ok($dec === 'allow', 'ownerless poll: anyone is allowed (confirms the documented behaviour)');
$can = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/polls.php', true) . ';'
    . '$p = db_one("SELECT * FROM polls WHERE id=' . $orphan . '");'
    . 'echo poll_can_add_candidate($p) ? "1" : "0";');
ok($can === '1', 'ownerless poll: a stranger may add without the opt-in');
// ...and edit it outright, no challenge.
$h = tg_get(0, 'edit_poll.php', ['poll'=>$orphan]);
ok(strpos($h, 'name="start_time"') !== false, 'ownerless poll: a stranger gets the edit form directly');

section('a hidden checkbox does not wipe the stored value');
// Set it while the box is visible...
$wsid = 'wipeguard';
tg_get($adminId, 'edit_poll.php', ['poll'=>$pollId], $wsid);
tg_page($adminId, 'edit_poll.php', ['poll'=>$pollId],
    ['action'=>'save','poll'=>$pollId,'start_time'=>'16:30','allow_others'=>'1'], $wsid);
ok((int)db_val("SELECT allow_others_add FROM polls WHERE id=$pollId") === 1, 'set to 1 while visible');
// ...then save again with verification off, so the field isn't rendered at all.
tg_set_opt('verification_method', 'none');
tg_page($adminId, 'edit_poll.php', ['poll'=>$pollId],
    ['action'=>'save','poll'=>$pollId,'start_time'=>'16:30'], $wsid);
ok((int)db_val("SELECT allow_others_add FROM polls WHERE id=$pollId") === 1,
   'saving with the field hidden preserves the stored 1');
tg_set_opt('verification_method', 'email_match');
// And unchecking it while visible still works.
tg_page($adminId, 'edit_poll.php', ['poll'=>$pollId],
    ['action'=>'save','poll'=>$pollId,'start_time'=>'16:30'], $wsid);
ok((int)db_val("SELECT allow_others_add FROM polls WHERE id=$pollId") === 0, 'unchecking while visible still clears it');

section('checkbox markup actually present/absent on the rendered forms');
tg_set_opt('verification_method', 'email_match');
$h = tg_get($adminId, 'edit_poll.php', ['poll'=>$pollId]);
ok(strpos($h, 'name="allow_others"') !== false, 'edit form renders the checkbox when relevant');
tg_set_opt('verification_method', 'none');
$h = tg_get($adminId, 'edit_poll.php', ['poll'=>$pollId]);
ok(strpos($h, 'name="allow_others"') === false, 'edit form omits it when verification is off');
tg_set_opt('verification_method', 'email_match');

section('poll start time prefills like a game does');
tg_set_opt('allow_polls', 1);
tg_set_opt('allow_unregistered_add_games', 1);
tg_set_opt('use_captcha', 0);
// A fresh table: both forms should suggest the day's opening hour.
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,9)");
$emptyTable = (int)db()->lastInsertId();
$h = tg_page(0, 'add_poll.php', ['table'=>$emptyTable], ['table'=>$emptyTable]);
ok(strpos($h, 'value="10:00"') !== false, 'empty table: poll suggests the day start (10:00)');

// Put a game on the table: 12:00 running 90 minutes -> next slot is 13:30.
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules)
        VALUES ($emptyTable,$eventId,$dayId,'Zajmuje stol',4,'12:00',90,0)");
ok(tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
    . 'echo event_next_start_time(' . $emptyTable . ', "10:00");') === '13:30',
   'the shared helper says 13:30');
// The poll form must now agree with the game form.
$hPoll = tg_page(0, 'add_poll.php', ['table'=>$emptyTable], ['table'=>$emptyTable]);
ok(strpos($hPoll, 'value="13:30"') !== false, 'poll form prefills 13:30, not the event start');
ok(strpos($hPoll, 'value="10:00"') === false, '...and no longer suggests 10:00');
$hGame = tg_page(0, 'add_game.php', ['table'=>$emptyTable], ['go'=>'manual','name'=>'']);
ok(strpos($hGame, 'value="13:30"') !== false, 'game form prefills the same 13:30 (they match)');

section('the poll editor is a full-width editor, not a dialog');
/* It used to carry .card-narrow, which caps at 380px. That suits a login box
 * or a confirm dialog; this is poll settings plus the candidate list plus an
 * add-a-game form, and its siblings add_game / add_poll are plain .card.
 *
 * Only classic looked right, and by accident: its own '.content > .card'
 * override (three classes) outranks '.card-narrow' (one) and widens EVERY
 * narrow card on that theme — so the bug was invisible exactly where someone
 * would have noticed it. */
$peTpl = file_get_contents(TG_APP_ROOT . '/templates/light/edit_poll.php');
ok(strpos($peTpl, 'class="card card-narrow"') === false, 'the editor is no longer a narrow card');
ok(preg_match('/<div class="card">/', $peTpl) === 1, 'it uses the same plain card as the other editors');

/* The genuinely small screens keep their narrow treatment — this was a
 * targeted change, not a blanket removal. */
foreach (['login', 'sign_up', 'game_delete_confirm', 'register_form'] as $peDialog) {
    ok(strpos(file_get_contents(TG_APP_ROOT . '/templates/light/' . $peDialog . '.php'), 'card-narrow') !== false,
       "$peDialog stays narrow, as a dialog should");
}

section('a poll candidate can carry a game link, like a real game');
/* The omission: the add-game form had a custom-link field, the add-candidate
 * form did not — so a candidate proposed from outside BGG had no way to point
 * at what it was. poll_games now has a `link` column mirroring games.link, and
 * the display uses game_link() rather than a hand-built BGG URL, so a BGG
 * candidate links by bgg_id and a manual one by its custom link, both through
 * the same admin option. */
tg_set_opt('allow_polls', '1');
tg_set_opt('allow_custom_game_links', '1');
options_load();
db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('PlEvent',1,'pltok')");
$plEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($plEvent,1,'" . date('Y-m-d', strtotime('+2 days')) . "','16:00','23:00')");
$plDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($plEvent,$plDay,1)");
$plTable = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id, event_id, day_id, start_time, proposer_name, allow_others_add)
        VALUES ($plTable,$plEvent,$plDay,'17:00','M',1)");
$plPoll = (int)db()->lastInsertId();

/* The form offers the field for a MANUAL candidate only — a BGG one links by
 * its id and does not need one, exactly as on the add-game form. */
$plSid = 'pllinksess';
tg_get(0, 'add_poll_game.php', ['poll' => $plPoll], $plSid);
$plManualForm = tg_page(0, 'add_poll_game.php', [], ['go' => 'manual', 'name' => 'PlM'], $plSid);
ok(strpos($plManualForm, 'name="link"') !== false, 'the manual candidate form offers a link field');

/* Saved through the real form, and sanitised the same way: a bare domain gets
 * https:// prepended rather than being stored as a relative URL. */
tg_page(0, 'add_poll_game.php', [], ['mode' => 'save', 'source' => 'manual', 'name' => 'PlKustom',
    'length_minutes' => 90, 'weight' => 3, 'max_players' => 4, 'required_players' => 3,
    'link' => 'example.org/gra', 'table' => $plTable], $plSid);
$plRow = db_one("SELECT link, bgg_id FROM poll_games WHERE name = 'PlKustom'");
ok($plRow !== null, 'the candidate saves');
ok(($plRow['link'] ?? '') === 'https://example.org/gra',
   'with its link sanitised, a bare domain gaining https://');

$plPage = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($plPage, 'href="https://example.org/gra"') !== false,
   'and the candidate name renders as a link to it');

/* The admin option gates it exactly as it gates a game's custom link — and
 * hides it without destroying it, so switching back on restores the links. */
tg_set_opt('allow_custom_game_links', '0');
options_load();
$plPageOff = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($plPageOff, 'https://example.org/gra') === false, 'switching the option off hides the link');
ok(strpos($plPageOff, 'PlKustom') !== false, 'while the candidate itself still shows');
ok((string)db_val("SELECT link FROM poll_games WHERE name = 'PlKustom'") === 'https://example.org/gra',
   'and the stored value is untouched, so turning it back on restores it');
tg_set_opt('allow_custom_game_links', '1');
options_load();

section('every poll card links candidate names the same way');
/* Five themes render candidates, and each had its own hand-built BGG URL —
 * which by construction could not honour a custom link. They all go through
 * game_link() now, so a change to link policy lands everywhere at once. */
foreach (glob(TG_APP_ROOT . '/templates/*/poll_card.php') as $plCard) {
    $plTheme = basename(dirname($plCard));
    $plSrc = file_get_contents($plCard);
    ok(strpos($plSrc, 'boardgamegeek.com/boardgame') === false,
       "$plTheme's poll card no longer hand-builds a BGG URL");
    ok(strpos($plSrc, 'game_link($c)') !== false,
       "$plTheme's poll card uses game_link() instead");
}

tg_result();
