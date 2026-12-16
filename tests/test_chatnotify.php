<?php
/* Chat: email notifications about new messages (off / once / every) and the
 * "new messages" marker on the chat button (off / dot / count), with its
 * background re-check interval. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,chat_notify) VALUES ('ala@t.pl','x','Ala',0,1)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,chat_notify) VALUES ('bob@t.pl','x','Bob',0,1)");
$bobId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,chat_notify) VALUES ('cyd@t.pl','x','Cyd',0,0)");
$cydId = (int)db()->lastInsertId();   // did not ask
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,chat_notify,is_blocked) VALUES ('blk@t.pl','x','Blk',0,1,1)");
$blkId = (int)db()->lastInsertId();   // asked, but blocked
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,chat_notify,is_verified) VALUES ('new@t.pl','x','New',0,1,0)");
$newId = (int)db()->lastInsertId();   // asked, but not approved yet

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Czat',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,'2026-11-20','10:00','22:00')");

tg_set_opt('chat_enabled', '1');
tg_set_opt('antibot_delay_form', '0');
tg_set_opt('chat_send_delay', '0');
tg_set_opt('notify_mode', 'always');

$CHAT = 'require_once ' . var_export(TG_APP_ROOT . '/inc/chat.php', true) . '; ';
$MAILBOX = TG_TMP . '/mailbox.txt';

/** Post a chat message as $uid through the REAL endpoint, with PHP's mail()
 *  delivering into $MAILBOX instead of the network. Returns the JSON reply. */
function cn_post($uid, $text) {
    global $MAILBOX;
    $sid = 'cn' . $GLOBALS['tg_nonce'] . (++$GLOBALS['tg_seq']);
    $code = 'session_id(' . var_export($sid, true) . '); session_start(); $_SESSION=[];'
        . ($uid ? ' $_SESSION["user_id"]=' . (int)$uid . ';' : '')
        . ' $_SESSION["csrf"]="tgtoken"; session_write_close(); session_id(' . var_export($sid, true) . ');'
        . ' $_SERVER["REQUEST_METHOD"]="POST"; $_SERVER["SCRIPT_NAME"]="/chat.php"; $_SERVER["REQUEST_URI"]="/chat.php";'
        . ' $_SERVER["REMOTE_ADDR"]="10.0.0.9"; $_SERVER["HTTP_HOST"]="klub.test";'
        . ' $_GET=[]; $_POST=' . var_export(['action' => 'post', 'name' => 'Gość', 'message' => $text, 'csrf' => 'tgtoken'], true) . ';'
        . ' $_REQUEST=$_POST; require ' . var_export(TG_APP_ROOT . '/chat.php', true) . ';';
    $cmd = 'php -d ' . escapeshellarg('sendmail_path=cat >> ' . $MAILBOX) . ' -r ' . escapeshellarg($code) . ' 2>&1';
    return (string)shell_exec($cmd);
}
/** Recipients (To: lines) of everything in the mailbox, then empty it. */
function cn_mail_taken() {
    global $MAILBOX;
    $raw = is_file($MAILBOX) ? file_get_contents($MAILBOX) : '';
    @unlink($MAILBOX);
    preg_match_all('/^To: (.+)$/mi', $raw, $m);
    $to = array_map('trim', $m[1]);
    sort($to);
    return ['to' => $to, 'raw' => $raw];
}
function cn_seen($uid, $id) { db_run('UPDATE users SET chat_seen_id = ? WHERE id = ?', [$id, $uid]); }

section('defaults and the admin form');
$fresh = new PDO('sqlite::memory:');
$fresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$optv = function ($k) use ($fresh) { return $fresh->query("SELECT value FROM options WHERE key='$k'")->fetchColumn(); };
ok($optv('chat_email_mode') === 'off', 'chat emails default to off');
ok($optv('chat_unread_mode') === 'off', 'the marker defaults to off');
ok($optv('chat_unread_poll_minutes') === '5', 'the re-check interval defaults to 5 minutes');
$cols = array_column($fresh->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'dflt_value', 'name');
ok(($cols['chat_notify'] ?? null) === '0' && ($cols['chat_seen_id'] ?? null) === '0' && ($cols['chat_notified_id'] ?? null) === '0',
   'the three user columns exist, defaulting to 0 (opt-in)');
