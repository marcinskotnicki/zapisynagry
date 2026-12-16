<?php
/* =============================================================================
 *  The complete edit/delete permission matrix.
 * -----------------------------------------------------------------------------
 *  Rules (summarised): admins always; under 'admins' nobody else, not even the
 *  owning account; account entries -> their owner; guest entries -> anyone
 *  ('none'), admins only ('registered': nobody's own), or the email challenge
 *  (email methods, where email-less entries follow noemail_edit_mode).
 *
 *  Every combination of
 *    verification_method  none | registered | email_code | email_match | admins
 *    noemail_edit_mode    everyone | admins
 *    target kind          game | player sign-up | poll
 *    ownership            guest + email | guest, no email |
 *                         account + email | account, no email
 *    actor                anonymous guest | another logged-in user |
 *                         the owning account | admin
 *  is checked against ONE independent statement of the rules (expected() below)
 *  at four levels:
 *    1. verify_decision() itself,
 *    2. which edit/delete/resign buttons the front page renders,
 *    3. deleting / resigning end-to-end through the real controllers — a denied
 *       actor is refused even when posting the CORRECT email and code, a
 *       challenged one is refused with a wrong answer and let through with the
 *       right one,
 *    4. editing games and polls end-to-end, including the unlock step.
 * ============================================================================= */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('ala@t.pl','x','Ala',0)");
$alaId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('bob@t.pl','x','Bob',0)");
$bobId = (int)db()->lastInsertId();

