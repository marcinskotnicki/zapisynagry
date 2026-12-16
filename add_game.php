<?php
/* =============================================================================
 *  add_game.php — add a game to a table.
 * -----------------------------------------------------------------------------
 *  A single controller that walks several STEPS, chosen from the request shape:
 *    gate    : one "name" field + [Add from BGG] / [Add outside BGG] buttons.
 *    manual  : the full manual form (thumbnail picker, captcha, etc.).
 *    bgglist : search results for the typed name (one /search call).
 *    bggform : the same form, prefilled from a chosen BGG game (image locked).
 *    save    : validate + insert the game (+ auto-add self as player).
 *
 *  HOW A STEP IS PICKED (top to bottom, first match wins):
 *    POST mode=save        -> SAVE
 *    GET  ?id=<bggId>      -> BGG DETAIL FORM
 *    POST go=manual        -> MANUAL FORM
 *    POST go=bgg           -> BGG SEARCH LIST
 *    otherwise             -> GATE
 *  Each step renders and exit()s, so the order above is the routing table.
 * ============================================================================= */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/events.php';
require_once __DIR__ . '/inc/notify.php';   // notify_flag_from_post(), for the opt-in box
require __DIR__ . '/inc/bgg.php';
require __DIR__ . '/inc/captcha.php';
require_once __DIR__ . '/inc/mail.php';  // send_mail(); _once because inc/notify.php pulls it in too
require __DIR__ . '/inc/mailing.php';

// ---- Resolve the target table (and its day/event) --------------------------
$tableId = (int)($_GET['table'] ?? $_POST['table'] ?? 0);
$table   = $tableId ? db_one('SELECT * FROM game_tables WHERE id = ?', [$tableId]) : null;
if (!$table) { http_response_code(404); exit('Unknown table.'); }

$event = db_one('SELECT * FROM events WHERE id = ?', [$table['event_id']]);
$day   = db_one('SELECT * FROM event_days WHERE id = ?', [$table['day_id']]);

// Adding is only allowed on the live event, by someone permitted to add.
if (!$event || (int)$event['is_archived'] === 1 || !can_add_games()) {
    redirect('index.php');
}

$activeDay = (int)$day['day_index'];   // for the post-save redirect

/* -----------------------------------------------------------------------------
 *  Helper: assemble the form's prefill values (from POST on re-render, or from
 *  defaults / a BGG detail array on first render). Sensible starting values so
 *  the form is usable without editing every field.
 * --------------------------------------------------------------------------- */
function game_form_defaults($table, $day) {
    return [
        'name'           => '',
        'length_minutes' => 60,
        'weight'         => 2.0,
        'max_players'    => 4,
        // Pre-fill the next free slot on this table so games line up in time.
        'start_time'     => event_next_start_time($table['id'], $day['start_time']),
        'brings_name'    => current_user()['display_name'] ?? '',
        'brings_email'   => current_user()['email'] ?? '',
        'explain_rules'  => 0,
        'add_self'       => 1,
        'require_email'  => 0,      // per-game email rule (shown only in option mode 2)
        'comment'        => '',
        'thumbnail'      => '',     // manual: predefined path; bgg: image URL
        'bgg_id'         => '',
        'language'       => '',
        'link'           => '',     // manual games only: optional external URL
        'manual_link'    => '',     // optional rules/manual URL (any game, BGG or not)
        'source'         => 'manual',
    ];
}

$mode = $_POST['mode'] ?? '';   // 'save' for the final submit
$go   = $_POST['go'] ?? '';     // 'manual' / 'bgg' from the gate buttons

/* =============================================================================
 *  SAVE — validate + insert the game (+ optional self signup), in a transaction.
 * ============================================================================= */
