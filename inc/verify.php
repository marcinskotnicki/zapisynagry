<?php
/* =============================================================================
 *  inc/verify.php — edit/delete permission + verification.
 * -----------------------------------------------------------------------------
 *  Encapsulates the agreed tree for who may edit/delete a game or a player, and
 *  what challenge (if any) a non-owner must pass. Shared by player removal,
 *  game edit, and game delete.
 *
 *  A "target" is identified by:
 *    $ownerUserId : the account that created it (NULL if added while unregistered)
 *    $email       : the email stored on it (may be NULL/'')
 *
 *  Decision values returned by verify_decision():
 *    'allow'       : proceed, no challenge
 *    'deny'        : not permitted at all
 *    'email_code'  : must enter a 6-digit code we email to $email
 *    'email_match' : must retype $email (case-insensitive)
 *
 *  HOW THE PIECES FIT TOGETHER in a controller:
 *    1. verify_can_show_buttons($ownerId)  -> decide whether to render edit/delete
 *    2. verify_decision($ownerId, $email)  -> 'allow'|'deny'|'email_code'|'email_match'
 *    3. for a challenge, render the gate; on submit call verify_passes(...)
 *    The two leaf checks (verify_check_email / verify_check_code) are wrapped by
 *    verify_passes() so callers don't branch on the method themselves.
 *
 *  WHY THIS DESIGN: content added by people who weren't logged in has no account
 *  to tie ownership to, so the admin chooses how strangers prove they're the one
 *  who added it (retype the email, or a one-time emailed code), or whether to
 *  require login (then only your own entries), to allow anyone, or to leave
 *  everything to admins. Guest content with no email has nothing to verify
 *  against; noemail_edit_mode decides it under the two email methods.
 *  Registered content is owner-only (admin-only under 'admins').
 * ============================================================================= */

/* Wrong guesses allowed against one emailed code before it is thrown away.
 * Low on purpose: somebody reading their own code out of an email gets it
 * right, and a handful of retries covers a mistyped digit. Destroying the code
 * rather than locking the account out is deliberate — the owner can always
 * request a fresh one by mail, which an attacker cannot read. */
const VERIFY_MAX_ATTEMPTS = 5;

/**
 * Current user's id, or null.
 * Thin wrapper so the rest of the file reads cleanly.
 * @return int|null
 */
function verify_uid() {
    return current_user()['id'] ?? null;
}

/**
 * The verification methods the admin can pick, in dropdown order.
 *   'none'        anyone may edit/delete guest-added content
 *   'registered'  logged-in users manage only their OWN entries; guest-added
 *                 content (nobody's own) is left to admins
 *   'email_code'  a one-time code is emailed to the stored address
 *   'email_match' the stored email must be retyped
 *   'admins'      only admins — not even the owning account may
 * @return string[]
 */
function verify_methods() {
    return ['none', 'registered', 'email_code', 'email_match', 'admins'];
}

/**
 * Does the "entries without an email" dropdown (noemail_edit_mode) apply
 * under the current verification method?
 *
 * Only under the two EMAIL methods — the only ones where an email matters.
 * The others treat every guest entry alike, email or not:
 *   'none'       — all open; locking the email-less ones would protect them
 *                  BETTER than the ones whose owner left an address;
 *   'registered' — guest entries belong to nobody's account, so admin-only;
 *   'admins'     — everything is admin-only.
 * @return bool
 */
function verify_noemail_applies() {
    return in_array(opt('verification_method'), ['email_code', 'email_match'], true);
}

/** The values noemail_edit_mode may take. */
function verify_noemail_modes() {
    return ['everyone', 'browser', 'browser_ip', 'admins'];
}

/**
 * Who may change guest entries without an email, in effect: 'everyone' when
 * the dropdown does not apply (see above), else its value.
 * @return string  'everyone' | 'browser' | 'browser_ip' | 'admins'
 */
function verify_noemail_mode() {
    if (!verify_noemail_applies()) return 'everyone';
    $m = (string)opt('noemail_edit_mode');
    return in_array($m, verify_noemail_modes(), true) ? $m : 'everyone';
}

