<?php
/* Two unrelated things that arrived together.
 *
 * 1. A member closing their own account. The deletion itself is the admin
 *    path's, so what is worth pinning here is everything AROUND it: the gate,
 *    the confirmation, who may use it, and that history survives.
 *
 * 2. The retry schedule behind the BGG collection sync. People reported that
 *    syncing "fails the first time and works on the third" — that was the
 *    /collection endpoint answering 202 "queued" while BGG builds it, against
 *    a retry policy that gave up after about two seconds. The schedule is a
 *    pure function so the fix can be checked without a network. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/bgg.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('sdadm@t.pl','x','SdAdmin',1)");
$sdAdmin = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_verified) VALUES ('sdmem@t.pl','x','SdMember',0,1)");
$sdMember = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_verified) VALUES ('sdoth@t.pl','x','SdOther',0,1)");
$sdOther = (int)db()->lastInsertId();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('SdEv',1,'sdtok')");
$sdEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($sdEvent,1,'2026-09-26','10:00','22:00')");
$sdDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($sdEvent,$sdDay,1)");
$sdTable = (int)db()->lastInsertId();
db_run("INSERT INTO games (table_id,event_id,day_id,name,length_minutes,start_time,brings_name,brings_user_id)
        VALUES ($sdTable,$sdEvent,$sdDay,'SdBroughtGame',60,'12:00','SdMember',$sdMember)");
$sdGame = (int)db()->lastInsertId();
db_run("INSERT INTO players (game_id,name,user_id) VALUES ($sdGame,'SdMember',$sdMember)");

section('off by default, and nothing appears on the profile');
ok(opt_bool('allow_self_delete') === false, 'the setting starts off');
ok(strpos(tg_get($sdMember, 'user.php', []), 'delete_self') === false,
   'no way to close an account while it is off');
/* And the action itself is refused, not merely hidden — hiding a control is a
 * courtesy, never the guard. */
tg_page($sdMember, 'user.php', [], ['action' => 'delete_self', 'confirm_email' => 'sdmem@t.pl']);
ok((int)db_val("SELECT COUNT(*) FROM users WHERE id = ?", [$sdMember]) === 1,
   'and posting the action anyway does nothing');

section('switched on, the member gets the option');
tg_set_opt('allow_self_delete', '1');
options_load();
$sdPanel = tg_get($sdMember, 'user.php', []);
ok(strpos($sdPanel, 'delete_self') !== false, 'the section is on their profile');
ok(strpos($sdPanel, 'confirm_email') !== false, 'asking them to type their address');

section('the confirmation has to match');
/* Typing the address, not just clicking twice: one mis-tap on a phone should
 * not be able to do something irreversible. */
tg_page($sdMember, 'user.php', [], ['action' => 'delete_self', 'confirm_email' => 'wrong@t.pl']);
ok((int)db_val("SELECT COUNT(*) FROM users WHERE id = ?", [$sdMember]) === 1,
   'the wrong address deletes nothing');
tg_page($sdMember, 'user.php', [], ['action' => 'delete_self', 'confirm_email' => '']);
ok((int)db_val("SELECT COUNT(*) FROM users WHERE id = ?", [$sdMember]) === 1,
   'and neither does an empty one');

section('an admin cannot use it on somebody else');
/* The Users tab is where accounts are administered — its delete carries the
 * last-admin guard and does not log the admin out. */
tg_page($sdAdmin, 'user.php', ['user' => $sdMember],
        ['action' => 'delete_self', 'user' => $sdMember, 'confirm_email' => 'sdmem@t.pl']);
ok((int)db_val("SELECT COUNT(*) FROM users WHERE id = ?", [$sdMember]) === 1,
   'an admin on another profile cannot delete through this route');
ok(strpos(tg_get($sdAdmin, 'user.php', ['user' => $sdMember]), 'delete_self') === false,
   'and is not offered it there');

section('with the right address, the account goes');
tg_page($sdMember, 'user.php', [], ['action' => 'delete_self', 'confirm_email' => 'sdmem@t.pl']);
ok((int)db_val("SELECT COUNT(*) FROM users WHERE id = ?", [$sdMember]) === 0, 'the account is gone');

section('but the history it left behind stays');
/* The whole reason this reuses user_delete_keeping_history(): closing an
 * account must not rewrite an event other people are relying on. */
ok(db_val("SELECT name FROM games WHERE id = ?", [$sdGame]) === 'SdBroughtGame',
   'the game they brought is still there');
ok(db_val("SELECT brings_name FROM games WHERE id = ?", [$sdGame]) === 'SdMember',
   'still under their name');
