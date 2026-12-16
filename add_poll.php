<?php
/* =============================================================================
 *  add_poll.php — create a poll on a table.
 * -----------------------------------------------------------------------------
 *  The poll is built up in the SESSION ($_SESSION['poll_draft']) so an
 *  unfinished poll never shows to other visitors, and is only written to the
 *  database on "Finish". This screen carries the poll-level fields
 *  (proposer/time/rules/comment/add-self) plus the candidate games added so far,
 *  with "add game to the poll", per-candidate remove, "cancel", and "Finish".
 *
 *  The 'do' field says which button was pressed:
 *    addgame   -> jump to add_poll_game.php to append a candidate
 *    edit:<idx> -> open candidate #idx in add_poll_game.php's form, to change it
 *    rem:<idx> -> remove candidate #idx from the draft
 *    cancel    -> discard the draft
 *    finish    -> validate + persist the poll (and seed proposer self-votes)
 *  On every POST we first capture edits to the poll-level fields, so they're
 *  never lost regardless of which button was clicked.
 * ============================================================================= */
require __DIR__ . '/inc/bootstrap.php';
// Starting/continuing a NEW poll draft supersedes any parked live-edit target,
// so add_poll_game.php can't mistake one flow for the other.
unset($_SESSION['poll_live_edit']);
require __DIR__ . '/inc/events.php';
require __DIR__ . '/inc/polls.php';
require __DIR__ . '/inc/notify.php';
require __DIR__ . '/inc/mailing.php';

$tableId = (int)($_GET['table'] ?? $_POST['table'] ?? 0);
$table   = $tableId ? db_one('SELECT * FROM game_tables WHERE id = ?', [$tableId]) : null;
if (!$table) { http_response_code(404); exit('Unknown table.'); }

$event = db_one('SELECT * FROM events WHERE id = ?', [$table['event_id']]);
$day   = db_one('SELECT * FROM event_days WHERE id = ?', [$table['day_id']]);

// Live event + polls enabled + permitted to add.
if (!$event || (int)$event['is_archived'] === 1 || !opt_bool('allow_polls') || !can_add_games()) {
    redirect('index.php');
}
$activeDay = (int)$day['day_index'];

