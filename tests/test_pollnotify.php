<?php
/* "Email me whenever someone votes": the poll proposer's own, per-poll opt-in
 * to a mail for every vote, and for every option somebody ELSE adds.
 *
 *   1. The column defaults to off; the box is on the add and edit forms,
 *      unticked, and gone when the club sends no notifications at all.
 *   2. Saving it — on add and on edit — needs an address to send to, and a
 *      forged POST cannot switch it on while the club sends nothing.
 *   3. WHO is told, checked directly: the proposer, only when they asked, and
 *      never about their own vote or option (same account, same address, or a
 *      guest who passed the edit gate).
 *   4. End to end through the real endpoints, with PHP's mail() delivering into
 *      a file: a vote mails the proposer; the vote that ENDS the poll does not
 *      (the result mail covers it); an option added by somebody else mails
 *      them; with the box off, nothing — including the unasked "option added"
 *      mail the proposer used to get.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('bob@t.pl','x','Bob',0)");
$bobId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Ankiety',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,'2026-11-21','10:00','23:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();

tg_set_opt('allow_polls', '1');
tg_set_opt('antibot_delay_form', '0');
tg_set_opt('antibot_delay_click', '0');
tg_set_opt('notify_mode', 'always');

$MAILBOX = TG_TMP . '/pn_mailbox.txt';
@unlink($MAILBOX);

/** A POST through the real endpoint, with mail() delivering into $MAILBOX. */
function pn_post($uid, $script, array $get, array $post, array $session = []) {
    global $MAILBOX;
    $sid = 'pn' . $GLOBALS['tg_nonce'] . (++$GLOBALS['tg_seq']);
    $seed = $uid ? ' $_SESSION["user_id"]=' . (int)$uid . ';' : '';
    foreach ($session as $k => $v) $seed .= ' $_SESSION[' . var_export($k, true) . ']=' . var_export($v, true) . ';';
    $code = 'session_id(' . var_export($sid, true) . '); session_start(); $_SESSION=[];' . $seed
        . ' $_SESSION["csrf"]="tgtoken"; session_write_close(); session_id(' . var_export($sid, true) . ');'
        . ' $_SERVER["REQUEST_METHOD"]="POST"; $_SERVER["SCRIPT_NAME"]="/' . $script . '"; $_SERVER["REQUEST_URI"]="/' . $script . '";'
        . ' $_SERVER["REMOTE_ADDR"]="10.0.0.9"; $_SERVER["HTTP_HOST"]="klub.test";'
        . ' $_GET=' . var_export($get, true) . '; $_POST=' . var_export($post, true) . '; $_POST["csrf"]="tgtoken";'
        . ' $_REQUEST=array_merge($_GET,$_POST); require ' . var_export(TG_APP_ROOT . '/' . $script, true) . ';';
    return (string)shell_exec('php -d ' . escapeshellarg('sendmail_path=cat >> ' . $MAILBOX) . ' -r ' . escapeshellarg($code) . ' 2>&1');
}
/** Every mail delivered since the last call, as [to, subject, body]; empties the box. */
function pn_mail() {
    global $MAILBOX;
    $raw = is_file($MAILBOX) ? file_get_contents($MAILBOX) : '';
    @unlink($MAILBOX);
    $out = [];
    // mail() writes one message per call; each starts with its To: header.
    foreach (preg_split('/(?=^To: )/m', $raw, -1, PREG_SPLIT_NO_EMPTY) as $msg) {
        if (!preg_match('/^To: (.+)$/m', $msg, $t)) continue;
        $subj = preg_match('/^Subject: (.+)$/m', $msg, $s) ? iconv_mime_decode(trim($s[1]), 0, 'UTF-8') : '';
        $parts = preg_split("/\r?\n\r?\n/", $msg, 2);
        $body = $parts[1] ?? '';
        if (preg_match('/^Content-Transfer-Encoding: base64/mi', $parts[0] ?? '')) $body = base64_decode($body);
        elseif (preg_match('/^Content-Transfer-Encoding: quoted-printable/mi', $parts[0] ?? '')) $body = quoted_printable_decode($body);
        $out[] = ['to' => trim($t[1]), 'subject' => $subj, 'body' => $body];
    }
    return $out;
}
function pn_to($mails, $needle) {   // recipients of the mails whose subject contains $needle
    $to = [];
    foreach ($mails as $m) if (strpos($m['subject'], $needle) !== false) $to[] = $m['to'];
    sort($to);
    return $to;
}
/** A live poll by Ala (account, ala@t.pl) with two candidates; returns [pollId, candA, candB]. */
function pn_poll($notifyVotes, $allowOthers = 1, $requiredA = 4) {
    global $tableId, $eventId, $dayId, $alaId;
    db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_email,proposer_user_id,start_time,allow_others_add,notify_votes,add_self)
            VALUES (?,?,?,'Ala','ala@t.pl',?,'18:00',?,?,0)", [$tableId, $eventId, $dayId, $alaId, $allowOthers, $notifyVotes]);
    $p = (int)db()->lastInsertId();
    db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight) VALUES ($p,'Alfa',$requiredA,5,60,2)");
    $a = (int)db()->lastInsertId();
    db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight) VALUES ($p,'Beta',4,5,60,2)");
    $b = (int)db()->lastInsertId();
    return [$p, $a, $b];
}
function pn_vote($uid, $cand, $name, $email) {
    return pn_post($uid, 'vote.php', ['poll_game' => $cand], ['poll_game' => $cand, 'knows' => 0, 'name' => $name, 'email' => $email]);
}

