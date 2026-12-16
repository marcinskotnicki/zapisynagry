<?php
/* =============================================================================
 *  inc/polls.php — poll vote tallying and resolution.
 * -----------------------------------------------------------------------------
 *  A poll holds candidate games (poll_games); people vote (poll_votes) for one
 *  or more candidates. Unless the poll opted to wait for its deadline (the
 *  wait_for_deadline column), the moment a candidate's votes reach its required_players
 *  threshold, the poll RESOLVES: that candidate becomes a real game on the table,
 *  everyone who voted for it is assigned as a player (overflow past max_players
 *  goes to the reserve list), and the whole poll is deleted.
 *
 *  DATA MODEL: polls 1—* poll_games (candidates) 1—* poll_votes. Deleting the
 *  poll cascades both children away (FK ON DELETE CASCADE in database.sql),
 *  which is how resolution "cleans up" in one statement.
 *
 *  WHO CALLS WHAT: vote.php records a vote then calls poll_check_resolve();
 *  add_poll.php also calls it on "Finish" in case seeded proposer self-votes
 *  already meet a threshold. poll_full() is the read side, used by the templates.
 * ============================================================================= */

/**
 * Vote count for a candidate.
 * @param int $pollGameId  A poll_games row id.
 * @return int
 */
/**
 * "Saturday 2026-11-21 18:00" — the day a poll sits on plus its start time, for
 * emails. Somebody at a club running several events can have more than one
 * poll going, and "your poll" alone does not say which.
 *
 * Assembled defensively: a missing day row gives '' (callers then use their
 * shorter wording) rather than a sentence with a gap in it.
 *
 * @param array $poll  polls row (needs day_id, start_time).
 * @return string
 */
function poll_when_text($poll) {
    $dayRow = db_one('SELECT * FROM event_days WHERE id = ?', [(int)($poll['day_id'] ?? 0)]);
    if (!$dayRow) return '';
    require_once __DIR__ . '/events.php';
    $weekday = function_exists('day_weekday_label') ? trim((string)day_weekday_label($dayRow)) : '';
    $date    = trim((string)($dayRow['day_date'] ?? ''));
    $when    = trim($weekday . ' ' . $date);
    if (($poll['start_time'] ?? '') !== '' && $poll['start_time'] !== null) {
        $when = trim($when . ' ' . substr((string)$poll['start_time'], 0, 5));
    }
    return $when;
}

function poll_candidate_votes($pollGameId) {
    return (int)db_val('SELECT COUNT(*) FROM poll_votes WHERE poll_game_id = ?', [$pollGameId]);
}

/**
 * Has the given (logged-in) user already voted for this candidate?
 * Guests (no user id) always return false — guest double-voting isn't tracked
 * by account, and the UI only offers vote-cancel to logged-in users.
 * @return bool
 */
function poll_user_voted($pollGameId, $userId) {
    if (!$userId) return false;
    return (bool)db_val('SELECT 1 FROM poll_votes WHERE poll_game_id = ? AND user_id = ?',
                        [$pollGameId, $userId]);
}

/**
 * Check every candidate in a poll; if one has reached its threshold, resolve it.
 * Returns the new game id on resolution, or null if nothing met the threshold.
 *
 * Candidates are checked in id order, so on the rare turn where two cross the
 * line at once, the earliest-created candidate wins.
 *
 * @param int $pollId
 * @return int|null  New game id, or null.
 */
function poll_check_resolve($pollId) {
    $poll = db_one('SELECT * FROM polls WHERE id = ?', [$pollId]);
    if (!$poll) return null;

    // The proposer can ask for the poll to run its full course, so that every
    // candidate keeps collecting votes instead of the first one to fill ending
    // it for everybody. Then only the deadline sweep (or a manual "end voting
    // now") resolves it.
    //
    // DELIBERATELY conditional on there BEING a deadline: honouring the flag
    // without one would leave a poll with no way to ever finish by itself. With
    // no deadline set we fall through to the normal threshold trigger, which is
    // the behaviour the poll would have had anyway.
    if ((int)($poll['wait_for_deadline'] ?? 0) === 1 && !empty($poll['deadline'])) {
        return null;
    }

    $cands = db_all('SELECT * FROM poll_games WHERE poll_id = ? ORDER BY id', [$pollId]);
    foreach ($cands as $c) {
        if (poll_candidate_votes($c['id']) >= (int)$c['required_players']) {
            return poll_resolve_candidate($poll, $c, 'quota');
        }
    }
    return null;
}

/**
 * Turn a winning candidate into a real game, assign its voters, delete the poll.
 * Poll-level attributes (proposer, time, rules, comment) carry onto the game.
 * Returns the new game id, or null on failure.
 *
 * Runs in a TRANSACTION so the three steps (create game, assign players, delete
 * poll) are all-or-nothing — a failure rolls back and leaves the poll intact.
 *
 * @param array  $poll    The polls row.
 * @param array  $cand    The winning poll_games row.
 * @param string $reason  WHY it is resolving, for the log: 'quota' (a game
 *                        reached the votes it needed), 'deadline' (time ran
 *                        out; the leader wins) or 'manual' (ended early).
 * @return int|null
 */
