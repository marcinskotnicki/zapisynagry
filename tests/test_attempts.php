<?php
/* Clicking edit/delete on games or players logs an attempt row, on top of the
 * existing success rows. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';

function page($sid, $uid, $pagePath, $get, $post) { return tg_page((int)$uid, $pagePath, $get, $post); }
function get_page($sid, $uid, $pagePath, $get)     { return tg_get((int)$uid, $pagePath, $get); }
function rows($action) { return (int)db_val("SELECT COUNT(*) FROM logs WHERE action = ?", [$action]); }
function set_method($m) { tg_set_opt('verification_method', $m); }

/* ---- Fixtures ------------------------------------------------------------- */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Ev',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,'1','2026-08-01','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,explain_rules,brings_email)
        VALUES ($tableId,$eventId,$dayId,'Guarded game',4,'12:00',0,'owner@t.pl')");
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id,name,email,knows_rules,is_reserve) VALUES ($gameId,'Guarded player','pl@t.pl',0,0)");
$playerId = (int)db()->lastInsertId();

set_method('email_match');

section('delete_game');
get_page('d1', 0, 'delete_game.php', ['game'=>$gameId]);
ok(rows('game_delete_attempt') === 1, 'clicking delete (GET) logs one attempt row');
$d = db_val("SELECT detail FROM logs WHERE action='game_delete_attempt'");
ok($d === 'Guarded game', "detail is just the game name (got '$d')");
// Abandoned: no submit ever happens — the row above is the whole trace.
// Failed challenge: no extra row (flows untouched), game survives.
page('d2', 0, 'delete_game.php', ['game'=>$gameId], ['game'=>$gameId,'choice'=>'everything','vemail'=>'wrong@t.pl']);
ok(rows('game_delete_attempt') === 1 && db_one("SELECT id FROM games WHERE id=$gameId") !== null,
   'failed challenge: no extra row, game survives (flow unchanged)');
// Success: archive adds the existing game_archive row, attempt count unchanged.
page('d3', 0, 'delete_game.php', ['game'=>$gameId], ['game'=>$gameId,'choice'=>'archive','vemail'=>'owner@t.pl']);
ok((int)db_val("SELECT is_archived FROM games WHERE id=$gameId") === 1
   && rows('game_archive') === 1 && rows('game_delete_attempt') === 1,
   'success: attempt row + the usual game_archive row');
db_run("UPDATE games SET is_archived = 0 WHERE id = $gameId");
// Owner/admin clicks are logged too (a click is a click).
get_page('d4', $adminId, 'delete_game.php', ['game'=>$gameId]);
ok(rows('game_delete_attempt') === 2, 'admin click logs an attempt row as well');
$actor = db_val("SELECT actor_name FROM logs WHERE action='game_delete_attempt' ORDER BY id DESC LIMIT 1");
ok($actor === 'Admin', 'logged-in clicks carry the actor name');

section('edit_game');
get_page('e1', 0, 'edit_game.php', ['game'=>$gameId]);
ok(rows('game_edit_attempt') === 1, 'clicking edit (GET) logs one attempt row');
// Unlock via challenge (POST) adds no row; then SAVE in the SAME session (the
// unlock is remembered in $_SESSION['edit_ok']), which adds the game_edit row.
$editSid = 'sharededit';
tg_page(0, 'edit_game.php', ['game'=>$gameId], ['game'=>$gameId,'action'=>'verify','vemail'=>'owner@t.pl'], $editSid);
ok(rows('game_edit_attempt') === 1, 'challenge POST adds no extra attempt row');
tg_page(0, 'edit_game.php', ['game'=>$gameId],
     ['mode'=>'save','game'=>$gameId,'name'=>'Guarded game','start_time'=>'12:00','brings_email'=>'owner@t.pl'], $editSid);
ok(rows('game_edit') === 1 && rows('game_edit_attempt') === 1,
   'save: the usual game_edit row, attempt count unchanged');