section('the setting: off by default, on both forms, gone when the club sends nothing');
$fresh = new PDO('sqlite::memory:');
$fresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$cols = array_column($fresh->query('PRAGMA table_info(polls)')->fetchAll(PDO::FETCH_ASSOC), 'dflt_value', 'name');
ok(($cols['notify_votes'] ?? null) === '0', 'polls.notify_votes exists and defaults to 0');

$add = tg_get($alaId, 'add_poll.php', ['table' => $tableId]);
ok(preg_match('/<input type="checkbox" name="notify_votes" value="1" >/', $add) === 1, 'the new-poll form offers it, unticked');
ok(strpos($add, 'Powiadamiaj mnie e-mailem o każdym nowym głosie') !== false, 'with its label');
ok(strpos($add, 'gdy ktoś inny doda grę do ankiety') !== false, 'and a note saying it covers added games too');
[$editPoll] = pn_poll(1);
$edit = tg_get($alaId, 'edit_poll.php', ['poll' => $editPoll]);
ok(preg_match('/name="notify_votes" value="1" checked/', $edit) === 1, 'the edit form shows the stored choice');
tg_set_opt('notify_mode', 'never');
ok(strpos(tg_get($alaId, 'add_poll.php', ['table' => $tableId]), 'name="notify_votes"') === false
   && strpos(tg_get($alaId, 'edit_poll.php', ['poll' => $editPoll]), 'name="notify_votes"') === false,
   'neither form offers it when the club sends no notifications');
foreach (['user_yes', 'user_no'] as $m) {
    tg_set_opt('notify_mode', $m);
    ok(strpos(tg_get($alaId, 'add_poll.php', ['table' => $tableId]), 'name="notify_votes"') !== false,
       "offered when people choose for themselves ($m)");
}
tg_set_opt('notify_mode', 'always');
tg_set_opt('default_language', 'en');
ok(strpos(tg_get($alaId, 'add_poll.php', ['table' => $tableId]), 'Email me whenever someone votes') !== false, 'English label');
tg_set_opt('default_language', 'pl');