if ($mode === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    antibot_check('form');

    // Gather + coerce every field to a safe type/range.
    $form = [
        'name'           => trim($_POST['name'] ?? ''),
        'length_minutes' => max(0, (int)($_POST['length_minutes'] ?? 0)),
        'weight'         => min(5, max(1, (float)($_POST['weight'] ?? 1))),     // clamp 1..5
        'max_players'    => max(1, (int)($_POST['max_players'] ?? 1)),
        'start_time'     => trim($_POST['start_time'] ?? ''),
        'brings_name'    => trim($_POST['brings_name'] ?? ''),
        'brings_email'   => trim($_POST['brings_email'] ?? ''),
        'explain_rules'  => min(2, max(0, (int)($_POST['explain_rules'] ?? 0))),  // 0..2
        'add_self'       => isset($_POST['add_self']) ? 1 : 0,
        // Per-game email rule: only meaningful (and only shown on the form) in
        // option mode 2, so ignore the checkbox entirely in other modes.
        'require_email'  => (email_require_mode() === 2 && isset($_POST['require_email'])) ? 1 : 0,
        'comment'        => trim($_POST['comment'] ?? ''),
        'source'         => ($_POST['source'] ?? 'manual') === 'bgg' ? 'bgg' : 'manual',
        'bgg_id'         => (int)($_POST['bgg_id'] ?? 0),
        'thumbnail'      => trim($_POST['thumbnail'] ?? ''),
        'language'       => trim($_POST['language'] ?? ''),        'link'           => game_link_sanitize($_POST['link'] ?? ''),
        // Same sanitiser as the custom link: forces http(s) and validates,
        // so a javascript: or data: value can never reach an href.
        'manual_link'    => game_link_sanitize($_POST['manual_link'] ?? ''),
    ];
    /* THE PICTURE, when the game is a hand-typed one: only the admin's own
     * uploads. A BGG game's 'thumbnail' is BGG's image URL, carried in a hidden
     * field, so it is left alone — the check is about the manual picker, whose
     * radio group is only a suggestion until it is verified here. An
     * unrecognised value becomes "no picture" rather than an error: the only
     * way to send one is to build the POST by hand. */
    if ($form['source'] !== 'bgg' && !thumbnail_is_predefined($form['thumbnail'])) {
        $form['thumbnail'] = '';
    }
    if (!is_valid_time($form['start_time'])) {
        // Bad/blank time -> fall back to the table's next slot rather than reject.
        $form['start_time'] = event_next_start_time($table['id'], $day['start_time']);
    }

    // Validate (name required; email if the admin requires it globally, OR if
    // the proposer ticked "require email" — demanding it of others means
    // providing your own; captcha if on).
    $error = null;
    // Data-protection consent, when the admin configured wording and the
    // visitor is not signed in. Checked here rather than trusting the
    // checkbox's `required` attribute, which a client can simply not send.
    if (!consent_ok()) {
        $error = t('gdpr_required');
    } elseif ($form['name'] === '') {
        $error = t('error_name_required');
    } elseif (!text_has_content($form['name'])) {
        $error = t('error_name_meaningless');       // e.g. just "'" or "---"
    } elseif (text_too_long($form['name'], TEXT_NAME_MAX)) {
        $error = t('error_too_long', TEXT_NAME_MAX);
    } elseif ($form['brings_name'] !== '' && !text_has_content($form['brings_name'])) {
        $error = t('error_name_meaningless');
    } elseif (text_too_long($form['comment'], TEXT_BODY_MAX)) {
        $error = t('error_too_long', TEXT_BODY_MAX);
    } elseif (!start_within_event_hours($form['start_time'], $day)) {
        // Rule on + start outside the day's window: reject (matches the input's
        // own min/max, so this only bites a bypassed/forged client).
        $error = t('error_start_outside_hours');
    } elseif ((email_require_mode() === 1 || $form['require_email'] === 1) && $form['brings_email'] === '') {
        $error = t('error_email_required');
    } elseif ($form['brings_email'] !== '' && !email_valid($form['brings_email'])) {
        $error = t('error_email_invalid');   // non-empty but not X@Y.Z-shaped
    } elseif (!captcha_verify('add_game')) {
        $error = t('error_captcha');
    }

    if ($error === null) {
        $uid = current_user()['id'] ?? null;            // owner/bringer account (null if guest)
        db()->beginTransaction();                       // game + self-signup are one unit
        try {
            db_run(
                'INSERT INTO games
                 (table_id,event_id,day_id,name,length_minutes,weight,max_players,start_time,
                  thumbnail,bgg_id,language,link,manual_link,brings_name,brings_email,brings_user_id,explain_rules,require_email,comment,added_by_user_id,notify_owner,from_club)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [
                    $table['id'], $event['id'], $day['id'], $form['name'],
                    $form['length_minutes'], $form['weight'], $form['max_players'], $form['start_time'],
                    $form['thumbnail'] !== '' ? $form['thumbnail'] : null,   // store NULL, not ''
                    $form['bgg_id'] ?: null,
                    $form['language'] !== '' ? $form['language'] : null,
                    $form['link'] !== '' ? $form['link'] : null,
                    $form['manual_link'] !== '' ? $form['manual_link'] : null,
                    $form['brings_name'] !== '' ? $form['brings_name'] : null,
                    $form['brings_email'] !== '' ? $form['brings_email'] : null,
                    $uid, $form['explain_rules'], $form['require_email'],
                    $form['comment'] !== '' ? $form['comment'] : null,
                    $uid,                                                    // added_by = bringer
                    // Whether the bringer wants the emails about this game.
                    notify_flag_from_post($_POST),
                    /* Picked from the club's own shelf? Kept so that editing
                     * the game later asks the same question adding it did.
                     * The marker comes from the form, so in principle anyone
                     * could set it — but all it changes is the wording of one
                     * label on their own game, so it is not worth verifying
                     * against the shelf. If it is ever used for something that
                     * matters, it should be checked there first. */
                    !empty($_POST['from_club']) ? 1 : 0,
                ]
            );
            $gameId = (int)db()->lastInsertId();
            guest_stamp_row('games', $gameId);                       // "this browser added it"
            notify_remember_choice(notify_flag_from_post($_POST));
            /* The calendar links, to whoever is bringing it — when the club has
             * that switched on and they left an address. The helper checks both
             * and their own "email me" answer, so this is a no-op otherwise. */
            require_once __DIR__ . '/inc/calendar.php';
            calendar_email_send($form['brings_email'], $gameId, notify_flag_from_post($_POST));

            // Auto-add the bringer as the first player when requested.
            if ($form['add_self'] && $form['brings_name'] !== '') {
                db_run(
                    'INSERT INTO players (game_id,name,email,knows_rules,is_reserve,user_id)
                     VALUES (?,?,?,?,0,?)',
                    [$gameId, $form['brings_name'],
                     $form['brings_email'] !== '' ? $form['brings_email'] : null,
                     null, $uid]
                );
                guest_stamp_row('players', (int)db()->lastInsertId());
            }
            db()->commit();
        } catch (Throwable $ex) {
            if (db()->inTransaction()) db()->rollBack();
            /* The MESSAGE is logged, never shown. A PDO exception carries table
             * and column names, constraint names and SQLite's own wording —
             * a free description of the schema to whoever provoked it, and
             * meaningless to the visitor either way. */
            log_action('error', 'save failed: ' . $ex->getMessage());
            $error = t('error_save_failed');
        }

        if ($error === null) {
            log_action('game_add', $form['name']);
            // Remember the agreement so the next form starts ticked. Only after a
            // successful submission, so the cookie can never record consent for
            // something that was refused.
            consent_remember();
            // Tell the event's mailing list. AFTER the commit, so a failed
            // insert can't send mail about a game that doesn't exist, and
            // outside the transaction so slow SMTP doesn't hold a write lock.
            mailing_notify_new_item((int)$event['id'], $form['name'], (int)$day['id'],
                                    $form['start_time'], 'game-' . $gameId);
            redirect(front_url($activeDay, (int)($day['event_id'] ?? 0), '#game-') . $gameId);   // PRG + jump to card
        }
    }

    // Fell through with an error: re-render the same form (with the entered data).
    tpl_render('header', ['page_title' => t('addgame_title')]);
    tpl_render('add_game_form', [
        'table'   => $table, 'game' => $form, 'source' => $form['source'],
        // Same wording as the first time round — see the club route above.
        'from_club' => !empty($_POST['from_club']),
        'thumbs'  => db_all('SELECT id, filename FROM predefined_thumbnails ORDER BY id DESC'),
        'captcha' => captcha_html('add_game'), 'error' => $error, 'csrf' => csrf_field(),
    
        // Editions to offer beside the name; [] unless enabled and BGG has several.
        'versions' => game_pick_versions($form['bgg_id'] ?? 0),]);
    tpl_render('footer');
    exit;
}

