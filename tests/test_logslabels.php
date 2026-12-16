<?php
/* The Logs tab, made readable.
 *
 *   1. Every action the code can log has a readable name in BOTH languages —
 *      checked against the source, so a new log_action() without one fails
 *      here rather than showing up as "some_new_key" in the panel.
 *   2. The label lookup: the language file, the admin's own wording over it,
 *      and the raw key for anything unknown (old rows, future actions).
 *   3. The page shows the label, keeps the raw key in a tooltip.
 *   4. poll_resolved says WHY the poll ended and which game won — reaching its
 *      votes, the deadline passing, or being ended early — end to end through
 *      the real paths, in the viewer's language; older rows unchanged.
 */
require __DIR__ . '/harness.php';
tg_setup();

$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';

section('every logged action has a readable name, in both languages');
$used = [];
$dynamic = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(TG_APP_ROOT, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $path = $f->getPathname();
    if (substr($path, -4) !== '.php' || strpos($path, '/tests/') !== false || strpos($path, '/.git/') !== false) continue;
    $src = file_get_contents($path);
    preg_match_all("/log_action\\(\\s*'([a-z_]+)'\\s*([.,)])/", $src, $m, PREG_SET_ORDER);
    foreach ($m as $x) {
        if ($x[2] === '.') $dynamic[$x[1]] = basename($path);   // 'event_' . $act
        else $used[$x[1]] = basename($path);
    }
}
/* The names built at run time, spelled out. A NEW dynamic prefix fails below
 * until it is added here (and given its names). */
$expand = [
    'event_'     => ['event_archive', 'event_unarchive'],   // inc/admin/archive.php
    'site_poll_' => ['site_poll_enable', 'site_poll_disable'], // inc/admin/site_polls.php
];
foreach ($dynamic as $prefix => $file) {
    ok(isset($expand[$prefix]), "built-at-run-time action '{$prefix}…' ($file) is listed here with its possible names");
    foreach ($expand[$prefix] ?? [] as $a) $used[$a] = $file;
}
ok(count($used) >= 90, 'the source scan found the actions (' . count($used) . ')');
$missing = [];
foreach ($used as $a => $file) {
    if (!isset($pl['logact_' . $a]) || !isset($en['logact_' . $a])) $missing[] = "$a ($file)";
}
ok($missing === [], 'all have logact_ entries in pl and en' . ($missing ? ': ' . implode(', ', $missing) : ''));
$stray = array_diff(
    array_map(function ($k) { return substr($k, 7); }, array_filter(array_keys($pl), function ($k) { return strpos($k, 'logact_') === 0; })),
    array_keys($used));
ok($stray === [], 'and no names for actions nothing logs any more' . ($stray ? ': ' . implode(', ', $stray) : ''));
$untranslated = [];
foreach ($used as $a => $file) {
    if (isset($pl['logact_' . $a], $en['logact_' . $a]) && $pl['logact_' . $a] === $en['logact_' . $a]) $untranslated[] = $a;
}
ok($untranslated === [], 'the Polish names are Polish, not copies of the English' . ($untranslated ? ': ' . implode(', ', $untranslated) : ''));
foreach (['logs_poll_quota', 'logs_poll_deadline', 'logs_poll_manual', 'logs_poll_ids'] as $k) {
    ok(isset($pl[$k], $en[$k]), "$k in pl and en");
}

section('the label lookup');
$label = function ($action) {
    return tg_eval('echo log_action_label(' . var_export($action, true) . ');');
};
ok($label('player_delete_attempt') === 'Rozpoczęcie wypisywania gracza', 'a known action: its Polish name');
ok($label('poll_resolved') === 'Rozstrzygnięcie ankiety', 'poll_resolved too');
ok($label('something_from_the_future') === 'something_from_the_future', 'an unknown one: its raw key, not a blank');
db_run("INSERT OR REPLACE INTO options (key, value) VALUES ('lang_override_pl', 'logact_signup = Zapisy na stoły')");   // no row until first saved
ok($label('signup') === 'Zapisy na stoły', "the admin's own wording wins");
tg_set_opt('lang_override_pl', '');
tg_set_opt('default_language', 'en');
ok($label('player_delete_attempt') === 'Player removal started', 'English when the viewer reads English');
tg_set_opt('default_language', 'pl');

section('fixtures: an event, a table, and polls that end three ways');
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Wieczór',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,'2026-11-21','10:00','23:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
tg_set_opt('allow_polls', '1');
tg_set_opt('antibot_delay_form', '0');
tg_set_opt('antibot_delay_click', '0');

