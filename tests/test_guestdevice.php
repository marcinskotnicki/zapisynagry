<?php
/* "The same visitor" without an account or an email: the browser id (cookie)
 * and, optionally, the network (IP).
 *
 *   - guest entries are stamped: votes, sign-ups, games, polls — hashes only,
 *     the IP only while an "or network" setting is on; logged-in entries never;
 *   - poll votes cast without an email can be withdrawn from the same browser
 *     (guest_cancel_vote_device, default 'browser'), or network ('browser_ip');
 *     not from elsewhere, not when 'off', not under registered/admins
 *     verification; a forged vote id from the form does nothing;
 *   - games / sign-ups / polls without an email under noemail_edit_mode
 *     'browser' / 'browser_ip': buttons and actions only for the author's
 *     browser (network); 'everyone' and 'admins' as before; entries WITH an
 *     email still go through the email challenge;
 *   - a poll that becomes a game hands the stamps on (proposer → game, voters
 *     → players), and back again when it is reopened.
 */
require __DIR__ . '/harness.php';
tg_setup();

$D1 = str_repeat('a1', 20);   // "my" browser
$D2 = str_repeat('b2', 20);   // somebody else's
$IP_HOME = '10.0.0.9';        // the harness default
$IP_AWAY = '172.16.5.5';
$as = function ($dev, $ip = null) { return [$dev !== null ? ['guest_device' => $dev] : [], $ip ? ['REMOTE_ADDR' => $ip] : []]; };
$get = function ($script, $q, $dev, $ip = null) use ($as) {
    [$c, $s] = $as($dev, $ip);
    return tg_render('GET', 0, $script, $q, [], null, $c, $s);
};
$post = function ($script, $q, $p, $dev, $ip = null, $sid = null) use ($as) {
    [$c, $s] = $as($dev, $ip);
    return tg_render('POST', 0, $script, $q, $p, $sid, $c, $s);
};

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
db_run("INSERT INTO poll_games (poll_id,name,max_players,required_players) VALUES (?,'Azul',6,6)", [$pollId]);
$azul = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,start_time,max_players,added_by_user_id,brings_name) VALUES (?,?,?,'Root','17:00',6,?,'Ala')",
       [$tableId, $eventId, $dayId, $alaId]);
$root = (int)db()->lastInsertId();
foreach (['antibot_delay_form' => '0', 'antibot_delay_click' => '0', 'allow_polls' => '1',
          'verification_method' => 'email_match', 'require_email' => '0'] as $k => $v) tg_set_opt($k, $v);
$h1 = hash('sha256', $D1);
$exists = function ($table, $id) { return (bool)db_val("SELECT 1 FROM $table WHERE id = ?", [$id]); };

section('stamping');
ok(opt('guest_cancel_vote_device') === 'browser' && opt('noemail_edit_mode') === 'everyone',
   "defaults: votes from the same browser; games/sign-ups unchanged ('everyone')");
$post('vote.php', ['poll_game' => $azul], ['poll_game' => $azul, 'name' => 'Kuba', 'email' => '', 'knows' => 2], $D1);
$kuba = db_one("SELECT * FROM poll_votes WHERE name = 'Kuba'");
ok($kuba && $kuba['guest_device'] === $h1, "a guest vote stores the HASH of this browser's id");
ok($kuba['guest_device'] !== $D1 && strpos(json_encode($kuba), $D1) === false, 'never the id itself');
ok($kuba['guest_ip'] === null, 'and no IP, while no setting uses one');
$post('sign_up.php', ['game' => $root], ['game' => $root, 'name' => 'Ola', 'email' => '', 'knows' => 2], $D1);
$ola = db_one("SELECT * FROM players WHERE name = 'Ola'");
ok($ola && $ola['guest_device'] === $h1, 'a guest sign-up too');
tg_render('POST', $alaId, 'vote.php', ['poll_game' => $azul], ['poll_game' => $azul, 'knows' => 2], null, ['guest_device' => $D1]);
$alaVote = db_one('SELECT * FROM poll_votes WHERE user_id = ?', [$alaId]);
ok($alaVote && $alaVote['guest_device'] === null && $alaVote['guest_ip'] === null, 'a logged-in vote is not stamped');
$cookieSet = tg_eval('$_COOKIE = []; guest_device_id(true); echo strlen($_COOKIE["guest_device"] ?? "");');
ok($cookieSet === '40', 'a first-time guest gets a fresh random id');
tg_set_opt('guest_cancel_vote_device', 'browser_ip');
$post('vote.php', ['poll_game' => $azul], ['poll_game' => $azul, 'name' => 'Ewa', 'email' => '', 'knows' => 2], $D2, $IP_AWAY);
$ewa = db_one("SELECT * FROM poll_votes WHERE name = 'Ewa'");
ok($ewa['guest_ip'] !== null && $ewa['guest_ip'] !== $IP_AWAY && strlen($ewa['guest_ip']) === 64,
   "with an 'or network' setting on, the IP is stored — hashed");