ok(db_val("SELECT brings_user_id FROM games WHERE id = ?", [$sdGame]) === null,
   'but detached from the account');
ok((int)db_val("SELECT COUNT(*) FROM players WHERE game_id = ? AND name = 'SdMember'", [$sdGame]) === 1,
   'and the seat they took is still taken');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'user_self_delete'") === 1,
   'the closure is in the log');

section('the last remaining admin may not close their own account');
/* An install with no way back in needs database surgery to recover, which is
 * why the Users tab refuses this too. */
tg_page($sdAdmin, 'user.php', [], ['action' => 'delete_self', 'confirm_email' => 'sdadm@t.pl']);
ok((int)db_val("SELECT COUNT(*) FROM users WHERE id = ?", [$sdAdmin]) === 1,
   'the only admin is still here');
/* With a second usable admin, it is allowed. */
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_verified,is_blocked)
        VALUES ('sdadm2@t.pl','x','SdAdmin2',1,1,0)");
tg_page($sdAdmin, 'user.php', [], ['action' => 'delete_self', 'confirm_email' => 'sdadm@t.pl']);
ok((int)db_val("SELECT COUNT(*) FROM users WHERE id = ?", [$sdAdmin]) === 0,
   'once another admin exists, the first may leave');

section('the BGG collection retry schedule');
/* THE REPORTED BUG: /collection answers 202 while BGG builds it, which for an
 * uncached collection takes many seconds. The old policy waited 3 x 0.7s and
 * gave up — so the first sync failed and a later one "worked" because BGG had
 * finished in the meantime. */
$sdPlan = bgg_retry_plan(BGG_QUEUE_ATTEMPTS, BGG_QUEUE_WAITS, BGG_QUEUE_BUDGET);
ok(array_sum($sdPlan) > 10, 'the collection policy now waits more than ten seconds in total');
ok(array_sum($sdPlan) <= BGG_QUEUE_BUDGET, 'but never more than its budget');
/* Growing, not repeating: a collection not ready after two seconds will not be
 * ready 0.7s later, and hammering a queue endpoint earns a real throttle. */
$sdGrows = true;
for ($i = 1; $i < count($sdPlan); $i++) if ($sdPlan[$i] < $sdPlan[$i - 1]) $sdGrows = false;
ok($sdGrows, 'the waits grow rather than repeating');
/* The old default is untouched for /thing and /search, which answer at once. */
ok(array_sum(bgg_retry_plan(BGG_MAX_RETRIES, [0.7], 5.0)) < 2.0,
   'the quick policy for single lookups is unchanged');

section('the budget is a hard cap, whatever the waits say');
/* This is what keeps a sync from being killed by max_execution_time on shared
 * hosting, which would lose the run with nothing to show. */
ok(array_sum(bgg_retry_plan(20, [10.0, 10.0, 10.0], 16.0)) <= 16.0,
   'a generous list is still cut off at the budget');
ok(bgg_retry_plan(1, [5.0], 100.0) === [], 'a single attempt sleeps not at all');
ok(bgg_retry_plan(5, [0.0], 10.0) === [], 'and a zero wait means no retry');
/* The last value repeats, so raising the attempt count needs no longer list. */
$sdRepeat = bgg_retry_plan(4, [1.0, 2.0], 100.0);
ok($sdRepeat === [1.0, 2.0, 2.0], 'the final wait repeats to fill the attempts');

section('the slow forms tell you something is happening');
/* A sync can legitimately sit for ten seconds while BGG builds the collection.
 * With no feedback the page looks stuck, and the natural response — pressing
 * again — starts a SECOND sync of the same collection. */
tg_set_opt('club_library', '1');
tg_set_opt('club_shelf', '1');
options_load();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_verified) VALUES ('sdbusy@t.pl','x','SdBusy',1,1)");
$sdBusy = (int)db()->lastInsertId();

$sdLib = tg_get($sdBusy, 'my_library.php', []);
ok(substr_count($sdLib, 'js-busy') === 2, 'both network-bound forms on the shelf are marked');
ok(strpos($sdLib, 'data-busy-label') !== false, 'with a label to show while they wait');
ok(strpos($sdLib, e(t('lib_sync_working'))) !== false, 'naming what is going on');

$sdShelf = tg_get($sdBusy, 'admin.php', ['tab' => 'club_shelf']);
ok(substr_count($sdShelf, 'js-busy') === 2, 'and so are the club shelf\'s');

/* The forms still SAY what they do when idle — the busy text replaces the
 * label only after the press, so the button is never unlabelled. */
