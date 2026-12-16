<?php
/* Guests cancelling their own poll vote — option guest_cancel_vote, ON by
 * default — by the email address they voted with (cancel_vote.php).
 *
 *   - the card shows "cancel vote" next to "vote" to guests, only on options
 *     that hold a guest vote with an address; never to logged-in users (they
 *     have their own button) and not when the option is off;
 *   - the right vote goes (address match is case-insensitive), nobody else's;
 *     an unknown address, or a vote without one, says so and removes nothing;
 *   - under email-code verification a code goes to the address first, and the
 *     vote goes only with that code; nothing is sent or removed on GET;
 *   - 'registered' / 'admins' verification: no button, and the page refuses;
 *   - the poll owner's own "remove vote" on edit_poll stays as it was.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Wieczór',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,?,'10:00','23:00')", [date('Y-m-d', time() + 3 * 86400)]);
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,show_results) VALUES (?,?,?,'Ala',?,'20:00',1)",
       [$tableId, $eventId, $dayId, $alaId]);
$pollId = (int)db()->lastInsertId();
$cands = [];
foreach (['Azul', 'Root'] as $n) {
    db_run("INSERT INTO poll_games (poll_id,name,max_players,required_players) VALUES (?,?,4,4)", [$pollId, $n]);
    $cands[$n] = (int)db()->lastInsertId();
}
foreach (['antibot_delay_form' => '0', 'antibot_delay_click' => '0', 'allow_polls' => '1', 'verification_method' => 'email_match'] as $k => $v) tg_set_opt($k, $v);

$vote = function ($cand, $name, $email, $uid = null) use ($pollId) {
    db_run('INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules,user_id) VALUES (?,?,?,?,2,?)',
           [$cand, $pollId, $name, $email, $uid]);
    return (int)db()->lastInsertId();
};
$exists = function ($id) { return (bool)db_val('SELECT 1 FROM poll_votes WHERE id = ?', [$id]); };
$link = function ($cand) { return 'href="cancel_vote.php?poll_game=' . $cand . '"'; };

section('the option');
ok(opt_bool('guest_cancel_vote') === true, 'ON by default');
$opts = tg_get($alaId, 'admin.php', ['tab' => 'options']);   // not an admin: the page bounces
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
$opts = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($opts, 'name="guest_cancel_vote"') !== false
   && strpos($opts, 'Niezalogowani mogą anulować swój głos, podając adres e-mail') !== false, 'on the options page, with the other poll options');
ok(strpos($opts, 'name="poll_owner_remove_votes"') !== false, "the poll owner's remove-vote option is still there");

section('the button on the card');
$h = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($h, $link($cands['Azul'])) === false, 'no guest vote yet: no cancel button');
$vNoMail = $vote($cands['Azul'], 'Bez maila', null);
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), $link($cands['Azul'])) === false, 'a vote WITHOUT an address does not bring it either');
$vJan = $vote($cands['Azul'], 'Jan', 'Jan@Example.com');
$vOla = $vote($cands['Azul'], 'Ola', 'ola@example.com');
$vAla = $vote($cands['Root'], 'Ala', 'ala@t.pl', $alaId);
$h = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($h, $link($cands['Azul'])) !== false, 'a guest vote with an address: the guest sees "cancel vote"');
ok(preg_match('~href="vote\.php\?poll_game=' . $cands['Azul'] . '"[^>]*>[^<]*</a>\s*<a[^>]*' . preg_quote($link($cands['Azul']), '~') . '~', $h),
   'right next to "vote", as both buttons');
ok(strpos($h, $link($cands['Root'])) === false, 'not on an option with only an account vote');
ok(strpos(tg_get($alaId, 'index.php', ['day' => 1]), 'cancel_vote.php') === false, 'logged-in users never see it (they have their own)');
foreach (['blossom', 'glass', 'schematic', 'schematic-compact', 'tableau', 'classic'] as $tp) {
    $th = tg_render('GET', 0, 'index.php', ['day' => 1], [], null, ['template' => $tp]);
    ok(strpos($th, $link($cands['Azul'])) !== false, "the $tp theme shows it too");
}

section('cancelling (address typed = proof, email_match)');
$f = tg_get(0, 'cancel_vote.php', ['poll_game' => $cands['Azul']]);
ok(strpos($f, 'name="cemail"') !== false && strpos($f, 'Azul') !== false, 'the page asks for the address, naming the game');
ok($exists($vJan), 'opening it removes nothing');
$sid = 'gc' . $GLOBALS['tg_nonce'];
$r = tg_page(0, 'cancel_vote.php', ['poll_game' => $cands['Azul']], ['choice' => 'find', 'cemail' => 'nikt@example.com'], $sid);
ok(strpos($r, 'Nie znaleziono głosu') !== false && $exists($vJan) && $exists($vOla), 'an unknown address: told so, nothing removed');
$r = tg_page(0, 'cancel_vote.php', ['poll_game' => $cands['Azul']], ['choice' => 'find', 'cemail' => 'ala@t.pl'], $sid);
ok(strpos($r, 'Nie znaleziono głosu') !== false, "an account's vote is not found by its address here");
tg_page(0, 'cancel_vote.php', ['poll_game' => $cands['Root']], ['choice' => 'find', 'cemail' => 'jan@example.com'], $sid);
ok($exists($vJan), "the address only finds the vote on THIS option");
tg_page(0, 'cancel_vote.php', ['poll_game' => $cands['Azul']], ['choice' => 'find', 'cemail' => ' jan@EXAMPLE.com '], $sid);
ok(!$exists($vJan), 'the right address (any case, stray spaces) removes that vote');
ok($exists($vOla) && $exists($vNoMail) && $exists($vAla), "and nobody else's");
ok(strpos(tg_get(0, 'index.php', ['day' => 1], $sid), 'Twój głos został anulowany.') !== false, 'the guest is told, at the top of the page');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'poll_unvote' AND detail = 'Jan -> Azul'") === 1, 'and it is logged');

section('email-code verification');
tg_set_opt('verification_method', 'email_code');
db_run("DELETE FROM verification_codes");
$sid = 'gk' . $GLOBALS['tg_nonce'];
$r = tg_page(0, 'cancel_vote.php', ['poll_game' => $cands['Azul']], ['choice' => 'find', 'cemail' => 'ola@example.com'], $sid);
$code = db_one("SELECT * FROM verification_codes WHERE target_type = 'vote' AND target_id = ?", [$vOla]);
ok($code && strtolower($code['email']) === 'ola@example.com', 'the address finds the vote and a code goes to THAT address');
ok($exists($vOla) && strpos($r, 'name="vcode"') !== false, 'nothing removed yet; the code box is shown');
tg_page(0, 'cancel_vote.php', ['poll_game' => $cands['Azul']], ['choice' => 'code', 'vcode' => $code['code'] === '000000' ? '111111' : '000000'], $sid);
ok($exists($vOla), 'a wrong code removes nothing');
tg_page(0, 'cancel_vote.php', ['poll_game' => $cands['Azul']], ['choice' => 'code', 'vcode' => $code['code']], 'other' . $sid);
ok($exists($vOla), "the code is no use in somebody else's session (the vote is picked by the address, server-side)");
tg_page(0, 'cancel_vote.php', ['poll_game' => $cands['Azul']], ['choice' => 'code', 'vcode' => $code['code']], $sid);
ok(!$exists($vOla), 'the right code removes the vote');
ok((int)db_val("SELECT COUNT(*) FROM verification_codes") === 0, 'and is used up');
$cnt = (int)db_val("SELECT COUNT(*) FROM verification_codes");
tg_get(0, 'cancel_vote.php', ['poll_game' => $cands['Azul']], 'gq' . $GLOBALS['tg_nonce']);
ok((int)db_val("SELECT COUNT(*) FROM verification_codes") === $cnt, 'opening the page sends nothing');

section('when it is off');
$vEw = $vote($cands['Azul'], 'Ewa', 'ewa@example.com');
foreach (['registered', 'admins'] as $m) {
    tg_set_opt('verification_method', $m);
    ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'cancel_vote.php') === false, "verification '$m': no button");
    tg_page(0, 'cancel_vote.php', ['poll_game' => $cands['Azul']], ['choice' => 'find', 'cemail' => 'ewa@example.com']);
    ok($exists($vEw), "and the page refuses");
}
tg_set_opt('verification_method', 'none');
tg_set_opt('guest_cancel_vote', '0');
tg_set_opt('guest_cancel_vote_device', 'off');   // (its own tests: test_guestdevice)
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'cancel_vote.php') === false, 'option off: no button');
tg_page(0, 'cancel_vote.php', ['poll_game' => $cands['Azul']], ['choice' => 'find', 'cemail' => 'ewa@example.com']);
ok($exists($vEw), 'and the page refuses');
ok(strpos(tg_get(0, 'vote.php', ['poll_game' => $cands['Azul']]), 'vote-cancel-hint') === false, 'nor the hint on the vote form');
tg_set_opt('guest_cancel_vote', '1');
ok(strpos(tg_get(0, 'vote.php', ['poll_game' => $cands['Azul']]), 'później sam(a) anulować ten głos') !== false,
   'option on: the guest vote form says the address lets them cancel later');
ok(strpos(tg_get($alaId, 'vote.php', ['poll_game' => $cands['Azul']]), 'vote-cancel-hint') === false, '(not to logged-in users)');
tg_page(0, 'cancel_vote.php', ['poll_game' => $cands['Azul']], ['choice' => 'find', 'cemail' => 'ewa@example.com']);
ok(!$exists($vEw), "verification 'none': the address is enough");

section('strings');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_guest_cancel_vote', 'opt_guest_cancel_vote_note', 'vote_cancel_title', 'vote_cancel_intro', 'vote_cancel_email',
          'vote_cancel_find', 'vote_cancel_code_btn', 'vote_cancel_not_found', 'vote_cancel_done', 'vote_email_cancel_note'] as $k) {
    ok(isset($pl[$k], $en[$k]) && $pl[$k] !== $en[$k], "$k in pl and en");
}

tg_result();