$adm = tg_get($adminId, 'admin.php', ['tab' => 'options']);
foreach (['chat_email_mode' => ['off', 'once', 'every'], 'chat_unread_mode' => ['off', 'dot', 'count']] as $k => $vals) {
    preg_match('#<select id="' . $k . '".*?</select>#s', $adm, $mm);
    $sel = $mm[0] ?? '';
    ok($sel !== '' && substr_count($sel, '<option') === 3, "$k: a dropdown with three choices");
    foreach ($vals as $v) ok(strpos($sel, 'value="' . $v . '"') !== false, "$k offers '$v'");
}
ok(strpos($adm, 'name="chat_unread_poll_minutes"') !== false, 'and the interval field');
$san = tg_eval('$_SERVER["REQUEST_METHOD"]="GET"; require_once ' . var_export(TG_APP_ROOT . '/inc/admin/options.php', true) . ';'
    . ' echo json_encode([option_sanitize("chat_email_mode","once"), option_sanitize("chat_email_mode","spam"),'
    . ' option_sanitize("chat_unread_mode","count"), option_sanitize("chat_unread_mode","x"),'
    . ' option_sanitize("chat_unread_poll_minutes","-3"), option_sanitize("chat_unread_poll_minutes","99999")]);');
ok($san === json_encode(['once', null, 'count', null, '0', '1440']), 'values are validated and clamped (' . $san . ')');

section('the user-panel checkbox');
$panel = tg_get($alaId, 'user.php');
ok(strpos($panel, 'name="chat_notify"') === false, 'not offered while chat emails are off');
tg_set_opt('chat_email_mode', 'once');
$panel = tg_get($alaId, 'user.php');
ok(strpos($panel, 'name="chat_notify"') !== false, 'offered once they are on');
ok(strpos($panel, 'name="chat_notify" value="1" checked') !== false, 'reflecting the saved choice');
tg_set_opt('notify_mode', 'never');
ok(strpos(tg_get($alaId, 'user.php'), 'name="chat_notify"') === false, 'and hidden when the site sends no notifications at all');
tg_set_opt('notify_mode', 'always');
tg_set_opt('chat_enabled', '0');
ok(strpos(tg_get($alaId, 'user.php'), 'name="chat_notify"') === false, 'or when the chat itself is off');
tg_set_opt('chat_enabled', '1');

tg_page($cydId, 'user.php', [], ['action' => 'notify', 'present' => ['chat_notify'], 'chat_notify' => '1']);
ok((int)db_val("SELECT chat_notify FROM users WHERE id = $cydId") === 1, 'ticking it saves');
db_run("UPDATE users SET notify_new_event = 1 WHERE id = $cydId");
tg_page($cydId, 'user.php', [], ['action' => 'notify', 'present' => ['chat_notify']]);
ok((int)db_val("SELECT chat_notify FROM users WHERE id = $cydId") === 0, 'unticking it saves');
ok((int)db_val("SELECT notify_new_event FROM users WHERE id = $cydId") === 1, 'without touching the new-event box that was not on the form');
tg_page($cydId, 'user.php', [], ['action' => 'notify', 'notify_new_event' => '1']);
ok((int)db_val("SELECT chat_notify FROM users WHERE id = $cydId") === 0, 'an older form (no present[]) only ever writes the new-event box');
db_run("UPDATE users SET notify_new_event = 0 WHERE id = $cydId");

section("'every': one email per message, to everyone who asked");
tg_set_opt('chat_email_mode', 'every');
@unlink($MAILBOX);
$r = cn_post($alaId, 'Kto gra w Azula?');
ok(strpos($r, '"ok":true') !== false, 'the message posts (' . substr($r, 0, 80) . ')');
$m = cn_mail_taken();
ok($m['to'] === ['bob@t.pl'], 'Bob is emailed; Ala (author), Cyd (did not ask), blocked and unapproved are not (' . implode(',', $m['to']) . ')');
ok(strpos($m['raw'], 'Kto gra w Azula?') !== false, 'the email quotes the message');
ok(strpos($m['raw'], 'user.php') !== false, 'and says where to turn it off');
cn_post($alaId, 'Druga');
cn_post(0, 'Gość pisze');
$m = cn_mail_taken();
ok(count($m['to']) === 3 && count(array_unique($m['to'])) === 2, 'every further message emails again; a guest\'s message emails Ala too');

