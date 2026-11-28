<?php
/* =============================================================================
 *  templates/light/poll_candidate_form.php — add a candidate game to a poll.
 * -----------------------------------------------------------------------------
 *  PRESENTATION ONLY. Like the manual add-game form, but with the candidate-only
 *  "required players" field (the vote threshold) and no signup/bringer fields —
 *  candidates persist into the poll, not as a real game.
 *
 *  A BGG-sourced candidate locks its image (hidden bgg_id + thumbnail, shown as
 *  a preview); a manual candidate shows the predefined-thumbnail picker.
 *
 *  EDITING uses this same form, so the fields on offer can never differ between
 *  adding an option and changing one: $edit_id names the poll_games row being
 *  changed, which turns the heading, the submit label and the target into their
 *  edit wording. Zero (the default) means "adding".
 *
 *  RENDER VARS:
 *    $table  — the table the poll belongs to.
 *    $cand   — prefill values for the candidate.
 *    $source — 'manual' or 'bgg' (drives the image area + hidden fields).
 *    $thumbs — predefined thumbnails for the manual picker (empty for BGG).
 *    $edit_id— poll_games id being edited, or 0 when adding.
 *    $edit_draft — index of an option of a poll still being CREATED (in the
 *               session draft), or null. Either kind of edit gives the edit
 *               heading and a Save button.
 *    $cancel_url — where Cancel goes (the poll editor, or the add-poll screen).
 *    $error  — message above the form, or null.
 *    $csrf   — hidden CSRF field.
 * ============================================================================= */
$isBgg = ($source === 'bgg');   // BGG candidates keep a locked image
/* Defaults, so a caller that predates editing still renders the add form it
 * always did rather than a blank heading and a dead Cancel link. */
