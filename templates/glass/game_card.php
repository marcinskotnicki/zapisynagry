<?php
/* =============================================================================
 *  templates/glass/game_card.php — one game, as a glass strip.
 * -----------------------------------------------------------------------------
 *  THE MARKUP IS schematic-compact's, WITH TWO DELIBERATE EXCEPTIONS. The brief
 *  for this theme was "liquid glass, layout based on schematic-compact", so the
 *  structure is the same horizontal strip and almost everything besides it is
 *  css/style.css: frosted translucent panels instead of flat printed ones.
 *
 *  The two exceptions:
 *    1. The accent channel ($chan) keys off difficulty here, not the table
 *       number — see the comment at its assignment below for why.
 *    2. The ACTIVE card's identity block shows only the start time, not the
 *       zero-padded game-id chip (sc-id-num) schematic-compact shows beside
 *       it. That numbered-console look belongs to schematic-compact; glass
 *       keeps the archived state's '—' placeholder (identical in both
 *       themes) but drops the live id. If this ever needs restoring, the
 *       line is `<span class="sc-id-num"><?= str_pad((string)(int)$g['id'], 3,
 *       '0', STR_PAD_LEFT) ?></span>`, placed right after the sc-id-time span.
 *
 *  Copied rather than shared because tpl_file() resolves per theme with only a
 *  fallback to light — there is no mechanism for one theme to inherit another's
 *  partial. Everything BESIDES those two exceptions should stay identical to
 *  schematic-compact's: if the strip markup changes there, update this file
 *  from it rather than editing it on its own.
 *
 *  tests/test_newthemes.php asserts exactly that — identical apart from the
 *  header and the two exceptions above, each matched on its exact line so a
 *  DIFFERENT change to either spot still fails as unsanctioned drift. It also
 *  pins the same control set every fork is pinned to — classic once forked
 *  game_card.php and silently lost its anti-bot field.
 * ============================================================================= */
?>
<?php // Skipped entirely when the admin shows deleted games in full: the
      // active markup below renders instead, wrapped and forced read-only
      // by front_event.php. ?>
<?php if ((int)$g['is_archived'] === 1 && deleted_games_display() !== 'full'): ?>
    <article class="game-card game-archived sc-strip" id="game-<?= (int)$g['id'] ?>">
        <div class="sc-id"><span class="sc-id-num">—</span></div>
        <div class="sc-body">
            <h3 class="game-name"><?= e($g['name']) ?></h3>
            <p class="sc-note"><?= e(t('game_archived_note')) ?></p>
            <?php if (!$readonly): ?>
                <div class="sc-actions">
                    <a class="btn btn-small" href="bring_back.php?game=<?= (int)$g['id'] ?>" rel="nofollow"><?= e(t('bringback_button')) ?></a>
                    <?php if (is_admin()): ?>
                        <a class="btn btn-small btn-danger" href="delete_game.php?game=<?= (int)$g['id'] ?>" rel="nofollow"><?= e(t('game_purge_button')) ?></a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </article>
<?php else: ?>
    <?php
    $bucket = weight_bucket($g['weight']);
    $canMsg = !$readonly && messaging_allowed();
    $crew = [];
    $reserves = [];
    foreach ($g['players'] as $p) {
        if ((int)$p['is_reserve'] === 1) { $reserves[] = $p; } else { $crew[] = $p; }
    }
    $max  = (int)$g['max_players'];
    $open = max(0, $max - count($crew));
