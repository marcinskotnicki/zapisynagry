<?php
/* Data-protection consent (GDPR / RODO).
 *
 * One admin-written sentence, shown beside every form where a GUEST hands over
 * personal data. Three rules decide whether it appears at all, and each of them
 * is a way the feature could go wrong: empty wording must show nothing
 * anywhere, a signed-in visitor must never be asked, and a visitor who already
 * agreed to THIS wording should find the box already ticked.
 */
require __DIR__ . '/harness.php';
tg_setup();
require_once TG_APP_ROOT . '/inc/events.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('u@t.pl','x','User',0)");
$userId = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('E',1,'tokgdpr')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'" . date('Y-m-d') . "','10:00','23:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight,brings_email)
        VALUES ($tableId,$eventId,$dayId,'Gra',4,'16:00',120,0,3,'prop@t.pl')");
$gameId = (int)db()->lastInsertId();
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time,explain_rules,add_self)
        VALUES ($tableId,$eventId,$dayId,'Ala','18:00',0,0)");
$pollId = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
        VALUES ($pollId,'Kandydat',3,4,90,2)");
$candId = (int)db()->lastInsertId();

/* message.php only offers a form when there is somebody to send to, so the
 * game needs a player who actually left an address. */
db_run("INSERT INTO players (game_id,name,email) VALUES ($gameId,'Ola','ola@t.pl')");

tg_set_opt('antibot_delay_form', '0');
tg_set_opt('antibot_delay_click', '0');
tg_set_opt('allow_polls', '1');
tg_set_opt('allow_messaging', '1');
tg_set_opt('allow_guest_messaging', '1');
tg_set_opt('allow_unregistered_signup', '1');
options_load();

/** The guest-facing forms that collect personal data. */
$guestForms = [
    ['sign_up.php',  ['game' => $gameId],   'signing up for a game'],
    ['vote.php',     ['poll_game' => $candId], 'voting in a poll'],
    ['register.php', [],                    'registering an account'],
    ['message.php',  ['game' => $gameId], 'sending a message'],
    ['add_poll.php', ['table' => $tableId], 'proposing a poll'],
];

section('with no wording configured, nothing is asked anywhere');
/* A club that does not need this sees no change at all. */
tg_set_opt('mailing_gdpr_text', '');
options_load();
foreach ($guestForms as $f) {
    ok(strpos(tg_get(0, $f[0], $f[1]), 'gdpr_consent') === false, 'no checkbox when ' . $f[2]);
}
ok(consent_needed() === false, 'and nothing is required');
ok(consent_ok() === true, 'so a submission without one is accepted');

section('with wording configured, every guest form asks');
tg_set_opt('mailing_gdpr_text', 'Zgadzam sie na przetwarzanie danych.');
options_load();
foreach ($guestForms as $f) {
    $html = tg_get(0, $f[0], $f[1]);
    ok(strpos($html, 'name="gdpr_consent"') !== false, 'a checkbox appears when ' . $f[2]);
    ok(strpos($html, 'Zgadzam sie na przetwarzanie danych.') !== false,
       'showing the admin\'s own wording when ' . $f[2]);
}

section('a signed-in visitor is never asked');
/* They agreed when the account was made; asking again on every form is noise. */
foreach ($guestForms as $f) {
    if ($f[0] === 'register.php') continue;   // not reachable while signed in
    ok(strpos(tg_get($userId, $f[0], $f[1]), 'gdpr_consent') === false,
       'no checkbox for a logged-in user when ' . $f[2]);
}
ok(consent_needed() === false || !is_logged_in(), 'consent_needed() is false for an account');

section('the box is enforced on the server, not just in the browser');
/* `required` is a courtesy — a client can simply not send the field. */
$before = (int)db_val("SELECT COUNT(*) FROM players WHERE game_id = $gameId");
tg_page(0, 'sign_up.php', [], ['knows'=>0, 'game' => $gameId, 'name' => 'Bez zgody', 'choice' => 'signup']);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id = $gameId") === $before,
   'a sign-up with no consent field is refused');
