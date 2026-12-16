<?php
/* =============================================================================
 *  vote.php — vote for a poll candidate (or cancel a vote).
 * -----------------------------------------------------------------------------
 *  Voting reuses the assign-player fields (name / email / knows-rules). After a
 *  vote is recorded we check the poll: if the candidate reached its threshold,
 *  poll_check_resolve() turns it into a real game and the poll vanishes, and we
 *  redirect straight to the new game card.
 *
 *  The 'action' field is 'vote' (default) or 'cancel'. Cancelling HERE is for
 *  logged-in users, whose vote is found by their account. Guests withdraw a
 *  vote on cancel_vote.php — by the email address they voted with, or, for a
 *  vote cast without one, from the same browser / network.
 * ============================================================================= */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/captcha.php';
require __DIR__ . '/inc/events.php';
require __DIR__ . '/inc/polls.php';
require __DIR__ . '/inc/notify.php';   // poll_check_resolve() may send the conclusion email

$pgId = (int)($_GET['poll_game'] ?? $_POST['poll_game'] ?? 0);   // the candidate id
$cand = $pgId ? db_one('SELECT * FROM poll_games WHERE id = ?', [$pgId]) : null;
if (!$cand) { redirect('index.php'); }

$poll  = db_one('SELECT * FROM polls WHERE id = ?', [$cand['poll_id']]);
$event = $poll ? db_one('SELECT * FROM events WHERE id = ?', [$poll['event_id']]) : null;
// event_id too — see front_url(); without it the redirect can land on a
// different event's day of the same number.
$day   = $poll ? db_one('SELECT day_index, event_id FROM event_days WHERE id = ?', [$poll['day_id']]) : null;
$activeDay = (int)($day['day_index'] ?? 1);

// Live event + permitted to sign up (voting == joining a potential game).
if (!$poll || !$event || (int)$event['is_archived'] === 1 || !can_signup()) {
    redirect('index.php');
}

$u = current_user();
$uid = $u['id'] ?? null;
// Guests get their last-used name/email prefilled so voting for several games
// isn't several retypes (logged-in users use their account details).
$guest = guest_identity();
$form = [
    'name'  => $_POST['name']  ?? ($u['display_name'] ?? $guest['name']),
    'email' => $_POST['email'] ?? ($u['email'] ?? $guest['email']),
    // No default: the question must be answered — see knows_from_post().
    'knows' => knows_from_post($_POST),
];
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? 'vote';

    if ($action === 'cancel') {
        // Only logged-in users can cancel (we can identify their vote by user_id).
        if ($uid) {
            db_run('DELETE FROM poll_votes WHERE poll_game_id = ? AND user_id = ?', [$pgId, $uid]);
            log_action('poll_unvote', $cand['name']);
        }
        redirect(front_url($activeDay, (int)($day['event_id'] ?? 0), '#poll-') . (int)$cand['poll_id']);
    }

    // Recording a vote: a logged-in user can't vote twice for the same candidate.
    antibot_check('click');
    if (!captcha_verify('signup')) { flash_set(t('error_captcha'), 'error'); redirect('index.php'); }
    if ($uid && poll_user_voted($pgId, $uid)) {
        redirect(front_url($activeDay, (int)($day['event_id'] ?? 0), '#poll-') . (int)$cand['poll_id']);   // already voted; no duplicate
    }

    $form['name']  = trim((string)$form['name']);
    $form['email'] = trim((string)$form['email']);
    // Already validated by knows_from_post(): 0..2, or null when unanswered.

    // Data-protection consent, when the admin configured wording and the
    // visitor is not signed in. Checked here rather than trusting the
    // checkbox's `required` attribute, which a client can simply not send.
    if (!consent_ok()) {
        $error = t('gdpr_required');
    } elseif ($form['name'] === '') {
        $error = t('error_signup_name');
    } elseif ($form['knows'] === null) {
        /* Enforced here, not only by the select's `required`: a browser that
         * ignores it, or a hand-built POST, must not slip through to the
         * optimistic default this used to fall back on. */
        $error = t('error_knows_required');
    } elseif (email_required_for_poll($poll) && $form['email'] === '') {
        // Required globally (mode 1) or because THIS poll's proposer demands it.
        $error = t('error_email_required');
    } elseif ($form['email'] !== '' && !email_valid($form['email'])) {
        $error = t('error_email_invalid');   // non-empty but not X@Y.Z-shaped
    } elseif ($form['email'] !== '' && db_val(
            'SELECT 1 FROM poll_votes WHERE poll_game_id = ? AND email = ? COLLATE NOCASE',
            [$pgId, $form['email']])) {
        // Anti-rigging: one vote per email per OPTION (case-insensitive). Guests
        // without an email can't be deduplicated this way — that's as far as a
        // no-registration flow can reasonably go.
        $error = t('vote_email_dup');
    } else {
        db_run(
            'INSERT INTO poll_votes (poll_game_id, poll_id, name, email, knows_rules, user_id, notify)
             VALUES (?,?,?,?,?,?,?)',
            [$pgId, $cand['poll_id'], $form['name'],
             $form['email'] !== '' ? $form['email'] : null, $form['knows'], $uid,
             // Whether this voter wants the emails about the poll.
             notify_flag_from_post($_POST)]
        );
        guest_stamp_row('poll_votes', (int)db()->lastInsertId());   // "this browser cast it"
        notify_remember_choice(notify_flag_from_post($_POST));
        log_action('poll_vote', $form['name'] . ' -> ' . $cand['name']);
        // Remember the agreement so the next form starts ticked. Only after a
        // successful submission, so the cookie can never record consent for
        // something that was refused.
        consent_remember();
        guest_identity_remember($form['name'], $form['email']);   // prefill next time

        // Did this vote push the candidate over its threshold? If so it's now a game.
        $newGameId = poll_check_resolve($cand['poll_id']);
        /* Tell the proposer, when they asked to hear about every vote — but
         * not about the vote that just ENDED the poll: the conclusion email
         * has already gone to them, and says more. $poll was read before the
         * vote, which is fine: only its settings are used, and the count is
         * read fresh. */
        if (!$newGameId) {
            notify_poll_vote($poll, $cand, $form['name'], $form['email'], (int)($uid ?? 0));
        }
        if ($newGameId) {
            redirect(front_url($activeDay, (int)($day['event_id'] ?? 0), '#game-') . $newGameId);
        }
        redirect(front_url($activeDay, (int)($day['event_id'] ?? 0), '#poll-') . (int)$cand['poll_id']);
    }
}

tpl_render('header', ['page_title' => t('vote_title')]);
tpl_render('vote_form', [
    'cand'  => $cand,
    'poll'  => $poll,      // for the per-poll email-required marker
    'form'  => $form,
    'error' => $error,
    'csrf'  => csrf_field(),
]);
tpl_render('footer');
