<?php
/* The club's own opinion polls.
 *
 * Not the game polls: these belong to no event and turn into nothing — they ask
 * the club a question and count. Most of this file is about the VOTING rules,
 * since those are what people will trust the result on: who may vote, that a
 * single-answer vote cannot be cast twice, that a multi-answer one can be
 * changed, and that an answer nobody approved cannot be voted onto the poll. */
require __DIR__ . '/harness.php';
tg_setup();
require_once TG_APP_ROOT . '/inc/sitepolls.php';

/* A guest is identified by their address. The harness serves every page
 * request from 10.0.0.9, so the votes this file casts DIRECTLY must come from
 * the same address — otherwise the page would rightly see a different visitor,
 * one who has not voted. */
$_SERVER['REMOTE_ADDR'] = '10.0.0.9';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('spadm@t.pl','x','SpAdmin',1)");
$spAdmin = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_verified) VALUES ('spmem@t.pl','x','SpMember',0,1)");
$spMember = (int)db()->lastInsertId();

/** Create a poll through the admin tab, the way an admin does. */
function sp_make($admin, $extra, $answers = "Piątek\nSobota\nNiedziela") {
    tg_page($admin, 'admin.php', ['tab' => 'site_polls'],
            array_merge(['action' => 'create', 'title' => 'SpQ' . mt_rand(), 'answers' => $answers,
                         'length_hours' => '0'], $extra));
    return (int)db_val('SELECT MAX(id) FROM site_polls');
}
function sp_opt($pollId, $text) {
    return (int)db_val('SELECT id FROM site_poll_options WHERE poll_id = ? AND text = ?', [$pollId, $text]);
}

section('off by default, and nowhere to be seen');
ok(site_polls_enabled() === false, 'the feature starts off');
ok(strpos(tg_get($spAdmin, 'admin.php', ['tab' => 'archive']), 'tab=site_polls') === false,
   'no Polls tab in the panel');
tg_set_opt('site_polls_enabled', '1'); options_load();
ok(strpos(tg_get($spAdmin, 'admin.php', ['tab' => 'archive']), 'tab=site_polls') !== false,
   'switched on, the tab appears');
ok(site_polls_position() === 'top', 'polls go at the top by default');

section('creating a poll');
$sp1 = sp_make($spAdmin, ['show_results' => '1']);
ok($sp1 > 0, 'a poll is created');
ok(count(sp_options($sp1)) === 3, 'with one answer per line');
/* Duplicates and blank lines are dropped — two identical answers would only
 * split the votes between them. */
$spDup = sp_make($spAdmin, [], "Tak\n\nTak\ntak\nNie");
ok(count(sp_options($spDup)) === 2, 'blank and repeated answers are dropped');
/* One answer and no way to add another is not a question. */
$spBefore = (int)db_val('SELECT COUNT(*) FROM site_polls');
sp_make($spAdmin, [], "Jedyna");
ok((int)db_val('SELECT COUNT(*) FROM site_polls') === $spBefore, 'a single answer is refused');
sp_make($spAdmin, ['allow_custom' => '1'], "Jedyna");
ok((int)db_val('SELECT COUNT(*) FROM site_polls') === $spBefore + 1, 'unless voters may add their own');
/* The custom-answer refinements mean nothing without custom answers, so they
 * are stored off rather than left half-set. */
$spHalf = sp_make($spAdmin, ['custom_needs_approval' => '1']);
ok((int)db_val('SELECT custom_needs_approval FROM site_polls WHERE id = ?', [$spHalf]) === 0,
   'approval is not stored on a poll that takes no custom answers');

section('it appears on the front page');
$spFront = tg_get(0, 'index.php', []);
ok(strpos($spFront, 'site-poll-' . $sp1) !== false, 'the poll is shown');
ok(strpos($spFront, 'type="radio" name="opt"') !== false, 'as radio buttons for a single answer');

