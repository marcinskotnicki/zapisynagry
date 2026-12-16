<?php
/* Who decides whether the notification emails go out.
 *
 * The old on/off switch became four modes. Two of them are the club deciding
 * for everyone ('always', 'never' — exactly what the switch did), and two hand
 * the choice to each person, differing only in how their box starts out.
 *
 * The part worth being careful about is what happens to rows written BEFORE any
 * of this existed, and to rows written while the club had decided for everyone:
 * neither must go quiet when a club later starts asking. */
require __DIR__ . '/harness.php';
tg_setup();
require_once TG_APP_ROOT . '/inc/notify.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_verified)
        VALUES ('nfmem@t.pl','x','NfMember',0,1)");
$nfMember = (int)db()->lastInsertId();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('NfEv',1,'nftok')");
$nfEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($nfEvent,1,'" . date('Y-m-d', time() + 30 * 86400) . "','10:00','22:00')");
$nfDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($nfEvent,$nfDay,1)");
$nfTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,length_minutes,start_time,brings_email,notify_owner)
        VALUES ($nfTable,$nfEvent,$nfDay,'NfGame',60,'12:00','nfowner@t.pl',1)");
$nfGame = (int)db()->lastInsertId();
// Two players: one who wants the mail, one who does not.
db_run("INSERT INTO players (game_id,name,email,notify) VALUES (?,?,?,1)", [$nfGame, 'NfYes', 'nfyes@t.pl']);
db_run("INSERT INTO players (game_id,name,email,notify) VALUES (?,?,?,0)", [$nfGame, 'NfNo', 'nfno@t.pl']);

section('the four modes, and what each means');
ok(notify_mode() === 'always', 'always is the default, so nothing changes for an existing club');
ok(notify_enabled() === true, 'and notifications are on');
tg_set_opt('notify_mode', 'never'); options_load();
ok(notify_enabled() === false, 'never switches them off entirely');
foreach (['user_yes' => true, 'user_no' => false] as $nfMode => $nfDefault) {
    tg_set_opt('notify_mode', $nfMode); options_load();
    ok(notify_enabled() === true, $nfMode . ': notifications are on');
    ok(notify_user_choice() === true, $nfMode . ': people get a say');
    ok(notify_default_on() === $nfDefault, $nfMode . ': the box starts ' . ($nfDefault ? 'ticked' : 'unticked'));
}
tg_set_opt('notify_mode', 'always'); options_load();
ok(notify_user_choice() === false, 'while always/never give nobody a say');

section('under always, a stored "no" is ignored');
/* The club has said everyone is written to. A flag left over from a spell of
 * letting people choose must not quietly silence somebody. */
$nfTo = notify_player_emails($nfGame);
sort($nfTo);
ok($nfTo === ['nfno@t.pl', 'nfyes@t.pl'], 'both players are written to');

section('under user_* the flag is the answer');
tg_set_opt('notify_mode', 'user_yes'); options_load();
ok(notify_player_emails($nfGame) === ['nfyes@t.pl'], 'only the one who asked for it');
tg_set_opt('notify_mode', 'user_no'); options_load();
ok(notify_player_emails($nfGame) === ['nfyes@t.pl'], 'the default only affects NEW forms, not stored answers');

section('the game owner has the same say');
$nfGameRow = db_one("SELECT * FROM games WHERE id = ?", [$nfGame]);
ok(in_array('nfowner@t.pl', notify_comment_recipients($nfGameRow, ''), true), 'a willing owner is told');
db_run("UPDATE games SET notify_owner = 0 WHERE id = ?", [$nfGame]);
$nfGameOff = db_one("SELECT * FROM games WHERE id = ?", [$nfGame]);
ok(!in_array('nfowner@t.pl', notify_comment_recipients($nfGameOff, ''), true),
   'and one who opted out is not');
/* But under 'always' they are told regardless. */
tg_set_opt('notify_mode', 'always'); options_load();
ok(in_array('nfowner@t.pl', notify_comment_recipients($nfGameOff, ''), true),
   'unless the club has decided for everyone');