tg_set_opt('guest_cancel_vote_device', 'browser');

section('withdrawing a vote cast without an email');
$link = 'href="cancel_vote.php?poll_game=' . $azul . '"';
ok(strpos($get('index.php', ['day' => 1], $D1), $link) !== false, 'my browser: "cancel vote" on the option I voted for');
ok(strpos($get('index.php', ['day' => 1], $D2, $IP_AWAY), $link) !== false, '(Ewa, from hers, too)');
tg_set_opt('guest_cancel_vote', '0');
ok(strpos($get('index.php', ['day' => 1], str_repeat('c3', 20), $IP_AWAY), $link) === false,
   'a stranger (other browser, other network) does not see it');
$page = $get('cancel_vote.php', ['poll_game' => $azul], $D1);
ok(strpos($page, 'Anuluj głos: Kuba') !== false && strpos($page, 'Anuluj głos: Ewa') === false,
   "the page lists MY vote by name — not Ewa's");
ok(strpos($page, 'name="cemail"') === false, 'no email form while that route is off');
$post('cancel_vote.php', ['poll_game' => $azul], ['poll_game' => $azul, 'choice' => 'device', 'vote' => $kuba['id']], $D2, $IP_AWAY);
ok($exists('poll_votes', $kuba['id']), "another browser posting my vote's id removes nothing");
$post('cancel_vote.php', ['poll_game' => $azul], ['poll_game' => $azul, 'choice' => 'device', 'vote' => $ewa['id']], $D1);
ok($exists('poll_votes', $ewa['id']), "nor can I remove Ewa's by posting hers");
$post('cancel_vote.php', ['poll_game' => $azul], ['poll_game' => $azul, 'choice' => 'device', 'vote' => $kuba['id']], $D1);
ok(!$exists('poll_votes', $kuba['id']), 'my browser removes my vote');
ok($exists('poll_votes', $ewa['id']) && $exists('poll_votes', $alaVote['id']), 'and nothing else');
ok(strpos($get('cancel_vote.php', ['poll_game' => $azul], str_repeat('c3', 20), $IP_AWAY), 'Na tym urządzeniu nie ma Twojego głosu') !== false,
   'a device with nothing to withdraw is told how it works');

section('"or network"');
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,knows_rules,guest_device,guest_ip) VALUES (?,?,'Tata',2,?,?)",
       [$azul, $pollId, hash('sha256', str_repeat('d4', 20)), tg_eval('$_SERVER["REMOTE_ADDR"]="10.0.0.9"; echo guest_ip_hash();')]);
$tata = (int)db()->lastInsertId();
$post('cancel_vote.php', ['poll_game' => $azul], ['poll_game' => $azul, 'choice' => 'device', 'vote' => $tata], $D2, $IP_HOME);
ok($exists('poll_votes', $tata), "'browser': the same network is not enough");
tg_set_opt('guest_cancel_vote_device', 'browser_ip');
ok(strpos($get('cancel_vote.php', ['poll_game' => $azul], $D2, $IP_HOME), 'Anuluj głos: Tata') !== false,
   "'browser_ip': a phone on the same wifi sees the computer's vote");
