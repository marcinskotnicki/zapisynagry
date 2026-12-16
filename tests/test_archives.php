<?php
/* Public archives: a browsable list of every event, event-switcher tabs on the
 * front page, manual (and optional time-based) archiving, and pagination on
 * the public list plus the two admin lists.
 *
 * The genuinely risky part is item 3: with the feature ON, creating an event no
 * longer archives the previous one, so the app can hold SEVERAL live events at
 * once — something it never did before. Most of this suite is about that not
 * breaking anything.
 */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();

/** Create an event with the given day dates. */
function mk_event($name, array $dates, $archived = 0) {
    db_run('INSERT INTO events (name,num_days,access_token,is_archived) VALUES (?,?,?,?)',
           [$name, count($dates), bin2hex(random_bytes(8)), $archived]);
    $id = (int)db()->lastInsertId();
    foreach ($dates as $i => $d) {
        db_run('INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,?,?,?,?)',
               [$id, $i + 1, $d, '10:00', '22:00']);
    }
    return $id;
}
function d($offset) { return date('Y-m-d', strtotime($offset . ' day')); }

section('defaults: off, so nothing changes on upgrade');
$fresh = new PDO('sqlite::memory:');
$fresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$def = [];
foreach ($fresh->query("SELECT key, value FROM options WHERE key IN
        ('public_archives','archive_per_page','admin_per_page','auto_archive_days')") as $r) {
    $def[$r['key']] = $r['value'];
}
/* Off by default matters more here than for most flags: switching it on
 * changes how EVENT CREATION behaves, which an admin should opt into. */
ok(($def['public_archives'] ?? null) === '0', 'public archives ship OFF');
ok(($def['archive_per_page'] ?? null) === '20', '20 events per public page');
ok(($def['admin_per_page'] ?? null) === '50', '50 rows per admin page');
ok(($def['auto_archive_days'] ?? null) === '0', 'and auto-archiving disabled');

section('switched off, the feature is absent — page included');
tg_set_opt('public_archives', '0');
options_load();
mk_event('Solo', [d('+1')]);
$offHome = tg_get(0, 'index.php', []);
ok(strpos($offHome, 'archive.php') === false, 'no Archive link in the nav');
ok(strpos($offHome, 'event-tabs') === false, 'no event switcher on the home page');
/* The page must actually close, not merely lose its button. */
ok(trim(tg_get(0, 'archive.php', [])) === '', 'archive.php redirects away');

section('switched on: the page, the nav link, and the listing order');
tg_set_opt('public_archives', '1');
options_load();
db_run('DELETE FROM events');
db_run('DELETE FROM event_days');
$past   = mk_event('Stary',   [d('-30')], 1);
$recent = mk_event('Wczoraj', [d('-1')]);
$soon   = mk_event('Wkrotce', [d('+7'), d('+8')]);
$far    = mk_event('Pozniej', [d('+30')]);

$list = tg_get(0, 'archive.php', []);
ok(strpos($list, 'archive.php') !== false || strpos(tg_get(0, 'index.php', []), 'archive.php') !== false,
   'the Archive link appears in the nav');
preg_match_all('/index\.php\?event=(\d+)/', $list, $lm);
/* Newest first by the event's FIRST day — not by id, because an admin can
 * create events out of chronological order and the list is for readers. */
ok($lm[1] === [(string)$far, (string)$soon, (string)$recent, (string)$past],
   'events list newest-first by their own dates, not by insert order');
ok(strpos($list, 'archive-badge') !== false, 'an archived event is marked as such');

section('an event created out of order still sorts by its dates');
$outOfOrder = mk_event('Wstawione pozniej, ale wczesniej', [d('+2')]);
preg_match_all('/index\.php\?event=(\d+)/', tg_get(0, 'archive.php', []), $om);
$posNew    = array_search((string)$outOfOrder, $om[1], true);
$posFar    = array_search((string)$far, $om[1], true);
$posRecent = array_search((string)$recent, $om[1], true);
ok($posNew > $posFar && $posNew < $posRecent,
   'the newest ROW lands by its DATE, between +30 and -1, not at the top');
db_run('DELETE FROM events WHERE id = ' . (int)$outOfOrder);

section('event tabs: yesterday onwards, soonest first');
$home = tg_get(0, 'index.php', []);
ok(strpos($home, 'event-tabs') !== false, 'the switcher renders');
preg_match_all('/class="day-tab event-tab[^"]*"\s+href="index\.php\?event=(\d+)"/', $home, $tm);
/* Ascending: the next thing you can sign up for should be the first thing you
 * see, not the furthest away. */
ok($tm[1] === [(string)$recent, (string)$soon, (string)$far],
   'tabs run soonest-first by date');
/* Yesterday is included on purpose — people sign up for the next session while
 * still talking about the last one. */
ok(in_array((string)$recent, $tm[1], true), "yesterday's event is still offered");
ok(!in_array((string)$past, $tm[1], true), 'but a month-old one is not');
/* ARCHIVED events never appear, whatever their dates. Shipped broken: the
 * query filtered on the date but not on is_archived, so a club that had
 * archived everything but one event still saw tabs for the archived ones —
 * they were future-dated, which was enough to pass the only filter there was.
 * The tabs are for switching between LIVE events; the archive page is where
 * retired ones live. */
$futureArchived = mk_event('Zarchiwizowane ale przyszle', [d('+9')], 1);
preg_match_all('/class="day-tab event-tab[^"]*"\s+href="index\.php\?event=(\d+)"/',
               tg_get(0, 'index.php', []), $am);
ok(!in_array((string)$futureArchived, $am[1], true),
   'an archived event with a FUTURE date is still kept out of the switcher');
ok(in_array((string)$soon, $am[1], true), 'while live ones are unaffected');
db_run('DELETE FROM events WHERE id = ' . (int)$futureArchived);

/* Multi-day events are judged on their LAST day here (unlike the archive list,
 * which sorts on the first), so a run that started yesterday and ends tomorrow
 * still counts as current. */
$straddling = mk_event('Trwa', [d('-2'), d('+2')]);
preg_match_all('/class="day-tab event-tab[^"]*"\s+href="index\.php\?event=(\d+)"/', tg_get(0, 'index.php', []), $sm);
ok(in_array((string)$straddling, $sm[1], true),
   'an event that started before yesterday but ends in the future is included');
db_run('DELETE FROM events WHERE id = ' . (int)$straddling);

section('a single event gets no switcher');
/* One tab pointing at the page you are already on is noise. */
db_run('DELETE FROM events');
db_run('DELETE FROM event_days');
$only = mk_event('Jedyne', [d('+3')]);
ok(strpos(tg_get(0, 'index.php', []), 'event-tabs') === false,
   'the strip is hidden when there is nothing to switch between');

section('creating an event no longer archives the previous one');
foreach (['0' => true, '1' => false] as $flag => $shouldArchive) {
    db_run('DELETE FROM events');
    db_run('DELETE FROM event_days');
    tg_set_opt('public_archives', $flag);
    options_load();
    $old = mk_event('Stare', [d('-5')]);
    tg_page($adminId, 'admin.php', ['tab' => 'new_event'], [
        'stage' => 'days', 'name' => 'Nowe', 'num_days' => 1,
        'day_date' => [d('+3')], 'day_start' => ['10:00'], 'day_end' => ['22:00'],
    ]);
    $archived = (int)db_val('SELECT is_archived FROM events WHERE id = ' . (int)$old) === 1;
    ok($archived === $shouldArchive,
       "public_archives=$flag: the previous event is " . ($shouldArchive ? 'archived' : 'left open'));
}
/* The whole point: with the feature on, a past event stays editable. */
ok((int)db_val('SELECT COUNT(*) FROM events WHERE is_archived = 0') === 2,
   'so two live events can coexist, which never happened before this feature');

section('several live events do not confuse the front page');
$cur = current_event();
ok($cur !== null, 'a current event is still resolved');
ok(strpos(tg_get(0, 'index.php', []), 'Fatal') === false, 'the home page renders');

section('with archives ON the default event is the SOONEST, not the newest');
/* A club using this feature enters months of dates at once, so "the event that
 * matters" is the next one, not the one typed most recently. Entered out of
 * chronological order here on purpose — that is exactly how a club filling a
 * quarter's calendar behaves, and ordering by id would get it wrong. */
db_run('DELETE FROM events');
db_run('DELETE FROM event_days');
$third  = mk_event('Marzec',  [d('+60')]);
$first  = mk_event('Styczen', [d('+7')]);
$second = mk_event('Luty',    [d('+30')]);
mk_event('Dawny', [d('-40')], 1);   // archived: must be ignored entirely

/* Asserted through a RENDERED page, not by calling current_event() here:
 * that function caches per request in a static, and this test process has
 * already called it — so an in-process call would return a stale answer. Each
 * tg_get() is a fresh process, which is also what a real visitor gets. */
$shownName = function () {
    preg_match('/<h1>([^<]*)<\/h1>/', tg_get(0, 'index.php', []), $m);
    return trim($m[1] ?? '');
};

tg_set_opt('public_archives', '1');
options_load();
ok($shownName() === 'Styczen',
   'the soonest still-open event wins, even though it was entered second');

/* Feature off: unchanged, newest-by-id. A site that never turns this on must
 * behave exactly as it did before. */
tg_set_opt('public_archives', '0');
options_load();
ok($shownName() === 'Luty', 'with the feature off, the newest live event still wins');
tg_set_opt('public_archives', '1');
options_load();

/* A draft with no dates yet must not hijack the front page ahead of a real
 * event — NULL dates have to sort LAST, not first as SQLite defaults to. */
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Szkic',1,'draftok')");
ok($shownName() === 'Styczen', 'an event with no days yet does not become the current one');
db_run("DELETE FROM events WHERE access_token = 'draftok'");

/* The honest limit of "earliest still open": it only means "next upcoming"
 * while finished events actually get archived. This is why auto_archive_days
 * exists, and it is pinned here so the trade-off stays visible. */
$stalePast = mk_event('Niezarchiwizowany', [d('-3')]);
ok($shownName() === 'Niezarchiwizowany',
   'a finished-but-unarchived event DOES become current — archive it, or set auto_archive_days');
db_run('DELETE FROM events WHERE id = ' . (int)$stalePast);

section('reading a specific event: editable or not follows its own flag');
db_run('DELETE FROM events');
db_run('DELETE FROM event_days');
tg_set_opt('public_archives', '1');
options_load();
$ev = mk_event('Testowe', [date('Y-m-d')]);
$dayId = (int)db_val('SELECT id FROM event_days WHERE event_id = ' . (int)$ev);
db_run('INSERT INTO game_tables (event_id,day_id,table_number) VALUES (?,?,1)', [$ev, $dayId]);

$openView = tg_get($adminId, 'index.php', ['event' => $ev]);
ok(strpos($openView, 'add_game.php') !== false, 'an open event opened by id is editable');

db_run('UPDATE events SET is_archived = 1 WHERE id = ' . (int)$ev);
$closedView = tg_get($adminId, 'index.php', ['event' => $ev]);
ok(strpos($closedView, 'add_game.php') === false, 'an archived one is read-only');
db_run('UPDATE events SET is_archived = 0 WHERE id = ' . (int)$ev);

/* The share token must stay read-only even when the event itself is open —
 * it is handed out so someone can LOOK without an account, and must not turn
 * into an edit link if an admin later reopens that event. */
$token = db_val('SELECT access_token FROM events WHERE id = ' . (int)$ev);
$tokenView = tg_get($adminId, 'index.php', ['e' => $token]);
ok(strpos($tokenView, 'add_game.php') === false,
   'a share-token view stays read-only even for an OPEN event');

section('in-page links stay on the event being viewed');
/* Without this, changing day from a non-current event silently bounced you
 * back to the live one. */
$multi = mk_event('Wielodniowe', [d('+1'), d('+2')]);
$view  = tg_get(0, 'index.php', ['event' => $multi]);
ok(preg_match('/href="index\.php\?day=2(&amp;|&)event=' . $multi . '"/', $view) === 1,
   'the day tabs carry the event id forward');

section('manual archive / reopen from the admin tab');
tg_page($adminId, 'admin.php', ['tab' => 'archive'], ['action' => 'archive', 'event' => $multi]);
ok((int)db_val('SELECT is_archived FROM events WHERE id = ' . (int)$multi) === 1, 'archiving works');
ok(db_val('SELECT archived_at FROM events WHERE id = ' . (int)$multi) !== null, 'and stamps the time');
tg_page($adminId, 'admin.php', ['tab' => 'archive'], ['action' => 'unarchive', 'event' => $multi]);
ok((int)db_val('SELECT is_archived FROM events WHERE id = ' . (int)$multi) === 0, 'reopening works');
/* Cleared, not left behind — otherwise the tab would show an "archived on"
 * date for an event that is currently open. */
ok(db_val('SELECT archived_at FROM events WHERE id = ' . (int)$multi) === null,
   'and clears the timestamp, so an open event never shows an archived date');

$adminArchive = tg_get($adminId, 'admin.php', ['tab' => 'archive']);
ok(strpos($adminArchive, 'value="archive"') !== false || strpos($adminArchive, 'value="unarchive"') !== false,
   'the buttons are offered while the feature is on');
tg_set_opt('public_archives', '0');
options_load();
$noToggle = tg_get($adminId, 'admin.php', ['tab' => 'archive']);
ok(strpos($noToggle, 'name="action" value="archive"') === false,
   'and withheld while it is off, where archiving is automatic instead');
tg_set_opt('public_archives', '1');
options_load();

section('auto-archiving after N days');
db_run('DELETE FROM events');
db_run('DELETE FROM event_days');
$stale  = mk_event('Dawno',  [d('-10')]);
$fresh2 = mk_event('Swieze', [d('-1')]);
tg_set_opt('auto_archive_days', '0');
options_load();
ok(events_auto_archive() === 0, 'zero days means never — the sweep is a no-op');
ok((int)db_val('SELECT is_archived FROM events WHERE id = ' . (int)$stale) === 0, 'nothing was touched');

tg_set_opt('auto_archive_days', '7');
options_load();
ok(events_auto_archive() === 1, 'with 7 days, exactly the stale event is retired');
ok((int)db_val('SELECT is_archived FROM events WHERE id = ' . (int)$stale) === 1, 'the old one is archived');
ok((int)db_val('SELECT is_archived FROM events WHERE id = ' . (int)$fresh2) === 0,
   "while yesterday's is left alone");
ok(events_auto_archive() === 0, 'and running again archives nothing further');

/* The sweep is gated on the feature, not just on the day count: with public
 * archives off, events are archived on creation and a second mechanism doing
 * it on a timer would be a surprise. */
tg_set_opt('public_archives', '0');
options_load();
db_run('UPDATE events SET is_archived = 0');
ok(events_auto_archive() === 0, 'and it does nothing at all while the feature is off');
tg_set_opt('public_archives', '1');
tg_set_opt('auto_archive_days', '0');
options_load();

section('pagination: public list');
db_run('DELETE FROM events');
db_run('DELETE FROM event_days');
for ($i = 1; $i <= 12; $i++) mk_event('Ev' . $i, [d('+' . $i)]);
tg_set_opt('archive_per_page', '5');
options_load();
foreach ([[1, 5], [2, 5], [3, 2]] as $case) {
    list($pg, $want) = $case;
    $html = tg_get(0, 'archive.php', ['page' => $pg]);
    ok(preg_match_all('/index\.php\?event=\d+/', $html) === $want,
       "page $pg shows $want events");
}
/* Clamped rather than 404'd: a stale or hand-edited ?page= should land on a
 * real page, and clamping keeps the prev/next arithmetic simple. */
$over = tg_get(0, 'archive.php', ['page' => 99]);
ok(preg_match_all('/index\.php\?event=\d+/', $over) === 2, 'an out-of-range page clamps to the last');
$under = tg_get(0, 'archive.php', ['page' => -3]);
ok(preg_match_all('/index\.php\?event=\d+/', $under) === 5, 'and a negative one clamps to the first');
ok(strpos($over, 'pager') !== false, 'with prev/next controls');
/* One page means no pager at all. */
tg_set_opt('archive_per_page', '100');
options_load();
ok(strpos(tg_get(0, 'archive.php', []), 'class="pager"') === false,
   'which are hidden entirely when everything fits on one page');
tg_set_opt('archive_per_page', '20');
options_load();

section('pagination: the two admin lists');
for ($i = 1; $i <= 12; $i++) {
    db_run('INSERT INTO users (email,password_hash,display_name) VALUES (?,?,?)',
           ['u' . $i . '@t.pl', 'x', 'User' . $i]);
}
tg_set_opt('admin_per_page', '5');
options_load();
foreach (['archive', 'users'] as $tab) {
    $p1 = tg_get($adminId, 'admin.php', ['tab' => $tab, 'page' => 1]);
    $p2 = tg_get($adminId, 'admin.php', ['tab' => $tab, 'page' => 2]);
    ok(strpos($p1, 'class="pager"') !== false, "the admin $tab tab paginates");
    ok($p1 !== $p2, "and page 2 differs from page 1");
}
/* The archive tab's action forms must keep the page, or archiving a row on
 * page 3 would bounce the admin back to page 1. */
$p3 = tg_get($adminId, 'admin.php', ['tab' => 'archive', 'page' => 2]);
ok(strpos($p3, 'tab=archive&amp;page=2') !== false,
   'and its action forms post back to the page you were on');
tg_set_opt('admin_per_page', '50');
options_load();

section('admin: the settings are grouped and validated');
$screen = tg_get($adminId, 'admin.php', ['tab' => 'options']);
foreach (['public_archives', 'archive_per_page', 'admin_per_page', 'auto_archive_days'] as $k) {
    ok(strpos($screen, 'name="' . $k . '"') !== false, "$k is on the Options screen");
}
ok(strpos($screen, t('opt_group_archive')) !== false, 'under their own Archive heading');
/* Clamped where USED as well as on save, so a value written straight into the
 * table cannot produce a zero-row page. */
tg_set_opt('archive_per_page', '0');
options_load();
ok(preg_match_all('/index\.php\?event=\d+/', tg_get(0, 'archive.php', [])) >= 1,
   'a per-page of 0 is floored, not obeyed literally');
tg_set_opt('archive_per_page', '20');
options_load();

section('the helper the header needs is bootstrapped everywhere');
/* public_archives_enabled() is asked by the header on EVERY page, so it cannot
 * live in inc/events.php, which only the event controllers load. It did, and
 * login.php and register.php fataled until it moved to helpers.php. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/inc/helpers.php'), 'function public_archives_enabled') !== false,
   'it lives in helpers.php, which bootstrap always loads');
ok(strpos(file_get_contents(TG_APP_ROOT . '/inc/events.php'), 'function public_archives_enabled') === false,
   'and not in events.php, which is only loaded by some pages');
foreach (['login.php', 'register.php', 'recover.php'] as $page) {
    $html = tg_get(0, $page, []);
    ok(strpos($html, 'Fatal error') === false && strpos($html, 'undefined function') === false,
       "$page renders with the feature on");
}

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['archive_title', 'archive_empty', 'archive_closed', 'archive_action',
          'archive_archive', 'archive_unarchive', 'event_switch',
          'pager_prev', 'pager_next', 'pager_position',
          'opt_group_archive', 'opt_public_archives', 'opt_public_archives_note',
          'opt_archive_per_page', 'opt_admin_per_page', 'opt_auto_archive_days'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

section('the switcher reuses the DAY-tab classes, so every theme styles it free');
/* Eight of the ten themes restyle .day-tab heavily. Giving the switcher its own
 * class names would have left it as a stray grey box on cork, parchment and
 * graphite until each theme was updated by hand — they are the same kind of
 * control (a row of things you pick between), so they share the styling. */
$tabHome = tg_get(0, 'index.php', []);
ok(strpos($tabHome, 'class="day-tabs event-tabs"') !== false,
   'the strip carries the day-tabs class alongside its own');
ok(strpos($tabHome, 'class="day-tab event-tab') !== false, 'and each tab carries day-tab');
ok(strpos($tabHome, 'day-tab-active') !== false, 'the current one uses the shared active class');
ok(strpos($tabHome, 'day-tab-date') !== false, 'and the date line uses the shared date class');

/* Every theme that restyles day tabs now covers the switcher too — the whole
 * point of sharing. Asserted against the themes' own stylesheets so a future
 * theme that forgets .event-tab still gets a styled switcher. */
$unstyled = [];
foreach (glob(TG_APP_ROOT . '/templates/*/css/style.css') as $themeCss) {
    $theme = basename(dirname(dirname($themeCss)));
    if (in_array($theme, ['light', 'dark'], true)) continue;   // base / colours only
    if (substr_count(file_get_contents($themeCss), 'day-tab') === 0) $unstyled[] = $theme;
}
ok(count($unstyled) === 0,
   'every themed stylesheet already styles day tabs (' . implode(' ', $unstyled) . ')');

section('the event strip scrolls rather than wrapping');
$css = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\.event-tabs \{[^}]*overflow-x: auto/s', $css) === 1, 'it scrolls horizontally');
ok(preg_match('/\.event-tabs \{[^}]*flex-wrap: nowrap/s', $css) === 1,
   'overriding the day tabs\' wrapping, since there can be many more events than days');
/* Without this, flex squeezes the tabs to fit instead of overflowing — the
 * same trap the day tabs hit. */
ok(strpos($css, '.event-tab { flex: 0 0 auto; }') !== false,
   'and the tabs refuse to shrink, so they actually overflow');
/* Setting ONE axis to a non-visible value makes the other compute `visible` to
 * `auto` — so overflow-x alone silently gave the strip a vertical scrollbar in
 * themes whose tabs are a pixel taller than the row. */
ok(preg_match('/\.event-tabs \{[^}]*overflow-y: hidden/s', $css) === 1,
   'overflow-y is pinned shut, or the strip grows a stray vertical scrollbar');
/* The override should be SMALL: anything more means the shared styling is
 * being fought rather than reused. */
$evStart = strpos($css, '.event-tabs {');
$evBlock = substr($css, $evStart, strpos($css, '.pager {') - $evStart);
/* A ceiling, not a target: the point is that the override stays small enough
 * to read as "the differences", rather than growing into a second styling of
 * the same control. Counts a @media wrapper as one brace, which is why this is
 * 7 rather than the number of rules. */
ok(substr_count($evBlock, '{') <= 7,
   'and the override stays minimal — only what genuinely differs from a day tab');

section('the calendar view');
db_run('DELETE FROM events');
db_run('DELETE FROM event_days');
$yy = (int)date('Y');
$mm = (int)date('n');
$single = mk_event('Jednodniowe', [sprintf('%04d-%02d-10', $yy, $mm)]);
$multi  = mk_event('Trzydniowe',  [sprintf('%04d-%02d-14', $yy, $mm),
                                   sprintf('%04d-%02d-15', $yy, $mm),
                                   sprintf('%04d-%02d-16', $yy, $mm)]);
tg_set_opt('public_archives', '1');
options_load();

$cal = tg_get(0, 'calendar.php', []);
ok(strpos($cal, '</html>') !== false, 'the page renders');
/* Always whole weeks, so the grid is rectangular whatever the month. */
ok(substr_count($cal, 'cal-cell') % 7 === 0, 'the grid is a whole number of weeks');
ok(substr_count($cal, 'cal-cell') >= 28, 'covering the month');
/* A multi-day event belongs on EVERY day it covers — someone looking at the
 * Saturday of a Fri-Sun convention should see it there. */
ok(substr_count($cal, 'Trzydniowe') >= 3, 'a three-day event appears on all three days');
ok(strpos($cal, 'index.php?event=' . $single) !== false, 'and each day links to its event');

section('a calendar cell opens ITS day, not the event front page');
/* Every day of a multi-day event used to link to the same place, so clicking
 * the Saturday of a Fri-Sun convention landed on the Friday. */
preg_match_all('/href="index\.php\?event=' . $multi . '&amp;day=(\d+)"/', $cal, $dayLinks);
ok(count($dayLinks[1]) === 3, 'the three-day event contributes three links');
ok(count(array_unique($dayLinks[1])) === 3, 'each pointing at a different day');
ok(strpos($cal, 'href="index.php?event=' . $single . '&amp;day=') !== false,
   'and a single-day event carries its day too');

/* The link has to actually land there. */
sort($dayLinks[1]);
foreach ($dayLinks[1] as $dayNo) {
    $landed = tg_get(0, 'index.php', ['event' => $multi, 'day' => (int)$dayNo]);
    ok(strpos($landed, 'day-tab-active') !== false, "?day=$dayNo opens with a day selected");
}

/* The index comes from the joined row, not from the cell's position in the
 * grid — so an event whose day indexes are not in date order still links to
 * the right row. */
$oddId = mk_event('Odwrotne', []);
db_run('INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,1,?,?,?)',
       [$oddId, sprintf('%04d-%02d-25', $yy, $mm), '10:00', '22:00']);
db_run('INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,2,?,?,?)',
       [$oddId, sprintf('%04d-%02d-20', $yy, $mm), '10:00', '22:00']);
$oddCal = tg_get(0, 'calendar.php', ['y' => $yy, 'm' => $mm]);
preg_match_all('/href="index\.php\?event=' . $oddId . '&amp;day=(\d+)"/', $oddCal, $oddLinks);
/* Cells are laid out by date, so the 20th (index 2) comes before the 25th
 * (index 1) — the links follow the stored indexes, not the grid order. */
ok($oddLinks[1] === ['2', '1'],
   'links use the stored day index, so an out-of-order event still resolves correctly');
db_run('DELETE FROM events WHERE id = ' . (int)$oddId);

section('the calendar steps through months and years');
$cur = tg_get(0, 'calendar.php', ['y' => 2026, 'm' => 6]);
foreach ([['y=2025&amp;m=6', 'previous year'],
          ['y=2026&amp;m=5', 'previous month'],
          ['y=2026&amp;m=7', 'next month'],
          ['y=2027&amp;m=6', 'next year']] as $case) {
    ok(strpos($cur, 'calendar.php?' . $case[0]) !== false, 'a ' . $case[1] . ' link');
}
/* December/January is where naive month arithmetic breaks. */
$dec = tg_get(0, 'calendar.php', ['y' => 2026, 'm' => 12]);
ok(strpos($dec, 'calendar.php?y=2027&amp;m=1') !== false, 'December steps forward into January of the next year');
$jan = tg_get(0, 'calendar.php', ['y' => 2027, 'm' => 1]);
ok(strpos($jan, 'calendar.php?y=2026&amp;m=12') !== false, 'and January steps back into December of the previous');

/* A hand-edited URL should land somewhere real rather than erroring or walking
 * the calendar into a nonsense year. */
ok(strpos(tg_get(0, 'calendar.php', ['y' => 999999, 'm' => 5]), '</html>') !== false,
   'an absurd year is clamped, not fatal');
ok(strpos(tg_get(0, 'calendar.php', ['y' => 2026, 'm' => 99]), '</html>') !== false,
   'as is an impossible month');

section('the calendar shares the archive gate');
/* Same section in a different shape, so it should appear and vanish together
 * rather than needing a switch of its own. */
tg_set_opt('public_archives', '0');
options_load();
ok(trim(tg_get(0, 'calendar.php', [])) === '', 'switched off, the calendar redirects away');
ok(strpos(tg_get(0, 'index.php', []), 'calendar.php') === false, 'and its nav link is gone');
tg_set_opt('public_archives', '1');
options_load();
ok(strpos(tg_get(0, 'index.php', []), 'calendar.php') !== false, 'switched on, both are back');

section('the archive nav links carry icons like every other');
/* They were the only nav entries without one. */
tg_set_opt('header_button_style', 'both');
options_load();
$iconNav = tg_get(0, 'index.php', []);
foreach ([['archive.php', 'archive'], ['calendar.php', 'calendar']] as $case) {
    ok(preg_match('#<a href="' . preg_quote($case[0], '#') . '"[^>]*>.*?<svg#s', $iconNav) === 1,
       'the ' . $case[1] . ' link has an icon');
}
tg_set_opt('header_button_style', 'text');
options_load();

section('the archive list is a table on wide screens, and full width');
$css2 = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($css2, '.card.archive-page { width: auto; max-width: none; }') !== false,
   'the page uses the full content column');
