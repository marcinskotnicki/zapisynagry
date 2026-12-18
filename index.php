<?php
/* =============================================================================
 *  index.php — the event front page.
 * -----------------------------------------------------------------------------
 *  Shows the current event (or an archived event read-only via ?e=token):
 *  header, day tabs, the active day's tables and their games, and the
 *  add-table / add-game controls (subject to permissions and the table cap).
 *
 *  This is a CONTROLLER: it gathers data with the inc/events.php helpers and
 *  hands it to templates. The only write it performs itself is "add a table".
 * ============================================================================= */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/events.php';
require_once __DIR__ . '/inc/sitepolls.php';   // the admin's opinion polls
require __DIR__ . '/inc/mailing.php';   // the signup box under the timeline
require __DIR__ . '/inc/captcha.php';   // ...which renders a captcha when one is required
require __DIR__ . '/inc/polls.php';    // poll_resolve_expired() below (events.php only
                                       // loads it lazily, inside event_tables_full)
require_once __DIR__ . '/inc/verify.php';   // verify_can_show_buttons() used inside the game cards
require __DIR__ . '/inc/notify.php';   // a deadline resolution sends the conclusion email

// POOR MAN'S CRON: shared hosting has no scheduler, so expired poll deadlines
// are settled here, on ordinary visits to the front page (cheap no-op when
// nothing is due). See poll_resolve_expired() in inc/polls.php.
poll_resolve_expired();

// Same poor-man's-cron slot: retire events whose last day is far enough past,
// when the admin has asked for that. A cheap no-op unless both public archives
// and a non-zero auto_archive_days are set. Runs BEFORE the event is resolved
// so a just-retired event renders read-only on this very request rather than
// staying editable until the next one.
events_auto_archive();

// Same slot again: discard audit entries past their retention period. Throttled
// to once a day inside the function, and a no-op when retention is set to 0.
logs_prune();
verification_codes_prune();    // expired one-time codes (they hold an email address)
custom_pages_seed_templates(); // once per install: the ready-made privacy and rules pages (hidden)

// Decide which event to show: live (interactive) or an archived one (read-only).
$resolved = event_resolve();
$event    = $resolved['event'];
$readonly = $resolved['readonly'];
// The footer's calendar links belong to the event actually on screen — which,
// with several active events, is not necessarily the site's default one.
$GLOBALS['footer_event'] = $event;

/* THE EVENT LIST as a landing page, when the admin asked for it.
 *
 * Only when NOTHING names an event: an explicit ?event=<id> opens that event as
 * always, and so does a share token, so every existing link and bookmark keeps
 * working. Without the option this whole block is skipped and the front page
 * opens an event exactly as it always has.
 *
 * Rendered even when there is only one active event: a club that turned this on
 * wants the list as its front door, and having it vanish at one event would
 * make the setting look broken on the quiet weeks. */