$post('cancel_vote.php', ['poll_game' => $azul], ['poll_game' => $azul, 'choice' => 'device', 'vote' => $tata], $D2, $IP_AWAY);
ok($exists('poll_votes', $tata), '…but not from another network');
$post('cancel_vote.php', ['poll_game' => $azul], ['poll_game' => $azul, 'choice' => 'device', 'vote' => $tata], $D2, $IP_HOME);
ok(!$exists('poll_votes', $tata), '…and from the same one, removes it');

section('votes WITH an email, and when it is off');
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules,guest_device) VALUES (?,?,'Zosia','z@t.pl',2,?)", [$azul, $pollId, $h1]);
$zosia = (int)db()->lastInsertId();
ok(strpos($get('cancel_vote.php', ['poll_game' => $azul], $D1), 'Anuluj głos: Zosia') === false,
   'a vote with an email is not offered by device — its address is the way');
tg_set_opt('guest_cancel_vote_device', 'off');
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,knows_rules,guest_device) VALUES (?,?,'Bartek',2,?)", [$azul, $pollId, $h1]);
$bartek = (int)db()->lastInsertId();
ok(strpos($get('index.php', ['day' => 1], $D1), $link) === false, "'off': no button");
$post('cancel_vote.php', ['poll_game' => $azul], ['poll_game' => $azul, 'choice' => 'device', 'vote' => $bartek], $D1);
ok($exists('poll_votes', $bartek), "'off': the page refuses");
tg_set_opt('guest_cancel_vote_device', 'browser');
foreach (['registered', 'admins'] as $m) {
    tg_set_opt('verification_method', $m);
    $post('cancel_vote.php', ['poll_game' => $azul], ['poll_game' => $azul, 'choice' => 'device', 'vote' => $bartek], $D1);
    ok($exists('poll_votes', $bartek), "verification '$m': guest entries are admin-only, votes too");
}
tg_set_opt('verification_method', 'email_match');
ok(strpos(tg_get(0, 'vote.php', ['poll_game' => $azul]), 'Głos oddany bez adresu e-mail możesz później anulować z tego urządzenia.') !== false,
   'the vote form tells guests (device route only)');
tg_set_opt('guest_cancel_vote', '1');
ok(strpos(tg_get(0, 'vote.php', ['poll_game' => $azul]), 'Bez adresu e-mail głos możesz później anulować z tego urządzenia, a z adresem — z każdego.') !== false,
   '(both routes)');

section('games and sign-ups without an email: noemail_edit_mode');
$delOla = 'delete_player.php?player=' . $ola['id'];
ok(strpos($get('index.php', ['day' => 1], $D2, $IP_AWAY), $delOla) !== false, "'everyone' (default): anyone sees the remove button, as before");
tg_set_opt('noemail_edit_mode', 'browser');
ok(strpos($get('index.php', ['day' => 1], $D1), $delOla) !== false, "'browser': my browser sees it");
ok(strpos($get('index.php', ['day' => 1], $D2), $delOla) === false, '…another one does not');
ok(strpos($get('index.php', ['day' => 1], $D2, $IP_HOME), $delOla) === false, '…not even on the same network');
$post('delete_player.php', ['player' => $ola['id']], ['player' => $ola['id']], $D2);
ok($exists('players', $ola['id']), '…and cannot remove the sign-up');
tg_set_opt('noemail_edit_mode', 'browser_ip');
$post('sign_up.php', ['game' => $root], ['game' => $root, 'name' => 'Piotr', 'email' => '', 'knows' => 2], $D1, $IP_HOME);
$piotr = db_one("SELECT * FROM players WHERE name = 'Piotr'");
$delPiotr = 'delete_player.php?player=' . $piotr['id'];
ok($piotr['guest_ip'] !== null, "'browser_ip': new sign-ups keep the network's hash");
ok(strpos($get('index.php', ['day' => 1], $D2, $IP_HOME), $delPiotr) !== false, '…so a phone on the same wifi sees the remove button');
ok(strpos($get('index.php', ['day' => 1], $D2, $IP_AWAY), $delPiotr) === false, '…one elsewhere does not');
ok(strpos($get('index.php', ['day' => 1], $D2, $IP_HOME), $delOla) === false,
   '(an entry from before the network was stored still needs its browser)');