section("'once': one email, then quiet until they have looked");
tg_set_opt('chat_email_mode', 'once');
$last = (int)db_val('SELECT MAX(id) FROM chat_messages');
cn_seen($alaId, $last); cn_seen($bobId, $last);
db_run("UPDATE users SET chat_notified_id = 0");
cn_post($cydId, 'Pierwsza po przerwie');
$m = cn_mail_taken();
ok($m['to'] === ['ala@t.pl', 'bob@t.pl'], 'the first new message emails both');
ok(strpos($m['raw'], 'zajrzysz') !== false, 'saying the next one waits until they look');
cn_post($cydId, 'Druga po przerwie');
ok(cn_mail_taken()['to'] === [], 'the second does not — nobody has looked yet');
$now = (int)db_val('SELECT MAX(id) FROM chat_messages');
// Bob opens the chat: the panel reports what it showed.
tg_page($bobId, 'chat.php', [], ['action' => 'seen', 'id' => $now]);
ok((int)db_val("SELECT chat_seen_id FROM users WHERE id = $bobId") === $now, "the 'seen' call records it on Bob's account");
cn_post($cydId, 'Trzecia');
ok(cn_mail_taken()['to'] === ['bob@t.pl'], 'so the next message emails Bob again, but not Ala, who still has not looked');
$r = cn_post($bobId, 'Odpowiadam');
ok(cn_mail_taken()['to'] === [], 'Ala stays quiet; Bob is not emailed about his own reply');
ok((int)db_val("SELECT chat_seen_id FROM users WHERE id = $bobId") === (int)db_val('SELECT MAX(id) FROM chat_messages'),
   'and writing in the chat counts as having looked at it');

section("'off' sends nothing");
tg_set_opt('chat_email_mode', 'off');
cn_seen($alaId, 999999); db_run('UPDATE users SET chat_notified_id = 0');
cn_post($cydId, 'Cisza');
ok(cn_mail_taken()['to'] === [], 'no email');
tg_set_opt('chat_email_mode', 'every');
tg_set_opt('notify_mode', 'never');
cn_post($cydId, 'Też cisza');
ok(cn_mail_taken()['to'] === [], 'nor when the site has notifications switched off entirely');
tg_set_opt('notify_mode', 'always');

section("the 'seen' marker only moves forward, and never past the last message");
$top = (int)db_val('SELECT MAX(id) FROM chat_messages');
cn_seen($alaId, 0);
tg_page($alaId, 'chat.php', [], ['action' => 'seen', 'id' => $top + 500]);
ok((int)db_val("SELECT chat_seen_id FROM users WHERE id = $alaId") === $top, 'a future id is clamped to the newest message');
tg_page($alaId, 'chat.php', [], ['action' => 'seen', 'id' => 1]);
$dbgSeen = (int)db_val("SELECT chat_seen_id FROM users WHERE id = $alaId"); ok($dbgSeen === $top, "a late, older report does not move it back (top=$top got=$dbgSeen)");
$get = tg_get($alaId, 'chat.php', ['action' => 'seen', 'id' => 1]);
ok(strpos($get, '"error":"method"') !== false, "'seen' refuses GET");

section("'unread': how many are newer than what you saw");
cn_seen($alaId, $top);
db_run("INSERT INTO chat_messages (user_id,name,message) VALUES (NULL,'Gość','n1')");
db_run("INSERT INTO chat_messages (user_id,name,message) VALUES (NULL,'Gość','n2')");
db_run("INSERT INTO chat_messages (user_id,name,message) VALUES ($alaId,'Ala','moje')");
$u = json_decode(tg_get($alaId, 'chat.php', ['action' => 'unread', 'after' => 0]), true);
ok(($u['count'] ?? null) === 2, 'two new for Ala — her own message does not count');
$u = json_decode(tg_get(0, 'chat.php', ['action' => 'unread', 'after' => $top]), true);
ok(($u['count'] ?? null) === 3, 'a guest counts from the marker their browser sends');
$u = json_decode(tg_get(0, 'chat.php', ['action' => 'unread', 'after' => $top + 1]), true);
ok(($u['count'] ?? null) === 2, 'which moves with what they saw');
$u = json_decode(tg_get($alaId, 'chat.php', ['action' => 'unread', 'after' => $top + 2]), true);
ok(($u['count'] ?? null) === 0, "a browser marker ahead of the account's wins");

