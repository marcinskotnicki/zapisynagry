<?php
/* =============================================================================
 *  templates/light/admin_texts.php — manage the footer pages.
 * -----------------------------------------------------------------------------
 *  RENDER VARS:
 *    $csrf      — hidden CSRF field.
 *    $pages     — existing pages, in menu order.
 *    $editing   — the page being edited, or null when starting a new one.
 *    $show_form — whether to show the editor at all. Landing on the tab shows
 *                 just the list: a form that appears unasked reads as something
 *                 the admin is expected to fill in.
 * ============================================================================= */
?>
<h3><?= e(t('texts_title')) ?></h3>
<p class="muted"><?= e(t('texts_intro')) ?></p>

<?php if (!$pages): ?>
    <p class="muted"><?= e(t('texts_none')) ?></p>
<?php else: ?>
    <table class="grid">
        <thead>
            <tr>
                <th><?= e(t('texts_page_title')) ?></th>
                <th><?= e(t('texts_order')) ?></th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($pages as $i => $p): ?>
                <tr>
                    <td data-label="<?= e(t('texts_page_title')) ?>">
                        <a href="page.php?id=<?= (int)$p['id'] ?>"><?= e($p['title']) ?></a>
                        <?php if ((int)$p['is_hidden'] === 1): ?>
                            <span class="badge badge-muted page-hidden-badge"><?= e(t('texts_hidden_badge')) ?></span>
                        <?php endif; ?>
                        <?php // A template page still holding "[fill in: …]" gaps. ?>
                        <?php if (custom_page_has_placeholders($p['body'])): ?>
                            <span class="badge badge-warn page-todo-badge" title="<?= e(t('texts_todo_title')) ?>"><?= e(t('texts_todo_badge')) ?></span>
                        <?php endif; ?>
                    </td>
                    <td data-label="<?= e(t('texts_order')) ?>" class="nowrap">
                        <?php // Menu order. Arrows rather than a number field: the
                              // only thing an admin wants here is "this one above
                              // that one", and a swap cannot produce a tie. ?>
                        <?php if ($i > 0): ?>
                            <form method="post" action="admin.php?tab=texts" class="inline">
                                <?= $csrf ?>
                                <input type="hidden" name="action" value="move">
                                <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                <input type="hidden" name="dir" value="up">
                                <button class="btn btn-small" title="<?= e(t('texts_move_up')) ?>">&uarr;</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($i < count($pages) - 1): ?>
                            <form method="post" action="admin.php?tab=texts" class="inline">
                                <?= $csrf ?>
                                <input type="hidden" name="action" value="move">
                                <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                <input type="hidden" name="dir" value="down">
                                <button class="btn btn-small" title="<?= e(t('texts_move_down')) ?>">&darr;</button>
                            </form>
                        <?php endif; ?>
                    </td>
                    <td>
                        <a class="btn btn-small" href="admin.php?tab=texts&amp;edit=<?= (int)$p['id'] ?>"><?= e(t('edit')) ?></a>
                        <?php // Hide / show: kept, just not public. ?>
                        <form method="post" action="admin.php?tab=texts" class="inline">
                            <?= $csrf ?>
                            <input type="hidden" name="action" value="visibility">
                            <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                            <input type="hidden" name="hidden" value="<?= (int)$p['is_hidden'] === 1 ? '0' : '1' ?>">
                            <button class="btn btn-small"><?= e(t((int)$p['is_hidden'] === 1 ? 'texts_show' : 'texts_hide')) ?></button>
                        </form>
                        <form method="post" action="admin.php?tab=texts" class="inline"
                              onsubmit="return confirm('<?= e(t('texts_delete_confirm')) ?>');">
                            <?= $csrf ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                            <button class="btn btn-small btn-danger"><?= e(t('delete')) ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<?php if (!$show_form): ?>
    <div class="form-actions">
        <a class="btn btn-primary" href="admin.php?tab=texts&amp;new=1"><?= e(t('texts_add')) ?></a>
        <?php // The ready-made pages again (each is created once per install). ?>
        <form method="post" action="admin.php?tab=texts" class="inline">
            <?= $csrf ?>
            <input type="hidden" name="action" value="add_privacy">
            <button class="btn"><?= e(t('texts_add_privacy')) ?></button>
        </form>
        <form method="post" action="admin.php?tab=texts" class="inline">
            <?= $csrf ?>
            <input type="hidden" name="action" value="add_rules">
            <button class="btn"><?= e(t('texts_add_rules')) ?></button>
        </form>
    </div>
    <p class="field-note"><?= e(t('texts_add_privacy_note')) ?></p>
<?php else: ?>
<fieldset>
    <legend><?= e($editing ? t('texts_edit_page') : t('texts_new_page')) ?></legend>
    <form method="post" action="admin.php?tab=texts">
        <?= $csrf ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int)($editing['id'] ?? 0) ?>">
        <div class="field">
            <label for="page_title"><?= e(t('texts_page_title')) ?></label>
            <input type="text" id="page_title" name="title" maxlength="200"
                   value="<?= e($editing['title'] ?? '') ?>" required>
        </div>
        <div class="field">
            <label for="page_body_editor"><?= e(t('texts_page_body')) ?></label>
            <?php // Trix edits a HIDDEN input and writes HTML into it, so the
                  // field the controller reads is unchanged — without JS this
                  // degrades to nothing being editable here, which is why the
                  // plain textarea below stays as the fallback.
                  //
                  // The input must come BEFORE the editor element that names it,
                  // or Trix cannot find it at upgrade time. ?>
            <input type="hidden" id="page_body" name="body" value="<?= e($editing['body'] ?? '') ?>">
            <?php /* The upload endpoint and the CSRF token ride on the element,
                     so js/editor.js needs no server-rendered script block and no
                     assumptions about paths. Images attached in the editor are
                     uploaded through this; without it they were only ever a
                     preview and vanished on save. */ ?>
            <trix-editor input="page_body" id="page_body_editor" class="trix-content"
                         data-upload-url="upload_image.php"
                         data-csrf="<?= e(csrf_token()) ?>"
                         data-upload-error="<?= e(t('texts_upload_failed')) ?>"></trix-editor>

            <?php /* The markup view. Hidden until the script un-hides it: with
                     JavaScript off there is no editor to toggle away from, and a
                     button that does nothing is worse than no button. */ ?>
            <button type="button" class="btn btn-small js-html-toggle" hidden
                    data-label-html="<?= e(t('texts_view_html')) ?>"
                    data-label-rich="<?= e(t('texts_view_editor')) ?>"><?= e(t('texts_view_html')) ?></button>
            <textarea class="js-html-source" rows="16" hidden aria-label="<?= e(t('texts_view_html')) ?>"></textarea>

            <p class="field-note"><?= e(t('texts_page_body_note')) ?></p>
        </div>
        <div class="field">
            <label class="checkbox">
                <input type="checkbox" name="is_hidden" value="1"<?= (int)($editing['is_hidden'] ?? 0) === 1 ? ' checked' : '' ?>>
                <?= e(t('texts_hidden_label')) ?>
            </label>
            <p class="field-note"><?= e(t('texts_hidden_note')) ?></p>
        </div>
        <button type="submit" class="btn btn-primary"><?= e(t('save')) ?></button>
        <?php // Always offered now, not only when editing: the form can be open
              // for a NEW page too, and there has to be a way back to the list
              // that is not the browser's back button. ?>
        <a class="btn" href="admin.php?tab=texts"><?= e(t('cancel')) ?></a>
    </form>
</fieldset>
<?php endif; ?>
