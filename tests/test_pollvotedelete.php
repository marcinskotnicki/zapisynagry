<?php
/* Removing a single vote from a poll — the fix for duplicates the
 * one-vote-per-address rule cannot catch (the same person voting again under
 * another address, or none).
 *
 *   1. The poll edit page lists every vote under its option, each with
 *      "remove vote"; the same name twice under one option is flagged; voter
 *      names show there even when the poll hides them from everyone else;
 *      addresses only to admins who switched "show player emails" on.
 *   2. Only those who may edit the poll can remove: its owner, admins, a
 *      guest owner past the edit gate — nobody else (moderators included:
 *      their role does not cover other people's polls).
 *   3. A vote from another poll cannot be removed through this one; removing
 *      logs it and leaves every other vote alone.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_moderator) VALUES ('mod@t.pl','x','Moderator',0,1)");
$modId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('bob@t.pl','x','Bob',0)");
$bobId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Wieczór',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,?,'00:00','23:59')", [date('Y-m-d', time() + 3 * 86400)]);
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
foreach (['allow_polls' => '1', 'antibot_delay_form' => '0', 'antibot_delay_click' => '0'] as $k => $v) tg_set_opt($k, $v);

/** A poll; Azul (needs 5): Kuba, Ania, kuba (again, other address); Root: Kuba. */
function vd_poll($proposerUid, $proposerEmail, $showResults = 0) {
    global $tableId, $eventId, $dayId;
    db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_email,proposer_user_id,start_time,show_results,add_self)
            VALUES (?,?,?,'Ala',?,?,'18:00',?,0)", [$tableId, $eventId, $dayId, $proposerEmail, $proposerUid, $showResults]);
    $p = (int)db()->lastInsertId();
    $ids = ['poll' => $p];
    foreach (['Azul' => [['Kuba', 'kuba@t.pl'], ['Ania', 'ania@t.pl'], [' kuba', 'kuba2@t.pl']], 'Root' => [['Kuba', 'kuba@t.pl']]] as $name => $votes) {
        db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players) VALUES (?,?,5,6)", [$p, $name]);
        $ids[$name] = $o = (int)db()->lastInsertId();
        foreach ($votes as $i => [$who, $em]) {
            db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email) VALUES (?,?,?,?)", [$o, $p, $who, $em]);
            $ids["$name:$i"] = (int)db()->lastInsertId();
        }
    }
    return $ids;
}
function vd_remove($uid, $pollId, $voteId, $session = []) {
    return tg_page_session($uid, 'edit_poll.php', ['poll' => $pollId], ['action' => 'remove_vote', 'poll' => $pollId, 'vote' => $voteId], $session);
}
function vd_exists($voteId) {
    return (int)db_val('SELECT COUNT(*) FROM poll_votes WHERE id = ?', [$voteId]) === 1;
}

section('the list on the poll edit page');
$p = vd_poll($alaId, 'ala@t.pl', 0);
$page = tg_get($alaId, 'edit_poll.php', ['poll' => $p['poll']]);
ok(substr_count($page, 'name="action" value="remove_vote"') === 4, 'every vote has its own "remove vote" (4 votes)');
ok(strpos($page, 'name="vote" value="' . $p['Azul:1'] . '"') !== false, 'each naming its own vote');
ok(strpos($page, '>Usuń głos</button>') !== false && strpos($page, "confirm('Usunąć ten głos?')") !== false, 'labelled, and asking first');
ok(strpos($page, '>Ania<') !== false, 'voter names show to the owner even though this poll hides them from everyone else');
ok(substr_count($page, 'poll-vote-row poll-vote-dup') === 2 && substr_count($page, 'możliwy duplikat') === 2,
   'the two Kubas under Azul are flagged as a possible duplicate (case and spaces ignored)');
preg_match('#Root</span>.*?</ul>#s', $page, $root);
ok(strpos($root[0] ?? '', 'możliwy duplikat') === false, 'the same name under ANOTHER option is not a duplicate');
ok(strpos($page, 'kuba2@t.pl') === false, 'the owner does not see voters\' addresses');
tg_set_opt('admin_show_player_emails', '1');
ok(strpos(tg_get($adminId, 'edit_poll.php', ['poll' => $p['poll']]), 'kuba2@t.pl') !== false,
   'an admin with "show player emails" on does — what tells two Kubas apart');
ok(strpos(tg_get($alaId, 'edit_poll.php', ['poll' => $p['poll']]), 'kuba2@t.pl') === false, '(the owner still does not)');
tg_set_opt('admin_show_player_emails', '0');
ok(strpos(tg_get($adminId, 'edit_poll.php', ['poll' => $p['poll']]), 'kuba2@t.pl') === false, 'with it off, nor does an admin');
ok(strpos(tg_get($bobId, 'edit_poll.php', ['poll' => $p['poll']]), 'remove_vote') === false, 'another member never sees the list');

