<?php
/* Putting the club's events into people's calendars.
 *
 * The iCalendar format is strict in ways that fail QUIETLY: a file with bare
 * newlines, an unescaped comma, or a line folded through the middle of a Polish
 * letter will often import as nothing at all, with no error anybody sees. So
 * this checks the file's structure properly rather than looking for a few
 * strings in it. */
require __DIR__ . '/harness.php';
tg_setup();
require_once TG_APP_ROOT . '/inc/calendar.php';

tg_set_opt('timezone', 'Europe/Warsaw');
tg_set_opt('site_url', 'https://klub.example');
options_load();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Spotkanie, sobota; część 1',2,'caltok')");
$caEvent = (int)db()->lastInsertId();
// Day 1 an ordinary afternoon, day 2 an evening running past midnight.
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($caEvent,1,'2026-07-04','14:00','20:00')");
$caDay1 = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($caEvent,2,'2026-07-05','18:00','02:00')");
$caDay2 = (int)db()->lastInsertId();
$caEv = db_one("SELECT * FROM events WHERE id = ?", [$caEvent]);

section('times are converted from the club\'s clock to UTC');
/* Warsaw is UTC+2 in July, so 14:00 local is 12:00Z. Floating local times
 * would land at the wrong hour for anyone in another timezone. */
$caSpan = calendar_day_span(['day_date' => '2026-07-04', 'start_time' => '14:00', 'end_time' => '20:00']);
ok($caSpan[0]->format('Ymd\THis\Z') === '20260704T120000Z', 'the start becomes UTC');
ok($caSpan[1]->format('Ymd\THis\Z') === '20260704T180000Z', 'and so does the end');
/* Winter time too, since a DST bug hides for half the year. */
$caWinter = calendar_day_span(['day_date' => '2026-12-05', 'start_time' => '14:00', 'end_time' => '20:00']);
ok($caWinter[0]->format('His') === '130000', 'in winter the offset is one hour, not two');

section('an evening past midnight ends on the next day');
$caNight = calendar_day_span(['day_date' => '2026-07-05', 'start_time' => '18:00', 'end_time' => '02:00']);
ok($caNight[1] > $caNight[0], 'the end is after the start, not before it');
ok($caNight[1]->format('Ymd') === '20260706', 'and falls on the following date');

section('the .ics file is well-formed');
$caIcs = calendar_ics([$caEv]);
ok(strpos($caIcs, "BEGIN:VCALENDAR\r\n") === 0, 'it starts as a calendar');
ok(substr($caIcs, -15) === "END:VCALENDAR\r\n", 'and ends as one');
/* CRLF throughout — bare newlines are the commonest reason an .ics imports as
 * nothing. Every newline must be part of a CRLF pair. */
ok(substr_count($caIcs, "\n") === substr_count($caIcs, "\r\n"), 'every line ends in CRLF');
ok(substr_count($caIcs, 'BEGIN:VEVENT') === 2, 'one entry per day');
ok(substr_count($caIcs, 'BEGIN:VEVENT') === substr_count($caIcs, 'END:VEVENT'), 'every entry is closed');

section('text is escaped so it does not split the field');
/* Commas and semicolons are separators in iCalendar; the event name above has
 * both, and unescaped they would cut the title in pieces. */
ok(strpos($caIcs, 'SUMMARY:Spotkanie\\, sobota\\; część 1') !== false,
   'commas and semicolons in the name are escaped');
ok(ical_escape("a\\b") === 'a\\\\b', 'a backslash is escaped first, so it is not doubled later');
ok(ical_escape("line one\nline two") === 'line one\\nline two', 'and a newline becomes \\n');

section('long lines are folded on byte boundaries, never inside a letter');
/* The limit is 75 OCTETS, and Polish letters are two bytes each. Folding by
 * character count overruns it; folding through a letter corrupts it. */
