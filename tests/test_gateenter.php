<?php
/* Pressing Enter in the add-game name box must SEARCH, not pick from a
 * library. Browsers answer Enter by clicking the form's first submit button in
 * markup order, so the gate must start with the search one whenever the search
 * is offered. (Checked in a real browser too: Enter sent go=mine before the
 * fix, go=bgg after.) */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO library_games (user_id,name,is_active) VALUES ($alaId,'Azul',1)");
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('E',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,'2026-11-20','16:00','23:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();

/** The go= value of every submit button inside the gate form, in markup order. */
function ge_buttons($html) {
    if (!preg_match('#<form[^>]*id="gate-form".*?</form>#s', $html, $m)) return null;
    preg_match_all('#<button type="submit"[^>]*name="go" value="([a-z]+)"#', $m[0], $b);
    return $b[1];
}

tg_set_opt('club_library', '1');
tg_set_opt('bgg_api_code', 'x');

section('with a library button before the search box');
$h = tg_get($alaId, 'add_game.php', ['table' => $tableId]);
$b = ge_buttons($h);
ok(is_array($b) && in_array('mine', $b, true), 'fixture: the own-library button is in the form');
ok(($b[0] ?? '') === 'bgg', 'the FIRST submit button is the search, so Enter searches (' . implode(',', (array)$b) . ')');
ok(array_search('mine', $b, true) < array_search('bgg', array_slice($b, 1), true) + 1,
   'while the visible library button still comes before the visible search button');
ok(strpos($h, 'class="sr-only gate-enter-default"') !== false
   && strpos($h, 'tabindex="-1" aria-hidden="true"') !== false,
   'the extra button is invisible, out of the tab order and hidden from screen readers');
preg_match('#<button[^>]*gate-enter-default[^>]*>#', $h, $tag);
ok(isset($tag[0]) && preg_match('#\shidden[\s>=]|display:\s*none#', $tag[0]) === 0,
   'and not display:none / hidden, which some browsers skip when picking the default');

section('disabled while the box is empty, like the visible button');
/* The guard in scripts.js disables the search buttons until something is
 * typed; it must reach the invisible one too, or Enter on an empty box would
 * search for nothing. (Checked in a real browser: empty or spaces -> both
 * disabled, Enter posts nothing; a title -> both enabled, Enter sends go=bgg.) */
$js = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
ok(strpos($js, "document.querySelectorAll('button[name=\"go\"][value=\"bgg\"]').forEach") !== false,
   'the guard takes EVERY go=bgg button, not just the first');
ok(strpos($js, "var empty = nameInput.value.trim() === '';") !== false && strpos($js, 'btn.disabled = empty;') !== false,
   'and disables each one while the name is empty or only spaces');
preg_match('#<button[^>]*gate-enter-default[^>]*>#', $h, $tag);
ok(isset($tag[0]) && strpos($tag[0], 'name="go"') !== false && strpos($tag[0], 'value="bgg"') !== false,
   'the invisible button carries name="go" value="bgg", so the guard matches it');
$formHtml = preg_match('#<form[^>]*id="gate-form".*?</form>#s', $h, $fm) ? $fm[0] : '';
ok(substr_count($formHtml, 'name="name"') === 1, 'and shares the form with the one name box the guard watches');

section('with the club shelf preferred above the box');
tg_set_opt('club_shelf', '1');
tg_set_opt('club_shelf_pick', '1');
tg_set_opt('library_prefer_club', '1');
db_run("INSERT INTO club_library_games (name) VALUES ('Catan')");
$b = ge_buttons(tg_get($alaId, 'add_game.php', ['table' => $tableId]));
ok(($b[0] ?? '') === 'bgg' && in_array('club', $b, true), 'still the search first (' . implode(',', (array)$b) . ')');

section('no search on offer, no extra button');
tg_set_opt('bgg_api_code', '');
$h = tg_get($alaId, 'add_game.php', ['table' => $tableId]);
ok(strpos($h, 'gate-enter-default') === false, 'without a BGG code there is no search, so nothing to default to');
ok(!in_array('bgg', (array)ge_buttons($h), true), 'and no search button at all');

tg_result();
