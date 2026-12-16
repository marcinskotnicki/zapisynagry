<?php
/* Game deletion: who chooses how, how a kept game looks, and what happens to
 * the owner's own sign-up.
 *
 * The delicate part is item 3 — removing the bringer's sign-up only when it is
 * really them. Two people at a club can share a first name, and deleting the
 * wrong person's place is worse than leaving a stale one.
 */
require __DIR__ . '/harness.php';
tg_setup();
require_once TG_APP_ROOT . '/inc/events.php';

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('E',1,'tokdel')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'" . date('Y-m-d') . "','10:00','23:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();

tg_set_opt('antibot_delay_click', '0');
tg_set_opt('antibot_delay_form', '0');
tg_set_opt('verification_method', 'none');
options_load();

/** A fresh game, optionally owned by an email / account. */
$mkGame = function ($email = null, $userId = null, $archived = 0) use ($tableId, $eventId, $dayId) {
    db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,
            length_minutes,explain_rules,weight,brings_name,brings_email,brings_user_id,is_archived)
            VALUES ($tableId,$eventId,$dayId,'Gra',4,'16:00',120,0,3,'Ala',?,?,?)",
           [$email, $userId, $archived]);
    return (int)db()->lastInsertId();
};
/** '' when the row is gone, else the is_archived flag as an int. */
$stateOf = function ($id) {
    $row = db_one('SELECT is_archived FROM games WHERE id = ?', [$id]);
    return $row === null ? 'gone' : (int)$row['is_archived'];
};

section('the admin decides how games may be removed');
$freshDb = new PDO('sqlite::memory:');
$freshDb->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($freshDb->query("SELECT value FROM options WHERE key='game_deletion'")->fetchColumn() === 'choose',
   'it defaults to letting players choose, as before');
ok(count(game_deletion_modes()) === 3, 'three modes exist');

/* Enforced in the controller, not just by hiding buttons — a posted choice is
 * only a form field. */
tg_set_opt('game_deletion', 'choose');
options_load();
$g = $mkGame();
tg_page(0, 'delete_game.php', [], ['game' => $g, 'choice' => 'everything']);
ok($stateOf($g) === 'gone', 'choose: a permanent delete goes through');
$g = $mkGame();
tg_page(0, 'delete_game.php', [], ['game' => $g, 'choice' => 'archive']);
ok($stateOf($g) === 1, 'choose: and so does keeping it');

tg_set_opt('game_deletion', 'soft');
options_load();
$g = $mkGame();
tg_page(0, 'delete_game.php', [], ['game' => $g, 'choice' => 'everything']);
ok($stateOf($g) === 1, 'soft: a posted permanent delete is downgraded to keeping it');

tg_set_opt('game_deletion', 'hard');
options_load();
$g = $mkGame();
tg_page(0, 'delete_game.php', [], ['game' => $g, 'choice' => 'archive']);
ok($stateOf($g) === 'gone', 'hard: a posted keep is upgraded to a permanent delete');

/* An admin removing an ALREADY-kept game for good is the second half of a soft
 * delete, not a way around the setting. */
tg_set_opt('game_deletion', 'soft');
options_load();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('del@t.pl','x','Del',1)");
$adminId = (int)db()->lastInsertId();
$g = $mkGame(null, null, 1);
tg_page($adminId, 'delete_game.php', [], ['game' => $g, 'choice' => 'everything']);
ok($stateOf($g) === 'gone', 'an admin can still purge a game that was already kept');

section('the confirm screen offers only what is allowed');
tg_set_opt('game_deletion', 'soft');
options_load();
$g = $mkGame();
$screen = tg_get(0, 'delete_game.php', ['game' => $g]);
ok(strpos($screen, 'value="archive"') !== false, 'soft: the keep button is there');
ok(strpos($screen, 'value="everything"') === false, 'and the permanent one is not');
tg_set_opt('game_deletion', 'hard');
options_load();
$screen = tg_get(0, 'delete_game.php', ['game' => $g]);
ok(strpos($screen, 'value="archive"') === false, 'hard: no keep button');
ok(strpos($screen, 'value="everything"') !== false, 'only the permanent one');
tg_set_opt('game_deletion', 'choose');
options_load();
$screen = tg_get(0, 'delete_game.php', ['game' => $g]);
ok(strpos($screen, 'value="archive"') !== false && strpos($screen, 'value="everything"') !== false,
   'choose: both');

