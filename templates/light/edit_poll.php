<?php
/* =============================================================================
 *  templates/light/edit_poll.php — edit a live poll. Presentation only.
 * -----------------------------------------------------------------------------
 *  Two independent parts on one page:
 *    - the settings form (posts action=save): proposer name/email, start time,
 *      voting deadline, rules explanation, the per-poll email rule, description
 *      and the two opt-ins — the same set the game edit form offers,
 *    - the candidate list, each row with its own tiny remove form
 *      (action=remove), plus a link into add_poll_game.php's live mode.
 *  They're separate forms so removing a game never depends on the time field
 *  validating, and vice versa.
 *
 *  The settings form also carries the day's date/opening-hour/grace as data-*
 *  attributes, which js/scripts.js reads to preview when voting will close.
 *
 *  RENDER VARS:
 *    $poll   — the polls row being edited.
 *    $cands  — poll_games rows (candidates), in display order.
 *    $day    — the event_days row (for the time hint).
 *    $bounds — ['min','max'] to clamp the time input, or null.
 *    $deadline_hours — the stored deadline expressed as hours before the start
 *      (0 = none), since that's how the form edits it.
 *    $error  — message above the forms, or null.
 *    $csrf   — hidden CSRF field.
 *    $reopen — set only by reopen_poll.php: ['game_id', 'deadline_moved',
 *      'back']. The same form then turns a GAME back into its poll: it posts
 *      there, says so, and lists the options read-only (each row carries its
 *      'votes'), since they do not exist as a poll yet.
 * ============================================================================= */
?>
<?php // NOT card-narrow: that caps at 380px, which suits a login box or a
      // confirm dialog. This is a full editor — poll settings plus the
      // candidate list plus an add-a-game form — and matches add_game /
      // add_poll, which are plain .card. classic was the only theme that
      // looked right, and only because its own .content > .card override
      // outranks .card-narrow and widened every narrow card on that theme. ?>
