<?php
/* The "who is bringing it" question, for a game the club already owns.
 *
 * "Kto przynosi grę" makes no sense for the club's own copy — it is already
 * sitting on the shelf, nobody brings it — and it confused people in several
 * clubs. For a club-shelf game the same box now just asks for a name. Every
 * other route keeps the original question, because there somebody really is
 * bringing something.
 *
 * Nothing is STORED differently: this is the wording of one label, decided at
 * the moment the form is shown. */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_verified)
        VALUES ('flmem@t.pl','x','FlMember',0,1)");
$flMember = (int)db()->lastInsertId();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('FlEv',1,'fltok')");
$flEvent = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time) VALUES ($flEvent,1,'" . date('Y-m-d', time() + 30 * 86400) . "','10:00','22:00')");
$flDay = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($flEvent,$flDay,1)");
$flTable = (int)db()->lastInsertId();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('fladm@t.pl','x','FlAdmin',1)");
$flAdmin = (int)db()->lastInsertId();
tg_set_opt('club_library', '1');
tg_set_opt('club_shelf', '1');
tg_set_opt('club_shelf_pick', '1');
options_load();

// A manual shelf entry — no BGG id, so opening it makes no network call.
db_run("INSERT INTO club_library_games (name, is_active) VALUES ('FlShelfGame', 1)");
$flShelf = (int)db()->lastInsertId();

$flBring = e(t('f_brings'));
$flName  = e(t('f_brings_club'));

section('a club-shelf game asks for a name, not a bringer');
$flClub = tg_get($flMember, 'add_game.php', ['table' => $flTable, 'club' => $flShelf]);
ok(strpos($flClub, 'FlShelfGame') !== false, 'fixture: the shelf game opened');
ok(strpos($flClub, '>' . $flName . '<') !== false, 'the label asks for their name');
ok(strpos($flClub, '>' . $flBring . '<') === false, 'and not who is bringing it');
/* The box itself is the same field, so nothing downstream changes. */
ok(strpos($flClub, 'name="brings_name"') !== false, 'the field underneath is unchanged');

section('every other route keeps the original question');
/* There somebody really is bringing something. */
/* 'go' arrives by POST — it is the gate's buttons, not a link. */
$flManual = tg_page($flMember, 'add_game.php', ['table' => $flTable], ['go' => 'manual', 'table' => $flTable]);
ok(strpos($flManual, '>' . $flBring . '<') !== false, 'a hand-typed game asks who brings it');
ok(strpos($flManual, '>' . $flName . '<') === false, 'and not the club wording');

/* A member's own library — they are bringing their own copy. */
db_run("INSERT INTO library_games (user_id, name, is_active) VALUES (?, 'FlOwnGame', 1)", [$flMember]);
$flOwnRow = (int)db()->lastInsertId();
$flOwn = tg_get($flMember, 'add_game.php', ['table' => $flTable, 'mine' => $flOwnRow]);
ok(strpos($flOwn, 'FlOwnGame') !== false, 'fixture: the own-library game opened');
ok(strpos($flOwn, '>' . $flBring . '<') !== false, 'a game from your own library asks who brings it');

section('a mistake does not change the question mid-form');
/* A validation error re-renders from the POST. Without carrying the origin
 * along, the label would flip back to "who is bringing it" the moment somebody
 * left a field empty — the very confusion this set out to remove. */
ok(strpos($flClub, 'name="from_club" value="1"') !== false,
   'the club form remembers where it came from');
ok(strpos($flManual, 'name="from_club"') === false, 'while the others carry no such marker');

$flRetry = tg_page($flMember, 'add_game.php', ['table' => $flTable],
                   ['mode' => 'save', 'table' => $flTable, 'source' => 'manual',
                    'from_club' => '1', 'name' => '', 'start_time' => '12:00']);
ok(strpos($flRetry, '>' . $flName . '<') !== false,
   'after an error, a club game still asks for a name');
