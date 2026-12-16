<?php
/* "Hide advanced form fields" (appearance option simple_forms).
 *
 *   never (default) — nothing changes; guests — visitors not signed in get the
 *   short form; nonadmins — everybody but admins; toggle — everybody, with a
 *   small "Więcej opcji" link that shows the rest.
 *
 * The short form hides (CSS, class adv-field under form-simple) — never
 * removes: every field is still in the page and is sent with its value. What
 * counts as advanced: play time and difficulty (except when adding a game by
 * hand), the rules link, a poll's deadline, every checkbox (not the legal
 * consent one), and the poll's "if someone leaves" choice. Plus: "show who
 * voted for what" is now ON by default for a new poll.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Wieczór',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,?,'10:00','23:00')", [date('Y-m-d', time() + 3 * 86400)]);
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,start_time,max_players,length_minutes,weight,brings_name,added_by_user_id) VALUES (?,?,?,'Azul','18:00',4,45,1.8,'Ala',?)",
       [$tableId, $eventId, $dayId, $alaId]);
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time) VALUES (?,?,?,'Ala',?,'20:00')", [$tableId, $eventId, $dayId, $alaId]);
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players) VALUES (?,'Root',3,4)", [$pollId]);
$candId = (int)db()->lastInsertId();
foreach (['allow_polls' => '1', 'allow_unregistered_add_games' => '1', 'allow_manual_links' => '1', 'email_require_mode' => '2',
          'notify_mode' => 'user_yes', 'antibot_delay_form' => '0', 'antibot_delay_click' => '0'] as $k => $v) tg_set_opt($k, $v);

/* Every form, as the visitor $uid sees it. */
$forms = function ($uid) use ($tableId, $gameId, $pollId, $candId) {
    return [
        'add game by hand' => tg_page($uid, 'add_game.php', ['table' => $tableId], ['go' => 'manual', 'name' => 'Nowa', 'table' => $tableId]),
        'edit game'        => tg_get($uid, 'edit_game.php', ['game' => $gameId]),
        'new poll'         => tg_get($uid, 'add_poll.php', ['table' => $tableId]),
        'poll option'      => tg_page_session($uid, 'add_poll_game.php', ['table' => $tableId], ['go' => 'manual', 'name' => 'X'],
                                  ['poll_draft' => ['table_id' => $tableId, 'games' => []]]),
        'edit poll'        => tg_get($uid, 'edit_poll.php', ['poll' => $pollId]),
        'edit poll option' => tg_get($uid, 'add_poll_game.php', ['poll' => $pollId, 'edit' => $candId]),
    ];
};
$isShort = function ($html) { return preg_match('/<form[^>]*class="[^"]*\bform-simple\b/', $html) === 1; };
$hasLink = function ($html) { return strpos($html, 'data-form-more>Więcej opcji</a>') !== false; };
/** Is the field holding input $name marked advanced? (Its wrapping div.) */
$adv = function ($html, $name) {
    if (!preg_match('/<div class="field ([^"]*)">(?:(?!<div class="field ).)*?name="' . preg_quote($name, '/') . '"/s', $html, $m)) return null;
    return strpos($m[1], 'adv-field') !== false;
};

section('the option');
ok(opt('simple_forms') === 'never', '"never" by default');
$opts = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(preg_match('#<select id="simple_forms" name="simple_forms">.*?</select>#s', $opts, $sel) === 1, 'a dropdown on the options page');
preg_match_all('/<option value="([a-z]+)"/', $sel[0] ?? '', $vals);
ok($vals[1] === ['never', 'guests', 'nonadmins', 'toggle'], 'with the four choices, in order');
ok(strpos($sel[0] ?? '', 'Ukrywaj przed wszystkimi, z linkiem „Więcej opcji”') !== false, 'labelled');

section('never: nothing changes');
foreach ([0, $alaId, $adminId] as $uid) {
    foreach ($forms($uid) as $name => $h) {
        if (strpos($h, '<form') === false) continue;
        ok(!$isShort($h) && !$hasLink($h), "never — $name, " . ($uid ? ($uid === $adminId ? 'admin' : 'member') : 'guest') . ': the full form');
    }
}

section('who gets the short form');
tg_set_opt('simple_forms', 'guests');
ok($isShort($forms(0)['add game by hand']) && !$hasLink($forms(0)['add game by hand']), 'guests: a guest gets it, with no link');
ok(!$isShort($forms($alaId)['new poll']), 'a member does not');
tg_set_opt('simple_forms', 'nonadmins');
$f = $forms($alaId);
ok($isShort($f['new poll']) && $isShort($f['edit game']) && $isShort($f['edit poll']), 'nonadmins: a member gets it');
ok(!$isShort($forms($adminId)['edit poll']), 'an admin does not');
tg_set_opt('simple_forms', 'toggle');
$f = $forms($adminId);
foreach ($f as $name => $h) {
    if (strpos($h, '<form') === false) continue;
    ok($isShort($h) && $hasLink($h), "toggle — $name: short, with the \"Więcej opcji\" link (even for an admin)");
}