db_run("INSERT INTO events (name,num_days,access_token) VALUES ('Macierz',1,'tok')");
$eventId = (int)db()->lastInsertId();
db_run("INSERT INTO event_days (event_id,day_index,day_date,start_time,end_time)
        VALUES ($eventId,1,'2026-08-20','08:00','23:00')");
$dayId = (int)db()->lastInsertId();
db_run("INSERT INTO game_tables (event_id,day_id,table_number) VALUES ($eventId,$dayId,1)");
$tableId = (int)db()->lastInsertId();

tg_set_opt('antibot_delay_click', '0');
tg_set_opt('antibot_delay_form', '0');
tg_set_opt('game_deletion', 'hard');
tg_set_opt('allow_player_edit', '1');   // the sign-up pen; switched off in section 6

$METHODS = ['none', 'registered', 'email_code', 'email_match', 'admins'];
$NOMODES = ['everyone', 'admins'];
$OWNS    = ['guest_email', 'guest_noemail', 'account_email', 'account_noemail'];
$ACTORS  = ['guest' => 0, 'other' => $bobId, 'owner' => $alaId, 'admin' => $adminId];
$KINDS   = ['game', 'player', 'poll'];
const PM_EMAIL = 'wlasciciel@t.pl';   // the email stored on "+ email" targets
const PM_CODE  = '424242';            // the code planted for email_code

/**
 * THE RULES, written independently of inc/verify.php.
 * @return string  'allow' | 'deny' | 'challenge'
 */
function expected($method, $nomode, $own, $actor) {
    if ($actor === 'admin')   return 'allow';                       // admins: always
    if ($method === 'admins') return 'deny';                        // nobody else, not even owners
    if (strpos($own, 'account') === 0) {                            // account entries:
        return $actor === 'owner' ? 'allow' : 'deny';               //   the owner only
    }
    if ($method === 'none')       return 'allow';                   // guest entries, no checks
    if ($method === 'registered') return 'deny';                    // nobody's own -> admins
    if ($own === 'guest_noemail') {                                 // nothing to verify against
        return $nomode === 'admins' ? 'deny' : 'allow';
    }
    return 'challenge';                                             // email_code / email_match
}

/* ---- fixtures ------------------------------------------------------------ */
$seq = 0;
/** A fresh target of $kind with $own ownership; returns [id, gameIdForPlayer]. */
function pm_make($kind, $own) {
    global $tableId, $eventId, $dayId, $alaId, $seq;
    $seq++;
    $email = (strpos($own, '_email') !== false) ? PM_EMAIL : null;
    $owner = (strpos($own, 'account') === 0) ? $alaId : null;
    $name  = "Cel$seq";
    if ($kind === 'poll') {
        db_run("INSERT INTO polls (table_id,event_id,day_id,proposer_name,proposer_user_id,proposer_email,start_time,explain_rules,add_self)
                VALUES (?,?,?,?,?,?,'09:00',0,0)", [$tableId, $eventId, $dayId, $name, $owner, $email]);
        $id = (int)db()->lastInsertId();
        foreach (['Alfa', 'Beta'] as $n) {
            db_run("INSERT INTO poll_games (poll_id,name,required_players,max_players,length_minutes,weight)
                    VALUES (?,?,3,4,60,2)", [$id, $n]);
        }
        return $id;
    }
    // Games: the target itself, or the (neutral) parent of a sign-up.
    $gOwner = $kind === 'game' ? $owner : null;
    $gEmail = $kind === 'game' ? $email : 'rodzic@t.pl';
    db_run("INSERT INTO games (table_id,event_id,day_id,name,max_players,start_time,length_minutes,
            explain_rules,weight,brings_name,brings_email,added_by_user_id)
            VALUES (?,?,?,?,4,'10:00',60,0,2,'Ala',?,?)", [$tableId, $eventId, $dayId, $name, $gEmail, $gOwner]);
    $gid = (int)db()->lastInsertId();
    if ($kind === 'game') return $gid;
    db_run("INSERT INTO players (game_id,name,email,user_id) VALUES (?,?,?,?)", [$gid, $name, $email, $owner]);
    return (int)db()->lastInsertId();
}
function pm_exists($kind, $id) {
    $t = ['game' => 'games', 'player' => 'players', 'poll' => 'polls'][$kind];
    return (int)db_val("SELECT COUNT(*) FROM $t WHERE id = ?", [$id]) === 1;
}
/** Plant a live code for the target, as if the owner had asked for one. */
function pm_plant_code($kind, $id) {
    db_run('DELETE FROM verification_codes WHERE target_type = ? AND target_id = ?', [$kind, $id]);
    db_run('INSERT INTO verification_codes (target_type,target_id,email,code,expires_at) VALUES (?,?,?,?,?)',
           [$kind, $id, PM_EMAIL, PM_CODE, gmdate('Y-m-d H:i:s', time() + 1800)]);
}
/** The right (or wrong) answers to whichever challenge is in force. */
function pm_answers($right) {
    return $right ? ['vemail' => PM_EMAIL, 'vcode' => PM_CODE]
                  : ['vemail' => 'obcy@t.pl', 'vcode' => '000000'];
}
function pm_delete($uid, $kind, $id, array $extra, $sid = null) {
    $script = ['game' => 'delete_game.php', 'player' => 'delete_player.php', 'poll' => 'delete_poll.php'][$kind];
    $post = [$kind => $id, 'choice' => 'everything'] + $extra;
    return tg_page($uid, $script, [$kind => $id], $post, $sid);
}
function pm_link($kind, $id) {
    return ['game' => 'delete_game.php?game=', 'player' => 'delete_player.php?player=',
            'poll' => 'delete_poll.php?poll='][$kind] . $id;
}
function pm_label($m, $n, $k, $o, $a) { return "[$m / noemail=$n] $k, $o, as $a"; }

/* ---- 0. the option itself ----------------------------------------------- */
section('the verification dropdown offers all five methods, and the form accepts them');
$fresh = new PDO('sqlite::memory:');
$fresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($fresh->query("SELECT value FROM options WHERE key='verification_method'")->fetchColumn() === 'email_code',
   'a fresh install still defaults to email_code');
ok($fresh->query("SELECT value FROM options WHERE key='noemail_edit_mode'")->fetchColumn() === 'everyone',
   'and noemail_edit_mode to everyone');
$adminPage = tg_get($adminId, 'admin.php', ['tab' => 'options']);
$sel = preg_match('#<select id="verification_method".*?</select>#s', $adminPage, $mm) ? $mm[0] : '';
foreach ($METHODS as $m) {
    ok(strpos($sel, 'value="' . $m . '"') !== false, "the dropdown lists '$m'");
}
ok(substr_count($sel, '<option') === count($METHODS), 'and nothing else');
ok(strpos($adminPage, 'name="noemail_edit_mode"') > strpos($adminPage, 'name="verification_method"'),
   'the no-email dropdown sits below it');
$san = tg_eval('$_SERVER["REQUEST_METHOD"] = "GET"; require_once ' . var_export(TG_APP_ROOT . '/inc/admin/options.php', true) . ';'
    . ' $r = []; foreach (["none","registered","email_code","email_match","admins","kids",""] as $v)'
    . ' $r[] = option_sanitize("verification_method", $v); echo json_encode($r);');
ok($san === json_encode(['none', 'registered', 'email_code', 'email_match', 'admins', null, null]),
   'option_sanitize accepts exactly the five methods (got ' . $san . ')');
tg_set_opt('verification_method', 'admins');
$adminPage = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($adminPage, '<option value="admins" selected') !== false
   || preg_match('#<option value="admins"\s+selected#', $adminPage) === 1,
   "a saved 'admins' method shows as selected");

/* ---- 1. verify_decision() for every combination -------------------------- */
section('1. verify_decision() matches the rules in every combination');
$bad = 0; $n = 0;
foreach ($METHODS as $m) foreach ($NOMODES as $nm) {
    tg_set_opt('verification_method', $m);
    tg_set_opt('noemail_edit_mode', $nm);
    foreach ($ACTORS as $actor => $uid) {
        $probe = 'echo json_encode(['
            . '"guest_email" => verify_decision(null, ' . var_export(PM_EMAIL, true) . '),'
            . '"guest_noemail" => verify_decision(null, null),'
            . '"guest_blank" => verify_decision(null, "  "),'
            . '"account_email" => verify_decision(' . $alaId . ', ' . var_export(PM_EMAIL, true) . '),'
            . '"account_noemail" => verify_decision(' . $alaId . ', null),'
            . ']);';
        $got = json_decode(tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/verify.php', true) . '; ' . $probe, $uid), true);
        if (!is_array($got)) { ok(false, "decision probe ran for $m/$nm/$actor"); continue; }
        foreach (array_merge($OWNS, ['guest_blank']) as $own) {
            $want = expected($m, $nm, $own === 'guest_blank' ? 'guest_noemail' : $own, $actor);
            $have = $got[$own];
            $haveNorm = in_array($have, ['email_code', 'email_match'], true) ? 'challenge' : $have;
            $n++;
            if ($haveNorm !== $want) { $bad++; ok(false, pm_label($m, $nm, 'decision', $own, $actor) . " — want $want, got $have"); }
            elseif ($want === 'challenge' && $have !== $m) { $bad++; ok(false, pm_label($m, $nm, 'decision', $own, $actor) . " — challenge should be $m, got $have"); }
        }
    }
}
ok($bad === 0, "all $n decisions match (whitespace-only email counts as no email)");

/* ---- 2. buttons on the front page --------------------------------------- */
section('2. the front page shows edit/delete/resign buttons exactly where the action is possible');
$bad = 0; $n = 0;
foreach ($METHODS as $m) foreach ($NOMODES as $nm) {
    tg_set_opt('verification_method', $m);
    tg_set_opt('noemail_edit_mode', $nm);
    db_run('DELETE FROM players'); db_run('DELETE FROM games'); db_run('DELETE FROM polls');
    $targets = [];
    foreach ($KINDS as $k) foreach ($OWNS as $o) $targets[] = [$k, $o, pm_make($k, $o)];
    foreach ($ACTORS as $actor => $uid) {
        $page = tg_get($uid, 'index.php', ['day' => 1]);
        if (strpos($page, 'Cel') === false) { ok(false, "front page rendered the fixtures for $m/$nm/$actor"); continue; }
        foreach ($targets as [$k, $o, $id]) {
            $want  = expected($m, $nm, $o, $actor) !== 'deny';
            $shown = strpos($page, pm_link($k, $id)) !== false;
            $n++;
            if ($shown !== $want) {
                $bad++;
                ok(false, pm_label($m, $nm, $k, $o, $actor) . ' — delete button ' . ($shown ? 'shown' : 'hidden') . ', expected ' . ($want ? 'shown' : 'hidden'));
            }
            if ($k === 'player') {   // the sign-up pen follows the same rule
                $pShown = strpos($page, 'edit_player.php?player=' . $id) !== false;
                $n++;
                if ($pShown !== $want) { $bad++; ok(false, pm_label($m, $nm, $k, $o, $actor) . ' — edit pen ' . ($pShown ? 'shown' : 'hidden')); }
            }
            if ($k === 'game') {   // the edit link follows the same rule
                $eShown = strpos($page, 'edit_game.php?game=' . $id) !== false;
                $n++;
                if ($eShown !== $want) { $bad++; ok(false, pm_label($m, $nm, $k, $o, $actor) . ' — edit button mismatch'); }
            }
        }
    }
}
ok($bad === 0, "all $n button checks match");

/* ---- 3. deleting / resigning through the controllers -------------------- */
section('3. delete and resign: denied actors are refused even with correct answers; challenges work');
$bad = 0; $n = 0;
foreach ($METHODS as $m) foreach ($NOMODES as $nm) {
    tg_set_opt('verification_method', $m);
    tg_set_opt('noemail_edit_mode', $nm);
    foreach ($KINDS as $k) foreach ($OWNS as $o) foreach ($ACTORS as $actor => $uid) {
        $want = expected($m, $nm, $o, $actor);
        $id   = pm_make($k, $o);
        $lbl  = pm_label($m, $nm, $k, $o, $actor);
        $n++;
        if ($want === 'allow') {
            pm_delete($uid, $k, $id, []);
            if (pm_exists($k, $id)) { $bad++; ok(false, "$lbl — should delete with no challenge"); }
        } elseif ($want === 'deny') {
            pm_plant_code($k, $id);
            pm_delete($uid, $k, $id, pm_answers(true));
            if (!pm_exists($k, $id)) { $bad++; ok(false, "$lbl — must be refused, even with the right email/code"); }
        } else {
            pm_plant_code($k, $id);
            pm_delete($uid, $k, $id, []);
            if (!pm_exists($k, $id)) { $bad++; ok(false, "$lbl — must not delete without answering the challenge"); }
            pm_delete($uid, $k, $id, pm_answers(false));
            if (!pm_exists($k, $id)) { $bad++; ok(false, "$lbl — must not delete with a wrong answer"); }
            pm_delete($uid, $k, $id, pm_answers(true));
            if (pm_exists($k, $id)) { $bad++; ok(false, "$lbl — the right answer should go through"); }
        }
    }
}
ok($bad === 0, "all $n delete/resign combinations behave as the rules say");

/* ---- 4. editing games and polls ----------------------------------------- */
section('4. edit games, polls and sign-ups: the form, the unlock step and the save');
function pm_save($uid, $kind, $id, $sid) {
    if ($kind === 'game') {
        $post = ['mode' => 'save', 'game' => $id, 'name' => 'Zmieniona', 'start_time' => '10:00',
                 'max_players' => 4, 'length_minutes' => 60, 'weight' => 2,
                 'brings_name' => 'Ala', 'brings_email' => (string)db_val('SELECT brings_email FROM games WHERE id = ?', [$id])];
        tg_page($uid, 'edit_game.php', ['game' => $id], $post, $sid);
        return db_val('SELECT name FROM games WHERE id = ?', [$id]) === 'Zmieniona';
    }
    if ($kind === 'player') {
        $post = ['action' => 'save', 'player' => $id, 'name' => 'Zmieniony gracz', 'knows' => '1',
                 'email' => (string)db_val('SELECT email FROM players WHERE id = ?', [$id])];
        tg_page($uid, 'edit_player.php', ['player' => $id], $post, $sid);
        return db_val('SELECT name FROM players WHERE id = ?', [$id]) === 'Zmieniony gracz';
    }
    $post = ['action' => 'save', 'poll' => $id, 'start_time' => '09:00', 'name' => 'Zmieniony',
             'email' => (string)db_val('SELECT proposer_email FROM polls WHERE id = ?', [$id])];
    tg_page($uid, 'edit_poll.php', ['poll' => $id], $post, $sid);
    return db_val('SELECT proposer_name FROM polls WHERE id = ?', [$id]) === 'Zmieniony';
}
function pm_verify($uid, $kind, $id, $right, $sid) {
    $script = ['game' => 'edit_game.php', 'poll' => 'edit_poll.php', 'player' => 'edit_player.php'][$kind];
    tg_page($uid, $script, [$kind => $id], ['action' => 'verify', $kind => $id] + pm_answers($right), $sid);
}
$bad = 0; $n = 0; $sidSeq = 0;
foreach ($METHODS as $m) foreach ($NOMODES as $nm) {
    tg_set_opt('verification_method', $m);
    tg_set_opt('noemail_edit_mode', $nm);
    foreach (['game', 'poll', 'player'] as $k) foreach ($OWNS as $o) foreach ($ACTORS as $actor => $uid) {
        $want = expected($m, $nm, $o, $actor);
        $id   = pm_make($k, $o);
        $lbl  = pm_label($m, $nm, "edit $k", $o, $actor);
        $sid  = 'pmedit' . $GLOBALS['tg_nonce'] . 'x' . (++$sidSeq);
        $script = ['game' => 'edit_game.php', 'poll' => 'edit_poll.php', 'player' => 'edit_player.php'][$k];
        $n++;
        $form = tg_get($uid, $script, [$k => $id], $sid);
        // The marker of each edit form: games and polls have a start time,
        // a sign-up has the rules question.
        $hasForm = strpos($form, $k === 'player' ? 'name="knows"' : 'name="start_time"') !== false;
        $hasGate = strpos($form, 'name="vemail"') !== false || strpos($form, 'name="vcode"') !== false
                || strpos($form, 'value="send_code"') !== false;
        if ($want === 'allow') {
            if (!$hasForm)                    { $bad++; ok(false, "$lbl — the edit form should open directly"); }
            if (!pm_save($uid, $k, $id, $sid)) { $bad++; ok(false, "$lbl — the save should go through"); }
        } elseif ($want === 'deny') {
            if ($hasForm || $hasGate)          { $bad++; ok(false, "$lbl — neither form nor challenge should render"); }
            pm_plant_code($k, $id);
            pm_verify($uid, $k, $id, true, $sid);
            if (pm_save($uid, $k, $id, $sid))  { $bad++; ok(false, "$lbl — must not save, even after posting the right answer"); }
        } else {
            if ($hasForm || !$hasGate)         { $bad++; ok(false, "$lbl — the challenge, not the form, should render"); }
            pm_plant_code($k, $id);
            if (pm_save($uid, $k, $id, $sid))  { $bad++; ok(false, "$lbl — must not save before unlocking"); }
            pm_verify($uid, $k, $id, false, $sid);
            if (pm_save($uid, $k, $id, $sid))  { $bad++; ok(false, "$lbl — must not save after a wrong answer"); }
            pm_verify($uid, $k, $id, true, $sid);
            if (!pm_save($uid, $k, $id, $sid)) { $bad++; ok(false, "$lbl — the right answer should unlock the save"); }
        }
    }
}
ok($bad === 0, "all $n edit combinations behave as the rules say");

/* ---- 5. odds and ends ---------------------------------------------------- */
section('5. the poll "let others add games" opt-in is offered only where it unlocks something');
foreach ($METHODS as $m) foreach ($NOMODES as $nm) {
    tg_set_opt('verification_method', $m);
    tg_set_opt('noemail_edit_mode', $nm);
    $r = tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/polls.php', true) . ';'
        . ' echo json_encode([poll_optin_relevant(null),'
        . ' poll_optin_relevant(["proposer_user_id" => null, "proposer_email" => null]),'
        . ' poll_optin_relevant(["proposer_user_id" => null, "proposer_email" => "x@t.pl"]),'
        . ' poll_optin_relevant(["proposer_user_id" => ' . $alaId . ', "proposer_email" => null])]);');
    // Relevant exactly when a stranger (a guest) could NOT already manage the poll.
    $want = [
        $m !== 'none',                                                  // new poll: depends on what they enter
        expected($m, $nm, 'guest_noemail', 'guest') === 'deny',
        expected($m, $nm, 'guest_email', 'guest') !== 'allow',
        $m !== 'none',                                                  // account poll: as before
    ];
    ok($r === json_encode($want), "[$m / noemail=$nm] opt-in relevance " . $r);
}

section('5a. ending a poll early: the proposer\'s account or an admin; admins only under \'admins\'');
$bad = 0; $n = 0;
foreach ($METHODS as $m) {
    tg_set_opt('verification_method', $m);
    foreach (['guest_email', 'account_email'] as $o) foreach ($ACTORS as $actor => $uid) {
        $want = $actor === 'admin' || ($m !== 'admins' && $o === 'account_email' && $actor === 'owner');
        db_run('DELETE FROM polls');
        $id = pm_make('poll', $o);
        $page = tg_get($uid, 'index.php', ['day' => 1]);
        $shown = strpos($page, 'end_poll.php?poll=' . $id) !== false;
        $n++;
        if ($shown !== $want) { $bad++; ok(false, "[$m] end button on $o poll as $actor: " . ($shown ? 'shown' : 'hidden')); }
        tg_page($uid, 'end_poll.php', ['poll' => $id], ['poll' => $id]);
        $ended = !pm_exists('poll', $id);
        $n++;
        if ($ended !== $want) { $bad++; ok(false, "[$m] ending $o poll as $actor: " . ($ended ? 'ended' : 'refused')); }
    }
}
ok($bad === 0, "all $n end-poll checks match");

section('5b. the email-blind fallback of verify_can_show_buttons() never shows a button for admins-only');
tg_set_opt('verification_method', 'admins');
ok(tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/verify.php', true) . '; var_export(verify_can_show_buttons(null));') === 'false',
   'a guest gets no button for guest content under admins-only, even without an email passed');
ok(tg_eval('require_once ' . var_export(TG_APP_ROOT . '/inc/verify.php', true) . '; var_export(verify_can_show_buttons(null));', $adminId) === 'true',
   'an admin does');

section('6. with "allow player edit" off there is no pen and no editing — for anyone');
tg_set_opt('allow_player_edit', '0');
tg_set_opt('verification_method', 'none');
db_run('DELETE FROM players'); db_run('DELETE FROM games'); db_run('DELETE FROM polls');
$offP = pm_make('player', 'guest_noemail');
foreach ($ACTORS as $actor => $uid) {
    $page = tg_get($uid, 'index.php', ['day' => 1]);
    ok(strpos($page, 'delete_player.php?player=' . $offP) !== false, "fixture: as $actor the remove button is there");
    ok(strpos($page, 'edit_player.php') === false, "as $actor: no pen");
    tg_page($uid, 'edit_player.php', ['player' => $offP], ['action' => 'save', 'player' => $offP, 'name' => 'Wyłączone', 'knows' => '0']);
    ok(db_val('SELECT name FROM players WHERE id = ?', [$offP]) !== 'Wyłączone', "as $actor: a posted edit is refused");
}
tg_set_opt('allow_player_edit', '1');

section('5c. every card in every theme passes the stored email to the button check');
$missing = [];
foreach (glob(TG_APP_ROOT . '/templates/*/{game_card,poll_card}.php', GLOB_BRACE) as $f) {
    if (preg_match_all('/verify_can_show_buttons\(([^;]*?)\)\s*(?:\)|;|:|&&|\|\|)/', file_get_contents($f), $mm)) {
        foreach ($mm[1] as $args) {
            if (trim($args) === '') continue;   // a mention in a comment
            if (strpos($args, ',') === false) $missing[] = basename(dirname($f)) . '/' . basename($f) . ': ' . $args;
        }
    }
}
ok($missing === [], 'no card calls it with the owner alone' . ($missing ? ' — ' . implode('; ', $missing) : ''));

tg_result();