/* Classic is the only theme that caps card width, so it needs its own lift. */
$classicCss = file_get_contents(TG_APP_ROOT . '/templates/classic/css/style.css');
ok(strpos($classicCss, '.content>.card.archive-page') !== false,
   "and classic's own 1200px cap is lifted for it");
$wide = substr($css2, strpos($css2, '@media (min-width: 701px)'));
ok(strpos($wide, 'grid-template-columns') !== false, 'wide screens lay the rows out as columns');
ok(preg_match('/\.archive-item \{[^}]*border-bottom/s', $css2) === 1, 'with a divider between rows');

section('calendar language keys exist in both languages');
$pl2 = require TG_APP_ROOT . '/languages/pl.php';
$en2 = require TG_APP_ROOT . '/languages/en.php';
for ($i = 1; $i <= 12; $i++) {
    ok(!empty($pl2['month_' . $i]) && !empty($en2['month_' . $i]), "month_$i is defined in pl and en");
}
for ($i = 0; $i <= 6; $i++) {
    ok(!empty($pl2['weekday_short_' . $i]) && !empty($en2['weekday_short_' . $i]),
       "weekday_short_$i is defined in pl and en");
}
foreach (['calendar_title', 'calendar_nav', 'calendar_prev_year', 'calendar_prev_month',
          'calendar_next_month', 'calendar_next_year', 'calendar_to_list',
          'archive_to_calendar'] as $k) {
    ok(!empty($pl2[$k]) && !empty($en2[$k]), "'$k' is defined in pl and en");
}