/* =============================================================================
 *  BGG DETAIL FORM  (?id=BGGID) — chosen a search result; prefill + lock image.
 * ============================================================================= */
if (isset($_GET['id'])) {
    $detail = bgg_thing((int)$_GET['id']);          // one /thing call
    $form   = game_form_defaults($table, $day);
    if ($detail) {
        // Overlay BGG values onto the defaults (keep a default if BGG had none).
        $form['name']           = $detail['name'];
        $form['length_minutes'] = $detail['length'] ?: $form['length_minutes'];
        $form['weight']         = $detail['weight'] ?: $form['weight'];
        $form['max_players']    = $detail['maxplayers'] ?: $form['max_players'];
        $form['thumbnail']      = $detail['image'] ?: $detail['thumbnail'];   // prefer full image
        $form['bgg_id']         = $detail['id'];
        $form['source']         = 'bgg';
    }
    tpl_render('header', ['page_title' => t('addgame_title')]);
    tpl_render('add_game_form', [
        'table'   => $table, 'game' => $form, 'source' => 'bgg',
        'thumbs'  => [],                 // empty: the image is locked to the BGG one
        'captcha' => captcha_html('add_game'), 'error' => null, 'csrf' => csrf_field(),
    
        // Editions to offer beside the name; [] unless enabled and BGG has several.
        'versions' => game_pick_versions($form['bgg_id'] ?? 0),]);
    tpl_render('footer');
    exit;
}

