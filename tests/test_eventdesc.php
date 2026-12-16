<?php
/* Free text above the tables: one per event, or one per day.
 *
 * Three modes, and the interesting one is the exclusivity — an event
 * description and a day description are never both shown. Two blocks of prose
 * stacked above the tables is the thing nobody reads, and an admin switching
 * modes should not discover old text reappearing underneath the new. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/events.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('edadm@t.pl','x','EdAdmin',1)");
$edAdmin = (int)db()->lastInsertId();
db_run("INSERT INTO events (name,num_days,access_token,description) VALUES ('EdEv',2,'edtok','EdEventText')");
$edEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time,description)
        VALUES ($edEvent,1,'2026-11-14','10:00','22:00','EdDayOneText')");
$edDay1 = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time,description)
        VALUES ($edEvent,2,'2026-11-15','10:00','22:00','EdDayTwoText')");
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($edEvent,$edDay1,1)");

$edEvRow  = db_one("SELECT * FROM events WHERE id = ?", [$edEvent]);
$edDayRow = db_one("SELECT * FROM event_days WHERE id = ?", [$edDay1]);

section('off by default, and nothing is shown');
ok(event_description_mode() === 'off', 'the default mode is off');
ok(event_description($edEvRow, $edDayRow) === '', 'no description even though both are filled in');
$edPage = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($edPage, 'EdEventText') === false, 'the event text is not on the page');
ok(strpos($edPage, 'EdDayOneText') === false, 'nor the day text');

section('event mode shows the event text on every day');
tg_set_opt('event_description_mode', 'event');
options_load();
ok(event_description($edEvRow, $edDayRow) === 'EdEventText', 'the event text is chosen');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'EdEventText') !== false, 'and reaches the page');
ok(strpos(tg_get(0, 'index.php', ['day' => 2]), 'EdEventText') !== false, 'on the second day too');
/* NEVER BOTH — the day's own text is ignored in this mode, even though it is
 * sitting right there in the database. */
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'EdDayOneText') === false,
   'while the day text stays hidden');

section('day mode shows each day its own');
tg_set_opt('event_description_mode', 'day');
options_load();
ok(event_description($edEvRow, $edDayRow) === 'EdDayOneText', 'the day text is chosen');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'EdDayOneText') !== false, 'day one shows its own');
ok(strpos(tg_get(0, 'index.php', ['day' => 2]), 'EdDayTwoText') !== false, 'day two shows a different one');
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'EdEventText') === false,
   'and the event text stays hidden this time');

section('an empty description shows nothing at all');
/* Not an empty box with a border round it. */
db_run("UPDATE event_days SET description = NULL WHERE id = ?", [$edDay1]);
ok(strpos(tg_get(0, 'index.php', ['day' => 1]), 'event-desc') === false,
   'no block is drawn when there is nothing to say');
db_run("UPDATE event_days SET description = 'EdDayOneText' WHERE id = ?", [$edDay1]);

section('line breaks survive, typed markup does not');
/* nl2br(e($x)), never e(nl2br($x)): the second would let typed tags through. */
db_run("UPDATE event_days SET description = ? WHERE id = ?",
       ["Line one\n<b>Line two</b>", $edDay1]);
$edEsc = tg_get(0, 'index.php', ['day' => 1]);
ok(strpos($edEsc, '<br') !== false, 'the newline became a line break');
ok(strpos($edEsc, '<b>Line two</b>') === false, 'the typed tag did NOT become markup');
ok(strpos($edEsc, '&lt;b&gt;') !== false, 'it is shown as text');
db_run("UPDATE event_days SET description = 'EdDayOneText' WHERE id = ?", [$edDay1]);

section('the admin form offers the box in the right place');
tg_set_opt('event_description_mode', 'event');
options_load();
$edForm = tg_get($edAdmin, 'admin.php', ['tab' => 'archive', 'event' => $edEvent]);
ok(substr_count($edForm, 'name="description"') === 1, 'event mode: one box, on the event');
tg_set_opt('event_description_mode', 'day');
options_load();
$edForm = tg_get($edAdmin, 'admin.php', ['tab' => 'archive', 'event' => $edEvent]);
/* The add-a-day form carries one; the per-day boxes appear inside the row that
 * is being edited, since a day row only turns into a form when opened. */
ok(strpos($edForm, 'name="description"') !== false, 'day mode: the add-a-day form offers one');
ok(strpos($edForm, 'id="ev_desc"') === false, 'and the EVENT box is gone in this mode');
$edDayForm = tg_get($edAdmin, 'admin.php',
                    ['tab' => 'archive', 'event' => $edEvent, 'day' => $edDay1]);
ok(strpos($edDayForm, 'id="ed_desc"') !== false, 'and an opened day row has its own');
ok(strpos($edDayForm, 'EdDayOneText') !== false, 'prefilled with what is stored');
tg_set_opt('event_description_mode', 'off');
options_load();
$edForm = tg_get($edAdmin, 'admin.php', ['tab' => 'archive', 'event' => $edEvent]);
ok(strpos($edForm, 'name="description"') === false, 'off: no box anywhere');