section('deleting an event hides it everywhere but the admin tab');
/* Soft, not destructive: the row stays so a mis-click is recoverable. Deleting
 * ALSO sets is_archived, which is what makes this safe to add — every
 * controller already refuses to edit an archived event, so a deleted one
 * inherits those guards without fourteen permission checks learning a new
 * flag. */
db_run('DELETE FROM events');
db_run('DELETE FROM event_days');
tg_set_opt('public_archives', '1');
options_load();
$stays = mk_event('Zostaje', [d('+2')]);
$goes  = mk_event('DoUsuniecia', [d('+5')]);
$goesToken = db_val('SELECT access_token FROM events WHERE id = ' . (int)$goes);

tg_page($adminId, 'admin.php', ['tab' => 'archive'], ['action' => 'delete', 'event' => $goes]);
options_load();
ok((int)db_val("SELECT is_deleted FROM events WHERE id = $goes") === 1, 'it is flagged deleted');
ok((int)db_val("SELECT is_archived FROM events WHERE id = $goes") === 1,
   'and archived at the same time, so every existing edit guard covers it');
ok(db_val("SELECT deleted_at FROM events WHERE id = $goes") !== null, 'with a timestamp');
ok((int)db_val("SELECT COUNT(*) FROM events WHERE id = $goes") === 1,
   'while the row itself survives — this is recoverable, not destruction');