function poll_resolve_candidate($poll, $cand, $reason = 'quota') {
    if (!in_array($reason, ['quota', 'deadline', 'manual'], true)) $reason = 'quota';
    // Counted now: the votes go with the poll when it is deleted below.
    $winVotes = poll_candidate_votes((int)$cand['id']);
    /* May this game go back to being the poll if somebody leaves it? Only
     * when the proposer asked for it AND the poll was decided by an option
     * reaching its minimum — a deadline or an early end may have picked a game
     * that never had its minimum, so "dropping below it" means nothing. */
    $armed = $reason === 'quota' && poll_revert_mode_clean($poll['revert_mode'] ?? 'off') !== 'off';
    db()->beginTransaction();
    try {
        // 1) Create the real game from candidate details + poll-level attributes.
        //    The proposer becomes both the bringer and the added_by owner.
        db_run(
            'INSERT INTO games
             (table_id,event_id,day_id,name,length_minutes,weight,max_players,start_time,
              thumbnail,bgg_id,language,link,manual_link,brings_name,brings_email,brings_user_id,explain_rules,require_email,comment,added_by_user_id,
              from_club,notify_owner)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                $poll['table_id'], $poll['event_id'], $poll['day_id'],
                $cand['name'], $cand['length_minutes'], $cand['weight'], $cand['max_players'],
                $poll['start_time'],
                $cand['thumbnail'] ?: null, $cand['bgg_id'] ?: null,
                $cand['language'] ?: null,
                /* The game's own link and its rules link. Both are entered on
                 * the option, and both used to be dropped right here, so the
                 * game a poll became had neither. */
                ($cand['link'] ?? '') ?: null, ($cand['manual_link'] ?? '') ?: null,
                $poll['proposer_name'] ?: null, $poll['proposer_email'] ?: null,
                $poll['proposer_user_id'], $poll['explain_rules'],
                (int)($poll['require_email'] ?? 0),   // the email rule survives resolution
                $poll['comment'] ?: null, $poll['proposer_user_id'],
                /* A candidate picked from the club's shelf becomes a club game,
                 * so it is edited with the same wording as one added directly. */
                (int)($cand['from_club'] ?? 0),
                /* And the proposer's answer to "email me about this" carries
                 * over. The game column defaults to 1, so without this a
                 * proposer who had opted out would be silently opted back IN
                 * the moment their poll resolved. */
                (int)($poll['notify_owner'] ?? 1),
            ]
        );
        $gameId = (int)db()->lastInsertId();
        /* Whoever proposed the poll as a guest can still manage the game it
         * became, from the same browser — the poll's stamp, not the stamp of
         * whoever happened to cast the deciding vote. */
        db_run('UPDATE games SET guest_device = ?, guest_ip = ? WHERE id = ?',
               [$poll['guest_device'] ?? null, $poll['guest_ip'] ?? null, $gameId]);

        // 2) Assign voters in vote order; overflow past capacity -> reserve.
        $voters = db_all('SELECT * FROM poll_votes WHERE poll_game_id = ? ORDER BY id', [$cand['id']]);
        $max = (int)$cand['max_players'];
        $i = 0;
        /* notify carries over too: a voter who said "no emails about this"
         * used to be opted back in the moment they became a player. */
        $stmt = db()->prepare(
            'INSERT INTO players (game_id,name,email,notify,knows_rules,is_reserve,user_id,guest_device,guest_ip)
             VALUES (?,?,?,?,?,?,?,?,?)'
        );
        $notifyEmails = [];                       // gather before the poll (and its votes) vanish
        foreach ($voters as $v) {
            if (!empty($v['email'])) $notifyEmails[] = $v['email'];   // for the conclusion email
            $isReserve = ($i >= $max) ? 1 : 0;    // first $max voters confirmed, rest reserve
            $i++;
            // Each vote's browser stamp too: a guest voter can resign from
            // the game the way they could have cancelled the vote.
            $stmt->execute([$gameId, $v['name'], $v['email'], (int)($v['notify'] ?? 1), $v['knows_rules'], $isReserve, $v['user_id'],
                            $v['guest_device'] ?? null, $v['guest_ip'] ?? null]);
        }
        // (The proposer is mailed separately below, with why it ended.)

        // 3) Removing the poll cascades its candidates and votes away.
        /* THE FINAL TALLY, as the first comment on the game.
         *
         * Written as a comment rather than into the game card because every one
         * of the fourteen themes forks that card: a new field would mean
         * fourteen edits and fourteen chances to get one wrong, for something
         * that is a few lines of text. The comment thread already renders
         * everywhere, in every theme, and already survives resolution.
         *
         * FIRST, before the discussion is moved across, so it heads the thread
         * rather than being buried under whatever was said while voting.
         *
         * Read BEFORE the delete below: removing the poll cascades its
         * candidates and votes away, so this is the last moment the numbers
         * exist at all. */
        /* The poll exactly as it stands, for poll_revert_on_leave() — taken
         * here, inside the transaction and before the delete, because this is
         * the last moment the rows exist. Whole rows (SELECT *), so a column
         * added to these tables later is kept without touching this. */
        /* Taken for EVERY resolution, not just the ones that may turn back by
         * themselves: the author's "reopen the poll" button (when the club
         * offers it) needs it too, for polls ended by the deadline or by hand.
         * 'reason' says which, so the automatic turn-back can keep to polls
         * decided by reaching the minimum. */
        $snap = [
            'v'      => 2,
            'reason' => $reason,
            'winner' => (int)$cand['id'],
            'poll'   => db_one('SELECT * FROM polls WHERE id = ?', [$poll['id']]),
            'games'  => db_all('SELECT * FROM poll_games WHERE poll_id = ? ORDER BY id', [$poll['id']]),
            'votes'  => db_all('SELECT * FROM poll_votes WHERE poll_id = ? ORDER BY id', [$poll['id']]),
        ];
        /* The automatic first comment: the final tally (when the proposer
         * shows results), and — when the game can still turn back into the
         * poll — a line saying so, since the game card has nowhere else to say
         * it (every theme draws its own card). */
        $lines = [];
        if (!empty($poll['show_results'])) {
            $tally = db_all(
                'SELECT g.name AS name, COUNT(v.id) AS votes
                   FROM poll_games g
                   LEFT JOIN poll_votes v ON v.poll_game_id = g.id
                  WHERE g.poll_id = ?
                  GROUP BY g.id
                  ORDER BY votes DESC, g.name COLLATE NOCASE ASC',
                [$poll['id']]
            );
            if ($tally) {
                foreach ($tally as $row) {
                    $lines[] = $row['name'] . ' — ' . (int)$row['votes'];
                }
            }
        }
        $revertNote = $armed ? poll_revert_note($poll, $cand) : '';
        if ($lines || $revertNote !== '') {
                /* THE HEADING GOES IN THE NAME FIELD, not the body.
                 *
                 * Still no user_id — nobody said this, and attributing it to
                 * the proposer would put words in their mouth. But a blank name
                 * left the templates printing the separator that normally
                 * follows one, so the comment opened with a stray ": ".
                 *
                 * Putting the heading where a name goes fixes that without a
                 * special case in fourteen forked templates: it reads as
                 * "Poll results: Aura — 2", which is what it is. */
                db_run('INSERT INTO comments (game_id, name, user_id, comment) VALUES (?,?,?,?)',
                /* LEADING NEWLINE so the heading gets a line to itself. The
                 * templates print the commenter name, then the body on the
                 * same line — fine for a one-line remark, but here it ran the
                 * first result straight on from "Poll results:". nl2br() turns
                 * this into the break. */
                       [$gameId, $lines ? t('poll_results_heading') : t('poll_revert_comment_heading'), null,
                        "\n" . implode("\n", $lines) . ($lines && $revertNote !== '' ? "\n\n" : '') . $revertNote]);
                // Remembered, so turning back into the poll can drop it.
                $snap['auto_comment_id'] = (int)db()->lastInsertId();
        }

        // Move the poll's discussion onto the game it became, so the thread
        // isn't lost when the poll row (and its cascade) goes away.
        foreach (db_all('SELECT * FROM poll_comments WHERE poll_id = ? ORDER BY id', [$poll['id']]) as $pc) {
            db_run('INSERT INTO comments (game_id, name, user_id, comment, created_at) VALUES (?,?,?,?,?)',
                   [$gameId, $pc['name'], $pc['user_id'], $pc['comment'], $pc['created_at']]);
        }
        db_run('UPDATE games SET poll_snapshot = ? WHERE id = ?',
               [json_encode($snap, JSON_UNESCAPED_UNICODE), $gameId]);
        db_run('DELETE FROM polls WHERE id = ?', [$poll['id']]);
        db()->commit();
    } catch (Throwable $ex) {
        if (db()->inTransaction()) db()->rollBack();   // leave everything as it was
        return null;
    }

    /* Written in a fixed form the Logs tab reads back and words in the
     * viewer's language (see log_detail_text()): why it resolved, which game
     * won and with how many votes. The name goes LAST — it can contain
     * anything, including the separators. */
    log_action('poll_resolved', 'reason=' . $reason . ' poll=#' . (int)$poll['id'] . ' game=#' . $gameId
        . ' votes=' . $winVotes . '/' . max(1, (int)$cand['required_players']) . ' | ' . $cand['name']);
    // Notify outside the transaction (sending mail shouldn't be able to roll back
    // a committed resolution). function_exists guard: notify.php may not be loaded
    // in every entry point that can resolve a poll.
    if (function_exists('notify_poll_concluded')) {
        /* WHEN it is, so somebody who voted in several polls at a club running
         * more than one event knows which evening to turn up for. Built from
         * the day the poll sat on plus the start time it resolved to.
         *
         * Assembled defensively: a missing day row gives an empty string and
         * the shorter wording, rather than a sentence with a gap in it. */
        $whenText = poll_when_text($poll);
        /* The proposer gets their own copy, with one more line: WHY it ended
         * — a game reaching its minimum, the deadline, or somebody ending it.
         * Theirs is the poll, so theirs is the question "why now?". A
         * proposer who also voted gets only this copy, not both. */
        $proposerEmail = trim((string)($poll['proposer_email'] ?? ''));
        $voterEmails = array_filter($notifyEmails, function ($e) use ($proposerEmail) {
            return $proposerEmail === '' || strcasecmp(trim((string)$e), $proposerEmail) !== 0;
        });
        notify_poll_concluded($voterEmails, $cand['name'], $whenText, $gameId);
        if ($proposerEmail !== '') {
            notify_poll_concluded([$proposerEmail], $cand['name'], $whenText, $gameId,
                t('ntf_poll_reason_' . $reason, $cand['name'], $winVotes, max(1, (int)$cand['required_players']))
                . "\n\n" . poll_breakdown_text($snap['games'], $snap['votes']));
        }
    }
    return $gameId;
}