/**
 * Are guest entries without an email restricted to admins (effective value)?
 * @return bool
 */
function verify_noemail_admins_only() {
    return verify_noemail_mode() === 'admins';
}

/**
 * May the current visitor change this email-less guest entry?
 * 'everyone' → yes; 'admins' → no (admins never get here); 'browser' /
 * 'browser_ip' → only the visitor who made it (guest_stamp_matches()).
 * Without the row (an old caller) the device modes cannot tell, so: no.
 * @param array|null $row  The entry, with its guest_device / guest_ip.
 * @return bool
 */
function verify_noemail_allows($row = null) {
    $m = verify_noemail_mode();
    if ($m === 'everyone') return true;
    if ($m === 'admins')   return false;
    return guest_stamp_matches($row, $m === 'browser_ip');
}

/**
 * Is this (guest-added) target locked because it has no email and the admin
 * restricted such entries to admins? Callers check the owner first: entries
 * tied to an account are never affected.
 *
 * @param string|null $email
 * @return bool
 */
function verify_noemail_locked($email) {
    return verify_email_blank($email) && verify_noemail_admins_only();
}

/** @return bool  No usable email stored (NULL, '' or whitespace). */
function verify_email_blank($email) {
    return $email === null || trim((string)$email) === '';
}

/**
 * Should the edit/delete buttons even be shown for this target?
 *
 * Shown exactly when verify_decision() would not refuse outright — so a
 * button never leads to a silent bounce. A challenge ('email_code' /
 * 'email_match') still shows the button: the challenge is behind it.
 *
 * $email === false means the caller didn't pass the stored email; then an
 * email-blind approximation is used (an email-less guest entry is assumed to
 * have one, so the no-email lock is not applied). Every card passes it today;
 * the fallback is for safety only.
 *
 * This governs VISIBILITY only; it never authorises the action by itself —
 * every controller re-checks verify_decision().
 *
 * @param int|null          $ownerUserId
 * @param string|null|false $email
 * @param array|null        $row   The entry itself — needed when email-less
 *                                 guest entries are kept to the browser that
 *                                 made them (noemail_edit_mode).
 * @return bool
 */
function verify_can_show_buttons($ownerUserId, $email = false, $row = null) {
    return verify_decision($ownerUserId, $email === false ? '?' : $email, $row) !== 'deny';
}

/**
 * Decide what's required to act on the target. See header for return values.
 *
 * Order of reasoning:
 *   1. Admins do anything.
 *   2. 'admins' method: nobody else — not even the owning account.
 *   3. Registered-added content -> its owner only (no challenge), everyone
 *      else denied.
 *   4. Unregistered-added (guest) content, by method:
 *        'none'       -> allowed to anyone (whatever the email);
 *        'registered' -> denied: it is nobody's own, so it is left to admins;
 *        email methods: with NO email there's nothing to verify against, so
 *          noemail_edit_mode decides ('everyone' allows, 'admins' denies,
 *          'browser' / 'browser_ip' allow only the visitor who made it);
 *          with an email, the method's challenge.
 *
 * @param int|null    $ownerUserId
 * @param string|null $email
 * @param array|null  $row  The entry (for its guest_device / guest_ip).
 * @return string  'allow' | 'deny' | 'email_code' | 'email_match'
 */
function verify_decision($ownerUserId, $email, $row = null) {
    if (is_admin()) return 'allow';

    $method = opt('verification_method');
    if ($method === 'admins') return 'deny';           // not even the owner

    // Registered-added content: only the owner, no challenge; nobody else.
    if ($ownerUserId !== null) {
        $uid = verify_uid();
        return ($uid !== null && (int)$ownerUserId === (int)$uid) ? 'allow' : 'deny';
    }

    // Unregistered-added content: governed by the admin's verification method.
    if ($method === 'none')          return 'allow';
    if ($method === 'registered')    return 'deny';    // only your OWN entries
    if (verify_email_blank($email))  return verify_noemail_allows($row) ? 'allow' : 'deny';
    if ($method === 'email_code')    return 'email_code';
    if ($method === 'email_match')   return 'email_match';
    return 'allow';   // unknown/blank method -> permissive default
}