tg_page(0, 'sign_up.php', [], ['knows'=>0, 'game' => $gameId, 'name' => 'Ze zgoda',
                               'choice' => 'signup', 'gdpr_consent' => '1']);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id = $gameId") === $before + 1,
   'and accepted once it is ticked');

section('consent is remembered, and tied to the wording it was given for');
$fp = consent_fingerprint();
ok($fp !== '', 'the wording has a fingerprint');
ok(consent_remembered() === false, 'a fresh visitor has agreed to nothing');

/* The cookie stores the fingerprint of the text agreed to. */
$_COOKIE['gdpr_ok'] = $fp;
ok(consent_remembered() === true, 'a matching cookie counts as agreed');
ok(strpos(consent_field(), 'checked') !== false, 'so the box renders pre-ticked');

/* THE point of fingerprinting: rewording the notice must ask everyone again
 * rather than carrying an old agreement over to new terms. */
tg_set_opt('mailing_gdpr_text', 'Zupelnie nowe warunki przetwarzania danych.');
options_load();
ok(consent_fingerprint() !== $fp, 'new wording has a different fingerprint');
ok(consent_remembered() === false, 'so the old agreement no longer counts');
ok(strpos(consent_field(), 'checked') === false, 'and the box is not pre-ticked');
unset($_COOKIE['gdpr_ok']);

section('a remembered visitor sees the box already ticked in real forms');
tg_set_opt('mailing_gdpr_text', 'Zgadzam sie na przetwarzanie danych.');
options_load();
$signed = tg_get(0, 'sign_up.php', ['game' => $gameId], null, ['gdpr_ok' => consent_fingerprint()]);
ok(preg_match('/name="gdpr_consent"[^>]*checked/', $signed) === 1, 'pre-ticked with the cookie');
$fresh = tg_get(0, 'sign_up.php', ['game' => $gameId]);
ok(preg_match('/name="gdpr_consent"[^>]*checked/', $fresh) === 0, 'and unticked without it');

section('pre-ticking is the admin\'s call');
/* Pre-ticking is convenient for regulars, but a strict reading of the rules
 * wants every consent to be a fresh affirmative act — so it is a setting, not
 * a decision baked into the code. */
$freshDb = new PDO('sqlite::memory:');
$freshDb->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($freshDb->query("SELECT value FROM options WHERE key='gdpr_prefill'")->fetchColumn() === '1',
   'it ships on, matching the convenient behaviour');

tg_set_opt('gdpr_prefill', '1');
options_load();
$returning = tg_get(0, 'sign_up.php', ['game' => $gameId], null, ['gdpr_ok' => consent_fingerprint()]);
ok(preg_match('/name="gdpr_consent"[^>]*checked/', $returning) === 1, 'on: a returning visitor is pre-ticked');

tg_set_opt('gdpr_prefill', '0');
options_load();
$returningStrict = tg_get(0, 'sign_up.php', ['game' => $gameId], null, ['gdpr_ok' => consent_fingerprint()]);
ok(preg_match('/name="gdpr_consent"[^>]*checked/', $returningStrict) === 0, 'off: they tick it themselves');
/* The box still APPEARS and is still required — only the tick is withheld. */
ok(strpos($returningStrict, 'name="gdpr_consent"') !== false, 'the box is still shown');
$playersBefore = (int)db_val("SELECT COUNT(*) FROM players WHERE game_id = $gameId");
tg_page(0, 'sign_up.php', [], ['knows'=>0, 'game' => $gameId, 'name' => 'Bez zgody 2', 'choice' => 'signup']);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id = $gameId") === $playersBefore,
   'and consent is still required');

/* Consent is still RECORDED while pre-fill is off, so switching the option
 * back on works immediately rather than only for people who return later. */
