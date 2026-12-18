<?php
/* =============================================================================
 *  templates/light/bring_back.php — restore an archived game. Presentation.
 * -----------------------------------------------------------------------------
 *  Name (+ optional email) of whoever is restoring the game; on submit they
 *  become its new owner/bringer. No verification challenge — anyone may restore.
 *
 *  RENDER VARS:
 *    $game  — the archived game being restored.
 *    $form  — prefilled ['name','email'] (from the logged-in user, if any).
 *    $error — message above the form, or null.
 *    $csrf  — hidden CSRF field.
 * ============================================================================= */
?>
<div class="card card-narrow">
    <h1><?= e(t('bringback_title')) ?></h1>
    <p><?= e(t('bringback_intro', $game['name'])) ?></p>

    <?php if (!empty($error)): ?>
        <p class="msg msg-error"><?= e($error) ?></p>
    <?php endif; ?>

    <form method="post" action="bring_back.php?game=<?= (int)$game['id'] ?>">
        <?= $csrf ?>
        <?= antibot_field() ?>
        <input type="hidden" name="game" value="<?= (int)$game['id'] ?>">

        <div class="field field-name">
            <label for="name"><?= e(t('bringback_name')) ?></label>
            <input type="text" id="name" name="name" value="<?= e($form['name']) ?>" required>
            <?= privacy_note('name') ?>
        </div>

        <div class="field field-email">
            <label for="email"><?= e(t('bringback_email')) ?><?= email_required_for_game($game) ? ' *' : '' ?></label>
            <input type="email" id="email" name="email" value="<?= e($form['email']) ?>">
            <?= privacy_note('email') ?>
        </div>
        <?php if (opt_msg('msg_email_field') !== ''): ?>
            <p class="field-note"><?= e(opt_msg('msg_email_field')) ?></p>
        <?php endif; ?>

        <?php // Restoring re-owns the game, so the new owner picks the slot: the
              // original time was chosen by someone who has since withdrawn, and
              // the day's hours may have changed while it was put away. ?>
        <div class="field field-start_time">
            <label for="start_time"><?= e(t('f_start')) ?></label>
            <input type="time" id="start_time" name="start_time" value="<?= e($form['start_time']) ?>" required>
        </div>

        <?php // Consent, when the admin configured wording and this is a guest. ?>
        <?= consent_field() ?>
        <div class="form-actions">
            <?= $captcha ?>
            <button type="submit" class="btn btn-primary"><?= e(t('bringback_submit')) ?></button>
            <a class="btn" href="index.php"><?= e(t('cancel')) ?></a>
        </div>
    </form>
</div>
