<?php
/* Creating an event as a COPY of an existing one: the form is pre-filled with
 * its name, day count, hours, day names, place, description and picture —
 * only the dates are left for the admin — and nothing else (games, tables,
 * sign-ups) comes along. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();

tg_set_opt('event_details', '1');
tg_set_opt('use_day_names', '1');
tg_set_opt('public_archives', '1');     // keep the source open; archiving is not under test
tg_set_opt('event_description_mode', 'event');
options_load();

// The source: two days with their own hours, names and descriptions.
db_run("INSERT INTO events (name,num_days,access_token,location_name,location_address,thumbnail,description,highlight_day)
        VALUES ('Planszówki w Markach',2,'tok1','Klubokawiarnia','ul. Główna 1\nMarki','thumbnails/t_abc123.jpg',
                'Przynieście własne gry!',2)");
$srcId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,day_name,start_time,end_time,description)
        VALUES ($srcId,1,'2026-09-12','Sobota','16:00','23:30','Turniej Carcassonne'),
               ($srcId,2,'2026-09-13','Niedziela','12:00','20:00','Dzień rodzinny')");
$srcDay1 = (int)db_val("SELECT id FROM event_days WHERE event_id=$srcId AND day_index=1");
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($srcId,$srcDay1,1)");
$srcTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,explain_rules,weight)
        VALUES ($srcTable,$srcId,$srcDay1,'Azul',4,'17:00',45,0,2)");

section('the picker lists existing events, and the events list links to it');
$s1 = tg_get($adminId, 'admin.php', ['tab' => 'new_event']);
ok(strpos($s1, 'name="copy"') !== false, 'screen 1 has a copy-from picker');
ok(strpos($s1, 'value="' . $srcId . '"') !== false && strpos($s1, 'Planszówki w Markach (2026-09-12)') !== false,
   'listing the event with its first date');
$list = tg_get($adminId, 'admin.php', ['tab' => 'archive']);
ok(strpos($list, 'admin.php?tab=new_event&amp;copy=' . $srcId) !== false, 'each event row has a Copy link');

section('?copy= pre-fills screen 1');
$c1 = tg_get($adminId, 'admin.php', ['tab' => 'new_event', 'copy' => $srcId]);
ok(strpos($c1, 'id="ev_name" name="name" value="Planszówki w Markach"') !== false, 'the name');
ok(preg_match('#name="num_days"[^>]*value="2"#', $c1) === 1, 'the number of days');
ok(strpos($c1, 'value="Klubokawiarnia"') !== false, 'the place name');
ok(strpos($c1, "ul. Główna 1\nMarki</textarea>") !== false, 'the address');
ok(strpos($c1, 'Przynieście własne gry!</textarea>') !== false, 'the description');
ok(strpos($c1, 'name="thumbnail" value="thumbnails/t_abc123.jpg"') !== false, 'the picture, carried hidden');
ok(strpos($c1, 'src="thumbnails/t_abc123.jpg"') !== false, 'and previewed');
ok(strpos($c1, 'name="copy_from" value="' . $srcId . '"') !== false, 'the source is remembered for screen 2');
ok(strpos($c1, 'name="highlight_day" value="2"') !== false, 'so is the default day');
ok(strpos($c1, 'Planszówki w Markach') !== false && strpos($c1, 'msg-ok') !== false, 'with a note saying what was copied');

section('screen 2 pre-fills each day from the source — except the dates');
$post1 = ['stage' => 'start', 'name' => 'Planszówki w Markach #2', 'num_days' => 2, 'copy_from' => $srcId,
          'highlight_day' => 2, 'location_name' => 'Klubokawiarnia', 'location_address' => "ul. Główna 1\nMarki",
          'thumbnail' => 'thumbnails/t_abc123.jpg', 'description' => 'Przynieście własne gry!'];
$c2 = tg_page($adminId, 'admin.php', ['tab' => 'new_event'], $post1);
preg_match_all('#name="day_start\[\]" value="([0-9:]*)"#', $c2, $st);
preg_match_all('#name="day_end\[\]" value="([0-9:]*)"#', $c2, $en);
preg_match_all('#name="day_date\[\]"\s+class="day-date" data-day-index="\d+"\s+value="([^"]*)"#', $c2, $dt);
preg_match_all('#name="day_name\[\]" maxlength="100"\s+value="([^"]*)"#', $c2, $nm);
ok($st[1] === ['16:00', '12:00'], 'start hours per day (' . implode(',', $st[1]) . ')');
ok($en[1] === ['23:30', '20:00'], 'end hours per day');
ok($nm[1] === ['Sobota', 'Niedziela'], 'day names');
ok($dt[1] === ['', ''], 'the dates are left empty for the admin');
ok(strpos($c2, 'name="description" value="Przynieście własne gry!"') !== false, 'the description rides along hidden');

section('day descriptions are offered and copied in "day" mode');
tg_set_opt('event_description_mode', 'day');
$c2d = tg_page($adminId, 'admin.php', ['tab' => 'new_event'], $post1);
ok(strpos($c2d, 'Turniej Carcassonne</textarea>') !== false && strpos($c2d, 'Dzień rodzinny</textarea>') !== false,
   'each day has its description pre-filled');
$c2n = tg_page($adminId, 'admin.php', ['tab' => 'new_event'], ['stage' => 'start', 'name' => 'Puste', 'num_days' => 1]);
ok(strpos($c2n, 'name="day_desc[]"') !== false && strpos($c2n, 'Turniej') === false,
   'the field is there for a plain new event too, empty');
tg_set_opt('event_description_mode', 'event');

section('more days than the source: extra days repeat the last day\'s hours');
$c3 = tg_page($adminId, 'admin.php', ['tab' => 'new_event'], ['num_days' => 3] + $post1);
preg_match_all('#name="day_start\[\]" value="([0-9:]*)"#', $c3, $st3);
ok($st3[1] === ['16:00', '12:00', '12:00'], 'third day takes day 2\'s hours (' . implode(',', $st3[1]) . ')');

section('creating the copy stores everything, with the new dates');
tg_page($adminId, 'admin.php', ['tab' => 'new_event'], [
    'stage' => 'days', 'name' => 'Planszówki w Markach #2', 'num_days' => 2, 'copy_from' => $srcId,
    'highlight_day' => 2, 'location_name' => 'Klubokawiarnia', 'location_address' => "ul. Główna 1\nMarki",
    'thumbnail' => 'thumbnails/t_abc123.jpg', 'description' => 'Przynieście własne gry!',
    'day_date' => ['2026-10-10', '2026-10-11'], 'day_start' => ['16:00', '12:00'], 'day_end' => ['23:30', '20:00'],
    'day_name' => ['Sobota', 'Niedziela'],
]);
$new = db_one("SELECT * FROM events WHERE name = 'Planszówki w Markach #2'");
ok($new !== null, 'the event is created');
$newId = (int)($new['id'] ?? 0);
ok(($new['location_name'] ?? '') === 'Klubokawiarnia' && ($new['location_address'] ?? '') === "ul. Główna 1\nMarki",
   'with the place');
ok(($new['thumbnail'] ?? '') === 'thumbnails/t_abc123.jpg', 'the picture');
ok(($new['description'] ?? '') === 'Przynieście własne gry!', 'the description');
ok((int)($new['highlight_day'] ?? 0) === 2, 'and the default day');
$nd = db_all("SELECT * FROM event_days WHERE event_id = $newId ORDER BY day_index");
ok(count($nd) === 2 && $nd[0]['day_date'] === '2026-10-10' && $nd[1]['day_date'] === '2026-10-11', 'the NEW dates');
ok($nd[0]['start_time'] === '16:00' && $nd[1]['end_time'] === '20:00', 'the hours');
ok($nd[0]['day_name'] === 'Sobota' && $nd[1]['day_name'] === 'Niedziela', 'the day names');
ok((int)db_val("SELECT COUNT(*) FROM game_tables WHERE event_id = $newId") === 0
   && (int)db_val("SELECT COUNT(*) FROM games WHERE event_id = $newId") === 0,
   'no tables or games come along');
ok((int)db_val("SELECT COUNT(*) FROM games WHERE event_id = $srcId") === 1
   && db_val("SELECT day_date FROM event_days WHERE id = $srcDay1") === '2026-09-12',
   'and the source event is untouched');

section('day descriptions are stored in "day" mode');
tg_set_opt('event_description_mode', 'day');
tg_page($adminId, 'admin.php', ['tab' => 'new_event'], [
    'stage' => 'days', 'name' => 'Dniowe', 'num_days' => 2, 'copy_from' => $srcId,
    'day_date' => ['2026-10-17', '2026-10-18'], 'day_start' => ['16:00', '12:00'], 'day_end' => ['23:30', '20:00'],
    'day_name' => ['', ''], 'day_desc' => ['Turniej Carcassonne', ''], 'description' => 'nie w tym trybie',
]);
$dId = (int)db_val("SELECT id FROM events WHERE name = 'Dniowe'");
ok(db_val("SELECT description FROM event_days WHERE event_id = $dId AND day_index = 1") === 'Turniej Carcassonne',
   'a day description is stored');
ok(db_val("SELECT description FROM event_days WHERE event_id = $dId AND day_index = 2") === null, 'an empty one as NULL');
ok(db_val("SELECT description FROM events WHERE id = $dId") === null, 'the event description is not written outside "event" mode');
tg_set_opt('event_description_mode', 'event');

section('edge cases');
tg_page($adminId, 'admin.php', ['tab' => 'new_event'], [
    'stage' => 'days', 'name' => 'Krótsze', 'num_days' => 1, 'copy_from' => $srcId, 'highlight_day' => 2,
    'day_date' => ['2026-10-24'], 'day_start' => ['16:00'], 'day_end' => ['23:00'], 'day_name' => [''],
]);
ok(db_val("SELECT highlight_day FROM events WHERE name = 'Krótsze'") === null,
   'a copied default day past the new event\'s length is dropped');
tg_page($adminId, 'admin.php', ['tab' => 'new_event'], [
    'stage' => 'days', 'name' => 'Zły obrazek', 'num_days' => 1, 'thumbnail' => '../config.php',
    'location_name' => '', 'location_address' => '',
    'day_date' => ['2026-10-25'], 'day_start' => ['16:00'], 'day_end' => ['23:00'], 'day_name' => [''],
]);
ok(db_val("SELECT thumbnail FROM events WHERE name = 'Zły obrazek'") === null, 'a posted picture path outside thumbnails/ is refused');
tg_page($adminId, 'admin.php', ['tab' => 'new_event'], [
    'stage' => 'days', 'name' => 'Bez obrazka', 'num_days' => 1, 'thumbnail' => 'thumbnails/t_abc123.jpg', 'thumb_clear' => '1',
    'location_name' => '', 'location_address' => '',
    'day_date' => ['2026-10-26'], 'day_start' => ['16:00'], 'day_end' => ['23:00'], 'day_name' => [''],
]);
ok(db_val("SELECT thumbnail FROM events WHERE name = 'Bez obrazka'") === null, 'the copied picture can be dropped');
$bad = tg_get($adminId, 'admin.php', ['tab' => 'new_event', 'copy' => 99999]);
ok(strpos($bad, 'name="copy_from" value="0"') !== false, 'an unknown event id just gives the blank form');
tg_set_opt('event_details', '0');
$noDet = tg_get($adminId, 'admin.php', ['tab' => 'new_event', 'copy' => $srcId]);
ok(strpos($noDet, 'Klubokawiarnia') === false && strpos($noDet, 't_abc123') === false,
   'with event details switched off, the place and picture are not copied');
tg_set_opt('event_details', '1');

section('admins only');
$asUser = tg_get($alaId, 'admin.php', ['tab' => 'new_event', 'copy' => $srcId]);
ok(strpos($asUser, 'Przynieście własne gry!') === false, 'a non-admin sees none of the source event');

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['newevent_copy', 'newevent_copy_none', 'newevent_copy_load', 'newevent_copy_note',
          'newevent_copied_from', 'events_copy'] as $k) {
    ok(isset($pl[$k]) && isset($en[$k]), "$k in pl and en");
}

tg_result();