section('saving it needs an address, and cannot be forged on');
$draft = function ($email) use ($tableId) {
    return ['table_id' => $tableId, 'name' => 'Ala', 'email' => $email, 'comment' => '', 'start_time' => '18:00',
            'explain_rules' => 0, 'add_self' => 0, 'require_email' => 0, 'allow_others' => 0, 'show_results' => 0,
            'others_library' => 0, 'wait_deadline' => 0, 'deadline_hours' => 0, 'notify_votes' => 0,
            'games' => [['name' => 'Gamma', 'length_minutes' => 60, 'weight' => 2, 'max_players' => 4, 'thumbnail' => '',
                         'bgg_id' => 0, 'language' => '', 'required_players' => 3, 'manual_link' => '', 'link' => '']]];
};
$finish = function ($uid, $email, $tick) use ($tableId, $draft) {
    $post = ['do' => 'finish', 'table' => $tableId, 'name' => 'Ala', 'email' => $email, 'start_time' => '18:00', 'deadline_hours' => 0];
    if ($tick) $post['notify_votes'] = '1';
    $before = (int)db_val('SELECT COALESCE(MAX(id),0) FROM polls');
    $h = tg_page_session($uid, 'add_poll.php', ['table' => $tableId], $post, ['poll_draft' => $draft($email)]);
    $row = db_one('SELECT * FROM polls WHERE id > ? ORDER BY id DESC LIMIT 1', [$before]);
    return [$h, $row];
};
[$h, $row] = $finish($alaId, 'ala@t.pl', true);
ok($row && (int)$row['notify_votes'] === 1, 'ticked with an address: stored as on');
[$h, $row] = $finish($alaId, 'ala@t.pl', false);
ok($row && (int)$row['notify_votes'] === 0, 'unticked: stored as off');
[$h, $row] = $finish(0, '', true);
ok(!$row && strpos($h, 'Podaj swój adres e-mail, żeby dostawać powiadomienia o głosach.') !== false,
   'ticked with no address: refused with a message saying why, nothing saved');
tg_set_opt('notify_mode', 'never');
[$h, $row] = $finish($alaId, 'ala@t.pl', true);
ok($row && (int)$row['notify_votes'] === 0, 'a forged tick while the club sends nothing is ignored');
tg_set_opt('notify_mode', 'always');

$save = function ($pollId, array $extra) {
    return tg_page($GLOBALS['alaId'], 'edit_poll.php', ['poll' => $pollId],
        array_merge(['action' => 'save', 'poll' => $pollId, 'name' => 'Ala', 'email' => 'ala@t.pl', 'start_time' => '18:00',
                     'explain_rules' => 0, 'comment' => ''], $extra));
};
[$ep] = pn_poll(0);
$save($ep, ['notify_votes' => '1']);
ok((int)db_val("SELECT notify_votes FROM polls WHERE id = $ep") === 1, 'edit: ticking it switches it on');
$save($ep, []);
ok((int)db_val("SELECT notify_votes FROM polls WHERE id = $ep") === 0, 'edit: unticking switches it off');
$h = $save($ep, ['notify_votes' => '1', 'email' => '']);
ok((int)db_val("SELECT notify_votes FROM polls WHERE id = $ep") === 0 && strpos($h, 'powiadomienia o głosach') !== false,
   'edit: ticked with the address cleared is refused');
db_run("UPDATE polls SET notify_votes = 1 WHERE id = $ep");
tg_set_opt('notify_mode', 'never');
$save($ep, []);
ok((int)db_val("SELECT notify_votes FROM polls WHERE id = $ep") === 1,
   'edit while the box is not on the form keeps the stored choice (absent is not unticked)');
tg_set_opt('notify_mode', 'always');

section('who is told — the rule itself');
$rule = function ($poll, $email = '', $uid = 0, $owner = false) {
    return tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/notify.php', true) . ';'
        . ' echo notify_poll_activity_recipient(' . var_export($poll, true) . ', ' . var_export($email, true) . ', ' . (int)$uid . ', ' . ($owner ? 'true' : 'false') . ');');
};
$p = ['notify_votes' => 1, 'proposer_email' => 'ala@t.pl', 'proposer_user_id' => $alaId];
ok($rule($p, 'gosc@t.pl') === 'ala@t.pl', 'a guest votes: the proposer is told');
ok($rule($p, '', 0) === 'ala@t.pl', 'a guest with no address: still told');
ok($rule($p, 'bob@t.pl', $bobId) === 'ala@t.pl', 'another member: told');
ok($rule($p, 'bob@t.pl', $adminId) === 'ala@t.pl', 'an admin is somebody else too');
ok($rule(['notify_votes' => 0] + $p, 'gosc@t.pl') === '', 'box off: nobody');
ok($rule($p, '', $alaId) === '', 'the proposer\'s own account: not told about themselves');
ok($rule($p, 'ALA@T.pl') === '', 'the proposer\'s own address, any case: not told');
ok($rule($p, '', 0, true) === '', 'a guest who passed this poll\'s edit gate: not told');
ok($rule(['proposer_email' => null] + $p, 'gosc@t.pl') === '', 'a proposer with no address: nobody');
tg_set_opt('notify_mode', 'never');
ok($rule($p, 'gosc@t.pl') === '', 'the club sends nothing: nobody');
tg_set_opt('notify_mode', 'user_no');
ok($rule(['notify_owner' => 0] + $p, 'gosc@t.pl') === 'ala@t.pl',
   'the per-poll box stands on its own: it does not also need the general "email me" answer');
