<?php
/* Smoke test: load EVERY page in the web root and assert none of them dies.
 *
 * WHY: a missing `require` only shows up when the page actually runs, and a
 * fatal part-way through a render still returns the markup echoed before it —
 * so a targeted test asserting on an early substring can pass against a page
 * that is broken. That is how a missing inc/captcha.php reached production.
 *
 * The harness's tg_guard() reports any PHP fatal in a child process as its own
 * failure, so simply visiting each page here is the assertion. Everything gets
 * loaded as a guest AND as an admin, since the two see very different markup
 * (and therefore call different helpers).
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO custom_pages (title, body) VALUES ('Regulamin', '<p>Tresc</p>')");
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Testcon',2,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','10:00','22:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,2,'2026-08-21','18:00','03:00')");
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight,brings_email)
        VALUES ($tableId,$eventId,$dayId,'Tzolkin',4,'16:00',120,0,3.5,'g@t.pl')");
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id,name,email) VALUES ($gameId,'Ola','ola@t.pl')");
$playerId = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Ala',$adminId,'18:00',0,1)");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($pollId,'Alfa',3,4,90,2)");
$candId = (int)db()->lastInsertId();

/* Query strings that make each page meaningful. A page not listed is loaded
 * bare; that still exercises its includes, which is the point. */
$pages = [
    'index.php'          => ['day' => 1],
    'add_game.php'       => ['table' => $tableId],
    'add_poll.php'       => ['table' => $tableId],
    'add_poll_game.php'  => ['poll' => $pollId],
    'sign_up.php'        => ['game' => $gameId],
    'edit_game.php'      => ['game' => $gameId],
    'delete_game.php'    => ['game' => $gameId],
    'bring_back.php'     => ['game' => $gameId],
    'delete_player.php'  => ['player' => $playerId],
    'edit_player.php'    => ['player' => $playerId],
    'edit_poll.php'      => ['poll' => $pollId],
    'delete_poll.php'    => ['poll' => $pollId],
    'end_poll.php'       => ['poll' => $pollId],
    'reopen_poll.php'    => ['game' => $gameId],
    'vote.php'           => ['candidate' => $candId],
    // A guest withdrawing a vote by its email; a GET only shows the form.
    'cancel_vote.php'    => ['poll_game' => $candId],
    'add_comment.php'    => ['game' => $gameId],
    // Admin-only and POST-only: a GET from anyone just redirects, which is
    // all this smoke pass checks. The behaviour is covered in test_comments.
    'delete_comment.php' => ['comment' => 1],
    // Redirects to the front page unless the club offers the players'
    // guide; the smoke pass only needs it to answer without fataling.
    'help.php'           => [],
    // Admin-only, POST-only, and answers JSON rather than a page: a GET
    // from the smoke pass just needs it to refuse cleanly.
    'upload_image.php'   => [],
    // POST-only; a GET just redirects, which is all this pass checks.
    'edit_comment.php'   => [],
    // Public calendar feed; answers text/calendar rather than a page.
    'ical.php'           => [],
    // POST-only; a GET is sent back to the front page.
    'site_poll_vote.php' => [],
    'message.php'        => ['game' => $gameId],
    'unsubscribe.php'    => ['token' => 'nope'],
    'admin.php'          => ['tab' => 'options'],
    'login.php'          => [],
    'register.php'       => [],
    'recover.php'        => [],
    'user.php'           => [],
    'prefs.php'          => [],
    'logout.php'         => [],
    'subscribe.php'      => [],
    // Redirects to login.php with Google sign-in unconfigured, which is the
    // default and the state this suite runs in.
    'google_auth.php'    => [],
    // Redirects to login.php with a bad token, which is the state here.
    'verify.php'         => ['token' => 'nope'],
    // JSON endpoint, not a page — listed so its includes are still exercised.
    'chat.php'           => ['action' => 'fetch'],
    'archive.php'        => [],
    // A custom page; the fixture below creates one so this is a real render.
    'page.php'           => ['id' => 1],
    'calendar.php'       => [],
    'move_item.php'      => ['game' => $gameId],
    // The club library: the public page, and a member's own shelf. Both bounce
    // to safety when the feature is off, which is itself worth exercising —
    // the redirect runs the same includes as the real render.
    'library.php'        => [],
    'my_library.php'     => [],
];

