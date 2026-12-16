<?php
/* Deleting a comment.
 *
 * The help guide claimed any comment could be removed from the panel; it could
 * not. Only the game's own description — which lives on the game row — was ever
 * removable. Discussion comments had no delete at all.
 *
 * ADMINS ONLY, and that is the interesting decision. Everything else on a card
 * can be undone by whoever did it: a seat is resigned, a game is edited by the
 * person who brought it. A comment is different — the people who would most
 * want one gone are the ones it was aimed at, and letting them remove it turns
 * a discussion into something anyone can quietly rewrite. So most of this file
 * is about who may NOT do it. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('cdadm@t.pl','x','CdAdmin',1)");
$cdAdmin = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_verified) VALUES ('cdmem@t.pl','x','CdMember',0,1)");
$cdMember = (int)db()->lastInsertId();

tg_set_opt('allow_discussions', '1');
tg_set_opt('allow_polls', '1');
options_load();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('CdEv',1,'cdtok')");
$cdEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($cdEvent,1,'2026-10-10','10:00','22:00')");
$cdDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($cdEvent,$cdDay,1)");
$cdTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,length_minutes,start_time) VALUES ($cdTable,$cdEvent,$cdDay,'CdGame',60,'12:00')");
$cdGame = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time) VALUES ($cdTable,$cdEvent,$cdDay,'CdProposer','18:00')");
$cdPoll = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players) VALUES ($cdPoll,'CdOpt',60,2,4,3)");

/** A fresh comment on the game, returning its id. */
function cd_game_comment($gameId, $text = 'CdRude') {
    db_run("INSERT INTO comments (game_id,name,comment) VALUES (?,?,?)", [$gameId, 'CdAuthor', $text]);
    return (int)db()->lastInsertId();
}
function cd_poll_comment($pollId, $text = 'CdPollRude') {
    db_run("INSERT INTO poll_comments (poll_id,name,comment) VALUES (?,?,?)", [$pollId, 'CdAuthor', $text]);
    return (int)db()->lastInsertId();
}

section('an admin sees a delete control on every comment');
$cdC1 = cd_game_comment($cdGame);
$cdC2 = cd_game_comment($cdGame, 'CdSecond');
$cdAdminView = tg_get($cdAdmin, 'index.php', ['day' => 1]);
ok(substr_count($cdAdminView, 'delete_comment.php') >= 2, 'one per comment');
ok(strpos($cdAdminView, 'value="' . $cdC1 . '"') !== false, 'naming the comment it removes');

section('deleting asks first');
/* The control is a small x inside every comment — precisely the shape of thing
 * that gets hit by accident on a phone, and a deleted comment does not come
 * back. Same onsubmit confirm() the rest of the panel uses for destructive
 * actions. */
ok(strpos($cdAdminView, 'onsubmit="return confirm(') !== false, 'the form confirms first');
ok(strpos($cdAdminView, e(t('comment_delete_confirm'))) !== false, 'with a message that says what will go');
/* The message is inside a single-quoted JavaScript string. An apostrophe in it
 * would be escaped by e() to &#039;, which the HTML parser hands back to
 * JavaScript as a real quote — ending the string early and breaking the call,
 * so the button would silently stop working. Checked in every language rather
 * than trusting whoever writes the next translation to know that. */
foreach (['en', 'pl'] as $cdLang) {
    $cdStrings = require TG_APP_ROOT . '/languages/' . $cdLang . '.php';
    ok(strpos($cdStrings['comment_delete_confirm'], "'") === false,
       $cdLang . ' confirmation text has no apostrophe');
}
/* The confirmation is a courtesy, not a guard: with JavaScript off the form
 * still posts, and require_admin() is what actually protects anything. The
 * refusals further down are what prove that. */

section('and nobody else does');
/* Hiding it is a courtesy; the refusals below are the actual guard. */
ok(strpos(tg_get($cdMember, 'index.php', ['day' => 1]), 'delete_comment.php') === false,
   'a logged-in member sees no control');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'delete_comment.php') === false,
   'nor does a guest');