/* Every front-end route, including the share link that was handed out BEFORE
 * the deletion. Missing one of these is the whole risk of a soft delete. */
foreach ([
    [['index.php', []],                                  'the home page'],
    [['index.php', ['event' => $goes]],                  'a direct ?event= link'],
    [['index.php', ['e' => $goesToken]],                 'the share token'],
    [['archive.php', []],                                'the public archive list'],
    [['calendar.php', ['y' => (int)date('Y'), 'm' => (int)date('n', strtotime('+5 day'))]], 'the calendar'],
] as $case) {
    list($req, $label) = $case;
    ok(strpos(tg_get(0, $req[0], $req[1]), 'DoUsuniecia') === false, "hidden from $label");
}
ok(!in_array((string)$goes, array_column(events_active(), 'id'), true), 'and from the switcher tabs');
$cur = current_event();
ok($cur === null || (int)$cur['id'] !== $goes, 'and it can never become the current event');
/* Everything else carries on. */
ok(strpos(tg_get(0, 'archive.php', []), 'Zostaje') !== false, 'other events are unaffected');

section('but it stays visible and recoverable in the admin Archive tab');
/* The only listing that includes deleted events — hiding them here would
 * strand them with no way back. */
$adminTab = tg_get($adminId, 'admin.php', ['tab' => 'archive']);
ok(strpos($adminTab, 'DoUsuniecia') !== false, 'still listed for an admin');
ok(strpos($adminTab, 'archive-row-deleted') !== false, 'marked as deleted');
ok(strpos($adminTab, t('archive_deleted')) !== false, 'with the state named in the Status column');
ok(strpos($adminTab, 'value="restore"') !== false, 'offering restore');
ok(strpos($adminTab, 'value="purge"') !== false, 'and permanent deletion');

section('a deleted event cannot be edited or quietly reopened');
$dayForGoes = (int)db_val("SELECT id FROM event_days WHERE event_id = $goes LIMIT 1");
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($goes,$dayForGoes,1)");
$delTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($delTable,$goes,$dayForGoes,'Ukryta',4,'16:00',120,0,3)");
$delGame = (int)db()->lastInsertId();
$playersBefore = (int)db_val("SELECT COUNT(*) FROM players WHERE game_id = $delGame");
tg_page(0, 'sign_up.php', [], ['knows'=>0, 'game' => $delGame, 'name' => 'Intruz', 'choice' => 'signup']);
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id = $delGame") === $playersBefore,
   'signing up to a game inside it is refused');

/* Un-archiving must not be a back door: it would put the event back on the
 * front end while still flagged deleted. */
tg_page($adminId, 'admin.php', ['tab' => 'archive'], ['action' => 'unarchive', 'event' => $goes]);
ok((int)db_val("SELECT is_archived FROM events WHERE id = $goes") === 1,
   'un-archiving a deleted event is refused — it must be restored first');

section('restore brings it back, archived rather than live');
tg_page($adminId, 'admin.php', ['tab' => 'archive'], ['action' => 'restore', 'event' => $goes]);
options_load();
ok((int)db_val("SELECT is_deleted FROM events WHERE id = $goes") === 0, 'the flag is cleared');
ok(db_val("SELECT deleted_at FROM events WHERE id = $goes") === null, 'and the timestamp with it');
/* Deliberately still archived: an admin undoing a mistake should decide
 * separately whether it reopens, not have it reappear on the front page. */
ok((int)db_val("SELECT is_archived FROM events WHERE id = $goes") === 1,
   'it comes back archived, not live');
ok(strpos(tg_get(0, 'archive.php', []), 'DoUsuniecia') !== false, 'and is listed publicly again');

section('permanent deletion takes two deliberate steps');
/* Never offered for a live event, so destroying one always means deleting it
 * first and then confirming again. */
tg_page($adminId, 'admin.php', ['tab' => 'archive'], ['action' => 'purge', 'event' => $goes]);
ok((int)db_val("SELECT COUNT(*) FROM events WHERE id = $goes") === 1,
   'purging an event that is not deleted does nothing');

tg_page($adminId, 'admin.php', ['tab' => 'archive'], ['action' => 'delete', 'event' => $goes]);
tg_page($adminId, 'admin.php', ['tab' => 'archive'], ['action' => 'purge', 'event' => $goes]);
ok((int)db_val("SELECT COUNT(*) FROM events WHERE id = $goes") === 0, 'once deleted, purge removes the row');
/* The foreign keys cascade, so nothing is orphaned behind it. */
ok((int)db_val("SELECT COUNT(*) FROM event_days WHERE event_id = $goes") === 0, 'its days go too');
ok((int)db_val("SELECT COUNT(*) FROM game_tables WHERE event_id = $goes") === 0, 'and its tables');
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $delGame") === 0, 'and its games');
ok((int)db_val("SELECT COUNT(*) FROM events WHERE id = $stays") === 1, 'while the other event is untouched');

/* All three actions rewrite or destroy data an admin may need to explain. */
foreach (['event_delete', 'event_restore', 'event_purge'] as $act) {
    ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = ?", [$act]) > 0, "$act is logged");
}

section('the destructive buttons confirm first');
$archTpl = file_get_contents(TG_APP_ROOT . '/templates/light/admin_archive.php');
ok(substr_count($archTpl, 'onsubmit="return confirm(') === 2,
   'both delete and permanent delete ask before running');

section('day tabs are always chronological');
/* Ordered by DATE rather than by the stored index, so an event whose days were
 * entered out of order still reads correctly on the front page without its
 * indexes having to be rewritten first. */
db_run('DELETE FROM events');
db_run('DELETE FROM event_days');
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Pomieszane',3,'tokmix')");
$mixed = (int)db()->lastInsertId();
foreach ([['2026-09-20', 1], ['2026-09-10', 2], ['2026-09-15', 3]] as $pair) {
    db_run('INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,?,?,?,?)',
           [$mixed, $pair[1], $pair[0], '10:00', '22:00']);
}
$order = array_column(event_days($mixed), 'day_date');
ok($order === ['2026-09-10', '2026-09-15', '2026-09-20'], 'event_days() returns them in date order');
$mixedPage = tg_get(0, 'index.php', ['day' => 1]);
preg_match_all('/<span class="day-tab-date">([^<]+)<\/span>/', $mixedPage, $tabDates);
$sortedDates = $tabDates[1];
sort($sortedDates);
ok($tabDates[1] === $sortedDates, 'and the tabs render in that order');

section('adding a day to an existing event');
/* The club that asked for this sets an event to three days and later decides
 * on a fourth. */
$dayCount = function ($id) { return (int)db_val('SELECT COUNT(*) FROM event_days WHERE event_id = ?', [$id]); };
tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $mixed],
        ['action' => 'day_add', 'event' => $mixed, 'day_date' => '2026-09-25',
         'day_start' => '11:00', 'day_end' => '23:00']);
ok($dayCount($mixed) === 4, 'the day is added');
ok((int)db_val("SELECT num_days FROM events WHERE id = $mixed") === 4,
   'and num_days moves with it — index.php clamps ?day= to that, so a stale count would hide the new day');

/* Added out of order, it still lands in the right place: the indexes are
 * renumbered by date after every change. */
tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $mixed],
        ['action' => 'day_add', 'event' => $mixed, 'day_date' => '2026-09-01']);
$after = db_all("SELECT day_index, day_date FROM event_days WHERE event_id = $mixed ORDER BY day_index");
ok($after[0]['day_date'] === '2026-09-01', 'an earlier date becomes day 1');
ok(array_column($after, 'day_index') === [1, 2, 3, 4, 5], 'and the indexes stay contiguous');

/* Two days on one date would give the event two identical tabs. */
$before = $dayCount($mixed);
tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $mixed],
        ['action' => 'day_add', 'event' => $mixed, 'day_date' => '2026-09-10']);
ok($dayCount($mixed) === $before, 'a duplicate date is refused');
tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $mixed],
        ['action' => 'day_add', 'event' => $mixed, 'day_date' => 'not-a-date']);
ok($dayCount($mixed) === $before, 'as is a malformed one');

section('removing a day takes its contents and closes the gap');
$midDay = (int)db_val("SELECT id FROM event_days WHERE event_id = $mixed AND day_date = '2026-09-15'");
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($mixed,$midDay,1)");
$midTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($midTable,$mixed,$midDay,'Znika',4,'16:00',120,0,3)");
$midGame = (int)db()->lastInsertId();

tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $mixed],
        ['action' => 'day_delete', 'event' => $mixed, 'day' => $midDay]);
ok((int)db_val("SELECT COUNT(*) FROM event_days WHERE id = $midDay") === 0, 'the day is gone');
ok((int)db_val("SELECT COUNT(*) FROM games WHERE id = $midGame") === 0, 'with the games scheduled on it');
ok((int)db_val("SELECT COUNT(*) FROM game_tables WHERE id = $midTable") === 0, 'and its tables');
$leftover = array_column(db_all("SELECT day_index FROM event_days WHERE event_id = $mixed ORDER BY day_index"), 'day_index');
/* A gap would make one day unreachable and push the last past index.php's
 * clamp, so the indexes are rebuilt rather than left with a hole. */
ok($leftover === [1, 2, 3, 4], 'and the remaining indexes close the gap');
ok((int)db_val("SELECT num_days FROM events WHERE id = $mixed") === 4, 'num_days follows');

section('the guards around day removal');
/* An event with no days has no page to show and no way back through this
 * screen — deleting the event is the right action at that point. */