$_COOKIE['gdpr_ok'] = consent_fingerprint();
ok(consent_remembered() === true, 'the agreement is still remembered');
ok(strpos(consent_field(), 'checked') === false, 'it is only the tick that is withheld');
unset($_COOKIE['gdpr_ok']);
tg_set_opt('gdpr_prefill', '1');
options_load();

/* The setting belongs beside the wording it modifies. */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('gadm@t.pl','x','GAdm',1)");
$gAdmin = (int)db()->lastInsertId();
$optsPage = tg_get($gAdmin, 'admin.php', ['tab' => 'options']);
ok(strpos($optsPage, 'name="gdpr_prefill"') !== false, 'the toggle is on the Options screen');
ok(strpos($optsPage, 'name="gdpr_prefill"') > strpos($optsPage, 'name="mailing_gdpr_text"'),
   'directly below the wording it applies to');

section('the poll form\'s other buttons are not blocked by it');
/* The poll form has intermediate actions (add a candidate, remove one, cancel)
 * that share the form with the final submit. A required checkbox would stop
 * the browser submitting any of them, so they skip validation. */
$pollForm = file_get_contents(TG_APP_ROOT . '/templates/light/poll_main.php');
foreach (['addgame', 'cancel'] as $act) {
    ok(preg_match('/value="' . $act . '"[^>]*formnovalidate/', $pollForm) === 1,
       "the '$act' button skips HTML validation");
}
ok(preg_match('/value="finish"[^>]*formnovalidate/', $pollForm) === 0,
   'while the final submit still validates');

section('the consent text allows a little markup where it is shown');
/* It used to be escaped outright. A privacy notice that cannot link to the
 * privacy policy is a poor notice, so a SMALL allowlist is permitted now —
 * bold, italics, links, line breaks — and everything else is still escaped.
 * See rich_text_html(), and the section near the end of this file. */
tg_set_opt('mailing_gdpr_text', 'Zgoda <b>x</b>');
options_load();
ok(strpos(consent_field(), '<b>x</b>') !== false, 'allowed markup in the wording renders');
ok(strpos(consent_field(), '<script>') === false, 'while anything else stays escaped');
tg_set_opt('mailing_gdpr_text', 'Zgadzam sie na przetwarzanie danych.');
options_load();