tg_set_opt('notify_mode', 'always');

section('votes, end to end');
pn_mail();
[$p1, $a1, $b1] = pn_poll(1);
pn_vote(0, $a1, 'Gosia', 'gosia@t.pl');
$m = pn_mail();
ok(pn_to($m, 'Nowy głos w Twojej ankiecie') === ['ala@t.pl'], 'a guest\'s vote mails the proposer, and only them');
$mail = $m[0] ?? ['subject' => '', 'body' => ''];
ok(strpos($mail['subject'], 'Alfa') !== false, 'the subject names the game voted for');
ok(strpos($mail['body'], 'Gosia zagłosował(a) na „Alfa”') !== false, 'the body says who voted for what');
ok(strpos($mail['body'], '1 z 4 potrzebnych głosów') !== false, 'and where that game now stands');
ok(strpos($mail['body'], '2026-11-21 18:00') !== false, 'and which poll: its day and time');

pn_vote($bobId, $a1, 'Bob', 'bob@t.pl');
$m = pn_mail();
ok(pn_to($m, 'Nowy głos') === ['ala@t.pl'] && strpos($m[0]['body'] ?? '', '2 z 4') !== false,
   'a member\'s vote too, with the count moved on (other voters are not mailed about votes)');
pn_vote($alaId, $b1, 'Ala', 'ala@t.pl');
ok(pn_to(pn_mail(), 'Nowy głos') === [], 'the proposer voting in their own poll: no mail');

[$p0, $a0] = pn_poll(0);
pn_vote(0, $a0, 'Gosia', 'gosia@t.pl');
ok(pn_mail() === [], 'box off: a vote sends nothing at all');

/* The vote that ends the poll: the result mail goes out, the vote mail does not. */
[$p2, $a2] = pn_poll(1, 1, 2);
pn_vote(0, $a2, 'Gosia', 'gosia@t.pl');
pn_mail();
pn_vote(0, $a2, 'Hania', 'hania@t.pl');
$m = pn_mail();
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id = $p2") === 0, 'fixture: the second vote resolved the poll');
ok(pn_to($m, 'Nowy głos') === [], 'the vote that ends the poll sends no vote mail');
ok(in_array('ala@t.pl', pn_to($m, 'Ankieta rozstrzygnięta'), true), 'the proposer hears through the result mail instead');

section('the proposer\'s result mail says why the poll ended');
/* Every result mail, by recipient. */
$byTo = function ($mails) {
    $o = [];
    foreach ($mails as $x) if (strpos($x['subject'], 'Ankieta rozstrzygnięta') !== false) $o[$x['to']][] = $x['body'];
    return $o;
};
$r = $byTo($m);
ok(count($r['ala@t.pl'] ?? []) === 1, 'the proposer gets one result mail');
ok(strpos($r['ala@t.pl'][0] ?? '', 'Ankieta zakończyła się, bo gra „Alfa” zebrała wymaganą liczbę głosów (2/2).') !== false,
   'a game reaching its minimum: said so, with the count');
ok(strpos($r['hania@t.pl'][0] ?? '', 'Ankieta zakończyła się') === false && strpos($r['hania@t.pl'][0] ?? '', '„Alfa”') !== false,
   'voters get the usual mail, without the reason');

/* The proposer also voted: one mail, theirs. */
[$pv, $av] = pn_poll(0, 1, 2);
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,user_id) VALUES (?,?,'Ala','ALA@t.pl',?)", [$av, $pv, $alaId]);
pn_mail();
pn_vote(0, $av, 'Hania', 'hania@t.pl');
$r = $byTo(pn_mail());
ok(count($r['ala@t.pl'] ?? []) + count($r['ALA@t.pl'] ?? []) === 1 && strpos($r['ala@t.pl'][0] ?? '', 'zakończyła się, bo') !== false,
   'a proposer who also voted gets only their own copy, not both');