section('rows written before any of this keep working');
/* DEFAULT 1 on every new column: a club updating mid-season must not find its
 * existing games and sign-ups silently muted. */
db_run("INSERT INTO players (game_id,name,email) VALUES (?,?,?)", [$nfGame, 'NfLegacy', 'nflegacy@t.pl']);
ok((int)db_val("SELECT notify FROM players WHERE name = 'NfLegacy'") === 1,
   'a row inserted without the column is opted IN');
tg_set_opt('notify_mode', 'user_no'); options_load();
ok(in_array('nflegacy@t.pl', notify_player_emails($nfGame), true),
   'so it still gets mail even under the strictest mode');

section('what is stored when the club has decided for everyone');
/* 1, not 0 — so a club that later starts asking finds everyone opted in rather
 * than everyone silently opted out. */
tg_set_opt('notify_mode', 'always'); options_load();
ok(notify_flag_from_post([]) === 1, 'always: an absent box stores a 1');
tg_set_opt('notify_mode', 'never'); options_load();
ok(notify_flag_from_post([]) === 1, 'never: the same');
tg_set_opt('notify_mode', 'user_no'); options_load();
ok(notify_flag_from_post([]) === 0, 'user_no: an unticked box stores a 0');
ok(notify_flag_from_post(['notify_me' => '1']) === 1, 'and a ticked one stores a 1');

section('the checkbox appears only where people have a say');
tg_set_opt('notify_mode', 'always'); options_load();
ok(strpos(tg_get(0, 'sign_up.php', ['game' => $nfGame]), 'name="notify_me"') === false,
   'no box when the club has decided');
tg_set_opt('notify_mode', 'user_yes'); options_load();
$nfForm = tg_get(0, 'sign_up.php', ['game' => $nfGame]);
ok(strpos($nfForm, 'name="notify_me"') !== false, 'a box when they have not');
ok(strpos($nfForm, 'checked') !== false, 'ticked, under user_yes');
tg_set_opt('notify_mode', 'user_no'); options_load();
ok(preg_match('/name="notify_me"[^>]*checked/', tg_get(0, 'sign_up.php', ['game' => $nfGame])) === 0,
   'and unticked under user_no');

section('a member\'s last answer is remembered');
/* Being asked the same question every single time is what makes a checkbox
 * annoying. Accounts only — a guest has nowhere to keep it. */
tg_set_opt('notify_mode', 'user_no'); options_load();
tg_page($nfMember, 'sign_up.php', ['game' => $nfGame],
        ['knows'=>0, 'game' => $nfGame, 'name' => 'NfMember', 'knows_rules' => 0,
         'email' => 'nfmem@t.pl', 'notify_me' => '1']);
ok((int)db_val("SELECT pref_notify FROM users WHERE id = ?", [$nfMember]) === 1,
   'the answer is stored on the account');
/* And comes back as the default next time, overriding the club's. */
ok(strpos(tg_get($nfMember, 'sign_up.php', ['game' => $nfGame]), 'checked') !== false,
   'so their next form starts from their own answer, not the club default');
/* A guest still gets the club default. */
ok(preg_match('/name="notify_me"[^>]*checked/', tg_get(0, 'sign_up.php', ['game' => $nfGame])) === 0,
   'while a guest gets the club default every time');

section('the setting is a value, not a checkbox');
/* It has four states; registering it as a toggle made it save as 1/0 and
 * quietly reset every club to "always" on the first save. */
$nfOpts = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
ok(preg_match('/\$OPTION_VALUES\s*=\s*\[[^\]]*notify_mode/s', $nfOpts) === 1,
   'it is registered among the values');
ok(preg_match('/\$OPTION_TOGGLES\s*=\s*\[[^\]]*notify_mode/s', $nfOpts) === 0,
   'and not among the toggles');
/* An unknown value falls back rather than switching a club off by accident. */
tg_set_opt('notify_mode', 'nonsense'); options_load();
ok(notify_mode() === 'always', 'an unrecognised mode falls back to always');
tg_set_opt('notify_mode', 'always'); options_load();

tg_result();