/**
 * Load a poll with its candidates for display. Each candidate gets 'votes' and
 * 'voted' (whether the current logged-in user voted for it).
 *
 * This is the READ side used by the poll templates; it does no writes.
 *
 * @param array $pollRow  A polls row.
 * @return array  Same row plus ['games'] = candidates each with votes/voted.
 */
/**
 * May the current visitor add a candidate game to this poll?
 *
 * Three ways in:
 *   - they're the proposer's account or an admin (verify_decision 'allow'),
 *   - they've already passed the poll's verification gate this session
 *     (edit_poll.php sets that), or
 *   - the proposer ticked "let others add games" AND the visitor is allowed to
 *     add games at all.
 *
 * The opt-in is deliberately one-way: others may ADD, only the proposer (or an
 * admin) may REMOVE, so the poll's owner keeps the final say over its contents.
 *
 * @param array $poll  A polls row.
 * @return bool
 */
/**
 * Is the "let others add games" opt-in worth showing?
 *
 * It only means something when somebody would otherwise be BLOCKED from adding.
 * Two cases where nobody is:
 *   - the admin set verification to 'none', so verify_decision() says 'allow'
 *     to everyone for all guest-created content, and
 *   - this particular poll has no owner AND no email to verify against, so
 *     there's nothing to check the visitor against — anyone may already edit or
 *     delete it, exactly like an ownerless game.
 * In both cases the checkbox would promise a restriction the site isn't
 * enforcing, so it's hidden rather than lying to the proposer.
 *
 * @param array|null $poll  A polls row, or null on the creation form (no row yet).
 * @return bool
 */
function poll_optin_relevant($poll = null) {
    require_once __DIR__ . '/verify.php';   // verify_noemail_mode()
    $method = opt('verification_method');
    if ($method === 'none')   return false;   // everyone may already
    if ($method === 'admins' || $method === 'registered') return true;   // strangers never may
    // An ownerless poll with no email has nothing to verify against: open to
    // all, unless the admin locked such entries (noemail_edit_mode) to admins
    // or to the browser that made them — then strangers are blocked again.
    if ($poll !== null
        && ($poll['proposer_user_id'] === null || $poll['proposer_user_id'] === '')
        && verify_email_blank($poll['proposer_email'] ?? null)) {
        return verify_noemail_mode() !== 'everyone';
    }
    return true;
}

/**
 * Is this poll restricted to the proposer's own library?
 *
 * Three things have to hold, and each removes a way for the setting to be a
 * dead end rather than a restriction:
 *
 *   - the proposer opted in to letting others add at all. Restricting a door
 *     nobody may use says nothing.
 *   - they asked for it.
 *   - they still have an ACCOUNT with a library that has games in it. A poll
 *     proposed by a guest has no library to draw on, and one whose owner
 *     emptied theirs since would leave everybody else with nothing to pick —
 *     which reads as the site being broken rather than as a rule.
 *
 * The last is checked live rather than trusted from the poll row, because a
 * library changes long after the poll is made.
 *
 * @param array $poll
 * @return bool
 */
function poll_others_from_library($poll) {
    if ((int)($poll['allow_others_add'] ?? 0) !== 1)    return false;
    if ((int)($poll['others_from_library'] ?? 0) !== 1) return false;

    require_once __DIR__ . '/library.php';
    $owner = (int)($poll['proposer_user_id'] ?? 0);
    return $owner > 0 && library_own_pick_enabled($owner);
}

/**
 * May the proposer be OFFERED that restriction?
 *
 * Same conditions minus the setting itself — used by the forms, so the
 * checkbox appears only where ticking it would mean something.
 *
 * @param array|null $poll     Existing poll, or null while creating one.
 * @param int        $userId   Who is proposing.
 * @return bool
 */
function poll_can_restrict_to_library($poll, $userId) {
    require_once __DIR__ . '/library.php';
    $owner = $poll !== null ? (int)($poll['proposer_user_id'] ?? 0) : (int)$userId;
    return $owner > 0 && library_own_pick_enabled($owner);
}

/**
 * May the current visitor MANAGE this poll — edit its settings, and edit or
 * remove its candidate games?
 *
 * This is the poll's owner-level gate, and the same one edit_poll.php computes
 * for itself: the proposer's account or an admin (verify_decision 'allow'), or
 * somebody who has already passed the poll's verification challenge this
 * session. Extracted so the three places that need it — edit_poll.php, the
 * candidate editor in add_poll_game.php, and poll_can_add_candidate() below —
 * cannot drift apart.
 *
 * DELIBERATELY EXCLUDES the "let others add games" opt-in. That permission is
 * one-way by design: anyone may ADD an option, but changing or removing one
 * stays with the poll's owner, so a poll cannot be quietly rewritten by a
 * passer-by after people have voted on it.
 *
 * @param array $poll  A polls row.
 * @return bool
 */
/**
 * May a poll be set to keep voting open until its deadline?
 *
 * When off, the option is simply not offered — on the new-poll form or the edit
 * form. Polls that already chose to wait are left alone; see allow_poll_wait
 * in database.sql for why.
 *
 * @return bool
 */