section("the owner's own sign-up goes with their game");
/* Matched by ACCOUNT first — the strongest signal there is. */
db_run("INSERT INTO users (email,password_hash,display_name) VALUES ('own@t.pl','x','Ala')");
$ownerId = (int)db()->lastInsertId();
$g = $mkGame('own@t.pl', $ownerId);
db_run("INSERT INTO players (game_id,name,user_id) VALUES ($g,'Ala',$ownerId)");
db_run("INSERT INTO players (game_id,name) VALUES ($g,'Ola')");
tg_page(0, 'delete_game.php', [], ['game' => $g, 'choice' => 'archive']);
$left = array_column(db_all("SELECT name FROM players WHERE game_id = $g"), 'name');
ok($left === ['Ola'], 'matched by account, the owner is removed and everyone else stays');

/* Then by email. */
$g = $mkGame('ala@t.pl');
db_run("INSERT INTO players (game_id,name,email) VALUES ($g,'Ala','ala@t.pl')");
db_run("INSERT INTO players (game_id,name) VALUES ($g,'Ola')");
tg_page(0, 'delete_game.php', [], ['game' => $g, 'choice' => 'archive']);
ok(array_column(db_all("SELECT name FROM players WHERE game_id = $g"), 'name') === ['Ola'],
   'matched by email likewise');

/* THE case this care exists for: the game has an email and the sign-up has a
 * DIFFERENT one. Same first name, different person — leave them alone. */
$g = $mkGame('ala@t.pl');
db_run("INSERT INTO players (game_id,name,email) VALUES ($g,'Ala','inna@t.pl')");
tg_page(0, 'delete_game.php', [], ['game' => $g, 'choice' => 'archive']);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id = $g") === 1,
   'a same-named player with another email keeps their place');

/* With no email on the game there is nothing better than the name — and that
 * is only good enough when exactly one player carries it. */
$g = $mkGame();
db_run("INSERT INTO players (game_id,name) VALUES ($g,'Ala')");
tg_page(0, 'delete_game.php', [], ['game' => $g, 'choice' => 'archive']);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id = $g") === 0,
   'a unique name match is removed');
$g = $mkGame();
db_run("INSERT INTO players (game_id,name) VALUES ($g,'Ala')");
db_run("INSERT INTO players (game_id,name) VALUES ($g,'Ala')");
tg_page(0, 'delete_game.php', [], ['game' => $g, 'choice' => 'archive']);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id = $g") === 2,
   'but an ambiguous one is left alone rather than guessed at');

/* Nothing to remove is not an error. */
$g = $mkGame('ala@t.pl');
db_run("INSERT INTO players (game_id,name) VALUES ($g,'Ola')");
tg_page(0, 'delete_game.php', [], ['game' => $g, 'choice' => 'archive']);
ok($stateOf($g) === 1 && (int)db_val("SELECT COUNT(*) FROM players WHERE game_id = $g") === 1,
   'a game the owner never joined still archives cleanly');

section('how a kept game is shown');
ok($freshDb->query("SELECT value FROM options WHERE key='deleted_games_display'")->fetchColumn() === 'name',
   'it defaults to the name only, as before');

$g = $mkGame('ala@t.pl', null, 1);
db_run("INSERT INTO players (game_id,name) VALUES ($g,'Ola')");
tg_set_opt('deleted_games_display', 'name');
options_load();
$page = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($page, 'game-archived') !== false, 'name mode: the small greyed card');
ok(strpos($page, 'Ola') === false, 'with no sign-ups listed');

tg_set_opt('deleted_games_display', 'full');
options_load();
$page = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($page, 'class="game-deleted"') !== false, 'full mode: the card is wrapped and marked');
ok(strpos($page, 'Ola') !== false, 'showing who had signed up');
/* Display-only: a deleted game cannot be joined, edited or commented on. The
 * wrapper passes readonly, so every theme's card suppresses its own controls
 * without each needing its own rule. */
/* Scoped to the wrapper: the page also carries live games from earlier
 * sections, which legitimately DO offer sign-up. */
preg_match('#<div class="game-deleted">.*?</article>#s', $page, $delCard);
ok(!empty($delCard), 'the deleted card can be isolated');
ok(strpos($delCard[0] ?? '', 'sign_up.php') === false, 'but nobody can sign up to it');
ok(strpos($delCard[0] ?? '', 'edit_game.php') === false, 'nor edit it');
ok(strpos($delCard[0] ?? '', 'bring_back.php') !== false, 'while the way back is still offered');

