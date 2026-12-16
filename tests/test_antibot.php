<?php
/* The minimum-fill-time anti-bot check: a hidden render-timestamp on 15
 * specific forms, rejected if the submission arrives faster than an admin-
 * configured threshold. Two buckets ('form' for typed input, 'click' for
 * single-button actions), both skipped entirely for logged-in users and
 * disable-able by setting the threshold to 0.
 *
 * tg_page()'s POST array lets us set af_ts directly, so timing is simulated
 * exactly rather than by actually waiting in the test. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/polls.php';
require TG_APP_ROOT . '/inc/verify.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('usr@t.pl','x','User',0)");
$userId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Testcon',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();

tg_set_opt('antibot_delay_form', '2');
tg_set_opt('antibot_delay_click', '1');
tg_set_opt('allow_polls', '1');
tg_set_opt('allow_discussions', '1');
tg_set_opt('allow_messaging', '1');
tg_set_opt('registration_mode', 'registration');
tg_set_opt('use_captcha', '0');
tg_set_opt('require_email', '0');
options_load();

/** A fresh-enough timestamp (well past the threshold) vs one submitted "now". */
function ts_ok($secondsAgo = 30) { return time() - $secondsAgo; }
/* A timestamp that must ALWAYS be too fast, for any bucket.
 *
 * This used to be a bare time(), which is a race: the click bucket's threshold
 * is 1 second, so a submission stamped now passes the moment the handler runs
 * in the next second — i.e. whenever the call crosses a second boundary. It
 * flaked exactly that way in a full-suite run while passing in isolation.
 *
 * Stamping the FUTURE removes the race entirely: `time() - $sent` is negative,
 * which is below every threshold no matter when the handler runs, and it still
 * exercises the same code path a real bot would trip. */
function ts_now() { return time() + 5; }

section('the core module');
ok(function_exists('antibot_field'), 'antibot_field() exists');
ok(function_exists('antibot_check'), 'antibot_check() exists');
ok(function_exists('antibot_min_delay'), 'antibot_min_delay() exists');

$field = antibot_field();
ok(strpos($field, 'name="af_ts"') !== false, 'the hidden field has the right name');
ok(preg_match('/value="\d+"/', $field) === 1, 'and a numeric value');
ok((int)antibot_min_delay('form') === 2, 'antibot_min_delay reads the form bucket');
ok((int)antibot_min_delay('click') === 1, 'and the click bucket');

section('antibot_check(): the decision matrix, in isolation');
$run = function ($bucket, $sentTs, $uid = 0) {
    $code = '$_POST["af_ts"] = ' . var_export((string)$sentTs, true) . ';'
          . 'antibot_check(' . var_export($bucket, true) . ');'
          . 'echo "SURVIVED";';
    return tg_eval($code, $uid);
};
ok(strpos($run('form', ts_ok()), 'SURVIVED') !== false, 'a properly-aged timestamp passes');
ok(strpos($run('form', ts_now()), 'SURVIVED') === false, 'a same-instant timestamp is rejected');
ok(strpos($run('form', ''), 'SURVIVED') === false, 'a missing timestamp is rejected (fails closed)');
ok(strpos($run('form', 'not-a-number'), 'SURVIVED') === false, 'a non-numeric timestamp is rejected');
ok(strpos($run('form', '-5'), 'SURVIVED') === false, 'a negative timestamp is rejected');
ok(strpos($run('form', ts_now(), $adminId), 'SURVIVED') !== false,
   'a logged-in user bypasses the check even with an instant timestamp');

section('a bucket set to 0 disables its check entirely');
tg_set_opt('antibot_delay_form', '0');
options_load();
ok(strpos($run('form', ts_now()), 'SURVIVED') !== false, 'form bucket at 0 lets an instant submission through');
tg_set_opt('antibot_delay_form', '2');
options_load();
ok(strpos($run('form', ts_now()), 'SURVIVED') === false, 'restored to 2s, instant submissions are rejected again');

section('every affected template carries the hidden field');
$templates = [
    'add_game_form.php', 'sign_up.php', 'poll_main.php', 'poll_candidate_form.php',
    'message_form.php', 'register_form.php', 'login.php', 'vote_form.php',
    'game_delete_confirm.php', 'player_confirm.php', 'poll_delete_confirm.php',
    'edit_poll.php', 'game_card.php', 'poll_card.php',
];
foreach ($templates as $tplFile) {
    $src = file_get_contents(TG_APP_ROOT . '/templates/light/' . $tplFile);
    ok(strpos($src, 'antibot_field()') !== false, "$tplFile embeds antibot_field()");
}
/* edit_poll.php covers several flows from one render, so it needs the field
 * in each of its forms: settings-save, option-remove and vote-remove. */