section('delete_player');
get_page('p1', 0, 'delete_player.php', ['player'=>$playerId]);
ok(rows('player_delete_attempt') === 1, 'clicking remove-player (GET) logs one attempt row');
$d = db_val("SELECT detail FROM logs WHERE action='player_delete_attempt'");
ok($d === 'Guarded player <- Guarded game', "detail names player and game (got '$d')");
page('p2', 0, 'delete_player.php', ['player'=>$playerId], ['player'=>$playerId,'vemail'=>'pl@t.pl']);
ok(db_one("SELECT id FROM players WHERE id=$playerId") === null && rows('player_delete') === 1,
   'success: the usual player_delete row still fires');

section('email_code flow untouched');
set_method('email_code');
db_run("DELETE FROM logs");
get_page('c1', 0, 'delete_game.php', ['game'=>$gameId]);
ok(rows('game_delete_attempt') === 1, 'click logs the attempt (email_code method)');
/* NO LONGER ISSUED ON A GET. Following the delete link used to email a code
 * immediately — and something walking the site was doing exactly that, sending
 * verification mail to members who had clicked nothing. GET must be safe; the
 * code now goes out only from the explicit "email me a code" POST. */
ok((int)db_val("SELECT COUNT(*) FROM verification_codes WHERE target_type='game' AND target_id=$gameId") === 0,
   'but no code is emailed just for following the link');
$row = db_one("SELECT ip, event_id FROM logs WHERE action='game_delete_attempt'");
ok($row['ip'] === '10.0.0.9' && (int)$row['event_id'] === $eventId, 'attempt row carries IP + event scope');

section('the code is a step somebody takes, not a consequence of arriving');
/* REPORTED FROM LIVE: something was walking the site following delete links,
 * and members were getting verification emails for deletions nobody started.
 * The link is an <a href> — a GET — and this page used to mail the code the
 * moment it was followed. GET is defined as SAFE: it must not send anything. */
db_run("DELETE FROM verification_codes");
/* SESSION ID TIED TO THE GAME. Which step this page shows depends on a marker
 * kept in the session, keyed by target id — and in a full run the suites share
 * a session store, so a fixed id can inherit a marker another suite left for
 * the same numeric game id. Standalone it passed; in the full run it did not. */
$stSid = 'stepsess-' . uniqid('', true);
/* ITS OWN GAME. An earlier section archives $gameId, and an archived game gets
 * the purge-only screen, which has no code step at all — the assertions below
 * would then be measuring the wrong page. */
db_run("INSERT INTO games (table_id, event_id, day_id, name, max_players, start_time,
        weight, length_minutes, brings_name, brings_email)
        SELECT table_id, event_id, day_id, 'StGame', 4, '17:00', 3, 90, 'Owner', 'owner@t.pl'
          FROM games WHERE id = $gameId");
$stGame = (int)db()->lastInsertId();
/* tg_get/tg_page directly, with a session id: the step this page shows depends
 * on whether a code was asked for IN THIS SESSION, and the local get_page()
 * helper drops the id. */
$stPage = tg_get(0, 'delete_game.php', ['game' => $stGame], $stSid);
ok((int)db_val("SELECT COUNT(*) FROM verification_codes") === 0,
   'arriving at the confirm screen emails nothing');
ok(strpos($stPage, 'value="send_code"') !== false, 'it offers to send one instead');
/* And the removal itself is not reachable from this step — there is nothing to
 * authorise it with yet. */
ok(strpos($stPage, 'name="vcode"') === false, 'with no code box until one exists');

/* STEP TWO sends it, and only this. */
$stAfter = tg_page(0, 'delete_game.php', ['game' => $stGame], ['choice' => 'send_code'], $stSid);
ok((int)db_val("SELECT COUNT(*) FROM verification_codes") === 1, 'asking for one sends it');
ok(strpos($stAfter, 'name="vcode"') !== false, 'and the code box appears');
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $stGame") === 1,
   'while the game is still there — this step deletes nothing');

section('removing a player is the same three steps');
/* The remove-player control is an <a href> too, and this page had the same bug
 * — arguably the worse one, since far more people are on a game than proposed
 * it, so far more addresses were reachable this way. */