if (home_event_list_enabled()
    && (int)($_GET['event'] ?? 0) === 0
    && ($_GET['e'] ?? '') === ''
    /* ...and no ?day= either. front_url() leaves the event id OUT when the
     * target IS the current event, since index.php?day=2 already resolves to
     * it — so a link or a redirect to the live event's day arrives here naming
     * only a day. Without this test the list would swallow all of them: every
     * PRG after adding a game, signing up, voting or ending a poll lands back
     * on the front page, and the person would be bounced to the list instead of
     * the card they just acted on. A URL that names a day is asking for that
     * day, not for the index. */
    && (int)($_GET['day'] ?? 0) === 0) {
    /* A row per DAY, in date order across every event, or the default row per
     * event. The rows are the same shape either way (a day row carries its
     * event's columns), so the template renders one list and only the date and
     * the link differ. */
    $evByDay = event_list_by_day_enabled();
    /* Yesterday, not today: an event that runs past midnight is still the
     * session people are looking for at 01:00, so dropping it at midnight would
     * hide the very day in progress. Only meaningful per-day — a whole event is
     * shown until it is archived, which is what "active" already means. */
    $evFrom = ($evByDay && opt_bool('hide_past_days'))
        ? date('Y-m-d', strtotime('-1 day')) : null;
    $evListRows = $evByDay ? events_active_days($evFrom) : events_active();
    /* Statistics for whatever a row IS: a day's own games in day mode, the
     * whole event's in event mode. One batched query set either way, or []
     * when the summary is switched off. */
    $evStats = [];
    if (event_stats_enabled()) {
        $evStats = $evByDay
            ? event_days_stats(array_column($evListRows, 'day_id'))
            : events_stats(array_column($evListRows, 'id'));
    }
    /* The list is not one event, so the footer's "add THIS event" links have
     * nothing to point at. Said explicitly: left unset, the footer would fall
     * back to the site's default event, which is not the one being looked at. */
    $GLOBALS['footer_event'] = null;
    tpl_render('header', ['page_title' => t('app_name')]);
    tpl_render('page_flash', ['flash' => flash_get(), 'flash_kind' => flash_kind()]);
    /* The admin's opinion polls, at the top or the bottom of the page — on this
     * landing list as well as on an event, since this is the front page too. */
    $spBack = 'index.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
    $spHtml = tpl_capture('site_polls', ['back' => $spBack]);
    if (site_polls_position() === 'top') echo $spHtml;
    tpl_render('front_event_list', [
        'events' => $evListRows,
        'stats'  => $evStats,
        'by_day' => $evByDay,
    ]);
    if (site_polls_position() === 'bottom') echo $spHtml;
    tpl_render('footer');
    exit;
}

// No event at all yet -> the simple placeholder (prompt admin to create one).
if (!$event) {
    tpl_render('header', ['page_title' => t('app_name')]);
    tpl_render('page_flash', ['flash' => flash_get(), 'flash_kind' => flash_kind()]);
    /* Still the front page, so the admin's polls appear here too — a club
     * between events is exactly when "which date suits you?" gets asked. */
    $spHtml = tpl_capture('site_polls', ['back' => 'index.php']);
    if (site_polls_position() === 'top') echo $spHtml;
    tpl_render('front_placeholder', ['event' => null]);
    if (site_polls_position() === 'bottom') echo $spHtml;
    tpl_render('footer');
    exit;
}

$days     = event_days($event['id']);
$numDays  = max(1, (int)$event['num_days']);

/* Active day from ?day= (1-based), clamped to range (bad values -> day 1).
 *
 * With NO ?day= at all, an event may nominate a day to open on — useful once a
 * multi-day event is under way and the interesting day is no longer the first.
 * An explicit ?day= always wins, so a tab someone clicked, a bookmark and a
 * shared link all still land exactly where they say.
 *
 * highlight_day is a day_index rather than an event_days.id, so it survives days
 * being rebuilt when an event's length changes. */
$explicitDay = isset($_GET['day']);
$activeDay   = (int)($_GET['day'] ?? 0);
if (!$explicitDay) $activeDay = (int)($event['highlight_day'] ?? 0);
// One clamp for both routes. A stale highlight_day — left pointing past the end
// by shortening an event — lands here exactly like a bad ?day= and falls back
// to day 1, so the stored value needs no separate range check of its own.
if ($activeDay < 1 || $activeDay > $numDays) $activeDay = 1;
$dayRow = event_day($event['id'], $activeDay);