$caLong = ical_fold('SUMMARY:' . str_repeat('żółć ', 40));
$caLongest = max(array_map('strlen', explode("\r\n", $caLong)));
ok($caLongest <= 75, 'no folded line is over 75 bytes (longest: ' . $caLongest . ')');
ok(substr_count($caLong, "\r\n ") > 0, 'and the text really was long enough to need folding');
ok(mb_check_encoding(str_replace("\r\n ", '', $caLong), 'UTF-8'), 'unfolding gives back valid UTF-8');
ok(str_replace("\r\n ", '', $caLong) === 'SUMMARY:' . str_repeat('żółć ', 40),
   'and exactly the original text');

section('each entry keeps the same identity between reads');
/* A subscribed calendar re-reads the feed. With a stable UID it UPDATES the
 * entry; without one it would add a duplicate every refresh. */
ok(strpos($caIcs, 'UID:event-' . $caEvent . '-day-' . $caDay1 . '@') !== false, 'day one has a stable id');
ok(calendar_ics([$caEv]) !== '' && preg_match_all('/^UID:(.+)$/m', $caIcs, $caU1)
   && preg_match_all('/^UID:(.+)$/m', calendar_ics([$caEv]), $caU2) && $caU1[1] === $caU2[1],
   'and it is the same on every read');

section('the Google link');
$caGoogle = calendar_google_link($caEv);
ok(strpos($caGoogle, 'https://calendar.google.com/calendar/render?') === 0, 'it points at Google');
ok(strpos($caGoogle, 'action=TEMPLATE') !== false, 'as an add-this-event link');
/* One range for a multi-day event: first day's opening to last day's close. */
ok(strpos($caGoogle, 'dates=20260704T120000Z%2F20260706T000000Z') !== false,
   'spanning the first opening to the last close');
$caSub = calendar_google_subscribe_link();
ok(strpos($caSub, 'cid=' . rawurlencode('webcal://klub.example/ical.php')) !== false,
   'the subscribe link hands Google the feed as webcal://');

section('the feed only offers what the site itself shows');
db_run("INSERT INTO events (name,num_days,access_token,is_archived) VALUES ('CaArchived',1,'catok2',1)");
db_run("INSERT INTO events (name,num_days,access_token,is_deleted) VALUES ('CaDeleted',1,'catok3',1)");
$caNames = array_column(calendar_public_events(), 'name');
ok(in_array('Spotkanie, sobota; część 1', $caNames, true), 'an active event is offered');
ok(!in_array('CaDeleted', $caNames, true), 'a deleted one never is');
tg_set_opt('public_archives', '0'); options_load();
ok(!in_array('CaArchived', array_column(calendar_public_events(), 'name'), true),
   'an archived one is not, while the archive is private');
tg_set_opt('public_archives', '1'); options_load();
ok(in_array('CaArchived', array_column(calendar_public_events(), 'name'), true),
   'but is once the club makes its archive public');

section('the endpoint');
$caFeed = tg_get(0, 'ical.php', []);
ok(strpos($caFeed, 'BEGIN:VCALENDAR') !== false, 'the feed answers without a login');
$caOne = tg_get(0, 'ical.php', ['event' => $caEvent]);
ok(substr_count($caOne, 'BEGIN:VEVENT') === 2, 'one event\'s file holds just its days');
$caDeletedId = (int)db_val("SELECT id FROM events WHERE name = 'CaDeleted'");
ok(strpos(tg_get(0, 'ical.php', ['event' => $caDeletedId]), 'BEGIN:VCALENDAR') === false,
   'a deleted event cannot be fetched by id');