section('a single answer: one vote, and it cannot be cast twice');
$p1 = sp_get($sp1);
ok(sp_cast($p1, [sp_opt($sp1, 'Piątek')]) === '', 'a first vote is counted');
ok(sp_cast($p1, [sp_opt($sp1, 'Sobota')]) === 'sp_err_already', 'a second is refused');
ok((sp_tally($sp1)[sp_opt($sp1, 'Piątek')] ?? 0) === 1, 'and the first still stands, unchanged');
ok(sp_cast(sp_get(sp_make($spAdmin, [])), [1, 2]) !== '', 'two answers on a single-answer poll are refused');

section('after voting, results if allowed, otherwise "already voted"');
$spAfter = tg_get(0, 'index.php', []);
ok(strpos($spAfter, 'sp-bar') !== false, 'results are shown on a poll that allows it');
$spHidden = sp_make($spAdmin, ['show_results' => '0']);
sp_cast(sp_get($spHidden), [sp_opt($spHidden, 'Piątek')]);
$spHidPage = tg_get(0, 'index.php', []);
ok(strpos($spHidPage, e(t('sp_already_voted'))) !== false, 'and "already voted" on one that does not');

section('multiple answers: checkboxes, pre-ticked, and changeable');
$spM = sp_make($spAdmin, ['multi' => '1']);
$pm = sp_get($spM);
ok(sp_cast($pm, [sp_opt($spM, 'Piątek'), sp_opt($spM, 'Sobota')]) === '', 'two answers are accepted');
ok(array_sum(sp_tally($spM)) === 2, 'and both counted');
$spMPage = tg_get(0, 'index.php', []);
ok(preg_match('/name="opt\[\]" value="' . sp_opt($spM, 'Piątek') . '" checked/', $spMPage) === 1,
   'the form comes back with their choices ticked');
/* The new set REPLACES the old one — not added on top of it. */
ok(sp_cast($pm, [sp_opt($spM, 'Niedziela')]) === '', 'voting again is allowed');
$spTally = sp_tally($spM);
ok(array_sum($spTally) === 1 && ($spTally[sp_opt($spM, 'Niedziela')] ?? 0) === 1,
   'and replaces their previous choices rather than adding to them');

section('only this poll\'s own, approved answers can be chosen');
/* A posted id from another poll is dropped, not counted against this one. */
$spOther = sp_make($spAdmin, []);
ok(sp_cast(sp_get($spOther), [sp_opt($sp1, 'Sobota')]) === 'sp_err_nothing',
   'an answer from a different poll is refused');

section('logged-in only');
$spL = sp_make($spAdmin, ['vote_login_only' => '1']);
ok(sp_cast(sp_get($spL), [sp_opt($spL, 'Piątek')]) === 'sp_err_login', 'a guest cannot vote');
ok(strpos(tg_get(0, 'index.php', []), e(t('sp_login_to_vote'))) !== false, 'and is told to log in');

section('voters adding their own answer');
$spC = sp_make($spAdmin, ['allow_custom' => '1']);
ok(strpos(tg_get(0, 'index.php', []), 'name="custom_text"') !== false, 'a write-in field is offered');
ok(sp_cast(sp_get($spC), [], 'Czwartek') === '', 'a new answer is accepted');
ok(sp_opt($spC, 'Czwartek') > 0, 'added to the poll');
ok((sp_tally($spC)[sp_opt($spC, 'Czwartek')] ?? 0) === 1, 'with the voter\'s vote on it');
/* Typing an answer that already exists counts for it instead of adding a
 * duplicate that would split its votes. */
db_run("DELETE FROM site_poll_votes WHERE poll_id = ?", [$spC]);
$spCountBefore = count(sp_options($spC));
sp_cast(sp_get($spC), [], 'piątek');
ok(count(sp_options($spC)) === $spCountBefore, 'typing an existing answer adds no duplicate');
ok((sp_tally($spC)[sp_opt($spC, 'Piątek')] ?? 0) === 1, 'and counts for that answer');

section('write-ins limited to logged-in users');
$spCL = sp_make($spAdmin, ['allow_custom' => '1', 'custom_login_only' => '1']);
ok(sp_cast(sp_get($spCL), [], 'Gość') === 'sp_err_custom', 'a guest cannot add one');
ok(sp_can_add_custom(sp_get($spCL)) === false, 'and is not offered the field');