section('the marker on the page');
tg_set_opt('chat_unread_mode', 'count');
tg_set_opt('chat_unread_poll_minutes', '5');
$page = tg_get($alaId, 'index.php');
ok(strpos($page, 'id="chat-badge"') !== false, 'the chat button carries the (hidden) marker element');
ok(preg_match('#window\.APP_CHAT = (\{.*?\});#s', $page, $cm) === 1, 'the chat config is on the page');
$cfg = json_decode($cm[1] ?? '{}', true);
ok(($cfg['unread'] ?? '') === 'count' && ($cfg['unreadPoll'] ?? 0) === 300000, 'with the mode and a 5-minute re-check');
ok(($cfg['seen'] ?? -1) === $top && ($cfg['member'] ?? false) === true && ($cfg['csrf'] ?? '') !== '',
   "a member's page carries their stored marker and the token the 'seen' call needs");
ok(($cfg['lastId'] ?? 0) === (int)db_val('SELECT MAX(id) FROM chat_messages'), 'and the newest message id');
$g = tg_get(0, 'index.php');
preg_match('#window\.APP_CHAT = (\{.*?\});#s', $g, $gm);
$gcfg = json_decode($gm[1] ?? '{}', true);
ok(($gcfg['member'] ?? true) === false && ($gcfg['csrf'] ?? 'x') === '' && ($gcfg['seen'] ?? 1) === 0,
   'a guest page carries no account marker and no token');
tg_set_opt('chat_unread_poll_minutes', '0');
preg_match('#window\.APP_CHAT = (\{.*?\});#s', tg_get(0, 'index.php'), $zm);
ok((json_decode($zm[1] ?? '{}', true)['unreadPoll'] ?? 1) === 0, '0 minutes = no background re-check');

section('the script follows the rules');
$js = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
ok(strpos($js, "C.unread === 'count' ? (n > 99 ? '99+'") !== false, "'count' shows a number (capped at 99+), 'dot' none");
ok(strpos($js, 'document.hidden') !== false, 'background checks skip hidden tabs');
ok(strpos($js, "'chatSeen' + (C.member ? ':' + (C.who || 0) : '')") !== false, 'the browser marker is kept per account');
/* Two false dots, both reproduced in a real browser before the fix (the dot
 * lit with nothing new to read):
 *  - a tab left open while the chat was read in ANOTHER tab kept asking from
 *    its own stale marker (guests: the browser marker is their only one);
 *  - reopening the panel showed the old list until the next refresh tick, so
 *    closing it again quickly left the new messages unread and the dot back. */
$cu = substr($js, strpos($js, 'function checkUnread()'), 400);
ok(strpos($cu, 'syncSeen();') !== false && strpos($cu, 'syncSeen();') < strpos($cu, 'fetch('),
   'each background check first catches up with the marker other tabs have written');
ok(preg_match("/addEventListener\('storage', function \(ev\) \{\s*if \(ev\.key !== seenKey\) return;\s*syncSeen\(\);/", $js) === 1,
   'and a read in another tab clears a showing dot straight away');
ok(strpos($js, "if (!loaded) load(); else { scrollDown(); markSeen(lastId); poll(); }") !== false,
   'reopening the panel fetches what arrived while it was closed at once');
$css = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($css, '.chat-badge:empty') !== false, "the 'dot' style exists");
ok(strpos($css, '.chat-badge[hidden] { display: none; }') !== false, 'and a hidden marker really is hidden');

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_chat_email_mode', 'opt_chat_email_off', 'opt_chat_email_once', 'opt_chat_email_every', 'opt_chat_email_note',
          'opt_chat_unread_mode', 'opt_chat_unread_off', 'opt_chat_unread_dot', 'opt_chat_unread_count',
          'opt_chat_unread_poll_minutes', 'opt_chat_unread_poll_note', 'up_chat_notify', 'up_chat_notify_once',
          'up_chat_notify_every', 'chat_ntf_subject', 'chat_ntf_body', 'chat_ntf_once_note', 'chat_ntf_off'] as $k) {
    ok(isset($pl[$k]) && isset($en[$k]), "$k in pl and en");
}

tg_result();