section('an admin can actually remove one');
tg_page($cdAdmin, 'delete_comment.php', [], ['comment' => $cdC1, 'kind' => 'game']);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE id = ?", [$cdC1]) === 0, 'it is gone');
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE id = ?", [$cdC2]) === 1,
   'and only that one — the rest of the discussion stays');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'comment_delete'") === 1,
   'the deletion is logged');
/* The log records WHO wrote it and WHAT it said. A removal an admin cannot
 * later explain is worse than the comment was. */
ok(strpos((string)db_val("SELECT detail FROM logs WHERE action = 'comment_delete' ORDER BY id DESC LIMIT 1"),
          'CdAuthor') !== false, 'naming the author');

section('a member cannot, however they ask');
$cdC3 = cd_game_comment($cdGame, 'CdKeepMe');
tg_page($cdMember, 'delete_comment.php', [], ['comment' => $cdC3, 'kind' => 'game']);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE id = ?", [$cdC3]) === 1,
   'a logged-in member is refused');
tg_page(0, 'delete_comment.php', [], ['comment' => $cdC3, 'kind' => 'game']);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE id = ?", [$cdC3]) === 1,
   'and so is a guest');
/* But a member CAN remove one they wrote while logged in — fixing your own
 * remark should not need finding an admin. Matched on the stored user_id, which
 * is the only thing that actually identifies an author. */
db_run("UPDATE comments SET name = 'CdMember', user_id = ? WHERE id = ?", [$cdMember, $cdC3]);
tg_page($cdMember, 'delete_comment.php', [], ['comment' => $cdC3, 'kind' => 'game']);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE id = ?", [$cdC3]) === 0,
   'a member may remove their own');
/* And still not somebody else's. */
$cdC3b = cd_game_comment($cdGame, 'CdNotYours');
db_run("UPDATE comments SET user_id = ? WHERE id = ?", [$cdOther ?? $cdAdmin, $cdC3b]);
tg_page($cdMember, 'delete_comment.php', [], ['comment' => $cdC3b, 'kind' => 'game']);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE id = ?", [$cdC3b]) === 1,
   'but not one written by somebody else');
/* A GUEST comment records no owner, only a typed name — and a name proves
 * nothing, since anyone could sign one "Marek". So it stays admin-only. */
$cdGuest = cd_game_comment($cdGame, 'CdGuestWrote');
tg_page($cdMember, 'delete_comment.php', [], ['comment' => $cdGuest, 'kind' => 'game']);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE id = ?", [$cdGuest]) === 1,
   'and never an unowned guest comment');

section('poll discussions work the same way');
$cdP1 = cd_poll_comment($cdPoll);
ok(strpos(tg_get($cdAdmin, 'index.php', ['day' => 1]), 'value="poll"') !== false,
   'a poll comment offers the control too');
tg_page($cdAdmin, 'delete_comment.php', [], ['comment' => $cdP1, 'kind' => 'poll']);
ok((int)db_val("SELECT COUNT(*) FROM poll_comments WHERE id = ?", [$cdP1]) === 0,
   'and an admin can remove it');
$cdP2 = cd_poll_comment($cdPoll, 'CdPollKeep');
tg_page($cdMember, 'delete_comment.php', [], ['comment' => $cdP2, 'kind' => 'poll']);
ok((int)db_val("SELECT COUNT(*) FROM poll_comments WHERE id = ?", [$cdP2]) === 1,
   'while a member still cannot');

section('the two tables are not confused for one another');
/* Both id sequences start at 1, so an id from one table names a real row in the
 * other. If 'kind' were ignored, deleting game comment 4 would take poll
 * comment 4 with it. */
$cdG = cd_game_comment($cdGame, 'CdGameSide');
db_run("INSERT INTO poll_comments (id,poll_id,name,comment) VALUES (?,?,?,?)",
       [$cdG, $cdPoll, 'CdAuthor', 'CdPollSide']);