/* =============================================================================
 *  CLUB SHELF PICK  (?club=ROWID) — chosen a game the club owns.
 * -----------------------------------------------------------------------------
 *  Replaces the BGG SEARCH step, not the form: from here on everything is the
 *  same as choosing a search result, which is why nothing below this had to
 *  change.
 * ============================================================================= */
if (isset($_GET['mine'])) {
    /* THE MEMBER'S OWN LIBRARY, the same step as the club shelf and reaching
     * the same form afterwards — a picked game is a picked game.
     *
     * Scoped to whoever is signed in: library_own_entry() takes the user id, so
     * a row id belonging to somebody else does not resolve and the picker
     * cannot become a way to read another member's collection. */
    $meNow = current_user();
    if (!$meNow || !library_own_pick_enabled((int)$meNow['id'])) redirect('index.php');
    $mineRow = library_own_entry((int)$_GET['mine'], (int)$meNow['id']);
    if (!$mineRow) redirect('add_game.php?table=' . (int)$table['id']);

    // Both libraries store the same columns, so the club prefill fits this too.
    $form = club_shelf_prefill(game_form_defaults($table, $day), $mineRow);
    tpl_render('header', ['page_title' => t('addgame_title')]);
    tpl_render('add_game_form', [
        'table'   => $table, 'game' => $form, 'source' => $form['source'],
        'thumbs'  => $form['source'] === 'bgg'
            ? []
            : db_all('SELECT id, filename FROM predefined_thumbnails ORDER BY id DESC'),
        'captcha' => captcha_html('add_game'), 'error' => null, 'csrf' => csrf_field(),
        'versions' => game_pick_versions($form['bgg_id'] ?? 0),
    ]);
    tpl_render('footer');
    exit;
}

