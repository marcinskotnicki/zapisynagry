<?php
/* =============================================================================
 *  edit_game.php — edit a game.
 * -----------------------------------------------------------------------------
 *  Owners and admins edit directly. For unregistered-added games, the
 *  verification tree gates access: the user passes a challenge ONCE, its result
 *  is remembered in the session for this game ($_SESSION['edit_ok'][gameId]),
 *  and then they see the pre-filled form (the add-game form reused in edit mode).
 *
 *  WHY A SESSION UNLOCK (vs the single-step delete): editing shows a big form
 *  the user fills in, so we verify FIRST (a small challenge), remember it, then
 *  let the save go through — rather than making them fill the whole form only to
 *  fail a challenge at submit time.
 *
 *  REQUEST ROUTING (all POST unless noted):
 *    action=verify  -> check the challenge, set the session unlock
 *    mode=save      -> (if unlocked) write the update
 *    otherwise      -> render the challenge gate (if locked) or the edit form
 * ============================================================================= */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/events.php';
require_once __DIR__ . '/inc/verify.php';
require_once __DIR__ . '/inc/captcha.php';
require __DIR__ . '/inc/mail.php';
require __DIR__ . '/inc/notify.php';

$gameId = (int)($_GET['game'] ?? $_POST['game'] ?? 0);
$game   = $gameId ? db_one('SELECT * FROM games WHERE id = ?', [$gameId]) : null;
if (!$game) { redirect('index.php'); }

$event = db_one('SELECT * FROM events WHERE id = ?', [$game['event_id']]);
$table = db_one('SELECT * FROM game_tables WHERE id = ?', [$game['table_id']]);
$day   = db_one('SELECT * FROM event_days WHERE id = ?', [$game['day_id']]);
$activeDay = (int)($day['day_index'] ?? 1);

// Only active games on the live event are editable (also re-checks the button rule).
if (!$event || (int)$event['is_archived'] === 1 || (int)$game['is_archived'] === 1
    || !verify_can_show_buttons($game['added_by_user_id'], $game['brings_email'] ?? null, $game)) {
    redirect(front_url($activeDay, (int)($day['event_id'] ?? 0)));
}

$decision = verify_decision($game['added_by_user_id'], $game['brings_email'], $game);
if ($decision === 'deny') { redirect(front_url($activeDay, (int)($day['event_id'] ?? 0))); }

// GET = the edit button was clicked: leave a trace right away, so even an
// attempt that's abandoned (or fails the challenge later) shows in the logs.
// The success path still adds its own game_edit row on save.
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    log_action('game_edit_attempt', $game['name']);
}

// "Unlocked" = no challenge needed (owner/admin) OR already passed this session.
$unlocked = ($decision === 'allow') || !empty($_SESSION['edit_ok'][$gameId]);
$error = null;

/* ---- Challenge submission (gate) ----------------------------------------- */
if (($_POST['action'] ?? '') === 'verify' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    antibot_check('form');
    /* ASKING FOR A CODE is its own step and the only thing that sends mail. */
    if (($_POST['choice'] ?? '') === 'send_code') {
        if (captcha_verify('verify')) {
            verify_send_code('game', $gameId, $game['brings_email']);
            verify_mark_requested('game', $gameId);
        } else {
            $error = t('error_captcha');
        }
    } else
    if (verify_passes($decision, 'game', $gameId, $game['brings_email'], $_POST)) {
        $_SESSION['edit_ok'][$gameId] = true;   // remember success for this game
        $unlocked = true;
    } else {
        $error = t('verify_failed');
    }
}