db_run("DELETE FROM event_days WHERE event_id = $mixed AND day_index > 1");
event_days_renumber($mixed);
$lastDay = (int)db_val("SELECT id FROM event_days WHERE event_id = $mixed");
tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $mixed],
        ['action' => 'day_delete', 'event' => $mixed, 'day' => $lastDay]);
ok($dayCount($mixed) === 1, 'the only remaining day cannot be removed');

/* A posted day id is checked against THIS event, so it cannot reach another's. */
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Inne',2,'tokother')");
$other = (int)db()->lastInsertId();
foreach ([['2026-10-01', 1], ['2026-10-02', 2]] as $pair) {
    db_run('INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,?,?,?,?)',
           [$other, $pair[1], $pair[0], '10:00', '22:00']);
}
$foreignDay = (int)db_val("SELECT id FROM event_days WHERE event_id = $other LIMIT 1");
tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $mixed],
        ['action' => 'day_delete', 'event' => $mixed, 'day' => $foreignDay]);
ok($dayCount($other) === 2, "a day belonging to another event cannot be deleted through this one");

section('renaming works per event, on any event');
/* The old version updated `WHERE is_archived = 0`, renaming EVERY live event
 * at once — harmless when only one could be live, wrong since public archives
 * made several possible. */
tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $mixed],
        ['action' => 'rename', 'event' => $mixed, 'name' => 'Nowa Nazwa']);
ok(db_val("SELECT name FROM events WHERE id = $mixed") === 'Nowa Nazwa', 'the target is renamed');
ok(db_val("SELECT name FROM events WHERE id = $other") === 'Inne', 'and no other live event is touched');
/* Same free-text rule as everywhere else. */
tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $mixed],
        ['action' => 'rename', 'event' => $mixed, 'name' => '...']);
ok(db_val("SELECT name FROM events WHERE id = $mixed") === 'Nowa Nazwa', 'a punctuation-only name is refused');

/* It moved off the new-event tab, which pointed at the live event only. */
$newEventTab = tg_get($adminId, 'admin.php', ['tab' => 'new_event']);
ok(strpos($newEventTab, 'name="current_name"') === false, 'the old rename form is gone from the New event tab');
ok(strpos($newEventTab, 'tab=archive&amp;event=') !== false, 'replaced by a link to the Events tab');

section('event admin does not depend on the archive option');
/* Only archive/unarchive make sense to hide when archiving is automatic;
 * renaming and day management are ordinary administration. */
tg_set_opt('public_archives', '0');
options_load();
$listOff = tg_get($adminId, 'admin.php', ['tab' => 'archive']);
ok(strpos($listOff, 'tab=archive&amp;event=') !== false, 'the Edit link is offered with archives off');
ok(strpos($listOff, 'value="archive"') === false, 'while archive/unarchive is not');
tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $other],
        ['action' => 'day_add', 'event' => $other, 'day_date' => '2026-10-03']);
ok($dayCount($other) === 3, 'and days can still be added');
tg_set_opt('public_archives', '1');
options_load();

section('the tab is called Events');
$pl2 = require TG_APP_ROOT . '/languages/pl.php';
$en2 = require TG_APP_ROOT . '/languages/en.php';
ok($en2['tab_archive'] === 'Events', 'in English');
ok($pl2['tab_archive'] === 'Wydarzenia', 'and in Polish');
foreach (['events_edit', 'events_days', 'events_day_add', 'events_day_delete',
          'events_day_summary', 'days_added', 'days_deleted'] as $k) {
    ok(!empty($pl2[$k]) && !empty($en2[$k]), "'$k' is defined in pl and en");
}

section('event status is easy to spot at a glance');
db_run('DELETE FROM events');
db_run('DELETE FROM event_days');
foreach ([['Biezace', 0, 0], ['Zarchiwizowane', 1, 0], ['Usuniete', 1, 1]] as $spec) {
    db_run('INSERT INTO events (name,num_days,access_token,is_archived,is_deleted) VALUES (?,1,?,?,?)',
           [$spec[0], bin2hex(random_bytes(6)), $spec[1], $spec[2]]);
}
tg_set_opt('public_archives', '1');
options_load();
$statusPage = tg_get($adminId, 'admin.php', ['tab' => 'archive']);
foreach (['current', 'archived', 'deleted'] as $st) {
    ok(strpos($statusPage, 'archive-row-' . $st) !== false, "a $st event's row is marked");
    ok(strpos($statusPage, 'archive-status-' . $st) !== false, "and so is its status cell");
}
/* Deleted outranks archived, since a deleted event is always archived too —
 * showing "archived" would hide the state that actually matters. */
ok(substr_count($statusPage, 'archive-row-deleted') === 1, 'the deleted event reports one state, not two');

$statusCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($statusCss, '.archive-status { font-weight: 700; }') !== false, 'the status reads bold');
/* Tinted rows rather than coloured text. --error is unreadable as text in two
 * themes (elvish 1.93:1, steampunk 2.47:1), while a translucent wash composites
 * over any background and leaves the text at its normal contrast. */
ok(strpos($statusCss, '.archive-row-current > td { background: rgba(21, 127, 59, 0.16); }') !== false,
   'a live event gets a green wash');
ok(strpos($statusCss, '.archive-row-deleted > td { background: rgba(192, 57, 43, 0.16); }') !== false,
   'and a deleted one a red wash');
/* Archived is the neutral middle state and deliberately gets no tint. */
ok(!preg_match('/\.archive-row-archived\s*>\s*td\s*\{[^}]*background/', $statusCss),
   'while archived stays untinted, as the ordinary case');

/* The wash must be translucent, not a fixed colour: a solid one would be wrong
 * on the dark themes and would fight each theme's own surface. */
ok(preg_match('/\.archive-row-(current|deleted) > td \{ background: rgb\(/', $statusCss) === 0,
   'the tints are translucent so every theme composites its own background');

section('the tint is visible on every theme and never hides the text');
/* Computed rather than eyeballed: at 10% the wash was invisible on the dark
 * themes (elvish shifted by 7/255), which is why it is 0.16. */
$hex2rgb = function ($h) { return [hexdec(substr($h,1,2)), hexdec(substr($h,3,2)), hexdec(substr($h,5,2))]; };
$over = function ($fg, $a, $bg) {
    $o = [];
    for ($i = 0; $i < 3; $i++) $o[$i] = (int)round($fg[$i] * $a + $bg[$i] * (1 - $a));
    return $o;
};
$lum = function ($c) {
    $x = array_map(function ($v) {
        $v /= 255;
        return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
    }, $c);
    return 0.2126 * $x[0] + 0.7152 * $x[1] + 0.0722 * $x[2];
};
$readVars = function ($file) {
    $css = @file_get_contents($file);
    $out = [];
    if ($css && preg_match_all('/(--[a-z0-9-]+):\s*([^;]+);/', $css, $m)) {
        foreach ($m[1] as $i => $k) if (!isset($out[$k])) $out[$k] = trim($m[2][$i]);
    }
    return $out;
};
$resolve = function ($vars, $key) {
    $v = $vars[$key] ?? null;
    $hops = 0;
    while ($v !== null && preg_match('/^var\((--[a-z0-9-]+)\)$/', $v, $m) && $hops++ < 6) $v = $vars[$m[1]] ?? null;
    return $v;
};
/* The alpha is READ from the stylesheet, not hardcoded here — otherwise this
 * would only ever check the number I happened to pick, and weakening the tint
 * in the CSS would sail past it. */
preg_match('/\.archive-row-current > td \{ background: rgba\(21, 127, 59, ([0-9.]+)\)/', $statusCss, $am);
ok(isset($am[1]), 'the tint strength can be read from the stylesheet');
$tintAlpha = (float)($am[1] ?? 0);

$baseVars = $readVars(TG_APP_ROOT . '/templates/light/css/style.css');
$faint = [];
$unreadable = [];
foreach (glob(TG_APP_ROOT . '/templates/*/css/style.css') as $themeCss) {
    $theme = basename(dirname(dirname($themeCss)));
    $vars  = array_merge($baseVars, $readVars($themeCss));
    $su = $resolve($vars, '--surface');
    $tx = $resolve($vars, '--text');
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', (string)$su) || !preg_match('/^#[0-9a-fA-F]{6}$/', (string)$tx)) continue;
    $bg = $hex2rgb($su);
    $tc = $hex2rgb($tx);
    foreach ([[21, 127, 59], [192, 57, 43]] as $tint) {
        $mix = $over($tint, $tintAlpha, $bg);
        $shift = 0;
        for ($i = 0; $i < 3; $i++) $shift = max($shift, abs($mix[$i] - $bg[$i]));
        if ($shift < 8) $faint[] = $theme;
        $l1 = $lum($tc); $l2 = $lum($mix);
        if ($l1 < $l2) { $t = $l1; $l1 = $l2; $l2 = $t; }
        if (($l1 + 0.05) / ($l2 + 0.05) < 4.5) $unreadable[] = $theme;
    }
}
ok(count($faint) === 0, 'the tint registers on every theme (' . implode(' ', array_unique($faint)) . ')');
ok(count($unreadable) === 0,
   'and the row text stays readable on it (' . implode(' ', array_unique($unreadable)) . ')');

section('day names are optional and off by default');
$freshDb = new PDO('sqlite::memory:');
$freshDb->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($freshDb->query("SELECT value FROM options WHERE key='use_day_names'")->fetchColumn() === '0',
   'the feature ships off');
ok($freshDb->query("SELECT value FROM options WHERE key='day_tab_format'")->fetchColumn() === 'num_date_hours',
   'and the tab layout defaults to the original one');

db_run('DELETE FROM events');
db_run('DELETE FROM event_days');
db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Konwent',2,'tokdays')");
$namedEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,day_name,start_time,end_time)
        VALUES ($namedEvent,1,'2026-09-12','Dzien turniejowy','10:00','22:00')");
