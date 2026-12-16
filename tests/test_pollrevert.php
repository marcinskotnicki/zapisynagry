<?php
/* "If someone leaves the game this poll picks": the game turns back into the
 * poll it came from.
 *
 *   1. The setting: a dropdown on the add and edit forms, "do nothing" by
 *      default, unknown values refused.
 *   2. The rules on their own: when it may turn back (and with what deadline),
 *      and how people are recognised (account, email, name only without both).
 *   3. What a resolution keeps: a snapshot only for a poll decided by reaching
 *      the minimum with the setting on; the note in the automatic comment.
 *      Plus two things that were lost on EVERY resolution and are not any
 *      more: the game's links, and voters' "no emails" choice.
 *   4. End to end through delete_player.php: the poll comes back at the same
 *      address, with the game's later changes, its players as votes, its
 *      comments, minus everything the leaver cast; the right people are
 *      emailed; the log says so.
 *   5. The timing rules end to end, the "still at its minimum" cases, and
 *      another option winning straight away when it still has its minimum.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Wieczór',1,'tok')");
$eventId = (int)db()->lastInsertId();
$dayDate = date('Y-m-d', time() + 3 * 86400);
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,'$dayDate','00:00','23:59')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
foreach (['allow_polls' => '1', 'antibot_delay_form' => '0', 'antibot_delay_click' => '0', 'notify_mode' => 'always',
          'start_within_event_hours' => '0'] as $k => $v) tg_set_opt($k, $v);

$MAILBOX = TG_TMP . '/rv_mailbox.txt';
@unlink($MAILBOX);
function rv_post($uid, $script, array $get, array $post) {
    global $MAILBOX;
    $sid = 'rv' . $GLOBALS['tg_nonce'] . (++$GLOBALS['tg_seq']);
    $code = 'session_id(' . var_export($sid, true) . '); session_start(); $_SESSION=[];'
        . ($uid ? ' $_SESSION["user_id"]=' . (int)$uid . ';' : '')
        . ' $_SESSION["csrf"]="tgtoken"; session_write_close(); session_id(' . var_export($sid, true) . ');'
        . ' $_SERVER["REQUEST_METHOD"]="POST"; $_SERVER["SCRIPT_NAME"]="/' . $script . '"; $_SERVER["REQUEST_URI"]="/' . $script . '";'
        . ' $_SERVER["REMOTE_ADDR"]="10.0.0.9"; $_SERVER["HTTP_HOST"]="klub.test";'
        . ' $_GET=' . var_export($get, true) . '; $_POST=' . var_export($post, true) . '; $_POST["csrf"]="tgtoken";'
        . ' $_REQUEST=array_merge($_GET,$_POST); require ' . var_export(TG_APP_ROOT . '/' . $script, true) . ';';
    return (string)shell_exec('php -d ' . escapeshellarg('sendmail_path=cat >> ' . $MAILBOX) . ' -r ' . escapeshellarg($code) . ' 2>&1');
}
function rv_mail() {
    global $MAILBOX;
    $raw = is_file($MAILBOX) ? file_get_contents($MAILBOX) : '';
    @unlink($MAILBOX);
    $out = [];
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
function rv_to($mails, $needle) {
    $to = [];
    foreach ($mails as $m) if (strpos($m['subject'], $needle) !== false) $to[] = $m['to'];
    sort($to);
    return $to;
}
/**
 * A poll by Ala with options [name => [required, max, [[voterName, email|null, userId|null], ...]]].
 * Votes are written directly (no resolution). Returns [pollId, [name => optionId]].
 */