section('the footer links, and switching them off');
$caPage = tg_get(0, 'index.php', ['event' => $caEvent]);
ok(strpos($caPage, 'footer-calendar') !== false, 'the links are in the footer');
ok(strpos($caPage, 'ical.php?event=' . $caEvent) !== false, 'pointing at the event on screen');
/* On the event-list landing page there is no single event to add. */
tg_set_opt('home_event_list', '1'); options_load();
$caList = tg_get(0, 'index.php', []);
ok(strpos($caList, 'ical.php?event=') === false, 'the list page offers no single-event link');
ok(strpos($caList, 'calendar/r?cid=') !== false, 'but still offers the whole feed');
tg_set_opt('home_event_list', '0'); options_load();
/* Off means the FEED goes too, not merely the links. */
tg_set_opt('calendar_export', '0'); options_load();
ok(strpos(tg_get(0, 'index.php', ['event' => $caEvent]), 'footer-calendar') === false, 'the links disappear');
ok(strpos(tg_get(0, 'ical.php', []), 'BEGIN:VCALENDAR') === false, 'and so does the feed');
tg_set_opt('calendar_export', '1'); options_load();

section('per-game buttons: off by default');
/* Unlike the single footer line, these put two more buttons on every card, so
 * a club has to ask for them. */
$caGame = (function () use ($caEvent, $caDay1) {
    $t = (int)db_val("SELECT id FROM game_tables WHERE day_id = ?", [$caDay1]);
    if (!$t) { db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES (?,?,1)", [$caEvent, $caDay1]); $t = (int)db()->lastInsertId(); }
    db_run("INSERT INTO games (table_id,event_id,day_id,name,length_minutes,start_time) VALUES (?,?,?,'CaBrass',180,'15:00')",
           [$t, $caEvent, $caDay1]);
    return (int)db()->lastInsertId();
})();
ok(calendar_game_enabled() === false, 'the option starts off');
ok(strpos(tg_get(0, 'index.php', ['event' => $caEvent]), 'game-cal') === false, 'no buttons on the cards');
ok(strpos(tg_get(0, 'ical.php', ['game' => $caGame]), 'BEGIN:VCALENDAR') === false,
   'and the download address answers nothing');

section('switched on, every card gets them');
tg_set_opt('calendar_game_export', '1'); options_load();
$caBoard = tg_get(0, 'index.php', ['event' => $caEvent]);
$caGames = (int)db_val("SELECT COUNT(*) FROM games WHERE event_id = ? AND day_id = ? AND is_archived = 0", [$caEvent, $caDay1]);
ok(substr_count($caBoard, 'ical.php?game=') === $caGames, 'one .ics link per game on the board');
ok(strpos($caBoard, 'ical.php?game=' . $caGame) !== false, 'including this one');

section('a game\'s own time, converted properly');
$caG = db_one("SELECT * FROM games WHERE id = ?", [$caGame]);
$caGS = calendar_game_span($caG);
ok($caGS[0]->format('Ymd\THis\Z') === '20260704T130000Z', '15:00 in Warsaw in July is 13:00Z');
ok($caGS[1]->format('Ymd\THis\Z') === '20260704T160000Z', 'and runs for its three hours');
/* After midnight: earlier than the day opens means the next date. */
$caLate = calendar_game_span(['day_id' => $caDay2, 'start_time' => '00:30', 'length_minutes' => 60]);
ok($caLate[0]->format('Ymd') === '20260705', '00:30 on an evening opening at 18:00 is the next date');
/* No recorded length still gets a duration. */
$caNoLen = calendar_game_span(['day_id' => $caDay1, 'start_time' => '15:00', 'length_minutes' => 0]);
ok($caNoLen[1] > $caNoLen[0], 'a game with no length still lasts an hour');

section('the single-game file');
$caGIcs = tg_get(0, 'ical.php', ['game' => $caGame]);
ok(strpos($caGIcs, 'SUMMARY:CaBrass') !== false, 'titled with the game');
ok(strpos($caGIcs, 'UID:game-' . $caGame . '@') !== false, 'with a stable per-game id');
ok(substr_count($caGIcs, "\n") === substr_count($caGIcs, "\r\n"), 'and CRLF throughout');

section('the two options are independent');
/* A club may want the footer links and not the card buttons, or the reverse. */
tg_set_opt('calendar_export', '0'); options_load();
ok(strpos(tg_get(0, 'ical.php', ['game' => $caGame]), 'BEGIN:VCALENDAR') !== false,
   'a game still downloads with the event links off');
ok(strpos(tg_get(0, 'ical.php', []), 'BEGIN:VCALENDAR') === false, 'while the feed stays off');
tg_set_opt('calendar_export', '1'); options_load();

section('only games the site itself shows');
db_run("UPDATE games SET is_archived = 1 WHERE id = ?", [$caGame]);
ok(strpos(tg_get(0, 'ical.php', ['game' => $caGame]), 'BEGIN:VCALENDAR') === false,
   'a removed game cannot be downloaded');
db_run("UPDATE games SET is_archived = 0 WHERE id = ?", [$caGame]);

section('the icons sit with the edit/delete controls, for everyone');
/* Moved there from beside the rules link, where as full buttons they drew more
 * attention than a convenience deserves. They go wherever each theme keeps its
 * edit/delete controls — but OUTSIDE the owner-only condition, since anybody
 * may want a game in their own calendar. Checked on the source: the call must
 * come after that block closes, never inside it. */
foreach (glob(TG_APP_ROOT . '/templates/*/game_card.php') as $caTpl) {
    $caT   = basename(dirname($caTpl));
    $caSrc = file_get_contents($caTpl);
    ok(strpos($caSrc, 'game_calendar_html($g)') !== false, $caT . ' renders the calendar icons');
    /* Where they are OUTPUT. Most themes call the helper in place; light
     * computes it earlier (its column has to know whether to exist at all) and
     * prints the result later — so its output is <?= $calIcons ?>. */
    $caCall = strpos($caSrc, '<?= $calIcons ?>');
    if ($caCall === false) $caCall = strpos($caSrc, '<?= game_calendar_html($g) ?>');
    $caEdit = strpos($caSrc, 'edit_game.php?game');
    ok($caCall !== false && $caCall > $caEdit, $caT . ' puts them after the edit controls');
    /* The owner block's endif must come BETWEEN the edit link and the call —
     * otherwise the icons are inside it and only owners see them. */
    ok($caCall !== false && strpos(substr($caSrc, $caEdit, $caCall - $caEdit), 'endif') !== false,
       $caT . ' keeps them outside the owner-only block');
}

section('and a visitor who cannot edit still sees them');
/* The real test of "outside the owner block": a guest, who has no edit
 * controls at all, gets the icons. */
/* A game added by a MEMBER: a guest-added game offers its edit controls to
 * every guest (editing then goes through the email challenge), so it would not
 * show that the icons appear where the controls do not. */
db_run("INSERT INTO users (email,password_hash,display_name,is_verified) VALUES ('caown@t.pl','x','CaOwner',1)");
db_run("UPDATE games SET added_by_user_id = ? WHERE id = ?", [(int)db()->lastInsertId(), $caGame]);
$caGuest = tg_get(0, 'index.php', ['event' => $caEvent]);
ok(strpos($caGuest, 'delete_game.php?game=' . $caGame) === false, 'fixture: a guest has no edit controls');
ok(strpos($caGuest, 'game-cal-icons') !== false, 'but does have the calendar icons');

section('small icons, not labelled buttons');
$caHtml = game_calendar_html($caG);
ok(strpos($caHtml, '<svg') !== false, 'the Google one is the calendar glyph');
ok(strpos($caHtml, '>.ics</a>') !== false, 'the other is a .ics badge');
ok(strpos($caHtml, 'btn') === false, 'neither is a full button any more');
/* An icon on its own says nothing to a screen reader or on hover. */
ok(substr_count($caHtml, 'aria-label=') === 2 && substr_count($caHtml, 'title=') === 2,
   'both are labelled for screen readers and on hover');

section('the icons are visible on every card surface');
/* They INHERIT their colour, so they read on dark cards and light ones — but
 * that only works if the thing around them has the right colour. The schematic
 * header sat on cream paper without setting one, and the icons took the pale
 * board colour and vanished. */
foreach (['schematic', 'schematic-compact'] as $caT) {
    ok(preg_match('/\.tpl-' . preg_quote($caT, '/') . ' \.sc-head \{[^}]*color:\s*var\(--ink\)/s',
                  file_get_contents(TG_APP_ROOT . '/templates/' . $caT . '/css/style.css')) === 1,
       $caT . ' gives its card header the card\'s own ink colour');
}

tg_set_opt('calendar_game_export', '0'); options_load();

section('calendar emails: off by default');
/* One more email per sign-up is a real change to how much mail a club sends,
 * so it has to be asked for. */
ok(calendar_email_enabled() === false, 'the option starts off');
ok(calendar_email_block($caGame) === '', 'and adds nothing to any email');
ok(calendar_email_should_send('p@t.pl', $caGame, 1) === false, 'nor sends one');

section('switched on, the links are there and absolute');
tg_set_opt('calendar_email', '1'); options_load();
$caBlock = calendar_email_block($caGame);
ok(strpos($caBlock, 'https://calendar.google.com/calendar/render?') !== false, 'the Google link');
/* ABSOLUTE: a link in an email is opened from an inbox, not the site. */
ok(strpos($caBlock, 'https://klub.example/ical.php?game=' . $caGame) !== false,
   'and the .ics link, as a full address');
ok(strpos($caBlock, "\n\n") === 0, 'starting on its own paragraph, so it appends to any body');

section('without a known site address, only the link that still works');
/* A relative .ics link would go nowhere from an inbox; Google's is its own. */
tg_set_opt('site_url', ''); options_load();
$caNoBase = calendar_email_block($caGame);
if (site_base_url() === '') {
    ok(strpos($caNoBase, 'ical.php') === false, 'the .ics link is left out');
    ok(strpos($caNoBase, 'calendar.google.com') !== false, 'the Google one stays');
} else {
    ok(true, 'the harness derives an address from the request, so there is always one');
}
tg_set_opt('site_url', 'https://klub.example'); options_load();

section('who gets one, and who does not');
ok(calendar_email_should_send('p@t.pl', $caGame, 1) === true, 'someone with an address does');
ok(calendar_email_should_send('', $caGame, 1) === false, 'someone without one cannot');
/* The site sending no mail at all overrides this, like every other email. */
tg_set_opt('notify_mode', 'never'); options_load();
ok(calendar_email_should_send('p@t.pl', $caGame, 1) === false, 'nothing while the site sends no mail');
/* Someone who unticked "email me about this" did not ask for this one either. */
tg_set_opt('notify_mode', 'user_yes'); options_load();
ok(calendar_email_should_send('p@t.pl', $caGame, 0) === false, 'nor to someone who opted out');
ok(calendar_email_should_send('p@t.pl', $caGame, 1) === true, 'while someone who opted in gets it');
tg_set_opt('notify_mode', 'always'); options_load();

section('only at the moments somebody is definitely playing');
/* A reserve is not playing yet — "add this to your calendar" would say they
 * were. They get the links instead if and when they are promoted. */
$caSignSrc = file_get_contents(TG_APP_ROOT . '/sign_up.php');
ok(preg_match('/if \(!\$isReserve\)\s*\{[^}]*calendar_email_send/s', $caSignSrc) === 1,
   'a sign-up sends them only for a confirmed seat');
ok(strpos(file_get_contents(TG_APP_ROOT . '/add_game.php'), 'calendar_email_send($form[\'brings_email\']') !== false,
   'adding a game sends them to whoever brings it');
ok(strpos(file_get_contents(TG_APP_ROOT . '/delete_player.php'), "notify_promoted(\$pe, \$game['name'], (int)\$game['id'])") !== false,
   'a reserve promoted to a seat gets them in that email');
ok(strpos(file_get_contents(TG_APP_ROOT . '/inc/polls.php'), '$whenText, $gameId)') !== false,
   'and so does everyone told a poll resolved');

section('the emailed .ics link works without the card buttons');
/* A club may email the links but keep the cards uncluttered. The download
 * address has to answer then, or the link it emailed leads nowhere. */
tg_set_opt('calendar_game_export', '0'); options_load();
ok(strpos(tg_get(0, 'ical.php', ['game' => $caGame]), 'BEGIN:VCALENDAR') !== false,
   'the download still works with only the emails on');
tg_set_opt('calendar_email', '0'); options_load();
ok(strpos(tg_get(0, 'ical.php', ['game' => $caGame]), 'BEGIN:VCALENDAR') === false,
   'and closes once neither option is on');

section('Google: one block for a run of days, one link per day across a gap');
/* Google's link describes ONE time range. Spanning an event whose days have a
 * gap — a league night on the 3rd and the 17th — put a two-week block in
 * somebody's calendar. So a run of consecutive days stays one entry, and a gap
 * splits it into one link per day. */
$caRun = function ($dates) {
    return calendar_days_consecutive(array_map(function ($d) { return ['day_date' => $d]; }, $dates));
};
ok($caRun(['2026-10-03']) === true, 'a single day is one block');
ok($caRun(['2026-10-02', '2026-10-03', '2026-10-04']) === true, 'a Friday-to-Sunday convention is one block');
ok($caRun(['2026-10-03', '2026-10-17']) === false, 'two Saturdays a fortnight apart are not');
/* The traps: a day that a clock change makes 23 or 25 hours long, and a month
 * boundary. Adding a fixed number of seconds gets the first wrong twice a year. */
ok($caRun(['2026-10-24', '2026-10-25', '2026-10-26']) === true, 'across the October clock change');
ok($caRun(['2026-03-28', '2026-03-29', '2026-03-30']) === true, 'across the March clock change');
ok($caRun(['2026-10-31', '2026-11-01']) === true, 'across the end of a month');

section('the links themselves');
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('CaLeague',2,'caleague')");
$caLg = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,1,'2026-10-03','16:00','22:00')", [$caLg]);
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,2,'2026-10-17','16:00','22:00')", [$caLg]);
$caLgLinks = calendar_google_links(db_one("SELECT * FROM events WHERE id = ?", [$caLg]));
ok(count($caLgLinks) === 2, 'the gapped event gets one link per day');
ok(strpos($caLgLinks[0]['url'], 'dates=20261003T140000Z%2F20261003T200000Z') !== false,
   'the first covers only the 3rd');
