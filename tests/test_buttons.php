<?php
/* Button consistency: the danger buttons' hover state, the poll forms' action
 * layout, and the site-wide rule that every cancel/back control is a .btn. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Testcon',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Ala',$adminId,'16:00',0,1)");
$pollId = (int)db()->lastInsertId();
foreach (['Alfa', 'Beta'] as $n) {
    db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
            VALUES ($pollId,?,3,4,90,2)", [$n]);
}
tg_set_opt('allow_polls', '1');

$css = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');

section('a red button stays red on hover');
/* The bug: .btn-danger had no :hover rule, so .btn-small:hover — same
 * specificity, defined one line earlier — repainted it light grey while the
 * white text stayed, which is unreadable. */
ok(strpos($css, '.btn-danger:hover') !== false, 'the danger button has a hover rule at all');
$rule = substr($css, strpos($css, '.btn-danger:hover'));
$rule = substr($rule, 0, strpos($rule, '}'));
ok(strpos($rule, 'background') !== false,
   'it restates the background, so .btn-small:hover cannot grey it out');
ok(strpos($rule, 'color') !== false, 'and the text colour, so it never goes white-on-grey');
ok(strpos($css, '.btn-danger:hover') > strpos($css, '.btn-small:hover'),
   'and it is defined after .btn-small:hover, which is what settles the cascade');

section('edit poll: add-a-game above, save and cancel at the very bottom');
$edit = tg_get($adminId, 'edit_poll.php', ['poll' => $pollId]);
ok(strpos($edit, 'class="poll-form-add"') !== false, 'the add-a-game line is rendered');
ok(strpos($edit, 'class="form-actions"') !== false, 'the save/cancel line is rendered');
ok(preg_match('/poll-form-add.*?add_poll_game\.php.*?btn-danger|btn-danger.*?add_poll_game\.php/s', $edit) === 1
   || preg_match('/<a class="btn btn-danger" href="add_poll_game\.php/', $edit) === 1,
   'the add-a-game link is styled as a red button');
ok(strpos($edit, 'class="poll-form-add"') < strpos($edit, 'class="form-actions"'),
   'add-a-game sits above save/cancel');

/* The save button is below the candidate list, outside the settings form, so it
 * reaches back up via form="poll-settings". Without that it submits nothing. */
ok(strpos($edit, 'id="poll-settings"') !== false, 'the settings form carries an id');
ok(preg_match('/<button type="submit" form="poll-settings"/', $edit) === 1,
   'and the save button points at it');
ok(strpos($edit, 'form="poll-settings"') > strpos($edit, 'poll-cand-list'),
   'the save button really is below the candidate list');
/* Whatever the markup does, saving must still work. */
tg_page($adminId, 'edit_poll.php', ['poll' => $pollId],
        ['action' => 'save', 'poll' => $pollId, 'start_time' => '17:30']);
ok(db_val("SELECT start_time FROM polls WHERE id=$pollId") === '17:30',
   'and the form still submits from down there');

section('add poll: same arrangement');
$add = tg_get($adminId, 'add_poll.php', ['table' => $tableId]);
ok(strpos($add, 'class="poll-form-add"') !== false, 'add-a-game has its own line');
/* The button also carries formnovalidate, so the required consent box cannot
 * block adding a candidate — match the attributes present, not their order. */
ok(preg_match('/<button type="submit" name="do" value="addgame"[^>]*class="btn btn-danger"/', $add) === 1,
   'styled as a red button, matching the edit screen');
ok(strpos($add, 'class="form-actions"') !== false, 'save/cancel share the line below');
ok(strpos($add, 'class="poll-form-add"') < strpos($add, 'class="form-actions"'),
   'in that order');
ok(strpos($add, 'value="finish"') < strpos($add, 'value="cancel"'),
   'save comes before cancel, as everywhere else');

section('every cancel and back control is a button, site-wide');
/* Some were bare text links and some were grey buttons; the mix looked
 * accidental. Prose links inside a sentence (log in, register, forgot your
 * password) are a different thing and deliberately excluded. */