function rv_poll($mode, array $options, array $extra = []) {
    global $tableId, $eventId, $dayId, $alaId;
    $cols = array_merge(['table_id' => $tableId, 'event_id' => $eventId, 'day_id' => $dayId, 'proposer_name' => 'Ala',
        'proposer_email' => 'ala@t.pl', 'proposer_user_id' => $alaId, 'start_time' => '18:00', 'add_self' => 0,
        'revert_mode' => $mode, 'show_results' => 1], $extra);
    db_run('INSERT INTO polls (' . implode(',', array_keys($cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')',
           array_values($cols));
    $p = (int)db()->lastInsertId();
    $ids = [];
    foreach ($options as $name => [$req, $max, $voters]) {
        db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight,link,manual_link)
                VALUES (?,?,?,?,60,2,?,?)", [$p, $name, $req, $max, "https://example.org/$name", "https://example.org/$name.pdf"]);
        $ids[$name] = $o = (int)db()->lastInsertId();
        foreach ($voters as $v) rv_vote_row($p, $o, $v);
    }
    return [$p, $ids];
}
function rv_vote_row($pollId, $optionId, array $v) {
    db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,user_id,knows_rules,notify) VALUES (?,?,?,?,?,0,?)",
           [$optionId, $pollId, $v[0], $v[1] ?? null, $v[2] ?? null, $v[3] ?? 1]);
}
/** PHP run in the app, with mail() delivering into $MAILBOX (so a mail sent on
 *  the way cannot mix error output into the answer). */
