<?php
/* The six admin-editable custom texts, now stored one row per language.
 *
 * The interesting parts are the fallback chain (so a half-translated site never
 * shows a blank gap) and the one-time upgrade move (so an admin who upgrades
 * doesn't open Options and think their text was deleted). */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Testcon',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");

section('one field per language, generated rather than hardcoded');
/* Languages are auto-discovered from languages/*.php, so the Options screen has
 * to follow that list — dropping in a de.php must not require editing this
 * screen. */
$langs = lang_available();
ok(count($langs) >= 2, 'the site has at least two languages (' . implode(',', $langs) . ')');
/* Eight since the club library added its two screens. A bare count is a blunt
 * assertion, but it is the one that notices a key being dropped by accident —
 * the per-key behaviour is covered by the loops below and in test_library. */
ok(count(custom_msg_keys()) === 8, 'there are eight custom messages');

$screen = tg_get($adminId, 'admin.php', ['tab' => 'options']);
$missing = [];
foreach (custom_msg_keys() as $k) {
    foreach ($langs as $lc) {
        if (strpos($screen, 'name="' . custom_msg_option($k, $lc) . '"') === false) {
            $missing[] = custom_msg_option($k, $lc);
        }
    }
}
ok(count($missing) === 0, 'every message has a field in every language (' . implode(' ', $missing) . ')');
ok(strpos($screen, 'name="msg_below_event"') === false,
   'and the old single-language field is gone, so there is one place to edit each message');

section('every rendered field is one the save handler accepts');
/* A field that renders but is silently discarded on save is the exact failure
 * this project has hit before, so the two lists are checked against each other
 * rather than trusted to stay in step. */
$optSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
ok(strpos($optSrc, 'custom_msg_keys()') !== false && strpos($optSrc, 'lang_available()') !== false,
   'the whitelist is built from the same two helpers the screen renders from');
ok(strpos($optSrc, "'msg_below_event'") === false,
   'and no longer accepts the bare legacy keys');

section('saving stores per language, and the site reads the right one');
tg_page($adminId, 'admin.php', ['tab' => 'options'], [
    'action' => 'save',
    'msg_below_event_pl' => 'Witamy na spotkaniu',
    'msg_below_event_en' => 'Welcome to the meetup',
]);
ok(db_val("SELECT value FROM options WHERE key='msg_below_event_pl'") === 'Witamy na spotkaniu',
   'the Polish text is stored under its own key');
ok(db_val("SELECT value FROM options WHERE key='msg_below_event_en'") === 'Welcome to the meetup',
   'and the English text under its own');

tg_set_opt('default_language', 'pl');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'Witamy na spotkaniu') !== false,
   'a Polish visitor sees the Polish banner');
tg_set_opt('default_language', 'en');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'Welcome to the meetup') !== false,
   'an English visitor sees the English one');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'Witamy na spotkaniu') === false,
   'and not both at once');

section('a half-translated message falls back instead of leaving a gap');
db_run("DELETE FROM options WHERE key='msg_below_event_en'");
tg_set_opt('default_language', 'pl');
/* Default language is Polish, visitor is reading English, no English text
 * exists — showing nothing would be worse than showing the Polish. */
$out = tg_eval('opt_set("default_language","pl"); options_load();'
    . '$_COOKIE["lang"]="en"; lang_load();'
    . 'echo "<<" . opt_msg("msg_below_event") . ">>";');
ok(preg_match('/<<(.*)>>/', $out, $m) && $m[1] === 'Witamy na spotkaniu',
   'it falls back to the site default language');

section('nothing configured anywhere yields an empty string, not a stray label');
foreach (array_merge([''], lang_available()) as $lc) {
    db_run("DELETE FROM options WHERE key LIKE 'msg_adding_poll%'");
}
options_load();
ok(opt_msg('msg_adding_poll') === '', 'an unset message is empty');
$pollPage = tg_get($adminId, 'add_poll.php', ['table' => 0]);
ok(strpos($pollPage, 'class="event-msg"') === false || strpos($pollPage, 'event-msg"></p>') === false,
   'and no empty banner element is rendered for it');