$editPollSrc = file_get_contents(TG_APP_ROOT . '/templates/light/edit_poll.php');
ok(substr_count($editPollSrc, 'antibot_field()') === 3,
   'edit_poll.php carries it in ALL its forms (settings-save, option-remove, vote-remove)');

section('poll_card.php: only the comment form is guarded, not cancel-vote');
/* Cancelling a vote is not one of the fifteen listed flows. */
$pollCardSrc = file_get_contents(TG_APP_ROOT . '/templates/light/poll_card.php');
$cancelFormPos = strpos($pollCardSrc, 'action="vote.php?poll_game=');
$cancelFormEnd = strpos($pollCardSrc, '</form>', $cancelFormPos);
$cancelForm = substr($pollCardSrc, $cancelFormPos, $cancelFormEnd - $cancelFormPos);
ok(strpos($cancelForm, 'antibot_field') === false, 'the cancel-vote form does NOT carry the field');
ok(substr_count($pollCardSrc, 'antibot_field()') === 1, 'only one antibot_field() call exists in the file');

section('real controller flows: too fast is rejected, properly timed is not');

// --- sign_up.php (form bucket) ---
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($tableId,$eventId,$dayId,'Tzolkin',4,'16:00',120,0,3.5)");
$gameId = (int)db()->lastInsertId();
tg_page(0, 'sign_up.php', ['game' => $gameId], ['knows'=>0, 'game' => $gameId, 'name' => 'Bot', 'af_ts' => (string)ts_now()]);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id=$gameId") === 0,
   'sign_up.php: an instant submission inserts nothing');
tg_page(0, 'sign_up.php', ['game' => $gameId], ['knows'=>0, 'game' => $gameId, 'name' => 'Ola', 'af_ts' => (string)ts_ok()]);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id=$gameId") === 1,
   'a properly-timed submission signs up as normal');

// --- delete_player.php (click bucket) ---
$playerId = (int)db_val("SELECT id FROM players WHERE game_id=$gameId");
tg_page(0, 'delete_player.php', ['player' => $playerId], ['player' => $playerId, 'af_ts' => (string)ts_now()]);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE id=$playerId") === 1,
   'delete_player.php: an instant submission deletes nothing');
tg_page(0, 'delete_player.php', ['player' => $playerId], ['player' => $playerId, 'af_ts' => (string)ts_ok()]);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE id=$playerId") === 0,
   'a properly-timed submission deletes as normal');

// --- add_comment.php (form bucket) ---
tg_page(0, 'add_comment.php', [], ['game' => $gameId, 'name' => 'Bot', 'comment' => 'spam spam spam', 'af_ts' => (string)ts_now()]);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE game_id=$gameId") === 0,
   'add_comment.php: an instant submission adds no comment');
tg_page(0, 'add_comment.php', [], ['game' => $gameId, 'name' => 'Ola', 'comment' => 'wygladasz super', 'af_ts' => (string)ts_ok()]);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE game_id=$gameId") === 1,
   'a properly-timed comment posts as normal');

// --- register.php (form bucket) ---
tg_page(0, 'register.php', [], [
    'email' => 'bot@t.pl', 'name' => 'Bot', 'password' => 'longenough1', 'password2' => 'longenough1',
    'af_ts' => (string)ts_now(),
]);
ok((int)db_val("SELECT COUNT(*) FROM users WHERE email='bot@t.pl'") === 0,
   'register.php: an instant submission creates no account');
tg_page(0, 'register.php', [], [
    'email' => 'human@t.pl', 'name' => 'Human', 'password' => 'longenough1', 'password2' => 'longenough1',
    'af_ts' => (string)ts_ok(),
]);
ok((int)db_val("SELECT COUNT(*) FROM users WHERE email='human@t.pl'") === 1,
   'a properly-timed registration succeeds');

// --- vote.php (click bucket) ---
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Ala',$adminId,'18:00',0,1)");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($pollId,'Alfa',5,6,90,2)");
$candId = (int)db()->lastInsertId();
tg_page(0, 'vote.php', ['poll_game' => $candId], ['knows'=>0, 'poll_game' => $candId, 'name' => 'Bot', 'af_ts' => (string)ts_now()]);
ok((int)db_val("SELECT COUNT(*) FROM poll_votes WHERE poll_game_id=$candId") === 0,
   'vote.php: an instant vote is not recorded');