section('who may remove a vote');
vd_remove($bobId, $p['poll'], $p['Azul:2']);
ok(vd_exists($p['Azul:2']), 'another member: refused');
vd_remove(0, $p['poll'], $p['Azul:2']);
ok(vd_exists($p['Azul:2']), 'a guest: refused');
vd_remove($alaId, $p['poll'], $p['Azul:2']);
ok(!vd_exists($p['Azul:2']), 'the owner: removed');
ok(vd_exists($p['Azul:0']) && vd_exists($p['Azul:1']) && vd_exists($p['Root:0']), 'every other vote untouched');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'poll_vote_delete' AND detail = ?", [' kuba <- Azul (poll #' . $p['poll'] . ')']) === 1,
   'logged: whose vote, for what, in which poll');
ok(!preg_match('/poll-vote-dup/', tg_get($alaId, 'edit_poll.php', ['poll' => $p['poll']])), 'and the duplicate flag is gone');
vd_remove($adminId, $p['poll'], $p['Root:0']);
ok(!vd_exists($p['Root:0']), 'an admin: removed');
vd_remove($modId, $p['poll'], $p['Azul:1']);
ok(vd_exists($p['Azul:1']), 'a moderator: refused — moderators do not edit other people\'s polls, so not their votes either');

$q = vd_poll($alaId, 'ala@t.pl');
$h = vd_remove($alaId, $p['poll'], $q['Azul:0']);
ok(vd_exists($q['Azul:0']) && strpos($h, 'Tego głosu już nie ma.') !== false, "a vote from ANOTHER poll, sent through this one's page: refused");

/* A guest's poll under email codes: only once past the poll's edit gate. */
tg_set_opt('verification_method', 'email_code');
$g = vd_poll(null, 'gosc@t.pl');
vd_remove(0, $g['poll'], $g['Azul:0']);
ok(vd_exists($g['Azul:0']), "a guest's poll, guest not verified: refused");
vd_remove(0, $g['poll'], $g['Azul:0'], ['poll_edit_ok' => [$g['poll'] => true]]);
ok(!vd_exists($g['Azul:0']), 'the same guest past the edit gate: removed');

section('the admin options');
$fresh = new PDO('sqlite::memory:');
$fresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$def = $fresh->query("SELECT key, value FROM options WHERE key IN ('poll_owner_remove_votes','notify_vote_removed')")->fetchAll(PDO::FETCH_KEY_PAIR);
ok(($def['poll_owner_remove_votes'] ?? null) === '1', '"poll authors can remove votes": on by default');
ok(($def['notify_vote_removed'] ?? null) === '0', '"email people when their vote is removed": off by default');
$opts = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($opts, 'name="poll_owner_remove_votes"') !== false && strpos($opts, 'Autorzy ankiet mogą usuwać głosy') !== false
   && strpos($opts, 'name="notify_vote_removed"') !== false && strpos($opts, 'Wysyłaj e-mail, gdy czyjś głos zostanie usunięty') !== false,
   'both on the options page');

tg_set_opt('poll_owner_remove_votes', '0');
$o2 = vd_poll($alaId, 'ala@t.pl');
$page = tg_get($alaId, 'edit_poll.php', ['poll' => $o2['poll']]);
ok(strpos($page, '>Ania<') !== false && strpos($page, 'remove_vote') === false,
   'switched off: the owner still sees who voted, but no "remove vote"');
vd_remove($alaId, $o2['poll'], $o2['Azul:1']);
ok(vd_exists($o2['Azul:1']), 'and a removal sent anyway is refused');
ok(substr_count(tg_get($adminId, 'edit_poll.php', ['poll' => $o2['poll']]), 'value="remove_vote"') === 4, 'admins keep the buttons');
vd_remove($adminId, $o2['poll'], $o2['Azul:1']);
ok(!vd_exists($o2['Azul:1']), 'and can still remove');
tg_set_opt('poll_owner_remove_votes', '1');

