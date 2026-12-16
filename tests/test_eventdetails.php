<?php
/* The optional event presentation features: an event list as the front page,
 * per-event location details and picture, and hiding the event switcher.
 *
 * ALL FOUR OPTIONS DEFAULT OFF, so the first thing this file checks is that a
 * club which never opens the new settings sees exactly what it saw before.
 * Every other section turns on only what it is testing. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('evadm@t.pl','x','EvAdmin',1)");
$evAdmin = (int)db()->lastInsertId();

/** An active event with days, and optionally the extra details. */
function ev_make($name, $from, $days = 1, $loc = null, $addr = null, $thumb = null) {
    db_run("INSERT INTO events (name,num_days,access_token,location_name,location_address,thumbnail)
            VALUES (?,?,?,?,?,?)",
           [$name, $days, bin2hex(random_bytes(8)), $loc, $addr, $thumb]);
    $id = (int)db()->lastInsertId();
    for ($i = 1; $i <= $days; $i++) {
        db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES (?,?,?,'10:00','22:00')",
               [$id, $i, date('Y-m-d', strtotime($from . ' +' . ($i - 1) . ' day'))]);
    }
    return $id;
}

// Public archives on, so more than one event can be active at once.
tg_set_opt('public_archives', '1');
options_load();

$evOne = ev_make('EvFirst',  '2026-09-05', 1,
                 'Klub Alfa', "Ulica Pierwsza 1\n00-001 Warszawa", 'thumbnails/ev-one.jpg');
$evTwo = ev_make('EvSecond', '2026-09-19', 2);   // deliberately bare: no details at all

section('with every new option off, nothing changes');
ok(home_event_list_enabled() === false, 'the event list is off by default');
ok(event_details_enabled() === false, 'the extra details are off by default');
ok(event_tabs_hidden() === false, 'the tabs are shown by default');
$evHome = tg_get(0, 'index.php', []);
ok(strpos($evHome, e(t('evlist_title'))) === false, 'the front page still opens an event');
ok(strpos($evHome, 'Klub Alfa') === false, 'and shows no location, since details are off');
ok(event_details(db_one("SELECT * FROM events WHERE id = ?", [$evOne])) === [],
   'event_details() reports nothing while the feature is off');

section('the event list as a landing page');
tg_set_opt('home_event_list', '1');
options_load();
$evList = tg_get(0, 'index.php', []);
ok(strpos($evList, e(t('evlist_title'))) !== false, 'the front page is now the list');
ok(strpos($evList, 'EvFirst') !== false && strpos($evList, 'EvSecond') !== false,
   'showing both active events');
ok(strpos($evList, 'index.php?event=' . $evOne) !== false, 'each row links to its event');

section('but a named event still opens as normal');
/* The point of the option is the FRONT DOOR, not a redirect: every existing
 * link, bookmark and share token has to keep working. */
$evDirect = tg_get(0, 'index.php', ['event' => $evTwo]);
ok(strpos($evDirect, e(t('evlist_title'))) === false, '?event= opens the event, not the list');
ok(strpos($evDirect, 'EvSecond') !== false, 'and it is the event asked for');
$evTok = db_val("SELECT access_token FROM events WHERE id = ?", [$evTwo]);
ok(strpos(tg_get(0, 'index.php', ['e' => $evTok]), e(t('evlist_title'))) === false,
   'a share token opens its event too');

section('the details appear once they are switched on');
tg_set_opt('event_details', '1');
options_load();
$evList2 = tg_get(0, 'index.php', []);
ok(strpos($evList2, 'Klub Alfa') !== false, 'the location name is on the list');
ok(strpos($evList2, 'Ulica Pierwsza 1') !== false, 'and so is the address');
ok(strpos($evList2, 'thumbnails/ev-one.jpg') !== false, 'and the picture');

section('a multi-line address keeps its lines, and is still escaped');
/* nl2br(e($x)), never e(nl2br($x)): the second would let typed markup through. */
db_run("UPDATE events SET location_address = ? WHERE id = ?",
       ["<b>Line one</b>\nLine two", $evOne]);
$evEsc = tg_get(0, 'index.php', []);
ok(strpos($evEsc, '<br') !== false, 'the newline became a line break');
ok(strpos($evEsc, '<b>Line one</b>') === false, 'but the typed tag did NOT become markup');
ok(strpos($evEsc, '&lt;b&gt;Line one&lt;/b&gt;') !== false, 'it is shown as text');
db_run("UPDATE events SET location_address = ? WHERE id = ?",
       ["Ulica Pierwsza 1\n00-001 Warszawa", $evOne]);