tg_page(0, 'vote.php', ['poll_game' => $candId], ['knows'=>0, 'poll_game' => $candId, 'name' => 'Ola', 'af_ts' => (string)ts_ok()]);
ok((int)db_val("SELECT COUNT(*) FROM poll_votes WHERE poll_game_id=$candId") === 1,
   'a properly-timed vote is recorded');

// --- edit_poll.php: BOTH branches from one file. Uses a GUEST-owned poll
// (proposer_user_id = NULL) with verification_method = 'none', so a guest can
// edit it with no challenge — isolating the antibot check from the separate
// ownership/verification logic. (An admin/owner is a LOGGED-IN viewer and is
// therefore correctly exempt from this check by design — testing with one
// would tell us nothing about antibot_check() itself.)
tg_set_opt('verification_method', 'none');
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Guest',NULL,'18:00',0,1)");
$guestPollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($guestPollId,'Alfa',5,6,90,2)");
tg_page(0, 'edit_poll.php', ['poll' => $guestPollId],
    ['action' => 'save', 'poll' => $guestPollId, 'start_time' => '19:00', 'af_ts' => (string)ts_now()]);
ok(db_val("SELECT start_time FROM polls WHERE id=$guestPollId") === '18:00',
   'edit_poll.php save: an instant submission changes nothing');
tg_page(0, 'edit_poll.php', ['poll' => $guestPollId],
    ['action' => 'save', 'poll' => $guestPollId, 'start_time' => '19:00', 'af_ts' => (string)ts_ok()]);
ok(db_val("SELECT start_time FROM polls WHERE id=$guestPollId") === '19:00',
   'a properly-timed save succeeds');

db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($guestPollId,'Beta',5,6,90,2)");   // a second candidate, so removal is allowed
$cand2 = (int)db()->lastInsertId();
tg_page(0, 'edit_poll.php', ['poll' => $guestPollId],
    ['action' => 'remove', 'poll' => $guestPollId, 'cand' => $cand2, 'af_ts' => (string)ts_now()]);
ok((int)db_val("SELECT COUNT(*) FROM poll_games WHERE id=$cand2") === 1,
   'edit_poll.php remove: an instant submission removes nothing');
tg_page(0, 'edit_poll.php', ['poll' => $guestPollId],
    ['action' => 'remove', 'poll' => $guestPollId, 'cand' => $cand2, 'af_ts' => (string)ts_ok()]);
ok((int)db_val("SELECT COUNT(*) FROM poll_games WHERE id=$cand2") === 0,
   'a properly-timed removal succeeds');
tg_set_opt('verification_method', 'registered');

section('logged-in users bypass every check, end to end');
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($tableId,$eventId,$dayId,'Nemesis',5,'16:00',120,0,4.0)");
$g2 = (int)db()->lastInsertId();
tg_page($userId, 'sign_up.php', ['game' => $g2], ['knows'=>0, 'game' => $g2, 'name' => 'Fast', 'af_ts' => (string)ts_now()]);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id=$g2") === 1,
   'a logged-in user signs up instantly with no delay imposed');

section('a threshold of 0 disables that bucket for the real controller too');
// A guest removing a guest sign-up: only open under 'none' since 'registered'
// leaves guest entries to admins. This section is about timing, not rights.
tg_set_opt('verification_method', 'none');
tg_set_opt('antibot_delay_click', '0');
options_load();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($tableId,$eventId,$dayId,'Scythe',5,'16:00',120,0,3.0)");
$g3 = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id,name) VALUES ($g3,'Kasia')");
$p3 = (int)db()->lastInsertId();
tg_page(0, 'delete_player.php', ['player' => $p3], ['player' => $p3, 'af_ts' => (string)ts_now()]);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE id=$p3") === 0,
   'with the click bucket at 0, an instant deletion goes through');
tg_set_opt('antibot_delay_click', '1');
options_load();

section('no-op branches are exempt: back/cancel never has to meet the timing bar');
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($tableId,$eventId,$dayId,'Wingspan',5,'16:00',90,0,2.5)");
$g4 = (int)db()->lastInsertId();
// delete_game.php: 'back' must survive an instant timestamp (it does no work).
$backOut = tg_page(0, 'delete_game.php', ['game' => $g4], ['choice' => 'back', 'af_ts' => (string)ts_now()]);
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id=$g4") === 1,
   'delete_game.php "back" is a harmless no-op regardless of timing (game still exists)');
