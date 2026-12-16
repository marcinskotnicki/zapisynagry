<?php
/* =============================================================================
 *  cancel_vote.php — a visitor who is NOT logged in withdraws their poll vote.
 * -----------------------------------------------------------------------------
 *  A logged-in voter cancels straight from the poll card (vote.php, by user_id).
 *  A guest's vote has no account behind it, so it is found one of two ways:
 *
 *  1. FROM THIS DEVICE — a vote cast WITHOUT an email, from this browser (or,
 *     when the admin allows it, this network): listed here by name, one
 *     button each. Setting guest_cancel_vote_device (poll_guest_device_votes()).
 *  2. BY EMAIL — a vote cast WITH an address: they type it, and their vote on
 *     this option goes. Setting guest_cancel_vote; the site's verification
 *     method decides how much proof that takes:
 *       'none' / 'email_match' — typing the address is the proof;
 *       'email_code'           — a one-time code also goes to that address,
 *                                and the vote goes only when it is typed back.
 *  Under 'registered' / 'admins' verification guest entries are admin-only,
 *  so neither route is open. A vote nobody can find this way stays for the
 *  poll's owner (edit_poll.php) or an admin to remove.
 *
 *  Nothing is sent and nothing is removed on GET: the card's link only opens
 *  the page.
 * ============================================================================= */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/captcha.php';
require __DIR__ . '/inc/events.php';
require __DIR__ . '/inc/polls.php';
require_once __DIR__ . '/inc/verify.php';
require_once __DIR__ . '/inc/mail.php';     // verify_send_code()

$pgId = (int)($_GET['poll_game'] ?? $_POST['poll_game'] ?? 0);
$cand = $pgId ? db_one('SELECT * FROM poll_games WHERE id = ?', [$pgId]) : null;
if (!$cand) { redirect('index.php'); }

$poll  = db_one('SELECT * FROM polls WHERE id = ?', [$cand['poll_id']]);
$event = $poll ? db_one('SELECT * FROM events WHERE id = ?', [$poll['event_id']]) : null;
$day   = $poll ? db_one('SELECT day_index, event_id FROM event_days WHERE id = ?', [$poll['day_id']]) : null;
$back  = front_url((int)($day['day_index'] ?? 1), (int)($day['event_id'] ?? 0), '#poll-') . (int)$cand['poll_id'];

$byEmail  = poll_guest_cancel_enabled();
$byDevice = poll_guest_cancel_device_mode() !== 'off';

// The same gate as voting (a live event, sign-ups allowed), plus at least one
// of the two routes. A logged-in visitor cancels on the card, by account.
if (!$poll || !$event || (int)$event['is_archived'] === 1 || !can_signup()
    || !($byEmail || $byDevice) || current_user()) {
    redirect($back);
}

/** Remove the vote, say so, and go back to the poll. */
$remove = function ($vote) use ($cand, $pgId, $back) {
    db_run('DELETE FROM poll_votes WHERE id = ?', [(int)$vote['id']]);
    unset($_SESSION['cancel_vote'][$pgId]);
    log_action('poll_unvote', $vote['name'] . ' -> ' . $cand['name']);
    flash_set(t('vote_cancel_done'));
    redirect($back);
};

/* The vote found by email on step one, when step two (the emailed code) is
 * pending. Kept in the session by id, never taken from the form: the code
 * proves the address, and the address is what picked the vote. */
$pendingId = (int)($_SESSION['cancel_vote'][$pgId] ?? 0);
$pending   = ($byEmail && $pendingId) ? db_one('SELECT * FROM poll_votes WHERE id = ? AND poll_game_id = ? AND user_id IS NULL',
                                                [$pendingId, $pgId]) : null;
$codeStep  = $pending && verify_code_requested('vote', (int)$pending['id']);

$email = trim((string)($_POST['cemail'] ?? (guest_identity()['email'] ?? '')));
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    antibot_check('click');
    $choice = (string)($_POST['choice'] ?? '');

    if ($choice === 'device') {
        // ROUTE 1: one of the votes this browser / network cast — re-checked
        // here against the stamp, never trusted from the form.
        foreach (poll_guest_device_votes($pgId) as $v) {
            if ((int)$v['id'] === (int)($_POST['vote'] ?? 0)) $remove($v);
        }
        $error = t('vote_cancel_device_gone');
    } elseif (!$byEmail) {
        $error = t('vote_cancel_device_gone');
    } elseif ($choice === 'code' && $codeStep) {
        // ROUTE 2, step two: the code that went to the vote's address.
        if (verify_check_code('vote', (int)$pending['id'], $pending['email'], $_POST['vcode'] ?? '')) {
            $remove($pending);
        }
        $error = t('verify_failed');
        // Too many wrong guesses destroy the code: back to step one.
        $codeStep = verify_code_requested('vote', (int)$pending['id']);
    } elseif (!captcha_verify('verify')) {
        $error = t('error_captcha');
    } elseif (!email_valid($email)) {
        $error = t('error_email_invalid');
    } elseif (!($vote = poll_guest_vote_by_email($pgId, $email))) {
        $error = t('vote_cancel_not_found');
    } elseif (verify_decision(null, $vote['email']) === 'email_code') {
        // ROUTE 2, step one under 'email_code': the address picked the vote;
        // a code to that same address proves it is theirs. Nothing removed yet.
        verify_send_code('vote', (int)$vote['id'], $vote['email']);
        verify_mark_requested('vote', (int)$vote['id']);
        $_SESSION['cancel_vote'][$pgId] = (int)$vote['id'];
        $codeStep = true;
    } else {
        // 'none' / 'email_match': knowing the address is the proof.
        $remove($vote);
    }
}

tpl_render('header', ['page_title' => t('vote_cancel_title')]);
tpl_render('vote_cancel', [
    'cand'         => $cand,
    'device_votes' => poll_guest_device_votes($pgId),
    'by_email'     => $byEmail,
    'email'        => $email,
    'code_step'    => $codeStep,
    'error'        => $error,
    'back'         => $back,
    'captcha'      => $byEmail ? captcha_html('verify') : '',
    'csrf'         => csrf_field(),
]);
tpl_render('footer');