$flRetry2 = tg_page($flMember, 'add_game.php', ['table' => $flTable],
                    ['mode' => 'save', 'table' => $flTable, 'source' => 'manual',
                     'name' => '', 'start_time' => '12:00']);
ok(strpos($flRetry2, '>' . $flBring . '<') !== false,
   'and any other game still asks who brings it');

section('it is stored with the game');
/* Kept so the EDIT form can ask the same question the add form did — without
 * it, editing a club game would go back to "who is bringing it". */
tg_page($flMember, 'add_game.php', ['table' => $flTable],
        ['mode' => 'save', 'table' => $flTable, 'source' => 'manual', 'from_club' => '1',
         'name' => 'FlSavedClub', 'start_time' => '12:00', 'length_minutes' => 60,
         'weight' => 2, 'max_players' => 4, 'brings_name' => 'FlMember']);
ok((int)db_val("SELECT from_club FROM games WHERE name = 'FlSavedClub'") === 1,
   'a club game is saved with the marker');
tg_page($flMember, 'add_game.php', ['table' => $flTable],
        ['mode' => 'save', 'table' => $flTable, 'source' => 'manual',
         'name' => 'FlSavedOwn', 'start_time' => '14:00', 'length_minutes' => 60,
         'weight' => 2, 'max_players' => 4, 'brings_name' => 'FlMember']);
ok((int)db_val("SELECT from_club FROM games WHERE name = 'FlSavedOwn'") === 0,
   'any other game is saved without it');

section('editing asks the same question adding did');
$flClubId = (int)db_val("SELECT id FROM games WHERE name = 'FlSavedClub'");
$flOwnId  = (int)db_val("SELECT id FROM games WHERE name = 'FlSavedOwn'");
$flEditClub = tg_get($flAdmin, 'edit_game.php', ['game' => $flClubId]);
ok(strpos($flEditClub, '>' . $flName . '<') !== false, 'a club game is edited with the club wording');
ok(strpos($flEditClub, '>' . $flBring . '<') === false, 'not "who is bringing it"');
$flEditOwn = tg_get($flAdmin, 'edit_game.php', ['game' => $flOwnId]);
ok(strpos($flEditOwn, '>' . $flBring . '<') !== false, 'and any other game keeps the original');

section('an edit never changes where the game came from');
/* The update does not write the column, so saving an edit — even one posting
 * a marker, or omitting it — leaves the stored origin alone. */
tg_page($flAdmin, 'edit_game.php', ['game' => $flOwnId],
        ['mode' => 'save', 'game' => $flOwnId, 'from_club' => '1',
         'name' => 'FlSavedOwn', 'start_time' => '14:00', 'length_minutes' => 60,
         'weight' => 2, 'max_players' => 4]);
ok((int)db_val("SELECT from_club FROM games WHERE id = ?", [$flOwnId]) === 0,
   'posting the marker on an edit does not turn a game into a club one');
tg_page($flAdmin, 'edit_game.php', ['game' => $flClubId],
        ['mode' => 'save', 'game' => $flClubId,
         'name' => 'FlSavedClub', 'start_time' => '12:00', 'length_minutes' => 60,
         'weight' => 2, 'max_players' => 4]);
ok((int)db_val("SELECT from_club FROM games WHERE id = ?", [$flClubId]) === 1,
   'and leaving it out does not strip it from a club one');

section('games from before this keep their original wording');
/* DEFAULT 0 — they were entered under "who is bringing it", so that is what
 * editing them should say. */
