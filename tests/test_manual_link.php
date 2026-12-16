<?php
/* The rules / manual link: an optional URL on a game or a poll candidate,
 * shown as a button on the card, with an admin toggle to switch the whole
 * thing off.
 *
 * It deliberately mirrors the existing custom-link feature (games.link +
 * allow_custom_game_links + game_link_sanitize) rather than inventing a
 * parallel mechanism — including reusing that sanitiser, which is the part
 * that keeps a javascript: URL out of an href.
 */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Con',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
tg_set_opt('allow_polls', '1');
tg_set_opt('allow_manual_links', '1');
options_load();

section('the schema carries the column on both tables');
/* A poll candidate that wins becomes a game, so it needs the same field or the
 * link would be lost at exactly the moment it starts mattering. */
foreach (['games', 'poll_games'] as $tbl) {
    $cols = [];
    foreach (db_all("PRAGMA table_info($tbl)") as $c) $cols[] = $c['name'];
    ok(in_array('manual_link', $cols, true), "$tbl has a manual_link column");
}

section('manual_link(): what it will and will not hand to an href');
ok(manual_link(['manual_link' => 'https://ok.test/rules.pdf']) === 'https://ok.test/rules.pdf',
   'an https URL passes through');
ok(manual_link(['manual_link' => 'http://ok.test/rules.pdf']) === 'http://ok.test/rules.pdf',
   'and plain http too');
/* The whole reason this goes through a helper rather than straight into the
 * template: a row written by hand, or before a sanitiser existed, must not be
 * able to emit a script URL. */
ok(manual_link(['manual_link' => 'javascript:alert(1)']) === null, 'a javascript: URL is refused');
ok(manual_link(['manual_link' => 'data:text/html,<script>']) === null, 'so is a data: URL');
ok(manual_link(['manual_link' => 'ftp://x.test/a']) === null, 'and anything that is not http(s)');
ok(manual_link(['manual_link' => '']) === null, 'empty is null, not an empty href');
ok(manual_link([]) === null, 'and a row without the column at all does not warn or crash');

section('the admin toggle governs it everywhere');
tg_set_opt('allow_manual_links', '0');
options_load();
ok(manual_link(['manual_link' => 'https://ok.test/x.pdf']) === null,
   'switched off, even a valid link is withheld');
tg_set_opt('allow_manual_links', '1');
options_load();
ok(manual_link(['manual_link' => 'https://ok.test/x.pdf']) !== null, 'and comes back when switched on');
$optSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
ok(strpos($optSrc, "'allow_manual_links'") !== false, 'the option is in the boolean whitelist');
$screen = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($screen, 'name="allow_manual_links"') !== false, 'and on the Options screen');

section('saving: add, edit, and a poll candidate');
tg_page($adminId, 'add_game.php', ['table' => $tableId], [
    'mode' => 'save', 'name' => 'Viticulture', 'max_players' => 4, 'start_time' => '17:00',
    'length_minutes' => 90, 'weight' => 3, 'explain_rules' => 0,
    'manual_link' => 'example.test/rules.pdf',
]);
$game = db_one("SELECT id, manual_link FROM games WHERE name = 'Viticulture'");
ok(!empty($game), 'the game saved');
/* The shared sanitiser adds the scheme to a bare domain, which is the whole
 * point of reusing it rather than writing a second one. */
ok($game['manual_link'] === 'https://example.test/rules.pdf',
   'a bare domain gains https:// on the way in');

tg_page($adminId, 'edit_game.php', ['game' => $game['id']], [
    'mode' => 'save', 'name' => 'Viticulture', 'max_players' => 4, 'start_time' => '17:00',
    'length_minutes' => 90, 'weight' => 3, 'explain_rules' => 0,
    'manual_link' => 'https://example.test/v2.pdf',
]);
ok(db_val("SELECT manual_link FROM games WHERE id = " . (int)$game['id']) === 'https://example.test/v2.pdf',
   'editing replaces it');

/* Rejected at WRITE time as well as read time — defence at both ends, so a
 * bad value never even reaches the database. */
tg_page($adminId, 'edit_game.php', ['game' => $game['id']], [
    'mode' => 'save', 'name' => 'Viticulture', 'max_players' => 4, 'start_time' => '17:00',
    'length_minutes' => 90, 'weight' => 3, 'explain_rules' => 0,
    'manual_link' => 'javascript:alert(document.cookie)',
]);
ok(db_val("SELECT manual_link FROM games WHERE id = " . (int)$game['id']) === null,
   'a javascript: URL is never stored in the first place');

tg_page($adminId, 'edit_game.php', ['game' => $game['id']], [
    'mode' => 'save', 'name' => 'Viticulture', 'max_players' => 4, 'start_time' => '17:00',
    'length_minutes' => 90, 'weight' => 3, 'explain_rules' => 0, 'manual_link' => '',
]);
ok(db_val("SELECT manual_link FROM games WHERE id = " . (int)$game['id']) === null,
   'and clearing the field clears the column');

