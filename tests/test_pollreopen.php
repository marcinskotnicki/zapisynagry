<?php
/* "Reopen the poll": the author's button on a game a poll became.
 *
 *   1. The admin option, off by default.
 *   2. Every resolution keeps the poll (with why it ended); the AUTOMATIC
 *      turn-back still only follows a poll decided by reaching its minimum.
 *   3. When the button shows: ended at the deadline, ended by hand, or below
 *      its minimum after someone left — not when reopening would only decide
 *      it again at once, not once the game has started, never with the option
 *      off; and only for whoever may edit the game. In every theme.
 *   4. The page: the poll's settings filled in (a passed deadline already
 *      moved, and said so), the options read-only; the same check as editing
 *      the game; submitting brings the poll back with the settings from the
 *      form, tells its voters (not the author), and logs it.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('bob@t.pl','x','Bob',0)");
$bobId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Wieczór',1,'tok')");
$eventId = (int)db()->lastInsertId();
$dayDate = date('Y-m-d', time() + 3 * 86400);
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,'$dayDate','00:00','23:59')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
foreach (['allow_polls' => '1', 'antibot_delay_form' => '0', 'antibot_delay_click' => '0', 'notify_mode' => 'always',
          'start_within_event_hours' => '0', 'poll_default_deadline_hours' => '48'] as $k => $v) tg_set_opt($k, $v);

$MAILBOX = TG_TMP . '/ro_mailbox.txt';
@unlink($MAILBOX);
function ro_post($uid, $script, array $get, array $post, array $session = []) {
    global $MAILBOX;
    $sid = 'ro' . $GLOBALS['tg_nonce'] . (++$GLOBALS['tg_seq']);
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
function ro_eval($php) {
    global $MAILBOX;
    $code = 'require ' . var_export(TG_APP_ROOT . '/inc/bootstrap.php', true) . '; require_once '
        . var_export(TG_APP_ROOT . '/inc/polls.php', true) . '; require_once ' . var_export(TG_APP_ROOT . '/inc/notify.php', true) . '; ' . $php;
    return trim((string)shell_exec('php -d ' . escapeshellarg('sendmail_path=cat >> ' . $MAILBOX) . ' -r ' . escapeshellarg($code) . ' 2>&1'));
}
function ro_mail() {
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
/** A poll by Ala: Alfa needs 2 (Ala, Bob), Beta needs 3 (Gosia). Extra polls columns via $extra. */
function ro_poll(array $extra = [], array $alfaVoters = null) {
    global $tableId, $eventId, $dayId, $alaId, $bobId;
    $cols = array_merge(['table_id' => $tableId, 'event_id' => $eventId, 'day_id' => $dayId, 'proposer_name' => 'Ala',
        'proposer_email' => 'ala@t.pl', 'proposer_user_id' => $alaId, 'start_time' => '18:00', 'add_self' => 0, 'show_results' => 1], $extra);
    db_run('INSERT INTO polls (' . implode(',', array_keys($cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')',
           array_values($cols));
    $p = (int)db()->lastInsertId();
    db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players) VALUES (?,'Alfa',2,4)", [$p]);
    $a = (int)db()->lastInsertId();
    db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players) VALUES (?,'Beta',3,4)", [$p]);
    $b = (int)db()->lastInsertId();
    foreach ($alfaVoters ?? [['Ala', 'ala@t.pl', $alaId], ['Bob', 'bob@t.pl', $bobId]] as $v) {
        db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,user_id) VALUES (?,?,?,?,?)", [$a, $p, $v[0], $v[1], $v[2] ?? null]);
    }
    db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email) VALUES (?,?,'Gosia','gosia@t.pl')", [$b, $p]);
    return [$p, $a, $b];
}
function ro_game_of($pollId) {
    return (int)db_val("SELECT id FROM games WHERE json_extract(poll_snapshot, '$.poll.id') = CAST(? AS INTEGER) ORDER BY id DESC LIMIT 1", [$pollId]);
}
/** The card of game $gameId on the front page, as user $uid sees it. */
function ro_card($uid, $gameId, $template = null) {
    $html = tg_get($uid, 'index.php', ['day' => 1], null, $template ? ['template' => $template] : []);
    $i = strpos($html, 'id="game-' . $gameId . '"');
    if ($i === false) return '';
    $j = strpos($html, 'id="game-', $i + 10);
    return substr($html, $i, ($j === false ? strlen($html) : $j) - $i);
}
function ro_has_button($card, $gameId) {
    return strpos($card, 'href="reopen_poll.php?game=' . $gameId . '"') !== false;
}