section('write-ins that need approval');
/* They exist — the voter's vote is on them — but appear nowhere public until
 * an admin approves them. */
$spA = sp_make($spAdmin, ['allow_custom' => '1', 'custom_needs_approval' => '1']);
sp_cast(sp_get($spA), [], 'Do zatwierdzenia');
$spPend = (int)db_val("SELECT id FROM site_poll_options WHERE poll_id = ? AND text = 'Do zatwierdzenia'", [$spA]);
ok($spPend > 0 && (int)db_val('SELECT is_approved FROM site_poll_options WHERE id = ?', [$spPend]) === 0,
   'the new answer is stored as awaiting approval');
ok(strpos(tg_get(0, 'index.php', []), 'Do zatwierdzenia') === false, 'and is not on the public poll');
$spDetail = tg_get($spAdmin, 'admin.php', ['tab' => 'site_polls', 'poll' => $spA]);
ok(strpos($spDetail, 'Do zatwierdzenia') !== false, 'but is in the admin\'s details');
ok(strpos($spDetail, 'approve_option') !== false, 'with an approve button');
/* Nobody else can vote for it while it waits. */
ok(sp_cast(sp_get(sp_make($spAdmin, ['multi' => '1'])), [$spPend]) === 'sp_err_nothing',
   'a pending answer cannot be voted for from outside');
tg_page($spAdmin, 'admin.php', ['tab' => 'site_polls', 'poll' => $spA],
        ['action' => 'approve_option', 'poll' => $spA, 'option' => $spPend]);
/* Seen by somebody who has NOT voted in it: the guest who added the answer
 * has, and on a single-answer poll with hidden results they rightly see
 * "already voted" rather than the list. */
ok(strpos(tg_get($spMember, 'index.php', []), 'Do zatwierdzenia') !== false, 'approved, it joins the public poll');

section('the admin manages answers');
tg_page($spAdmin, 'admin.php', ['tab' => 'site_polls', 'poll' => $sp1],
        ['action' => 'add_option', 'poll' => $sp1, 'text' => 'Poniedziałek']);
ok(sp_opt($sp1, 'Poniedziałek') > 0, 'an answer can be added');
$spDel = sp_opt($sp1, 'Piątek');
tg_page($spAdmin, 'admin.php', ['tab' => 'site_polls', 'poll' => $sp1],
        ['action' => 'delete_option', 'poll' => $sp1, 'option' => $spDel]);
ok(sp_opt($sp1, 'Piątek') === 0, 'and deleted');
/* Its votes go with it — a vote for nothing counts for nothing. */
ok((int)db_val('SELECT COUNT(*) FROM site_poll_votes WHERE option_id = ?', [$spDel]) === 0,
   'taking its votes with it');
/* An answer id from another poll is ignored, not deleted from it. */
$spKeep = sp_opt($spOther, 'Sobota');
tg_page($spAdmin, 'admin.php', ['tab' => 'site_polls', 'poll' => $sp1],
        ['action' => 'delete_option', 'poll' => $sp1, 'option' => $spKeep]);
ok(sp_opt($spOther, 'Sobota') === $spKeep, 'an answer belonging to another poll is untouched');

section('timing: unlimited, running, completed');
$spU = sp_get($sp1);
ok(sp_seconds_left($spU) === null, 'a poll with length 0 has no end');
$spT = sp_make($spAdmin, ['length_hours' => '3']);
ok(abs(sp_seconds_left(sp_get($spT)) - 3 * 3600) < 120, 'a timed poll ends that many hours from now');
db_run("UPDATE site_polls SET ends_at = datetime('now', '-1 hour') WHERE id = ?", [$spT]);
$spEnded = sp_get($spT);
ok(sp_concluded($spEnded), 'once past, it has ended');
ok(sp_cast($spEnded, [sp_opt($spT, 'Piątek')]) === 'sp_err_closed', 'and takes no more votes');
$spList = tg_get($spAdmin, 'admin.php', ['tab' => 'site_polls']);
ok(strpos($spList, e(t('sp_completed'))) !== false, 'the list says "completed"');
ok(strpos($spList, e(t('sp_unlimited'))) !== false, 'and "unlimited" for the open-ended ones');