/** A poll with candidates [name => [required, votes]]; returns [pollId, [name => candId]]. */
function ll_poll(array $cands, $deadline = null) {
    global $tableId, $eventId, $dayId, $adminId;
    db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,deadline,add_self)
            VALUES (?,?,?,'Admin',?,'18:00',?,0)", [$tableId, $eventId, $dayId, $adminId, $deadline]);
    $p = (int)db()->lastInsertId();
    $ids = [];
    foreach ($cands as $name => [$req, $votes]) {
        db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight) VALUES (?,?,?,5,60,2)", [$p, $name, $req]);
        $ids[$name] = $c = (int)db()->lastInsertId();
        for ($i = 1; $i <= $votes; $i++) {
            db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,knows_rules) VALUES (?,?,?,0)", [$c, $p, "Głos$i"]);
        }
    }
    return [$p, $ids];
}
function ll_last_resolved() {
    return (string)db_val("SELECT detail FROM logs WHERE action = 'poll_resolved' ORDER BY id DESC LIMIT 1");
}

/* 1) A game reaches its votes: a real vote through vote.php. */
[$pq, $cq] = ll_poll(['Azul' => [2, 1], 'Root' => [4, 0]]);
tg_page(0, 'vote.php', ['poll_game' => $cq['Azul']], ['poll_game' => $cq['Azul'], 'knows' => 0, 'name' => 'Gosia', 'email' => '']);
$gq = (int)db_val("SELECT id FROM games WHERE name = 'Azul'");
ok($gq > 0 && (int)db_val("SELECT COUNT(*) FROM polls WHERE id = $pq") === 0, 'fixture: the vote resolved the poll into a game');
ok(ll_last_resolved() === "reason=quota poll=#$pq game=#$gq votes=2/2 | Azul",
   'logged as reaching its votes, with the poll, the new game and the count (' . ll_last_resolved() . ')');

/* 2) The deadline passes: the leader by fill ratio wins (1/2 beats 1/3). */
[$pd, $cd] = ll_poll(['Brass' => [3, 1], 'Cascadia' => [2, 1]], '2020-01-01 00:00:00');
tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/polls.php', true) . '; poll_resolve_expired();');
$gd = (int)db_val("SELECT id FROM games WHERE name = 'Cascadia'");
ok($gd > 0, 'fixture: the deadline sweep resolved it to the leader');
ok(ll_last_resolved() === "reason=deadline poll=#$pd game=#$gd votes=1/2 | Cascadia",
   'logged as the deadline, with the leader and its count (' . ll_last_resolved() . ')');

/* 3) Ended early by the admin through end_poll.php. */
[$pm, $cm] = ll_poll(['Wingspan' => [4, 3], 'Carcassonne' => [4, 1]]);
tg_page($adminId, 'end_poll.php', ['poll' => $pm], ['poll' => $pm]);
$gm = (int)db_val("SELECT id FROM games WHERE name = 'Wingspan'");
ok($gm > 0, 'fixture: ending it early resolved it');
ok(ll_last_resolved() === "reason=manual poll=#$pm game=#$gm votes=3/4 | Wingspan",
   'logged as ended early (' . ll_last_resolved() . ')');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'poll_ended_early'") === 1, 'beside the existing "ended early" row saying who did it');

/* A name with the separators in it still reads back whole. */
[$px, $cx] = ll_poll(['Gra | z kreską votes=1/1' => [1, 0]]);
tg_page(0, 'vote.php', ['poll_game' => $cx['Gra | z kreską votes=1/1']], ['poll_game' => $cx['Gra | z kreską votes=1/1'], 'knows' => 0, 'name' => 'Ola', 'email' => '']);

section('the Logs tab');
/* An old-format row: just the game's name, as written before. */
db_run("INSERT INTO logs (event_id,action,detail,actor_name,ip) VALUES (?,?,?,?,?)", [$eventId, 'poll_resolved', 'Stary format', 'Gość', '10.0.0.1']);
db_run("INSERT INTO logs (event_id,action,detail,actor_name,ip) VALUES (?,?,?,?,?)", [$eventId, 'retired_action', 'x', 'Gość', '10.0.0.1']);
$page = tg_get($adminId, 'admin.php', ['tab' => 'logs', 'event_id' => $eventId]);
ok(strpos($page, '<td data-label="Akcja" title="poll_resolved">Rozstrzygnięcie ankiety</td>') !== false,
   'the action column shows the name, the stored key in its tooltip');
ok(strpos($page, '>poll_vote<') === false && strpos($page, '>Głos w ankiecie<') !== false, 'no raw keys left as cell text');
ok(strpos($page, 'Wygrała gra „Azul” — zebrała wymaganą liczbę głosów (2/2). (ankieta #' . $pq . ' → gra #' . $gq . ')') !== false,
   'reaching its votes, said in words, with the ids');
ok(strpos($page, 'Wygrała gra „Cascadia” — minął termin głosowania, a ta gra prowadziła (1/2 głosów).') !== false,
   'the deadline, said in words');