<?php $reopen = $reopen ?? null; ?>
<div class="card">
    <h1><?= e(t($reopen ? 'poll_reopen_title' : 'poll_edit_title')) ?></h1>
    <?php if ($reopen): ?>
        <p class="muted"><?= e(t('poll_reopen_intro')) ?></p>
    <?php endif; ?>

    <?php if (!empty($error)): ?>
        <p class="msg msg-error"><?= e($error) ?></p>
    <?php endif; ?>

    <?php // ---- Start time ---------------------------------------------- ?>
    <?php // The save button lives at the BOTTOM of the page, below the candidate
          // list, so it needs form="poll-settings" to reach back up to this form.
          // Wrapping the candidate list inside this form instead would nest the
          // per-candidate remove forms, which isn't valid HTML. ?>
    <form id="poll-settings" method="post" action="<?= $reopen ? 'reopen_poll.php?game=' . (int)$reopen['game_id'] : 'edit_poll.php?poll=' . (int)$poll['id'] ?>"
        data-day-date="<?= e($day['day_date'] ?? '') ?>"
        data-day-start="<?= e($day['start_time'] ?? '') ?>"
        data-grace-hours="<?= (int)opt_int('overnight_grace_hours') ?>"
        <?php // Simple forms (form_simple_class()) — but never when REOPENING a
              // poll: its deadline has just been moved and the page asks the
              // author to check it, so it must be on show. ?>
        class="<?= $reopen ? '' : trim(form_simple_class()) ?>">
        <?= $csrf ?>
        <?= antibot_field() ?>
        <?php if ($reopen): ?>
            <input type="hidden" name="action" value="reopen">
            <input type="hidden" name="game" value="<?= (int)$reopen['game_id'] ?>">
        <?php else: ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="poll" value="<?= (int)$poll['id'] ?>">
        <?php endif; ?>

        <?php // Proposer details, same pair the game edit form offers. Changing
              // the email moves the verification target for a guest-made poll,
              // exactly as it does on a game. ?>
        <div class="field-row">
            <div class="field field-p_name">
                <label for="p_name"><?= e(t('poll_name')) ?></label>
                <input type="text" id="p_name" name="name" value="<?= e($poll['proposer_name'] ?? '') ?>">
                <?= privacy_note('name') ?>
            </div>
            <div class="field field-p_email">
                <label for="p_email"><?= e(t('poll_email')) ?></label>
                <input type="email" id="p_email" name="email" value="<?= e($poll['proposer_email'] ?? '') ?>">
                <?= privacy_note('email') ?>
                <?php if (opt_msg('msg_email_field') !== ''): // optional admin note above email inputs ?>
                    <p class="field-note"><?= e(opt_msg('msg_email_field')) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="field field-start_time">
            <label for="start_time"><?= e(t('poll_start')) ?></label>
            <input type="time" id="start_time" name="start_time" value="<?= e($poll['start_time']) ?>"
                <?= $bounds ? 'min="' . e($bounds['min']) . '" max="' . e($bounds['max']) . '"' : '' ?>>
            <?php if ($bounds): ?>
                <p class="field-note"><?= e(t('f_start_range', $bounds['min'], $bounds['max'])) ?></p>
            <?php endif; ?>
        </div>
        <div class="field field-p_deadline adv-field">
            <?php // Hours BEFORE the start when voting closes; 0 removes the deadline.
                  // Moving the start time above shifts this along with it. ?>
            <label for="p_deadline"><?= e(t('poll_deadline_hours')) ?></label>
            <input type="number" id="p_deadline" name="deadline_hours" min="0" value="<?= (int)($deadline_hours ?? 0) ?>">
            <?php if (!empty($reopen['deadline_moved'])): // the old one had passed: say so ?>
                <p class="field-note poll-reopen-moved"><?= e(t('poll_reopen_deadline_moved')) ?></p>
            <?php endif; ?>
            <?php // Filled in by initPollDeadlinePreview() in js/scripts.js. ?>
            <p class="field-note poll-deadline-preview"></p>
        </div>
        <div class="field field-p_comment">
            <label for="p_comment"><?= e(t('poll_comment')) ?></label>
            <textarea id="p_comment" name="comment" rows="3"><?= e((string)$poll['comment']) ?></textarea>
        </div>

        <div class="field field-p_explain">
            <label for="p_explain"><?= e(t('poll_explain')) ?></label>
            <select id="p_explain" name="explain_rules">
                <?php foreach ([0 => 'rules_explain', 1 => 'rules_summary', 2 => 'rules_known'] as $code => $k): ?>
                    <option value="<?= $code ?>"<?= (int)$poll['explain_rules'] === $code ? ' selected' : '' ?>><?= e(t($k)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <?php /* "Email me about every vote" — the proposer's own, per poll, off by
               * default: a busy poll can mean a lot of mail. Also covers
               * options somebody else adds. Only while the club sends
               * notifications at all. */ ?>
        <?php if (notify_enabled()): ?>
            <div class="field field-check field-notify_votes adv-field">
                <label>
                    <input type="checkbox" name="notify_votes" value="1" <?= (int)($poll['notify_votes'] ?? 0) === 1 ? 'checked' : '' ?>>
                    <?= e(t('poll_notify_votes')) ?>
                </label>
                <p class="field-note"><?= e(t('poll_notify_votes_note')) ?></p>
            </div>
        <?php endif; ?>

        <?php // Per-poll email rule — only exists in option mode 2, where the
              // proposer decides. In the other modes the box isn't rendered and
              // the controller leaves the stored value alone. ?>
        <?php if (email_require_mode() === 2): ?>
            <div class="field field-check field-require_email adv-field">
                <label>
                    <input type="checkbox" name="require_email" value="1" <?= (int)($poll['require_email'] ?? 0) === 1 ? 'checked' : '' ?>>
                    <?= e(t('f_require_email')) ?>
                </label>
            </div>
        <?php endif; ?>

        <?php if (poll_optin_relevant($poll)): // hidden when nothing is restricted anyway ?>
            <div class="field field-check field-allow_others adv-field">
                <label>
                    <input type="checkbox" name="allow_others" value="1" <?= (int)$poll['allow_others_add'] === 1 ? 'checked' : '' ?>>
                    <?= e(t('poll_allow_others')) ?>
                </label>
            </div>
            <?php // Nested for the same reason as on the add form. ?>
            <?php if (!empty($can_restrict_library)): ?>
                <div class="field field-check field-others_library adv-field">
                    <label>
                        <input type="checkbox" name="others_library" value="1" <?= (int)($poll['others_from_library'] ?? 0) === 1 ? 'checked' : '' ?>>
                        <?= e(t('poll_others_library')) ?>
                    </label>
                    <p class="field-note"><?= e(t('poll_others_library_note')) ?></p>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <?php // Always shown, so an absent key genuinely means unticked. ?>
        <div class="field field-check field-show_results adv-field">
            <label>
                <input type="checkbox" name="show_results" value="1" <?= (int)($poll['show_results'] ?? 0) === 1 ? 'checked' : '' ?>>
                <?= e(t('poll_show_results')) ?>
            </label>
            <p class="field-note"><?= e(t('poll_show_results_note')) ?></p>
        </div>
        <?php // Run to the deadline instead of ending on the first full candidate. ?>
        <?php // Only while the club offers it (allow_poll_wait). ?>
        <?php if (poll_wait_allowed()): ?>
            <div class="field field-check field-wait_deadline adv-field">
                <label>
                    <input type="checkbox" name="wait_deadline" value="1" <?= (int)($poll['wait_for_deadline'] ?? 0) === 1 ? 'checked' : '' ?>>
                    <?= e(t('poll_wait_deadline')) ?>
                </label>
                <p class="field-note"><?= e(t('poll_wait_deadline_note')) ?></p>
            </div>
        <?php endif; ?>

        <?php /* If somebody leaves the game this poll turns into: nothing, or
               * back to the poll (see poll_revert_on_leave()). Off by default. */ ?>
        <div class="field field-revert_mode adv-field">
            <label for="p_revert"><?= e(t('poll_revert_mode')) ?></label>
            <select id="p_revert" name="revert_mode">
                <?php foreach (poll_revert_modes() as $rm): ?>
                    <option value="<?= e($rm) ?>"<?= poll_revert_mode_clean($poll['revert_mode'] ?? 'off') === $rm ? ' selected' : '' ?>><?= e(t('poll_revert_' . $rm)) ?></option>
                <?php endforeach; ?>
            </select>
            <p class="field-note"><?= e(t('poll_revert_mode_note')) ?></p>
        </div>

        <?= $reopen ? '' : form_more_link() ?>
    </form>

    <?php // ---- Candidates ---------------------------------------------- ?>
    <h2><?= e(t('poll_candidates')) ?></h2>
    <p class="muted"><?= e(t($reopen ? 'poll_reopen_options_note' : 'poll_edit_note')) ?></p>

    <ul class="poll-cand-list">
        <?php foreach ($cands as $c): ?>
            <li class="poll-cand-row">
                <span class="poll-cand-name"><?= e($c['name']) ?></span>
                <span class="muted">
                    <?= e(t('poll_needs', (int)$c['required_players'])) ?>
                    — <?= (int)($c['votes'] ?? poll_candidate_votes((int)$c['id'])) ?> <?= e(t('poll_votes_label')) ?>
                </span>
                <?php if (!$reopen): // a poll being reopened has no options to edit yet ?>
                <?php // Change this option's details — the same form it was
                      // added with. A link, not a form: it opens an editor
                      // rather than performing the change here. ?>
                <a class="btn btn-small"
                   href="add_poll_game.php?poll=<?= (int)$poll['id'] ?>&amp;edit=<?= (int)$c['id'] ?>"><?= e(t('poll_cand_edit')) ?></a>
                <?php if (count($cands) > 1): // a poll must keep at least one option ?>
                    <form method="post" action="edit_poll.php?poll=<?= (int)$poll['id'] ?>" class="inline">
                        <?= $csrf ?>
                        <?= antibot_field() ?>
                        <input type="hidden" name="action" value="remove">
                        <input type="hidden" name="poll" value="<?= (int)$poll['id'] ?>">
                        <input type="hidden" name="cand" value="<?= (int)$c['id'] ?>">
                        <button type="submit" class="btn btn-small btn-danger"><?= e(t('poll_cand_remove')) ?></button>
                    </form>
                <?php endif; ?>
                <?php
                /* Who voted for it, each with "remove": the fix for a duplicate
                 * vote (the one-vote-per-address rule cannot see a second vote
                 * under a different address, or none). The same name twice
                 * under one option is flagged — it is usually that. Admins
                 * with "show player emails" on see the address too, which is
                 * what tells two "Kuba"s apart. Names are shown here even when
                 * the poll hides them from everyone else: this page is only
                 * for the poll's owner and the admins. */
                $vs = $voters[(int)$c['id']] ?? [];
                $nameCount = [];
                foreach ($vs as $v) { $k = mb_strtolower(trim((string)$v['name']), 'UTF-8'); $nameCount[$k] = ($nameCount[$k] ?? 0) + 1; }
                $showEmail = is_admin() && opt_bool('admin_show_player_emails');
                ?>
                <?php if ($vs): ?>
                    <ul class="poll-vote-list">
                        <?php foreach ($vs as $v): ?>
                            <?php $dup = $nameCount[mb_strtolower(trim((string)$v['name']), 'UTF-8')] > 1; ?>
                            <li class="poll-vote-row<?= $dup ? ' poll-vote-dup' : '' ?>">
                                <?= player_name_html($v) ?>
                                <?php if ($showEmail && !empty($v['email'])): ?>
                                    <span class="muted poll-vote-email"><?= e($v['email']) ?></span>
                                <?php endif; ?>
                                <span class="muted poll-vote-time"><?= e(date('d.m H:i', strtotime($v['created_at'] . ' UTC'))) ?></span>
                                <?php if ($dup): ?>
                                    <span class="poll-vote-dup-tag"><?= e(t('poll_vote_dup')) ?></span>
                                <?php endif; ?>
                                <?php if (!empty($can_remove_votes)): // admins; owners while the club allows it ?>
                                <form method="post" action="edit_poll.php?poll=<?= (int)$poll['id'] ?>" class="inline"
                                      onsubmit="return confirm('<?= e(t('poll_vote_remove_confirm')) ?>');">
                                    <?= $csrf ?>
                                    <?= antibot_field() ?>
                                    <input type="hidden" name="action" value="remove_vote">
                                    <input type="hidden" name="poll" value="<?= (int)$poll['id'] ?>">
                                    <input type="hidden" name="vote" value="<?= (int)$v['id'] ?>">
                                    <?php // Plain, not red: one per vote would drown the page, and the
                                          // red "remove" next to each OPTION (all its votes) must stand out. ?>
                                    <button type="submit" class="btn btn-small poll-vote-remove"><?= e(t('poll_vote_remove')) ?></button>
                                </form>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>

    <?php // Adding a candidate leaves this page, so it reads as its own action
          // above the save/cancel pair rather than sitting among them. ?>
    <?php if ($reopen): ?>
        <div class="form-actions">
            <button type="submit" form="poll-settings" class="btn btn-primary"><?= e(t('poll_reopen_submit')) ?></button>
            <a class="btn" href="<?= e($reopen['back']) ?>"><?= e(t('cancel')) ?></a>
        </div>
    <?php else: ?>
    <p class="poll-form-add">
        <a class="btn btn-danger" href="add_poll_game.php?poll=<?= (int)$poll['id'] ?>"><?= e(t('poll_add_game')) ?></a>
    </p>
    <div class="form-actions">
        <button type="submit" form="poll-settings" class="btn btn-primary"><?= e(t('save')) ?></button>
        <a class="btn" href="index.php#poll-<?= (int)$poll['id'] ?>"><?= e(t('cancel')) ?></a>
    </div>
    <?php endif; ?>
</div>