function rv_eval($php) {
    global $MAILBOX;
    $code = 'require ' . var_export(TG_APP_ROOT . '/inc/bootstrap.php', true) . '; require_once '
        . var_export(TG_APP_ROOT . '/inc/polls.php', true) . '; require_once ' . var_export(TG_APP_ROOT . '/inc/notify.php', true) . '; ' . $php;
    return trim((string)shell_exec('php -d ' . escapeshellarg('sendmail_path=cat >> ' . $MAILBOX) . ' -r ' . escapeshellarg($code) . ' 2>&1'));
}
function rv_resolve($pollId) {
    return (int)rv_eval('echo (int)poll_check_resolve(' . (int)$pollId . ');');
}
function rv_player($gameId, $name) {
    return db_one('SELECT * FROM players WHERE game_id = ? AND name = ?', [$gameId, $name]);
}
/** The admin removes a player through the real page; returns its output. */
function rv_leave($gameId, $name) {
    $p = rv_player($gameId, $name);
    return rv_post($GLOBALS['adminId'], 'delete_player.php', ['player' => $p['id']], ['player' => $p['id']]);
}
function rv_snap($gameId) {
    return json_decode((string)db_val('SELECT poll_snapshot FROM games WHERE id = ?', [$gameId]), true);
}
function rv_set_snap($gameId, array $changes) {
    $s = rv_snap($gameId);
    $s['poll'] = array_merge($s['poll'], $changes);
    db_run('UPDATE games SET poll_snapshot = ? WHERE id = ?', [json_encode($s, JSON_UNESCAPED_UNICODE), $gameId]);
}
function rv_votes($pollId) {
    $out = [];
    foreach (db_all('SELECT g.name AS opt, v.name AS who FROM poll_votes v JOIN poll_games g ON g.id = v.poll_game_id
                     WHERE v.poll_id = ? ORDER BY g.id, v.id', [$pollId]) as $r) $out[$r['opt']][] = $r['who'];
    return $out;
}

section('the setting');
$fresh = new PDO('sqlite::memory:');
$fresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$pc = array_column($fresh->query('PRAGMA table_info(polls)')->fetchAll(PDO::FETCH_ASSOC), 'dflt_value', 'name');
$gc = array_column($fresh->query('PRAGMA table_info(games)')->fetchAll(PDO::FETCH_ASSOC), 'dflt_value', 'name');
ok(($pc['revert_mode'] ?? null) === "'off'", "polls.revert_mode defaults to 'off'");
ok(array_key_exists('poll_snapshot', $gc) && $gc['poll_snapshot'] === null, 'games.poll_snapshot exists, empty by default');

$add = tg_get($alaId, 'add_poll.php', ['table' => $tableId]);
ok(strpos($add, '<select id="p_revert" name="revert_mode">') !== false, 'the new-poll form has the dropdown');
ok(preg_match('/<option value="off" selected>Nic nie rób — gra zostaje z mniejszą liczbą graczy<\/option>/', $add) === 1,
   '"do nothing" is the default');
ok(strpos($add, '>Przywróć ankietę, jeśli termin głosowania jeszcze nie minął<') !== false
   && strpos($add, '>Przywróć ankietę; jeśli termin minął, przedłuż głosowanie o godzinę<') !== false, 'with both other choices');
ok(strpos($add, 'Działa tylko, gdy ankietę rozstrzygnęło zebranie minimalnej liczby graczy') !== false, 'and a note saying when it applies');

$draft = ['table_id' => $tableId, 'name' => 'Ala', 'email' => 'ala@t.pl', 'comment' => '', 'start_time' => '18:00',
    'explain_rules' => 0, 'add_self' => 0, 'require_email' => 0, 'allow_others' => 0, 'show_results' => 0, 'others_library' => 0,
    'wait_deadline' => 0, 'deadline_hours' => 0, 'notify_votes' => 0, 'revert_mode' => 'off',
    'games' => [['name' => 'Gamma', 'length_minutes' => 60, 'weight' => 2, 'max_players' => 4, 'thumbnail' => '', 'bgg_id' => 0,
                 'language' => '', 'required_players' => 3, 'manual_link' => '', 'link' => '']]];
foreach (['extend' => 'extend', 'before_deadline' => 'before_deadline', 'off' => 'off', 'whatever' => 'off'] as $sent => $want) {
    $before = (int)db_val('SELECT COALESCE(MAX(id),0) FROM polls');
    tg_page_session($alaId, 'add_poll.php', ['table' => $tableId],
        ['do' => 'finish', 'table' => $tableId, 'name' => 'Ala', 'email' => 'ala@t.pl', 'start_time' => '18:00',
         'deadline_hours' => 0, 'revert_mode' => $sent], ['poll_draft' => $draft]);
    ok(db_val('SELECT revert_mode FROM polls WHERE id > ?', [$before]) === $want, "created with '$sent' -> stored '$want'");
}
$ep = (int)db_val("SELECT id FROM polls WHERE revert_mode = 'extend'");
ok(preg_match('/<option value="extend" selected>/', tg_get($alaId, 'edit_poll.php', ['poll' => $ep])) === 1, 'the edit form shows the stored choice');
$save = function ($extra) use ($ep, $alaId) {
    tg_page($alaId, 'edit_poll.php', ['poll' => $ep], array_merge(['action' => 'save', 'poll' => $ep, 'name' => 'Ala',
        'email' => 'ala@t.pl', 'start_time' => '18:00', 'explain_rules' => 0, 'comment' => ''], $extra));
};
$save(['revert_mode' => 'before_deadline']);
ok(db_val("SELECT revert_mode FROM polls WHERE id = $ep") === 'before_deadline', 'edit: changed');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE detail = 'Poll #$ep revert_mode -> before_deadline'") === 1, 'and logged');
$save([]);
ok(db_val("SELECT revert_mode FROM polls WHERE id = $ep") === 'before_deadline', 'a save without the field leaves it alone');
$save(['revert_mode' => 'nonsense']);
ok(db_val("SELECT revert_mode FROM polls WHERE id = $ep") === 'off', 'an unknown value becomes "do nothing"');
db_run('DELETE FROM polls');

section('the timing rules');
$rule = function ($mode, $deadline, $startIn) {
    $now = 1700000000;
    $r = tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/polls.php', true) . '; var_export(poll_revert_deadline('
        . var_export($mode, true) . ', ' . var_export($deadline === null ? null : date('Y-m-d H:i:s', $now + $deadline), true)
        . ', ' . ($now + $startIn) . ', ' . $now . '));');
    return $r === 'false' ? false : ($r === 'NULL' ? null : (strtotime(trim($r, "'")) - $now));
};
ok($rule('off', 3600, 86400) === false, 'do nothing: never');
ok($rule('before_deadline', 3600, 86400) === 3600, 'deadline ahead: turns back, keeping that deadline');
ok($rule('before_deadline', null, 86400) === null, 'no deadline at all: turns back, still without one');
ok($rule('before_deadline', -60, 86400) === false, 'deadline passed: stays a game');
ok($rule('extend', 3600, 86400) === 3600, 'reopen: deadline ahead keeps it');
ok($rule('extend', -60, 86400) === 3600, 'reopen: deadline passed -> voting reopens for an hour');
ok($rule('extend', -60, 3600) === 3600, '...when the game starts exactly an hour from now');
ok($rule('extend', -60, 3599) === false, '...but not when it starts within the hour');
ok($rule('extend', null, 600) === null, 'no deadline and starting soon: turns back (nothing to reopen)');
ok($rule('before_deadline', 3600, 0) === false && $rule('extend', -60, -60) === false, 'never once the game has started');

section('recognising the same person');
$same = function ($a, $b) {
    return tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/polls.php', true) . '; echo poll_same_person('
        . var_export($a, true) . ', ' . var_export($b, true) . ') ? "y" : "n";') === 'y';
};
ok($same(['user_id' => 5, 'name' => 'A'], ['user_id' => 5, 'name' => 'B']), 'same account, whatever the names');
ok(!$same(['user_id' => 5, 'email' => 'x@t.pl'], ['user_id' => 6, 'email' => 'x@t.pl']), 'two accounts are two people');
ok($same(['user_id' => 5, 'email' => 'X@t.pl'], ['email' => 'x@T.pl', 'name' => 'Zupełnie inne']), 'one account, one guest: by email, any case');
ok($same(['name' => 'Celina'], ['name' => ' celina ']), 'no account, no email on either side: by name');
ok(!$same(['name' => 'Celina'], ['name' => 'Celina', 'email' => 'c@t.pl']), 'never by name when one side has an address');
ok(!$same(['name' => 'Celina', 'user_id' => 3], ['name' => 'Celina']), 'or an account');
ok(!$same(['name' => ''], ['name' => '']), 'two blank names are not a match');

section('what a resolution keeps');
[$p0, $o0] = rv_poll('off', ['Alfa' => [2, 4, [['Ala', 'ala@t.pl', $alaId], ['Bob', 'bob@t.pl', null, 0]]]]);
$g0 = rv_resolve($p0);
$s0 = json_decode((string)db_val("SELECT poll_snapshot FROM games WHERE id = $g0"), true);
ok($g0 > 0 && ($s0['reason'] ?? null) === 'quota' && ($s0['poll']['revert_mode'] ?? null) === 'off',
   '"do nothing": the poll is still kept (for the author\'s reopen button), marked as not turning back by itself');
ok(strpos((string)db_val("SELECT comment FROM comments WHERE game_id = $g0 ORDER BY id LIMIT 1"), 'wróci do ankiety') === false,
   'and its automatic comment says nothing about turning back');
$gr = db_one("SELECT * FROM games WHERE id = $g0");
ok($gr['link'] === 'https://example.org/Alfa' && $gr['manual_link'] === 'https://example.org/Alfa.pdf',
   "the game keeps the option's link and rules link (both used to be lost)");
ok((int)rv_player($g0, 'Bob')['notify'] === 0 && (int)rv_player($g0, 'Ala')['notify'] === 1,
   'a voter who opted out of emails stays opted out as a player (they used to be opted back in)');

[$p1, $o1] = rv_poll('before_deadline', ['Alfa' => [2, 4, [['Ala', 'ala@t.pl', $alaId], ['Bob', 'bob@t.pl']]], 'Beta' => [3, 4, [['Bob', 'bob@t.pl']]]],
                     ['deadline' => date('Y-m-d H:i:s', time() + 86400)]);
$g1 = rv_resolve($p1);
$s1 = rv_snap($g1);
ok(is_array($s1) && (int)$s1['poll']['id'] === $p1 && (int)$s1['winner'] === $o1['Alfa'], 'reached its minimum with the setting on: snapshot of the poll');
ok(count($s1['games']) === 2 && count($s1['votes']) === 3, 'every option and every vote');
$auto = db_one("SELECT * FROM comments WHERE game_id = $g1 ORDER BY id LIMIT 1");
ok($auto['name'] === 'Wyniki ankiety' && strpos($auto['comment'], 'Alfa — 2') !== false, 'the automatic comment still has the results');
ok(strpos($auto['comment'], 'Jeśli ktoś zrezygnuje i zostanie mniej niż 2 graczy, ta gra wróci do ankiety — o ile stanie się to przed końcem głosowania (' . substr($s1['poll']['deadline'], 0, 16) . ')') !== false,
   'and says the game may go back to the poll, until when');
ok((int)$s1['auto_comment_id'] === (int)$auto['id'], 'remembered, so it can be dropped on the way back');

[$p2] = rv_poll('extend', ['Alfa' => [1, 4, [['Ala', 'ala@t.pl', $alaId]]]], ['show_results' => 0]);
$g2 = rv_resolve($p2);
$auto2 = db_one("SELECT * FROM comments WHERE game_id = $g2");
ok($auto2 && $auto2['name'] === 'Z ankiety' && strpos($auto2['comment'], 'przedłużone o godzinę') !== false,
   'results hidden: the note still gets a comment of its own');

[$p3, $o3] = rv_poll('extend', ['Alfa' => [3, 4, [['Ala', 'ala@t.pl', $alaId]]]], ['deadline' => '2020-01-01 00:00:00']);
rv_eval('poll_resolve_expired();');
$g3 = (int)db_val("SELECT id FROM games WHERE id > $g2 ORDER BY id DESC LIMIT 1");
ok($g3 > 0 && (rv_snap($g3)['reason'] ?? null) === 'deadline'
   && strpos((string)db_val("SELECT comment FROM comments WHERE game_id = $g3 ORDER BY id LIMIT 1"), 'wróci do ankiety') === false,
   'decided by the deadline: kept, but marked so — it may never have had its minimum, so no turning back by itself (and no note)');
[$p4] = rv_poll('extend', ['Alfa' => [3, 4, [['Ala', 'ala@t.pl', $alaId]]]]);
tg_page($adminId, 'end_poll.php', ['poll' => $p4], ['poll' => $p4]);
$g4 = (int)db_val("SELECT id FROM games ORDER BY id DESC LIMIT 1");
ok($g4 > $g3 && (rv_snap($g4)['reason'] ?? null) === 'manual', 'ended by hand: kept, marked as such');

section('back to the poll, end to end');
/* Alfa needs 3: Ala (account), Bob (email), Celina (name only). Beta: Bob,
 * Celina, Dawid. Gamma: Bob alone. The third Alfa vote goes through vote.php. */
[$p5, $o5] = rv_poll('before_deadline', [
    'Alfa'  => [3, 4, [['Ala', 'ala@t.pl', $alaId], ['Bob', 'bob@t.pl']]],
    'Beta'  => [4, 4, [['Bob', 'bob@t.pl'], ['Celina', null], ['Dawid', 'dawid@t.pl']]],
    'Gamma' => [4, 4, [['Bob', 'BOB@t.pl']]],
], ['deadline' => date('Y-m-d H:i:s', time() + 86400), 'comment' => 'Stary opis']);
db_run("INSERT INTO poll_comments (poll_id,name,comment) VALUES ($p5,'Dawid','Kto tłumaczy zasady?')");
tg_page(0, 'vote.php', ['poll_game' => $o5['Alfa']], ['poll_game' => $o5['Alfa'], 'knows' => 2, 'name' => 'Celina', 'email' => '']);
$g5 = (int)db_val("SELECT id FROM games WHERE name = 'Alfa' ORDER BY id DESC LIMIT 1");
ok($g5 > $g4 && (int)db_val("SELECT COUNT(*) FROM polls WHERE id = $p5") === 0 && rv_snap($g5), 'fixture: the vote made it a game, with a snapshot');
$origAlfaVoteIds = array_column(rv_snap($g5)['votes'], 'id', 'name');

/* Life goes on: the game is edited, discussed, and Ewa signs up directly. */
db_run("UPDATE games SET start_time = '19:30', comment = 'Nowy opis', manual_link = 'https://example.org/nowe.pdf' WHERE id = $g5");
db_run("INSERT INTO comments (game_id,name,comment) VALUES ($g5,'Ala','Przyniosę przekąski')");
db_run("INSERT INTO players (game_id,name,email,knows_rules,is_reserve) VALUES ($g5,'Ewa','ewa@t.pl',1,0)");

/* Ewa leaves: 3 remain, the minimum is 3 -> stays a game. */
rv_mail();
rv_leave($g5, 'Ewa');
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $g5") === 1 && (int)db_val("SELECT COUNT(*) FROM polls WHERE id = $p5") === 0,
   'someone leaves but it still has its minimum: stays a game');
ok(rv_to(rv_mail(), 'wróciła do ankiety') === [], 'and nobody is told anything about a poll');
db_run("INSERT INTO players (game_id,name,email,knows_rules,is_reserve) VALUES ($g5,'Ewa','ewa@t.pl',1,0)");

/* Bob leaves: Ala, Celina, Ewa remain — still 3. Then Ewa again: 2 < 3. */
rv_leave($g5, 'Bob');
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $g5") === 1, 'Bob leaves, Ewa (direct sign-up) keeps it at 3: still a game');
rv_mail();
rv_leave($g5, 'Ewa');
$m = rv_mail();
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $g5") === 0, 'Ewa leaves, 2 of 3 remain: the game is gone');
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id = $p5") === 1, '...and the poll is back, at its original id');
$back = db_one("SELECT * FROM polls WHERE id = $p5");
ok($back['start_time'] === '19:30' && $back['comment'] === 'Nowy opis', "with the game's later changes (time, description)");
ok($back['revert_mode'] === 'before_deadline' && (int)$back['show_results'] === 1, "and the poll's own settings");
ok(db_val('SELECT manual_link FROM poll_games WHERE id = ?', [$o5['Alfa']]) === 'https://example.org/nowe.pdf',
   "the winning option carries the game's changes too");
$votes = rv_votes($p5);
ok(($votes['Alfa'] ?? []) === ['Ala', 'Celina'], 'Alfa: the players still in the game (Bob, who left earlier, is not)');
ok(($votes['Beta'] ?? []) === ['Bob', 'Celina', 'Dawid'] && ($votes['Gamma'] ?? []) === ['Bob'],
   "the other options as they were — only the person who triggered it (Ewa) loses votes, and she had none there");
$alfaRows = db_all('SELECT * FROM poll_votes WHERE poll_game_id = ? ORDER BY id', [$o5['Alfa']]);
ok((int)$alfaRows[0]['id'] === (int)$origAlfaVoteIds['Ala'], "a voter's vote comes back as the same vote (same id, same place in line)");
ok((int)$alfaRows[1]['knows_rules'] === 2, "with what their player row said");
$pcs = array_column(db_all("SELECT name, comment FROM poll_comments WHERE poll_id = $p5 ORDER BY id"), 'comment');
ok($pcs === ['Kto tłumaczy zasady?', 'Przyniosę przekąski'], 'the discussion is back, including what was said on the game — without the automatic comment');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'poll_reverted' AND detail LIKE ?", ["Alfa -> poll #$p5 (Ewa)%"]) === 1, 'logged');
ok(rv_to($m, 'Gra „Alfa” wróciła do ankiety') === ['ala@t.pl', 'bob@t.pl', 'dawid@t.pl'],
   'emailed: the proposer and every voter with an address — not Ewa');
ok(rv_to($m, 'zrezygnował') === [] && count(array_filter($m, function ($x) { return strpos($x['subject'], 'Rezygnacja') !== false; })) === 0,
   'and no separate "somebody resigned" mail about a game that no longer exists');
$mb = $m[0]['body'] ?? '';
ok(strpos($mb, 'Ewa zrezygnował(a) z gry „Alfa”') !== false && strpos($mb, 'wymaganego minimum (3)') !== false
   && strpos($mb, 'Głosowanie potrwa do ' . substr($back['deadline'], 0, 16)) !== false, 'saying who left, the minimum, and until when voting runs');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'id="poll-' . $p5 . '"') !== false, 'the poll is on the page again');