/**
 * May the current visitor end this poll's voting early?
 *
 * Account-only by design: the proposer's own account, or an admin. Under the
 * 'admins' method the proposer loses it too, like every other change.
 *
 * @param array $poll  A polls row.
 * @return bool
 */
function verify_can_end_poll($poll) {
    if (is_admin()) return true;
    if (opt('verification_method') === 'admins') return false;
    $uid = verify_uid();
    return $uid !== null && (int)($poll['proposer_user_id'] ?? 0) !== 0
        && (int)$poll['proposer_user_id'] === (int)$uid;
}

/* ---- email_match --------------------------------------------------------- *
 * The challenger retypes the email that's on the target. We compare case-
 * insensitively and trimmed, so "Bob@X.io " matches "bob@x.io".
 * --------------------------------------------------------------------------- */

/**
 * Case-insensitive match of the retyped email against the stored one.
 * Returns false if there's no stored email (can't match against nothing).
 * @return bool
 */
function verify_check_email($storedEmail, $inputEmail) {
    return $storedEmail !== null && $storedEmail !== ''
        && strcasecmp(trim((string)$inputEmail), trim((string)$storedEmail)) === 0;
}

/* ---- email_code ---------------------------------------------------------- *
 * We email a 6-digit code to the stored address; the challenger types it back.
 * Codes live in the verification_codes table, scoped by (target_type, target_id)
 * and expire after 30 minutes.
 * --------------------------------------------------------------------------- */

/**
 * Has a code already been asked for, for this target, in this session?
 *
 * The confirm screen has two shapes: "email me a code", and "type the code".
 * This says which to render.
 *
 * Kept in the SESSION rather than inferred from the code row, because a code
 * that was issued and has since expired should put somebody back on the first
 * step rather than at a box they can no longer satisfy.
 *
 * @param string $targetType
 * @param int    $targetId
 * @return bool
 */
function verify_code_requested($targetType, $targetId) {
    // Did this visitor ask?
    if (empty($_SESSION['verify_requested'][$targetType . ':' . (int)$targetId])) return false;

    /* AND IS THERE STILL A CODE TO TYPE IN? The session flag alone was not
     * enough: it survives the code being used or expiring, which left the page
     * showing a code box for a code that no longer existed and no way to ask
     * for another. Reported as "it asks for a code but never sends one".
     *
     * The two also share a key across pages — edit_game and delete_game both
     * mark 'game:N', which is right while a code is live (the same code
     * authorises both) and wrong once it is gone.
     *
     * Checking the row makes the step self-correcting: no live code, back to
     * the asking step. */
    return (int)db_val(
        'SELECT COUNT(*) FROM verification_codes
          WHERE target_type = ? AND target_id = ? AND expires_at > ?',
        // gmdate, not date: expires_at is written in UTC (see verify_send_code),
        // and comparing it against local time made a fresh code look expired
        // wherever the server is not on UTC.
        [$targetType, (int)$targetId, gmdate('Y-m-d H:i:s')]
    ) > 0;
}

/**
 * Remember that this visitor asked for a code.
 *
 * @param string $targetType
 * @param int    $targetId
 * @return void
 */
function verify_mark_requested($targetType, $targetId) {
    $_SESSION['verify_requested'][$targetType . ':' . (int)$targetId] = true;
}

/**
 * Forget it — the code was used, or they backed out.
 *
 * @param string $targetType
 * @param int    $targetId
 * @return void
 */
function verify_clear_requested($targetType, $targetId) {
    unset($_SESSION['verify_requested'][$targetType . ':' . (int)$targetId]);
}


/**
 * Generate, store, and email a 6-digit code for a target. Returns the code.
 *
 * Deletes any earlier codes for the same target first, so only the most recent
 * code can be used (re-requesting invalidates the old one).
 *
 * @param string $targetType  e.g. 'game'.
 * @param int    $targetId    The game id.
 * @param string $email       Where to send it (the stored address).
 * @return string  The generated code (also returned for tests/logging).
 */