/* ---- Add a table (POST, interactive view only) --------------------------- */
if (!$readonly && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_table') {
    csrf_check();
    if (can_add_games() && $dayRow) {
        $max   = opt_int('max_tables');                  // 0 = unlimited
        $count = event_table_count($dayRow['id']);
        if ($max === 0 || $count < $max) {               // respect the cap
            $num = event_next_table_number($dayRow['id']);
            // Optional table name: only honoured when the option-gated
            // permission allows the CURRENT visitor to set one ('' -> NULL).
            $tname = table_names_can_set() ? trim($_POST['table_name'] ?? '') : '';
            // Junk ("'", "---") or oversize labels are dropped: the table is
            // still created, just without a name.
            if ($tname !== '' && (!text_has_content($tname) || text_too_long($tname, TEXT_NAME_MAX))) $tname = '';
            db_run('INSERT INTO game_tables (event_id, day_id, table_number, table_name) VALUES (?,?,?,?)',
                   [$event['id'], $dayRow['id'], $num, $tname !== '' ? $tname : null]);
            log_action('table_add', 'Table #' . $num . ' (day ' . $activeDay . ')');
        }
    }
    // front_url(), not a hand-built URL: with more than one event live this
    // page must come back to the SAME one, not the earliest open one.
    redirect(front_url($activeDay, (int)$event['id']));      // PRG: avoid resubmit on refresh
}

/* ---- Rename a table (POST, interactive view only) ------------------------ */
// The tiny edit button on a table block leads to an inline form (see the
/* ---- Delete an EMPTY table (POST, admins only) ---------------------------
 *
 * Admin-only and empty-only, both re-checked here rather than trusted from the
 * fact that a button was drawn. Emptiness is counted from the database, so a
 * table holding a soft-deleted game is not empty — deleting cascades, and that
 * history would go with it.
 */
if (!$readonly && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_table') {
    csrf_check();
    if (is_admin()) {
        $delId  = (int)($_POST['table_id'] ?? 0);
        // Must belong to THIS event's active day — blocks stale or foreign ids.
        $delRow = ($delId && $dayRow)
            ? db_one('SELECT * FROM game_tables WHERE id = ? AND day_id = ?', [$delId, $dayRow['id']])
            : null;
        if ($delRow && table_is_empty($delId)) {
            db_run('DELETE FROM game_tables WHERE id = ?', [$delId]);
            log_action('table_delete', 'Table #' . $delRow['table_number']);
        }
    }
    redirect(front_url($activeDay, (int)$event['id']));   // PRG: a refresh must not repeat it
}

// ?rename_table= handling below); this is where that form lands. An empty
// name CLEARS the label (back to just "Table #N").
if (!$readonly && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rename_table') {
    csrf_check();
    if (table_names_can_edit()) {
        $tblId  = (int)($_POST['table_id'] ?? 0);
        // Table must belong to THIS event's active day (blocks stale/foreign ids).
        $tblRow = ($tblId && $dayRow)
            ? db_one('SELECT * FROM game_tables WHERE id = ? AND day_id = ?', [$tblId, $dayRow['id']])
            : null;
        if ($tblRow) {
            $tname = trim($_POST['table_name'] ?? '');
            // Same rule as adding: junk/oversize is treated as "no name".
            if ($tname !== '' && (!text_has_content($tname) || text_too_long($tname, TEXT_NAME_MAX))) $tname = '';
            db_run('UPDATE game_tables SET table_name = ? WHERE id = ?',
                   [$tname !== '' ? $tname : null, $tblId]);
            log_action('table_rename', 'Table #' . $tblRow['table_number'] . ' -> ' . ($tname !== '' ? $tname : '(none)'));
        }
    }
    // PRG back to the table's anchor (#table-<id>) so a successful save doesn't
    // scroll the page to the top. $tblId is safe here: it's an int, and if it
    // was a bad/foreign id the fragment simply matches nothing (harmless).
    redirect(front_url($activeDay, (int)$event['id'], '#table-' . (int)($_POST['table_id'] ?? 0)));
}

// Build the day's tables (with nested games + players, polls, comments).
$tables = $dayRow ? event_tables_full($dayRow['id']) : [];
// An archived event shows people's names as "K***" (archive_mask_names) —
// before the timeline is built from the same data, so it gets them masked too.
if (event_names_masked($event)) $tables = event_tables_mask_names($tables);