/* ---- Save ---------------------------------------------------------------- */
if (($_POST['mode'] ?? '') === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    antibot_check('form');
    if (!$unlocked) { redirect(front_url($activeDay, (int)($day['event_id'] ?? 0))); }   // never save while locked

    $start = trim($_POST['start_time'] ?? '');
    if (!is_valid_time($start)) $start = $game['start_time'];      // keep old time if invalid
    $name = trim($_POST['name'] ?? '');

    // Per-game email rule (option mode 2 only): the checkbox is on the form and
    // can also be toggled while editing. In other modes keep the stored value
    // untouched (the form doesn't show the box, so a save must not wipe it).
    $reqEmail = email_require_mode() === 2
        ? (isset($_POST['require_email']) ? 1 : 0)
        : (int)($game['require_email'] ?? 0);

    if ($name === '') {
        $error = t('error_name_required');
    } elseif (!text_has_content($name)) {
        $error = t('error_name_meaningless');
    } elseif (text_too_long($name, TEXT_NAME_MAX)) {
        $error = t('error_too_long', TEXT_NAME_MAX);
    } elseif (text_too_long(trim($_POST['comment'] ?? ''), TEXT_BODY_MAX)) {
        $error = t('error_too_long', TEXT_BODY_MAX);
    } elseif (!start_within_event_hours($start, $day)) {
        $error = t('error_start_outside_hours');   // rule on + start outside the day's window
    } elseif ((email_require_mode() === 1 || $reqEmail === 1) && trim($_POST['brings_email'] ?? '') === '') {
        // Globally required, or the proposer demands emails for this game — in
        // which case their own email is mandatory too.
        $error = t('error_email_required');
    } elseif (trim($_POST['brings_email'] ?? '') !== '' && !email_valid(trim($_POST['brings_email'] ?? ''))) {
        $error = t('error_email_invalid');   // non-empty but not X@Y.Z-shaped
    } else {
        $startChanged = ($start !== $game['start_time']);   // for the notification
        // A BGG game's image is locked: keep the stored thumbnail; manual games
        // can change it via the picker.
        $thumbnail = (int)$game['bgg_id'] ? $game['thumbnail'] : trim($_POST['thumbnail'] ?? '');
        /* And a manual game's new picture must be one the admin uploaded — the
         * radio group is only a suggestion until it is checked. Anything else
         * falls back to the picture the game already had rather than to none,
         * so a thumbnail the admin has since deleted from the library is not
         * silently stripped off the games still using it. Clearing on purpose
         * still works: '' is a valid choice, and passes. */
        if (!(int)$game['bgg_id'] && !thumbnail_is_predefined($thumbnail)) {
            $thumbnail = $game['thumbnail'];
        }
        db_run(
            'UPDATE games SET name=?, length_minutes=?, weight=?, max_players=?, start_time=?,
                    thumbnail=?, language=?, link=?, manual_link=?, brings_name=?, brings_email=?, explain_rules=?, require_email=?, comment=? WHERE id=?',
            [
                $name,
                max(0, (int)($_POST['length_minutes'] ?? 0)),
                min(5, max(1, (float)($_POST['weight'] ?? 1))),
                max(1, (int)($_POST['max_players'] ?? 1)),
                $start,
                $thumbnail !== '' ? $thumbnail : null,
                trim($_POST['language'] ?? '') ?: null,
                game_link_sanitize($_POST['link'] ?? '') ?: null,
                game_link_sanitize($_POST['manual_link'] ?? '') ?: null,
                trim($_POST['brings_name'] ?? '') ?: null,
                trim($_POST['brings_email'] ?? '') ?: null,
                min(2, max(0, (int)($_POST['explain_rules'] ?? 0))),
                $reqEmail,
                trim($_POST['comment'] ?? '') ?: null,
                $gameId,
            ]
        );
        unset($_SESSION['edit_ok'][$gameId]);          // consume the unlock after a successful save
        log_action('game_edit', $name);
        if ($startChanged) notify_starttime_changed($game, $start);   // tell signed-up players
        redirect(front_url($activeDay, (int)($day['event_id'] ?? 0), '#game-') . $gameId);
    }
}

/* ---- Render -------------------------------------------------------------- */
// Needs a challenge and not yet unlocked -> show the challenge gate.
if (!$unlocked) {
    /* NOTHING SENT ON A GET: the gate is reached by following a link, and a
     * crawler follows every link. The code goes out from the gate POST that
     * asks for it — see the 'send_code' branch above. */
    tpl_render('header', ['page_title' => t('editgame_title')]);
    tpl_render('verify_challenge', [
        'decision' => $decision,
        'action'   => 'edit_game.php?game=' . $gameId,   // the gate posts back here
        'title'    => t('editgame_title'),
        'error'    => $error,
        'code_sent' => verify_code_requested('game', $gameId),
        'captcha'   => captcha_html('verify'),
        'csrf'     => csrf_field(),
    ]);
    tpl_render('footer');
    exit;
}

// Unlocked: show the pre-filled form (reusing the add-game form in edit mode).
$form = $game;
$form['add_self'] = 0;                              // editing never re-adds the bringer
$source = (int)$game['bgg_id'] ? 'bgg' : 'manual'; // BGG games keep the locked image

tpl_render('header', ['page_title' => t('editgame_title')]);
tpl_render('add_game_form', [
    'table'   => $table,
    'game'    => $form,
    'source'  => $source,
    'thumbs'  => $source === 'bgg' ? [] : db_all('SELECT id, filename FROM predefined_thumbnails ORDER BY id DESC'),
    'captcha' => '',                       // owner/admin/verified — no captcha on edit
    'error'   => $error,
    'csrf'    => csrf_field(),
    'action'  => 'edit_game.php?game=' . $gameId,   // form posts mode=save back here
    'is_edit' => true,
    /* The same wording the game was added with — "your name" for the club's
     * own copy, "who is bringing it" for everything else. Read from the stored
     * row, not the request: an edit never changes where the game came from. */
    'from_club' => (int)($game['from_club'] ?? 0) === 1,
    'title'   => t('editgame_title'),

        // Editions to offer beside the name; [] unless enabled and BGG has several.
        'versions' => game_pick_versions($form['bgg_id'] ?? 0),]);
tpl_render('footer');
