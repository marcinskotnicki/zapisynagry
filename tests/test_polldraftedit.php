<?php
/* Editing a game while a NEW poll is still being created — like the options of
 * an existing poll, which could already be edited.
 *
 * Walked through on one shared session, as a visitor would: start a poll, add
 * two games, edit the second, finish. The draft lives in the session, so each
 * step is checked through what the next page shows.
 *
 *   - each game in the new-poll list has "Edytuj" beside "Usuń";
 *   - pressing it keeps what was typed into the poll form (as every button there
 *     does) and opens the game form filled in, titled as an edit, with Save;
 *   - saving changes that game IN PLACE (same position, nothing appended);
 *     an empty name is refused and the edit target kept; an index that does
 *     not exist opens nothing; the finished poll has the edited game.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Wieczór',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($eventId,1,?,'10:00','23:00')", [date('Y-m-d', time() + 3 * 86400)]);
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
foreach (['allow_polls' => '1', 'antibot_delay_form' => '0', 'antibot_delay_click' => '0', 'start_within_event_hours' => '0'] as $k => $v) tg_set_opt($k, $v);

$sid = 'pdraft' . $GLOBALS['tg_nonce'];
$addGame = function ($name, $req, array $extra = []) use ($alaId, $tableId, $sid) {
    return tg_page($alaId, 'add_poll_game.php', ['table' => $tableId], array_merge(
        ['mode' => 'save', 'table' => $tableId, 'source' => 'manual', 'name' => $name, 'length_minutes' => 60,
         'weight' => 2, 'max_players' => 4, 'required_players' => $req], $extra), $sid);
};
$pollPage = function () use ($alaId, $tableId, $sid) { return tg_get($alaId, 'add_poll.php', ['table' => $tableId], $sid); };
/** The draft's game list as "name (wymaga N)" strings, in order. */
$list = function ($html) {
    preg_match('#<ul class="poll-candidate-list">(.*?)</ul>#s', $html, $m);
    preg_match_all('#<span class="cand-name">([^<]*)</span>\s*<span class="muted">([^<]*)</span>#', $m[1] ?? '', $mm, PREG_SET_ORDER);
    return array_map(function ($x) { return html_entity_decode($x[1]) . ' (' . $x[2] . ')'; }, $mm);
};

section('the buttons');
$pollPage();                                   // starts the draft
$addGame('Azul', 4);
$addGame('Root', 4);
$p = $pollPage();
ok($list($p) === ['Azul (wymaga 4)', 'Root (wymaga 4)'], 'fixture: two games in the new poll');
ok(strpos($p, 'name="do" value="edit:0"') !== false && strpos($p, 'name="do" value="edit:1"') !== false,
   'each has an edit button');
ok(preg_match('#value="edit:1" formnovalidate class="btn btn-small">Edytuj</button>\s*<button type="submit" name="do" value="rem:1"#', $p) === 1,
   'labelled "Edytuj", just before "Usuń"');

section('pressing it keeps what was typed in the poll form');
tg_page($alaId, 'add_poll.php', ['table' => $tableId], ['do' => 'edit:1', 'table' => $tableId, 'name' => 'Ala Nowak', 'start_time' => '19:15'], $sid);
$p = $pollPage();
ok(strpos($p, 'id="p_name" name="name" value="Ala Nowak"') !== false && strpos($p, 'value="19:15"') !== false,
   'the name and time typed before pressing it are kept');

section('the form');
$f = tg_get($alaId, 'add_poll_game.php', ['table' => $tableId, 'edit_draft' => 1], $sid);
ok(strpos($f, '<h1>Edycja opcji głosowania</h1>') !== false, 'titled as an edit');
ok(preg_match('/name="name"[^>]*value="Root"/', $f) === 1 && preg_match('/name="required_players"[^>]*value="4"/', $f) === 1,
   'filled in with that game');
ok(strpos($f, 'name="edit_draft" value="1"') !== false && strpos($f, 'name="edit_cand"') === false,
   'carrying which draft game it edits (not a saved poll\'s option)');
ok(preg_match('#<button type="submit" class="btn btn-primary">Zapisz</button>#', $f) === 1, 'with "Zapisz"');
$f0 = tg_get($alaId, 'add_poll_game.php', ['table' => $tableId, 'edit_draft' => 0], $sid);
ok(preg_match('/name="name"[^>]*value="Azul"/', $f0) === 1 && strpos($f0, 'name="edit_draft" value="0"') !== false,
   'the first game (index 0) works too');
$f7 = tg_get($alaId, 'add_poll_game.php', ['table' => $tableId, 'edit_draft' => 7], $sid);
ok(strpos($f7, 'name="edit_draft"') === false && strpos($f7, 'Edycja opcji głosowania') === false,
   'a game that is not in the draft: no edit form');

section('saving');
$bad = $addGame('   ', 2, ['edit_draft' => 1]);
ok(strpos($bad, 'name="edit_draft" value="1"') !== false, 'an empty name is refused, still editing the same game');
ok($list($pollPage()) === ['Azul (wymaga 4)', 'Root (wymaga 4)'], '...and nothing changed');
$addGame('Root: Underworld', 2, ['edit_draft' => 1]);
ok($list($pollPage()) === ['Azul (wymaga 4)', 'Root: Underworld (wymaga 2)'], 'saved: changed in place, nothing appended');
$addGame('Azul: Letnie pawilony', 3, ['edit_draft' => 0]);
ok($list($pollPage()) === ['Azul: Letnie pawilony (wymaga 3)', 'Root: Underworld (wymaga 2)'], 'the first one too, order kept');
$addGame('Cascadia', 4);
ok(count($list($pollPage())) === 3, 'adding still appends');

section('finishing');
tg_page($alaId, 'add_poll.php', ['table' => $tableId], ['do' => 'finish', 'table' => $tableId, 'name' => 'Ala Nowak',
    'email' => 'ala@t.pl', 'start_time' => '19:15', 'deadline_hours' => 0], $sid);
$pollId = (int)db_val('SELECT MAX(id) FROM polls');
$opts = db_all('SELECT name, required_players FROM poll_games WHERE poll_id = ? ORDER BY id', [$pollId]);
ok(array_map(function ($o) { return $o['name'] . '/' . $o['required_players']; }, $opts)
   === ['Azul: Letnie pawilony/3', 'Root: Underworld/2', 'Cascadia/4'], 'the poll is saved with the edited games');

tg_result();