$post('delete_player.php', ['player' => $piotr['id']], ['player' => $piotr['id']], $D2, $IP_AWAY);
ok($exists('players', $piotr['id']), 'another network cannot remove it');
$post('delete_player.php', ['player' => $piotr['id']], ['player' => $piotr['id']], $D2, $IP_HOME);
ok(!$exists('players', $piotr['id']), 'the same network can');
tg_set_opt('noemail_edit_mode', 'browser');
$post('delete_player.php', ['player' => $ola['id']], ['player' => $ola['id']], $D1, $IP_AWAY);
ok(!$exists('players', $ola['id']), "'browser': my browser signs me off, wherever I am");

db_run("INSERT INTO players (game_id,name,email,guest_device) VALUES (?,'Marta','marta@t.pl',?)", [$root, $h1]);
$marta = (int)db()->lastInsertId();
ok(strpos($get('index.php', ['day' => 1], $D2), 'delete_player.php?player=' . $marta) !== false,
   'a sign-up WITH an email is not affected: its button stays, the email challenge is behind it');

db_run("INSERT INTO games (table_id,event_id,day_id,name,start_time,max_players,brings_name,guest_device) VALUES (?,?,?,'Azul gościa','19:00',4,'Gość',?)",
       [$tableId, $eventId, $dayId, $h1]);
$gGame = (int)db()->lastInsertId();
$editG = 'edit_game.php?game=' . $gGame;
ok(strpos($get('index.php', ['day' => 1], $D1), $editG) !== false && strpos($get('index.php', ['day' => 1], $D2), $editG) === false,
   'a guest game without an email: edit/delete only from the browser that added it');
ok(strpos($get('edit_game.php', ['game' => $gGame], $D2), 'name="name"') === false, '…another browser is turned away from the edit page');
ok(strpos($get('edit_game.php', ['game' => $gGame], $D1), 'name="name"') !== false, '…mine gets it');
foreach (['blossom', 'classic', 'tableau', 'schematic', 'glass', 'space'] as $tp) {
    $th1 = tg_render('GET', 0, 'index.php', ['day' => 1], [], null, ['guest_device' => $D1, 'template' => $tp]);
    $th2 = tg_render('GET', 0, 'index.php', ['day' => 1], [], null, ['guest_device' => $D2, 'template' => $tp]);
    ok(strpos($th1, $editG) !== false && strpos($th2, $editG) === false, "the $tp theme follows the same rule");
}
tg_set_opt('noemail_edit_mode', 'admins');
ok(strpos($get('index.php', ['day' => 1], $D1), $editG) === false, "'admins': not even the author's browser, as before");
tg_set_opt('noemail_edit_mode', 'everyone');
ok(strpos($get('index.php', ['day' => 1], $D2), $editG) !== false, "'everyone': anyone, as before");
tg_set_opt('verification_method', 'none');
tg_set_opt('noemail_edit_mode', 'browser');
ok(strpos($get('index.php', ['day' => 1], $D2), $editG) !== false, "verification 'none': the setting does not apply (all open), as before");
tg_set_opt('verification_method', 'email_match');

section('a poll becoming a game, and back');
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time,guest_device) VALUES (?,?,?,'Gość','21:00',?)",
       [$tableId, $eventId, $dayId, $h1]);
$p2 = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,max_players,required_players) VALUES (?,'Cascadia',2,2)", [$p2]);
$casc = (int)db()->lastInsertId();
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,knows_rules,guest_device) VALUES (?,?,'Kasia',2,?)", [$casc, $p2, $h1]);
ok(strpos($get('index.php', ['day' => 1], $D2), 'edit_poll.php?poll=' . $p2) === false
   && strpos($get('index.php', ['day' => 1], $D1), 'edit_poll.php?poll=' . $p2) !== false,
   "a guest poll without an email: managed from its author's browser only");