tg_page($cdAdmin, 'delete_comment.php', [], ['comment' => $cdG, 'kind' => 'game']);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE id = ?", [$cdG]) === 0,
   'the game comment goes');
ok((int)db_val("SELECT COUNT(*) FROM poll_comments WHERE id = ?", [$cdG]) === 1,
   'the poll comment with the same id survives');

section('nonsense is refused quietly');
ok(strpos(tg_page($cdAdmin, 'delete_comment.php', [], ['comment' => 999999, 'kind' => 'game']),
          'Fatal') === false, 'an id that does not exist is harmless');
/* GET does nothing: deleting is a state change, so it goes by POST behind the
 * CSRF token — and a GET would be followable by anything that prefetches. */
$cdC4 = cd_game_comment($cdGame, 'CdGetSafe');
tg_get($cdAdmin, 'delete_comment.php', ['comment' => $cdC4, 'kind' => 'game']);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE id = ?", [$cdC4]) === 1,
   'a GET deletes nothing');

section('every theme offers the control, not just the default one');
/* Seventeen theme files render a comment. They call one shared helper rather
 * than each carrying its own permission check — this is what proves none was
 * missed. */
/* ONE call per card, not two: the edit and the delete are emitted together by
 * comment_actions_html() so they cannot end up half-applied in a theme — and so
 * they sit in one wrapper, which is what puts them on a single line in the
 * corner instead of taking a line each. */
foreach (['game', 'poll'] as $cdKind) {
    foreach (glob(TG_APP_ROOT . '/templates/*/' . $cdKind . '_card.php') as $cdTpl) {
        $cdName = basename(dirname($cdTpl));
        $cdSrc  = file_get_contents($cdTpl);
        ok(strpos($cdSrc, "comment_actions_html(\$c, '" . $cdKind . "')") !== false,
           $cdName . "'s " . $cdKind . " card offers them");
        /* And does not ALSO call the halves directly, which would render the
         * controls twice on that theme. */
        ok(strpos($cdSrc, "comment_delete_html(\$c") === false,
           $cdName . "'s " . $cdKind . ' card does not double them up');
    }
}

section('a comment tells the people involved');
/* There was no notification for comments at all: somebody could ask "can you
 * bring the expansion?" under a game and the only way to find out was to keep
 * refreshing the page.
 *
 * WHO gets told is asserted directly, through notify_comment_recipients().
 * Sending itself leaves no trace a test can inspect — it goes to SMTP or
 * nowhere — and the recipient rule is the part worth being certain about. */
require_once TG_APP_ROOT . '/inc/notify.php';
db_run("UPDATE games SET brings_email = 'cdowner@t.pl', brings_name = 'CdOwner' WHERE id = ?", [$cdGame]);
db_run("INSERT INTO players (game_id,name,email) VALUES (?,?,?)", [$cdGame, 'CdSeated', 'cdseated@t.pl']);
db_run("INSERT INTO players (game_id,name,email) VALUES (?,?,?)", [$cdGame, 'CdNoMail', null]);
$cdGameRow = db_one("SELECT * FROM games WHERE id = ?", [$cdGame]);

$cdTo = notify_comment_recipients($cdGameRow, '');
sort($cdTo);
ok(in_array('cdseated@t.pl', $cdTo, true), 'a signed-up player is told');
/* The bringer is added separately because they are NOT necessarily on the
 * player list — plenty of people bring a game to teach it and never take a
 * seat, and they are exactly who such a comment is aimed at. */
ok(in_array('cdowner@t.pl', $cdTo, true), 'and so is the person bringing it');
ok(count($cdTo) === 2, 'nobody else, and a player without an address is skipped');

section('you are not emailed about your own comment');
/* Matched on the ADDRESS, not the name: names are free text, and two people
 * called Marek would otherwise silence each other. */