section('templates read messages through opt_msg, never opt');
/* A missed call site would silently keep showing one language to everyone. */
$stray = [];
foreach (glob(TG_APP_ROOT . '/templates/*/*.php') as $f) {
    $src = file_get_contents($f);
    foreach (custom_msg_keys() as $k) {
        if (strpos($src, "opt('" . $k . "')") !== false) $stray[] = basename($f) . ':' . $k;
    }
}
ok(count($stray) === 0, 'no template still calls opt() directly (' . implode(' ', $stray) . ')');

section('the pre-translation bare key is gone for good');
/* These were single-language rows (msg_voting) before translation existed.
 * Nothing reads them now, so a stale value must not be able to reappear on
 * the site through some forgotten fallback. */
db_run("DELETE FROM options WHERE key LIKE 'msg_voting%'");
opt_set('msg_voting', 'Stary tekst bez jezyka');
options_load();
ok(opt_msg('msg_voting') === '',
   'a bare legacy value is ignored entirely, not used as a last resort');
ok(strpos(file_get_contents(TG_APP_ROOT . '/database.sql'), "('msg_voting',") === false,
   'and fresh installs no longer seed the dead keys');
$updSrc = file_get_contents(TG_APP_ROOT . '/inc/update.php');
ok(strpos($updSrc, 'custom_msg_keys') === false,
   'the one-time upgrade move is gone from the updater too');

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (array_map(function ($k) { return 'opt_' . $k; }, custom_msg_keys()) as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

section('ready-made instruction texts');
/* Written for somebody who has not used a sign-up board before and may be new
 * to board games — so a club that does not want to write its own wording can
 * press one button and have something sensible in every box. */
foreach (lang_available() as $cmLang) {
    $cmTexts = default_texts($cmLang);
    ok(is_array($cmTexts) && count($cmTexts) > 0, "there are standard texts for '$cmLang'");
    /* Every message key covered, or a club pressing the button gets a
     * half-filled screen and no clue which ones it skipped. */
    $cmMissing = array_diff(custom_msg_keys(), array_keys($cmTexts));
    ok(count($cmMissing) === 0, "'$cmLang' covers every message key (" . implode(' ', $cmMissing) . ')');
    /* And nothing extra: a key here that is not a real message would silently
     * never be used. */
    $cmUnknown = array_diff(array_keys($cmTexts), custom_msg_keys());
    ok(count($cmUnknown) === 0, "'$cmLang' has no texts for keys that do not exist (" . implode(' ', $cmUnknown) . ')');
    foreach ($cmTexts as $cmKey => $cmText) {
        ok(is_string($cmText) && trim($cmText) !== '', "'$cmLang' $cmKey is not empty");
    }
}
ok(default_texts('de') === [], 'a language with no file simply has none');
/* The traversal case cannot be told apart behaviourally: the path gets '.php'
 * appended, so '../../etc/passwd' misses whether or not the whitelist is there,
 * and a behavioural assertion would pass with the guard removed. Checked in
 * source instead, because the guard is still worth keeping — this function
 * builds a filesystem path from its argument, and today's "only ever called
 * with lang_available() values" is not a property the next caller inherits. */
ok(default_texts('../../etc/passwd') === [], 'an unknown language code yields nothing');
ok(strpos(file_get_contents(TG_APP_ROOT . '/inc/options.php'),
          "in_array(\$lang, lang_available(), true)") !== false,
   'and the code is whitelisted against the discovered languages before building a path');

section('loading them fills only what is empty');
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('cmadm@t.pl','x','CmAdm',1)");
$cmAdmin = (int)db()->lastInsertId();
tg_set_opt('default_language', 'en');
options_load();

/* One box written by hand, to prove the button leaves it alone. That is the
 * whole safety property: the label says "load", not "reset", so pressing it
 * must never cost a club its own wording. */
opt_set('msg_voting_en', 'CmOurOwnWording');
options_load();
$cmFilled = load_default_texts();
ok($cmFilled > 0, 'empty fields get filled');
ok((string)opt('msg_voting_en') === 'CmOurOwnWording', 'a field written by hand is untouched');
ok(trim((string)opt('msg_below_event_en')) !== '', 'an empty one now has text');
/* Both languages in one press — a bilingual club should not have to think
 * about it. */
ok(trim((string)opt('msg_below_event_pl')) !== '', 'including the other language');

/* Idempotent: pressing twice, or after editing half of them, changes nothing
 * further. */
$cmSnapshot = [];
foreach (custom_msg_keys() as $cmK) {
    foreach (lang_available() as $cmL) $cmSnapshot[custom_msg_option($cmK, $cmL)] = (string)opt(custom_msg_option($cmK, $cmL));
}
ok(load_default_texts() === 0, 'a second load reports nothing to fill');
$cmChanged = [];
options_load();
foreach ($cmSnapshot as $cmK => $cmV) if ((string)opt($cmK) !== $cmV) $cmChanged[] = $cmK;
ok(count($cmChanged) === 0, 'and changes nothing (' . implode(' ', $cmChanged) . ')');

section('the button, and what it produces on the page');
ok(strpos(tg_get($cmAdmin, 'admin.php', ['tab' => 'options']), 'value="load_texts"') !== false,
   'the options screen offers the button');

/* End to end: press it through the real form, then look at the pages the texts
 * are meant for. */
foreach (custom_msg_keys() as $cmK) {
    foreach (lang_available() as $cmL) opt_set(custom_msg_option($cmK, $cmL), '');
}
options_load();
tg_page($cmAdmin, 'admin.php', ['tab' => 'options'], ['action' => 'load_texts']);
options_load();
$cmEnTexts = default_texts('en');
$cmFront = tg_get(0, 'index.php', []);
ok(strpos($cmFront, substr($cmEnTexts['msg_below_event'], 0, 40)) !== false,
   'the event page carries its standard note');
/* The gate needs a table on the CURRENT event. This suite adds its own event
 * without archiving the harness's, so current_event() still resolves to the
 * harness one — a table hung off $eventId would make add_game.php redirect,
 * and the assertion below would then fail for a reason unrelated to the text. */
$cmEventId = (int)db_val('SELECT id FROM events WHERE is_archived = 0 ORDER BY id ASC LIMIT 1');
$cmDayId = (int)db_val('SELECT id FROM event_days WHERE event_id = ? ORDER BY day_index LIMIT 1', [$cmEventId]);
db_run("INSERT INTO game_tables (event_id, day_id, table_number) VALUES ($cmEventId, $cmDayId, 99)");
$cmTableId = (int)db()->lastInsertId();
$cmGate = tg_get($cmAdmin, 'add_game.php', ['table' => $cmTableId]);
/* Checked against a slice of the FILE'S current text, not a hardcoded
 * sentence: pinning the exact wording here means every edit to
 * defaults/texts/en.php breaks this test for no reason (it already happened
 * once, when the wording changed from "a big online database" to "a large
 * online board game database"). Still verifies the real text landed on the
 * page, not merely that both happen to mention the same product name. */
ok(strpos($cmGate, substr($cmEnTexts['msg_adding_game'], 0, 40)) !== false,
   'and the add-a-game screen carries its standard note');
ok(strpos($cmEnTexts['msg_adding_game'], 'BoardGameGeek') !== false,
   'which explains what BoardGameGeek is');

/* The point of writing them per language rather than translating at render
 * time: a Polish site gets the Polish wording, not an English fallback. */
tg_set_opt('default_language', 'pl');
options_load();
$cmPlTexts = default_texts('pl');
ok(strpos(tg_get(0, 'index.php', []), substr($cmPlTexts['msg_below_event'], 0, 40)) !== false,
   'a Polish site shows the Polish text');
tg_set_opt('default_language', 'en');
options_load();

tg_result();