// (Re)initialise the draft when there isn't one for THIS table (switching tables
// starts a fresh poll). Proposer name/email prefill from the logged-in user.
$u = current_user();
if (!isset($_SESSION['poll_draft']) || (int)($_SESSION['poll_draft']['table_id'] ?? 0) !== $tableId) {
    $_SESSION['poll_draft'] = [
        'table_id'      => $tableId,
        'name'          => $u['display_name'] ?? '',
        'email'         => $u['email'] ?? '',
        'comment'       => '',
        // Same "next free slot" suggestion the add-game form uses: the end of
        // the last game on this table, falling back to the day's opening hour
        // for an empty table.
        'start_time'    => event_next_start_time($tableId, $day['start_time']),
        'explain_rules' => 0,
        'add_self'      => 1,
        'require_email' => 0,           // per-poll email rule (shown only in option mode 2)
        'allow_others'  => 0,           // opt-in: let anyone add candidate games
        'show_results'  => 1,           // show who voted for what — ON by default for a new poll
        'others_library'=> 0,           // opt-in: others may only add from MY library
        'wait_deadline' => 0,           // opt-in: run to the deadline instead of ending on the first full candidate
        'notify_votes'  => 0,           // opt-in: email me about every vote (and options others add)
        'revert_mode'   => 'off',       // if somebody leaves the game it becomes: nothing / back to the poll
        // Voting closes this many hours BEFORE the poll's start; admin default,
        // overridable per poll on the form. 0 = no automatic deadline.
        'deadline_hours' => opt_int('poll_default_deadline_hours'),
        'games'         => [],          // candidate list, each an assoc array
    ];
}
$draft = &$_SESSION['poll_draft'];     // reference: edits below mutate the session
// The draft can be OLDER than the login (e.g. first opened while logged out and
// abandoned — with persistent logins such drafts linger). Backfill only BLANK
// proposer fields from the account, so a stale draft still greets a logged-in
// user with their own details, while anything they actually typed is kept.
if ($u) {
    if ($draft['name']  === '') $draft['name']  = $u['display_name'];
    if ($draft['email'] === '') $draft['email'] = $u['email'];
}
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? '';

    // Whatever button was pressed, capture edits to the poll-level fields first
    // (so navigating to add a game doesn't drop the proposer's typed details).
    $draft['name']          = trim($_POST['name'] ?? '');
    $draft['email']         = trim($_POST['email'] ?? '');
    $draft['comment']       = trim($_POST['comment'] ?? '');
    $draft['start_time']    = is_valid_time($_POST['start_time'] ?? '') ? $_POST['start_time'] : $draft['start_time'];
    $draft['explain_rules'] = min(2, max(0, (int)($_POST['explain_rules'] ?? 0)));
    $draft['add_self']      = isset($_POST['add_self']) ? 1 : 0;
    // Per-poll email rule: only meaningful (and only on the form) in mode 2.
    $draft['require_email'] = (email_require_mode() === 2 && isset($_POST['require_email'])) ? 1 : 0;
    $draft['allow_others']  = isset($_POST['allow_others']) ? 1 : 0;
    $draft['show_results']  = isset($_POST['show_results']) ? 1 : 0;
    $draft['others_library'] = isset($_POST['others_library']) ? 1 : 0;
    // Honoured only while the club offers it — a hand-built POST cannot switch
    // on something the form no longer shows.
    $draft['wait_deadline'] = poll_wait_allowed() && isset($_POST['wait_deadline']) ? 1 : 0;
    $draft['deadline_hours'] = max(0, (int)($_POST['deadline_hours'] ?? $draft['deadline_hours']));
    // Only while the club sends notifications at all — the box is not on the
    // form otherwise, and a hand-built POST must not store a promise of mail.
    $draft['notify_votes'] = notify_enabled() && isset($_POST['notify_votes']) ? 1 : 0;
    // Unknown values (a hand-built POST) fall back to "do nothing".
    $draft['revert_mode'] = poll_revert_mode_clean($_POST['revert_mode'] ?? 'off');

    if ($do === 'addgame') {
        redirect('add_poll_game.php?table=' . $tableId);   // go append a candidate

    } elseif (strpos($do, 'edit:') === 0) {
        // Edit a candidate already in the draft (button value "edit:<idx>").
        $idx = (int)substr($do, 5);
        if (isset($draft['games'][$idx])) {
            redirect('add_poll_game.php?table=' . $tableId . '&edit_draft=' . $idx);
        }
        redirect('add_poll.php?table=' . $tableId);

    } elseif (strpos($do, 'rem:') === 0) {
        // Remove a candidate by index (button value is "rem:<idx>").
        $idx = (int)substr($do, 4);
        if (isset($draft['games'][$idx])) {
            array_splice($draft['games'], $idx, 1);        // re-indexes the array
        }
        redirect('add_poll.php?table=' . $tableId);

    } elseif ($do === 'cancel') {
        unset($_SESSION['poll_draft']);                    // discard the whole draft
        redirect(front_url($activeDay, (int)($day['event_id'] ?? 0)));

    } elseif ($do === 'finish') {
        antibot_check('form');
        // Data-protection consent, when the admin configured wording and the
        // visitor is not signed in. Checked here rather than trusting the
        // checkbox's `required` attribute, which a client can simply not send.
        if (!consent_ok()) {
            $error = t('gdpr_required');
        } elseif (empty($draft['games'])) {
            $error = t('poll_need_game');                  // a poll needs at least one candidate
        } elseif (!start_within_event_hours($draft['start_time'], $day)) {
            $error = t('error_start_outside_hours');       // rule on + start outside the day's window
        } elseif ((int)$draft['require_email'] === 1 && $draft['email'] === '') {
            // The proposer demands emails from voters -> their own is mandatory.
            $error = t('error_email_required');
        } elseif ((int)($draft['notify_votes'] ?? 0) === 1 && $draft['email'] === '') {
            // Asked to be emailed, but gave nowhere to send it.
            $error = t('error_notify_votes_email');
        } elseif ($draft['email'] !== '' && !email_valid($draft['email'])) {
            $error = t('error_email_invalid');             // non-empty but not X@Y.Z-shaped
        } else {
            // Persist poll + candidates (+ optional proposer self-votes) atomically.
            db()->beginTransaction();
            try {
                // Deadline: N hours before the poll's planned start. The helper
                // owns the overnight rollover and the "already past -> +1h"
                // clamp; 0 hours means no automatic deadline (null).
                $deadline = poll_deadline_from_hours($day, $draft['start_time'], $draft['deadline_hours']);
                db_run(
                    'INSERT INTO polls
                     (table_id,event_id,day_id,proposer_name,proposer_email,proposer_user_id,
                      comment,start_time,explain_rules,require_email,allow_others_add,show_results,others_from_library,add_self,wait_for_deadline,deadline,notify_owner,notify_votes,revert_mode)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    [
                        $tableId, $event['id'], $day['id'],
                        $draft['name'] !== '' ? $draft['name'] : null,
                        $draft['email'] !== '' ? $draft['email'] : null,
                        $u['id'] ?? null,
                        $draft['comment'] !== '' ? $draft['comment'] : null,
                        $draft['start_time'], $draft['explain_rules'],
                        (int)$draft['require_email'], (int)$draft['allow_others'],
                        (int)$draft['show_results'], (int)$draft['others_library'], $draft['add_self'],
                        (int)$draft['wait_deadline'],
                        $deadline,
                        // Whether the proposer wants the emails about it.
                        notify_flag_from_post($_POST),
                        // ...and the per-vote ones, asked separately.
                        (int)($draft['notify_votes'] ?? 0),
                        poll_revert_mode_clean($draft['revert_mode'] ?? 'off'),
                    ]
                );
                $pollId = (int)db()->lastInsertId();
                guest_stamp_row('polls', $pollId);                   // "this browser proposed it"

                // Insert each candidate; collect their new ids for self-voting.
                $cg = db()->prepare(
                    'INSERT INTO poll_games
                     (poll_id,name,length_minutes,weight,max_players,thumbnail,bgg_id,language,required_players,manual_link,link,from_club)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
                );
                $candIds = [];
                foreach ($draft['games'] as $g) {
                    $cg->execute([
                        $pollId, $g['name'], $g['length_minutes'], $g['weight'], $g['max_players'],
                        $g['thumbnail'] !== '' ? $g['thumbnail'] : null,
                        $g['bgg_id'] ?: null,
                        $g['language'] !== '' ? $g['language'] : null,
                        $g['required_players'],
                        !empty($g['manual_link']) ? $g['manual_link'] : null,
                        // ?? '' so a draft parked in the session BEFORE this
                        // field existed still writes cleanly rather than
                        // tripping an undefined-index notice.
                        !empty($g['link']) ? $g['link'] : null,
                        // Same caution: a draft from before this field has none.
                        (int)($g['from_club'] ?? 0),
                    ]);
                    $candIds[] = (int)db()->lastInsertId();
                }

                // "Add yourself as first player" => one proposer vote per candidate.
                if ($draft['add_self'] && $draft['name'] !== '') {
                    $vstmt = db()->prepare(
                        'INSERT INTO poll_votes (poll_game_id,poll_id,name,email,knows_rules,user_id)
                         VALUES (?,?,?,?,?,?)'
                    );
                    foreach ($candIds as $cid) {
                        $vstmt->execute([
                            $cid, $pollId, $draft['name'],
                            $draft['email'] !== '' ? $draft['email'] : null,
                            null, $u['id'] ?? null,
                        ]);
                        guest_stamp_row('poll_votes', (int)db()->lastInsertId());
                    }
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
                notify_remember_choice(notify_flag_from_post($_POST));
                log_action('poll_create', $draft['name'] . ' (' . count($draft['games']) . ' games)');
                // Remember the agreement so the next form starts ticked. Only after a
                // successful submission, so the cookie can never record consent for
                // something that was refused.
                consent_remember();
                unset($_SESSION['poll_draft']);            // draft persisted -> clear it
                // Mailing list, after the commit — see add_game.php. If the
                // seeded votes resolve the poll below, subscribers still get a
                // useful link: the poll anchor simply won't match, and the page
                // opens on the right day either way.
                mailing_notify_new_item((int)$event['id'], $draft['name'] !== '' ? $draft['name'] : t('ml_a_poll'),
                                        (int)$day['id'], $draft['start_time'], 'poll-' . $pollId, true);
                // Seeded votes might already settle a candidate (e.g. required 1),
                // in which case this resolves the poll into a game immediately —
                // then jump to the game card; otherwise jump to the new poll.
                $newGameId = poll_check_resolve($pollId);
                if ($newGameId) {
                    redirect(front_url($activeDay, (int)($day['event_id'] ?? 0), '#game-') . $newGameId);
                }
                redirect(front_url($activeDay, (int)($day['event_id'] ?? 0), '#poll-') . $pollId);
            }
        }
    }
}

tpl_render('header', ['page_title' => t('addpoll_title')]);
tpl_render('poll_main', [
    // Offer the restriction only to a proposer who has a library to restrict to.
    'can_restrict_library' => poll_can_restrict_to_library(null, (int)(current_user()['id'] ?? 0)),
    'table' => $table,
    'draft' => $draft,
    'error' => $error,
    'csrf'  => csrf_field(),
]);
tpl_render('footer');
