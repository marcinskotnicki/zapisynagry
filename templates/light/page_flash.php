<?php
/* =============================================================================
 *  templates/light/page_flash.php — the result of the last action, at the top
 *  of the front page.
 * -----------------------------------------------------------------------------
 *  PRESENTATION ONLY. Everything on the front page posts to a small endpoint
 *  that redirects back here (a comment, a signup, a vote), so this is where a
 *  refusal is explained: a wrong captcha, a guest comment with a link in it.
 *  The newsletter box shows its own results next to its form instead.
 *
 *  RENDER VARS:
 *    $flash      — the message, or null for nothing.
 *    $flash_kind — 'ok' | 'error' | 'warn'.
 * ============================================================================= */
if (empty($flash)) return;
$kind = in_array($flash_kind ?? 'ok', ['ok', 'error', 'warn'], true) ? $flash_kind : 'ok';
?>
<p class="msg msg-<?= e($kind) ?> page-flash" role="<?= $kind === 'ok' ? 'status' : 'alert' ?>"><?= e($flash) ?></p>