db_run("INSERT INTO event_days (event_id,day_index,day_date,day_name,start_time,end_time)
        VALUES ($namedEvent,2,'2026-09-13',NULL,'11:00','20:00')");
$named   = db_one("SELECT * FROM event_days WHERE event_id = $namedEvent AND day_index = 1");
$unnamed = db_one("SELECT * FROM event_days WHERE event_id = $namedEvent AND day_index = 2");

section('the six tab layouts');
tg_set_opt('use_day_names', '1');
options_load();
$textOf = function ($parts) { return array_map(function ($p) { return $p['text']; }, $parts); };
ok(count(day_tab_formats()) === 7, 'seven layouts are offered');
ok(count(day_tab_parts($named, 'num_date_hours')) === 3, 'the default shows number, date and hours');
ok(count(day_tab_parts($named, 'num_weekday_date_hours')) === 4, 'the weekday layout adds the weekday');
ok(count(day_tab_parts($named, 'date')) === 1, '"date only" shows one piece');
ok(count(day_tab_parts($named, 'date_hours')) === 2, 'and "date and hours" two');
ok(in_array('Dzien turniejowy', $textOf(day_tab_parts($named, 'name')), true), 'the name layout shows the name');
ok(in_array('Dzien turniejowy', $textOf(day_tab_parts($named, 'weekday_date_hours_name')), true),
   'and the weekday layout includes it last');

/* The weekday comes from the DATE, so it cannot disagree with it. */
$wd = $textOf(day_tab_parts($named, 'num_weekday_date_hours'));
ok(in_array(t('weekday_' . (int)date('w', strtotime('2026-09-12'))), $wd, true),
   'the weekday is derived from the date rather than stored');

/* 'name_date_hours' leads with the DATE and treats the label and hours as
 * supporting lines — the opposite emphasis to weekday_date_hours_name, where
 * the name is the afterthought. */
$ndh = day_tab_parts($named, 'name_date_hours');
ok(count($ndh) === 3, 'the name/date/hours layout shows three pieces');
ok(array_map(function ($p) { return $p['class']; }, $ndh)
   === ['day-tab-name', 'day-tab-date', 'day-tab-hours'], 'in that order');
/* Sizing is what makes the date lead, and it keys off the container because
 * the same piece is sized differently in other layouts. */
$ndhCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($ndhCss, '.fmt-name_date_hours .day-tab-date { font-size: 1.05rem;') !== false,
   'with the date as the largest text');
ok(strpos($ndhCss, '.fmt-name_date_hours .day-tab-name { font-size: 0.8rem;') !== false,
   'and the name smaller than it');
/* The hours line is already the smallest by the base rule; assert the three
 * actually order correctly rather than trusting two of them. */
preg_match('/\.day-tab-hours \{[^}]*font-size:\s*([0-9.]+)rem/s', $ndhCss, $hrSize);
ok(isset($hrSize[1]) && (float)$hrSize[1] < 1.05, 'with the hours smaller still');

section('layouts degrade rather than render blank');
/* A day with no name under a name-bearing layout should simply show less. */
$noName = $textOf(day_tab_parts($unnamed, 'weekday_date_hours_name'));
ok(count($noName) === 3, 'an unnamed day drops the name line');
/* Same for the new layout: it still has a date and hours to show, so it is
 * simply one line shorter rather than broken. */
ok(count(day_tab_parts($unnamed, 'name_date_hours')) === 2,
   'and the name/date/hours layout falls back to date and hours');
/* "Name only" on an unnamed day would otherwise be a tab with no label at all,
 * which is unclickable in practice. */
ok($textOf(day_tab_parts($unnamed, 'name')) === [t('day_n', 2)],
   'and "name only" falls back to the day number');

/* Switching the feature off hides names without deleting them. */
tg_set_opt('use_day_names', '0');
options_load();
ok(!in_array('Dzien turniejowy', $textOf(day_tab_parts($named, 'weekday_date_hours_name')), true),
   'with the feature off, names are not shown');
ok(db_val("SELECT day_name FROM event_days WHERE id = " . (int)$named['id']) === 'Dzien turniejowy',
   'but they are still stored, so switching it back on restores them');
tg_set_opt('use_day_names', '1');
options_load();

section('an unknown layout falls back instead of breaking the tabs');
ok(day_tab_parts($named, 'nonsense') === day_tab_parts($named, 'num_date_hours'),
   'an unrecognised format renders the default layout');
tg_page($adminId, 'admin.php', ['tab' => 'options'], ['action' => 'save', 'day_tab_format' => 'sideways']);
options_load();
ok(in_array(opt('day_tab_format'), day_tab_formats(), true), 'and cannot be saved from the form');

section('the front page renders the chosen layout');
tg_set_opt('day_tab_format', 'num_weekday_date_hours');
options_load();
$tabPage = tg_get(0, 'index.php', ['event' => $namedEvent, 'day' => 1]);
ok(strpos($tabPage, 'fmt-num_weekday_date_hours') !== false,
   'the container carries the format, so CSS can size pieces per layout');
ok(strpos($tabPage, 'day-tab-weekday') !== false, 'and the weekday is rendered');
/* The day number is the largest piece in the default layout and the smallest
 * here, which is why the sizing keys off the container rather than the class. */
$fmtCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($fmtCss, '.fmt-num_weekday_date_hours .day-tab-num { font-size: 0.7rem;') !== false,
   'the day number shrinks in the weekday layout');
ok(strpos($fmtCss, '.fmt-name .day-tab-name { font-size: 1.05rem; }') !== false,
   'and a name-only tab reads at full size');
tg_set_opt('day_tab_format', 'num_date_hours');
options_load();

section('creating an event can name its days');
tg_set_opt('use_day_names', '1');
options_load();
$withNames = tg_page($adminId, 'admin.php', ['tab' => 'new_event'], ['stage' => 'start', 'name' => 'X', 'num_days' => 1]);
ok(strpos($withNames, 'name="day_name[]"') !== false, 'the create form offers a name per day');
tg_set_opt('use_day_names', '0');
options_load();
$withoutNames = tg_page($adminId, 'admin.php', ['tab' => 'new_event'], ['stage' => 'start', 'name' => 'X', 'num_days' => 1]);
ok(strpos($withoutNames, 'name="day_name[]"') === false, 'and hides it when the feature is off');

tg_set_opt('use_day_names', '1');
options_load();
tg_page($adminId, 'admin.php', ['tab' => 'new_event'], [
    'stage' => 'days', 'name' => 'Nazwane', 'num_days' => 2,
    'day_date' => ['2026-11-01', '2026-11-02'], 'day_start' => ['10:00', '10:00'],
    'day_end' => ['22:00', '22:00'], 'day_name' => ['Pierwszy', '']]);
$createdId = (int)db_val("SELECT id FROM events WHERE name = 'Nazwane'");
ok(db_val("SELECT day_name FROM event_days WHERE event_id = $createdId AND day_index = 1") === 'Pierwszy',
   'a supplied name is stored');
/* Stored NULL rather than '' so "no label" is one value in the column. */
ok(db_val("SELECT day_name FROM event_days WHERE event_id = $createdId AND day_index = 2") === null,
   'and an empty one is stored as NULL, not an empty string');

section('editing a day');
$editDayId = (int)db_val("SELECT id FROM event_days WHERE event_id = $createdId AND day_index = 1");
$editForm = tg_get($adminId, 'admin.php', ['tab' => 'archive', 'event' => $createdId, 'day' => $editDayId]);
ok(strpos($editForm, 'value="day_update"') !== false, 'the row becomes an edit form');
ok(strpos($editForm, 'name="day_name"') !== false, 'with a name field while the feature is on');

tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $createdId],
        ['action' => 'day_update', 'event' => $createdId, 'day' => $editDayId,
         'day_date' => '2026-11-05', 'day_start' => '09:00', 'day_end' => '23:00',
         'day_name' => 'Zmieniony']);
$edited = db_one("SELECT * FROM event_days WHERE id = $editDayId");
ok($edited['day_date'] === '2026-11-05' && $edited['start_time'] === '09:00'
   && $edited['end_time'] === '23:00', 'date and hours are updated');
ok($edited['day_name'] === 'Zmieniony', 'as is the name');
/* Moving a day past its neighbour has to reorder the indexes. */
ok((int)$edited['day_index'] === 2, 'and moving it past another day renumbers both');

section('the guards on editing');
tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $createdId],
        ['action' => 'day_update', 'event' => $createdId, 'day' => $editDayId,
         'day_date' => '2026-11-02', 'day_start' => '09:00', 'day_end' => '23:00']);
ok(db_val("SELECT day_date FROM event_days WHERE id = $editDayId") === '2026-11-05',
   'moving a day onto another day\'s date is refused');
tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $createdId],
        ['action' => 'day_update', 'event' => $createdId, 'day' => $editDayId,
         'day_date' => 'bogus', 'day_start' => '09:00', 'day_end' => '23:00']);
ok(db_val("SELECT day_date FROM event_days WHERE id = $editDayId") === '2026-11-05', 'as is a malformed date');

/* An admin who switched names off must not blank existing labels just by
 * saving a day's times. */
tg_set_opt('use_day_names', '0');
options_load();
tg_page($adminId, 'admin.php', ['tab' => 'archive', 'event' => $createdId],
        ['action' => 'day_update', 'event' => $createdId, 'day' => $editDayId,
         'day_date' => '2026-11-05', 'day_start' => '08:00', 'day_end' => '23:00', 'day_name' => '']);
ok(db_val("SELECT day_name FROM event_days WHERE id = $editDayId") === 'Zmieniony',
   'with names off, saving a day leaves its stored name alone');
ok(db_val("SELECT start_time FROM event_days WHERE id = $editDayId") === '08:00',
   'while the times still save');
tg_set_opt('use_day_names', '1');
options_load();

section('the new settings are on the Appearance group');
$apScreen = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($apScreen, 'name="use_day_names"') !== false, 'the day-names toggle is there');
ok(strpos($apScreen, 'name="day_tab_format"') !== false, 'and the layout picker');
$pl3 = require TG_APP_ROOT . '/languages/pl.php';
$en3 = require TG_APP_ROOT . '/languages/en.php';
foreach (array_merge(['opt_use_day_names', 'opt_day_tab_format', 'newevent_day_name',
                      'events_day_edit', 'days_updated'],
                     array_map(function ($f) { return 'opt_day_tab_format_' . $f; }, day_tab_formats())) as $k) {
    ok(!empty($pl3[$k]) && !empty($en3[$k]), "'$k' is defined in pl and en");
}