$edit_id    = (int)($edit_id ?? 0);
// An option of a poll still being created: its index in the session draft
// (0 is a real index, hence null for "none").
$edit_draft = isset($edit_draft) && $edit_draft !== null ? (int)$edit_draft : null;
$isEdit     = $edit_id > 0 || $edit_draft !== null;
$cancel_url = $cancel_url ?? ('add_poll.php?table=' . (int)$table['id']);
// Simple forms: as the game form — length and weight are advanced except for
// an option being added by hand, where nothing has filled them in.
$advLW = ($isEdit || $isBgg) ? ' adv-field' : '';
?>
<div class="card">
    <h1><?= e($isEdit ? t('poll_cand_edit_title') : t('addpoll_candidate_title')) ?></h1>

    <?php if (!empty($error)): ?>
        <p class="msg msg-error"><?= e($error) ?></p>
    <?php endif; ?>

    <form method="post" action="add_poll_game.php?table=<?= (int)$table['id'] ?>" class="game-form<?= form_simple_class() ?>">
        <?= $csrf ?>
        <?= antibot_field() ?>
        <input type="hidden" name="mode" value="save">
        <input type="hidden" name="table" value="<?= (int)$table['id'] ?>">
        <?php // Which row an edit updates. Absent while adding, so the same
              // handler appends instead — see add_poll_game.php's save branch. ?>
        <?php if ($edit_id > 0): ?>
            <input type="hidden" name="edit_cand" value="<?= $edit_id ?>">
        <?php elseif ($edit_draft !== null): ?>
            <input type="hidden" name="edit_draft" value="<?= $edit_draft ?>">
        <?php endif; ?>
        <input type="hidden" name="source" value="<?= e($source) ?>">
        <?php /* Picked from the club's own shelf — carried through the submit so
                 the candidate is stored with it, and on to the game it becomes
                 if it wins. */ ?>
        <?php if (!empty($cand['from_club'])): ?>
            <input type="hidden" name="from_club" value="1">
        <?php endif; ?>
        <?php if ($isBgg): // carry the locked BGG identity + image through ?>
            <input type="hidden" name="bgg_id" value="<?= e($cand['bgg_id']) ?>">
            <input type="hidden" name="thumbnail" value="<?= e($cand['thumbnail']) ?>">
        <?php endif; ?>

        <?php if ($isBgg): // locked BGG image preview ?>
            <div class="field field-thumbnail">
                <label><?= e(t('f_thumbnail')) ?></label>
                <?php if (!empty($cand['thumbnail'])): ?>
                    <img class="bgg-thumb" src="<?= e($cand['thumbnail']) ?>" alt="">
                <?php else: ?>
                    <span class="muted"><?= e(t('f_no_thumb')) ?></span>
                <?php endif; ?>
            </div>
        <?php else: // manual: pick from predefined thumbnails (or none) ?>
            <div class="field field-thumbnail">
                <label><?= e(t('f_thumbnail')) ?></label>
                <?php if (empty($thumbs)): ?>
                    <span class="muted"><?= e(t('f_no_thumb')) ?></span>
                <?php else: ?>
                    <div class="thumb-picker">
                        <label class="thumb-opt">
                            <input type="radio" name="thumbnail" value="" <?= $cand['thumbnail'] === '' ? 'checked' : '' ?>>
                            <span class="thumb-none-box"><?= e(t('no')) ?></span>
                        </label>
                        <?php foreach ($thumbs as $tn): ?>
                            <label class="thumb-opt">
                                <input type="radio" name="thumbnail" value="<?= e($tn['filename']) ?>" <?= $cand['thumbnail'] === $tn['filename'] ? 'checked' : '' ?>>
                                <img src="<?= e($tn['filename']) ?>" alt="">
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="field field-name">
            <label for="name"><?= e(t('addgame_name')) ?></label>
            <input type="text" id="name" name="name" value="<?= e($cand['name']) ?>" required>
        </div>

        <?php // "Choose version" — same inline chooser as the game form. ?>
        <?php if (!empty($versions)): ?>
            <?php tpl_render('game_version_pick', [
                'versions'   => $versions,
                'game_name'  => $cand['name'],
                'game_thumb' => (string)($cand['thumbnail'] ?? ''),
            ]); ?>
        <?php endif; ?>

        <?php // ONE container for every half-width field, not several rows of two.
              // .field-row is a 2-column grid, so the fields flow into it and any
              // that are switched off simply close the gap — with separate rows,
              // a hidden field left a hole and the row below could not fill it.
              // Order is unchanged; only the grouping is. ?>
        <div class="field-row">
            <div class="field field-length_minutes<?= $advLW ?>">
                <label for="length_minutes"><?= e(t('f_length')) ?></label>
                <input type="number" id="length_minutes" name="length_minutes" min="0" value="<?= e($cand['length_minutes']) ?>">
            </div>
            <div class="field field-weight<?= $advLW ?>">
                <label for="weight"><?= e(t('f_weight')) ?></label>
                <input type="number" id="weight" name="weight" min="1" max="5" step="0.01" value="<?= e($cand['weight']) ?>">
            </div>
            <div class="field field-max_players">
                <label for="max_players"><?= e(t('f_maxplayers')) ?></label>
                <input type="number" id="max_players" name="max_players" min="1" value="<?= e($cand['max_players']) ?>">
            </div>
            <div class="field field-required_players">
                <label for="required_players"><?= e(t('poll_required')) ?></label>
                <input type="number" id="required_players" name="required_players" min="1" value="<?= e($cand['required_players']) ?>">
            </div>
            <div class="field field-language">
                <label for="language"><?= e(t('f_language')) ?></label>
                <?php
                // Same admin-configured dropdown as the game form (see add_game_form).
                $langOpts = game_language_options();
                $curLang  = (string)($cand['language'] ?? '');
                ?>
                <select id="language" name="language">
                    <option value=""><?= e(t('f_language_none')) ?></option>
                    <?php foreach ($langOpts as $lo): ?>
                        <option value="<?= e($lo) ?>"<?= $curLang === $lo ? ' selected' : '' ?>><?= e($lo) ?></option>
                    <?php endforeach; ?>
                    <?php if ($curLang !== '' && !in_array($curLang, $langOpts, true)): ?>
                        <option value="<?= e($curLang) ?>" selected><?= e($curLang) ?></option>
                    <?php endif; ?>
                </select>
            </div>
            <?php // Same rules/manual link a full game can carry, so a candidate
                  // that wins the poll arrives with its rules already attached. ?>
            <?php if (opt_bool('allow_manual_links')): ?>
                <div class="field field-manual_link adv-field">
                    <label for="manual_link"><?= e(t('f_manual_link')) ?></label>
                    <input type="url" id="manual_link" name="manual_link"
                           value="<?= e($cand['manual_link'] ?? '') ?>" placeholder="https://">
                </div>
            <?php endif; ?>
        </div>

        <?php // Custom link, matching the game form exactly: manual candidates
              // only (a BGG one links via bgg_id) and only while the admin allows
              // it. Full width like the game form's — a URL is long, and pairing
              // it would squeeze both it and its neighbour. ?>
        <?php if (!$isBgg && opt_bool('allow_custom_game_links')): ?>
            <div class="field field-link">
                <label for="link"><?= e(t('f_link')) ?></label>
                <input type="url" id="link" name="link" value="<?= e($cand['link'] ?? '') ?>" placeholder="https://">
            </div>
        <?php endif; ?>

        <?= form_more_link() ?>
        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= e($isEdit ? t('save') : t('poll_addgame')) ?></button>
            <a class="btn" href="<?= e($cancel_url) ?>"><?= e(t('cancel')) ?></a>
        </div>
    </form>
</div>