if (isset($_GET['club'])) {
    // Re-checked rather than trusting that the button was only rendered when
    // allowed, and again that the row is really on the shelf.
    if (!club_shelf_pick_enabled()) redirect('index.php');
    $shelfRow = club_shelf_entry((int)$_GET['club']);
    if (!$shelfRow) redirect('add_game.php?table=' . (int)$table['id']);

    $form = club_shelf_prefill(game_form_defaults($table, $day), $shelfRow);
    tpl_render('header', ['page_title' => t('addgame_title')]);
    tpl_render('add_game_form', [
        'table'   => $table, 'game' => $form, 'source' => $form['source'],
        /* The club's own copy is already in the room — nobody BRINGS it. The
         * form asks for a name either way; this only changes what the question
         * says, because "who is bringing the game" confused people looking at a
         * game that was sitting on the club's shelf. */
        'from_club' => true,
        // A BGG-sourced pick locks its image, like the search path; a
        // hand-added one can still choose a predefined thumbnail.
        'thumbs'  => $form['source'] === 'bgg'
            ? []
            : db_all('SELECT id, filename FROM predefined_thumbnails ORDER BY id DESC'),
        'captcha' => captcha_html('add_game'), 'error' => null, 'csrf' => csrf_field(),
    
        // Editions to offer beside the name; [] unless enabled and BGG has several.
        'versions' => game_pick_versions($form['bgg_id'] ?? 0),]);
    tpl_render('footer');
    exit;
}

/* =============================================================================
 *  GATE BUTTONS  (manual / bgg / club) — which path the user picked on the gate.
 * ============================================================================= */
if ($go === 'mine') {
    $meNow = current_user();
    if (!$meNow || !library_own_pick_enabled((int)$meNow['id'])) redirect('index.php');
    tpl_render('header', ['page_title' => t('addgame_title')]);
    tpl_render('add_game_own_list', [
        'table' => $table,
        'games' => library_own_all((int)$meNow['id']),
    ]);
    tpl_render('footer');
    exit;
}

if ($go === 'club' && club_shelf_pick_enabled()) {
    // The shelf, for picking from: active games only — a game marked as lent
    // out should not be offered for a table tonight.
    tpl_render('header', ['page_title' => t('addgame_title')]);
    tpl_render('add_game_club_list', [
        'table' => $table,
        'games' => club_shelf_all(true),
    ]);
    tpl_render('footer');
    exit;
}

if ($go === 'manual') {
    // Manual entry: blank form, carrying over whatever name they typed on the gate.
    $form = game_form_defaults($table, $day);
    $form['name'] = trim($_POST['name'] ?? '');
    tpl_render('header', ['page_title' => t('addgame_title')]);
    tpl_render('add_game_form', [
        'table'   => $table, 'game' => $form, 'source' => 'manual',
        'thumbs'  => db_all('SELECT id, filename FROM predefined_thumbnails ORDER BY id DESC'),
        'captcha' => captcha_html('add_game'), 'error' => null, 'csrf' => csrf_field(),
    
        // Editions to offer beside the name; [] unless enabled and BGG has several.
        'versions' => game_pick_versions($form['bgg_id'] ?? 0),]);
    tpl_render('footer');
    exit;
}

if ($go === 'bgg') {
    // BGG path: run the search for the typed name and show the results list.
    $query = trim($_POST['name'] ?? '');
    // Three different reasons the list can come back empty, and they need three
    // different messages. Searching with no name at all used to render as "no
    // results", as did an unconfigured API code — both look like the game simply
    // isn't on BGG. The JS in scripts.js blocks the empty case in the browser;
    // this is the failsafe for when it doesn't run.
    $bggProblem = null;
    if ($query === '') {
        $bggProblem = 'empty';
    } elseif (!bgg_configured()) {
        $bggProblem = 'unconfigured';
    }
    $results = $bggProblem === null ? bgg_search($query) : [];
    tpl_render('header', ['page_title' => t('addgame_title')]);
    tpl_render('add_game_bgg_list', [
        'table'   => $table, 'query' => $query, 'results' => $results,
        'problem' => $bggProblem,
    ]);
    tpl_render('footer');
    exit;
}

/* =============================================================================
 *  GATE (default) — the first screen: name + the two add buttons (+ poll).
 * ============================================================================= */
tpl_render('header', ['page_title' => t('addgame_title')]);
tpl_render('add_game_gate', [
    'table'     => $table,
    'csrf'      => csrf_field(),
    // Offer their own library when they keep one with games in it.
    'own_pick'  => library_own_pick_enabled((int)(current_user()['id'] ?? 0)),
    'action'    => 'add_game.php',
    'show_poll' => true,             // the poll button shows here (add_poll reuses this gate)
]);
tpl_render('footer');