/* The poll can win again, and turn back again. */
tg_page(0, 'vote.php', ['poll_game' => $o5['Alfa']], ['poll_game' => $o5['Alfa'], 'knows' => 0, 'name' => 'Filip', 'email' => 'filip@t.pl']);
$g5b = (int)db_val("SELECT id FROM games WHERE name = 'Alfa' ORDER BY id DESC LIMIT 1");
ok($g5b > $g5 && rv_snap($g5b), 'a new vote makes it a game again, with a new snapshot');
rv_leave($g5b, 'Filip');
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id = $p5") === 1, 'and it turns back again just the same');

section('the leaver loses ALL their votes; a name-only leaver is matched by name');
/* Celina (name only) is in Alfa; she also voted Beta (name only), and a
 * different Celina with an address voted Gamma. */
[$p6, $o6] = rv_poll('before_deadline', [
    'Alfa'  => [2, 4, [['Ala', 'ala@t.pl', $alaId], ['Celina', null]]],
    'Beta'  => [4, 4, [['Celina', null], ['Bob', 'bob@t.pl']]],
    'Gamma' => [4, 4, [['Celina', 'celina@t.pl'], ['Ala', 'ala@t.pl', $alaId]]],
]);
$g6 = rv_resolve($p6);
rv_leave($g6, 'Celina');
$v6 = rv_votes($p6);
ok(($v6['Alfa'] ?? []) === ['Ala'] && ($v6['Beta'] ?? []) === ['Bob'], 'her votes everywhere are gone');
ok(($v6['Gamma'] ?? []) === ['Celina', 'Ala'], 'but not the Celina with an address — a different person, as far as anyone can tell');