section('the admin option');
ok(opt_bool('allow_poll_reopen') === false, 'off by default');
$opts = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($opts, 'name="allow_poll_reopen"') !== false && strpos($opts, 'Pozwól przywracać ankiety z gier') !== false,
   'on the options page, with its label');

section('every resolution keeps the poll, and why it ended');
[$pq] = ro_poll();
ro_eval("poll_check_resolve($pq);");
[$pd] = ro_poll(['deadline' => '2020-01-01 00:00:00'], [['Ala', 'ala@t.pl', $alaId]]);
ro_eval('poll_resolve_expired();');
[$pm] = ro_poll([], [['Ala', 'ala@t.pl', $alaId]]);
ro_post($adminId, 'end_poll.php', ['poll' => $pm], ['poll' => $pm]);
foreach (['quota' => $pq, 'deadline' => $pd, 'manual' => $pm] as $why => $p) {
    $s = json_decode((string)db_val('SELECT poll_snapshot FROM games WHERE id = ?', [ro_game_of($p)]), true);
    ok(($s['reason'] ?? null) === $why && (int)$s['poll']['id'] === $p, "ended by $why: kept, with the reason");
}
/* The automatic turn-back still keeps to polls that reached their minimum. */
db_run("UPDATE games SET poll_snapshot = json_set(poll_snapshot, '$.poll.revert_mode', 'before_deadline', '$.poll.deadline', NULL) WHERE id = ?", [ro_game_of($pm)]);
db_run("INSERT INTO players (game_id,name,email) VALUES (?,'Ola','ola@t.pl')", [ro_game_of($pm)]);
$gm = ro_game_of($pm);
$ola = (int)db_val("SELECT id FROM players WHERE game_id = ? AND name = 'Ola'", [$gm]);
ro_post($adminId, 'delete_player.php', ['player' => $ola], ['player' => $ola]);
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $gm") === 1, 'a game from a poll ended by hand does not turn back by itself, whatever its setting');

section('when the button shows');
$gq = ro_game_of($pq);   // reached its minimum, full (Ala, Bob)
$gd = ro_game_of($pd);   // the deadline
ok(!ro_has_button(ro_card($alaId, $gd), $gd), 'option off: no button anywhere');
tg_set_opt('allow_poll_reopen', '1');
$card = ro_card($alaId, $gd);
ok(ro_has_button($card, $gd), 'ended at its deadline: the author sees it');
ok(strpos($card, '>Przywróć ankietę</a>') !== false, 'labelled "Przywróć ankietę"');
ok(ro_has_button(ro_card($alaId, $gm), $gm), 'ended by hand: shown');
ok(!ro_has_button(ro_card($alaId, $gq), $gq), 'reached its minimum, nobody left: hidden (it would decide itself again)');
ok(!ro_has_button(ro_card($bobId, $gd), $gd), 'another member does not see it on a member\'s game');
ok(!ro_has_button(ro_card(0, $gd), $gd), 'nor does a guest');
ok(ro_has_button(ro_card($adminId, $gd), $gd), 'an admin does');
/* Somebody leaves the full one (its poll said "do nothing"): now below 2. */
$bob = (int)db_val("SELECT id FROM players WHERE game_id = ? AND name = 'Bob'", [$gq]);
ro_post($adminId, 'delete_player.php', ['player' => $bob], ['player' => $bob]);
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $gq") === 1, 'fixture: Bob left, it stayed a game');
ok(ro_has_button(ro_card($alaId, $gq), $gq), 'reached its minimum, then someone left: shown');
/* A poll that waits for its deadline would not decide itself again. */
[$pw] = ro_poll(['wait_for_deadline' => 1, 'deadline' => '2020-01-01 00:00:00']);
ro_eval('poll_resolve_expired();');
$gw = ro_game_of($pw);
ok(ro_has_button(ro_card($alaId, $gw), $gw), 'full, but its poll waits for the deadline: shown');
/* A game the poll never had nothing to go back to. */
db_run("INSERT INTO games (table_id,event_id,day_id,name,start_time,added_by_user_id,brings_email) VALUES (?,?,?,'Zwykła','19:00',?,'ala@t.pl')",
       [$tableId, $eventId, $dayId, $alaId]);
