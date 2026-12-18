<?php
/* =============================================================================
 *  templates/light/poll_main.php — the poll build screen. Presentation only.
 * -----------------------------------------------------------------------------
 *  The working screen while assembling a poll (the data lives in the session
 *  draft until "Finish"). Top: poll-level fields (proposer name/email, start
 *  time, rules, comment, add-self). Middle: the candidate list with per-row
 *  remove buttons. Bottom: the three action buttons, distinguished by the "do"
 *  value add_poll.php reads (addgame / finish / cancel).
 *
 *  RENDER VARS:
 *    $table — the table the poll is for.
 *    $draft — the session draft (poll-level fields + ['games'] candidates).
 *    $error — message above the form, or null.
 *    $csrf  — hidden CSRF field.
 * ============================================================================= */
?>
<div class="card">
    <h1><?= e(t('addpoll_title')) ?></h1>

    <?php if (opt_msg('msg_adding_poll') !== ''): // optional admin-configured note ?>
        <p class="event-msg"><?= e(opt_msg('msg_adding_poll')) ?></p>
    <?php endif; ?>

    <?php if (!empty($error)): ?>
        <p class="msg msg-error"><?= e($error) ?></p>
    <?php endif; ?>

    <?php
    // Day info for the client-side "resolves on ..." preview below the deadline
    // field. Same row start_time_bounds() already needs, so fetch it once here.
    $pDay    = db_one('SELECT * FROM event_days WHERE id = ?', [$table['day_id']]);
    $pBounds = start_time_bounds($pDay);
    ?>

    <?php // Simple forms: fields marked adv-field are hidden for visitors who get
          // the short form (form_simple_class()); they are still sent, with their
          // defaults. The deadline among them — the club's default stands. ?>
    <form method="post" action="add_poll.php?table=<?= (int)$table['id'] ?>" class="poll-form<?= form_simple_class() ?>"
        data-day-date="<?= e($pDay['day_date'] ?? '') ?>"
        data-day-start="<?= e($pDay['start_time'] ?? '') ?>"
        data-grace-hours="<?= (int)opt_int('overnight_grace_hours') ?>">
        <?= $csrf ?>
        <?= antibot_field() ?>
        <input type="hidden" name="table" value="<?= (int)$table['id'] ?>">

        <div class="field-row">
            <div class="field field-p_name">
                <label for="p_name"><?= e(t('poll_name')) ?></label>
                <input type="text" id="p_name" name="name" value="<?= e($draft['name']) ?>">
                <?= privacy_note('name') ?>
            </div>
            <div class="field field-p_email">
                <label for="p_email"><?= e(t('poll_email')) ?></label>
                <input type="email" id="p_email" name="email" value="<?= e($draft['email']) ?>">
                <?= privacy_note('email') ?>
                <?php if (opt_msg('msg_email_field') !== ''): // optional admin note above email inputs ?>
                    <p class="field-note"><?= e(opt_msg('msg_email_field')) ?></p>
                <?php endif; ?>
            </div>
            <?php /* "Email me about this" — only where the club leaves the choice
                     to people; the partial decides. Under the address, since it
                     means nothing without one. */ ?>
            <?php tpl_render('notify_optin', ['adv' => true]); ?>
            <div class="field field-p_deadline adv-field">
                <?php // Hours BEFORE the start when voting closes; 0 disables the deadline. ?>
                <label for="p_deadline"><?= e(t('poll_deadline_hours')) ?></label>
                <input type="number" id="p_deadline" name="deadline_hours" min="0" value="<?= (int)$draft['deadline_hours'] ?>">
                <?php // Filled in by initPollDeadlinePreview() in js/scripts.js, from the
                      // start time + deadline hours; empty until the script runs. ?>
                <p class="field-note poll-deadline-preview"></p>
            </div>
            <div class="field field-p_start">
                <label for="p_start"><?= e(t('poll_start')) ?></label>
                <?php // Same event-hours clamp as games (the poll resolves into a game at this time). ?>
                <input type="time" id="p_start" name="start_time" value="<?= e($draft['start_time']) ?>"
                    <?= $pBounds ? 'min="' . e($pBounds['min']) . '" max="' . e($pBounds['max']) . '"' : '' ?>>
                <?php if ($pBounds): ?>
                    <p class="field-note"><?= e(t('f_start_range', $pBounds['min'], $pBounds['max'])) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="field field-p_explain">
            <label for="p_explain"><?= e(t('poll_explain')) ?></label>
            <select id="p_explain" name="explain_rules">
                <?php foreach ([0 => 'rules_explain', 1 => 'rules_summary', 2 => 'rules_known'] as $code => $k): ?>
                    <option value="<?= $code ?>"<?= (int)$draft['explain_rules'] === $code ? ' selected' : '' ?>><?= e(t($k)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="field field-p_comment">
            <label for="p_comment"><?= e(t('poll_comment')) ?></label>
            <textarea id="p_comment" name="comment" rows="2"><?= e($draft['comment']) ?></textarea>
        </div>

        <div class="field field-check field-add_self adv-field">
            <label>
                <input type="checkbox" name="add_self" value="1" <?= (int)$draft['add_self'] === 1 ? 'checked' : '' ?>>
                <?= e(t('poll_addself')) ?>
            </label>
        </div>

        <?php /* "Email me about every vote" — the proposer's own, per poll, off by
               * default: a busy poll can mean a lot of mail. Also covers
               * options somebody else adds. Only while the club sends
               * notifications at all. */ ?>
        <?php if (notify_enabled()): ?>
            <div class="field field-check field-notify_votes adv-field">
                <label>
                    <input type="checkbox" name="notify_votes" value="1" <?= (int)($draft['notify_votes'] ?? 0) === 1 ? 'checked' : '' ?>>
                    <?= e(t('poll_notify_votes')) ?>
                </label>
                <p class="field-note"><?= e(t('poll_notify_votes_note')) ?></p>
            </div>
        <?php endif; ?>

        <?php // Opt-in (off by default): anyone may add candidate games. The
              // proposer can still remove any of them from the edit screen.
              // Hidden when it wouldn't restrict anyone anyway (see the helper). ?>
        <?php if (poll_optin_relevant()): ?>
            <div class="field field-check field-allow_others adv-field">
                <label>
                    <input type="checkbox" name="allow_others" value="1" <?= (int)($draft['allow_others'] ?? 0) === 1 ? 'checked' : '' ?>>
                    <?= e(t('poll_allow_others')) ?>
                </label>
            </div>
            <?php /* NESTED under it, because it only shapes what OTHERS may
                   * add — with nobody else allowed to add, it restricts
                   * nothing. Shown only to a proposer who HAS a library, or it
                   * would leave everyone else with nothing to pick. */ ?>
            <?php if (!empty($can_restrict_library)): ?>
                <div class="field field-check field-others_library adv-field">
                    <label>
                        <input type="checkbox" name="others_library" value="1" <?= (int)($draft['others_library'] ?? 0) === 1 ? 'checked' : '' ?>>
                        <?= e(t('poll_others_library')) ?>
                    </label>
                    <p class="field-note"><?= e(t('poll_others_library_note')) ?></p>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php /* OUTSIDE the block above on purpose: showing the votes has
               * nothing to do with who may add candidates, so it is offered
               * whatever that one is set to. */ ?>
        <div class="field field-check field-show_results adv-field">
            <label>
                <input type="checkbox" name="show_results" value="1" <?= (int)($draft['show_results'] ?? 0) === 1 ? 'checked' : '' ?>>
                <?= e(t('poll_show_results')) ?>
            </label>
            <p class="field-note"><?= e(t('poll_show_results_note')) ?></p>
        </div>

        <?php // Normally the first candidate to reach its player count ends the
              // poll for everyone. Ticking this lets every option keep gathering
              // votes until the deadline instead. Needs a deadline to mean
              // anything — poll_check_resolve() ignores it without one, so the
              // note spells that out rather than letting someone create a poll
              // that quietly can't finish. ?>
        <?php // Only while the club offers it (allow_poll_wait). ?>
        <?php if (poll_wait_allowed()): ?>
            <div class="field field-check field-wait_deadline adv-field">
                <label>
                    <input type="checkbox" name="wait_deadline" value="1" <?= (int)($draft['wait_deadline'] ?? 0) === 1 ? 'checked' : '' ?>>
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
                    <option value="<?= e($rm) ?>"<?= poll_revert_mode_clean($draft['revert_mode'] ?? 'off') === $rm ? ' selected' : '' ?>><?= e(t('poll_revert_' . $rm)) ?></option>
                <?php endforeach; ?>
            </select>
            <p class="field-note"><?= e(t('poll_revert_mode_note')) ?></p>
        </div>


        <?php if (email_require_mode() === 2): // per-poll rule: proposer decides (their own email then required too) ?>
            <div class="field field-check field-require_email adv-field">
                <label>
                    <input type="checkbox" name="require_email" value="1" <?= (int)($draft['require_email'] ?? 0) === 1 ? 'checked' : '' ?>>
                    <?= e(t('f_require_email')) ?>
                </label>
            </div>
        <?php endif; ?>

        <h3><?= e(t('poll_candidates')) ?></h3>
        <?php if (empty($draft['games'])): ?>
            <p class="muted"><?= e(t('poll_no_candidates')) ?></p>
        <?php else: ?>
            <ul class="poll-candidate-list">
                <?php foreach ($draft['games'] as $idx => $g): // remove button value is "rem:<idx>" ?>
                    <li>
                        <span class="cand-name"><?= e($g['name']) ?></span>
                        <span class="muted"><?= e(t('poll_req_short', (int)$g['required_players'])) ?></span>
                        <?php // Edit, like an existing poll's options: saves this form first
                              // (as every button here does), then opens the game form. ?>
                        <button type="submit" name="do" value="edit:<?= (int)$idx ?>" formnovalidate class="btn btn-small"><?= e(t('edit')) ?></button>
                        <button type="submit" name="do" value="rem:<?= (int)$idx ?>" formnovalidate class="btn btn-small btn-danger"><?= e(t('delete')) ?></button>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php // "Add a game" is the call to action while building the poll, so it
              // gets its own line and the same red as the edit screen's copy of it.
              // Save + cancel sit together underneath, the way every other form
              // on the site ends. ?>
        <p class="poll-form-add">
            <button type="submit" name="do" value="addgame" formnovalidate class="btn btn-danger"><?= e(t('poll_addgame')) ?></button>
        </p>
        <?= form_more_link() ?>
        <div class="form-actions">
            <?php // Data-protection consent. Renders nothing for a signed-in visitor,
                  // or when the admin has left the wording empty. ?>
            <?= consent_field() ?>
            <button type="submit" name="do" value="finish" class="btn btn-primary"><?= e(t('poll_finish')) ?></button>
            <button type="submit" name="do" value="cancel" formnovalidate class="btn"><?= e(t('cancel')) ?></button>
        </div>
    </form>
</div>