db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Ala',$adminId,'19:00',0,1)");
$pollId = (int)db()->lastInsertId();
tg_page($adminId, 'add_poll_game.php', ['poll' => $pollId], [
    'mode' => 'save', 'name' => 'Brass', 'length_minutes' => 90, 'weight' => 3,
    'max_players' => 4, 'required_players' => 2, 'manual_link' => 'https://example.test/brass.pdf',
]);
ok(db_val("SELECT manual_link FROM poll_games WHERE name = 'Brass'") === 'https://example.test/brass.pdf',
   'a poll candidate saves its own link');

section('the button renders in EVERY theme, game and poll alike');
/* Eight themes fork game_card.php and three fork poll_card.php. A feature that
 * only lands in light's copy is exactly the drift this project has shipped
 * twice before, so every theme is rendered rather than assumed. */
db_run("UPDATE games SET manual_link = 'https://example.test/rules.pdf' WHERE id = " . (int)$game['id']);
$themes = ['light', 'dark', 'classic', 'corkboard', 'elvish', 'space',
           'steampunk', 'imperial', 'schematic', 'schematic-compact'];
$missingGame = [];
$missingPoll = [];
foreach ($themes as $theme) {
    tg_set_opt('default_template', $theme);
    options_load();
    $html = tg_get(0, 'index.php', ['day' => 1]);
    if (strpos($html, 'example.test/rules.pdf') === false) $missingGame[] = $theme;
    if (strpos($html, 'example.test/brass.pdf') === false) $missingPoll[] = $theme;
}
ok(count($missingGame) === 0, 'the game button renders in every theme (' . implode(' ', $missingGame) . ')');
ok(count($missingPoll) === 0, 'and the candidate link too (' . implode(' ', $missingPoll) . ')');

section('the link opens safely and only once per item');
tg_set_opt('default_template', 'light');
options_load();
$page = tg_get(0, 'index.php', ['day' => 1]);
ok(substr_count($page, 'example.test/rules.pdf') === 1, 'the button is not duplicated');
/* An external, user-supplied URL: noopener stops the opened page reaching back
 * through window.opener, noreferrer keeps the event URL out of its logs. */
$anchor = substr($page, strpos($page, 'example.test/rules.pdf') - 220, 400);
ok(strpos($anchor, 'target="_blank"') !== false, 'it opens in a new tab, keeping the visitor on the event');
ok(strpos($anchor, 'rel="noopener noreferrer"') !== false,
   'with noopener and noreferrer, since the destination is user-supplied');

section('switched off, the buttons go but the data stays');
tg_set_opt('allow_manual_links', '0');
options_load();
$off = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($off, 'example.test/rules.pdf') === false, 'no game button');
ok(strpos($off, 'example.test/brass.pdf') === false, 'no candidate link');
ok(db_val("SELECT manual_link FROM games WHERE id = " . (int)$game['id']) === 'https://example.test/rules.pdf',
   'but the stored value is untouched, so the switch is reversible');
/* The field must go from the FORM too, not just the cards. add_game.php shows a
 * gate first (BGG or manual?), so the form itself only appears once that is
 * answered — fetching the bare URL gets the gate and would pass vacuously. */
$formOff = tg_page($adminId, 'add_game.php', ['table' => $tableId], ['go' => 'manual']);
ok(strpos($formOff, 'name="name"') !== false, 'fixture: this really is the form, not the gate');
ok(strpos($formOff, 'name="manual_link"') === false, 'and it stops offering the field');
tg_set_opt('allow_manual_links', '1');
options_load();
$formOn = tg_page($adminId, 'add_game.php', ['table' => $tableId], ['go' => 'manual']);
ok(strpos($formOn, 'name="manual_link"') !== false, 'which comes back when it is switched on');

section('the forms offer it for BGG games too, not just manual ones');
/* Unlike the custom link (which exists only because a non-BGG game has no page
 * to point at), the rules link is useful on ANY game: a BGG page tells you what
 * a game is, it does not hand you a rules PDF. */
$formSrc = file_get_contents(TG_APP_ROOT . '/templates/light/add_game_form.php');
$manualPos = strpos($formSrc, 'name="manual_link"');
$bggGuard  = strpos($formSrc, "!\$isBgg && opt_bool('allow_custom_game_links')");
ok($manualPos !== false, 'the field is on the add/edit form');
ok($bggGuard === false || $manualPos < $bggGuard,
   'and sits outside the non-BGG-only guard the custom link uses');
ok(strpos(file_get_contents(TG_APP_ROOT . '/templates/light/poll_candidate_form.php'),
   'name="manual_link"') !== false, 'and on the poll candidate form');

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['f_manual_link', 'f_manual_link_hint', 'game_manual_btn', 'game_manual_title',
          'opt_allow_manual_links', 'opt_allow_manual_links_note'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

tg_result();