section('an event with no details fills nothing in');
ok(event_details(db_one("SELECT * FROM events WHERE id = ?", [$evTwo])) === [],
   'a bare event reports no details even with the feature on');

section('the details reach the event tabs');
$evTabs = tg_get(0, 'index.php', ['event' => $evOne]);
ok(strpos($evTabs, 'event-tab') !== false, 'the switcher is there');
ok(strpos($evTabs, 'Klub Alfa') !== false, 'carrying the location name');
ok(strpos($evTabs, 'event-tab-thumb') !== false, 'and the picture');

section('hiding the tabs removes the bar entirely');
tg_set_opt('hide_event_tabs', '1');
options_load();
$evNoTabs = tg_get(0, 'index.php', ['event' => $evOne]);
ok(strpos($evNoTabs, 'event-tabs') === false, 'the switcher bar is gone');
ok(strpos($evNoTabs, 'EvFirst') !== false, 'while the event itself still renders');
tg_set_opt('hide_event_tabs', '0');
options_load();

section('the calendar shows the name and location, but no picture or address');
/* A calendar cell is a few characters wide, so only the two short lines. */
$evCal = tg_get(0, 'calendar.php', ['y' => 2026, 'm' => 9]);
ok(strpos($evCal, 'EvFirst') !== false, 'the event is on the calendar');
ok(strpos($evCal, 'cal-ev-loc') !== false, 'with a location line');
ok(strpos($evCal, 'Klub Alfa') !== false, 'naming the place');
ok(strpos($evCal, 'thumbnails/ev-one.jpg') === false, 'but no picture in a calendar cell');
ok(strpos($evCal, 'Ulica Pierwsza') === false, 'and no address either');

section('an admin can edit the details, and clearing works');
tg_page($evAdmin, 'admin.php', ['tab' => 'archive', 'event' => $evTwo],
        ['action' => 'rename', 'event' => $evTwo, 'name' => 'EvSecond',
         'location_name' => 'Klub Beta', 'location_address' => "Druga 2\n00-002 Kraków"]);
$evRow = db_one("SELECT * FROM events WHERE id = ?", [$evTwo]);
ok($evRow['location_name'] === 'Klub Beta', 'the location name is saved');
ok($evRow['location_address'] === "Druga 2\n00-002 Kraków", 'the address keeps its newline');
tg_page($evAdmin, 'admin.php', ['tab' => 'archive', 'event' => $evTwo],
        ['action' => 'rename', 'event' => $evTwo, 'name' => 'EvSecond',
         'location_name' => '', 'location_address' => '']);
ok(db_val("SELECT location_name FROM events WHERE id = ?", [$evTwo]) === null,
   'clearing a field stores NULL, not an empty string');

section('with the feature off, an admin post does not blank what was typed');
/* The fields are not rendered then, so writing them from an absent POST would
 * quietly destroy a club's details the next time anyone renamed the event. */
db_run("UPDATE events SET location_name = 'Klub Gamma' WHERE id = ?", [$evTwo]);
tg_set_opt('event_details', '0');
options_load();
tg_page($evAdmin, 'admin.php', ['tab' => 'archive', 'event' => $evTwo],
        ['action' => 'rename', 'event' => $evTwo, 'name' => 'EvRenamed']);
ok(db_val("SELECT name FROM events WHERE id = ?", [$evTwo]) === 'EvRenamed', 'the rename still works');
ok(db_val("SELECT location_name FROM events WHERE id = ?", [$evTwo]) === 'Klub Gamma',
   'and the location survives untouched');
tg_set_opt('event_details', '1');
options_load();

section('the public archive list shows the picture and the location');
tg_set_opt('archive_views', 'both');
options_load();
$evArch = tg_get(0, 'archive.php', []);
ok(strpos($evArch, 'EvFirst') !== false, 'the event is listed');
ok(strpos($evArch, 'thumbnails/ev-one.jpg') !== false, 'with its picture');
ok(strpos($evArch, 'Klub Alfa') !== false, 'and its location name');
/* No address here, same as the calendar — this list is scanned, not read. */
ok(strpos($evArch, 'Ulica Pierwsza') === false, 'but not the address');