$cdMine = notify_comment_recipients($cdGameRow, 'cdseated@t.pl');
ok(!in_array('cdseated@t.pl', $cdMine, true), 'the author is skipped');
ok(in_array('cdowner@t.pl', $cdMine, true), 'while everyone else still hears about it');
/* Case is not a different person. */
ok(!in_array('cdseated@t.pl', notify_comment_recipients($cdGameRow, 'CdSeated@T.PL'), true),
   'and the match ignores capitals');
/* A guest who left no address cannot be identified, so everyone is told — the
 * safe direction to err in. */
ok(count(notify_comment_recipients($cdGameRow, '')) === 2, 'an anonymous author silences nobody');

section('poll comments reach the voters and the proposer');
db_run("UPDATE polls SET proposer_email = 'cdprop@t.pl' WHERE id = ?", [$cdPoll]);
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules)
        VALUES ((SELECT id FROM poll_games WHERE poll_id = ? LIMIT 1), ?, 'CdVoter', 'cdvoter@t.pl', 0)",
       [$cdPoll, $cdPoll]);
$cdPollRow = db_one("SELECT * FROM polls WHERE id = ?", [$cdPoll]);
$cdPollTo  = notify_poll_comment_recipients($cdPollRow, '');
ok(in_array('cdvoter@t.pl', $cdPollTo, true), 'a voter is told');
ok(in_array('cdprop@t.pl', $cdPollTo, true), 'and the person who started the poll');
ok(!in_array('cdvoter@t.pl', notify_poll_comment_recipients($cdPollRow, 'cdvoter@t.pl'), true),
   'and again, not the author');

section('the endpoint actually triggers it');
/* The rule above is worthless if nothing calls it. */
$cdEndpoint = file_get_contents(TG_APP_ROOT . '/add_comment.php');
ok(strpos($cdEndpoint, 'notify_comment_added(') !== false, 'a game comment notifies');
ok(strpos($cdEndpoint, 'notify_poll_comment_added(') !== false, 'and so does a poll comment');
ok(strpos($cdEndpoint, "require __DIR__ . '/inc/notify.php'") !== false,
   'with the module loaded, which it would otherwise fatal without');
/* AFTER the insert, so a mail never announces a comment that failed to save. */
ok(strpos($cdEndpoint, 'INSERT INTO comments') < strpos($cdEndpoint, 'notify_comment_added('),
   'and only once the comment is saved');

section('the comment itself is in the email');
/* Quoted, so people can read it without visiting the site. (It was left out
 * at first: a comment can be edited or removed later, a copy in an inbox
 * cannot. People asked for it.) */
$quote = function ($txt) {
    return tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/notify.php', true) . '; echo notify_quote(' . var_export($txt, true) . ');');
};
ok($quote("Przyniosę dodatek\r\ni przekąski") === "> Przyniosę dodatek\n> i przekąski", 'each line is quoted, whatever the line endings');
ok($quote("  raz\n\ndwa  ") === "> raz\n>\n> dwa", 'trimmed, a blank line kept as a bare ">"');
$cdBody = t('ntf_comment_body', 'CdVisitor', 'CdGame', '> CdText');
ok(strpos($cdBody, 'CdVisitor') !== false && strpos($cdBody, 'CdGame') !== false && strpos($cdBody, "\n\n> CdText\n\n") !== false,
   'the body names the author and the game, and carries the comment');
ok(strpos(t('ntf_pollcomment_body', 'CdVisitor', '> CdText'), "\n\n> CdText\n\n") !== false, 'the poll comment email too');