ok(strpos($sdLib, e(t('lib_sync_btn'))) !== false, 'the button keeps its normal label');

section('nothing else got a spinner it does not need');
/* Opt-in per form: almost every other form answers instantly, and a spinner
 * that flashes for 40ms is noise. */
ok(strpos(tg_get($sdBusy, 'user.php', []), 'js-busy') === false,
   'the profile forms are left alone');

section('the script and the styling are actually shipped');
/* The hook is worthless if the handler or the animation is missing — and both
 * live in files no PHP test would otherwise touch. */
$sdJs = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
ok(strpos($sdJs, "form.js-busy") !== false, 'the script looks for the hook');
ok(strpos($sdJs, 'data-busy-label') !== false, 'and uses the label');
ok(strpos($sdJs, 'btn.disabled = true') !== false, 'and blocks the second press');
$sdCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($sdCss, '.btn.is-busy') !== false, 'the busy style exists');
ok(strpos($sdCss, 'prefers-reduced-motion') !== false,
   'with a still version for people who asked for less movement');

section('the installer works out the site address by itself');
/* site_url only shows up in the links at the end of outgoing email, so a wrong
 * or empty one is invisible until the first message goes out with a dead link
 * in it. The one moment the answer is certain is during the install, when a
 * browser is fetching install.php from that very address — so it is taken
 * there rather than left for a non-technical admin to type later. */
$sdSrc = file_get_contents(TG_APP_ROOT . '/install.php');
$sdFrom = strpos($sdSrc, 'function install_detect_site_url');
$sdTo   = strpos($sdSrc, "\n}", $sdFrom) + 2;
eval(substr($sdSrc, $sdFrom, $sdTo - $sdFrom));
ok(function_exists('install_detect_site_url'), 'the installer has a detector');
ok(strpos($sdSrc, "'site_url'") !== false, 'and stores the result');

$sdKeep = $_SERVER;
$sdCases = [
    ['http://klub.pl',         ['HTTP_HOST' => 'klub.pl', 'SCRIPT_NAME' => '/install.php'],                        'a plain site'],
    ['https://klub.pl',        ['HTTP_HOST' => 'klub.pl', 'HTTPS' => 'on', 'SCRIPT_NAME' => '/install.php'],        'https is noticed'],
    /* Shared hosts very often end TLS in front of PHP, which leaves $_SERVER
     * ['HTTPS'] unset — without this every such club would get http:// links
     * to an https site. */
    ['https://klub.pl',        ['HTTP_HOST' => 'klub.pl', 'HTTP_X_FORWARDED_PROTO' => 'https', 'SCRIPT_NAME' => '/install.php'], 'https behind a proxy too'],
    ['http://klub.pl',         ['HTTP_HOST' => 'klub.pl', 'HTTPS' => 'off', 'SCRIPT_NAME' => '/install.php'],       '"off" is not https'],
    ['http://klub.pl/zapisy',  ['HTTP_HOST' => 'klub.pl', 'SCRIPT_NAME' => '/zapisy/install.php'],                  'a subfolder install keeps its folder'],
    ['http://klub.pl:8080',    ['HTTP_HOST' => 'klub.pl:8080', 'SCRIPT_NAME' => '/install.php'],                    'a port is kept'],
];
foreach ($sdCases as [$sdWant, $sdServer, $sdLabel]) {
    $_SERVER = $sdServer;
    ok(install_detect_site_url() === $sdWant, $sdLabel);
}

/* The host comes from the request, so it is untrusted. A doctored value baked
 * into every future email is worse than no value at all — anything that is not
 * a plain host[:port] yields nothing, and the setting simply stays empty. */
foreach ([
    ['no host at all',        ['SCRIPT_NAME' => '/install.php']],
    ['a host with a path',    ['HTTP_HOST' => 'klub.pl/evil?x=1', 'SCRIPT_NAME' => '/install.php']],
    ['a host with a space',   ['HTTP_HOST' => 'klub pl', 'SCRIPT_NAME' => '/install.php']],
] as [$sdLabel, $sdServer]) {
    $_SERVER = $sdServer;
    ok(install_detect_site_url() === '', 'refuses ' . $sdLabel);
}
$_SERVER = $sdKeep;

section('and the timezone already ships set for a Polish club');
/* Nothing to do at install time: the schema seeds it, so a club that never
 * opens Options still has correct times. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/database.sql'), "('timezone',                     'Europe/Warsaw')") !== false,
   'the seeded default is Warsaw');

tg_result();