// Table-cap state for the view (controls whether the add-table button shows).
$max        = opt_int('max_tables');
$maxReached = ($max > 0 && $dayRow && event_table_count($dayRow['id']) >= $max);
$canAdd     = !$readonly && can_add_games();

// Table-name state for the view: whether the add form shows a name input,
// whether edit buttons render, and which table (if any) is showing its inline
// rename form right now (?rename_table=<id>, GET only — harmless if forged).
$canSetNames  = !$readonly && table_names_can_set();
$canEditNames = !$readonly && table_names_can_edit();
$renameTable  = $canEditNames ? (int)($_GET['rename_table'] ?? 0) : 0;

// Timeline for the active day (null when there are no games to draw). It's
// captured to a string and handed to the FOOTER's $after_content slot, so it
// renders outside the width-capped .content column at full page width.
$timeline     = $dayRow ? timeline_build($dayRow, $tables, opt_int('timeline_extension')) : null;
$timelineHtml = $timeline ? tpl_capture('timeline', ['timeline' => $timeline]) : '';

// Mailing-list signup box. Captured SEPARATELY from the timeline rather than
// appended to it: home_layout can place the two in either order, and while they
// shared one string the box was stuck to the timeline and travelled with it.
// Hidden on an archived event — no point collecting addresses for something
// that already happened.
$mailingHtml = '';
if (!$readonly && mailing_enabled()) {
    // Only its own result (subscribe.php tags it); anything else — a refused
    // comment, a wrong captcha — stays for the top of the page (page_flash).
    $mlFlash = $mlKind = null;
    if (flash_ctx() === 'mailing') {
        $mlFlash = flash_get();
        $mlKind  = flash_kind();   // read after flash_get(), which clears the text
    }
    $mailingHtml = tpl_capture('mailing_form', [
        'active_day' => $activeDay,
        'gdpr'       => mailing_gdpr_text(),
        'flash'      => $mlFlash,
        'flash_kind' => $mlKind,
        'csrf'       => csrf_field(),
    ]);
}

tpl_render('header', ['page_title' => $event['name']]);
tpl_render('page_flash', ['flash' => flash_get(), 'flash_kind' => flash_kind()]);
// Event switcher tabs: every ACTIVE event (not archived, not deleted), soonest
// first — the same set and the same order as current_event() chooses from, so
// the event the page landed on always has a tab. Only assembled when the
// feature is on, so the usual single-event install pays nothing for it.
$eventTabs = multi_events_enabled() ? events_active() : [];

/* The admin's opinion polls. TOP: above the event. BOTTOM: after the timeline,
 * so they are genuinely last rather than wedged between the tables and the
 * timeline below them. */
$spBack = 'index.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
$spHtml = tpl_capture('site_polls', ['back' => $spBack]);
if (site_polls_position() === 'top') echo $spHtml;
if (site_polls_position() === 'bottom') $timelineHtml = (string)$timelineHtml . $spHtml;

tpl_render('front_event', [
    'event_tabs'  => $eventTabs,
    'event'       => $event,
    'readonly'    => $readonly,
    'days'        => $days,
    'num_days'    => $numDays,
    'active_day'  => $activeDay,
    'day_row'     => $dayRow,
    'tables'      => $tables,
    'can_add'     => $canAdd,
    'max_reached' => $maxReached,
    'can_set_names'  => $canSetNames,    // show the optional name input on add-table
    'can_edit_names' => $canEditNames,   // show the tiny per-table rename button
    // Admins may remove a table that has nothing on it at all. Decided here so
    // the template does not run a query per table while rendering.
    'can_del_tables' => !$readonly && is_admin(),
    'rename_table'   => $renameTable,    // table id whose inline rename form is open (0 = none)
    'csrf'        => csrf_field(),
]);
tpl_render('footer', [
    'after_content' => $timelineHtml,
    'mailing_block' => $mailingHtml,
]);