$stray = [];
foreach (glob(TG_APP_ROOT . '/templates/light/*.php') as $file) {
    if (basename($file) === 'header.php') continue;   // exposes the string to JS, not a control
    foreach (file($file) as $no => $line) {
        if (!preg_match("/t\('(cancel|back|delgame_back|delpoll_back)'\)/", $line)) continue;
        if (strpos($line, 'class="btn') === false) {
            $stray[] = basename($file) . ':' . ($no + 1);
        }
    }
}
ok(count($stray) === 0, 'no bare cancel/back links left (' . implode(' ', $stray) . ')');

section('the poll candidate remove button is a danger button');
ok(preg_match('/<button type="submit" class="btn btn-small btn-danger">/', $edit) === 1,
   'so it picks up the fixed hover rule');

section('a link and a submit button look the same');
/* The bug behind the screenshots: base .btn set no background, colour or font,
 * so <a class="btn"> fell back to link styling (bare red text in classic) while
 * <button class="btn"> picked up the browser's grey chrome — and the two came
 * out different sizes because form controls don't inherit font-family. */
$base = substr($css, strpos($css, "\n.btn {"));
$base = substr($base, 0, strpos($base, '}'));
foreach (['background', 'color', 'font-family', 'padding', 'border'] as $prop) {
    ok(strpos($base, $prop) !== false, "base .btn states $prop, so both elements match on it");
}
ok(strpos($base, 'text-decoration') !== false, 'and kills the link underline');
ok(strpos($css, '.btn[disabled]') !== false, 'disabled buttons are visibly dimmed');
/* Each variant must restate border-color or the neutral border frames it. */
foreach (['.btn-primary {', '.btn-danger {', '.btn-secondary {'] as $sel) {
    $r = substr($css, strpos($css, $sel));
    $r = substr($r, 0, strpos($r, '}'));
    ok(strpos($r, 'border-color') !== false, "$sel restates border-color");
}

section('BGG: searching with an empty name explains itself');
tg_set_opt('bgg_api_code', 'testkey');
$empty = tg_page($adminId, 'add_game.php', ['table' => $tableId],
                 ['table' => $tableId, 'go' => 'bgg', 'name' => '']);
ok(strpos($empty, 'addgame_search_empty') !== false
   || strpos($empty, t('addgame_search_empty')) !== false,
   'the server refuses an empty search with a real message');
ok(strpos($empty, t('addgame_search_none')) === false,
   'and does NOT claim the game was not found');
ok(strpos($empty, 'class="btn"') !== false, 'with a way back');

/* Whitespace is not a search term either. */
$blank = tg_page($adminId, 'add_game.php', ['table' => $tableId],
                 ['table' => $tableId, 'go' => 'bgg', 'name' => '   ']);
ok(strpos($blank, t('addgame_search_empty')) !== false, 'spaces count as empty');

section('BGG: a missing API code says so');
tg_set_opt('bgg_api_code', '');
$nokey = tg_page($adminId, 'add_game.php', ['table' => $tableId],
                 ['table' => $tableId, 'go' => 'bgg', 'name' => 'Tzolkin']);
ok(strpos($nokey, t('addgame_search_nokey')) !== false,
   'an unconfigured integration is named as the reason');
ok(strpos($nokey, t('addgame_search_none')) === false,
   'rather than looking like the game does not exist');

section('the poll candidate search behaves identically');
$pEmpty = tg_page($adminId, 'add_poll_game.php', ['poll' => $pollId],
                  ['poll' => $pollId, 'go' => 'bgg', 'name' => '']);
ok(strpos($pEmpty, t('addgame_search_empty')) !== false, 'empty name is refused there too');
$pNoKey = tg_page($adminId, 'add_poll_game.php', ['poll' => $pollId],
                  ['poll' => $pollId, 'go' => 'bgg', 'name' => 'Tzolkin']);