section('saving, and not blanking what another mode wrote');
tg_set_opt('event_description_mode', 'event');
options_load();
tg_page($edAdmin, 'admin.php', ['tab' => 'archive', 'event' => $edEvent],
        ['action' => 'rename', 'event' => $edEvent, 'name' => 'EdEv', 'description' => 'EdNewEventText']);
ok(db_val("SELECT description FROM events WHERE id = ?", [$edEvent]) === 'EdNewEventText',
   'the event description saves');
/* With the mode off the box is not rendered, so writing from an absent POST
 * would quietly destroy it the next time anyone renamed the event. */
tg_set_opt('event_description_mode', 'off');
options_load();
tg_page($edAdmin, 'admin.php', ['tab' => 'archive', 'event' => $edEvent],
        ['action' => 'rename', 'event' => $edEvent, 'name' => 'EdRenamed']);
ok(db_val("SELECT description FROM events WHERE id = ?", [$edEvent]) === 'EdNewEventText',
   'and survives a rename while the mode is off');
/* Same for a day, through the day form. */
tg_set_opt('event_description_mode', 'day');
options_load();
tg_page($edAdmin, 'admin.php', ['tab' => 'archive', 'event' => $edEvent],
        ['action' => 'day_update', 'event' => $edEvent, 'day' => $edDay1,
         'day_date' => '2026-11-14', 'day_start' => '10:00', 'day_end' => '22:00',
         'description' => 'EdNewDayText']);
ok(db_val("SELECT description FROM event_days WHERE id = ?", [$edDay1]) === 'EdNewDayText',
   'the day description saves');

section('a new day can be described as it is added');
tg_page($edAdmin, 'admin.php', ['tab' => 'archive', 'event' => $edEvent],
        ['action' => 'day_add', 'event' => $edEvent, 'day_date' => '2026-11-16',
         'day_start' => '10:00', 'day_end' => '22:00', 'description' => 'EdThirdDay']);
ok(db_val("SELECT description FROM event_days WHERE event_id = ? AND day_date = '2026-11-16'", [$edEvent])
   === 'EdThirdDay', 'and the text arrives with it');
/* And is ignored when the mode is off, like every other gated field. */
tg_set_opt('event_description_mode', 'off');
options_load();
tg_page($edAdmin, 'admin.php', ['tab' => 'archive', 'event' => $edEvent],
        ['action' => 'day_add', 'event' => $edEvent, 'day_date' => '2026-11-17',
         'day_start' => '10:00', 'day_end' => '22:00', 'description' => 'EdSneaky']);
ok(db_val("SELECT description FROM event_days WHERE event_id = ? AND day_date = '2026-11-17'", [$edEvent])
   === null, 'a posted description is dropped while the mode is off');

section('the new columns migrate onto an existing database');
require_once TG_APP_ROOT . '/inc/update.php';
$edOld = new PDO('sqlite::memory:');
$edOld->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$edOld->exec("CREATE TABLE event_days (id INTEGER PRIMARY KEY AUTOINCREMENT, event_id INTEGER NOT NULL,
              day_index INTEGER NOT NULL, day_date TEXT, day_name TEXT,
              start_time TEXT NOT NULL, end_time TEXT NOT NULL)");
$edOld->exec("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
              VALUES (1,1,'2026-01-01','10:00','22:00')");
$edOld->exec(update_addcolumn_sql('event_days', ['name' => 'description', 'type' => 'TEXT',
                                                 'notnull' => 0, 'dflt_value' => null]));
$edCols = [];
foreach ($edOld->query("PRAGMA table_info(event_days)") as $edC) $edCols[] = $edC['name'];
ok(in_array('description', $edCols, true), 'description is added to an old event_days table');
$edLegacy = $edOld->query("SELECT * FROM event_days LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok($edLegacy['description'] === null, 'a day that predates the feature simply has none');
ok($edLegacy['day_date'] === '2026-01-01', 'and is otherwise untouched');

section('the description is readable on every theme');
/* It sits OUTSIDE the cards, directly on the page, and set a background without
 * a text colour — so it inherited whatever colour surrounded it. On schematic
 * (both) and imperial that is the pale text meant for their dark board, laid on
 * their light paper surface: white on cream. A surface must set its own text
 * colour, and the one that goes with --surface-2 is --text. */
$edCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\.event-desc\s*\{[^}]*background:\s*var\(--surface-2\)[^}]*color:\s*var\(--text\)/s', $edCss) === 1,
   'the block sets its text colour alongside its background');
/* And no theme undoes that by setting a light colour of its own on it. */
foreach (['schematic', 'schematic-compact', 'imperial'] as $edT) {
    $edThemeCss = file_get_contents(TG_APP_ROOT . '/templates/' . $edT . '/css/style.css');
    ok(strpos($edThemeCss, '.event-desc') === false || preg_match('/\.event-desc[^{]*\{[^}]*color:/s', $edThemeCss) === 0,
       $edT . ' does not override it');
}

tg_result();