function poll_wait_allowed() {
    return opt_bool('allow_poll_wait');
}

function poll_can_manage($poll) {
    require_once __DIR__ . '/verify.php';   // verify_decision()
    if (verify_decision($poll['proposer_user_id'], $poll['proposer_email'], $poll) === 'allow') return true;
    return !empty($_SESSION['poll_edit_ok'][(int)$poll['id']]);
}

/**
 * May the current visitor remove single votes? Admins always; anybody else
 * who may manage the poll (its owner) only while the club allows it —
 * poll_owner_remove_votes, on by default. The caller has already checked that
 * the visitor may manage THIS poll (edit_poll.php is gated).
 *
 * @return bool
 */
function poll_can_remove_votes() {
    return is_admin() || opt_bool('poll_owner_remove_votes');
}

function poll_can_add_candidate($poll) {
    require_once __DIR__ . '/events.php';   // can_add_games()
    // The owner-level gate, plus the one permission that is broader for adding
    // than for editing: the proposer's explicit "let others add games" opt-in.
    if (poll_can_manage($poll)) return true;
    return (int)($poll['allow_others_add'] ?? 0) === 1 && can_add_games();
}

/**
 * May visitors who are NOT logged in withdraw their own poll vote?
 *
 * Their vote has no account behind it, so it is found by the email address
 * they gave when voting (cancel_vote.php) — a vote cast without one cannot be
 * withdrawn this way. The admin's option, and then the site's verification
 * method: under 'registered' and 'admins' guest entries are left to admins
 * everywhere else on the site, so votes are too. Under 'email_code' the
 * address also gets a one-time code; otherwise typing it is enough, as it is
 * for 'email_match' on a game signup.
 * @return bool
 */
function poll_guest_cancel_enabled() {
    return opt_bool('guest_cancel_vote')
        && !in_array(opt('verification_method'), ['registered', 'admins'], true);
}

/**
 * May guests withdraw a vote cast WITHOUT an email, from the device it was
 * cast on — and how is "the same device" told? (guest_cancel_vote_device)
 * Off under 'registered' / 'admins' verification, like the email route.
 * @return string  'off' | 'browser' | 'browser_ip'
 */
function poll_guest_cancel_device_mode() {
    if (in_array(opt('verification_method'), ['registered', 'admins'], true)) return 'off';
    $m = (string)opt('guest_cancel_vote_device');
    return in_array($m, ['browser', 'browser_ip'], true) ? $m : 'off';
}

/**
 * The email-less guest votes on this option that the current visitor cast
 * (same browser, or same network under 'browser_ip'). [] when the setting is
 * off or for logged-in visitors. Votes WITH an email are not included: those
 * are found by their address (poll_guest_vote_by_email()).
 * @return array  poll_votes rows
 */