ok(strpos($page, 'Wygrała gra „Wingspan” — głosowanie zakończono ręcznie, a ta gra prowadziła (3/4 głosów).') !== false,
   'ended early, said in words');
ok(strpos($page, 'Wygrała gra „Gra | z kreską votes=1/1” — zebrała') !== false, 'a name containing the separators comes through whole');
ok(strpos($page, '<td data-label="Szczegóły">Stary format</td>') !== false, 'an older row is shown as it was stored');
ok(strpos($page, 'title="retired_action">retired_action</td>') !== false, 'an action with no name shows its key');
ok(strpos($page, 'reason=quota') === false, 'the stored form never reaches the page');

tg_set_opt('default_language', 'en');
$page = tg_get($adminId, 'admin.php', ['tab' => 'logs', 'event_id' => $eventId]);
$page = html_entity_decode($page, ENT_QUOTES, 'UTF-8');   // the quotes arrive escaped
ok(strpos($page, '>Poll resolved</td>') !== false
   && strpos($page, '"Azul" won — it reached the votes it needed (2/2). (poll #' . $pq . ' → game #' . $gq . ')') !== false
   && strpos($page, '"Cascadia" won — the voting deadline passed with it in the lead (1/2 votes).') !== false
   && strpos($page, '"Wingspan" won — voting was ended early with it in the lead (3/4 votes).') !== false,
   'the same rows read in English by an English viewer');
tg_set_opt('default_language', 'pl');

section('the event selector tells same-named events apart by date');
db_run("INSERT INTO events (name,num_days,access_token,is_archived) VALUES ('Wieczór',1,'t2',1)");
$octId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($octId,1,'2026-10-17','10:00','23:00')");
db_run("INSERT INTO events (name,num_days,access_token,is_archived) VALUES ('Weekend',2,'t3',1)");
$wkId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($wkId,1,'2026-09-05','10:00','23:00'),($wkId,2,'2026-09-06','10:00','23:00')");
db_run("INSERT INTO events (name,num_days,access_token,is_archived) VALUES ('Szkic',1,'t4',1)");
$draftId = (int)db()->lastInsertId();
$sel = tg_get($adminId, 'admin.php', ['tab' => 'logs', 'event_id' => $eventId]);
preg_match('#<select id="log_event".*?</select>#s', $sel, $sm);
$opts = preg_replace('/\s+/', ' ', strip_tags(str_replace('</option>', "|", $sm[0] ?? '')));
ok(strpos($opts, 'Wieczór — 21.11.2026 (Bieżące)') !== false, 'the current one: its date, and still marked current (' . trim($opts) . ')');
ok(strpos($opts, 'Wieczór — 17.10.2026 |') !== false, 'an older one with the same name: its own date');
ok(strpos($opts, 'Weekend — 05.09.2026 – 06.09.2026 |') !== false, 'a multi-day event: from – to');
ok(strpos($opts, 'Szkic |') !== false, 'an event with no days yet: just the name');

section('every admin checkbox option has a label, in both languages');
/* The options page draws each checkbox's label as t('opt_<name>'); a missing
 * entry shows the raw key ("opt_captcha_on_verify" did, as did its neighbour
 * opt_captcha_on_restore). Checked against the options list itself, so a new
 * option without a label fails here, not on the admin's screen. */
preg_match("/\\\$OPTION_TOGGLES\s*=\s*\[(.*?)\];/s", file_get_contents(TG_APP_ROOT . '/inc/admin/options.php'), $togM);
preg_match_all("/'([a-z0-9_]+)'/", $togM[1] ?? '', $togK);
ok(count($togK[1]) > 50, 'found the checkbox options (' . count($togK[1]) . ')');
$noLabel = [];
foreach ($togK[1] as $o) {
    foreach (['pl' => $pl, 'en' => $en] as $l => $L) if (!isset($L['opt_' . $o])) $noLabel[] = "opt_$o ($l)";
}
ok($noLabel === [], 'each has opt_<name> in pl and en' . ($noLabel ? ': ' . implode(', ', $noLabel) : ''));
require_once TG_APP_ROOT . '/inc/captcha.php';
$capMiss = [];
foreach (captcha_contexts() as $c) foreach (['pl' => $pl, 'en' => $en] as $l => $L) if (!isset($L['opt_captcha_on_' . $c])) $capMiss[] = "$c ($l)";
ok($capMiss === [], 'including every captcha place' . ($capMiss ? ': ' . implode(', ', $capMiss) : ''));
$optsPage = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($optsPage, '>opt_') === false && strpos($optsPage, ' opt_captcha') === false, 'and the options page shows no raw keys');
ok(strpos($optsPage, 'Captcha przed wysłaniem kodu weryfikacyjnego') !== false && strpos($optsPage, 'Captcha przy przywracaniu usuniętej gry') !== false,
   'the two that were missing now read properly');

tg_result();