section('purging an event takes its log with it');
/* The foreign key is ON DELETE SET NULL, so without an explicit delete every
 * game_add and signup from a purged event would land in the SYSTEM log —
 * entries about an event that no longer exists, mixed into site history. That
 * was invisible while event_id NULL just meant "orphaned"; it matters now that
 * NULL is the system scope. */
db_run('DELETE FROM logs');
db_run("INSERT INTO events (name,num_days,access_token,is_deleted,is_archived)
        VALUES ('DoSkasowania',1,'tokpurge',1,1)");
$purgeEvent = (int)db()->lastInsertId();
foreach (['game_add', 'signup', 'poll_vote', 'comment_add'] as $a) {
    db_run("INSERT INTO logs (event_id,action,detail,created_at)
            VALUES (?,?,'x',datetime('now'))", [$purgeEvent, $a]);
}
db_run("INSERT INTO logs (event_id,action,detail,created_at)
        VALUES (NULL,'options_save','x',datetime('now'))");
tg_set_opt('public_archives', '1');
options_load();

tg_page($adminId, 'admin.php', ['tab' => 'archive'], ['action' => 'purge', 'event' => $purgeEvent]);
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE event_id = $purgeEvent") === 0,
   "the event's entries are deleted, not orphaned");
/* Nothing from the event may reappear under System. */
$strays = db_all("SELECT action FROM logs WHERE event_id IS NULL
                  AND action IN ('game_add','signup','poll_vote','comment_add')");
ok(count($strays) === 0, 'and none of them leak into the system log');
/* The site-level entry that was already there is untouched. */
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'options_save'") === 1,
   'while genuine system history is left alone');
/* One line survives: an event being destroyed is site history worth keeping,
 * even though its contents are not. */
$note = db_one("SELECT detail, event_id FROM logs WHERE action = 'event_purge'");
ok($note !== null, 'a summary line records the purge');
ok($note['event_id'] === null, 'filed under System, since its event is gone');
ok(strpos((string)$note['detail'], 'DoSkasowania') !== false, 'naming the event');
ok(preg_match('/\b4\b/', (string)$note['detail']) === 1, 'and how many entries went with it');

section('a brought-back event gets its tab back');
/* THE BUG: the tab list used to select "events whose last day is yesterday or
 * later". That was the whole definition of "still running" before anything
 * else retired an event. Two features made it wrong:
 *   - auto_archive_days retires finished events explicitly; and
 *   - an admin can bring an archived event BACK, which clears is_archived but
 *     cannot move its dates forward.
 * So a brought-back event was active in the admin panel, reachable from the
 * archive page, selectable by current_event() as THE event — and had no tab.
 * The page could land on an event the tab strip did not contain. */
tg_set_opt('public_archives', '1');
options_load();
db_run('UPDATE events SET is_archived = 1');

$bbMk = function ($name, $date, $archived = 0) {
    db_run('INSERT INTO events (name, num_days, access_token, is_archived) VALUES (?,1,?,?)',
           [$name, bin2hex(random_bytes(8)), $archived]);
    $id = (int)db()->lastInsertId();
    if ($date !== null) {
        db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time) VALUES (?,1,?,'16:00','23:00')",
               [$id, $date]);
    }
    return $id;
};

$bbOld  = $bbMk('BbMarcowe', date('Y-m-d', strtotime('-40 days')), 1);
$bbNext = $bbMk('BbSierpniowe', date('Y-m-d', strtotime('+5 days')));

$bbNames = array_column(events_active(), 'name');
ok(!in_array('BbMarcowe', $bbNames, true), 'while archived, the old event has no tab');

// The admin brings it back.
db_run('UPDATE events SET is_archived = 0 WHERE id = ?', [$bbOld]);
$bbNames = array_column(events_active(), 'name');
ok(in_array('BbMarcowe', $bbNames, true), 'once active again it appears in the tab list');
ok(strpos(tg_get(0, 'index.php', []), 'BbMarcowe') !== false, 'and renders on the page');
/* Its dates are still in the past — which is the point. Nothing about being
 * over should matter once an admin has deliberately reopened it. */
ok(in_array('BbSierpniowe', $bbNames, true), 'without hiding the genuinely upcoming one');

section('the first tab is always the event the page lands on');
/* events_active() and current_event() have to agree, or the front page shows
 * one event with another highlighted first. */
/* In a FRESH process: current_event() memoises in a static, and earlier
 * sections of this file have already populated it, so an in-process call here
 * would compare against a stale answer and pass or fail for the wrong reason. */
$bbFirstMatches = 'require_once ' . var_export(TG_APP_ROOT . '/inc/events.php', true) . ';'
    . ' echo (int)(events_active()[0]["id"] ?? -1) === (int)(current_event()["id"] ?? -2) ? "yes" : "no";';
ok(tg_eval($bbFirstMatches) === 'yes', 'the first tab is current_event()');

/* An event with no days yet must not jump the queue. SQLite sorts NULL FIRST
 * under a plain ASC, so a dateless draft would have led the tabs while
 * current_event() put it last — masked until now only because the old date
 * filter excluded dateless events outright. */
$bbDraft = $bbMk('BbDraft', null);
$bbNames = array_column(events_active(), 'name');
ok(end($bbNames) === 'BbDraft', 'an event with no dates sorts last, not first');
ok(tg_eval($bbFirstMatches) === 'yes', 'so the first tab still matches');

section('active means active: archived and deleted stay out');
$bbDel = $bbMk('BbDeleted', date('Y-m-d', strtotime('+2 days')));
db_run('UPDATE events SET is_deleted = 1 WHERE id = ?', [$bbDel]);
$bbNames = array_column(events_active(), 'name');
ok(!in_array('BbDeleted', $bbNames, true), 'a deleted event has no tab');
db_run('UPDATE events SET is_archived = 1 WHERE id = ?', [$bbOld]);
ok(!in_array('BbMarcowe', array_column(events_active(), 'name'), true),
   'and archiving it again removes the tab');

section('bringing back an event the sweep would re-archive says so');
/* Two features that did not know about each other: auto_archive_days sweeps on
 * date, and an admin can un-archive by hand. Un-archiving an event older than
 * the threshold SUCCEEDS and is then undone by the very next visitor's page
 * load — the admin saw "saved", reloaded, and the event was gone again with
 * nothing on screen to explain it. */
tg_set_opt('public_archives', '1');
tg_set_opt('auto_archive_days', '7');
tg_set_opt('default_language', 'en');
options_load();
db_run('UPDATE events SET is_archived = 1, is_deleted = 1');
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('aa@t.pl','x','Aa',1)");
$aaAdmin = (int)db()->lastInsertId();

$aaMk = function ($name, $date, $archived = 1) {
    db_run('INSERT INTO events (name, num_days, access_token, is_archived) VALUES (?,1,?,?)',
           [$name, bin2hex(random_bytes(8)), $archived]);
    $id = (int)db()->lastInsertId();
    if ($date !== null) {
        db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time) VALUES (?,1,?,'16:00','23:00')",
               [$id, $date]);
    }
    return $id;
};
$aaUnarchive = function ($id) use ($aaAdmin) {
    return tg_page($aaAdmin, 'admin.php', ['tab' => 'archive'], ['action' => 'unarchive', 'event' => $id]);
};

$aaOld    = $aaMk('AaStare',   date('Y-m-d', strtotime('-40 days')));
$aaRecent = $aaMk('AaWczoraj', date('Y-m-d', strtotime('-2 days')));
$aaNoDays = $aaMk('AaBezdat',  null);

$aaFlash = $aaUnarchive($aaOld);
ok(strpos($aaFlash, 'will hide it again') !== false, 'un-archiving a past-threshold event warns');
ok(strpos($aaFlash, 'msg-warn') !== false, 'and the banner is a warning, not a green success');
ok(strpos($aaFlash, '7 days') !== false, 'naming the threshold actually configured');
/* The warning has to be TRUE, so prove the sweep really does take it back. */
tg_get(0, 'index.php', []);
ok((int)db_val('SELECT is_archived FROM events WHERE id = ?', [$aaOld]) === 1,
   'and the next page view really does re-archive it');

$aaFlash = $aaUnarchive($aaRecent);
ok(strpos($aaFlash, 'will hide it again') === false, 'an event inside the threshold is not warned about');
tg_get(0, 'index.php', []);
ok((int)db_val('SELECT is_archived FROM events WHERE id = ?', [$aaRecent]) === 0, 'and it stays active');

/* The sweep skips events with no days (its IS NOT NULL guard), so warning
 * about one would be a lie. */
$aaFlash = $aaUnarchive($aaNoDays);
ok(strpos($aaFlash, 'will hide it again') === false, 'an event with no dates is not warned about');
tg_get(0, 'index.php', []);
ok((int)db_val('SELECT is_archived FROM events WHERE id = ?', [$aaNoDays]) === 0, 'and it stays active too');

section('the warning appears before the click, not only after');
db_run('UPDATE events SET is_archived = 1 WHERE id IN (?,?)', [$aaOld, $aaRecent]);
/* Earlier sections leave plenty of events behind and the list paginates, so
 * page 1 is not where these rows are. Walk the pages until the row turns up
 * rather than asserting against whichever page happens to load first. */
$aaFindRow = function ($name) use ($aaAdmin) {
    for ($page = 1; $page <= 12; $page++) {
        $html = tg_get($aaAdmin, 'admin.php', ['tab' => 'archive', 'page' => $page]);
        preg_match_all('#<tr[^>]*>(.*?)</tr>#s', $html, $m);
        foreach ($m[1] as $tr) {
            if (preg_match('/>\s*' . preg_quote($name, '/') . '\s*</', $tr)) return $tr;
        }
    }
    return null;
};
$aaRowMarked = function ($name) use ($aaFindRow) {
    $tr = $aaFindRow($name);
    return $tr === null ? null : strpos($tr, 'btn-caution') !== false;
};
ok($aaRowMarked('AaStare') === true, 'the affected row is flagged in the list');
ok($aaRowMarked('AaWczoraj') === false, 'a row inside the threshold is not');
ok(strpos((string)$aaFindRow('AaStare'), 'will archive it again') !== false, 'with a hint explaining why');

/* With the sweep off there is nothing to warn about — the marker must not
 * become permanent decoration. */