/* End to end: a real comment through add_comment.php, mail delivered to a file. */
$cdMailbox = TG_TMP . '/cd_mailbox.txt';
@unlink($cdMailbox);
db_run("INSERT INTO players (game_id,name,email) VALUES (?,'CdReader','cdreader@t.pl')", [$cdGame]);
tg_set_opt('notify_mode', 'always');
$cdSid = 'cd' . $GLOBALS['tg_nonce'] . (++$GLOBALS['tg_seq']);
shell_exec('php -d ' . escapeshellarg('sendmail_path=cat >> ' . $cdMailbox) . ' -r ' . escapeshellarg(
    'session_id(' . var_export($cdSid, true) . '); session_start(); $_SESSION=["csrf"=>"tgtoken"]; session_write_close(); session_id(' . var_export($cdSid, true) . ');'
    . ' $_SERVER["REQUEST_METHOD"]="POST"; $_SERVER["SCRIPT_NAME"]="/add_comment.php"; $_SERVER["REQUEST_URI"]="/add_comment.php"; $_SERVER["REMOTE_ADDR"]="10.0.0.5"; $_SERVER["HTTP_HOST"]="klub.test";'
    . ' $_GET=[]; $_POST=["game"=>' . (int)$cdGame . ',"name"=>"CdPisarz","comment"=>"Kto przynosi\ndodatek?","csrf"=>"tgtoken"]; $_REQUEST=$_POST;'
    . ' require ' . var_export(TG_APP_ROOT . '/add_comment.php', true) . ';') . ' 2>&1');
$cdRaw = is_file($cdMailbox) ? file_get_contents($cdMailbox) : '';
$cdMsg = '';
foreach (preg_split('/(?=^To: )/m', $cdRaw, -1, PREG_SPLIT_NO_EMPTY) as $m) {
    if (strpos($m, 'To: cdreader@t.pl') !== 0) continue;
    $parts = preg_split("/\r?\n\r?\n/", $m, 2);
    $cdMsg = preg_match('/^Content-Transfer-Encoding: base64/mi', $parts[0]) ? base64_decode($parts[1] ?? '')
           : (preg_match('/^Content-Transfer-Encoding: quoted-printable/mi', $parts[0]) ? quoted_printable_decode($parts[1] ?? '') : ($parts[1] ?? ''));
}
ok(strpos($cdMsg, "CdPisarz skomentował(a) grę") !== false && strpos($cdMsg, "> Kto przynosi\n> dodatek?") !== false,
   'a player of the game gets the comment, quoted, in the email');
@unlink($cdMailbox);

section('and nothing is sent while notifications are off');
tg_set_opt('notify_mode', 'never');
options_load();
ok(notify_enabled() === false, 'the master switch is off');
tg_page(0, 'add_comment.php', [], ['game' => $cdGame, 'name' => 'CdQuiet', 'comment' => 'CdSilent']);
/* The comment is saved regardless — mail is a courtesy, not the point. */
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE comment = 'CdSilent'") === 1,
   'while the comment itself is saved as normal');

section('the notifications switch moved to the email group');
/* It does nothing on its own: without SMTP details it reads "on" and sends
 * nothing. Beside the server fields, the missing piece is visible in the same
 * glance. */
$cdOptSrc = file_get_contents(TG_APP_ROOT . '/templates/light/admin_options.php');
$cdEmailAt = strpos($cdOptSrc, "opt_group_email");
ok($cdEmailAt !== false, 'fixture: the email group exists');
ok(strpos($cdOptSrc, "name=\"notify_mode\"") > $cdEmailAt,
   'the notifications setting is rendered after the email group opens');

section('the Messages tab, with its two sub-tabs');
tg_set_opt('chat_enabled', '1');
options_load();
$cdTab = tg_get($cdAdmin, 'admin.php', ['tab' => 'chat']);
ok(strpos($cdTab, e(t('msg_sub_chat'))) !== false, 'the chat sub-tab is offered');
ok(strpos($cdTab, 'sub=comments') !== false, 'and the comments one');
ok(strpos(tg_get($cdAdmin, 'admin.php', ['tab' => 'archive']), e(t('tab_messages'))) !== false,
   'the tab itself is called Messages now');
/* Chat stays the default, so a bookmark from before the split still lands on
 * what it used to show. */
ok(strpos($cdTab, e(t('chat_admin_title'))) !== false, 'chat is what opens by default');

section('and it is there even for a club with no chat');
/* Comments do not depend on the shoutbox. A club that never switched chat on
 * still needs somewhere to moderate what people write under their games — that
 * was the whole reason for merging the two into one tab. */