[$p7, $o7] = rv_poll('before_deadline', [
    'Alfa' => [2, 4, [['Ala', 'ala@t.pl', $alaId], ['Bob', 'bob@t.pl']]],
    'Beta' => [4, 4, [['Robert', 'BOB@T.PL'], ['Dawid', 'dawid@t.pl']]],
]);
$g7 = rv_resolve($p7);
rv_leave($g7, 'Bob');
ok((rv_votes($p7)['Beta'] ?? []) === ['Dawid'], 'by address, whatever name they used elsewhere');

section('another option still at its minimum wins straight away');
/* Beta has 3 of 3 without the leaver, Alfa won first (earlier option). */
[$p8, $o8] = rv_poll('before_deadline', [
    'Alfa' => [2, 4, [['Ala', 'ala@t.pl', $alaId], ['Hania', 'hania@t.pl']]],
    'Beta' => [3, 4, [['Ola', 'ola@t.pl'], ['Iza', 'iza@t.pl'], ['Kuba', 'kuba@t.pl']]],
]);
$g8 = rv_resolve($p8);
ok(db_val("SELECT name FROM games WHERE id = $g8") === 'Alfa', 'fixture: Alfa won (the earlier option)');
rv_mail();
rv_leave($g8, 'Hania');
$m = rv_mail();
$beta = (int)db_val("SELECT id FROM games WHERE name = 'Beta' AND event_id = $eventId ORDER BY id DESC LIMIT 1");
ok($beta > $g8 && (int)db_val("SELECT COUNT(*) FROM polls WHERE id = $p8") === 0, 'Beta, still at 3 of 3, wins at once');
ok(count(db_all("SELECT id FROM players WHERE game_id = $beta")) === 3, 'with its three voters as players');
ok(in_array('ola@t.pl', rv_to($m, 'wróciła do ankiety'), true) && in_array('ola@t.pl', rv_to($m, 'Ankieta rozstrzygnięta'), true),
   'voters hear both: the game went back to the poll, and the poll is decided');