/* The deadline. */
[$pd, $ad, $bd] = pn_poll(0, 1, 4);
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email) VALUES (?,?,'Gosia','gosia@t.pl')", [$bd, $pd]);
db_run("UPDATE polls SET deadline = '2020-01-01 00:00:00' WHERE id = ?", [$pd]);
pn_mail();
shell_exec('php -d ' . escapeshellarg('sendmail_path=cat >> ' . $MAILBOX) . ' -r ' . escapeshellarg(
    'require ' . var_export(TG_APP_ROOT . '/inc/bootstrap.php', true) . '; require_once ' . var_export(TG_APP_ROOT . '/inc/polls.php', true)
    . '; require_once ' . var_export(TG_APP_ROOT . '/inc/notify.php', true) . '; poll_resolve_expired();') . ' 2>&1');
$r = $byTo(pn_mail());
ok(strpos($r['ala@t.pl'][0] ?? '', 'Ankieta zakończyła się, bo minął termin głosowania. Wygrała prowadząca gra „Beta” (1/4 głosów).') !== false,
   'the deadline: said so, with the leader and its count');

/* Ended by hand. */
[$pe, $ae] = pn_poll(0, 1, 4);
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email) VALUES (?,?,'Gosia','gosia@t.pl')", [$ae, $pe]);
pn_mail();
pn_post($adminId, 'end_poll.php', ['poll' => $pe], ['poll' => $pe]);
$r = $byTo(pn_mail());
ok(strpos($r['ala@t.pl'][0] ?? '', 'Ankieta zakończyła się, bo głosowanie zakończono ręcznie. Wygrała prowadząca gra „Alfa” (1/4 głosów).') !== false,
   'ended by hand: said so');
ok(strpos($r['gosia@t.pl'][0] ?? '', 'zakończono ręcznie') === false, '(and again only in the proposer\'s copy)');

/* Who voted for what — the proposer's copy only. The example from the request. */
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_email,proposer_user_id,start_time,add_self)
        VALUES (?,?,?,'Ala','ala@t.pl',?,'18:00',0)", [$tableId, $eventId, $dayId, $alaId]);
$pb = (int)db()->lastInsertId();
$opt = [];
foreach ([['Century', 5], ['Inferno', 4], ['Azul', 4], ['Wingspan', 4]] as [$n, $req]) {
    db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight) VALUES (?,?,?,5,60,2)", [$pb, $n, $req]);
    $opt[$n] = (int)db()->lastInsertId();
}
foreach ([['Century', 'Tomasz Z', 'tomasz@t.pl'], ['Inferno', 'Marcin S', 'marcin@t.pl'], ['Inferno', 'Ania', 'ania@t.pl'],
          ['Azul', 'Marcin S', 'marcin@t.pl'], ['Azul', 'Tomasz Z', 'tomasz@t.pl'], ['Azul', 'Kuba', 'kuba@t.pl']] as [$n, $who, $em]) {
    db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email) VALUES (?,?,?,?)", [$opt[$n], $pb, $who, $em]);
}
pn_mail();
pn_vote(0, $opt['Azul'], 'Ania', 'ania@t.pl');
$r = $byTo(pn_mail());
$own = $r['ala@t.pl'][0] ?? '';
ok(strpos($own, "Ankieta zakończyła się, bo gra „Azul” zebrała wymaganą liczbę głosów (4/4).\n\nRozkład głosów:\n"
    . "Azul (4/4): Marcin S, Tomasz Z, Kuba, Ania\nInferno (2/4): Marcin S, Ania\nCentury (1/5): Tomasz Z\nWingspan (0/4): —") !== false,
   'the proposer\'s copy lists who voted for what, most votes first, the unchosen too');
ok(strpos($r['ania@t.pl'][0] ?? 'x', 'Rozkład głosów') === false && strpos($r['marcin@t.pl'][0] ?? 'x', 'Tomasz Z') === false,
   'voters\' copies do not list anybody\'s votes');

