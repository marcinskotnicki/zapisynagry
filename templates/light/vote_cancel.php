<?php
/* =============================================================================
 *  templates/light/vote_cancel.php — a guest withdraws their poll vote.
 * -----------------------------------------------------------------------------
 *  PRESENTATION ONLY. Up to two parts:
 *    - votes this device cast without an email, one button each;
 *    - "voted with an email?": the address (and, under email-code
 *      verification, then the code sent to it).
 *
 *  RENDER VARS:
 *    $cand         — the poll option (poll_games row) the vote is on.
 *    $device_votes — poll_votes rows this browser / network cast, no email.
 *    $by_email     — is the email route open?
 *    $email        — the address to prefill (last one used on this device).
 *    $code_step    — true once a code has been sent: show the code box.
 *    $error        — message above the forms, or null.
 *    $back         — link back to the poll.
 *    $captcha      — captcha field for the email route ('' when not required).
 *    $csrf         — hidden CSRF field.
 * ============================================================================= */
$hidden = $csrf . antibot_field() . '<input type="hidden" name="poll_game" value="' . (int)$cand['id'] . '">';
$action = 'cancel_vote.php?poll_game=' . (int)$cand['id'];
?>
<div class="card card-narrow">
    <h1><?= e(t('vote_cancel_title')) ?></h1>
    <p><?= e(t('vote_cancel_intro', $cand['name'])) ?></p>

    <?php if (!empty($error)): ?>
        <p class="msg msg-error"><?= e($error) ?></p>
    <?php endif; ?>

    <?php if (!empty($device_votes) && empty($code_step)): ?>
        <h2 class="vote-cancel-head"><?= e(t('vote_cancel_device_head')) ?></h2>
        <form method="post" action="<?= e($action) ?>" class="vote-cancel-device">
            <?= $hidden ?>
            <input type="hidden" name="choice" value="device">
            <div class="form-actions">
                <?php foreach ($device_votes as $v): ?>
                    <button type="submit" name="vote" value="<?= (int)$v['id'] ?>" class="btn btn-danger">
                        <?= e(t('vote_cancel_device_btn', $v['name'])) ?>
                    </button>
                <?php endforeach; ?>
            </div>
        </form>
    <?php endif; ?>

    <?php if (!empty($by_email)): ?>
        <?php if (!empty($device_votes) && empty($code_step)): ?>
            <h2 class="vote-cancel-head"><?= e(t('vote_cancel_email_head')) ?></h2>
        <?php endif; ?>
        <form method="post" action="<?= e($action) ?>">
            <?= $hidden ?>
            <?php if (!empty($code_step)): ?>
                <p class="muted"><?= e(t('verify_code_sent')) ?></p>
                <div class="field field-vcode">
                    <label for="vcode"><?= e(t('verify_code_label')) ?></label>
                    <input type="text" id="vcode" name="vcode" inputmode="numeric" autocomplete="one-time-code" required autofocus>
                </div>
                <div class="form-actions">
                    <button type="submit" name="choice" value="code" class="btn btn-danger"><?= e(t('vote_cancel_code_btn')) ?></button>
                    <a class="btn" href="<?= e($back) ?>"><?= e(t('delplayer_no')) ?></a>
                </div>
            <?php else: ?>
                <p class="field-note"><?= e(t('vote_cancel_email_intro')) ?></p>
                <div class="field field-cemail">
                    <label for="cemail"><?= e(t('vote_cancel_email')) ?></label>
                    <input type="email" id="cemail" name="cemail" value="<?= e($email) ?>" required<?= empty($device_votes) ? ' autofocus' : '' ?>>
                </div>
                <?= $captcha ?>
                <div class="form-actions">
                    <button type="submit" name="choice" value="find" class="btn btn-danger"><?= e(t('vote_cancel_find')) ?></button>
                    <a class="btn" href="<?= e($back) ?>"><?= e(t('delplayer_no')) ?></a>
                </div>
            <?php endif; ?>
        </form>
    <?php else: ?>
        <?php if (empty($device_votes)): ?>
            <p class="msg msg-warn"><?= e(t('vote_cancel_device_none')) ?></p>
        <?php endif; ?>
        <p><a class="btn" href="<?= e($back) ?>"><?= e(t('delplayer_no')) ?></a></p>
    <?php endif; ?>
</div>