[$p9, $o9] = rv_poll('before_deadline', [
    'Alfa' => [2, 4, [['Ala', 'ala@t.pl', $alaId], ['Ola', 'ola@t.pl']]],
    'Beta' => [3, 4, [['Ola', 'ola@t.pl'], ['Iza', 'iza@t.pl'], ['Kuba', 'kuba@t.pl']]],
]);
$g9 = rv_resolve($p9);
rv_leave($g9, 'Ola');
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id = $p9") === 1 && (rv_votes($p9)['Beta'] ?? []) === ['Iza', 'Kuba'],
   "but not when the leaver's own vote was what kept it there — it stays a poll");

section('the timing rules, end to end');
$mk = function ($mode, $deadline) use ($alaId) {
    [$p, $o] = rv_poll($mode, ['Alfa' => [2, 4, [['Ala', 'ala@t.pl', $alaId], ['Bob', 'bob@t.pl']]]]);
    $g = rv_resolve($p);
    rv_set_snap($g, ['deadline' => $deadline]);
    return [$p, $g];
};
[$pa, $ga] = $mk('before_deadline', date('Y-m-d H:i:s', time() - 60));
rv_leave($ga, 'Bob');
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $ga") === 1, '"if not closed yet", voting already closed: stays a game');

[$pb, $gb] = $mk('extend', date('Y-m-d H:i:s', time() - 60));
rv_mail();
rv_leave($gb, 'Bob');
$dl = db_val("SELECT deadline FROM polls WHERE id = $pb");
ok($dl !== null && abs(strtotime($dl) - (time() + 3600)) < 30, '"reopen": voting closed -> back to the poll, open for another hour');
ok(strpos(rv_mail()[0]['body'] ?? '', 'Głosowanie potrwa do ' . substr($dl, 0, 16)) !== false, 'and the email says until when');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'poll_reverted' AND detail LIKE ?", ["% deadline -> $dl"]) === 1, 'the log notes the new deadline');