tg_set_opt('chat_enabled', '0');
options_load();
ok(strpos(tg_get($cdAdmin, 'admin.php', ['tab' => 'archive']), 'tab=chat') !== false,
   'the Messages tab is still in the nav');
ok(strpos(tg_get($cdAdmin, 'admin.php', ['tab' => 'chat', 'sub' => 'comments']),
          e(t('comments_admin_title'))) !== false, 'and the comments list still opens');

section('the comments list shows what an admin needs to act');
$cdC5 = cd_game_comment($cdGame, 'CdListed');
$cdP5 = cd_poll_comment($cdPoll, 'CdPollListed');
$cdList = tg_get($cdAdmin, 'admin.php', ['tab' => 'chat', 'sub' => 'comments']);
ok(strpos($cdList, 'CdListed') !== false, 'a game comment is listed');
ok(strpos($cdList, 'CdPollListed') !== false, 'and a poll comment beside it');
ok(strpos($cdList, 'CdGame') !== false, 'saying which game it was written on');
/* A poll has no name, so it is simply called what it is — the same word the
 * poll cards use, not a second phrase invented for this screen. */
ok(strpos($cdList, e(t('poll_label'))) !== false, 'and a poll is labelled "poll"');
ok(strpos($cdList, 'CdProposer') === false, 'not by whoever proposed it');
ok(strpos($cdList, 'CdEv') !== false, 'and which event');
/* "Somebody said this somewhere" is not moderatable — the usual next step is to
 * go and look at the thread. */
ok(strpos($cdList, '#game-' . $cdGame) !== false, 'with a link straight to the card');

section('newest first, because moderation is about what just appeared');
/* Timestamps set explicitly. Both tables default created_at to whole seconds,
 * so rows written in the same second tie — and the tie-break is the id, which
 * is NOT comparable across two tables with their own sequences. Ordering within
 * one second is therefore arbitrary by nature; asserting it would be pinning an
 * accident. These are minutes apart, which is the case that has to be right. */
db_run("UPDATE comments SET created_at = '2026-01-01 10:00:00' WHERE comment = 'CdListed'");
db_run("UPDATE poll_comments SET created_at = '2026-01-01 12:00:00' WHERE comment = 'CdPollListed'");
$cdOrdered = tg_get($cdAdmin, 'admin.php', ['tab' => 'chat', 'sub' => 'comments']);
ok(strpos($cdOrdered, 'CdPollListed') < strpos($cdOrdered, 'CdListed'),
   'the later comment is listed first');
/* And the other way round, so the assertion above is not passing by luck. */
db_run("UPDATE comments SET created_at = '2026-01-01 14:00:00' WHERE comment = 'CdListed'");
$cdOrdered2 = tg_get($cdAdmin, 'admin.php', ['tab' => 'chat', 'sub' => 'comments']);
ok(strpos($cdOrdered2, 'CdListed') < strpos($cdOrdered2, 'CdPollListed'),
   'and it follows the timestamps, not the table');

section('deleting from the list uses the same endpoint as the card');
/* One place to get the permission check right, and the log line reads the same
 * whichever route was used. */
$cdTpl = file_get_contents(TG_APP_ROOT . '/templates/light/admin_comments.php');
ok(strpos($cdTpl, 'action="delete_comment.php"') !== false, 'the row posts to the shared endpoint');
ok(strpos($cdTpl, 'name="kind"') !== false, 'telling it which table the row is in');
/* Both id sequences start at 1, so the kind is not optional. */
tg_page($cdAdmin, 'delete_comment.php', [],
        ['comment' => $cdC5, 'kind' => 'game', 'back' => 'admin.php?tab=chat&sub=comments']);
ok((int)db_val("SELECT COUNT(*) FROM comments WHERE id = ?", [$cdC5]) === 0, 'and it deletes');
ok((int)db_val("SELECT COUNT(*) FROM poll_comments WHERE id = ?", [$cdP5]) === 1,
   'without touching the poll comment that shares its id space');