section('what is advanced');
$f = $forms($alaId);
ok($adv($f['edit game'], 'length_minutes') === true && $adv($f['edit game'], 'weight') === true, 'editing a game: time and difficulty hidden');
ok($adv($f['add game by hand'], 'length_minutes') === false && $adv($f['add game by hand'], 'weight') === false,
   'adding a game by hand: time and difficulty stay (nothing filled them in)');
ok($adv($f['edit poll option'], 'length_minutes') === true && $adv($f['poll option'], 'length_minutes') === false,
   'the same for a poll option: hidden when editing, shown when added by hand');
foreach (['add game by hand' => ['manual_link', 'add_self', 'require_email', 'notify_me'], 'edit game' => ['manual_link', 'require_email'],
          'new poll' => ['deadline_hours', 'add_self', 'show_results', 'require_email', 'revert_mode', 'notify_me'],
          'edit poll' => ['deadline_hours', 'show_results', 'require_email', 'revert_mode'], 'poll option' => ['manual_link']] as $form => $fields) {
    foreach ($fields as $fld) ok($adv($f[$form], $fld) === true, "$form: $fld is hidden");
}
foreach (['add game by hand' => ['name', 'max_players', 'start_time', 'brings_name', 'brings_email', 'comment', 'explain_rules'],
          'new poll' => ['name', 'email', 'start_time', 'comment', 'explain_rules']] as $form => $fields) {
    foreach ($fields as $fld) ok($adv($f[$form], $fld) === false, "$form: $fld stays");
}
ok(substr_count($f['new poll'], 'type="checkbox"') === preg_match_all('/<div class="field field-check [^"]*adv-field|<div class="field field-notify adv-field/', $f['new poll']),
   'new poll: every checkbox is in a hidden field');
ok(strpos($f['new poll'], 'name="deadline_hours"') !== false && strpos($f['new poll'], 'name="show_results"') !== false,
   'hidden, not removed: the fields are still in the form, and are sent');
db_run("INSERT OR REPLACE INTO options (key, value) VALUES ('mailing_gdpr_text', 'Zgadzam się na przetwarzanie danych.')");
$withConsent = tg_page(0, 'add_game.php', ['table' => $tableId], ['go' => 'manual', 'name' => 'Nowa', 'table' => $tableId]);
ok(strpos($withConsent, 'name="gdpr_consent"') !== false && strpos($withConsent, '<div class="field field-check gdpr-consent">') !== false,
   'the legal consent checkbox is never hidden');
db_run("UPDATE options SET value = '' WHERE key = 'mailing_gdpr_text'");
$signup = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($signup, 'field field-notify adv-field') === false, '"email me" on sign-up forms is untouched (only the game/poll forms hide it)');

$reopenGame = $gameId;
db_run("UPDATE games SET poll_snapshot = ? WHERE id = ?", [json_encode(['v' => 2, 'reason' => 'deadline', 'winner' => $candId,
    'poll' => ['id' => 999, 'deadline' => '2020-01-01 00:00:00', 'revert_mode' => 'off', 'start_time' => '18:00'],
    'games' => [['id' => $candId, 'name' => 'Azul', 'required_players' => 3]], 'votes' => []]), $gameId]);
tg_set_opt('allow_poll_reopen', '1');
$ro = tg_get($alaId, 'reopen_poll.php', ['game' => $gameId]);
ok(strpos($ro, 'name="action" value="reopen"') !== false && !$isShort($ro) && !$hasLink($ro),
   'reopening a poll always shows the whole form (its deadline has just been moved, and must be checked)');

section('the page parts');
$css = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\.form-simple \.adv-field \{ display: none !important; \}/', $css) === 1, 'the CSS that hides them');
$js = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
ok(strpos($js, "closest('[data-form-more]')") !== false && strpos($js, "form.classList.remove('form-simple')") !== false,
   'the link shows them again');

section('"show who voted for what" is on for a new poll');
tg_set_opt('simple_forms', 'never');
$np = tg_get($alaId, 'add_poll.php', ['table' => $tableId], 'sfnew' . $GLOBALS['tg_nonce']);
ok(preg_match('/name="show_results" value="1" checked/', $np) === 1, 'ticked to begin with');
ok(preg_match('/name="show_results" value="1" checked/', tg_get($alaId, 'edit_poll.php', ['poll' => $pollId])) === 0,
   'an existing poll keeps what it has (this one: off)');

section('wording');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_simple_forms', 'opt_simple_forms_never', 'opt_simple_forms_guests', 'opt_simple_forms_nonadmins', 'opt_simple_forms_toggle',
          'opt_simple_forms_note', 'form_more_options'] as $k) {
    ok(isset($pl[$k], $en[$k]) && $pl[$k] !== $en[$k], "$k in pl and en");
}

tg_result();
