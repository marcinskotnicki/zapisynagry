<?php
/* =============================================================================
 *  templates/light/sign_up.php — sign-up form. Presentation only.
 * -----------------------------------------------------------------------------
 *  Narrow card: name, optional email (starred when the admin requires it), and
 *  a "do you know the rules" select. The heading + note flip to the reserve
 *  wording when the game is already full. The optional admin "assigning a
 *  player" message shows at the top.
 *
 *  RENDER VARS:
 *    $game  — the game row being joined.
 *    $form  — prefilled values ['name','email','knows'].
 *    $full  — true if the game is full (this signup becomes a reserve).
 *    $error — message above the form, or null.
 *    $csrf  — hidden CSRF field.
 * ============================================================================= */
?>
<div class="card card-narrow">
    <h1><?= e($full ? t('signup_reserve') : t('signup_title')) ?></h1>
    <p class="muted"><?= e($game['name']) ?></p>

    <?php if (opt_msg('msg_assigning_player') !== ''): // optional admin-configured note ?>
        <p class="event-msg"><?= e(opt_msg('msg_assigning_player')) ?></p>
    <?php endif; ?>

    <?php if ($full): // tell them they'll join the reserve list ?>
        <p class="msg muted"><?= e(t('signup_full_note')) ?></p>
    <?php endif; ?>

    <?php if (!empty($error)): ?>
        <p class="msg msg-error"><?= e($error) ?></p>
    <?php endif; ?>

    <form method="post" action="sign_up.php?game=<?= (int)$game['id'] ?>">
        <?= $csrf ?>
        <?= antibot_field() ?>
        <?= captcha_html('signup') ?>
        <input type="hidden" name="game" value="<?= (int)$game['id'] ?>">

        <?php // With the proxy field on, this box means "who is filling the form
              // in" rather than "who is playing", so it says so. Without it, the
              // wording is unchanged — most clubs never see this. ?>
        <div class="field field-name">
            <label for="name"><?= e(signup_proxy_enabled() ? t('signup_your_name') : t('signup_name')) ?></label>
            <input type="text" id="name" name="name" value="<?= e($form['name']) ?>" maxlength="<?= TEXT_PERSON_MAX ?>" required>
            <?= privacy_note('name') ?>
        </div>

        <?php // Signing somebody else up — a parent entering a child. Optional:
              // left blank, the form behaves exactly as it always did. ?>
        <?php if (signup_proxy_enabled()): ?>
            <div class="field field-player_name">
                <label for="player_name"><?= e(t('signup_player_name')) ?></label>
                <input type="text" id="player_name" name="player_name" value="<?= e($form['player_name'] ?? '') ?>" maxlength="<?= TEXT_PERSON_MAX ?>">
                <?= privacy_note('name') ?>
                <p class="field-note"><?= e(t('signup_player_name_note')) ?></p>
            </div>
        <?php endif; ?>

        <div class="field field-email">
            <label for="email"><?= e(t('signup_email')) ?><?= email_required_for_game($game) ? ' *' : '' ?></label>
            <input type="email" id="email" name="email" value="<?= e($form['email']) ?>">
            <?= privacy_note('email') ?>
        </div>
        <?php if (opt_msg('msg_email_field') !== ''): ?>
            <p class="field-note"><?= e(opt_msg('msg_email_field')) ?></p>
        <?php endif; ?>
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
            <button type="submit" class="btn btn-primary"><?= e(t('signup_submit')) ?></button>
            <a class="btn" href="index.php"><?= e(t('cancel')) ?></a>
        </div>
    </form>
</div>