$plain = (int)db()->lastInsertId();
ok(!ro_has_button(ro_card($alaId, $plain), $plain), 'an ordinary game: never');
/* A guest's game, under "no verification": everybody may, as with edit. */
[$pg] = ro_poll(['proposer_user_id' => null, 'proposer_email' => 'gosc@t.pl', 'deadline' => '2020-01-01 00:00:00'], [['Gość', 'gosc@t.pl']]);
ro_eval('poll_resolve_expired();');
$gg = ro_game_of($pg);
tg_set_opt('verification_method', 'none');
ok(ro_has_button(ro_card(0, $gg), $gg), 'a guest\'s game with no verification: shown to everyone, like edit');
tg_set_opt('verification_method', 'email_code');
ok(ro_has_button(ro_card(0, $gg), $gg), 'with email codes: still shown (the code is asked for on the page)');
foreach (['light', 'classic', 'tableau', 'glass', 'schematic', 'imperial', 'space', 'blossom', 'elvish', 'ironworks',
          'schematic-compact', 'starchart', 'steampunk', 'dark', 'corkboard'] as $tp) {
    ok(ro_has_button(ro_card($alaId, $gd, $tp), $gd), "theme $tp: the button is there");
}
/* Once it has started: a day and start already past. */
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,2,?,'00:00','23:59')", [date('Y-m-d')]);
$todayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$todayId,1)");
$todayTable = (int)db()->lastInsertId();
[$ps] = ro_poll(['day_id' => $todayId, 'table_id' => $todayTable, 'start_time' => '00:00', 'deadline' => '2020-01-01 00:00:00'], [['Ala', 'ala@t.pl', $alaId]]);
ro_eval('poll_resolve_expired();');
$gs = ro_game_of($ps);
$started = ro_eval('echo poll_reopen_check(db_one("SELECT * FROM games WHERE id = ' . $gs . '")) === null ? "none" : "yes";');
ok($started === 'none', 'a game that has started: never');

section('the page');
$page = tg_get($alaId, 'reopen_poll.php', ['game' => $gd]);
ok(strpos($page, '<h1>Przywróć ankietę</h1>') !== false && strpos($page, 'Gra wróci do ankiety ze wszystkimi opcjami i głosami') !== false,
   'the poll form, titled and explained');
ok(strpos($page, 'action="reopen_poll.php?game=' . $gd . '"') !== false && strpos($page, 'name="action" value="reopen"') !== false,
   'posting back to itself');
ok(preg_match('/name="deadline_hours" min="0" value="48"/', $page) === 1, 'the passed deadline is already replaced: the club default, which still fits');
ok(strpos($page, 'Poprzedni termin głosowania już minął, więc wpisano nowy.') !== false, 'and the form says so');
ok(strpos($page, 'reopen_poll.php') !== false && strpos($page, 'add_poll_game.php?poll=') === false && strpos($page, 'name="cand"') === false,
   'the options are listed, but cannot be edited yet');
ok(preg_match('/Alfa<\/span>\s*<span class="muted">.*?— 1 /s', $page) === 1, 'each with the votes it will come back with (its players)');
ok(strpos($page, '>Przywróć ankietę</button>') !== false, 'and a "reopen" button');

/* A deadline that has not passed stays as it was. */
db_run("UPDATE games SET poll_snapshot = json_set(poll_snapshot, '$.poll.deadline', ?) WHERE id = ?",
       [date('Y-m-d H:i:s', strtotime("$dayDate 18:00") - 24 * 3600), $gm]);
$p2 = tg_get($alaId, 'reopen_poll.php', ['game' => $gm]);
ok(preg_match('/name="deadline_hours" min="0" value="24"/', $p2) === 1 && strpos($p2, 'już minął') === false,
   'a deadline still ahead: shown as it is, no note');

/* Close to the start: not even the default fits. */
$rule = function ($deadline, $startIn) {
    return ro_eval('$now = 1700000000; [$h, $m] = poll_reopen_deadline_hours(["deadline" => ' . var_export($deadline, true)
        . ', "start_time" => "18:00"], ["day_date" => "2023-11-14", "start_time" => "00:00"], $now + ' . (int)$startIn . ', $now); echo $h . "/" . ($m ? "moved" : "kept");');
};
ok($rule('2000-01-01 00:00:00', 10 * 3600) === '9/moved', 'starting in 10 h (default 48 does not fit): 9 h before, so an hour of voting');
ok($rule('2000-01-01 00:00:00', 90 * 60) === '0/moved', 'starting in 90 min: no deadline at all');
ok($rule(null, 10 * 3600) === '0/kept', 'never had a deadline: still none');

/* Who may open it. */
$denied = tg_get($bobId, 'reopen_poll.php', ['game' => $gd]);
ok(strpos($denied, 'name="action" value="reopen"') === false, 'another member cannot open the page');
$guestPage = tg_get(0, 'reopen_poll.php', ['game' => $gg]);
ok(strpos($guestPage, 'name="action" value="verify"') !== false && strpos($guestPage, 'value="reopen"') === false,
   'a guest\'s game under email codes: the verification step first, as for editing it');