ok(strpos($backOut, 'Form submitted too quickly') === false,
   'and it is not rejected by the antibot check at all');

// vote.php: 'cancel' is not one of the fifteen listed flows.
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,user_id) VALUES ($candId,$pollId,'Human',$userId)");
$cancelOut = tg_page($userId, 'vote.php', ['poll_game' => $candId],
    ['knows'=>0, 'poll_game' => $candId, 'action' => 'cancel', 'af_ts' => (string)ts_now()]);
ok((int)db_val("SELECT COUNT(*) FROM poll_votes WHERE poll_game_id=$candId AND user_id=$userId") === 0,
   'vote.php "cancel" goes through instantly (it is exempt, not blocked — logged-in here anyway)');

section('admin options: whitelist, validation, and UI');
$optSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
ok(strpos($optSrc, "'antibot_delay_form'") !== false && strpos($optSrc, "'antibot_delay_click'") !== false,
   'both keys are in the save whitelist');

tg_page($adminId, 'admin.php', ['tab' => 'options'],
        ['antibot_delay_form' => '-5', 'antibot_delay_click' => 'abc']);
ok((int)db_val("SELECT value FROM options WHERE key='antibot_delay_form'") === 0,
   'a negative value is clamped to 0, not stored as negative');
ok((int)db_val("SELECT value FROM options WHERE key='antibot_delay_click'") === 0,
   'a non-numeric value is coerced to 0 rather than rejected outright (matches the existing numeric-field pattern)');
tg_set_opt('antibot_delay_form', '2');
tg_set_opt('antibot_delay_click', '1');
// This POST is deliberately minimal (only the two fields under test), but the
// real admin Options screen is ONE form covering every toggle at once — its
// save handler reads "checkbox absent" as "unticked" for every boolean, with
// no way to update just two number fields in isolation. So this call, exactly
// as a real partial/scripted POST would, silently switched every OTHER
// toggle in the whole app off too (allow_polls, allow_unregistered_signup,
// etc.) — restoring them here rather than letting that quietly break every
// test after this point in the file.
foreach (['allow_polls', 'allow_discussions', 'allow_messaging', 'allow_unregistered_signup'] as $k) {
    tg_set_opt($k, '1');
}
options_load();

$adminScreen = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($adminScreen, 'name="antibot_delay_form"') !== false, 'the form-bucket field is on the Options screen');
ok(strpos($adminScreen, 'name="antibot_delay_click"') !== false, 'and the click-bucket field too');

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_antibot_delay_form', 'opt_antibot_delay_form_note',
          'opt_antibot_delay_click', 'opt_antibot_delay_click_note'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

section('the module is loaded for every request, not per-controller');
/* Same lesson as captcha.php/mail.php being forgotten in a controller before —
 * something this widely needed belongs in bootstrap, not remembered per file. */
$bootSrc = file_get_contents(TG_APP_ROOT . '/inc/bootstrap.php');
ok(strpos($bootSrc, "require __DIR__ . '/antibot.php'") !== false,
   'inc/antibot.php is required from bootstrap.php itself');

section('the honeypot field itself');
$field = antibot_field();
ok(strpos($field, 'name="website"') !== false, 'the honeypot field name is "website"');
ok(strpos($field, 'type="text"') !== false, 'and it is a plain text field, not type=hidden');
ok(strpos($field, 'display:none') === false && strpos($field, 'visibility:hidden') === false,
   'hidden by off-screen position, NOT display:none/visibility:hidden (a bot tell some bots check for)');
ok(strpos($field, 'position:absolute') !== false && strpos($field, 'left:-9999px') !== false,
   'positioned off-screen instead');
ok(strpos($field, 'aria-hidden="true"') !== false, 'hidden from screen readers');
ok(strpos($field, 'tabindex="-1"') !== false, 'excluded from the tab order for a sighted keyboard user');
ok(strpos($field, 'autocomplete="off"') !== false, 'and browsers/password managers are told not to fill it');