section('and returns to the list rather than the event page');
/* An admin working down a page of comments should not be thrown out to the
 * front page after each one. */
$cdDel = file_get_contents(TG_APP_ROOT . '/delete_comment.php');
ok(strpos($cdDel, "admin.php?tab=chat&sub=comments") !== false, 'the return target is honoured');
/* Only that one destination: an unchecked "back" would make this an open
 * redirect. */
ok(strpos($cdDel, "\$_POST['back'] ?? ''") !== false && strpos($cdDel, "=== 'admin.php") !== false,
   'and it is compared against a known value, not followed blindly');

section('editing: the same rule as deleting');
$cdEd1 = cd_game_comment($cdGame, 'CdBeforeEdit');
db_run("UPDATE comments SET user_id = ? WHERE id = ?", [$cdMember, $cdEd1]);

tg_page($cdMember, 'edit_comment.php', [],
        ['comment' => $cdEd1, 'kind' => 'game', 'comment_text' => 'CdAfterEdit']);
ok(db_val("SELECT comment FROM comments WHERE id = ?", [$cdEd1]) === 'CdAfterEdit',
   'a member may correct their own');
/* An admin may fix anybody's — that is moderation. */
tg_page($cdAdmin, 'edit_comment.php', [],
        ['comment' => $cdEd1, 'kind' => 'game', 'comment_text' => 'CdAdminEdited']);
ok(db_val("SELECT comment FROM comments WHERE id = ?", [$cdEd1]) === 'CdAdminEdited',
   'and an admin may edit any comment');
/* But not another member's, and not an unowned guest one. */
$cdEd2 = cd_game_comment($cdGame, 'CdSomeoneElses');
tg_page($cdMember, 'edit_comment.php', [],
        ['comment' => $cdEd2, 'kind' => 'game', 'comment_text' => 'CdHijacked']);
ok(db_val("SELECT comment FROM comments WHERE id = ?", [$cdEd2]) === 'CdSomeoneElses',
   'a member cannot rewrite a guest comment');
tg_page(0, 'edit_comment.php', [],
        ['comment' => $cdEd2, 'kind' => 'game', 'comment_text' => 'CdGuestEdit']);
ok(db_val("SELECT comment FROM comments WHERE id = ?", [$cdEd2]) === 'CdSomeoneElses',
   'and a guest cannot edit anything at all');

section('an edit changes the text and nothing else');
/* Not the author, not which game it is on. Letting an edit move a comment or
 * re-sign it under another name would be a different feature entirely. */
$cdBefore = db_one("SELECT * FROM comments WHERE id = ?", [$cdEd1]);
tg_page($cdAdmin, 'edit_comment.php', [],
        ['comment' => $cdEd1, 'kind' => 'game', 'comment_text' => 'CdSecondEdit',
         'name' => 'CdImposter', 'game' => 999]);
$cdAfter = db_one("SELECT * FROM comments WHERE id = ?", [$cdEd1]);
ok($cdAfter['comment'] === 'CdSecondEdit', 'the text changes');
ok($cdAfter['name'] === $cdBefore['name'], 'the author does not');
ok((int)$cdAfter['game_id'] === (int)$cdBefore['game_id'], 'nor which game it belongs to');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'comment_edit'") >= 1, 'and it is logged');

section('an edit cannot empty a comment');
/* That would be a deletion with no confirmation and no log line of its own. */
tg_page($cdAdmin, 'edit_comment.php', [],
        ['comment' => $cdEd1, 'kind' => 'game', 'comment_text' => '   ']);
ok(db_val("SELECT comment FROM comments WHERE id = ?", [$cdEd1]) === 'CdSecondEdit',
   'a blank edit is refused, leaving the text alone');

section('poll comments edit the same way');
$cdEdP = cd_poll_comment($cdPoll, 'CdPollBefore');
tg_page($cdAdmin, 'edit_comment.php', [],
        ['comment' => $cdEdP, 'kind' => 'poll', 'comment_text' => 'CdPollAfter']);