section('the admin event list shows the location under the name');
$evAdminList = tg_get($evAdmin, 'admin.php', ['tab' => 'archive']);
ok(strpos($evAdminList, 'archive-row-loc') !== false, 'the location line is rendered');
ok(strpos($evAdminList, 'Klub Alfa') !== false, 'naming the place');

section('and neither shows a location while the feature is off');
/* The whole point of event_details(): one place decides, so every listing goes
 * quiet together rather than one of them being forgotten. */
tg_set_opt('event_details', '0');
options_load();
ok(strpos(tg_get(0, 'archive.php', []), 'Klub Alfa') === false,
   'the public archive list drops it');
ok(strpos(tg_get(0, 'archive.php', []), 'thumbnails/ev-one.jpg') === false,
   'and the picture with it');
ok(strpos(tg_get($evAdmin, 'admin.php', ['tab' => 'archive']), 'archive-row-loc') === false,
   'and so does the admin list');
tg_set_opt('event_details', '1');
options_load();

section('the archive holds its picture column open for events without one');
/* EvSecond has no picture, EvFirst does — so EvSecond's row needs a spacer or
 * its name starts further left and the date column zigzags. */
tg_set_opt('archive_views', 'both');
options_load();
ok(strpos(tg_get(0, 'archive.php', []), 'archive-thumb-empty') !== false,
   'a picture-less event gets a spacer when another event has one');
/* And no spacers at all when nothing on the page has a picture. */
db_run("UPDATE events SET thumbnail = NULL");
ok(strpos(tg_get(0, 'archive.php', []), 'archive-thumb-empty') === false,
   'but none are added when no event has a picture');
db_run("UPDATE events SET thumbnail = 'thumbnails/ev-one.jpg' WHERE id = ?", [$evOne]);

section('the picture column is only reserved when a picture exists');
/* A club that never uploads one should not get an empty gutter down every row
 * of its front page. */
tg_set_opt('home_event_list', '1');
options_load();
ok(strpos(tg_get(0, 'index.php', []), 'event-list-withpics') !== false,
   'with a picture present, every row reserves the column');
db_run("UPDATE events SET thumbnail = NULL");
ok(strpos(tg_get(0, 'index.php', []), 'event-list-withpics') === false,
   'with none anywhere, the column is not reserved at all');
db_run("UPDATE events SET thumbnail = 'thumbnails/ev-one.jpg' WHERE id = ?", [$evOne]);

section('the new columns migrate onto an existing database');
/* The three columns are additive and nullable, which is what the updater's
 * ADD COLUMN path can handle. Checked properly rather than assumed: a column it
 * cannot add would break every club's update, not just this feature. */
require_once TG_APP_ROOT . '/inc/update.php';
$evOld = new PDO('sqlite::memory:');
$evOld->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// The events table as it stood BEFORE this feature.
$evOld->exec("CREATE TABLE events (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL,
              num_days INTEGER NOT NULL DEFAULT 1, is_archived INTEGER NOT NULL DEFAULT 0,
              is_deleted INTEGER NOT NULL DEFAULT 0, access_token TEXT NOT NULL UNIQUE,
              created_at TEXT, archived_at TEXT, deleted_at TEXT, highlight_day INTEGER)");
$evOld->exec("INSERT INTO events (name,access_token) VALUES ('EvLegacy','legacytok')");
foreach ([['location_name', 'TEXT'], ['location_address', 'TEXT'], ['thumbnail', 'TEXT']] as [$cn, $ct]) {
    $evOld->exec(update_addcolumn_sql('events', ['name' => $cn, 'type' => $ct,
                                                 'notnull' => 0, 'dflt_value' => null]));
}
$evCols = [];
foreach ($evOld->query("PRAGMA table_info(events)") as $evC) $evCols[] = $evC['name'];
ok(in_array('location_name', $evCols, true), 'location_name is added to an old events table');
ok(in_array('location_address', $evCols, true), 'location_address too');
ok(in_array('thumbnail', $evCols, true), 'and thumbnail');
$evLegacy = $evOld->query("SELECT * FROM events WHERE name = 'EvLegacy'")->fetch(PDO::FETCH_ASSOC);
ok($evLegacy['location_name'] === null, 'an event that predates the feature has no location');
ok($evLegacy['name'] === 'EvLegacy', 'and is otherwise untouched by the migration');

tg_result();