/* Turn the optional subsystems ON: their code paths only load (and only pull in
 * their own helpers) when enabled, so testing with everything off would miss
 * exactly the kind of missing include this suite exists to catch. */
foreach (['allow_polls' => '1', 'allow_discussions' => '1', 'allow_messaging' => '1',
          'allow_guest_messaging' => '1', 'mailing_list' => '1', 'use_captcha' => '1',
          'send_emails' => '1', 'show_venue_name' => '1', 'chat_enabled' => '1',
          'public_archives' => '1', 'club_library' => '1'] as $k => $v) {
    tg_set_opt($k, $v);
}
tg_set_opt('captcha_site_key', 'testsite');
tg_set_opt('captcha_secret_key', 'testsecret');
tg_set_opt('site_url', 'https://test.example');
tg_set_opt('mailing_gdpr_text', 'Zgoda testowa.');

/* Every page in the root must be covered, so a newly added one can't be
 * forgotten — that omission is the whole failure mode here. */
section('every page in the web root is covered by this test');
$onDisk = [];
foreach (glob(TG_APP_ROOT . '/*.php') as $f) {
    $b = basename($f);
    // install.php self-deletes and would rewrite config; config.php is the
    // harness's own generated config, not a page.
    if ($b === 'install.php' || $b === 'config.php') continue;
    $onDisk[] = $b;
}
$missing = array_diff($onDisk, array_keys($pages));
ok(count($missing) === 0, 'no page is left untested (' . implode(' ', $missing) . ')');

section('every page loads as a guest without dying');
foreach ($pages as $script => $get) {
    tg_get(0, $script, $get);          // tg_guard() fails the run on any fatal
    ok(true, "guest: $script");
}

section('every page loads as an admin without dying');
foreach ($pages as $script => $get) {
    tg_get($adminId, $script, $get);
    ok(true, "admin: $script");
}

section('captcha-enabled forms still render');
/* The bug that prompted this suite was a captcha helper called from a template
 * whose controller never included inc/captcha.php, so check the pages that draw
 * one specifically — with captcha genuinely switched on, as above. */
foreach (['index.php' => ['day' => 1], 'add_game.php' => ['table' => $tableId],
          'sign_up.php' => ['game' => $gameId], 'register.php' => []] as $script => $get) {
    $out = tg_get(0, $script, $get);
    ok(strpos($out, 'Fatal') === false, "captcha on: $script renders");
}

section('and the mailing box specifically');
$home = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($home, 'id="mailing"') !== false, 'the signup box is present');
ok(strpos($home, '</form>') !== false, 'and its form is CLOSED — i.e. the template reached its end');
ok(strpos($home, 'Zgoda testowa.') !== false, 'the consent text rendered');
/* The tell-tale of the original bug: everything up to the captcha block
 * appeared, then nothing. Assert on markup that comes AFTER it. */
ok(strpos($home, '<footer') !== false || strpos($home, '</body>') !== false,
   'and the page continued past the box to the footer');

section('every admin tab renders');
/* Keyed by filename above, so the tabs need their own loop. A tab controller
 * that fatals should be caught here rather than by whoever opens it. The chat
 * tab exists only while the chat is enabled, which the options above ensure. */
foreach (['options', 'new_event', 'thumbnails', 'texts', 'users', 'mailing',
          'logs', 'archive', 'update', 'chat'] as $adminTab) {
    $html = tg_get($adminId, 'admin.php', ['tab' => $adminTab]);
    ok(strpos($html, '</html>') !== false && strpos($html, 'Fatal error') === false,
       "admin tab '$adminTab' renders");
}

tg_result();