section('antibot_check(): the honeypot, in isolation');
$runHp = function ($websiteVal, $honeypotOn = '1', $uid = 0) {
    tg_set_opt('antibot_honeypot', $honeypotOn);
    options_load();
    $code = ($websiteVal === null ? '' : '$_POST["website"] = ' . var_export($websiteVal, true) . ';')
          . '$_POST["af_ts"] = ' . var_export((string)ts_ok(), true) . ';'   // a valid timestamp, so ONLY the honeypot is under test
          . 'antibot_check("form");'
          . 'echo "SURVIVED";';
    return tg_eval($code, $uid);
};
ok(strpos($runHp(null), 'SURVIVED') !== false, 'a genuinely absent honeypot field passes (a normal browser submission)');
ok(strpos($runHp(''), 'SURVIVED') !== false, 'an empty honeypot field passes (what a real visitor sends)');
ok(strpos($runHp('http://spam.example'), 'SURVIVED') === false,
   'a FILLED honeypot field is rejected — something a real visitor never does');
ok(strpos($runHp('   '), 'SURVIVED') === false, 'whitespace-only still counts as filled (trimmed before comparing)');
ok(strpos($runHp('http://spam.example', '0'), 'SURVIVED') !== false,
   'with the feature switched off, a filled honeypot no longer matters');
ok(strpos($runHp('http://spam.example', '1', $adminId), 'SURVIVED') !== false,
   'a logged-in user bypasses the honeypot too, same exemption as the timing check');
tg_set_opt('antibot_honeypot', '1');
options_load();

section('the honeypot is independent of the timing buckets');
tg_set_opt('antibot_delay_form', '0');
tg_set_opt('antibot_delay_click', '0');
options_load();
ok(strpos($run('form', ts_now()), 'SURVIVED') !== false,
   'with both delays at 0, an instant (but honeypot-clean) submission passes');
$stillCaught = tg_eval(
    '$_POST["website"] = "http://spam.example"; $_POST["af_ts"] = ' . var_export((string)ts_now(), true) . ';'
  . 'antibot_check("form"); echo "SURVIVED";'
);
ok(strpos($stillCaught, 'SURVIVED') === false,
   'but a filled honeypot is STILL caught, even with both delays disabled');
tg_set_opt('antibot_delay_form', '2');
tg_set_opt('antibot_delay_click', '1');
options_load();

section('real controller flow: a filled honeypot is rejected end to end');
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($tableId,$eventId,$dayId,'Brass',5,'16:00',120,0,4.0)");
$gHp = (int)db()->lastInsertId();
tg_page(0, 'sign_up.php', ['game' => $gHp],
        ['knows'=>0, 'game' => $gHp, 'name' => 'Bot', 'af_ts' => (string)ts_ok(), 'website' => 'http://spam.example']);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id=$gHp") === 0,
   'sign_up.php: a filled honeypot blocks the signup, even with a perfectly-aged timestamp');
tg_page(0, 'sign_up.php', ['game' => $gHp],
        ['knows'=>0, 'game' => $gHp, 'name' => 'Ola', 'af_ts' => (string)ts_ok(), 'website' => '']);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id=$gHp") === 1,
   'an empty honeypot lets the real signup through as normal');

section('every affected template still calls antibot_field() (now emitting the honeypot too)');
/* antibot_field() now renders BOTH the timestamp and the honeypot in one call,
 * so nothing here changes template-side — this just re-confirms the call
 * sites survived and re-runs the honeypot behaviour through one of them
 * end-to-end, which the section above already did via sign_up.php. */
ok(strpos(antibot_field(), 'name="website"') !== false,
   "antibot_field()'s output carries the honeypot alongside the timestamp");

section('NO guarded form anywhere is missing the field — including forks');
/* This exists because of a real bug: the anti-bot work only ever touched
 * templates/light/, but classic/ FORKS game_card.php and has its own copy of
 * the comment form. That copy kept its csrf_field() and silently lost the
 * antibot one, so commenting from the classic theme was rejected outright —
 * the check fails closed on a missing timestamp. Per-theme parity tests only
 * catch a fork drifting from light's CONTROLS; this catches a form in ANY
 * template that posts to a guarded endpoint without the field, which is the
 * class of bug rather than the one instance.
 *
 * Any <form> whose action hits one of the fifteen guarded endpoints must carry
 * antibot_field() — matched per-form, so a file with several forms can't pass
 * on the strength of a different one. */
$guardedActions = ['add_comment.php', 'sign_up.php', 'add_game.php', 'edit_game.php',
                   'add_poll.php', 'edit_poll.php', 'add_poll_game.php', 'vote.php',
                   'message.php', 'register.php', 'login.php',
                   'delete_game.php', 'delete_player.php', 'delete_poll.php', 'edit_player.php'];