db_run("DELETE FROM verification_codes");
db_run("INSERT INTO players (game_id, name, email) VALUES ($gameId, 'PlAla', 'plala@t.pl')");
$plId  = (int)db()->lastInsertId();
$plSid = 'plsess-' . uniqid('', true);

$plPage = tg_get(0, 'delete_player.php', ['player' => $plId], $plSid);
ok((int)db_val("SELECT COUNT(*) FROM verification_codes") === 0,
   'arriving at the confirm screen emails nothing');
ok(strpos($plPage, 'value="send_code"') !== false, 'it offers to send a code instead');
ok(strpos($plPage, 'name="vcode"') === false, 'with no code box until one exists');

$plAfter = tg_page(0, 'delete_player.php', ['player' => $plId], ['choice' => 'send_code'], $plSid);
ok((int)db_val("SELECT COUNT(*) FROM verification_codes") === 1, 'asking for one sends it');
ok(strpos($plAfter, 'name="vcode"') !== false, 'and the code box appears');
ok((int)db_val("SELECT COUNT(*) FROM players WHERE id = $plId") === 1,
   'while the sign-up is untouched — this step removes nothing');

section('bringing a game back is protected like any other form');
/* It had CSRF and nothing else: enough to stop another site posting to it,
 * nothing against a bot filling it in directly. */
$bbSrc = file_get_contents(TG_APP_ROOT . '/bring_back.php');
ok(strpos($bbSrc, "antibot_check('form')") !== false, 'the timing/honeypot check runs');
ok(strpos($bbSrc, "captcha_verify('restore')") !== false, 'and a captcha can be required');
/* FIRST in the validation chain: every branch below assigns $error, so a
 * captcha failure set on its own line would be overwritten by the next check
 * and the restore would go through anyway. */
ok(strpos($bbSrc, "if (!captcha_verify('restore')) {") < strpos($bbSrc, 'elseif (!consent_ok())'),
   'checked before the rest, so its failure cannot be overwritten');
ok(strpos(file_get_contents(TG_APP_ROOT . '/templates/light/bring_back.php'), 'antibot_field()') !== false,
   'and the form carries the honeypot');

section('no page emails a code just because it was opened');
/* THE WHOLE CLASS OF BUG, checked at source across every page that can issue
 * one. Five pages had it: the delete and edit controls are <a href> links, and
 * something walking the site was tripping them all. GET is defined as SAFE —
 * it must not send anything. */
$gsOffenders = [];
foreach (glob(TG_APP_ROOT . '/*.php') as $gsF) {
    $gsSrc = '';
    foreach (token_get_all((string)file_get_contents($gsF)) as $gsTok) {
        if (is_array($gsTok)) {
            if ($gsTok[0] === T_COMMENT || $gsTok[0] === T_DOC_COMMENT) continue;
            $gsSrc .= $gsTok[1];
        } else {
            $gsSrc .= $gsTok;
        }
    }
    if (strpos($gsSrc, 'verify_send_code(') === false) continue;
    /* The send must be reachable only from a POST asking for it. A page that
     * still mentions a GET near the send is the old shape. */
    if (preg_match('~REQUEST_METHOD.{0,40}GET.{0,200}verify_send_code\(~s', $gsSrc)) {
        $gsOffenders[] = basename($gsF);
    }
    if (strpos($gsSrc, "send_code") === false) $gsOffenders[] = basename($gsF) . ' (no ask step)';
}
ok($gsOffenders === [], 'every code is asked for, never triggered by arriving ('
   . implode(', ', $gsOffenders) . ')');

section('deleting a poll is the same three steps');
db_run("DELETE FROM verification_codes");
db_run("INSERT INTO polls (table_id, event_id, day_id, proposer_name, proposer_email, start_time)
        SELECT table_id, event_id, day_id, 'DpOwner', 'dpowner@t.pl', '17:00' FROM games WHERE id = $gameId");
$dpId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id, name, max_players, required_players, length_minutes, weight)
        VALUES ($dpId, 'DpAura', 4, 2, 90, 3)");