function verify_send_code($targetType, $targetId, $email) {
    // Clear any earlier codes for this target so only the latest is valid.
    db_run('DELETE FROM verification_codes WHERE target_type = ? AND target_id = ?',
           [$targetType, $targetId]);

    $code    = sprintf('%06d', random_int(0, 999999));   // zero-padded 6 digits
    $expires = gmdate('Y-m-d H:i:s', time() + 1800);     // 30 minutes (UTC, matches DB)
    db_run('INSERT INTO verification_codes (target_type, target_id, email, code, expires_at)
            VALUES (?,?,?,?,?)', [$targetType, $targetId, $email, $code, $expires]);

    send_mail($email, t('verify_email_subject'), t('verify_email_body', $code));
    return $code;
}

/**
 * Verify a submitted code; consume all codes for the target on success.
 *
 * The WHERE clause checks target, email, exact code, AND non-expiry in one shot.
 * On success we delete every code for the target so a code can't be replayed.
 *
 * @return bool
 */
function verify_check_code($targetType, $targetId, $email, $code) {
    /* The candidate row is fetched WITHOUT matching on the code, so that a
     * wrong guess can be counted. Matching on it in the query — as this used
     * to — meant a miss simply returned nothing, with nowhere to record that it
     * had happened: six digits inside a thirty-minute window, guessable at
     * moderate request volume, and this is the gate that protects other
     * people's entries. */
    $row = db_one(
        'SELECT id, code, attempts FROM verification_codes
         WHERE target_type = ? AND target_id = ? AND email = ? AND expires_at >= ?',
        [$targetType, $targetId, $email, gmdate('Y-m-d H:i:s')]
    );
    if (!$row) return false;

    // hash_equals: the comparison should not leak the answer through timing.
    if (hash_equals((string)$row['code'], trim((string)$code))) {
        db_run('DELETE FROM verification_codes WHERE target_type = ? AND target_id = ?',
               [$targetType, $targetId]);                // one-shot: consume on success
        /* And forget that a code was asked for. The step check tolerates a
         * stale flag — it also requires a live code — but leaving one behind
         * means the session accumulates markers for every target ever touched,
         * for no reason. */
        verify_clear_requested($targetType, $targetId);
        return true;
    }

    /* A wrong guess. Past the limit the code is DESTROYED rather than merely
     * locked out: the owner can ask for a fresh one by mail, which is exactly
     * what an attacker cannot do. */
    $attempts = (int)$row['attempts'] + 1;
    if ($attempts >= VERIFY_MAX_ATTEMPTS) {
        db_run('DELETE FROM verification_codes WHERE target_type = ? AND target_id = ?',
               [$targetType, $targetId]);
        // Destroyed, so there is nothing left to type: put the ask step back
        // rather than leaving a box that cannot be satisfied.
        verify_clear_requested($targetType, $targetId);
    } else {
        db_run('UPDATE verification_codes SET attempts = ? WHERE id = ?', [$attempts, (int)$row['id']]);
    }
    return false;
}

/**
 * Convenience: given a decision and the POSTed challenge fields, did the user
 * pass? ('allow' always passes here; 'deny' never reaches this.)
 *
 * Reads the two challenge inputs by their form field names:
 *   email_match -> $post['vemail'],  email_code -> $post['vcode'].
 *
 * @param string $decision   From verify_decision().
 * @param string $targetType
 * @param int    $targetId
 * @param string $email      Stored email on the target.
 * @param array  $post       Usually $_POST.
 * @return bool
 */
function verify_passes($decision, $targetType, $targetId, $email, $post) {
    switch ($decision) {
        case 'allow':       return true;
        case 'email_match': return verify_check_email($email, $post['vemail'] ?? '');
        case 'email_code':  return verify_check_code($targetType, $targetId, $email, $post['vcode'] ?? '');
        default:            return false;   // 'deny' or unknown
    }
}