section('the email to the voter');
$MAILBOX = TG_TMP . '/vd_mailbox.txt';
@unlink($MAILBOX);
/* The same removal, with PHP's mail() delivering into $MAILBOX. */
function vd_remove_mail($uid, $pollId, $voteId) {
    global $MAILBOX;
    $sid = 'vd' . $GLOBALS['tg_nonce'] . (++$GLOBALS['tg_seq']);
    $code = 'session_id(' . var_export($sid, true) . '); session_start(); $_SESSION=["user_id"=>' . (int)$uid . ', "csrf"=>"tgtoken"];'
        . ' session_write_close(); session_id(' . var_export($sid, true) . ');'
        . ' $_SERVER["REQUEST_METHOD"]="POST"; $_SERVER["SCRIPT_NAME"]="/edit_poll.php"; $_SERVER["REQUEST_URI"]="/edit_poll.php";'
        . ' $_SERVER["REMOTE_ADDR"]="10.0.0.9"; $_SERVER["HTTP_HOST"]="klub.test";'
        . ' $_GET=["poll"=>' . (int)$pollId . ']; $_POST=["action"=>"remove_vote","poll"=>' . (int)$pollId . ',"vote"=>' . (int)$voteId . ',"csrf"=>"tgtoken"];'
        . ' $_REQUEST=array_merge($_GET,$_POST); require ' . var_export(TG_APP_ROOT . '/edit_poll.php', true) . ';';
    shell_exec('php -d ' . escapeshellarg('sendmail_path=cat >> ' . $MAILBOX) . ' -r ' . escapeshellarg($code) . ' 2>&1');
    $raw = is_file($MAILBOX) ? file_get_contents($MAILBOX) : '';
    @unlink($MAILBOX);
    $out = [];
    foreach (preg_split('/(?=^To: )/m', $raw, -1, PREG_SPLIT_NO_EMPTY) as $msg) {
        if (!preg_match('/^To: (.+)$/m', $msg, $t)) continue;
        $subj = preg_match('/^Subject: (.+)$/m', $msg, $sj) ? iconv_mime_decode(trim($sj[1]), 0, 'UTF-8') : '';
        $parts = preg_split("/\r?\n\r?\n/", $msg, 2);
        $body = $parts[1] ?? '';
        if (preg_match('/^Content-Transfer-Encoding: base64/mi', $parts[0] ?? '')) $body = base64_decode($body);
        elseif (preg_match('/^Content-Transfer-Encoding: quoted-printable/mi', $parts[0] ?? '')) $body = quoted_printable_decode($body);
        $out[] = ['to' => trim($t[1]), 'subject' => $subj, 'body' => $body];
    }
    return $out;
}
tg_set_opt('notify_mode', 'always');
$e = vd_poll($alaId, 'ala@t.pl');
ok(vd_remove_mail($alaId, $e['poll'], $e['Azul:0']) === [] && !vd_exists($e['Azul:0']), 'option off: removed, nobody emailed');
tg_set_opt('notify_vote_removed', '1');
$m = vd_remove_mail($alaId, $e['poll'], $e['Azul:1']);
ok(count($m) === 1 && $m[0]['to'] === 'ania@t.pl', 'option on: the voter is emailed, and only them');
ok(strpos($m[0]['subject'] ?? '', 'Twój głos na „Azul” został usunięty') !== false
   && strpos($m[0]['body'] ?? '', 'został usunięty przez organizatora. Jeśli to pomyłka, możesz zagłosować ponownie.') !== false,
   'saying which game, and that they can vote again');
db_run("UPDATE poll_votes SET email = NULL WHERE id = ?", [$e['Azul:2']]);
ok(vd_remove_mail($alaId, $e['poll'], $e['Azul:2']) === [], 'a voter who gave no address: nothing to send');
db_run("UPDATE poll_votes SET notify = 0 WHERE id = ?", [$e['Root:0']]);
ok(vd_remove_mail($alaId, $e['poll'], $e['Root:0']) === [], 'a voter who turned off mail about this poll: not emailed');
tg_set_opt('notify_mode', 'never');
$e2 = vd_poll($alaId, 'ala@t.pl');
ok(vd_remove_mail($alaId, $e2['poll'], $e2['Azul:1']) === [], 'the club sends no notifications at all: not emailed');
tg_set_opt('notify_vote_removed', '0');

section('wording');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['poll_vote_remove', 'poll_vote_remove_confirm', 'poll_vote_removed', 'poll_vote_missing', 'poll_vote_dup', 'logact_poll_vote_delete',
          'opt_poll_owner_remove_votes', 'opt_poll_owner_remove_votes_note', 'opt_notify_vote_removed', 'opt_notify_vote_removed_note',
          'ntf_voterm_subject', 'ntf_voterm_body'] as $k) {
    ok(isset($pl[$k], $en[$k]) && $pl[$k] !== $en[$k], "$k in pl and en");
}
ok(strpos($pl['poll_vote_remove_confirm'], "'") === false && strpos($en['poll_vote_remove_confirm'], "'") === false,
   'the confirm text has no apostrophe (it sits inside a JavaScript string)');

tg_result();