$unguarded = [];
foreach (glob(TG_APP_ROOT . '/templates/*/*.php') as $tpl) {
    $src = file_get_contents($tpl);
    // Split on form openings so each form is judged on its own contents.
    $parts = preg_split('/(?=<form\b)/', $src);
    foreach ($parts as $part) {
        if (strpos($part, '<form') !== 0) continue;
        $end  = strpos($part, '</form>');
        $form = $end === false ? $part : substr($part, 0, $end);
        if (!preg_match('/action="([^"]*)"/', $form, $am)) continue;
        $hit = false;
        foreach ($guardedActions as $act) {
            if (strpos($am[1], $act) !== false) { $hit = true; break; }
        }
        if (!$hit) continue;
        /* One deliberate exemption: a form that only submits action=cancel.
         * vote.php's cancel branch redirects BEFORE antibot_check() runs — a
         * "never mind" click does no work and shouldn't have to clear a timing
         * bar. Checked as narrowly as possible (the form must actually carry
         * that hidden value) so it can't quietly excuse anything else. */
        if (preg_match('/name="action"\s+value="cancel"/', $form)) continue;
        if (strpos($form, 'antibot_field()') === false) {
            $unguarded[] = basename(dirname($tpl)) . '/' . basename($tpl) . ' -> ' . $am[1];
        }
    }
}
ok(count($unguarded) === 0,
   'no form posting to a guarded endpoint is missing antibot_field() (' . implode(' | ', $unguarded) . ')');

section('every forked card renders the same CONTENT light\'s does');
/* A parity gap the per-theme suites missed: they pinned CONTROLS (buttons,
 * envelopes, hidden fields) but not CONTENT, so the schematic fork shipped
 * with no game thumbnail at all and every test still passed. Content fields
 * that light's card renders must appear in each fork too — checked centrally
 * here so a NEW fork inherits the check instead of having to remember it. */
$lightCard = file_get_contents(TG_APP_ROOT . '/templates/light/game_card.php');
$contentFields = [
    'thumbnail'      => 'the box art',
    'start_time'     => 'the start time',
    'length_minutes' => 'the length',
    'max_players'    => 'the player cap',
    'weight'         => 'the weight',
    'explain_rules'  => 'the rules tone',
    'brings_name'    => 'who brings it',
];
foreach ($contentFields as $field => $label) {
    ok(strpos($lightCard, $field) !== false, "light's card renders $label (fixture check)");
}
$gaps = [];
foreach (glob(TG_APP_ROOT . '/templates/*/game_card.php') as $fork) {
    $theme = basename(dirname($fork));
    if ($theme === 'light') continue;
    $src = file_get_contents($fork);
    foreach ($contentFields as $field => $label) {
        if (strpos($src, $field) === false) $gaps[] = "$theme:$field";
    }
}
ok(count($gaps) === 0,
   'no fork silently drops a content field (' . implode(' ', $gaps) . ')');

section('admin options: the toggle');
ok(strpos($optSrc, "'antibot_honeypot'") !== false, 'antibot_honeypot is in the boolean toggles whitelist');
tg_page($adminId, 'admin.php', ['tab' => 'options'], []);   // submit with the checkbox absent (unticked)
ok((int)db_val("SELECT value FROM options WHERE key='antibot_honeypot'") === 0,
   'an absent checkbox saves as off, matching every other toggle in this app');
tg_page($adminId, 'admin.php', ['tab' => 'options'], ['antibot_honeypot' => '1']);
ok((int)db_val("SELECT value FROM options WHERE key='antibot_honeypot'") === 1, 'a ticked checkbox saves as on');
// Both calls above are genuine full-form submissions (that IS what's under
// test), so — same as the earlier section — every OTHER toggle just got reset
// to off as a side effect. Restored here in case anything is ever added after
// this point in the file.
foreach (['allow_polls', 'allow_discussions', 'allow_messaging', 'allow_unregistered_signup'] as $k) {
    tg_set_opt($k, '1');
}
options_load();

$adminScreen2 = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($adminScreen2, 'name="antibot_honeypot"') !== false, 'the checkbox is on the Options screen');

section('honeypot language keys exist in both languages');
foreach (['opt_antibot_honeypot', 'opt_antibot_honeypot_note'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

tg_result();