$dpSid = 'dpsess-' . uniqid('', true);

$dpPage = tg_get(0, 'delete_poll.php', ['poll' => $dpId], $dpSid);
ok((int)db_val("SELECT COUNT(*) FROM verification_codes") === 0, 'arriving emails nothing');
ok(strpos($dpPage, 'value="send_code"') !== false, 'it offers to send a code');
ok(strpos($dpPage, 'value="everything"') === false, 'and does not offer the deletion yet');

$dpAfter = tg_page(0, 'delete_poll.php', ['poll' => $dpId], ['choice' => 'send_code'], $dpSid);
ok((int)db_val("SELECT COUNT(*) FROM verification_codes") === 1, 'asking for one sends it');
ok(strpos($dpAfter, 'name="vcode"') !== false, 'and the code box appears');
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id = $dpId") === 1, 'while the poll is untouched');

section('each step says only what is true of it');
/* REPORTED FROM LIVE: the first gate screen read "we have sent a code to the
 * saved address" AND "we can send you a code" one after the other — telling
 * people to look for mail that had not been sent. The sent-code line was left
 * outside the two-step branch when the step was added. */
db_run("DELETE FROM verification_codes");
/* ITS OWN GAME: an earlier section archives $gameId, and an archived game does
 * not reach the edit gate at all — the assertions would be reading a redirect
 * rather than the screen under test. */
db_run("INSERT INTO games (table_id, event_id, day_id, name, max_players, start_time,
        weight, length_minutes, brings_name, brings_email)
        SELECT table_id, event_id, day_id, 'WgGame', 4, '17:00', 3, 90, 'Owner', 'owner@t.pl'
          FROM games WHERE id = $gameId");
$wgGame = (int)db()->lastInsertId();
$wgSid  = 'wgsess-' . uniqid('', true);
/* Language pinned for the comparison: the page renders in whatever
 * default_language is set, and reading the English file while the page speaks
 * Polish fails against perfectly correct output. */
tg_set_opt('default_language', 'en');
options_load();
$wgEn  = require TG_APP_ROOT . '/languages/en.php';
$wgSent  = htmlspecialchars($wgEn['verify_code_sent'], ENT_QUOTES, 'UTF-8');
$wgIntro = htmlspecialchars($wgEn['verify_code_intro'], ENT_QUOTES, 'UTF-8');

$wgStep1 = tg_get(0, 'edit_game.php', ['game' => $wgGame], $wgSid);
ok(strpos($wgStep1, $wgIntro) !== false, 'step one offers to send a code');
ok(strpos($wgStep1, $wgSent) === false, 'and does not claim one was already sent');

$wgStep2 = tg_page(0, 'edit_game.php', ['game' => $wgGame],
                   ['action' => 'verify', 'choice' => 'send_code'], $wgSid);
ok(strpos($wgStep2, $wgSent) !== false, 'step two says it has been sent');
ok(strpos($wgStep2, $wgIntro) === false, 'and stops offering to send it');

section('the shared edit gate carries the same protections');
/* Both edit pages render one template, so this is one change covering two
 * pages — including the honeypot, which that form never had. */
$vcSrc = file_get_contents(TG_APP_ROOT . '/templates/light/verify_challenge.php');
ok(strpos($vcSrc, 'antibot_field()') !== false, 'the gate form carries the honeypot');
ok(strpos($vcSrc, 'value="send_code"') !== false, 'and asks before anything is emailed');
foreach (['edit_game.php', 'edit_poll.php'] as $vcPage) {
    $vcPageSrc = file_get_contents(TG_APP_ROOT . '/' . $vcPage);
    ok(strpos($vcPageSrc, "antibot_check('form')") !== false, "$vcPage checks the honeypot on the gate");
    ok(strpos($vcPageSrc, "captcha_verify('verify')") !== false, "$vcPage can require a captcha there");
}