/* Starting within the hour: a day and start time 30 minutes from now. */
$soon = time() + 1800;
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,2,?,'00:00','23:59')", [date('Y-m-d', $soon)]);
$soonDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$soonDay,1)");
$soonTable = (int)db()->lastInsertId();
[$pc1, $oc1] = rv_poll('extend', ['Alfa' => [2, 4, [['Ala', 'ala@t.pl', $alaId], ['Bob', 'bob@t.pl']]]],
                       ['day_id' => $soonDay, 'table_id' => $soonTable, 'start_time' => date('H:i', $soon),
                        'deadline' => date('Y-m-d H:i:s', time() - 60)]);
$gc1 = rv_resolve($pc1);
rv_leave($gc1, 'Bob');
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $gc1") === 1, '"reopen", but the game starts within the hour: stays a game');
[$pc2, $oc2] = rv_poll('before_deadline', ['Alfa' => [2, 4, [['Ala', 'ala@t.pl', $alaId], ['Bob', 'bob@t.pl']]]],
                       ['day_id' => $soonDay, 'table_id' => $soonTable, 'start_time' => date('H:i', $soon),
                        'deadline' => date('Y-m-d H:i:s', time() + 600)]);
$gc2 = rv_resolve($pc2);
rv_leave($gc2, 'Bob');
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id = $pc2") === 1, '...while one still inside its voting time goes back, however close the start');

[$pd, $od] = rv_poll('off', ['Alfa' => [2, 4, [['Ala', 'ala@t.pl', $alaId], ['Bob', 'bob@t.pl']]]]);
$gd = rv_resolve($pd);
rv_leave($gd, 'Bob');
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $gd") === 1, '"do nothing": the game stays a player short, as before');

section('language keys');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['poll_revert_mode', 'poll_revert_off', 'poll_revert_before_deadline', 'poll_revert_extend', 'poll_revert_mode_note',
          'poll_revert_comment_heading', 'poll_revert_note', 'poll_revert_note_until', 'poll_revert_note_extend',
          'ntf_pollback_subject', 'ntf_pollback_body', 'ntf_pollback_deadline', 'ntf_pollback_open', 'logact_poll_reverted'] as $k) {
    ok(isset($pl[$k], $en[$k]) && $pl[$k] !== $en[$k], "$k in pl and en");
}

tg_result();
