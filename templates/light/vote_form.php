<?php
/* =============================================================================
 *  templates/light/vote_form.php — vote for a poll candidate. Presentation only.
 * -----------------------------------------------------------------------------
 *  Same shape as the sign-up form (name / email / knows-rules), because a vote
 *  doubles as a provisional signup: if the candidate reaches its threshold the
 *  voters become the new game's players.
 *
 *  RENDER VARS:
 *    $cand  — the poll candidate (poll_games row) being voted for.
 *    $poll  — the parent polls row (drives the email-required '*' marker).
 *    $form  — prefilled ['name','email','knows'].
 *    $error — message above the form, or null.
 *    $csrf  — hidden CSRF field.
 * ============================================================================= */
?>
<div class="card card-narrow">
    <h1><?= e(t('vote_title')) ?></h1>
    <p class="muted"><?= e($cand['name']) ?></p>

    <?php if (opt_msg('msg_voting') !== ''): // optional admin-configured note ?>
        <p class="event-msg"><?= e(opt_msg('msg_voting')) ?></p>
    <?php endif; ?>

    <?php if (!empty($error)): ?>
        <p class="msg msg-error"><?= e($error) ?></p>
    <?php endif; ?>

    <form method="post" action="vote.php?poll_game=<?= (int)$cand['id'] ?>">
        <?= $csrf ?>
        <?= antibot_field() ?>
        <?= captcha_html('signup') ?>
        <input type="hidden" name="poll_game" value="<?= (int)$cand['id'] ?>">

        <div class="field field-name">
            <label for="name"><?= e(t('signup_name')) ?></label>
            <input type="text" id="name" name="name" value="<?= e($form['name']) ?>" required>
            <?= privacy_note('name') ?>
        </div>

        <div class="field field-email">
            <label for="email"><?= e(t('signup_email')) ?><?= email_required_for_poll($poll) ? ' *' : '' ?></label>
            <input type="email" id="email" name="email" value="<?= e($form['email']) ?>">
            <?= privacy_note('email') ?>
        </div>
        <?php if (opt_msg('msg_email_field') !== ''): ?>
            <p class="field-note"><?= e(opt_msg('msg_email_field')) ?></p>
        <?php endif; ?>
        <?php // Guests: the address is also how they can take the vote back later. ?>
        <?php if (!current_user()):
            $cnEmail  = poll_guest_cancel_enabled();
            $cnDevice = poll_guest_cancel_device_mode() !== 'off';
            $cnKey = $cnEmail && $cnDevice ? 'vote_both_cancel_note'
                   : ($cnEmail ? 'vote_email_cancel_note' : ($cnDevice ? 'vote_device_cancel_note' : ''));
            if ($cnKey !== ''): ?>
                <p class="field-note vote-cancel-hint"><?= e(t($cnKey)) ?></p>
        <?php endif; endif; ?>
        <?php /* "Email me about this" — rendered only where the club leaves the
                 choice to people; the partial decides. Placed right under the
                 address it applies to, since it means nothing without one. */ ?>
        <?php tpl_render('notify_optin'); ?>


        <div class="field field-knows">
            <label for="knows"><?= e(t('signup_knows')) ?></label>
            <?php /* NO PRE-SELECTED ANSWER. The first entry was "I know the
                     rules", so anyone who skipped the question was recorded as
                     knowing them — and the person bringing the game prepared to
                     teach nobody. The placeholder is selected until they pick
                     something, and `required` plus the empty value means the
                     browser will not submit it; the server refuses it too.

                     Compared with ===, not (int): (int)null is 0, which would
                     quietly select "I know the rules" all over again. */ ?>
            <select id="knows" name="knows" required>
                <option value="" disabled<?= $form['knows'] === null ? ' selected' : '' ?>><?= e(t('knows_choose')) ?></option>
                <?php foreach ([0 => 'knows_yes', 1 => 'knows_somewhat', 2 => 'knows_no'] as $code => $k): ?>
                    <option value="<?= $code ?>"<?= $form['knows'] === $code ? ' selected' : '' ?>><?= e(t($k)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <?php // Data-protection consent. Renders nothing for a signed-in visitor,
              // or when the admin has left the wording empty. ?>
        <?= consent_field() ?>
        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= e(t('poll_vote')) ?></button>
            <a class="btn" href="index.php"><?= e(t('cancel')) ?></a>
        </div>
    </form>
</div>