// THE COLOUR KEY IS DIFFICULTY here, which is where this theme parts company
    // with schematic-compact. There the accent keys off the TABLE NUMBER, so a
    // wall of strips reads as "which table is this on". A glass panel already
    // carries far more colour than a printed one, so spending it on the table —
    // which the heading directly above the list already states — wastes it;
    // spending it on weight makes the list scannable for "something light" at a
    // glance, which is the question people actually arrive with.
    //
    // Safe to diverge because glass does NOT colour the timeline by channel
    // (schematic-compact does, via .tl-chan-*, which is derived from the table
    // number in light's timeline.php). Were that added here, the bands would
    // disagree with the strips unless the timeline learned about weight too.
    //
    // weight_bucket() already returns 1..5, the exact range the .sc-chan-*
    // classes cover, so no arithmetic is needed and an unrated game still lands
    // in a real bucket rather than falling out of the scale.
    $chan = $bucket;
    // The track draws a chip per seat, capped so a huge game stays one row.
    $trackSlots = min($max, 12);
    ?>
    <article class="game-card sc-strip sc-chan-<?= $chan ?>" id="game-<?= (int)$g['id'] ?>">

        <?php // ---- Identity block: the coloured tab that keys the strip ---- ?>
        <div class="sc-id">
            <span class="sc-id-time"><?= e($g['start_time']) ?></span>
        </div>

        <div class="sc-body">
            <div class="sc-head">
                <?php $gLink = game_link($g); ?>
                <h3 class="game-name"><?php if ($gLink): ?><a href="<?= e($gLink) ?>" target="_blank" rel="noopener"><?= e($g['name']) ?></a><?php else: ?><?= e($g['name']) ?><?php endif; ?></h3>
                <?php if ($canMsg): ?>
                    <a class="msg-icon msg-icon-all" href="message.php?game=<?= (int)$g['id'] ?>" title="<?= e(t('msgbtn_game_all')) ?>" aria-label="<?= e(t('msgbtn_game_all')) ?>">&#9993;</a>
                <?php endif; ?>
                <?php if (!$readonly && verify_can_show_buttons($g['added_by_user_id'], $g['brings_email'] ?? null, $g)): ?>
                    <span class="sc-actions">
                        <a class="btn btn-small" href="edit_game.php?game=<?= (int)$g['id'] ?>" rel="nofollow"><?= e(t('edit')) ?></a>
                        <?php // A game a poll became, whose poll can still come back (see poll_reopen_check()). ?>
                        <?php if (game_can_reopen_poll($g)): ?>
                            <a class="btn btn-small btn-reopen-poll" href="reopen_poll.php?game=<?= (int)$g['id'] ?>" rel="nofollow"><?= e(t('poll_reopen_button')) ?></a>
                        <?php endif; ?>
                        <?php // Admin-only: move this game to another table on the same day.
                              // Guarded again server-side in move_item.php — hiding a button
                              // is a UI courtesy, not a permission check. ?>
                        <?php if (is_admin()): ?>
                            <a class="btn btn-small" href="move_item.php?game=<?= (int)$g['id'] ?>" rel="nofollow"><?= e(t('move_btn')) ?></a>
                        <?php endif; ?>
                        <a class="btn btn-small btn-danger" href="delete_game.php?game=<?= (int)$g['id'] ?>" rel="nofollow"><?= e(t('delete')) ?></a>
                    </span>
                <?php endif; ?>
                <?php // Add this game to a calendar — for EVERYONE, so outside the owner-only block above, but in the same spot. ?>
                <?= game_calendar_html($g) ?>
            </div>

            <?php // ---- Data cells: label above value, the way a panel legend
                  // annotates a diagram. ---- ?>
            <div class="sc-cells">
                <?php // The box art, sized to the cell row so it reads as the first
                      // chip in the strip's data run rather than a floating image.
                      // Placed here rather than out beside the roster because this
                      // row always exists and is always the same height — the track
                      // wraps, so the space next to it is not reliably free. ?>
                <?php if (!empty($g['thumbnail'])): ?>
                    <span class="sc-cell sc-cell-thumb"><img src="<?= e($g['thumbnail']) ?>" alt=""></span>
                <?php endif; ?>
                <span class="sc-cell sc-cell-weight weight-<?= $bucket ?>">
                    <span class="sc-key"><?= e(t('cl_weight')) ?></span>
                    <span class="sc-val"><?= e(number_format((float)$g['weight'], 1, ',', '')) ?></span>
                </span>
                <?php if ((int)$g['length_minutes'] > 0): ?>
                    <span class="sc-cell">
                        <span class="sc-key"><?= e(t('cl_length')) ?></span>
                        <span class="sc-val"><?= (int)$g['length_minutes'] ?>&#8242;</span>
                    </span>
                <?php endif; ?>
                <span class="sc-cell">
                    <span class="sc-key"><?= e(t('cl_players')) ?></span>
                    <span class="sc-val"><?= count($crew) ?>/<?= $max ?></span>
                </span>
                <?php if (!empty($g['language'])): ?>
                    <span class="sc-cell">
                        <span class="sc-key"><?= e(t('cl_version')) ?></span>
                        <span class="sc-val"><?= e($g['language']) ?></span>
                    </span>
                <?php endif; ?>
                <?php if (!empty($g['brings_name'])): ?>
                    <span class="sc-cell sc-cell-wide">
                        <span class="sc-key"><?= e(game_brings_label($g)) ?></span>
                        <span class="sc-val"><?= e($g['brings_name']) ?><?= game_club_note_html($g) ?></span>
                    </span>
                <?php endif; ?>
                <?php // No key label on this one: unlike "weight 3,5" the rules
                      // value is a whole phrase that already says what it is
                      // ("explains the rules"), so a label would just repeat it. ?>
                <span class="sc-cell sc-cell-wide sc-cell-rules rules-<?= rules_tone($g['explain_rules']) ?>">
                    <span class="sc-val"><?= e(explain_rules_label($g['explain_rules'])) ?></span>
                </span>
                <?php // Rules / manual link, as its own cell right after the rules
                      // one so it joins the same run. manual_link() returns null
                      // when the admin has the feature off, so it disappears
                      // everywhere at once without touching stored data. ?>
                <?php if (($mlink = manual_link($g)) !== null): ?>
                    <a class="sc-cell sc-cell-manual game-manual" href="<?= e($mlink) ?>"
                       target="_blank" rel="noopener noreferrer"
                       title="<?= e(t('game_manual_title')) ?>">
                        <span class="sc-val"><?= e(t('game_manual_btn')) ?></span>
                    </a>
                <?php endif; ?>
            </div>

            <?php if (!empty($g['comment'])): ?>
                <p class="sc-comment"><?= nl2br(e($g['comment'])) ?></p>
            <?php endif; ?>

            <?php // ---- THE CAPACITY TRACK ---- ?>
            <div class="sc-track" role="group" aria-label="<?= e(t('cl_players')) ?>: <?= count($crew) ?>/<?= $max ?>">
                <?php for ($i = 0; $i < $trackSlots; $i++): ?>
                    <?php $p = $crew[$i] ?? null; ?>
                    <span class="sc-slot<?= $p ? ' sc-slot-on' : ' sc-slot-off' ?>">
                        <span class="sc-slot-n"><?= $i + 1 ?></span>
                        <?php if ($p): ?>
                            <span class="sc-slot-name"><?= player_name_html($p) ?></span>
                            <?php if ($p['knows_rules'] !== null && $p['knows_rules'] !== ''): ?>
                                <span class="sc-dot rules-<?= rules_tone($p['knows_rules']) ?>" title="<?= e(knows_rules_label($p['knows_rules'])) ?>"></span>
                            <?php endif; ?>
                            <?php if (is_admin() && !empty($p['user_id'])): ?>
                                <span class="p-acct" title="<?= e(t('player_account_bound', $p['account_name'] ?? ('#' . (int)$p['user_id']))) ?>">@</span>
                            <?php endif; ?>
                            <?php $signedBy = player_signed_up_by($p);
                                if ($signedBy !== ''): ?>
                                <span class="p-signedby"><?= e(t('player_signed_by', $signedBy)) ?></span>
                            <?php endif; ?>
                            <?php if ($canMsg && !empty($p['email'])): ?>
                                <a class="msg-icon" href="message.php?player=<?= (int)$p['id'] ?>" title="<?= e(player_msg_title($p)) ?>" aria-label="<?= e(t('msgbtn_player')) ?>">&#9993;</a>
                            <?php endif; ?>
                            <?php // Last, so the auto-margin parks it at the chip's right edge. ?>
                            <?php if (!$readonly && verify_can_show_buttons($p['user_id'], $p['email'] ?? null, $p)): ?>
                                <?= player_edit_html($p) /* pen: same rule as the remove button */ ?>
                                <a class="sc-slot-x" href="delete_player.php?player=<?= (int)$p['id'] ?>" title="<?= e(t('delete')) ?>" rel="nofollow">&times;</a>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="sc-slot-name sc-slot-free"><?= e(t('player_n', $i + 1)) ?></span>
                        <?php endif; ?>
                    </span>
                <?php endfor; ?>
                <?php if ($max > $trackSlots): ?>
                    <span class="sc-slot sc-slot-more"><?= e(t('cl_more_slots', $max - $trackSlots)) ?></span>
                <?php endif; ?>
            </div>

            <?php if (!empty($reserves)): ?>
                <div class="sc-track sc-track-reserve">
                    <span class="sc-track-label"><?= e(t('reserve_tag')) ?></span>
                    <?php foreach ($reserves as $p): ?>
                        <span class="sc-slot sc-slot-on player-reserve">
                            <span class="sc-slot-name"><?= player_name_html($p) ?></span>
                            <?php // A reserve's rules knowledge matters as much as a confirmed player's: they are who steps in when somebody drops out. Same markup the confirmed rows above use. ?>
                            <?php if ($p['knows_rules'] !== null && $p['knows_rules'] !== ''): ?><span class="sc-dot rules-<?= rules_tone($p['knows_rules']) ?>" title="<?= e(knows_rules_label($p['knows_rules'])) ?>"></span><?php endif; ?>
                            <?php if ($canMsg && !empty($p['email'])): ?>
                                <a class="msg-icon" href="message.php?player=<?= (int)$p['id'] ?>" title="<?= e(player_msg_title($p)) ?>" aria-label="<?= e(t('msgbtn_player')) ?>">&#9993;</a>
                            <?php endif; ?>
                            <?php if (!$readonly && verify_can_show_buttons($p['user_id'], $p['email'] ?? null, $p)): ?>
                                <?= player_edit_html($p) /* pen: same rule as the remove button */ ?>
                                <a class="sc-slot-x" href="delete_player.php?player=<?= (int)$p['id'] ?>" title="<?= e(t('delete')) ?>" rel="nofollow">&times;</a>
                            <?php endif; ?>
                        </span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="sc-foot">
                <?php if (!$readonly && can_signup()): ?>
                    <a class="btn btn-small btn-primary sc-signup" href="sign_up.php?game=<?= (int)$g['id'] ?>">
                        <?= $open === 0 ? e(t('signup_reserve')) : e(t('signup')) ?>
                    </a>
                <?php endif; ?>
                <?php if (opt_bool('allow_discussions')): ?>
                    <details class="comment-add sc-disc">
                        <?php $cCount = !empty($g['comments']) ? count($g['comments']) : 0; ?>
                        <summary class="sc-comments<?= $cCount > 0 ? ' has-comments' : '' ?>"><?= e(t('comments_toggle')) ?><?= $cCount > 0 ? ' (' . $cCount . ')' : '' ?></summary>
                        <?php if (!empty($g['comments'])): ?>
                            <ul class="comment-list">
                                <?php foreach ($g['comments'] as $c): ?>
                                    <li><span class="c-name"><?= e($c['name']) ?>:</span> <?= nl2br(e($c['comment'])) ?><?= comment_actions_html($c, 'game') ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                        <?php if (!$readonly): ?>
                            <form method="post" action="add_comment.php">
                                <?= csrf_field() ?>
                                <?= antibot_field() ?>
                                <input type="hidden" name="game" value="<?= (int)$g['id'] ?>">
                                <input type="text" name="name" placeholder="<?= e(t('comment_name')) ?>" value="<?= e(current_user()['display_name'] ?? '') ?>">
                                <textarea name="comment" rows="2" placeholder="<?= e(t('comment_text')) ?>" required></textarea>
                                <?= captcha_html('comment') ?>
                                <button type="submit" class="btn btn-small btn-primary"><?= e(t('comment_submit')) ?></button>
                            </form>
                        <?php endif; ?>
                    </details>
                <?php endif; ?>
            </div>
        </div>
    </article>
<?php endif; ?>