tg_set_opt('allow_poll_reopen', '0');
ok(strpos(tg_get($alaId, 'reopen_poll.php', ['game' => $gm]), 'value="reopen"') === false, 'option off: the page refuses too');
tg_set_opt('allow_poll_reopen', '1');

section('reopening');
$base = ['action' => 'reopen', 'game' => $gd, 'name' => 'Ala', 'email' => 'ala@t.pl', 'start_time' => '18:00',
         'explain_rules' => 1, 'comment' => 'Jeszcze raz!', 'deadline_hours' => 24, 'show_results' => '1'];
$bad = ro_post($alaId, 'reopen_poll.php', ['game' => $gd], array_merge($base, ['email' => 'nie-email']));
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $gd") === 1 && strpos($bad, 'msg-error') !== false,
   'a mistake in the form: shown, nothing changes');
db_run("INSERT INTO players (game_id,name,email) VALUES (?,'Hania','hania@t.pl')", [$gd]);   // signed up directly meanwhile
/* Now it has its minimum of 2: reopening would only decide it again. */
ok(!ro_has_button(ro_card($alaId, $gd), $gd), 'someone signs up and it reaches its minimum: the button goes');
ro_post($alaId, 'reopen_poll.php', ['game' => $gd], $base);
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $gd") === 1, 'and the page refuses too');
/* Raise the winner's minimum to 3 (as if the option had asked for 3). */
db_run("UPDATE games SET poll_snapshot = json_set(poll_snapshot, '$.games[0].required_players', 3) WHERE id = ?", [$gd]);
ro_mail();
ro_post($alaId, 'reopen_poll.php', ['game' => $gd], $base);
$m = ro_mail();
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $gd") === 0 && (int)db_val("SELECT COUNT(*) FROM polls WHERE id = $pd") === 1,
   'the game is gone, the poll is back at its own id');
$back = db_one("SELECT * FROM polls WHERE id = $pd");
ok($back['comment'] === 'Jeszcze raz!' && (int)$back['explain_rules'] === 1, 'with the settings from the form');
ok($back['deadline'] === date('Y-m-d H:i:s', strtotime("$dayDate 18:00") - 24 * 3600), 'and the deadline from it: 24 h before the start');
$names = array_column(db_all('SELECT v.name FROM poll_votes v JOIN poll_games g ON g.id = v.poll_game_id WHERE v.poll_id = ? ORDER BY g.id, v.id', [$pd]), 'name');
ok($names === ['Ala', 'Hania', 'Gosia'], "the game's players are the winner's votes (Hania, who signed up directly, included); the rest as they were");
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'poll_reopened' AND detail LIKE ?", ["Alfa -> poll #$pd%"]) === 1, 'logged');
$to = array_column(array_filter($m, function ($x) { return strpos($x['subject'], 'wróciła do ankiety') !== false; }), 'to');
sort($to);
ok($to === ['gosia@t.pl', 'hania@t.pl'], 'the voters are told — not the author, who did it');
ok(strpos($m[0]['body'] ?? '', 'Autor ankiety przywrócił ją z gry „Alfa”') !== false && strpos($m[0]['body'] ?? '', 'Głosowanie potrwa do') !== false,
   'saying who, which game, and until when');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'id="poll-' . $pd . '"') !== false, 'the poll is on the page again');

/* Reopened, it can be decided and reopened again. */
ro_eval("poll_force_resolve($pd, 'manual');");
$gd2 = ro_game_of($pd);
ok($gd2 > 0 && ro_has_button(ro_card($alaId, $gd2), $gd2), 'decided again, it can be reopened again');

/* An unchanged deadline that is still ahead is kept to the second. */
$keepDl = date('Y-m-d H:i:s', strtotime("$dayDate 18:00") - 24 * 3600 + 17);
db_run("UPDATE games SET poll_snapshot = json_set(poll_snapshot, '$.poll.deadline', ?) WHERE id = ?", [$keepDl, $gm]);
ro_post($alaId, 'reopen_poll.php', ['game' => $gm], array_merge($base, ['game' => $gm, 'deadline_hours' => 24]));
ok(db_val("SELECT deadline FROM polls WHERE id = $pm") === $keepDl, 'a deadline still ahead and left alone is kept exactly');

section('language keys');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_allow_poll_reopen', 'opt_allow_poll_reopen_note', 'poll_reopen_button', 'poll_reopen_title', 'poll_reopen_intro',
          'poll_reopen_deadline_moved', 'poll_reopen_options_note', 'poll_reopen_submit', 'poll_reopen_failed',
          'ntf_pollreopen_body', 'logact_poll_reopened'] as $k) {
    ok(isset($pl[$k], $en[$k]) && $pl[$k] !== $en[$k], "$k in pl and en");
}

tg_result();