ok(strpos($pNoKey, t('addgame_search_nokey')) !== false, 'and the missing code is explained');

section('bgg_configured reflects the option');
require_once TG_APP_ROOT . '/inc/bgg.php';
tg_set_opt('bgg_api_code', '');
ok(tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/bgg.php', true) . '; echo bgg_configured() ? "y" : "n";') === 'n',
   'blank code -> not configured');
tg_set_opt('bgg_api_code', '   ');
ok(tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/bgg.php', true) . '; echo bgg_configured() ? "y" : "n";') === 'n',
   'whitespace-only code -> not configured');
tg_set_opt('bgg_api_code', 'abc123');
ok(tg_eval('require ' . var_export(TG_APP_ROOT . '/inc/bgg.php', true) . '; echo bgg_configured() ? "y" : "n";') === 'y',
   'a real code -> configured');

section('the browser-side guard exists as well as the server one');
$js = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
ok(strpos($js, 'initBggSearchGuard') !== false, 'the guard is wired up');
ok(strpos($js, 'button[name="go"][value="bgg"]') !== false, 'it targets the BGG button');
/* It must NOT be a hardcoded disabled attribute, or no-JS users could never
 * search at all. */
$gate = tg_get($adminId, 'add_game.php', ['table' => $tableId]);
ok(preg_match('/value="bgg"[^>]*disabled/', $gate) === 0,
   'the markup ships the button enabled, so it still works without JS');

section('every user-facing form ends in one .form-actions block');
/* Before this, some forms wrapped their save/cancel pair and some left the
 * buttons loose in the <form>, so a club could not style "the buttons at the
 * bottom of a form" without hunting each template. One class now, and this
 * test is what stops the next form drifting back.
 *
 * Deliberately NOT included, and why:
 *   .gate-buttons / .delgame-buttons — stacked column layouts for a choice
 *      between big alternatives, not a save/cancel pair; flattening them into
 *      a row would change a deliberate design.
 *   inline card and list buttons (edit, delete, sign up, per-candidate remove)
 *      — they belong to a row, not to the end of a form.
 *   the mailing box — its button sits inside .mailing-row, which is already a
 *      flex row pairing it with the email input. */
$faTemplates = ['add_game_form', 'poll_candidate_form', 'sign_up', 'vote_form', 'bring_back',
                'message_form', 'register_form', 'login', 'recover', 'player_confirm',
                'verify_challenge', 'user_panel', 'move_confirm', 'edit_poll', 'poll_main',
                'end_poll_confirm'];
foreach ($faTemplates as $faName) {
    $faSrc = file_get_contents(TG_APP_ROOT . '/templates/light/' . $faName . '.php');
    ok(strpos($faSrc, 'class="form-actions"') !== false, "$faName wraps its buttons in .form-actions");
}

/* The old name is gone from every template. It stays in the STYLESHEET as an
 * alias, because five clubs are already live and may have written CSS against
 * it — a rename should not silently break someone's theme. */
foreach (glob(TG_APP_ROOT . '/templates/*/*.php') as $faFile) {
    ok(strpos(file_get_contents($faFile), 'poll-form-actions') === false,
       basename(dirname(dirname($faFile))) . '/' . basename($faFile) . ' no longer uses the old class');
}
$faCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($faCss, '.form-actions,') !== false && strpos($faCss, '.poll-form-actions {') !== false,
   'the stylesheet keeps the old name as an alias');

/* The buttons carry the vertical gap when loose in a form (.btn margin-top);
 * inside the flex container that margin is zeroed and the container carries it,
 * so the spacing above the button row is unchanged either way. */
ok(preg_match('/\.form-actions \.btn \{[^}]*margin-top:\s*0/', $faCss) === 1,
   'buttons drop their own top margin inside the container');
ok(preg_match('/\.form-actions \{[^}]*margin-top:\s*1\.2rem/', $faCss) === 1,
   'and the container carries it instead');

tg_result();
