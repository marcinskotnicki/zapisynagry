<?php
/* =============================================================================
 *  templates/glass/poll_card.php — one poll, as a glass strip.
 * -----------------------------------------------------------------------------
 *  THE MARKUP IS schematic-compact's, DELIBERATELY AND VERBATIM. The brief for
 *  this theme was "liquid glass, layout based on schematic-compact", so the
 *  structure is the same horizontal strip and the difference is entirely in
 *  css/style.css: frosted translucent panels instead of flat printed ones.
 *
 *  Copied rather than shared because tpl_file() resolves per theme with only a
 *  fallback to light — there is no mechanism for one theme to inherit another's
 *  partial. Keeping the two byte-identical below the header is the point: if
 *  the strip markup changes in schematic-compact, this file should be updated
 *  from it rather than edited on its own.
 *
 *  tests/test_glass.php asserts exactly that (identical apart from this header),
 *  and pins the same control set every other fork is pinned to — classic once
 *  forked game_card.php and silently lost its anti-bot field.
 * ============================================================================= */
// These four guards are light's, copied verbatim rather than reinvented — the
// "end voting now" rule in particular is ACCOUNT-ONLY (a verified guest may
// edit and delete but not force a resolve), which is easy to get subtly wrong.
$uid = current_user()['id'] ?? 0;
$canEnd = !$readonly && verify_can_end_poll($poll);
$canEditPoll = !$readonly && verify_can_show_buttons($poll['proposer_user_id'], $poll['proposer_email'] ?? null, $poll);
$canMsgAll   = !$readonly && messaging_allowed();
$canAddCand  = !$readonly && poll_can_add_candidate($poll);
// THE COLOUR KEY comes from the table NUMBER, not its row id. Two reasons:
    // the number is what the visitor sees ("Table #2") and is 1,2,3… per event,
    // so adjacent tables always differ and the key is stable; and it is the one
    // value the TIMELINE can also derive, which is what lets a game's band
    // there match its strip here. Falls back to the row id if the render var is
    // ever absent, so an older caller still gets a colour rather than none.
    // A POLL HAS NO DIFFICULTY OF ITS OWN — each candidate carries one, and
    // picking any single candidate's would be arbitrary. Game strips key their
    // accent off weight in this theme, so a hue from that scale would assert a
    // difficulty this poll does not have: css/style.css overrides .sc-poll to a
    // colour off the scale entirely. This value is left computed and rendered
    // so the markup stays shared with schematic-compact, where it IS the key.
    $chan = (((int)($table_no ?? $poll['table_id'])) % 5) + 1;