$post('vote.php', ['poll_game' => $casc], ['poll_game' => $casc, 'name' => 'Leon', 'email' => '', 'knows' => 2], $D2);
$won = db_one("SELECT * FROM games WHERE name = 'Cascadia'");
ok($won && $won['guest_device'] === $h1, "the game it became keeps the PROPOSER's browser, not the deciding voter's");
$pl = db_all('SELECT name, guest_device FROM players WHERE game_id = ? ORDER BY id', [(int)($won['id'] ?? 0)]);
ok(count($pl) === 2 && $pl[0]['guest_device'] === $h1 && $pl[1]['guest_device'] === hash('sha256', $D2),
   'each voter, now a player, keeps their own — so each can resign from their browser');
$back = tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/polls.php', true) . '; $r = poll_row_from_game([], ' . var_export(['table_id' => 1, 'event_id' => 1, 'day_id' => 1, 'start_time' => '21:00',
        'comment' => null, 'explain_rules' => 0, 'require_email' => 0, 'notify_owner' => 1, 'brings_name' => 'G', 'brings_email' => null,
        'brings_user_id' => null, 'guest_device' => $h1, 'guest_ip' => 'x'], true) . '); echo $r["guest_device"] . "|" . $r["guest_ip"];');
ok($back === $h1 . '|x', 'reopened as a poll, it is still the same author');

section('strings');
$plL = require TG_APP_ROOT . '/languages/pl.php';
$enL = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_guest_cancel_vote_device', 'opt_guest_cancel_vote_device_off', 'opt_guest_cancel_vote_device_browser',
          'opt_guest_cancel_vote_device_browser_ip', 'opt_guest_cancel_vote_device_note', 'opt_noemail_edit_browser',
          'opt_noemail_edit_browser_ip', 'vote_cancel_device_head', 'vote_cancel_device_btn', 'vote_cancel_email_head',
          'vote_cancel_email_intro', 'vote_cancel_device_none', 'vote_cancel_device_gone', 'vote_device_cancel_note',
          'vote_both_cancel_note'] as $k) {
    ok(isset($plL[$k], $enL[$k]) && $plL[$k] !== $enL[$k], "$k in pl and en");
}
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$opts = tg_get((int)db()->lastInsertId(), 'admin.php', ['tab' => 'options']);
ok(preg_match('~<select id="guest_cancel_vote_device".*?</select>~s', $opts, $m)
   && substr_count($m[0], '<option') === 3 && strpos($m[0], 'Z tej samej przeglądarki lub sieci (adres IP)') !== false,
   'the votes setting is on the options page, three choices');
ok(preg_match('~<select id="noemail_edit_mode".*?</select>~s', $opts, $m)
   && substr_count($m[0], '<option') === 4 && strpos($m[0], 'Tylko z przeglądarki, z której je dodano') !== false,
   'the no-email dropdown has the two new choices');
$ipBefore = (int)db_val("SELECT COUNT(*) FROM poll_votes WHERE guest_ip IS NOT NULL")
          + (int)db_val("SELECT COUNT(*) FROM players WHERE guest_ip IS NOT NULL");
tg_set_opt('noemail_edit_mode', 'browser');
tg_set_opt('guest_cancel_vote_device', 'browser');
tg_eval('guest_ip_forget_if_unused();');
ok($ipBefore > 0 && (int)db_val("SELECT COUNT(*) FROM poll_votes WHERE guest_ip IS NOT NULL")
                  + (int)db_val("SELECT COUNT(*) FROM players WHERE guest_ip IS NOT NULL") === 0,
   'with no "or network" setting left, the stored network hashes are wiped');
$ok = strpos(file_get_contents(TG_APP_ROOT . '/inc/admin/options.php'), 'guest_ip_forget_if_unused();') !== false;
ok($ok, '…which saving (and importing) the settings does');
tg_result();