tg_set_opt('auto_archive_days', '0');
options_load();
ok($aaRowMarked('AaStare') === false, 'no marker at all when automatic archiving is switched off');
ok(strpos($aaUnarchive($aaOld), 'will hide it again') === false, 'and no warning either');

section('the same warning covers creating and editing, not just un-archiving');
/* Un-archiving an old event is rare. Creating a back-dated TEST event while
 * trying the archive out is not — and that path was worse: the admin was
 * redirected to index.php, whose page load runs the sweep, so the event they
 * had just made was archived before they ever saw it and the front page showed
 * something else entirely. */
tg_set_opt('public_archives', '1');
tg_set_opt('auto_archive_days', '7');
tg_set_opt('default_language', 'en');
options_load();
db_run('UPDATE events SET is_archived = 1, is_deleted = 1');
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('ac@t.pl','x','Ac',1)");
$acAdmin = (int)db()->lastInsertId();
$acPast = date('Y-m-d', strtotime('-30 days'));
$acSoon = date('Y-m-d', strtotime('+5 days'));

$acCreate = function ($name, $date) use ($acAdmin) {
    return tg_page($acAdmin, 'admin.php', ['tab' => 'new_event'],
        ['action' => 'create', 'name' => $name, 'num_days' => 1, 'stage' => 'days',
         'day_date' => [$date], 'day_start' => ['16:00'], 'day_end' => ['23:00'], 'day_name' => ['']]);
};

$acCreate('AcWsteczne', $acPast);
ok((int)db_val("SELECT COUNT(*) FROM events WHERE name='AcWsteczne'") === 1, 'a back-dated event is still created');
/* Proof the admin was NOT sent to index.php: that page runs the sweep, so
 * arriving there would have left the event archived. */
ok((int)db_val("SELECT is_archived FROM events WHERE name='AcWsteczne'") === 0,
   'and is not swept away before the admin sees it');

$acWarn = tg_get($acAdmin, 'admin.php', ['tab' => 'archive', 'warn' => 'autoarchive']);
ok(strpos($acWarn, 'will hide it on the next front page view') !== false,
   'the archive tab carries the creation warning');
ok(strpos($acWarn, 'msg-warn') !== false, 'styled as a warning');
ok(strpos($acWarn, '7 days') !== false, 'naming the configured threshold');

/* A normal event must not be diverted or warned about. */
$acCreate('AcPrzyszle', $acSoon);
$acFuture = (int)db_val("SELECT id FROM events WHERE name='AcPrzyszle'");
ok($acFuture > 0, 'a normally dated event is created too');
ok(strpos(tg_get($acAdmin, 'admin.php', ['tab' => 'archive']), 'msg-warn') === false,
   'with no warning anywhere');

section('editing days into the past warns as well');
$acDay = (int)db_val('SELECT id FROM event_days WHERE event_id = ?', [$acFuture]);
$acEdit = function ($date) use ($acAdmin, $acFuture, $acDay) {
    return tg_page($acAdmin, 'admin.php', ['tab' => 'archive', 'event' => $acFuture],
        ['action' => 'day_update', 'event' => $acFuture, 'day' => $acDay,
         'day_date' => $date, 'day_start' => '16:00', 'day_end' => '23:00', 'day_name' => '']);
};
ok(strpos($acEdit($acPast), 'will hide it again') !== false, 'moving a day into the past warns');
ok(strpos($acEdit($acSoon), 'will hide it again') === false, 'moving it back does not');

/* An ARCHIVED event edited in place must not warn: it is already archived, so
 * there is no disappearance to explain. */
db_run('UPDATE events SET is_archived = 1 WHERE id = ?', [$acFuture]);
ok(strpos($acEdit($acPast), 'will hide it again') === false,
   'editing an already-archived event says nothing');

/* And nothing at all once the sweep is off. */
db_run('UPDATE events SET is_archived = 0 WHERE id = ?', [$acFuture]);
tg_set_opt('auto_archive_days', '0');
options_load();
ok(strpos($acEdit($acPast), 'will hide it again') === false, 'no warning with automatic archiving off');

section('an event can nominate the day it opens on');
/* Once a multi-day event is under way the first day is rarely the interesting
 * one, and with enough days the tab for "today" may be off-screen. Nominating a
 * day fixes both: it opens there, and the strip scrolls that tab into view
 * (initTabScroll centres whichever tab is active). */
db_run('UPDATE events SET is_archived = 1');
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('HlEvent',5,'hltok')");
$hlEvent = (int)db()->lastInsertId();
for ($hlD = 1; $hlD <= 5; $hlD++) {
    db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
            VALUES ($hlEvent,$hlD,'" . date('Y-m-d', strtotime("+$hlD days")) . "','16:00','23:00')");
}
$hlActive = function ($html) {
    return preg_match('#<a class="day-tab day-tab-active"[^>]*href="[^"]*day=(\d+)#', $html, $m)
        ? (int)$m[1] : 0;
};

/* Nothing nominated: unchanged behaviour, the first day. */
ok($hlActive(tg_get(0, 'index.php', [])) === 1, 'with none set, the first day opens as before');
ok($hlActive(tg_get(0, 'index.php', ['day' => 3])) === 3, 'and an explicit ?day= still wins');

db_run('UPDATE events SET highlight_day = 4 WHERE id = ?', [$hlEvent]);
ok($hlActive(tg_get(0, 'index.php', [])) === 4, 'once set, that day opens instead');
/* THE IMPORTANT ONE: a link, a bookmark or a clicked tab names its day, and
 * must land exactly there — otherwise sharing "come on day 2" silently sends
 * people to day 4. */
ok($hlActive(tg_get(0, 'index.php', ['day' => 2])) === 2, 'while an explicit day still overrides it');

/* Stored as a day_index, so shortening an event can leave it pointing past the
 * end. Re-checked against the days that exist rather than trusted, or the page
 * would try to open a day that is gone. */
db_run('UPDATE events SET highlight_day = 9 WHERE id = ?', [$hlEvent]);
ok($hlActive(tg_get(0, 'index.php', [])) === 1, 'a stale index falls back to the first day');
db_run('UPDATE events SET highlight_day = NULL WHERE id = ?', [$hlEvent]);

section('setting it from the event edit screen');
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('hladm@t.pl','x','HlAdm',1)");
$hlAdmin = (int)db()->lastInsertId();

$hlEdit = tg_get($hlAdmin, 'admin.php', ['tab' => 'archive', 'event' => $hlEvent]);
ok(strpos($hlEdit, 'name="highlight_day"') !== false, 'the edit screen offers the choice');
/* One option per day plus "first day", so the list is complete and the default
 * is reachable again after choosing one. */
ok(substr_count($hlEdit, '<option value="') === 6, 'listing every day plus the default');

tg_page($hlAdmin, 'admin.php', ['tab' => 'archive', 'event' => $hlEvent],
        ['event' => $hlEvent, 'action' => 'highlight', 'highlight_day' => '3']);
ok((int)db_val('SELECT highlight_day FROM events WHERE id = ?', [$hlEvent]) === 3, 'choosing a day saves it');
tg_page($hlAdmin, 'admin.php', ['tab' => 'archive', 'event' => $hlEvent],
        ['event' => $hlEvent, 'action' => 'highlight', 'highlight_day' => '0']);
ok(db_val('SELECT highlight_day FROM events WHERE id = ?', [$hlEvent]) === null,
   'and choosing the default clears it again');

/* Validated on save as well as on read: a setting that appears to save but
 * silently does nothing is worse than one that refuses. */
tg_page($hlAdmin, 'admin.php', ['tab' => 'archive', 'event' => $hlEvent],
        ['event' => $hlEvent, 'action' => 'highlight', 'highlight_day' => '99']);
ok(db_val('SELECT highlight_day FROM events WHERE id = ?', [$hlEvent]) === null,
   'a day this event does not have is refused rather than stored');

/* Not offered where it could do nothing. */
db_run("INSERT INTO events (name, num_days, access_token) VALUES ('HlOneDay',1,'hltok1')");
$hlOne = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id, day_index, day_date, start_time, end_time)
        VALUES ($hlOne,1,'" . date('Y-m-d', strtotime('+1 day')) . "','16:00','23:00')");
ok(strpos(tg_get($hlAdmin, 'admin.php', ['tab' => 'archive', 'event' => $hlOne]), 'name="highlight_day"') === false,
   'a single-day event is not offered a choice it cannot use');

section('the admin event list shows when each event runs');
$hlList = tg_get($hlAdmin, 'admin.php', ['tab' => 'archive']);
ok(strpos($hlList, 'archive-row-dates') !== false, 'the dates appear under the name');
/* The same formatter the PUBLIC archive list uses, so one event reads
 * identically in both places rather than in two date formats. */
/* Compared against the events the LIST ITSELF is showing, not against one this
 * suite happens to know about: by this point the suite has created enough
 * events that a particular one need not be on page 1, and asserting on it
 * would fail for pagination reasons rather than formatting ones. */
$hlShown = events_page(max(1, min(500, opt_int('admin_per_page'))), 0, false, true);
$hlWithDates = [];
foreach ($hlShown as $hlE) {
    $hlL = event_date_label($hlE);
    if ($hlL !== '') $hlWithDates[] = $hlL;
}
ok(count($hlWithDates) > 0, 'fixture: at least one listed event has dates');
$hlMissing = [];
foreach ($hlWithDates as $hlL) {
    if (strpos($hlList, $hlL) === false) $hlMissing[] = $hlL;
}
/* Every one of them, formatted by the same helper the PUBLIC archive list uses
 * — so an event reads identically in both places rather than in two date
 * formats. */
ok(count($hlMissing) === 0,
   'each is rendered with the shared event_date_label() formatter (' . implode(' ', $hlMissing) . ')');
/* A multi-day event shows a range, not just its first date. */
$hlMulti = event_date_label(db_one("SELECT e.*,
        (SELECT MIN(day_date) FROM event_days d WHERE d.event_id = e.id) AS date_from,
        (SELECT MAX(day_date) FROM event_days d WHERE d.event_id = e.id) AS date_to
      FROM events e WHERE e.id = ?", [$hlEvent]));
ok(strpos($hlMulti, '–') !== false, 'and a multi-day event shows both ends');

tg_result();