section('the message key exists in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['gdpr_required', 'opt_gdpr_prefill', 'opt_gdpr_prefill_note'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

section('the consent wording may carry a little HTML');
/* A privacy notice that cannot link to the privacy policy is a poor notice, so
 * bold, italics and links are allowed. Everything else is escaped. */
ok(rich_text_html('plain') === 'plain', 'plain text passes through');
ok(rich_text_html('a <b>b</b> c') === 'a <b>b</b> c', 'bold survives');
ok(rich_text_html('a <i>b</i> c') === 'a <i>b</i> c', 'and italics');
ok(strpos(rich_text_html('<a href="https://example.org/x">t</a>'), 'href="https://example.org/x"') !== false,
   'an http link survives');
ok(strpos(rich_text_html('<a href="mailto:a@b.c">t</a>'), 'href="mailto:a@b.c"') !== false,
   'and a mailto one');
/* Opened in a new tab, so the target gets the usual protection — the href is
 * written by hand and points off-site by definition. */
ok(strpos(rich_text_html('<a href="https://example.org/x">t</a>'), 'rel="noopener noreferrer"') !== false,
   'links carry rel="noopener noreferrer"');
ok(strpos(rich_text_html("one\ntwo"), '<br>') !== false, 'newlines become line breaks');

section('and nothing else at all');
/* THE ORDER MATTERS: everything is escaped first and only an explicit
 * allowlist is put back. Trying it the other way — accept HTML, strip the bad
 * parts — means the set of bad parts has to be complete, and it never is. */
$gdX = rich_text_html('<script>alert(1)</script>');
ok(strpos($gdX, '<script>') === false, 'a script tag is escaped, not executed');
ok(strpos($gdX, '&lt;script&gt;') !== false, 'and shows as literal text');
ok(strpos(rich_text_html('<img src=x onerror=alert(1)>'), '<img') === false, 'an image tag does not survive');
ok(strpos(rich_text_html('<iframe src="//evil"></iframe>'), '<iframe') === false, 'nor an iframe');

/* A javascript: target is dropped rather than escaped: the link text stays,
 * the link does not. data: likewise. */
ok(strpos(rich_text_html('<a href="javascript:alert(1)">click</a>'), 'javascript:') === false,
   'a javascript: link is refused');
ok(strpos(rich_text_html('<a href="javascript:alert(1)">click</a>'), 'click') !== false,
   'while its text is kept');
/* Checked as "no live attribute", not "the string is absent": this input ends
 * up fully escaped, so the characters `data:` still appear on the page as
 * visible text — which is exactly right, and a substring test would have
 * called that a failure. */
ok(strpos(rich_text_html('<a href="data:text/html,<script>">x</a>'), 'href="data:') === false,
   'and a data: link never becomes a real href');
ok(strpos(rich_text_html('<a href="data:text/html,x">t</a>'), 'href="data:') === false,
   'including a simpler data: URL that the pattern would otherwise match');

/* Attributes are not permitted even on the allowed tags — an event handler on
 * a <b> is exactly as dangerous as one anywhere else. */
ok(strpos(rich_text_html('<b onmouseover="evil()">x</b>'), '<b onmouseover') === false,
   'an attribute on an allowed tag is not accepted');
ok(strpos(rich_text_html('<a href="https://x/" onclick="evil()">x</a>'), 'onclick') === false
   || strpos(rich_text_html('<a href="https://x/" onclick="evil()">x</a>'), '&lt;a') !== false,
   'nor on a link');

/* Balanced output: a rejected opening tag would otherwise leave its partner
 * behind as a stray closing tag. */
ok(strpos(rich_text_html('<a href="javascript:x">t</a>'), '</a>') === false,
   'a rejected link leaves no stray closing tag');
ok(strpos(rich_text_html('stray </b> close'), '</b>') === false, 'nor does an unmatched one');
ok(rich_text_html('<b>one</b> <b>two</b>') === '<b>one</b> <b>two</b>',
   'while properly paired tags are untouched');

/* Ordinary text containing angle brackets must not be mangled into markup. */
ok(rich_text_html('5 < 6 and 7 > 2') === '5 &lt; 6 and 7 &gt; 2', 'bare angle brackets stay literal');

section('it reaches both places the wording is shown');
tg_set_opt('mailing_gdpr_text', 'Agree. See our <b>GdBold</b> at <a href="https://example.org/p">GdLink</a>.');
tg_set_opt('mailing_list', '1');
tg_set_opt('allow_unregistered_signup', '1');
options_load();

$gdFront = tg_get(0, 'index.php', []);
ok(strpos($gdFront, '<b>GdBold</b>') !== false, 'the mailing box renders it');
ok(strpos($gdFront, 'href="https://example.org/p"') !== false, 'including the link');

/* consent_field() is built in PHP rather than in a template, so it is a
 * separate render path and worth checking on its own. */
$gdConsent = consent_field();
ok(strpos($gdConsent, '<b>GdBold</b>') !== false, 'and so does the signup consent box');
ok(strpos($gdConsent, 'href="https://example.org/p"') !== false, 'including its link');

/* The consent fingerprint hashes the RAW wording, so it still changes when the
 * markup changes — rewording must keep asking people again. */
$gdHash1 = consent_fingerprint();
tg_set_opt('mailing_gdpr_text', 'Agree. See our <b>GdBold</b> at <a href="https://example.org/OTHER">GdLink</a>.');
options_load();
ok(consent_fingerprint() !== $gdHash1, 'changing the wording still invalidates remembered consent');

tg_result();