db_run("INSERT INTO games (table_id,event_id,day_id,name,length_minutes,start_time)
        VALUES (?,?,?,'FlLegacy',60,'16:00')", [$flTable, $flEvent, $flDay]);
ok((int)db_val("SELECT from_club FROM games WHERE name = 'FlLegacy'") === 0,
   'a game inserted without the column is not a club one');

section('the column migrates onto an existing database');
require_once TG_APP_ROOT . '/inc/update.php';
$flOld = new PDO('sqlite::memory:');
$flOld->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$flOld->exec("CREATE TABLE games (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)");
$flOld->exec("INSERT INTO games (name) VALUES ('FlOld')");
$flOld->exec(update_addcolumn_sql('games', ['name' => 'from_club', 'type' => 'INTEGER',
                                            'notnull' => 1, 'dflt_value' => '0']));
$flRow = $flOld->query("SELECT * FROM games LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok(array_key_exists('from_club', $flRow), 'from_club is added to an old games table');
ok((int)$flRow['from_club'] === 0, 'and existing games get 0, the original wording');

section('a poll option picked from the club shelf is marked');
/* The poll's candidate form carries the same marker, so a shelf game offered as
 * an option is remembered as one. */
tg_set_opt('allow_polls', '1');
options_load();
/* The option page opens against an existing poll (?poll=) or a draft in the
 * session — without one it just redirects, which would make both checks below
 * pass or fail for the wrong reason. An admin's poll, so the page lets them in. */
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,start_time)
        VALUES (?,?,?,'FlAdmin',?,'19:00')", [$flTable, $flEvent, $flDay, $flAdmin]);
$flLivePoll = (int)db()->lastInsertId();
$flPollForm = tg_get($flAdmin, 'add_poll_game.php', ['poll' => $flLivePoll, 'club' => $flShelf]);
ok(strpos($flPollForm, 'FlShelfGame') !== false, 'fixture: the shelf game opened as a poll option');
ok(strpos($flPollForm, 'name="from_club" value="1"') !== false, 'and the option form carries the marker');
$flPollManual = tg_page($flAdmin, 'add_poll_game.php', ['poll' => $flLivePoll],
                        ['go' => 'manual', 'poll' => $flLivePoll]);
ok(strpos($flPollManual, 'name="name"') !== false, 'fixture: the hand-typed option form opened');
ok(strpos($flPollManual, 'name="from_club"') === false, 'while a hand-typed option does not carry it');

/* And submitting the club option stores it on the candidate. */
tg_page($flAdmin, 'add_poll_game.php', ['poll' => $flLivePoll],
        ['mode' => 'save', 'poll' => $flLivePoll, 'table' => $flTable, 'source' => 'manual',
         'from_club' => '1', 'name' => 'FlShelfOption', 'length_minutes' => 60,
         'weight' => 2, 'max_players' => 4, 'required_players' => 3]);
ok((int)db_val("SELECT from_club FROM poll_games WHERE name = 'FlShelfOption'") === 1,
   'a club option is saved with the marker');

section('and the marker survives the poll resolving');
/* The point of storing it on the option at all: when the poll turns into a real
 * game, that game should be edited with the club wording, just like a club game
 * added directly. */
require_once TG_APP_ROOT . '/inc/polls.php';
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_email,start_time,notify_owner)
        VALUES (?,?,?,'FlProposer','flprop@t.pl','18:00',0)", [$flTable, $flEvent, $flDay]);
$flPoll = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players,from_club)
        VALUES (?,'FlClubOption',60,2,4,1,1)", [$flPoll]);
$flOpt = (int)db()->lastInsertId();
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,knows_rules) VALUES (?,?,'FlVoter',0)", [$flOpt, $flPoll]);
poll_check_resolve($flPoll);
$flWon = db_one("SELECT * FROM games WHERE name = 'FlClubOption'");
ok($flWon !== null, 'fixture: the poll resolved into a game');
ok((int)$flWon['from_club'] === 1, 'the resulting game is marked as a club game');
$flWonEdit = tg_get($flAdmin, 'edit_game.php', ['game' => (int)$flWon['id']]);
ok(strpos($flWonEdit, '>' . $flName . '<') !== false, 'so it is edited with the club wording');

section('an ordinary option resolves into an ordinary game');
db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,start_time) VALUES (?,?,?,'FlProp2','20:00')",
       [$flTable, $flEvent, $flDay]);