/* Every theme forks game_card.php, so the gate has to be in all of them or the
 * setting silently does nothing on eight of the ten. */
foreach (glob(TG_APP_ROOT . '/templates/*/game_card.php') as $cardTpl) {
    $theme = basename(dirname($cardTpl));
    ok(strpos(file_get_contents($cardTpl), "deleted_games_display() !== 'full'") !== false,
       "$theme's card honours the setting");
}

section('restoring a game can move it to a new time');
/* The old time was chosen by someone who has since withdrawn, and the day's
 * hours may have changed while the game was put away. */
tg_set_opt('allow_start_outside_hours', '1');
options_load();
$g = $mkGame(null, null, 1);
ok(strpos(tg_get(0, 'bring_back.php', ['game' => $g]), 'name="start_time"') !== false,
   'the form offers a start time');
tg_page(0, 'bring_back.php', [], ['game' => $g, 'name' => 'Ola', 'start_time' => '18:30']);
$row = db_one("SELECT start_time, is_archived, brings_name FROM games WHERE id = $g");
ok($row['start_time'] === '18:30', 'the new time is stored');
ok((int)$row['is_archived'] === 0, 'and the game is back');
ok($row['brings_name'] === 'Ola', 'owned by whoever restored it');

/* A blank or malformed time keeps the old slot rather than rejecting the whole
 * form — matching how add_game.php falls back. */
$g = $mkGame(null, null, 1);
tg_page(0, 'bring_back.php', [], ['game' => $g, 'name' => 'Ola', 'start_time' => '']);
ok(db_val("SELECT start_time FROM games WHERE id = $g") === '16:00', 'a blank time keeps the original');

/* And the same hours rule as adding or editing applies. */
tg_set_opt('allow_start_outside_hours', '0');
options_load();
$g = $mkGame(null, null, 1);
tg_page(0, 'bring_back.php', [], ['game' => $g, 'name' => 'Ola', 'start_time' => '03:00']);
$row = db_one("SELECT start_time, is_archived FROM games WHERE id = $g");
ok($row['start_time'] === '16:00' && (int)$row['is_archived'] === 1,
   'a time outside the event hours is refused, leaving the game put away');
tg_set_opt('allow_start_outside_hours', '1');
options_load();

section('the strings exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_game_deletion', 'opt_game_deletion_choose', 'opt_game_deletion_soft',
          'opt_game_deletion_hard', 'opt_game_deletion_note',
          'opt_deleted_games_display', 'opt_deleted_games_display_name',
          'opt_deleted_games_display_full', 'opt_deleted_games_display_note'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

section('the deleted-game wrapper keeps its width in every theme');
/* front_event.php wraps a full deleted card in <div class="game-deleted">
 * rather than <article class="game-card"> — so any theme that sized
 * .game-card as a percentage of its PARENT (elvish, schematic-compact, space)
 * had the inner card collapse, because the new parent (.game-deleted) carried
 * none of that sizing. Each of those three themes gives .game-deleted the same
 * flex-basis as .game-card and forces the card inside it to 100%. */
foreach (['elvish', 'schematic-compact', 'space'] as $theme) {
    $css = file_get_contents(TG_APP_ROOT . '/templates/' . $theme . '/css/style.css');
    ok(preg_match('/\.tpl-' . preg_quote($theme, '/') . ' \.game-deleted\s*[>{]/', $css) === 1,
       "$theme sizes the wrapper itself");
    ok(strpos($css, 'width:100%') !== false || strpos($css, 'width: 100%') !== false,
       "$theme forces the inner card to fill it");
}
/* The mobile override has to reference the real class — a typo\'d selector
 * parses fine and simply never matches anything, so nothing here would fail
 * loudly without checking the text itself. */
$spaceCss = file_get_contents(TG_APP_ROOT . '/templates/space/css/style.css');
ok(strpos($spaceCss, 'gamne-deleted') === false, 'no leftover misspelled selector');
ok(strpos($spaceCss, '..tpl-space') === false, 'and no doubled leading dot');
ok(preg_match('/\.tpl-space \.game-deleted \{ flex: 1 1 100%/', $spaceCss) === 1,
   'the mobile override actually targets .game-deleted');

tg_result();
