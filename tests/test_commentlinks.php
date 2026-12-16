<?php
/* "No links or email addresses in comments (except logged-in users)" —
 * security option guest_comment_links, off by default.
 *
 *   - the detector: catches addresses, links and bare domains (also spaced out
 *     to dodge a filter), and leaves ordinary comments alone — times, prices,
 *     abbreviations, a missing space after a full stop;
 *   - on: a guest's comment (game or poll) with either is refused with a
 *     message and logged; the name is checked too; a clean one goes through;
 *     logged-in users are never affected;
 *   - off: nothing changes.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Wieczór',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,?,'10:00','23:00')", [date('Y-m-d', time() + 3 * 86400)]);
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,start_time,max_players,brings_name) VALUES (?,?,?,'Azul','18:00',4,'Ala')", [$tableId, $eventId, $dayId]);
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time) VALUES (?,?,?,'Ala','20:00')", [$tableId, $eventId, $dayId]);
$pollId = (int)db()->lastInsertId();
foreach (['antibot_delay_form' => '0', 'antibot_delay_click' => '0', 'allow_polls' => '1'] as $k => $v) tg_set_opt($k, $v);

$comment = function ($uid, $name, $text, $poll = false) use ($gameId, $pollId) {
    $post = ['name' => $name, 'comment' => $text] + ($poll ? ['poll' => $pollId] : ['game' => $gameId]);
    return tg_page($uid, 'add_comment.php', [], $post);
};
$saved = function ($text, $poll = false) {
    return (int)db_val('SELECT COUNT(*) FROM ' . ($poll ? 'poll_comments' : 'comments') . ' WHERE comment = ?', [$text]) === 1;
};

section('the detector');
$det = function ($t) { return tg_eval('echo text_has_link_or_email(' . var_export($t, true) . ') ? "y" : "n";') === 'y'; };
foreach (['Napisz: jan.kowalski@gmail.com', 'JAN@WP.PL', 'pisz na jan(at)gmail.com', 'Odwiedź www.tanie-gry.pl', 'https://example.com/x',
          'sklep.pl ma promocje', 'Sklep.pl ma promocje', 'zajrzyj na tanieplanszowki.com', 'gmail . com', 'firma .pl',
          'Kup tutaj: bit.ly/abc', 't.me/kanal'] as $s) ok($det($s), "caught: $s");
foreach (['Przyniosę dodatek, np. Wingspan Europe itd.', 'Start ok. godz. 18.30, koniec ok. 22', 'Gram w wersję 2.0 zasad',
          'Będę o 19.00. Do zobaczenia!', 'Dr. Eureka i inne', 'cena 49.99 zł', 'Spóźnię się ok.15 min', 'Mam Root.Underworld i Marauder',
          'Super gra.Co myślicie?', 'Fajnie.To jest dobre', 'Idę do domu . to dobrze', 'Jest ok . Co dalej?',
          'To jest e-mail od organizatora? Nie.'] as $s) ok(!$det($s), "left alone: $s");

section('off (the default): nothing changes');
ok(opt_bool('guest_comment_links') === false, 'off by default');
$comment(0, 'Gość', 'Pisz: spam1@gmail.com');
ok($saved('Pisz: spam1@gmail.com'), 'a guest comment with an address goes through, as before');

section('on');
tg_set_opt('guest_comment_links', '1');
$comment(0, 'Gość', 'Pisz: spam2@gmail.com');
ok(!$saved('Pisz: spam2@gmail.com'), 'a guest comment with an address is refused');
$clSid = 'cl' . $GLOBALS['tg_nonce'];
tg_page(0, 'add_comment.php', [], ['game' => $gameId, 'name' => 'Gość', 'comment' => 'Pisz: spam4@gmail.com'], $clSid);
ok(strpos(tg_get(0, 'index.php', ['day' => 1], $clSid), 'Linki i adresy e-mail w komentarzach mogą dodawać tylko zalogowani użytkownicy.') !== false,
   'the guest sees why, on the page they come back to');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'comment_blocked' AND detail LIKE ?", ['Gość: Pisz: spam2@gmail.com%']) === 1,
   'and logged, with what was sent');
$comment(0, 'Gość', 'Tanio na www.tanie-gry.pl');
ok(!$saved('Tanio na www.tanie-gry.pl'), 'one with a link too');
$comment(0, 'kontakt@firma.pl', 'Super gra, polecam');
ok(!$saved('Super gra, polecam'), 'an address put in the NAME is caught too');
$comment(0, 'Gość', 'Kto przynosi dodatek? Będę ok. 18.30');
ok($saved('Kto przynosi dodatek? Będę ok. 18.30'), 'an ordinary guest comment goes through');
$comment(0, 'Gość', 'Pisz: spam3@gmail.com', true);
ok(!$saved('Pisz: spam3@gmail.com', true), 'poll comments too');
$comment($alaId, 'Ala', 'Mój mail: ala@t.pl');
ok($saved('Mój mail: ala@t.pl'), 'a logged-in member may include an address');
$comment($adminId, 'Admin', 'Zasady: https://example.com/zasady.pdf', true);
ok($saved('Zasady: https://example.com/zasady.pdf', true), 'and an admin a link');

section('where front-page messages show');
/* Before: the front page printed messages only inside the newsletter box — so
 * with the newsletter off a refused comment (or a wrong captcha) said nothing,
 * and with it on the reason turned up at the very bottom of the page. */
tg_set_opt('mailing_list', '1');
$sid2 = 'cm' . $GLOBALS['tg_nonce'];
tg_page(0, 'add_comment.php', [], ['game' => $gameId, 'name' => 'Gość', 'comment' => 'Pisz: spam5@gmail.com'], $sid2);
$h = tg_get(0, 'index.php', ['day' => 1], $sid2);
$at = strpos($h, 'page-flash');
ok($at !== false && $at < strpos($h, 'id="mailing"'), 'with the newsletter on, a refused comment is explained at the TOP');
ok(preg_match('~<section class="mailing-box".*?</form>~s', $h, $mm) && strpos($mm[0], 'zalogowani') === false,
   'and not inside the newsletter box');
ok(strpos(tg_get(0, 'index.php', ['day' => 1], $sid2), 'page-flash') === false, 'shown once');
tg_page(0, 'subscribe.php', [], ['ml_email' => 'zle', 'day' => 1], $sid2);
$h = tg_get(0, 'index.php', ['day' => 1], $sid2);
ok(strpos($h, 'page-flash') === false && preg_match('~<section class="mailing-box".*?</form>~s', $h, $mm)
   && strpos($mm[0], 'class="msg') !== false, "the newsletter box's own result still shows in the box");
tg_set_opt('mailing_list', '0');

section('the message, the option, the log');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
$opts = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($opts, 'name="guest_comment_links"') !== false
   && strpos($opts, 'Nie pozwalaj na linki ani adresy e-mail w komentarzach (poza zalogowanymi użytkownikami)') !== false,
   'the option is on the options page, with the anti-bot settings');
$logs = tg_get($adminId, 'admin.php', ['tab' => 'logs', 'event_id' => $eventId]);
ok(strpos($logs, '>Odrzucony komentarz (link lub e-mail)<') !== false, 'refused attempts are readable in the Logs tab');
foreach (['opt_guest_comment_links', 'opt_guest_comment_links_note', 'error_comment_links', 'logact_comment_blocked'] as $k) {
    ok(isset($pl[$k], $en[$k]) && $pl[$k] !== $en[$k], "$k in pl and en");
}

tg_result();