ok(strpos($caLgLinks[1]['url'], 'dates=20261017T140000Z%2F20261017T200000Z') !== false,
   'the second only the 17th — nothing spans the fortnight');
ok($caLgLinks[0]['label'] !== '' && $caLgLinks[0]['label'] !== $caLgLinks[1]['label'],
   'each is labelled with its own date');
/* The original multi-day event at the top of this file runs on consecutive
 * days, so it keeps the single block it always had. */
$caWhole = calendar_google_links($caEv);
ok(count($caWhole) === 1 && $caWhole[0]['label'] === '', 'a run of days keeps its single link');

section('the footer shows whichever applies');
tg_set_opt('calendar_export', '1'); options_load();
$caLgPage = tg_get(0, 'index.php', ['event' => $caLg]);
ok(strpos($caLgPage, 'footer-calendar-days') !== false, 'the gapped event lists its days');
ok(substr_count($caLgPage, 'calendar.google.com/calendar/render?') === 2, 'with a link for each');
ok(strpos(tg_get(0, 'index.php', ['event' => $caEvent]), 'footer-calendar-days') === false,
   'while a run of days shows the single link');
/* The .ics was always per day, gap or no gap — unchanged. */
ok(substr_count(calendar_ics([db_one("SELECT * FROM events WHERE id = ?", [$caLg])]), 'BEGIN:VEVENT') === 2,
   'and the .ics has one entry per day, as before');

tg_result();