tg_set_opt('default_language', 'en');
[$pf, $af] = pn_poll(0, 1, 1);
pn_mail();
pn_vote(0, $af, 'Gosia', 'gosia@t.pl');
$en = array_values(array_filter(pn_mail(), function ($x) { return $x['to'] === 'ala@t.pl'; }))[0]['body'] ?? '';
ok(strpos($en, 'The poll ended because "Alfa" reached the votes it needed (1/1).') !== false, 'in English too');
tg_set_opt('default_language', 'pl');

section('options somebody else adds, end to end');
$addOpt = function ($uid, $pollId, $name, array $session = []) use ($tableId) {
    return pn_post($uid, 'add_poll_game.php', ['poll' => $pollId],
        ['mode' => 'save', 'poll' => $pollId, 'table' => $tableId, 'source' => 'manual', 'name' => $name,
         'length_minutes' => 60, 'weight' => 2, 'max_players' => 4, 'required_players' => 3], $session);
};
[$p3, $a3] = pn_poll(1);
pn_vote(0, $a3, 'Gosia', 'gosia@t.pl');
pn_mail();
$addOpt($bobId, $p3, 'Delta');
$m = pn_mail();
ok((int)db_val("SELECT COUNT(*) FROM poll_games WHERE poll_id = $p3 AND name = 'Delta'") === 1, 'fixture: Bob added an option');
ok(pn_to($m, 'Nowa gra w Twojej ankiecie') === ['ala@t.pl'], 'the proposer is mailed about it');
$add = array_values(array_filter($m, function ($x) { return strpos($x['subject'], 'Nowa gra') !== false; }))[0] ?? ['subject' => '', 'body' => ''];
ok(strpos($add['subject'], 'Delta') !== false && strpos($add['body'], 'Bob dodał(a) grę „Delta”') !== false,
   'naming the game and who added it');
ok(pn_to($m, 'Zmiana w ankiecie') === ['gosia@t.pl'], 'voters still get their usual "the poll changed" mail, the proposer not a second one');

$addOpt($adminId, $p3, 'Epsilon');
ok(pn_to(pn_mail(), 'Nowa gra') === ['ala@t.pl'], 'an admin adding one counts as somebody else');
$addOpt($alaId, $p3, 'Zeta');
ok(pn_to(pn_mail(), 'Nowa gra') === [], 'the proposer adding their own option: no mail');

[$p4, $a4] = pn_poll(0);
pn_vote(0, $a4, 'Gosia', 'gosia@t.pl');
pn_mail();
$addOpt($bobId, $p4, 'Eta');
$m = pn_mail();
ok(pn_to($m, 'Nowa gra') === [] && !in_array('ala@t.pl', array_column($m, 'to'), true),
   'box off: the proposer gets nothing (the old unasked mail is gone)');
ok(pn_to($m, 'Zmiana w ankiecie') === ['gosia@t.pl'], 'while voters are still told');

/* A guest proposer who passed the edit gate is the owner too. */
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_email,start_time,allow_others_add,notify_votes,add_self)
        VALUES (?,?,?,'Gość','gosc@t.pl','18:00',1,1,0)", [$tableId, $eventId, $dayId]);
$p5 = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight) VALUES ($p5,'Theta',4,5,60,2)");
pn_mail();
$addOpt(0, $p5, 'Iota', ['poll_edit_ok' => [$p5 => true]]);
ok((int)db_val("SELECT COUNT(*) FROM poll_games WHERE poll_id = $p5 AND name = 'Iota'") === 1 && pn_to(pn_mail(), 'Nowa gra') === [],
   'a guest proposer past the edit gate adding an option: no mail to themselves');
$addOpt($bobId, $p5, 'Kappa');
ok(pn_to(pn_mail(), 'Nowa gra') === ['gosc@t.pl'], 'but somebody else adding one mails the guest proposer');

section('English mails');
tg_set_opt('default_language', 'en');
[$p6, $a6] = pn_poll(1);
pn_vote(0, $a6, 'Gosia', 'gosia@t.pl');
$m = pn_mail();
ok(strpos($m[0]['subject'] ?? '', 'New vote in your poll: Alfa') !== false
   && strpos($m[0]['body'] ?? '', 'Gosia voted for "Alfa"') !== false && strpos($m[0]['body'] ?? '', '1 of the 4 votes') !== false,
   'the vote mail in English');
tg_set_opt('default_language', 'pl');

tg_result();