ok(db_val("SELECT comment FROM poll_comments WHERE id = ?", [$cdEdP]) === 'CdPollAfter',
   'the poll table is updated');
/* The kind matters: both id sequences overlap, so an edit aimed at the wrong
 * table would silently rewrite an unrelated comment. */
$cdClashG = cd_game_comment($cdGame, 'CdGameSideEdit');
db_run("INSERT INTO poll_comments (id,poll_id,name,comment) VALUES (?,?,?,?)",
       [$cdClashG, $cdPoll, 'CdAuthor', 'CdPollSideEdit']);
tg_page($cdAdmin, 'edit_comment.php', [],
        ['comment' => $cdClashG, 'kind' => 'game', 'comment_text' => 'CdOnlyTheGame']);
ok(db_val("SELECT comment FROM poll_comments WHERE id = ?", [$cdClashG]) === 'CdPollSideEdit',
   'the poll comment sharing that id is untouched');

section('the controls appear for the right people');
$cdOwn = cd_game_comment($cdGame, 'CdOwnedByMember');
db_run("UPDATE comments SET user_id = ? WHERE id = ?", [$cdMember, $cdOwn]);
$cdMemberView = tg_get($cdMember, 'index.php', ['day' => 1]);
ok(strpos($cdMemberView, 'edit_comment.php') !== false, 'a member sees an edit control on their own');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'edit_comment.php') === false,
   'a guest sees none at all');
/* Hiding a control is a courtesy; the refusals above are the guard. */
ok(strpos(tg_get($cdAdmin, 'index.php', ['day' => 1]), 'edit_comment.php') !== false,
   'and an admin sees them on everything');

section('and on the admin list');
$cdAdminList = tg_get($cdAdmin, 'admin.php', ['tab' => 'chat', 'sub' => 'comments']);
ok(strpos($cdAdminList, 'action="edit_comment.php"') !== false, 'the list offers editing too');
ok(strpos($cdAdminList, 'name="comment_text"') !== false, 'with the text ready to change');

section('the two controls sit together, and are visible on dark cards');
/* Reported from real screens: each control took a line of its own, they looked
 * like different kinds of thing in the schematic themes, and on the dark cards
 * they were nearly invisible. */
$cdCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($cdCss, '.c-actions') !== false, 'the pair has a wrapper of its own');
ok(preg_match('/\.c-actions\s*\{[^}]*position:\s*absolute/s', $cdCss) === 1,
   'placed in the corner rather than in the text flow');
ok(preg_match('/\.c-actions\s*\{[^}]*inline-flex/s', $cdCss) === 1,
   'and laid out on one line');
/* The two triggers are different ELEMENTS — a <summary> and a <button> — which
 * is why they looked unlike each other until they were styled as one rule. */
ok(preg_match('/\.c-edit\s*>\s*summary,\s*\.c-del-btn\s*\{/s', $cdCss) === 1,
   'both triggers share one rule, so they match');
/* Colour INHERITED, never a fixed grey: several themes put comments on a
 * near-black panel, where a muted dark grey is close to invisible. */
ok(preg_match('/\.c-edit\s*>\s*summary,\s*\.c-del-btn\s*\{[^}]*color:\s*inherit/s', $cdCss) === 1,
   'and take the comment\'s own colour');
/* Themes set `padding` as a shorthand on this row and load after the base, so
 * the space the controls sit in has to survive that. */
ok(preg_match('/\.comment-list li \{[^}]*padding-right:[^;]*!important/s', $cdCss) === 1,
   'the reserved space is not undone by a theme shorthand');

section('and the admin list keeps them in the normal flow');
/* There the row is a table cell with room of its own, so the corner trick would
 * be wrong and the edit box should open inline. */
ok(strpos($cdCss, '.row-actions .c-edit { position: static; }') !== false,
   'the list opts out of the absolute placement');

tg_result();