$flPoll2 = (int)db()->lastInsertId();
db_run("INSERT INTO poll_games (poll_id,name,length_minutes,weight,max_players,required_players)
        VALUES (?,'FlPlainOption',60,2,4,1)", [$flPoll2]);
$flOpt2 = (int)db()->lastInsertId();
db_run("INSERT INTO poll_votes (poll_game_id,poll_id,name,knows_rules) VALUES (?,?,'FlVoter2',0)", [$flOpt2, $flPoll2]);
poll_check_resolve($flPoll2);
ok((int)db_val("SELECT from_club FROM games WHERE name = 'FlPlainOption'") === 0,
   'it is not marked as a club game');

section('the proposer\'s notification choice survives resolution too');
/* Found while carrying the marker: the new game's notify_owner column defaults
 * to 1, so a proposer who had asked NOT to be emailed was silently opted back
 * in the moment their poll resolved. */
ok((int)$flWon['notify_owner'] === 0, 'a proposer who opted out stays opted out');
ok((int)db_val("SELECT notify_owner FROM games WHERE name = 'FlPlainOption'") === 1,
   'and one who did not stays in');

section('the option column migrates onto an existing database');
$flOld2 = new PDO('sqlite::memory:');
$flOld2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$flOld2->exec("CREATE TABLE poll_games (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)");
$flOld2->exec("INSERT INTO poll_games (name) VALUES ('FlOldOption')");
$flOld2->exec(update_addcolumn_sql('poll_games', ['name' => 'from_club', 'type' => 'INTEGER',
                                                  'notnull' => 1, 'dflt_value' => '0']));
$flOptRow = $flOld2->query("SELECT * FROM poll_games LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok((int)$flOptRow['from_club'] === 0, 'an existing option gets 0');

section('the form label reads the same way for everyone else');
/* "Kto przynosi (imię / nick)" rather than "Kto przynosi grę", so both versions
 * of the question visibly ask for a name. */
ok(t('f_brings') !== t('f_brings_club'), 'the two form labels are different questions');

section('the game card: a club game is "suggested", and says where it is');
/* Found once the source was stored: a card saying "Brought by Ala" under the
 * club's own copy read as if Ala had to fetch it. */
$flCard = tg_get(0, 'index.php', ['day' => 1]);
$flClubCardAt = strpos($flCard, 'FlSavedClub');
$flOwnCardAt  = strpos($flCard, 'FlSavedOwn');
ok($flClubCardAt !== false && $flOwnCardAt !== false, 'fixture: both games are on the board');
ok(strpos($flCard, e(t('game_brings_club'))) !== false, 'the club game is labelled "suggested by"');
ok(strpos($flCard, e(t('game_club_note'))) !== false, 'with the club-library note under it');
/* Counted against club games that HAVE a name: the note belongs to the
 * "Proponuje: name" line, and a game with no name shows neither. (An earlier
 * section here edits one without posting a name, which blanks it — so that game
 * legitimately has no line and no note.) */
ok(substr_count($flCard, e(t('game_club_note'))) ===
       (int)db_val("SELECT COUNT(*) FROM games WHERE from_club = 1 AND brings_name <> ''"),
   'and the note appears once per named club game — never on anything else');
ok(strpos($flCard, e(t('game_brings'))) !== false, 'while an ordinary game keeps "brought by"');

section('every theme draws it from the same helpers');
/* Eleven card files. One helper for the word, one for the note — so a theme
 * cannot label a club game one way on the card and another in the form. */
foreach (glob(TG_APP_ROOT . '/templates/*/game_card.php') as $flTpl) {
    $flSrc = file_get_contents($flTpl);
    $flName2 = basename(dirname($flTpl));
    ok(strpos($flSrc, 'game_brings_label($g)') !== false, $flName2 . ' uses the shared label');
    ok(strpos($flSrc, 'game_club_note_html($g)') !== false, $flName2 . ' shows the club note');
    ok(strpos($flSrc, "t('game_brings')") === false, $flName2 . ' no longer hard-codes "brought by"');
}

tg_result();