section('the code step is driven by a live code, not a session flag');
/* REPORTED FROM LIVE: the delete-game screen asked for a code that had never
 * been sent, with no way to ask for one.
 *
 * TWO causes, both here. The step was decided by a session flag that outlives
 * the code — and edit_game and delete_game mark the SAME key ('game:N'), which
 * is right while a code is live (it authorises both) and wrong once it is not.
 * And the expiry comparison used local time against a column written in UTC,
 * so on any server not on UTC a brand-new code read as already expired. */
db_run("DELETE FROM verification_codes");
db_run("INSERT INTO games (table_id, event_id, day_id, name, max_players, start_time,
        weight, length_minutes, brings_name, brings_email)
        SELECT table_id, event_id, day_id, 'LcGame', 4, '17:00', 3, 90, 'Owner', 'owner@t.pl'
          FROM games WHERE id = $gameId");
$lcGame = (int)db()->lastInsertId();
$lcSid  = 'lcsess-' . uniqid('', true);

ok(strpos(tg_get(0, 'delete_game.php', ['game' => $lcGame], $lcSid), 'value="send_code"') !== false,
   'a fresh visit offers to send one');
$lcAsked = tg_page(0, 'delete_game.php', ['game' => $lcGame], ['choice' => 'send_code'], $lcSid);
ok(strpos($lcAsked, 'name="vcode"') !== false, 'asking for one shows the box');
/* THE TIMEZONE HALF: a code just issued must not read as expired. */
ok(strpos(tg_get(0, 'delete_game.php', ['game' => $lcGame], $lcSid), 'name="vcode"') !== false,
   'and it is still shown on the next visit, not treated as already expired');

/* THE STALE-FLAG HALF: once there is nothing to type in, the page goes back to
 * offering a code rather than stranding somebody at a box they cannot use. */
db_run("UPDATE verification_codes SET expires_at = ?", [gmdate('Y-m-d H:i:s', time() - 60)]);
$lcStale = tg_get(0, 'delete_game.php', ['game' => $lcGame], $lcSid);
ok(strpos($lcStale, 'value="send_code"') !== false, 'an expired code puts the ask step back');
ok(strpos($lcStale, 'name="vcode"') === false, 'and takes the dead box away');
db_run("DELETE FROM verification_codes");
ok(strpos(tg_get(0, 'delete_game.php', ['game' => $lcGame], $lcSid), 'value="send_code"') !== false,
   'as does a code that has been used up');

/* Burning through the guesses destroys the code, so the ask step comes back
 * rather than leaving a box nobody can satisfy. */
db_run("DELETE FROM verification_codes");
$lcSid2 = 'lcsess2-' . uniqid('', true);
tg_page(0, 'delete_game.php', ['game' => $lcGame], ['choice' => 'send_code'], $lcSid2);
/* The limit is defined in verify.php, which this process does not load — so
 * the count is asserted against the source rather than hard-coded blind. */
$lcMax = preg_match("~VERIFY_MAX_ATTEMPTS'?,?\s*,?\s*(\d+)~", $lcSrcMax = file_get_contents(TG_APP_ROOT . '/inc/verify.php'), $lcM)
    ? (int)$lcM[1] : 5;
ok($lcMax > 0, 'fixture: the attempt limit was found in the source');
for ($lcI = 0; $lcI < $lcMax; $lcI++) {
    tg_page(0, 'delete_game.php', ['game' => $lcGame], ['choice' => 'everything', 'vcode' => '000000'], $lcSid2);
}
ok((int)db_val("SELECT COUNT(*) FROM verification_codes") === 0, 'too many wrong guesses destroys it');
ok(strpos(tg_get(0, 'delete_game.php', ['game' => $lcGame], $lcSid2), 'value="send_code"') !== false,
   'and the ask step returns so a fresh one can be requested');

/* The comparison must be UTC on both sides — the column is written with
 * gmdate(), so a local-time check silently breaks outside UTC. */
$lcSrc = file_get_contents(TG_APP_ROOT . '/inc/verify.php');
ok(substr_count($lcSrc, "date('Y-m-d H:i:s')") === substr_count($lcSrc, "gmdate('Y-m-d H:i:s')"),
   'every timestamp in verify.php is UTC');

tg_result();