function poll_guest_device_votes($pollGameId) {
    $mode = poll_guest_cancel_device_mode();
    if ($mode === 'off' || current_user()) return [];
    $rows = db_all("SELECT * FROM poll_votes
                     WHERE poll_game_id = ? AND user_id IS NULL
                       AND (email IS NULL OR TRIM(email) = '')
                       AND (guest_device IS NOT NULL OR guest_ip IS NOT NULL)
                     ORDER BY id", [(int)$pollGameId]);
    return array_values(array_filter($rows, function ($v) use ($mode) {
        return guest_stamp_matches($v, $mode === 'browser_ip');
    }));
}

/**
 * The guest vote on this option that the given address cast, or null.
 * The newest one if the same address somehow voted twice.
 */
function poll_guest_vote_by_email($pollGameId, $email) {
    $email = trim((string)$email);
    if ($email === '') return null;
    return db_one('SELECT * FROM poll_votes
                    WHERE poll_game_id = ? AND user_id IS NULL AND email = ? COLLATE NOCASE
                    ORDER BY id DESC LIMIT 1', [(int)$pollGameId, $email]);
}

function poll_full($pollRow) {
    $uid = current_user()['id'] ?? null;
    // Guests get a "cancel vote" link next to "vote" on options where there is
    // a vote they could withdraw: one cast with an address (found by it), or
    // one cast without, from this browser / network. Nowhere else — there it
    // could only ever lead to "no vote found".
    $guestCancel = $uid === null && poll_guest_cancel_enabled();
    $guestDevice = $uid === null && poll_guest_cancel_device_mode() !== 'off';
    $cands = db_all('SELECT * FROM poll_games WHERE poll_id = ? ORDER BY id', [$pollRow['id']]);
    $showVoters = !empty($pollRow['show_results']);
    foreach ($cands as &$c) {
        $c['votes'] = poll_candidate_votes($c['id']);
        $c['voted'] = poll_user_voted($c['id'], $uid);
        $c['guest_cancel'] = ($guestCancel && (int)db_val(
            "SELECT COUNT(*) FROM poll_votes WHERE poll_game_id = ? AND user_id IS NULL
                AND email IS NOT NULL AND TRIM(email) <> ''", [$c['id']]) > 0)
            || ($guestDevice && poll_guest_device_votes($c['id']) !== []);
        /* Only fetched when the proposer asked for it — otherwise the names
         * would sit in the render data for a template to leak by accident, and
         * they are the one part of a poll that is nobody else's business by
         * default. Names only; the email a guest gave when voting is not the
         * club's to publish. */
        $voterRows = $showVoters
            ? db_all('SELECT v.name, v.user_id, u.is_admin AS account_is_admin,
                             u.is_moderator AS account_is_moderator
                        FROM poll_votes v LEFT JOIN users u ON u.id = v.user_id
                       WHERE v.poll_game_id = ? ORDER BY v.id', [$c['id']])
            : [];
        $c['voters']     = array_column($voterRows, 'name');   // names, as before
        // The same rows with their account role, for player_name_html() —
        // still no emails.
        $c['voter_rows'] = $voterRows;
    }
    unset($c);                                    // break the reference from the loop
    $pollRow['games'] = $cands;
    // Discussion thread, oldest first — mirrors how a game card shows comments.
    $pollRow['comments'] = db_all('SELECT * FROM poll_comments WHERE poll_id = ? ORDER BY id',
                                  [$pollRow['id']]);
    return $pollRow;
}

/* =============================================================================
 *  POLL LENGTH — how long an OPEN poll should be treated as running.
 * -----------------------------------------------------------------------------
 *  Nobody knows which candidate will win until the poll resolves, so its
 *  "length" is always an estimate. Governed by the poll_game_length_mode admin
 *  setting and used in exactly two places: the timeline block width
 *  (timeline_build(), inc/events.php) and the "next free slot" a subsequent
 *  game/poll on the same table is pre-filled with (event_next_start_time(),
 *  inc/events.php).
 *
 *  Deliberately NOT cached anywhere (not on the polls row, not in session): it
 *  is recomputed from the current candidate list on every call, so a candidate
 *  added or removed after the poll was created is reflected on the very next
 *  read, with nothing to invalidate.
 * ============================================================================= */

/** The length modes an admin may choose between, in the order offered. */
function poll_game_length_modes() {
    return ['fixed', 'max', 'avg'];
}

/**
 * The configured mode, defaulting (and falling back on a bad stored value) to
 * 'fixed' — the flat 120-minute estimate this app used unconditionally before
 * the setting existed.
 * @return string 'fixed'|'max'|'avg'
 */
function poll_game_length_mode() {
    $m = trim((string)opt('poll_game_length_mode'));
    return in_array($m, poll_game_length_modes(), true) ? $m : 'fixed';
}

/**
 * The candidate lengths that count toward a poll's computed length: only ones
 * whose length_minutes has actually been set. That column defaults to 60 but,
 * same as a real game's, can be cleared to 0 to mean "length unknown" — the
 * poll card already hides a candidate's length under that same condition (see
 * templates/light/poll_card.php).
 *
 * @param array $pollGames  poll_games rows (or anything with a length_minutes key).
 * @return int[]
 */
function poll_candidate_known_lengths($pollGames) {
    $out = [];
    foreach ($pollGames as $g) {
        $len = (int)($g['length_minutes'] ?? 0);
        if ($len > 0) $out[] = $len;
    }
    return $out;
}

/**
 * The poll's estimated length in minutes, per poll_game_length_mode():
 *   fixed -> always 120.
 *   max   -> the longest known candidate length.
 *   avg   -> the average known candidate length, rounded to the nearest minute.
 * max/avg both fall back to 120 when there are no candidates yet, or none of
 * them have a length set — the same default 'fixed' always uses, so an empty
 * poll behaves identically regardless of which mode is configured.
 *
 * @param array $pollGames  The poll's candidates (poll_full()'s ['games'], or
 *                          a plain SELECT of poll_games for that poll id).
 * @return int
 */
function poll_length_minutes($pollGames) {
    $mode = poll_game_length_mode();
    if ($mode === 'fixed') return 120;
    $lens = poll_candidate_known_lengths($pollGames);
    if (!$lens) return 120;
    return $mode === 'max' ? max($lens) : (int)round(array_sum($lens) / count($lens));
}

/* =============================================================================
 *  DEADLINE RESOLUTION — polls that must conclude even without a full table.
 * -----------------------------------------------------------------------------
 *  Each poll may carry a `deadline` ('Y-m-d H:i:s', server time), computed at
 *  creation as N hours BEFORE the poll's planned start (admin default in the
 *  'poll_default_deadline_hours' option, overridable per poll). Once it passes,
 *  the poll resolves to the CURRENT LEADER instead of waiting for a threshold:
 *    winner = highest fill ratio (votes / required_players);
 *    tie    -> the earlier-created candidate (lower id) wins.
 *  There is no cron on shared hosting, so the sweep runs opportunistically on
 *  page visits (index.php calls poll_resolve_expired()).
 * ============================================================================= */

/**
 * Pick the deadline winner of a poll: best fill ratio, ties broken by lower id.
 * Returns the winning poll_games row, or null if the poll has no candidates.
 * @param int $pollId
 * @return array|null
 */
function poll_pick_winner($pollId) {
    $cands = db_all('SELECT * FROM poll_games WHERE poll_id = ? ORDER BY id', [$pollId]);
    $best = null;
    $bestRatio = -1.0;
    foreach ($cands as $c) {
        // required_players >= 1 is enforced on input, but guard the division anyway.
        $ratio = poll_candidate_votes($c['id']) / max(1, (int)$c['required_players']);
        if ($ratio > $bestRatio) {                 // strictly better only: on a tie the
            $bestRatio = $ratio;                   // earlier candidate (lower id, seen
            $best = $c;                            // first in this ORDER BY id loop) stays
        }
    }
    return $best;
}

/**
 * Resolve a poll RIGHT NOW to its current leader (deadline hit, or the proposer
 * ended it early). Reuses poll_resolve_candidate(), so voters become players and
 * the poll is cleaned up exactly like a threshold resolution.
 * @param int    $pollId
 * @param string $reason  'deadline' (the sweep) or 'manual' (ended early) — for the log.
 * @return int|null  The new game id, or null (no such poll / no candidates / failure).
 */
function poll_force_resolve($pollId, $reason = 'deadline') {
    $poll = db_one('SELECT * FROM polls WHERE id = ?', [$pollId]);
    if (!$poll) return null;
    $winner = poll_pick_winner($pollId);
    if (!$winner) return null;                     // a poll with zero candidates can't resolve
    return poll_resolve_candidate($poll, $winner, $reason);
}

/**
 * Sweep: resolve every poll whose deadline has passed. Called on normal page
 * visits (poor man's cron) — cheap when nothing is due (one indexed-ish SELECT).
 * @return int  How many polls were resolved.
 */
function poll_resolve_expired() {
    $due = db_all(
        'SELECT id FROM polls WHERE deadline IS NOT NULL AND deadline <= ?',
        [date('Y-m-d H:i:s')]                      // server-local time, same clock the deadline was written with
    );
    $n = 0;
    foreach ($due as $row) {
        if (poll_force_resolve((int)$row['id'], 'deadline')) $n++;
    }
    return $n;
}

/* ---- Deadlines ------------------------------------------------------------
 *  A poll's deadline is stored as an absolute moment, but everywhere a human
 *  touches it it's expressed as "N hours before the poll starts" — so these
 *  three helpers are the single place that converts between the two. add_poll.php
 *  (creation) and edit_poll.php (later changes) both go through them, which is
 *  what keeps a poll's deadline following its start time when that start moves.
 *
 *  All of them need day_rel_min()/hhmm_to_min() from inc/events.php; every
 *  caller already requires it.
 * ------------------------------------------------------------------------- */

/**
 * The absolute moment a poll starts, as a unix timestamp.
 *
 * NOT simply "day_date + start_time": on an overnight day (18:00 -> 03:00) a
 * 01:00 start belongs to the NEXT calendar date, and day_rel_min() is the same
 * helper the timeline and the event-hours check use, so all three agree.
 *
 * @param array  $dayRow     The event_days row (day_date / start_time).
 * @param string $startTime  The poll's 'HH:MM' start.
 * @return int               Unix timestamp.
 */
function poll_start_ts($dayRow, $startTime) {
    // day_rel_min() and hhmm_to_min() live in events.php, which not every
    // caller has loaded (the reopen and turn-back checks can run without it).
    if (!function_exists('day_rel_min')) require_once __DIR__ . '/events.php';
    $base = strtotime((($dayRow['day_date'] ?? '') ?: date('Y-m-d')) . ' 00:00');
    return $base + day_rel_min($startTime, hhmm_to_min($dayRow['start_time'])) * 60;
}

/**
 * Turn "N hours before the start" into the datetime string stored in
 * polls.deadline. 0 (or less) means no automatic deadline at all -> null.
 *
 * THE CLAMP: if the computed moment has already passed (a poll created — or
 * re-timed — late), it becomes an hour from now, so a poll always gets SOME
 * voting window instead of resolving on the very next page view.
 *
 * @param array  $dayRow
 * @param string $startTime
 * @param int    $hours
 * @return string|null  'Y-m-d H:i:s', or null for "no deadline".
 */
function poll_deadline_from_hours($dayRow, $startTime, $hours) {
    $hours = (int)$hours;
    if ($hours <= 0) return null;
    $ts = poll_start_ts($dayRow, $startTime) - $hours * 3600;
    if ($ts <= time()) $ts = time() + 3600;        // the clamp
    return date('Y-m-d H:i:s', $ts);
}

/**
 * The inverse: how many hours before its start is this poll's deadline? Used to
 * fill the edit form's number field from a stored absolute deadline.
 *
 * Rounded to whole hours (the field only takes whole hours) and never negative.
 * A poll with no deadline reports 0, which is exactly what the field means.
 *
 * @param array $poll
 * @param array $dayRow
 * @return int
 */
function poll_deadline_hours($poll, $dayRow) {
    if (empty($poll['deadline'])) return 0;
    $diff = poll_start_ts($dayRow, $poll['start_time']) - strtotime($poll['deadline']);
    return max(0, (int)round($diff / 3600));
}

/* =============================================================================
 *  BACK TO THE POLL — when somebody leaves a game a poll turned into.
 * -----------------------------------------------------------------------------
 *  A proposer can ask (polls.revert_mode) that, if the game their poll became
 *  drops below the winning option's minimum because somebody left, it turns
 *  back into the poll: every option, every remaining vote, the discussion —
 *  minus the person who left and all of their votes. Then everybody still in
 *  it is told, and voting carries on.
 *
 *  HOW IT IS REMEMBERED. When such a poll is decided by an option reaching its
 *  minimum, poll_resolve_candidate() stores the poll's rows as JSON on the new
 *  game (games.poll_snapshot) before deleting them. Turning back re-inserts
 *  them WITH THEIR ORIGINAL IDS — AUTOINCREMENT never hands an id out twice, so
 *  they are free — which means the poll is at the same address as before.
 *
 *  WHAT WINS when the game changed in the meantime: the game. Its time, table,
 *  owner and details go back onto the poll and the winning option; its player
 *  list becomes that option's votes (people who signed up directly included,
 *  people who left earlier — while a reserve kept it full — not); comments
 *  written on the game move to the poll.
 * ============================================================================= */

/** @return string[] The stored values, in the order the form lists them. */
function poll_revert_modes() {
    return ['off', 'before_deadline', 'extend'];
}

/**
 * A submitted or stored value, made safe: anything unknown is 'off'.
 * @param mixed $v
 * @return string
 */
function poll_revert_mode_clean($v) {
    $v = (string)$v;
    return in_array($v, poll_revert_modes(), true) ? $v : 'off';
}

/**
 * The line added to a resolved game's automatic comment saying it may still
 * turn back into the poll. '' when the poll did not ask for that.
 *
 * @param array $poll  polls row (revert_mode, deadline).
 * @param array $cand  The winning option (required_players).
 * @return string
 */
function poll_revert_note($poll, $cand) {
    $mode = poll_revert_mode_clean($poll['revert_mode'] ?? 'off');
    $need = max(1, (int)($cand['required_players'] ?? 1));
    if ($mode === 'extend') return t('poll_revert_note_extend', $need);
    if ($mode === 'before_deadline') {
        return !empty($poll['deadline'])
            ? t('poll_revert_note_until', $need, substr((string)$poll['deadline'], 0, 16))
            : t('poll_revert_note', $need);
    }
    return '';
}

/**
 * MAY it turn back, and with what deadline? The timing rules, on their own so
 * they can be checked directly.
 *
 *   - never once the game has started;
 *   - no deadline, or one still ahead: yes, with that deadline;
 *   - the deadline has passed:
 *       'before_deadline' -> no;
 *       'extend'          -> yes, with voting reopened for an hour — unless the
 *                            game starts within the hour, when it stays a game
 *                            (an hour of voting would run past the start).
 *
 * @param string      $mode      poll_revert_modes() value.
 * @param string|null $deadline  The poll's 'Y-m-d H:i:s', or null for none.
 * @param int         $startTs   When the game starts.
 * @param int         $now
 * @return string|null|false  The deadline to store (null = none), or FALSE for
 *                            "stays a game".
 */
function poll_revert_deadline($mode, $deadline, $startTs, $now) {
    $mode = poll_revert_mode_clean($mode);
    if ($mode === 'off' || $now >= $startTs) return false;
    if ($deadline === null || $deadline === '') return null;
    if (strtotime($deadline) > $now) return $deadline;
    if ($mode !== 'extend') return false;
    if ($startTs - $now < 3600) return false;
    return date('Y-m-d H:i:s', $now + 3600);
}

/**
 * Are these two rows (votes, players — anything with user_id, email, name) the
 * same person? Used to find all the votes of somebody who left, and to match
 * the game's players to the votes they came from.
 *
 * By ACCOUNT when both have one; else by EMAIL when both have one; by NAME
 * only when NEITHER side has an account or an address — two people with the
 * same name and no contact details voting in the same poll is unlikely, and
 * it is the only thing there is to go on. A side with contact details never
 * matches one without on name alone.
 *
 * @param array $a
 * @param array $b
 * @return bool
 */
function poll_same_person($a, $b) {
    $au = (int)($a['user_id'] ?? 0);
    $bu = (int)($b['user_id'] ?? 0);
    if ($au > 0 && $bu > 0) return $au === $bu;
    $ae = strtolower(trim((string)($a['email'] ?? '')));
    $be = strtolower(trim((string)($b['email'] ?? '')));
    if ($ae !== '' && $be !== '') return $ae === $be;
    if ($au > 0 || $bu > 0 || $ae !== '' || $be !== '') return false;
    $an = trim((string)($a['name'] ?? ''));
    return $an !== '' && mb_strtolower($an, 'UTF-8') === mb_strtolower(trim((string)($b['name'] ?? '')), 'UTF-8');
}

/**
 * Insert $row into $table using only the columns the table has now, so a
 * snapshot taken by an older or newer version still goes back in.
 *
 * @param string $table  A fixed table name (never user input).
 * @param array  $row
 * @return int  The row id.
 */
function poll_restore_row($table, array $row) {
    static $cols = [];
    if (!isset($cols[$table])) {
        $cols[$table] = array_flip(array_column(db_all('PRAGMA table_info(' . $table . ')'), 'name'));
    }
    $row = array_intersect_key($row, $cols[$table]);
    db_run('INSERT INTO ' . $table . ' (' . implode(',', array_keys($row)) . ') VALUES ('
           . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
    return (int)db()->lastInsertId();
}

/**
 * Put a game back as the poll it came from: the rows in its snapshot, with
 * the game's later changes, its players as the winning option's votes and its
 * comments, minus everything $leaver cast (when given). Then the game goes.
 * One transaction: either all of it happens or none of it.
 *
 * Shared by the automatic turn-back (somebody left) and the author's
 * "reopen the poll" button (reopen_poll.php).
 *
 * @param array      $game       games row.
 * @param array      $snap       Its decoded poll_snapshot.
 * @param array      $overrides  polls columns to set on the way back (the
 *                               deadline; on a reopen, everything the author
 *                               changed in the form).
 * @param array|null $leaver     Players row whose votes all go, or null.
 * @return int|null  The poll id, or null when it could not be done.
 */
function poll_restore_from_game(array $game, array $snap, array $overrides = [], ?array $leaver = null) {
    $gameId  = (int)$game['id'];
    $pollRow = $snap['poll'];
    $pollId  = (int)$pollRow['id'];
    $winner  = null;
    foreach ($snap['games'] as $g) {
        if ((int)$g['id'] === (int)($snap['winner'] ?? 0)) $winner = $g;
    }
    if (!$winner) return null;
    if (db_val('SELECT 1 FROM polls WHERE id = ?', [$pollId])) return null;   // never twice


    db()->beginTransaction();
    try {
        // 1) The poll, with what the game says now.
        $pollRow = array_merge(poll_row_from_game($pollRow, $game), $overrides);
        poll_restore_row('polls', $pollRow);

        // 2) The options; the winner with the game's current details.
        foreach ($snap['games'] as $g) {
            if ((int)$g['id'] === (int)$winner['id']) {
                $g = array_merge($g, [
                    'name' => $game['name'], 'length_minutes' => $game['length_minutes'], 'weight' => $game['weight'],
                    'max_players' => $game['max_players'], 'thumbnail' => $game['thumbnail'], 'bgg_id' => $game['bgg_id'],
                    'language' => $game['language'], 'link' => $game['link'], 'manual_link' => $game['manual_link'],
                    'from_club' => $game['from_club'],
                ]);
            }
            poll_restore_row('poll_games', $g);
        }

        // 3) Votes. For the winner: the game's players, in sign-up order, each
        //    on the vote it came from where there is one (same id, same time),
        //    with what the player row says now.
        $winnerVotes = array_values(array_filter($snap['votes'] ?? [], function ($v) use ($winner) {
            return (int)$v['poll_game_id'] === (int)$winner['id'];
        }));
        $used = [];
        foreach (db_all('SELECT * FROM players WHERE game_id = ? ORDER BY id', [(int)$gameId]) as $p) {
            $vote = null;
            foreach ($winnerVotes as $i => $v) {
                if (empty($used[$i]) && poll_same_person($v, $p)) { $vote = $v; $used[$i] = true; break; }
            }
            $vote = array_merge($vote ?? ['created_at' => $p['created_at']], [
                'poll_game_id' => (int)$winner['id'], 'poll_id' => $pollId,
                'name' => $p['name'], 'email' => $p['email'], 'notify' => $p['notify'],
                'knows_rules' => $p['knows_rules'], 'user_id' => $p['user_id'],
                'guest_device' => $p['guest_device'] ?? null, 'guest_ip' => $p['guest_ip'] ?? null,
            ]);
            poll_restore_row('poll_votes', $vote);
        }
        //    For the others: as they were, minus everything the leaver cast.
        foreach ($snap['votes'] ?? [] as $v) {
            if ((int)$v['poll_game_id'] === (int)$winner['id'] || ($leaver && poll_same_person($v, $leaver))) continue;
            poll_restore_row('poll_votes', $v);
        }

        // 4) The discussion, without the automatic results comment.
        foreach (db_all('SELECT * FROM comments WHERE game_id = ? ORDER BY id', [(int)$gameId]) as $c) {
            if ((int)$c['id'] === (int)($snap['auto_comment_id'] ?? 0)) continue;
            db_run('INSERT INTO poll_comments (poll_id, name, user_id, comment, created_at) VALUES (?,?,?,?,?)',
                   [$pollId, $c['name'], $c['user_id'], $c['comment'], $c['created_at']]);
        }

        // 5) The game goes (its players and comments with it).
        db_run('DELETE FROM games WHERE id = ?', [(int)$gameId]);
        db()->commit();
    } catch (Throwable $ex) {
        if (db()->inTransaction()) db()->rollBack();
        return null;
    }
    return $pollId;

}

/**
 * Somebody just left game $gameId (their player row is already gone, and any
 * reserve already moved up). If the game came from a poll that asked for it,
 * and it is now below the winning option's minimum, turn it back into that
 * poll. See the section comment above for what is kept and what wins.
 *
 * Afterwards: the voters and the proposer are emailed (not the person who
 * left), and if another option still has its minimum once that person's votes
 * are gone, it wins straight away like any vote would make it.
 *
 * @param int   $gameId
 * @param array $leaver  The removed players row (name, email, user_id).
 * @return array|null  ['poll' => id, 'game' => id of a game it then became,
 *                     or null] — or null when nothing happened.
 */
function poll_revert_on_leave($gameId, array $leaver) {
    $game = db_one('SELECT * FROM games WHERE id = ?', [(int)$gameId]);
    if (!$game || empty($game['poll_snapshot']) || (int)$game['is_archived'] === 1) return null;
    $snap = json_decode((string)$game['poll_snapshot'], true);
    if (!is_array($snap) || empty($snap['poll']['id']) || empty($snap['games'])) return null;

    $pollRow = $snap['poll'];
    $mode = poll_revert_mode_clean($pollRow['revert_mode'] ?? 'off');
    $winner = null;
    foreach ($snap['games'] as $g) {
        if ((int)$g['id'] === (int)($snap['winner'] ?? 0)) $winner = $g;
    }
    if (!$winner || $mode === 'off') return null;
    // Only a poll decided by an option REACHING its minimum turns back by
    // itself. (Snapshots from before 'reason' was recorded were only ever
    // taken for those.)
    if (($snap['reason'] ?? 'quota') !== 'quota') return null;
    $need = max(1, (int)$winner['required_players']);
    if ((int)db_val('SELECT COUNT(*) FROM players WHERE game_id = ?', [(int)$gameId]) >= $need) return null;

    $day = db_one('SELECT * FROM event_days WHERE id = ?', [(int)$game['day_id']]);
    if (!$day) return null;
    $deadline = poll_revert_deadline($mode, $pollRow['deadline'] ?? null,
                                     poll_start_ts($day, $game['start_time']), time());
    if ($deadline === false) return null;

    $pollId = (int)$pollRow['id'];
    $extended = $deadline !== null && $deadline !== ($pollRow['deadline'] ?? null);
    if (!poll_restore_from_game($game, $snap, ['deadline' => $deadline], $leaver)) return null;

    log_action('poll_reverted', $game['name'] . ' -> poll #' . $pollId . ' (' . $leaver['name'] . ')'
        . ($extended ? ' deadline -> ' . $deadline : ''));

    $poll = db_one('SELECT * FROM polls WHERE id = ?', [$pollId]);
    if (function_exists('notify_poll_reverted')) {
        notify_poll_reverted($poll, $game['name'], $need, $leaver);
    }
    // Another option may still have its minimum without the leaver's votes.
    $newGame = poll_check_resolve($pollId);
    return ['poll' => $pollId, 'game' => $newGame ?: null];
}

/**
 * The poll row as it would come back: the snapshot's row with what the game
 * says now — where it is, when, who runs it, its description. Used for the
 * restore itself and to fill the reopen form, so the two agree.
 *
 * @param array $pollRow  The snapshot's polls row.
 * @param array $game     games row.
 * @return array
 */
function poll_row_from_game(array $pollRow, array $game) {
    return array_merge($pollRow, [
        'table_id' => $game['table_id'], 'event_id' => $game['event_id'], 'day_id' => $game['day_id'],
        'start_time' => $game['start_time'], 'comment' => $game['comment'],
        'explain_rules' => $game['explain_rules'], 'require_email' => $game['require_email'],
        'notify_owner' => $game['notify_owner'],
        'proposer_name' => $game['brings_name'], 'proposer_email' => $game['brings_email'],
        'proposer_user_id' => $game['brings_user_id'],
        // The game's author stays the poll's author, browser included.
        'guest_device' => $game['guest_device'] ?? null, 'guest_ip' => $game['guest_ip'] ?? null,
    ]);
}

/* =============================================================================
 *  REOPENING BY HAND — the author's "reopen the poll" button on a game.
 * -----------------------------------------------------------------------------
 *  Offered (when the club switches it on: allow_poll_reopen) on a game a poll
 *  became, to whoever may edit that game, while it has not started — unless
 *  reopening could only end in the same game again at once: the winning option
 *  still has its minimum and the poll would not wait for its deadline. That is
 *  the case for a poll decided by reaching the minimum that nobody has left.
 *  The author then checks the poll's settings (the deadline above all) on a
 *  form before anything changes: reopen_poll.php.
 * ============================================================================= */

/**
 * Should game $game offer "reopen the poll"? Returns what the reopen needs, or
 * null for no. Permission is the caller's: this answers only "is there a poll
 * to go back to, and would going back mean anything".
 *
 * @param array    $game         games row (with poll_snapshot).
 * @param int|null $playerCount  Players on it, when the caller has them (a
 *                               game card does); null to count.
 * @param int|null $now
 * @return array|null  ['snap', 'winner', 'need', 'day', 'start_ts'].
 */
function poll_reopen_check(array $game, $playerCount = null, $now = null) {
    if (!opt_bool('allow_poll_reopen')) return null;
    if (empty($game['poll_snapshot']) || (int)($game['is_archived'] ?? 0) === 1) return null;
    $snap = json_decode((string)$game['poll_snapshot'], true);
    if (!is_array($snap) || empty($snap['poll']['id']) || empty($snap['games'])) return null;
    $winner = null;
    foreach ($snap['games'] as $g) {
        if ((int)$g['id'] === (int)($snap['winner'] ?? 0)) $winner = $g;
    }
    if (!$winner) return null;
    static $days = [];
    $dayId = (int)$game['day_id'];
    if (!array_key_exists($dayId, $days)) $days[$dayId] = db_one('SELECT * FROM event_days WHERE id = ?', [$dayId]);
    $day = $days[$dayId];
    if (!$day) return null;
    $now = $now ?? time();
    $startTs = poll_start_ts($day, $game['start_time']);
    if ($now >= $startTs) return null;                       // it has started
    $need  = max(1, (int)$winner['required_players']);
    $count = $playerCount ?? (int)db_val('SELECT COUNT(*) FROM players WHERE game_id = ?', [(int)$game['id']]);
    $waits = (int)($snap['poll']['wait_for_deadline'] ?? 0) === 1 && !empty($snap['poll']['deadline']);
    if ($count >= $need && !$waits) return null;             // it would only decide itself again
    return ['snap' => $snap, 'winner' => $winner, 'need' => $need, 'day' => $day, 'start_ts' => $startTs];
}

/**
 * The "hours before the start" to put in the reopen form's deadline field.
 *
 *   - the poll's own deadline, when it is still ahead;
 *   - no deadline, when it never had one;
 *   - when it has PASSED: the club's default, if that still leaves at least
 *     an hour of voting; otherwise the most hours before the start that do;
 *     0 (no deadline) when not even that fits.
 *
 * @param array $pollRow  As poll_row_from_game() gives it.
 * @param array $day      event_days row.
 * @param int   $startTs
 * @param int   $now
 * @return array  [hours, moved] — moved: the stored deadline had passed.
 */
function poll_reopen_deadline_hours(array $pollRow, array $day, $startTs, $now) {
    $deadline = $pollRow['deadline'] ?? null;
    if ($deadline === null || $deadline === '') return [0, false];
    if (strtotime($deadline) > $now) return [poll_deadline_hours($pollRow, $day), false];
    $def = opt_int('poll_default_deadline_hours');
    if ($def > 0 && $startTs - $def * 3600 >= $now + 3600) return [$def, true];
    return [max(0, (int)floor(($startTs - $now - 3600) / 3600)), true];
}

/**
 * The reopen form's option list: the snapshot's options with the winner as
 * the game is now, each with the votes it will have — the game's players for
 * the winner, the stored votes for the rest.
 *
 * @param array $game
 * @param array $snap
 * @return array  poll_games-like rows, each with 'votes'.
 */
function poll_reopen_options(array $game, array $snap) {
    $players = (int)db_val('SELECT COUNT(*) FROM players WHERE game_id = ?', [(int)$game['id']]);
    $out = [];
    foreach ($snap['games'] as $g) {
        if ((int)$g['id'] === (int)$snap['winner']) {
            $g['name']  = $game['name'];
            $g['votes'] = $players;
        } else {
            $g['votes'] = count(array_filter($snap['votes'] ?? [], function ($v) use ($g) {
                return (int)$v['poll_game_id'] === (int)$g['id'];
            }));
        }
        $out[] = $g;
    }
    return $out;
}

/**
 * Who voted for what, for the proposer's "poll decided" email — only theirs;
 * the voters' copy does not list other people's votes.
 *
 *   Rozkład głosów:
 *   Azul (4/4): Marcin S, Tomasz Z, Kuba, Ania
 *   Inferno (2/4): Marcin S, Ania
 *   Century (0/5): —
 *
 * Most votes first (the winner, normally), then in the poll's own order. Every
 * option is listed, the ones nobody chose too.
 *
 * @param array $options  poll_games rows (the snapshot's).
 * @param array $votes    poll_votes rows (the snapshot's), in voting order.
 * @return string
 */
function poll_breakdown_text(array $options, array $votes) {
    $by = [];
    foreach ($votes as $v) $by[(int)$v['poll_game_id']][] = trim((string)$v['name']);
    $rows = [];
    foreach ($options as $i => $o) {
        $names = $by[(int)$o['id']] ?? [];
        $rows[] = ['n' => count($names), 'i' => $i, 'line' => $o['name'] . ' (' . count($names) . '/'
                   . max(1, (int)$o['required_players']) . '): ' . ($names ? implode(', ', $names) : '—')];
    }
    usort($rows, function ($a, $b) { return $b['n'] <=> $a['n'] ?: $a['i'] <=> $b['i']; });
    return t('ntf_poll_breakdown') . "\n" . implode("\n", array_column($rows, 'line'));
}