?>
<article class="poll-card sc-strip sc-poll sc-chan-<?= $chan ?>" id="poll-<?= (int)$poll['id'] ?>">

    <?php // Identity block, same shape as a game's — but tagged, because this
          // one is not settled yet. ?>
    <div class="sc-id">
        <span class="sc-id-time"><?= e($poll['start_time']) ?></span>
        <span class="sc-id-num poll-tag"><?= e(t('poll_label')) ?></span>
    </div>

    <div class="sc-body">
        <div class="sc-head">
            <h3 class="game-name sc-poll-title">
                <?php if (!empty($poll['proposer_name'])): ?>
                    <span class="poll-by"><?= e(t('poll_proposer')) ?>: <strong><?= e($poll['proposer_name']) ?></strong></span>
                    <?php if (!$readonly && messaging_allowed() && !empty($poll['proposer_email'])): ?>
                        <a class="msg-icon" href="message.php?poll_owner=<?= (int)$poll['id'] ?>" title="<?= e(t('msgbtn_poll_owner')) ?>" aria-label="<?= e(t('msgbtn_poll_owner')) ?>">&#9993;</a>
                    <?php endif; ?>
                <?php endif; ?>
            </h3>
            <?php if ($canMsgAll): ?>
                <a class="msg-icon msg-icon-all" href="message.php?poll=<?= (int)$poll['id'] ?>" title="<?= e(t('msgbtn_poll_all')) ?>" aria-label="<?= e(t('msgbtn_poll_all')) ?>">&#9993;</a>
            <?php endif; ?>
            <?php if ($canEditPoll || $canEnd || $canAddCand): ?>
                <span class="sc-actions">
                    <?php if ($canEditPoll): ?>
                        <a class="btn btn-small btn-danger poll-del-btn" href="delete_poll.php?poll=<?= (int)$poll['id'] ?>" rel="nofollow"><?= e(t('poll_delete')) ?></a>
                        <a class="btn btn-small" href="edit_poll.php?poll=<?= (int)$poll['id'] ?>" rel="nofollow"><?= e(t('poll_edit')) ?></a>
                        <?php if (is_admin()): // move this poll to another table on the same day ?>
                            <a class="btn btn-small" href="move_item.php?poll=<?= (int)$poll['id'] ?>" rel="nofollow"><?= e(t('move_btn')) ?></a>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($canEnd): ?>
                        <a class="btn btn-small poll-end-btn" href="end_poll.php?poll=<?= (int)$poll['id'] ?>" rel="nofollow"><?= e(t('poll_end_now')) ?></a>
                    <?php endif; ?>
                    <?php if ($canAddCand): ?>
                        <a class="btn btn-small" href="add_poll_game.php?poll=<?= (int)$poll['id'] ?>"><?= e(t('poll_add_game')) ?></a>
                    <?php endif; ?>
                </span>
            <?php endif; ?>
        </div>

        <?php if (!empty($poll['deadline'])): ?>
            <div class="sc-cells">
                <span class="sc-cell">
                    <span class="sc-key"><?= e(t('poll_deadline')) ?></span>
                    <span class="sc-val"><?= e(substr($poll['deadline'], 0, 16)) ?></span>
                </span>
            </div>
        <?php endif; ?>

        <?php /* The proposer's own note about the poll. Every other card shows
               * it; these three forks simply never rendered it, so a proposer
               * explaining what the vote was about was writing into nothing.
               *
               * ABOVE the candidates, as on the light card: it is context for
               * the choice, not a footnote to it. */ ?>
        <?php if (!empty($poll['comment'])): ?>
            <p class="game-comment"><?= nl2br(e($poll['comment'])) ?></p>
        <?php endif; ?>

        <?php // ---- Candidates as side-by-side modules ---- ?>
        <ul class="poll-options sc-modules">
            <?php foreach ($poll['games'] as $c):
                // Field names are light's: 'votes' (not vote_count) and the
                // per-viewer 'voted' flag the controller already resolved.
                $votes = (int)$c['votes'];
                $need  = max(1, (int)$c['required_players']);
                $pct   = min(100, (int)round($votes / $need * 100));
                $full  = $votes >= $need;
                $mine  = !empty($c['voted']);
            ?>
                <li class="poll-option sc-module<?= $full ? ' sc-module-full' : '' ?>">
                    <div class="sc-module-head">
                        <?php // Tiny box art beside the name, when the candidate has one. ?>
                        <?php if (!empty($c['thumbnail'])): ?>
                            <img class="poll-opt-thumb" src="<?= e($c['thumbnail']) ?>" alt="" loading="lazy">
                        <?php endif; ?>
                        <?php $cLink = game_link($c); ?>
                        <?php // game_link() rather than a hand-built BGG URL: it also honours
                              // a custom link on a non-BGG candidate, and re-checks the admin
                              // option on the way out, so switching custom links off hides them
                              // everywhere at once without touching stored data. ?>
                        <?php if ($cLink): ?>
                            <a class="poll-opt-name" href="<?= e($cLink) ?>" target="_blank" rel="noopener"><?= e($c['name']) ?></a>
                        <?php else: ?>
                            <span class="poll-opt-name"><?= e($c['name']) ?></span>
                        <?php endif; ?>
                    </div>
                    <p class="poll-opt-meta">
                        <span class="weight-badge weight-<?= weight_bucket($c['weight']) ?>"><?= e(number_format((float)$c['weight'], 1, ',', '')) ?></span>
                        <?php if ((int)$c['length_minutes'] > 0): ?><span class="sc-val"><?= (int)$c['length_minutes'] ?>&#8242;</span><?php endif; ?>
                        <span class="poll-opt-votes"><?= e(t('poll_votes', $votes, $need)) ?></span>
                        <?php // The candidate's own rules link, if it has one. Uses the
                              // same helper as a game card, so the admin toggle governs
                              // both in one place. ?>
                        <?php if (($cmlink = manual_link($c)) !== null): ?>
                            <a class="poll-opt-manual game-manual" href="<?= e($cmlink) ?>"
                               target="_blank" rel="noopener noreferrer"
                               title="<?= e(t('game_manual_title')) ?>"><?= e(t('game_manual_btn')) ?></a>
                        <?php endif; ?>
                    </p>
                    <?php // The gauge: a ruled bar with its own scale, the way a
                          // track on these boards carries tick marks. ?>
                    <span class="poll-opt-bar<?= $full ? ' is-full' : '' ?>" aria-hidden="true"><span style="width: <?= $pct ?>%"></span></span>
                <?php /* WHO voted, when the proposer asked for it. Names only —
                       * the email a guest gave when voting is not the club's to
                       * publish, and nothing here needs it. */ ?>
                <?php if (!empty($poll['show_results']) && !empty($c['voters'])): ?>
                    <span class="poll-opt-voters"><span class="poll-opt-voters-label"><?= e(t('poll_voters_label')) ?></span> <?= poll_voters_html($c) ?></span>
                <?php endif; ?>
                    <?php if (!$readonly): ?>
                        <?php if ($mine): ?>
                            <form method="post" action="vote.php?poll_game=<?= (int)$c['id'] ?>" class="inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="cancel">
                                <input type="hidden" name="poll_game" value="<?= (int)$c['id'] ?>">
                                <button type="submit" class="btn btn-small"><?= e(t('poll_cancel_vote')) ?></button>
                            </form>
                        <?php else: ?>
                            <a class="btn btn-small btn-primary" href="vote.php?poll_game=<?= (int)$c['id'] ?>" rel="nofollow"><?= e(t('poll_vote')) ?></a>
                            <?php if (!empty($c['guest_cancel'])): // a guest's vote, found by its email ?>
                                <a class="btn btn-small poll-guest-cancel" href="cancel_vote.php?poll_game=<?= (int)$c['id'] ?>" rel="nofollow"><?= e(t('poll_cancel_vote')) ?></a>
                            <?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>

        <?php if (opt_bool('allow_discussions')): ?>
            <div class="sc-foot">
                <details class="comment-add sc-disc">
                    <?php $cCount = !empty($poll['comments']) ? count($poll['comments']) : 0; ?>
                    <summary class="sc-comments<?= $cCount > 0 ? ' has-comments' : '' ?>"><?= e(t('comments_toggle')) ?><?= $cCount > 0 ? ' (' . $cCount . ')' : '' ?></summary>
                    <?php if (!empty($poll['comments'])): ?>
                        <ul class="comment-list">
                            <?php foreach ($poll['comments'] as $c): ?>
                                <li><span class="c-name"><?= e($c['name']) ?>:</span> <?= nl2br(e($c['comment'])) ?><?= comment_actions_html($c, 'poll') ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if (!$readonly): ?>
                        <form method="post" action="add_comment.php">
                            <?= csrf_field() ?>
                            <?= antibot_field() ?>
                            <input type="hidden" name="poll" value="<?= (int)$poll['id'] ?>">
                            <input type="text" name="name" placeholder="<?= e(t('comment_name')) ?>" value="<?= e(current_user()['display_name'] ?? guest_identity()['name']) ?>">
                            <textarea name="comment" rows="2" placeholder="<?= e(t('comment_text')) ?>" required></textarea>
                            <?= captcha_html('comment') ?>
                            <button type="submit" class="btn btn-small btn-primary"><?= e(t('comment_submit')) ?></button>
                        </form>
                    <?php endif; ?>
                </details>
            </div>
        <?php endif; ?>
    </div>
</article>