section('an ended poll shows its results, winner highlighted');
$spW = sp_make($spAdmin, []);
db_run("INSERT INTO site_poll_votes (poll_id, option_id, voter_ip) VALUES (?,?,'1.1.1.1'),(?,?,'2.2.2.2'),(?,?,'3.3.3.3')",
       [$spW, sp_opt($spW, 'Sobota'), $spW, sp_opt($spW, 'Sobota'), $spW, sp_opt($spW, 'Piątek')]);
db_run("UPDATE site_polls SET ends_at = datetime('now', '-1 minute') WHERE id = ?", [$spW]);
ok(sp_winners(sp_options($spW), sp_tally($spW)) === [sp_opt($spW, 'Sobota')], 'the most votes wins');
$spWPage = tg_get(0, 'index.php', []);
ok(strpos($spWPage, 'sp-option-winner') !== false, 'and is highlighted');
/* A tie is a real result — both are marked rather than one picked at random. */
db_run("INSERT INTO site_poll_votes (poll_id, option_id, voter_ip) VALUES (?,?,'4.4.4.4')", [$spW, sp_opt($spW, 'Piątek')]);
ok(count(sp_winners(sp_options($spW), sp_tally($spW))) === 2, 'a tie marks every tied answer');
ok(sp_winners(sp_options($sp1), []) === [], 'and with no votes there is no winner');

section('switching a poll off, and on');
tg_page($spAdmin, 'admin.php', ['tab' => 'site_polls'], ['action' => 'toggle', 'poll' => $spW]);
ok((int)db_val('SELECT is_enabled FROM site_polls WHERE id = ?', [$spW]) === 0, 'it can be switched off');
ok(strpos(tg_get(0, 'index.php', []), 'site-poll-' . $spW) === false, 'and leaves the front page');
ok(sp_cast(sp_get($spW), [sp_opt($spW, 'Piątek')]) === 'sp_err_closed', 'taking no votes while off');

section('voters are told apart by account, or by address');
/* A member and a guest are different voters even from the same address. */
$spV = sp_make($spAdmin, []);
db_run("INSERT INTO site_poll_votes (poll_id, option_id, voter_ip) VALUES (?,?,?)",
       [$spV, sp_opt($spV, 'Piątek'), (string)client_ip()]);
ok(sp_my_votes($spV) !== [], 'a guest is recognised by their address');
ok(tg_page($spMember, 'site_poll_vote.php', [], ['poll' => $spV, 'opt' => (string)sp_opt($spV, 'Sobota'),
                                                  'back' => 'index.php']) !== null
   && (int)db_val('SELECT COUNT(*) FROM site_poll_votes WHERE poll_id = ? AND user_id = ?', [$spV, $spMember]) === 1,
   'while a logged-in member votes separately, by account');

section('the endpoint will not redirect anywhere it is told');
/* "back" comes from the form; only the front page itself is honoured. */
$spSrc = file_get_contents(TG_APP_ROOT . '/site_poll_vote.php');
ok(strpos($spSrc, "preg_match('#^index\\.php") !== false, 'only an index.php address is accepted');
ok(strpos($spSrc, 'antibot_check(') !== false && strpos($spSrc, 'csrf_check()') !== false,
   'and it is screened like every other public form');

section('the bottom position');
tg_set_opt('site_polls_position', 'bottom'); options_load();
$spBottom = tg_get(0, 'index.php', []);
ok(strpos($spBottom, 'site-polls-bottom') !== false, 'polls can go at the bottom instead');
tg_set_opt('site_polls_position', 'top'); options_load();

section('the new tables arrive on an existing database');
/* The updater creates missing tables from database.sql; this checks each
 * statement is one it can replay on its own. */
$spSql = file_get_contents(TG_APP_ROOT . '/database.sql');
foreach (['site_polls', 'site_poll_options', 'site_poll_votes'] as $spT2) {
    ok(preg_match('/CREATE TABLE ' . $spT2 . ' \(/', $spSql) === 1, $spT2 . ' is defined in the schema');
}

tg_result();
