<?php
/* Poll discussions, editing a poll's own description, and the site link that
 * every outgoing email ends with. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';
require TG_APP_ROOT . '/inc/polls.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Ev',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,'1','2026-08-01','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_email,proposer_user_id,comment,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Prop',NULL,$adminId,'Pierwotny opis','14:00',0,0)");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players)
        VALUES ($pollId,'Alfa',60,2,4,2)");
$candId = (int)db()->lastInsertId();
tg_set_opt('allow_polls', 1);
tg_set_opt('allow_discussions', 1);
tg_set_opt('allow_unregistered_signup', 1);

section('poll discussions');
$page = tg_get(0, 'index.php', ['day'=>1]);
ok(strpos($page, 'name="poll" value="' . $pollId . '"') !== false, 'poll card shows a comment form');
tg_page(0, 'add_comment.php', [], ['poll'=>$pollId,'name'=>'Wojtek','comment'=>'Gram w to chętnie']);
ok((int)db_val("SELECT COUNT(*) FROM poll_comments WHERE poll_id=$pollId") === 1, 'a poll comment is stored');
$page = tg_get(0, 'index.php', ['day'=>1]);
ok(strpos($page, 'Gram w to chętnie') !== false, 'the comment appears on the poll card');
ok(strpos($page, 'Wojtek') !== false, '...with its author');
// The same junk rules as game comments apply.
tg_page(0, 'add_comment.php', [], ['poll'=>$pollId,'name'=>'Anna','comment'=>'...']);
ok((int)db_val("SELECT COUNT(*) FROM poll_comments WHERE poll_id=$pollId") === 1, 'junk poll comment dropped');
// Turning discussions off hides the whole block.
tg_set_opt('allow_discussions', 0);
$page = tg_get(0, 'index.php', ['day'=>1]);
ok(strpos($page, 'Gram w to chętnie') === false, 'discussions off: poll comments hidden');
tg_set_opt('allow_discussions', 1);
// Game comments still work (one endpoint, two targets).
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,explain_rules)
        VALUES ($tableId,$eventId,$dayId,'Gra',4,'12:00',0)");
$gameId = (int)db()->lastInsertId();
tg_page(0, 'add_comment.php', [], ['game'=>$gameId,'name'=>'Kasia','comment'=>'Do zobaczenia']);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE game_id=$gameId") === 1, 'game comments unaffected');

section('the discussion survives the poll resolving into a game');
ok((int)db_val("SELECT COUNT(*) FROM poll_comments WHERE poll_id=$pollId") === 1, 'poll has a comment before resolving');
// Two votes hit the threshold of 2 and the poll converts to a game.
foreach ([['A','a@t.pl'], ['B','b@t.pl']] as [$n,$m]) {
    tg_page(0, 'vote.php', ['poll_game'=>$candId], ['knows'=>0, 'poll_game'=>$candId,'name'=>$n,'email'=>$m]);
}
$made = db_one("SELECT id FROM games WHERE name = 'Alfa'");
ok($made !== null, 'the poll resolved into a game');
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE game_id={$made['id']}") === 1,
   'the poll discussion was carried onto the new game');
ok(db_val("SELECT comment FROM comments WHERE game_id={$made['id']}") === 'Gram w to chętnie',
   '...with its text intact');
ok((int)db_val("SELECT COUNT(*) FROM polls WHERE id=$pollId") === 0, 'the poll itself is gone');

section('editing a poll description');
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_email,proposer_user_id,comment,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Prop2',NULL,$adminId,'Stary opis','15:00',0,0)");
$p2 = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players)
        VALUES ($p2,'Beta',60,2,4,9)");
$h = tg_get($adminId, 'edit_poll.php', ['poll'=>$p2]);
ok(strpos($h, 'name="comment"') !== false, 'edit form has a description field');
ok(strpos($h, 'Stary opis') !== false, '...prefilled with the current text');
tg_page($adminId, 'edit_poll.php', ['poll'=>$p2],
    ['action'=>'save','poll'=>$p2,'start_time'=>'15:00','comment'=>'Nowy opis']);
ok(db_val("SELECT comment FROM polls WHERE id=$p2") === 'Nowy opis', 'the description is updated');
// Clearing it stores NULL rather than an empty string.
tg_page($adminId, 'edit_poll.php', ['poll'=>$p2],
    ['action'=>'save','poll'=>$p2,'start_time'=>'15:00','comment'=>'']);
ok(db_val("SELECT comment FROM polls WHERE id=$p2") === null, 'clearing it stores NULL');
// Oversized text is refused and leaves the stored value alone.
db_run("UPDATE polls SET comment = 'Zachowany' WHERE id = $p2");
tg_page($adminId, 'edit_poll.php', ['poll'=>$p2],
    ['action'=>'save','poll'=>$p2,'start_time'=>'15:00','comment'=>str_repeat('x', 2500)]);
ok(db_val("SELECT comment FROM polls WHERE id=$p2") === 'Zachowany', 'oversized description refused');

section('emails end with a link to the site');
tg_set_opt('site_url', 'https://example.org/zapisy');
$out = tg_eval('$b = site_base_url(); echo $b;');
ok($out === 'https://example.org/zapisy/', 'configured site_url wins, with a trailing slash');
// A trailing slash in the option is not doubled.
tg_set_opt('site_url', 'https://example.org/zapisy/');
ok(tg_eval('echo site_base_url();') === 'https://example.org/zapisy/', 'an existing trailing slash is kept single');
// Unset -> derived from the request; from CLI (no HTTP_HOST) -> empty, no broken link.
tg_set_opt('site_url', '');
ok(tg_eval('echo "[" . site_base_url() . "]";') === '[]', 'no site_url and no HTTP_HOST -> empty (cron-safe)');
ok(tg_eval('$_SERVER["HTTP_HOST"]="klub.example"; $_SERVER["SCRIPT_NAME"]="/app/index.php";'
    . 'echo site_base_url();') === 'http://klub.example/app/', 'derived from the request when not configured');
// The footer itself: two blank lines then the link, appended to any body.
tg_set_opt('site_url', 'https://example.org/zapisy');
$out = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/mail.php', true) . ';'
    . 'echo json_encode(mail_body_with_footer("Tresc wiadomosci."));');
ok(json_decode($out) === "Tresc wiadomosci.\n\n\nhttps://example.org/zapisy/",
   'body + two blank lines + the link');
// A body that already ends in newlines does not get extra ones.
$out = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/mail.php', true) . ';'
    . 'echo json_encode(mail_body_with_footer("Tresc.\n\n\n\n"));');
ok(json_decode($out) === "Tresc.\n\n\nhttps://example.org/zapisy/",
   'trailing newlines are normalised, not stacked');
// With nothing to link to, the body is left completely alone.
tg_set_opt('site_url', '');
$out = tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/mail.php', true) . ';'
    . 'echo json_encode(mail_body_with_footer("Tresc."));');
ok(json_decode($out) === 'Tresc.', 'no URL available -> body unchanged (no broken link)');

section("the proposer's own note appears on every theme");
/* REPORTED FROM LIVE: three forked poll cards never rendered it at all, so a
 * proposer explaining what the vote was about was writing into nothing — and
 * only on some themes, which is the kind of gap nobody thinks to look for.
 *
 * Checked at source across every fork, because the bug was one template
 * forgetting a field the others had. */
$pcForks = glob(TG_APP_ROOT . '/templates/*/poll_card.php');
ok(count($pcForks) > 1, 'fixture: the poll card really is forked');
$pcMissing = [];
foreach ($pcForks as $pcF) {
    if (strpos(file_get_contents($pcF), "\$poll['comment']") === false) {
        $pcMissing[] = basename(dirname($pcF));
    }
}
ok($pcMissing === [], 'each fork renders it (' . implode(', ', $pcMissing) . ')');

/* ABOVE the candidates: it is context for the choice, not a footnote to it. */
$pcOutOfOrder = [];
foreach ($pcForks as $pcF) {
    $pcSrc = file_get_contents($pcF);
    $pcAt  = strpos($pcSrc, "\$poll['comment']");
    $pcOpts = strpos($pcSrc, 'class="poll-options');
    if ($pcAt !== false && $pcOpts !== false && $pcAt > $pcOpts) {
        $pcOutOfOrder[] = basename(dirname($pcF));
    }
}
ok($pcOutOfOrder === [], 'and above the candidates (' . implode(', ', $pcOutOfOrder) . ')');

tg_result();
