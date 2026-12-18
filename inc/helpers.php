<?php
/* =============================================================================
 *  inc/helpers.php — small shared utilities used across the app.
 * -----------------------------------------------------------------------------
 *  A grab-bag of tiny, dependency-light functions that several pages need:
 *  output escaping, redirects, one-shot "flash" messages, date/time validation,
 *  the "which event are we looking at" lookup, and the audit log writer.
 *  Nothing here holds state except the per-request cache inside current_event().
 * ============================================================================= */

/**
 * HTML-escape for output. Short name because it's used constantly in templates.
 * ALWAYS wrap any value that came from a user or the database in e() before
 * printing it into HTML — this is the app's main defence against XSS.
 *
 * @param mixed $s  Anything stringable.
 * @return string   Safe-to-print HTML text (quotes encoded too, for attributes).
 */
function e($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/**
 * Send a Location redirect and stop.
 * Calls exit so nothing after the redirect ever runs (important: a redirect that
 * keeps executing can leak output or perform unintended writes).
 *
 * @param string $url  Where to send the browser (relative URLs are fine).
 * @return void         Never returns — the script ends here.
 */
function redirect($url) {
    header('Location: ' . $url);
    exit;
}

/* ---- One-shot flash messages (survive a PRG redirect) -------------------- *
 * PRG = Post/Redirect/Get: after handling a POST we redirect so a page refresh
 * doesn't resubmit the form. But a redirect throws away any message we'd built.
 * The flash stashes one message in the session, to be read + cleared by the
 * page we land on. Relies on the session already being started (bootstrap does).
 * --------------------------------------------------------------------------- */

/**
 * Stash a message to show after the next redirect.
 *
 * $kind decides how it is drawn. It defaults to 'ok' so every existing caller
 * keeps working untouched — but a FAILURE must pass 'error', because a flash is
 * the only thing the visitor sees after a redirect and one drawn green reads as
 * "done" no matter what it says. ("That is not a BoardGameGeek address" was
 * being shown in the success colour, which is what prompted this.)
 *
 * @param string $msg   Already-translated, human-readable text.
 * @param string $kind  'ok' | 'error' | 'warn'.
 * @param string $ctx   Where on the page it belongs, when that is not the top:
 *                      'mailing' = the newsletter box at the bottom of the front
 *                      page, which shows its own result next to its form.
 *                      Anything else on the front page (a refused comment, a
 *                      wrong captcha) is shown at the top of the page, where the
 *                      visitor lands after the redirect.
 */
function flash_set($msg, $kind = 'ok', $ctx = '') {
    $_SESSION['flash'] = $msg;
    $_SESSION['flash_kind'] = in_array($kind, ['ok', 'error', 'warn'], true) ? $kind : 'ok';
    $_SESSION['flash_ctx'] = (string)$ctx;
}

/** Where the pending flash belongs ('' = the top of the page). Does not clear it. */
function flash_ctx() {
    return isset($_SESSION['flash']) ? (string)($_SESSION['flash_ctx'] ?? '') : '';
}

/**
 * Read and clear the stashed flash message (or null).
 * One-shot: reading it removes it, so a later refresh won't show it again.
 * @return string|null
 */
function flash_get() {
    $m = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash'], $_SESSION['flash_ctx']);
    return $m;
}

/**
 * The kind of the last flash — call AFTER flash_get(), which clears the text.
 *
 * Deliberately a separate reader rather than making flash_get() return an
 * array: every existing caller passes its result straight to a template as a
 * string, and changing that shape would break all of them silently (a template
 * printing "Array"). This way the kind is opt-in per template.
 *
 * @return string  'ok' | 'error' | 'warn'
 */
function flash_kind() {
    $k = $_SESSION['flash_kind'] ?? 'ok';
    unset($_SESSION['flash_kind']);
    return $k;
}

/**
 * The visitor's IP, best-effort (for the audit log).
 * Not used for security decisions — just so log entries note where an action
 * came from. Empty string if the server didn't provide it (e.g. CLI tests).
 * @return string
 */
function client_ip() {
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

/**
 * True if $s is a real calendar date in YYYY-MM-DD form.
 * The round-trip compare (parse then re-format and check equality) rejects
 * impossible dates like 2026-02-31 that a loose regex would let through.
 * @return bool
 */
function is_valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', (string)$s);
    return $d && $d->format('Y-m-d') === $s;
}

/**
 * True if $s is a time in HH:MM (24h) form.
 * Anchored regex: hours 00–23, minutes 00–59. Used to sanitise game start times.
 * @return bool
 */
function is_valid_time($s) {
    return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$s);
}

/**
 * True if $s looks like a plausible email address (the X@Y.Z shape).
 * filter_var does the heavy lifting; the extra regex pins down "the domain
 * must contain a dot" explicitly, so the contract doesn't silently depend on
 * a PHP version's idea of dotless domains. Deliberately NOT stricter than
 * this — the goal is to catch "ksjhdfgkshdfk", not to out-lawyer RFC 5322.
 * Callers only check NON-EMPTY values: whether an empty email is acceptable
 * stays a separate decision (the 'require_email' option).
 * @param string $email
 * @return bool
 */
function email_valid($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        && preg_match('/@[^@]+\.[^@]+$/', $email) === 1;
}

/* ---- Free-text input sanity ---------------------------------------------- *
 * Two cheap guards applied to user-supplied names and comments. Neither is a
 * security measure — injection is already impossible because every query binds
 * its parameters (inc/db.php) — they're CONTENT-QUALITY checks that keep junk
 * out of the listings.
 * --------------------------------------------------------------------------- */

/** Longest accepted single-line name (game, table, event, library entry). */
const TEXT_NAME_MAX = 200;
/**
 * Longest accepted name for a PERSON — someone signing up, an account's display
 * name, a comment or chat author.
 *
 * Separate from, and far shorter than, TEXT_NAME_MAX because the two are used
 * differently. A game called "Terraforming Mars: Ares Expedition" needs room; a
 * person's name in a seat list has to fit on one line beside a rules answer and
 * a couple of buttons, and at 200 characters one entry could push a card's
 * layout apart for everybody looking at it.
 *
 * Only checked when a name is ENTERED. Anything already stored is left alone —
 * lowering a limit should not make an existing member's account unusable.
 */
const TEXT_PERSON_MAX = 25;
/** Longest accepted free-text block (comments, messages). */
const TEXT_BODY_MAX = 2000;

/**
 * Does this text contain any actual content — at least one letter or digit?
 *
 * Rejects entries that are nothing but punctuation or symbols ("'", ".", "---",
 * "???") while accepting everything genuine. Deliberately Unicode-aware (\p{L}
 * with the /u flag) so Polish diacritics and any other alphabet count as
 * letters, and digits pass so numeric titles like "1830" or "7 Wonders" work.
 *
 * NOTE this only asks whether SOME content exists — an apostrophe INSIDE a word
 * is perfectly fine, which matters for real titles and names like "Tzolk'in",
 * "King's Dilemma" or "O'Brien".
 *
 * @param string $s  Already-trimmed text.
 * @return bool
 */
function text_has_content($s) {
    return preg_match('/[\p{L}\p{N}]/u', (string)$s) === 1;
}

/**
 * Is this text longer than $max characters? Counts CHARACTERS, not bytes, so a
 * name with Polish diacritics isn't penalised for its encoding.
 *
 * @param string $s
 * @param int    $max  Usually TEXT_NAME_MAX or TEXT_BODY_MAX.
 * @return bool
 */
function text_too_long($s, $max) {
    return mb_strlen((string)$s, 'UTF-8') > $max;
}

/**
 * Absolute base URL of this installation, with a trailing slash, or '' if it
 * can't be determined.
 *
 * Prefers the admin-configured 'site_url' because that's the only thing that
 * works from CRON — a deadline sweep run by the scheduler has no HTTP_HOST to
 * infer from. Falls back to reconstructing it from the current request, which
 * covers every web-triggered email without any configuration.
 *
 * @return string  e.g. 'https://example.org/zapisy/' or ''.
 */
function site_base_url() {
    $configured = trim((string)opt('site_url'));
    if ($configured !== '') return rtrim($configured, '/') . '/';

    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host === '') return '';                    // CLI/cron and nothing configured
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $dir    = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return $scheme . '://' . $host . $dir . '/';
}

/* ---- Guest identity prefill ---------------------------------------------- *
 * Guests have no account, so every signup / vote form asks for their name and
 * email again. We remember the last values they typed in a plain cookie and
 * prefill the fields, which is the difference between voting for four games
 * being four retypes and four clicks.
 *
 * Deliberately NOT a login: it's a convenience prefill only, never used to
 * authorise anything, so a forged cookie gains nothing an attacker couldn't
 * type by hand anyway. Not HttpOnly for the same reason (no secret in it), and
 * the values are length-capped before use.
 * --------------------------------------------------------------------------- */

/**
 * The short note under a name or email field a visitor fills in, saying what
 * becomes of it: the NAME is shown publicly (so better not a full name), the
 * EMAIL is stored but never shown. Admin option privacy_field_notes (on by
 * default). Returns ready HTML, or '' when the option is off.
 *
 * Not used on the message form: there the name and address go to the one
 * recipient by email and are neither published nor kept — the note would be
 * wrong.
 *
 * @param string $kind  'name' | 'email'
 * @return string
 */
function privacy_note($kind) {
    if (!opt_bool('privacy_field_notes')) return '';
    $email = $kind === 'email';
    // The admin's own wording in the visitor's language (Options → Custom
    // texts), else the built-in one in that language. Not opt_msg(): it would
    // fall back to the DEFAULT language's custom text, and a Polish note is a
    // worse answer for an English reader than the English default.
    $lang = function_exists('lang_current') ? lang_current() : '';
    $text = $lang !== '' ? trim((string)opt(custom_msg_option($email ? 'msg_email_privacy' : 'msg_name_privacy', $lang), '')) : '';
    if ($text === '') $text = t($email ? 'privacy_note_email' : 'privacy_note_name');
    return '<p class="field-note privacy-note privacy-note-' . ($email ? 'email' : 'name') . '">' . e($text) . '</p>';
}

/** Cookie name holding the guest's last-used name/email pair (JSON). */
const GUEST_ID_COOKIE = 'guest_id';

/* ---------------------------------------------------------------------------
 * "The same visitor" without an account or an email
 *
 * A guest entry without an email has nothing to check a later visitor
 * against. Two admin settings may let its author back in anyway:
 *   noemail_edit_mode         — games, sign-ups, polls ('browser' / 'browser_ip')
 *   guest_cancel_vote_device  — poll votes          ('browser' / 'browser_ip')
 *
 * BROWSER: the first time a guest adds anything, their browser gets a random
 * id in an HttpOnly cookie; the entry stores only sha256 of it (guest_device).
 * Unlike the name/email cookie above this IS a secret — it never appears on
 * any page, so nobody else can present it — and the database holding only
 * its hash means a leaked copy cannot be turned back into a cookie.
 *
 * NETWORK: the entry also stores an HMAC of the visitor's IP (guest_ip), keyed
 * with the install's secret, so a phone on the same home wifi as the computer
 * that made the entry counts too. Only stored while a setting actually uses
 * it — no reason to keep anyone's network otherwise. Weaker by nature: every
 * device behind one router shares it, a club's own wifi included.
 *
 * Logged-in visitors get neither: their entries are theirs by account.
 * --------------------------------------------------------------------------- */

/** Cookie name holding this browser's random id (HttpOnly; see above). */
const GUEST_DEVICE_COOKIE = 'guest_device';

/**
 * This browser's random id, or '' when it has none. With $create, one is made
 * (and sent) when missing.
 * @return string
 */
function guest_device_id($create = false) {
    $id = (string)($_COOKIE[GUEST_DEVICE_COOKIE] ?? '');
    if (preg_match('/^[a-f0-9]{32,64}$/', $id)) return $id;
    if (!$create) return '';
    $id = bin2hex(random_bytes(20));
    $_COOKIE[GUEST_DEVICE_COOKIE] = $id;       // visible to the rest of this request
    @setcookie(GUEST_DEVICE_COOKIE, $id, [
        'expires'  => time() + 400 * 86400,    // browsers cap cookies at ~400 days
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']),
    ]);
    return $id;
}

/** sha256 of this browser's id, or null when it has none. */
function guest_device_hash() {
    $id = guest_device_id();
    return $id === '' ? null : hash('sha256', $id);
}

/** Keyed hash of the visitor's IP address, or null when unknown. */
function guest_ip_hash() {
    $ip = client_ip();
    if ($ip === '') return null;
    $key = defined('APP_SECRET') ? APP_SECRET : 'zapisynagry';
    return hash_hmac('sha256', $ip, $key);
}

/** Does any admin setting recognise guests by their network? */
function guest_ip_in_use() {
    return opt('noemail_edit_mode') === 'browser_ip' || opt('guest_cancel_vote_device') === 'browser_ip';
}

/**
 * Once no setting recognises guests by network any more, the stored network
 * hashes serve nothing: forget them. Called after settings are saved or
 * imported. Switching it back on later starts from new entries only.
 * @return void
 */
function guest_ip_forget_if_unused() {
    if (guest_ip_in_use()) return;
    foreach (['games', 'players', 'polls', 'poll_votes'] as $t) {
        db_run('UPDATE ' . $t . ' SET guest_ip = NULL WHERE guest_ip IS NOT NULL');
    }
}

/**
 * The two columns to write on a new guest entry:
 * ['guest_device' => ..., 'guest_ip' => ...], both null for logged-in users.
 * Makes the browser id if this is the visitor's first entry.
 * @return array
 */
function guest_stamp() {
    if (is_logged_in()) return ['guest_device' => null, 'guest_ip' => null];
    guest_device_id(true);
    return [
        'guest_device' => guest_device_hash(),
        'guest_ip'     => guest_ip_in_use() ? guest_ip_hash() : null,
    ];
}

/**
 * Stamp a just-inserted guest entry with guest_stamp(). No-op for logged-in
 * visitors. $table is one of the four tables that carry the columns.
 * @return void
 */
function guest_stamp_row($table, $id) {
    if (!in_array($table, ['games', 'players', 'polls', 'poll_votes'], true) || (int)$id <= 0) return;
    $s = guest_stamp();
    if ($s['guest_device'] === null && $s['guest_ip'] === null) return;
    db_run('UPDATE ' . $table . ' SET guest_device = ?, guest_ip = ? WHERE id = ?',
           [$s['guest_device'], $s['guest_ip'], (int)$id]);
}

/**
 * Was this entry made by the current visitor — from this browser, or (with
 * $allowIp) from this network? Never true for a row without a stamp.
 * @param array $row      Any row with guest_device / guest_ip columns.
 * @param bool  $allowIp
 * @return bool
 */
function guest_stamp_matches($row, $allowIp = false) {
    if (!is_array($row)) return false;
    $dev = guest_device_hash();
    if ($dev !== null && !empty($row['guest_device']) && hash_equals((string)$row['guest_device'], $dev)) return true;
    if ($allowIp) {
        $ip = guest_ip_hash();
        if ($ip !== null && !empty($row['guest_ip']) && hash_equals((string)$row['guest_ip'], $ip)) return true;
    }
    return false;
}

/**
 * Remember a guest's name/email for next time. No-op for logged-in users (they
 * already have an identity) and when there's nothing worth storing.
 *
 * @param string $name
 * @param string $email
 * @return void
 */
function guest_identity_remember($name, $email) {
    if (is_logged_in()) return;
    $name  = trim((string)$name);
    $email = trim((string)$email);
    if ($name === '' && $email === '') return;
    $payload = json_encode([
        'n' => mb_substr($name,  0, TEXT_NAME_MAX, 'UTF-8'),
        'e' => mb_substr($email, 0, TEXT_NAME_MAX, 'UTF-8'),
    ], JSON_UNESCAPED_UNICODE);
    // 90 days: long enough to span a season of events, short enough to expire.
    @setcookie(GUEST_ID_COOKIE, $payload, [
        'expires'  => time() + 90 * 86400,
        'path'     => '/',
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']),
    ]);
}

/**
 * The remembered guest name/email, as ['name' => ..., 'email' => ...]. Both are
 * '' when nothing is stored, the cookie is corrupt, or a user is logged in.
 *
 * @return array{name:string,email:string}
 */
function guest_identity() {
    $blank = ['name' => '', 'email' => ''];
    if (is_logged_in()) return $blank;
    $raw = $_COOKIE[GUEST_ID_COOKIE] ?? '';
    if ($raw === '' || strlen($raw) > 1000) return $blank;   // absurd -> ignore
    $data = json_decode($raw, true);
    if (!is_array($data)) return $blank;                     // corrupt/forged -> ignore
    return [
        'name'  => mb_substr(trim((string)($data['n'] ?? '')), 0, TEXT_NAME_MAX, 'UTF-8'),
        'email' => mb_substr(trim((string)($data['e'] ?? '')), 0, TEXT_NAME_MAX, 'UTF-8'),
    ];
}

/* ---- Email requirement modes --------------------------------------------- *
 * The 'require_email' option is a three-way integer code:
 *   0 = emails never required (fields stay optional everywhere)
 *   1 = emails always required (adding games and signing up)
 *   2 = per-game: the proposer decides via a checkbox when creating a game or
 *       poll; when they tick it, signups for THAT game/poll need an email —
 *       and so does the proposer themself (they're demanding it of others).
 * The per-row flag lives in games.require_email / polls.require_email and is
 * only honoured in mode 2 (so flipping the option off also disables old flags).
 * --------------------------------------------------------------------------- */

/**
 * The configured email requirement mode as an int code (see map above).
 * @return int  0, 1 or 2.
 */
function email_require_mode() {
    return opt_int('require_email');
}

/**
 * Does signing up for THIS game need an email? True in global mode 1, or in
 * per-game mode 2 when the game's own flag is set.
 * @param array $game  A games row (needs the require_email column).
 * @return bool
 */
function email_required_for_game($game) {
    $mode = email_require_mode();
    return $mode === 1 || ($mode === 2 && (int)($game['require_email'] ?? 0) === 1);
}

/**
 * Does voting in THIS poll need an email? Same rule as games, read from the
 * polls row (the flag also carries into the game the poll resolves to).
 * @param array $poll  A polls row (needs the require_email column).
 * @return bool
 */
function email_required_for_poll($poll) {
    $mode = email_require_mode();
    return $mode === 1 || ($mode === 2 && (int)($poll['require_email'] ?? 0) === 1);
}

/**
 * The current (non-archived) event row, or null if none exists yet.
 *
 * There is at most one current event; if several somehow exist we take the
 * newest (highest id). Cached per request because many code paths ask for it.
 *
 * NOTE: this is the *live* event. The read-only archive view in index.php looks
 * up a specific event by its access token instead and does not use this.
 *
 * @return array|null  The event row, or null before the first event is created.
 */
/** The home-page block orders an admin can choose between. */
function home_layouts() {
    return ['tables_timeline_mail', 'timeline_tables_mail',
            'timeline_mail_tables', 'tables_mail_timeline'];
}

/**
 * The three home-page blocks in their configured order.
 *
 * The two older values are still understood, so a site keeps its arrangement
 * until an admin picks one of the new ones: back when the signup box was glued
 * to the timeline there were only two possible orders, and those are two of
 * these four.
 *
 * @return string[]  Some order of 'content', 'timeline', 'mail'.
 */
function home_layout_order() {
    return home_layout_order_of(opt('home_layout'));
}

/**
 * The order a NAMED layout produces. Split out so the admin form can ask about
 * a value other than the stored one.
 *
 * @param string $layout
 * @return string[]
 */
function home_layout_order_of($layout) {
    switch ($layout) {
        case 'timeline_tables_mail': return ['timeline', 'content', 'mail'];
        case 'tables_mail_timeline': return ['content', 'mail', 'timeline'];
        case 'timeline_mail_tables':
        case 'timeline_first':        // legacy: timeline + box, then tables
            return ['timeline', 'mail', 'content'];
        default:                      // and 'tables_first'
            return ['content', 'timeline', 'mail'];
    }
}

/**
 * What the header's left slot shows.
 *
 * Replaces the older show_venue_name on/off toggle, which could not express
 * "logo AND name". An empty stored value falls back to that toggle, so an
 * existing site keeps whatever it had until an admin saves the form — without
 * this a site that had the name hidden would have it reappear on update.
 *
 * @return string 'auto'|'both'|'none'
 */
function header_brand_mode() {
    $mode = trim((string)opt('header_brand'));
    if (in_array($mode, ['auto', 'both', 'none'], true)) return $mode;
    return opt_bool('show_venue_name') ? 'auto' : 'none';
}

/* ---------------------------------------------------------------------------
 *  Data-protection consent (GDPR / RODO)
 *
 *  One admin-written sentence, shown beside every form where a GUEST hands over
 *  personal data. Registered users are never asked: they agreed when they made
 *  the account.
 *
 *  Empty wording means the whole thing is off — no checkbox anywhere, and
 *  nothing is required. A club that does not need it sees no change.
 * ------------------------------------------------------------------------- */

/** How long a remembered consent stays valid. */
const CONSENT_COOKIE = 'gdpr_ok';
const CONSENT_DAYS   = 365;

/**
 * Render admin-written text with a SMALL allowlist of HTML.
 *
 * ESCAPE FIRST, THEN SELECTIVELY RESTORE. The opposite order — accepting HTML
 * and trying to strip the dangerous parts — is the approach that keeps being
 * found wanting, because the set of dangerous parts is open-ended (attributes,
 * entities, malformed tags, javascript: URLs). Here nothing survives that was
 * not explicitly put back, so anything unanticipated arrives on the page as
 * visible text rather than as markup.
 *
 * Allowed: <b> <strong> <i> <em> <u>, <br>, and <a href="..."> with an
 * http/https/mailto target. Everything else, including any attribute on the
 * simple tags, is shown literally.
 *
 * WHY IT IS RESTRICTED AT ALL, given only an admin can write it: an admin
 * already has more dangerous tools (custom CSS, the updater). The reason is
 * blast radius rather than trust — this text renders on public pages for
 * visitors who are not signed in, so a mistake pasted from a word processor
 * should degrade into odd-looking text, not a broken page.
 *
 * Newlines become <br>, so a notice can be laid out in the textarea as typed.
 *
 * @param string $raw
 * @return string  Safe to echo unescaped.
 */
function rich_text_html($raw) {
    $out = e((string)$raw);

    // The simple tags, opening and closing, with no attributes permitted.
    $out = preg_replace('~&lt;(/?)(b|strong|i|em|u)&gt;~i', '<$1$2>', $out);
    $out = preg_replace('~&lt;br\s*/?&gt;~i', '<br>', $out);

    /* Links. The href is decoded and re-checked here rather than trusted: a
     * javascript: or data: target is dropped entirely, which leaves the link
     * text on the page without the link. */
    $out = preg_replace_callback(
        '~&lt;a\s+href=(?:&quot;|&#039;)([^&<>"\']*)(?:&quot;|&#039;)\s*&gt;~i',
        function ($m) {
            $url = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            if (!preg_match('~^(?:https?://|mailto:)~i', $url)) return '';
            // noopener/noreferrer because these open in a new tab and the
            // target is written by hand.
            return '<a href="' . e($url) . '" target="_blank" rel="noopener noreferrer">';
        },
        $out
    );
    $out = preg_replace('~&lt;/a&gt;~i', '</a>', $out);

    /* Drop closing tags with nothing to close. They arise whenever an opening
     * tag was REJECTED but its partner was fine — a javascript: link, or a tag
     * carrying an attribute — and would otherwise leave a stray </a> in the
     * page. Browsers ignore those, but emitting balanced markup costs one pass
     * and avoids a puzzle for anyone reading the source later. */
    foreach (['a', 'b', 'strong', 'i', 'em', 'u'] as $tag) {
        $open  = preg_match_all('~<' . $tag . '(?:\s[^>]*)?>~i', $out);
        $close = preg_match_all('~</' . $tag . '>~i', $out);
        for ($i = 0; $i < $close - $open; $i++) {
            // Remove from the END, so the ones that do pair up keep their partner.
            $at = strripos($out, '</' . $tag . '>');
            if ($at === false) break;
            $out = substr($out, 0, $at) . substr($out, $at + strlen('</' . $tag . '>'));
        }
    }

    return nl2br($out, false);
}

/**
 * A colour slot for a table, 1..5, cycling with the table number — for themes
 * that give each table its own colour (tableau, schematic). As a class,
 * "table-chan-N"; '' when the table number is not known. Themes that do not
 * use it simply ignore the class.
 *
 * @param int|null $tableNo  The table's number (not its id).
 * @return string
 */
function table_chan_class($tableNo) {
    $n = (int)$tableNo;
    return $n > 0 ? 'table-chan-' . ((($n - 1) % 5) + 1) : '';
}

/**
 * A player's (or poll voter's) name, wrapped in a span whose classes say what
 * kind of entry it is — a hook for a club's custom CSS. Nothing in the shipped
 * themes styles these.
 *
 *   player-name        always
 *   player-registered  signed up from an account (while logged in)
 *   player-moderator   ...and that account is a moderator
 *   player-admin       ...and that account is an admin
 *
 * The role is the ACCOUNT'S, joined in by the query that loads the rows
 * (account_is_admin / account_is_moderator); a guest entry gets player-name
 * only. Admin wins over moderator, as everywhere else.
 *
 * @param array $p  A players / poll_votes row.
 * @return string  HTML (the name escaped).
 */
function player_name_html($p) {
    $cls = 'player-name';
    if (!empty($p['user_id'])) {
        $cls .= ' player-registered';
        if ((int)($p['account_is_admin'] ?? 0) === 1) {
            $cls .= ' player-admin';
        } elseif ((int)($p['account_is_moderator'] ?? 0) === 1) {
            $cls .= ' player-moderator';
        }
    }
    return '<span class="' . $cls . '">' . e((string)($p['name'] ?? '')) . '</span>';
}

/**
 * The voters on a poll option as comma-separated names, each through
 * player_name_html().
 * @param array $c  A candidate with 'voter_rows'.
 * @return string  HTML.
 */
function poll_voters_html($c) {
    return implode(', ', array_map('player_name_html', $c['voter_rows'] ?? []));
}

/**
 * Tooltip for the "message this player" envelope. For an ADMIN, and only with
 * 'admin_show_player_emails' on, it also names the address — a quick way to
 * spot a made-up one. Everyone else gets the plain wording; an address is
 * never put into a page anybody but an admin can see.
 *
 * @param array $p  A players row.
 * @return string  Plain text (escape it when printing).
 */
function player_msg_title($p) {
    $title = t('msgbtn_player');
    $email = trim((string)($p['email'] ?? ''));
    if ($email !== '' && opt_bool('admin_show_player_emails') && is_admin()) {
        $title .= ' (' . $email . ')';
    }
    return $title;
}

/**
 * The small pen that opens edit_player.php for one sign-up, or '' when there is
 * none to show: the feature is off ('allow_player_edit'), or this visitor may
 * not change that sign-up. The permission is the SAME as resigning —
 * verify_can_show_buttons() — so the pen appears exactly where the remove
 * button does. edit_player.php checks it all again; this only hides.
 *
 * @param array $p  A players row.
 * @return string  HTML.
 */
function player_edit_html($p) {
    if (!opt_bool('allow_player_edit')) return '';
    if (!function_exists('verify_can_show_buttons')
        || !verify_can_show_buttons($p['user_id'] ?? null, $p['email'] ?? null, $p)) return '';
    $label = e(t('editplayer_btn'));
    return '<a class="player-edit" href="edit_player.php?player=' . (int)$p['id'] . '" title="' . $label
         . '" aria-label="' . $label . '" rel="nofollow">&#9998;</a>';
}

/**
 * Who signed this player up, or '' when they signed themselves up.
 *
 * ONE function because TWELVE themes fork game_card.php and every one of them
 * renders this. Pasting the logic into each is how the copies drift — the
 * decision lives here and the cards just print the result.
 *
 * Two ways a player can have been entered by somebody else:
 *
 *   1. signed_up_by is set — the second name box was used. Works for GUESTS,
 *      which is the common case and why it is stored rather than derived.
 *   2. the row is bound to an account whose name DIFFERS from the player name —
 *      the older path, still true of rows written before that box existed.
 *
 * The stored value wins: it is what someone actually typed, where the account
 * name is only an inference.
 *
 * @param array $p  A players row (with account_name joined in).
 * @return string
 */
function player_signed_up_by($p) {
    if (!empty($p['signed_up_by'])) return (string)$p['signed_up_by'];
    if (!empty($p['user_id']) && !empty($p['account_name'])
        && mb_strtolower(trim((string)$p['name'])) !== mb_strtolower(trim((string)$p['account_name']))) {
        return (string)$p['account_name'];
    }
    return '';
}

/**
 * The front-page URL to return to after an action, on the RIGHT event.
 *
 * WHY THIS EXISTS: every redirect after adding a game, creating a table,
 * voting and so on used to build 'index.php?day=N' by hand. index.php then
 * resolved the event with current_event() — the EARLIEST open one — so with
 * public archives on and more than one event live, somebody working in the
 * second event was thrown back to day N of the first. The day survived the
 * round trip; the event did not.
 *
 * The event id is appended only when it is needed:
 *   - public archives off  -> at most one event is live, so there is nothing
 *     to disambiguate and the plain URL is right.
 *   - it IS the current event -> index.php would land there anyway, and a
 *     bare ?day= keeps the common case's links clean and shareable.
 *   - otherwise -> named explicitly, because nothing else would find it.
 *
 * @param int    $day      1-based day index.
 * @param int    $eventId  The event the action happened on. 0 = don't care.
 * @param string $anchor   Optional '#fragment', including the hash.
 * @return string
 */
function front_url($day, $eventId = 0, $anchor = '') {
    $url = 'index.php?day=' . (int)$day;

    $eventId = (int)$eventId;
    if ($eventId > 0 && event_id_in_urls()) {
        $current = current_event();
        if ((int)($current['id'] ?? 0) !== $eventId) {
            $url .= '&event=' . $eventId;
        }
    }
    return $url . $anchor;
}

/**
 * Is the BoardGameGeek integration usable at all?
 *
 * The endpoint this app talks to needs a bearer code, so with none configured
 * every lookup returns nothing — which used to look identical to "that game
 * does not exist". Everything that OFFERS a BGG route asks this first, so a
 * site without a code shows no BGG buttons at all rather than buttons that
 * quietly fail.
 *
 * Lives in helpers.php, not bgg.php: it reads one option and is asked on
 * ordinary page renders, so requiring the BGG client for it would load that
 * client on every request.
 *
 * @return bool
 */
function bgg_configured() {
    return trim((string)opt('bgg_api_code')) !== '';
}

/**
 * May one person sign another up, with a second name box on the form?
 *
 * A parent entering a child, most often. Off by default: an extra field on the
 * commonest form on the site is not something to inflict on clubs that do not
 * need it.
 *
 * A second switch narrows it to signed-in members — for clubs happy to let
 * their own people book a seat for a child, but not to have passers-by adding
 * arbitrary names to a table.
 *
 * ONE function, asked by both the form and the POST handler, so a field that is
 * not offered cannot be used by posting it anyway.
 *
 * @return bool
 */
function signup_proxy_enabled() {
    if (!opt_bool('signup_proxy_name')) return false;
    if (opt_bool('signup_proxy_members') && !is_logged_in()) return false;
    return true;
}

/**
 * The configured consent wording, or '' when the feature is off.
 * @return string
 */
function consent_text() {
    return trim((string)opt('mailing_gdpr_text'));
}

/**
 * Must this visitor tick a consent box on this request?
 *
 * @return bool
 */
function consent_needed() {
    return consent_text() !== '' && !is_logged_in();
}

/**
 * A short fingerprint of the CURRENT wording.
 *
 * The remembered consent is tied to it, so rewording the notice asks everyone
 * again rather than silently carrying an old agreement over to new terms —
 * consent is to specific wording, not to the idea of consenting.
 *
 * @return string
 */
function consent_fingerprint() {
    return substr(hash('sha256', consent_text()), 0, 16);
}

/**
 * Has this visitor already agreed to THIS wording before?
 * @return bool
 */
function consent_remembered() {
    return isset($_COOKIE[CONSENT_COOKIE])
        && hash_equals(consent_fingerprint(), (string)$_COOKIE[CONSENT_COOKIE]);
}

/**
 * Remember the agreement, so the next form starts ticked.
 *
 * Called only after a form that ASKED has been accepted, so the cookie can
 * never claim an agreement that was not actually given.
 *
 * @return void
 */
function consent_remember() {
    if (consent_text() === '') return;
    $params = [
        'expires'  => time() + CONSENT_DAYS * 86400,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']),
        'httponly' => false,   // no secret in it; readable is harmless
        'samesite' => 'Lax',
    ];
    if (!headers_sent()) setcookie(CONSENT_COOKIE, consent_fingerprint(), $params);
}

/**
 * Was consent given on this submission?
 *
 * True when the feature is off or the visitor is signed in, so callers can ask
 * unconditionally.
 *
 * @return bool
 */
function consent_ok() {
    if (!consent_needed()) return true;
    return !empty($_POST['gdpr_consent']);
}

/**
 * The checkbox itself, or '' when nothing should be asked.
 *
 * Pre-ticked for someone who already agreed to this same wording — the point
 * is not to make a regular visitor re-read it at every form.
 *
 * @return string  HTML.
 */
function consent_field() {
    if (!consent_needed()) return '';
    // Pre-ticking is the admin's call. Note that consent is still REMEMBERED
    // when this is off — only the tick is withheld — so turning it back on
    // works immediately for anyone who has already agreed.
    $checked = (opt_bool('gdpr_prefill') && consent_remembered()) ? ' checked' : '';
    return '<div class="field field-check gdpr-consent">'
         . '<label><input type="checkbox" name="gdpr_consent" value="1"' . $checked . ' required> '
         // rich_text_html(), not e(): the wording may carry bold and a link to
         // the club's privacy policy, which is the one place a visitor would
         // reasonably expect one. It escapes everything else.
         . '<span>' . rich_text_html(consent_text()) . '</span></label></div>';
}

/**
 * The admin-written footer pages, in menu order.
 *
 * Cached per request: the footer renders on every page, and this would
 * otherwise be a query on each one.
 *
 * @return array
 */
function custom_pages() {
    static $cache = null;
    if ($cache === null) {
        // Hidden pages are kept, not listed (custom_pages.is_hidden).
        $cache = db_all('SELECT id, title FROM custom_pages WHERE is_hidden = 0 ORDER BY sort_order, id');
    }
    return $cache;
}

/**
 * One page by id, or null. Hidden ones too: page.php decides who sees them.
 * @return array|null
 */
function custom_page($id) {
    return db_one('SELECT * FROM custom_pages WHERE id = ?', [(int)$id]);
}

/* ---------------------------------------------------------------------------
 * Ready-made pages: the privacy policy (GDPR / RODO) and the meetup rules
 *
 * PRIVACY: a club running this site collects names, emails and IP addresses,
 * so it needs to say what it keeps and why. Writing that from scratch is
 * exactly the job nobody gets round to, so every install starts with a page
 * describing what THIS software stores — the club fills in who it is, removes
 * what it does not use, or deletes the page.
 *
 * RULES: a short, light-hearted house-rules page (cancel early, mind other
 * people's games, no cheating, be decent) — ready to show as it is.
 *
 * Both are created ONCE per install (custom_pages_seed_templates()), HIDDEN —
 * the admin reads them, adjusts and shows them — and never come back after
 * being deleted; Admin → Texts can add either again.
 *
 * The text lives in defaults/<kind>_<lang>.html (Trix-style markup, so it
 * survives being opened in the editor), its first line an HTML comment with
 * the title. In the privacy page {LOG_DELETED} / {LOG_KEPT} become phrases
 * stating the current log retention. Gaps for the club are marked
 * "[uzupełnij: …]" / "[fill in: …]", and Admin → Texts flags a page still
 * holding one.
 * --------------------------------------------------------------------------- */

/** The ready-made page kinds, each with its once-per-install option flag. */
function custom_page_template_kinds() {
    return ['privacy' => 'privacy_page_seeded', 'rules' => 'rules_page_seeded'];
}

/** The marker that opens every gap the club has to fill in, per language. */
function custom_page_placeholder_markers() {
    return ['[uzupełnij', '[fill in'];
}

/** Does this body still hold a "[fill in: …]" gap? */
function custom_page_has_placeholders($body) {
    foreach (custom_page_placeholder_markers() as $m) {
        if (mb_stripos((string)$body, $m) !== false) return true;
    }
    return false;
}

/**
 * A ready-made page's title and HTML in the site's default language (English
 * for any language without its own copy), or null for an unknown kind or a
 * missing file.
 * @param string      $kind  'privacy' | 'rules'
 * @param string|null $lang
 * @return array|null  ['title' => ..., 'body' => ...]
 */
function custom_page_template($kind, $lang = null) {
    if (!isset(custom_page_template_kinds()[$kind])) return null;
    $lang = $lang ?: (string)opt('default_language');
    $dir  = __DIR__ . '/../defaults/';
    $file = $dir . $kind . '_' . preg_replace('/[^a-z]/', '', $lang) . '.html';
    if (!is_file($file)) { $lang = 'en'; $file = $dir . $kind . '_en.html'; }
    if (!is_file($file)) return null;
    $html = (string)file_get_contents($file);
    // First line: the title, as an HTML comment, so the file stays plain HTML.
    $title = $kind;
    if (preg_match('/^<!--\s*title:\s*(.*?)\s*-->\s*/u', $html, $m)) {
        $title = $m[1];
        $html  = substr($html, strlen($m[0]));
    }
    if ($kind === 'privacy') {
        // Whole phrases, not just the number: with retention 0 (keep
        // everything) "deleted after N days" has no N that makes it a sentence.
        $days = (int)opt('log_retention_days');
        if ($lang === 'pl') {
            $deleted = $days > 0 ? 'są automatycznie usuwane po ' . $days . ' dniach' : 'są przechowywane bez ograniczenia czasu, dopóki nie usunie ich administrator';
            $kept    = $days > 0 ? $days . ' dni' : 'bez ograniczenia czasu';
        } else {
            $deleted = $days > 0 ? 'are deleted automatically after ' . $days . ' days' : 'are kept without a time limit until an admin deletes them';
            $kept    = $days > 0 ? $days . ' days' : 'no time limit';
        }
        $html = str_replace(['{LOG_DELETED}', '{LOG_KEPT}'], [$deleted, $kept], $html);
    }
    return ['title' => $title, 'body' => trim($html)];
}

/** The privacy template (kept for its callers). */
function custom_page_privacy_template($lang = null) {
    return custom_page_template('privacy', $lang);
}

/**
 * Add a ready-made page as a new page, at the end of the menu.
 * @param string $kind    'privacy' | 'rules'
 * @param bool   $hidden  Start it hidden.
 * @return int  The new page's id, 0 if the template is missing.
 */
function custom_page_add_template($kind, $hidden = true) {
    $tpl = custom_page_template($kind);
    if (!$tpl) return 0;
    $next = (int)db_val('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM custom_pages');
    db_run('INSERT INTO custom_pages (title, body, sort_order, is_hidden) VALUES (?,?,?,?)',
           [$tpl['title'], $tpl['body'], $next, $hidden ? 1 : 0]);
    return (int)db()->lastInsertId();
}

/** The privacy page (kept for its callers). */
function custom_page_add_privacy($hidden = true) {
    return custom_page_add_template('privacy', $hidden);
}

/**
 * Once per install, each ready-made page: create it, then never again — a
 * club that deletes it keeps it deleted. HIDDEN: the privacy page still holds
 * "[fill in: …]" gaps nobody but the club can fill, and the rules are the
 * club's to adopt; the Texts tab marks them "hidden" until the admin shows
 * them. Cheap on every front-page view: afterwards one cached option read
 * per kind.
 * @return void
 */
function custom_pages_seed_templates() {
    foreach (custom_page_template_kinds() as $kind => $flag) {
        if (opt($flag) !== '0') continue;   // '1', or an old database without the row
        /* CLAIM the job atomically. The options above were read at the start
         * of this request, so two front-page views arriving together (two
         * tabs, a crawler, a browser preloading the page while the address is
         * typed) would both still see '0' here — and both create the page:
         * that is how clubs got the privacy and rules pages twice. One UPDATE
         * that only matches while the value is still '0' succeeds for exactly
         * one request; every other one changes no row and moves on. Set first,
         * too: a failure below must not repeat on every view. */
        // Tests only (tests/test_privacypage.php): widen the race window so two
        // simultaneous views reliably overlap here. Never set in production.
        if (($ms = (int)getenv('ZNG_TEST_SEED_DELAY_MS')) > 0) usleep($ms * 1000);
        $claimed = db_run("UPDATE options SET value = '1' WHERE key = ? AND value = '0'", [$flag])->rowCount() === 1;
        $GLOBALS['OPTIONS'][$flag] = '1';
        if (!$claimed) continue;
        if (custom_page_add_template($kind, true)) log_action('page_add', $kind . ' template');
    }
}

/** Kept for its callers: seeds every ready-made page, privacy included. */
function custom_pages_seed_privacy() {
    custom_pages_seed_templates();
}

/**
 * Is the public archive feature switched on?
 *
 * Lives HERE rather than in inc/events.php because the header asks it on every
 * page to decide whether to show the Archive link — and events.php is only
 * loaded by the controllers that need event data, so login.php and register.php
 * would fatal on it. (They did, until this moved.)
 *
 * @return bool
 */
/**
 * The example addresses written into the admin guides.
 *
 * The guides are ordinary Markdown, readable on their own, so they use a
 * plausible-looking address rather than a placeholder like {{SITE_URL}} —
 * somebody reading the file outside the app should see a sentence, not a
 * template. The cost is that these two strings are load-bearing: change one in
 * a guide without changing it here and the substitution silently stops
 * happening. A test asserts the guides still contain them.
 */
const HELP_EXAMPLE_URLS = ['https://twojklub.pl', 'https://yourclub.com'];

/**
 * Swap the guides' example addresses for this club's real one.
 *
 * An admin reading "go to https://yourclub.com/admin" has to translate it into
 * their own address every time; showing the address they actually use removes
 * that step, and makes the guide something they can copy from directly.
 *
 * Only the BASE address is substituted — every other mention in the guides is
 * that base plus a path ("/admin"), so replacing the host fixes those too
 * without needing a rule per page.
 *
 * @param string $md       The guide's Markdown source.
 * @param string $siteUrl  The configured site address; '' to leave it alone.
 * @return string
 */
function help_localise_urls($md, $siteUrl) {
    $siteUrl = rtrim(trim((string)$siteUrl), '/');
    /* Nothing configured, or something that is not an address: leave the
     * examples in place. A guide that says "yourclub.com" is mildly annoying;
     * one that says "go to (nothing)/admin" is broken. */
    if ($siteUrl === '' || !filter_var($siteUrl, FILTER_VALIDATE_URL)) return $md;
    return str_replace(HELP_EXAMPLE_URLS, $siteUrl, $md);
}

/** The four ways a club can settle the question. */
function notify_modes() {
    return ['always', 'never', 'user_yes', 'user_no'];
}

/**
 * Who decides whether notifications are sent.
 *
 * 'always' / 'never' are the club deciding for everyone — the two states the
 * old on/off switch had. 'user_yes' / 'user_no' hand the choice to each person,
 * differing only in how the box starts out.
 *
 * @return string
 */
function notify_mode() {
    $m = trim((string)opt('notify_mode', 'always'));
    return in_array($m, notify_modes(), true) ? $m : 'always';
}

/**
 * Are notifications switched on at all? False only under 'never'.
 *
 * Kept as the name every trigger already guards with, so "the club has turned
 * email off" stays one question asked in one way.
 *
 * @return bool
 */
function notify_enabled() {
    return notify_mode() !== 'never';
}

/** Do people get a say, or has the club decided for them? */
function notify_user_choice() {
    $m = notify_mode();
    return $m === 'user_yes' || $m === 'user_no';
}

/** How the box starts out when they do get a say. */
function notify_default_on() {
    return notify_mode() !== 'user_no';
}

/**
 * The rules-knowledge answer from a submitted form, or null if none was given.
 *
 * NULL, NOT ZERO, for "no answer". Code 0 means "I know the rules", so treating
 * a missing field as 0 silently recorded the most optimistic answer for anybody
 * who skipped the question — and the person bringing the game then expected to
 * teach nobody. The two mistakes are not equal: someone wrongly marked "does not
 * know" costs a few minutes of explanation they did not need; someone wrongly
 * marked "knows" can leave a table unable to start. So there is no default at
 * all, and the forms refuse to go through until a choice is made.
 *
 * @param array $post
 * @return int|null  0, 1 or 2; null when absent or not one of those.
 */
function knows_from_post($post) {
    if (!isset($post['knows']) || $post['knows'] === '') return null;
    $k = (int)$post['knows'];
    return in_array($k, [0, 1, 2], true) ? $k : null;
}

/**
 * Is this the filename of an admin-uploaded predefined thumbnail?
 *
 * The picker offers a radio group, and a radio group is only a suggestion: the
 * value that arrives is whatever was posted. Everywhere a member may choose a
 * picture, the answer is checked against the predefined_thumbnails table rather
 * than trusted, so a hand-built POST cannot point a game's art at an arbitrary
 * path or an off-site URL.
 *
 * An empty string is "no picture" and is always allowed — that is the picker's
 * own first option.
 *
 * @param string $file  The submitted filename.
 * @return bool
 */
function thumbnail_is_predefined($file) {
    $file = trim((string)$file);
    if ($file === '') return true;                  // "none" is a valid choice
    return (int)db_val('SELECT COUNT(*) FROM predefined_thumbnails WHERE filename = ?', [$file]) > 0;
}

/**
 * The "does this player know the rules?" marker, as inline SVG.
 *
 * REPLACES A CHARACTER THAT DOES NOT EXIST ON MOST PHONES. This used to be
 * &#128366; (U+1F56E, an open book). Desktop browsers with a big font stack
 * find it; Android in particular has no glyph for it and draws the empty
 * "tofu" box instead, so the one thing on the card that tells you whether
 * somebody can teach the game rendered as a blank square.
 *
 * Inline SVG has no such problem: it is drawn, not looked up in a font. It
 * inherits the surrounding colour through currentColor, so the rules-*
 * classes keep tinting it green/amber/red exactly as before, on every theme.
 *
 * Returns MARKUP, already escaped where it needs to be — the caller echoes it
 * raw. $tone and $label come from rules_tone() and knows_rules_label().
 *
 * @param string $tone   'yes'|'some'|'no' — the CSS tone class.
 * @param string $label  Human-readable text for the tooltip.
 * @return string
 */
function rules_icon_html($tone, $label) {
    /* FILLED, not outlined. The first version of this was two rounded
     * rectangles drawn with a 2px stroke on a 24px grid — at the size it
     * actually renders (about 16px, inline with the text) that leaves barely
     * any interior, and it read as two bare boxes rather than a book. A filled
     * silhouette keeps its shape all the way down. */
    return '<span class="p-knows rules-' . e($tone) . '" title="' . e($label) . '">'
         . '<svg class="p-knows-icon" viewBox="0 0 24 24" aria-hidden="true" '
         . 'fill="currentColor">'
         // Left page: spine at the top centre, curving out and down, with the
         // bottom edge sagging the way an open book's pages do.
         . '<path d="M11.4 8.0 C 9.3 6.3, 6.6 5.5, 3.6 5.5 C 2.9 5.5, 2.4 6.0, 2.4 6.7 '
         . 'L 2.4 15.2 C 2.4 15.9, 2.9 16.4, 3.6 16.4 C 6.4 16.4, 9.0 17.2, 11.0 18.8 '
         . 'C 11.2 18.9, 11.4 18.8, 11.4 18.6 Z"></path>'
         // Right page: the same shape mirrored about x=12, leaving a gap down
         // the middle that stays visible as the spine even at 14px.
         . '<path d="M12.6 8.0 C 14.7 6.3, 17.4 5.5, 20.4 5.5 C 21.1 5.5, 21.6 6.0, 21.6 6.7 '
         . 'L 21.6 15.2 C 21.6 15.9, 21.1 16.4, 20.4 16.4 C 17.6 16.4, 15.0 17.2, 13.0 18.8 '
         . 'C 12.8 18.9, 12.6 18.8, 12.6 18.6 Z"></path>'
         . '</svg></span>';
}

/**
 * May VISITORS browse past (archived) events — the Archive list, the calendar,
 * an archived event opened by its link, past events in the calendar export?
 * (Admins always can.) Independent of multi_events_enabled() since the split:
 * a single-event club can show its past events, and a multi-event club can
 * keep them to itself.
 * @return bool
 */
function public_archives_enabled() {
    return opt_bool('public_archives');
}

/**
 * May several events be open at once? Event tabs on the front page, a new
 * event leaves the previous one open, finished ones are archived by hand or
 * by auto_archive_days. Off: one live event, and creating the next archives it.
 *
 * Until the admin first saves the options after the update the option is ''
 * and follows public_archives — the single switch that used to mean both —
 * so an updated site keeps working exactly as before.
 * @return bool
 */
function multi_events_enabled() {
    $v = (string)opt('multi_events', '');
    return $v === '' ? opt_bool('public_archives') : $v === '1';
}

/**
 * Do links name the event (?event=<id>)? Only needed when more than the one
 * live event can be shown: several open ones, a public archive, or an admin
 * looking at an archived event.
 * @return bool
 */
function event_id_in_urls() {
    return multi_events_enabled() || public_archives_enabled()
        || (function_exists('is_admin') && is_admin());
}

/**
 * Which public views of past events are offered: 'both' | 'archive' | 'calendar'.
 *
 * Anything unrecognised reads as 'both' — the behaviour from before the setting
 * existed. A garbled option should not silently remove a section of the site.
 *
 * Lives here rather than in events.php for the same reason as the function
 * above: the HEADER asks it on every page, including ones that never load
 * event data.
 *
 * @return string
 */
function archive_views_mode() {
    $m = (string)opt('archive_views', 'both');
    return in_array($m, ['both', 'archive', 'calendar'], true) ? $m : 'both';
}

/**
 * Is the LIST view of past events available?
 *
 * Needs the archives switched on at all: this setting chooses between the two
 * shapes, it does not turn the feature on.
 *
 * @return bool
 */
function archive_list_enabled() {
    return public_archives_enabled() && archive_views_mode() !== 'calendar';
}

/**
 * Is the CALENDAR view available?
 * @return bool
 */
function archive_calendar_enabled() {
    return public_archives_enabled() && archive_views_mode() !== 'archive';
}

function current_event() {
    // $cache starts at false ("not looked up yet"); null is a *valid* cached
    // result (no event), so we can't use null as the sentinel.
    static $cache = false;
    if ($cache !== false) return $cache;

    if (multi_events_enabled()) {
        /* Clubs using this feature publish months of dates at once, so "the
         * event that matters" is the SOONEST one still open, not the one added
         * most recently. Ordered by the event's first day, not by id — a club
         * entering three months of dates will not necessarily enter them in
         * order.
         *
         * Events with no days yet sort LAST: a draft with no dates should never
         * hijack the front page ahead of a real one.
         *
         * NOTE this is "earliest still open", which is only the same thing as
         * "next upcoming" while finished events actually get archived. A club
         * that never archives will keep seeing a past event here — which is
         * what 'auto_archive_days' is for. */
        $cache = db_one(
            "SELECT e.*,
                    (SELECT MIN(day_date) FROM event_days d WHERE d.event_id = e.id) AS date_from
               FROM events e
              WHERE e.is_archived = 0 AND e.is_deleted = 0
              ORDER BY date_from IS NULL, date_from ASC, e.id ASC
              LIMIT 1");
        return $cache;
    }

    // Feature off: unchanged. At most one event is live at a time here, because
    // creating one archives the previous.
    $cache = db_one('SELECT * FROM events WHERE is_archived = 0 AND is_deleted = 0 ORDER BY id DESC LIMIT 1');
    return $cache;
}

/**
 * Delete expired one-time verification codes.
 * @return void
 */
function verification_codes_prune() {
    // Expired one-time codes: useless, and each still holds the address it was
    // sent to. Unused ones were otherwise kept for good. (inc/verify.php writes
    // expires_at in UTC.) One small DELETE per front-page view.
    try {
        db_run('DELETE FROM verification_codes WHERE expires_at < ?', [gmdate('Y-m-d H:i:s')]);
    } catch (Throwable $e) { /* an old database mid-update: next time */ }
}

/**
 * Drop audit entries older than the configured retention period.
 *
 * Called from the same poor-man's-cron slot as the poll and archive sweeps, and
 * throttled to once a day: the DELETE is cheap but pointless to repeat on every
 * page view.
 *
 * Size is not the reason this exists — a log row is about 114 bytes, so even a
 * club running weekly for a decade would not notice. The reason is that the
 * rows carry names and IP addresses, and holding personal data indefinitely
 * with no purpose is the thing a retention period is meant to prevent.
 *
 * @return int  Rows removed on this run.
 */
function logs_prune() {
    $days = (int)opt('log_retention_days');
    if ($days <= 0) return 0;                     // 0 = keep everything

    // Once a day is plenty; the marker costs one option read.
    $today = gmdate('Y-m-d');
    if (opt('log_pruned_on') === $today) return 0;
    opt_set('log_pruned_on', $today);

    $cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);
    $n = (int)db_val('SELECT COUNT(*) FROM logs WHERE created_at < ?', [$cutoff]);
    if ($n > 0) db_run('DELETE FROM logs WHERE created_at < ?', [$cutoff]);
    return $n;
}

/**
 * Is this action about the SITE rather than about an event?
 *
 * Site-level: configuration, accounts, updates, uploads, the chat, the footer
 * pages, and anything to do with events THEMSELVES (creating, renaming,
 * deleting one) — which event that concerns is already named in the detail, and
 * filing "event deleted" inside that event's own log makes it unreachable the
 * moment the event is gone.
 *
 * Event-level is what happens INSIDE an event: games, players, polls, comments,
 * tables, messages, mailing signups.
 *
 * Listed explicitly rather than matched by prefix, so a new action has to be
 * classified deliberately. An unknown one falls through to the event log, which
 * is the safer default: it stays next to whatever it relates to instead of
 * disappearing into a site-wide list.
 *
 * @param string $action
 * @return bool
 */
function log_action_is_system($action) {
    static $system = [
        // Configuration and the site itself
        'options_save', 'options_export', 'options_import', 'db_backup',
        'force_ssl', 'system_update',
        // Accounts
        'login', 'logout', 'register',
        'user_create', 'user_block', 'user_unblock', 'user_promote', 'user_demote',
        'user_email', 'user_password',
        // Uploads and branding
        'thumb_upload', 'thumb_delete', 'icon_upload', 'icon_delete',
        'logo_upload', 'logo_delete',
        // Footer pages
        'page_add', 'page_edit', 'page_delete',
        // Moderating the chat is running the site, not running an event.
        'chat_delete', 'chat_purge',
        // Events as objects, rather than what happens inside them.
        'event_create', 'event_rename', 'event_archive', 'event_unarchive',
        'event_delete', 'event_restore', 'event_purge',
        'event_day_add', 'event_day_edit', 'event_day_delete',
    ];
    return in_array($action, $system, true);
}

/**
 * Should a game card show "reopen the poll"? The card checks permission (the
 * same rule as its edit/delete buttons); this checks the rest — see
 * poll_reopen_check(). Cheap for the common case: a game that did not come
 * from a poll stops at the first test, without loading anything.
 *
 * @param array $g  The card's game (with 'players' when the card has them).
 * @return bool
 */
function game_can_reopen_poll($g) {
    if (empty($g['poll_snapshot']) || !opt_bool('allow_poll_reopen')) return false;
    require_once __DIR__ . '/polls.php';
    return poll_reopen_check($g, isset($g['players']) && is_array($g['players']) ? count($g['players']) : null) !== null;
}

/**
 * Does $text contain a link or an email address? For the option that keeps
 * them out of comments by visitors who are not logged in (guest_comment_links,
 * off by default) — comment spam carries one or the other, usually both.
 *
 * Catches: addresses (a@b.pl), links with a scheme or www., and bare domains
 * ending in a common top-level domain ("sklep.pl", "example.com") — including
 * the half-hidden kind ("gmail . com", "kontakt [at] firma.pl" still leaves
 * "firma.pl"). Not clever on purpose: a real guest who is caught is told why,
 * and can still write the same thing once logged in.
 *
 * @param string $text
 * @return bool
 */
function text_has_link_or_email($text) {
    $t = (string)$text;
    if (preg_match('/[^\s@<>()]+@[^\s@<>()]+\.[a-z]{2,}/iu', $t)) return true;            // an address
    if (preg_match('#\b(?:https?://|ftp://|www\.)\S#i', $t)) return true;                    // a link
    /* A bare domain: name(.name).tld. The ending must be LOWERCASE — domains
     * are written that way, while a word after a full stop someone forgot the
     * space after is capitalised: "Super gra.Co myślicie?", "Fajnie.To jest"
     * end in .co / .to but are sentences. */
    $tlds = 'com|net|org|pl|eu|info|io|biz|ru|ua|de|uk|co|me|us|xyz|top|online|site|shop|store|app|link|click|live|pro|cc|tk|ly|gg|tv|to';
    if (preg_match('/\b[A-Za-z0-9][A-Za-z0-9-]*(?:\.[A-Za-z0-9-]+)*\.(?:' . $tlds . ')\b(?![.\w])/u', $t)) return true;
    /* Spaced out to dodge a filter ("gmail . com", "firma .pl"): only the
     * common endings, since " . to" or " . me" is ordinary text. */
    return (bool)preg_match('/\b[A-Za-z0-9][A-Za-z0-9-]*(?:\s\.\s?|\s?\.\s)(?:com|net|org|pl|eu|info|ru)\b/u', $t);
}

/**
 * The readable name of a log action, in the viewer's language: 'logact_<key>'
 * from the language file (or the admin's own wording for it). An action with
 * no entry — one added later, or a name no longer written but still in old
 * rows — shows its raw key rather than nothing.
 *
 * Translated when SHOWN, not when written: a guest browsing in English can be
 * the one whose page visit resolves a poll, and the admin reading the log in
 * Polish should not then see that row in English.
 *
 * @param string $action  logs.action
 * @return string
 */
function log_action_label($action) {
    $key = 'logact_' . $action;
    if (isset(lang_overrides()[$key]) || isset($GLOBALS['LANG'][$key])) return t($key);
    return (string)$action;
}

/**
 * The Details cell of a log row, in the viewer's language where the row was
 * written in a form that can be read back.
 *
 * poll_resolved rows are written by poll_resolve_candidate() as
 *   "reason=quota poll=#3 game=#12 votes=4/4 | <winning game's name>"
 * (reason: quota | deadline | manual) and shown as a sentence saying which game
 * won and why. Anything else — every other action, and poll_resolved rows from
 * before this format, which hold only the game's name — is shown as stored.
 *
 * @param array $row  logs row (action, detail).
 * @return string     Plain text; the template escapes it.
 */
function log_detail_text($row) {
    $detail = (string)($row['detail'] ?? '');
    if (($row['action'] ?? '') === 'poll_resolved'
        && preg_match('/^reason=(quota|deadline|manual) poll=#(\d+) game=#(\d+) votes=(\d+)\/(\d+) \| (.*)$/s', $detail, $m)) {
        return t('logs_poll_' . $m[1], $m[6], (int)$m[4], (int)$m[5])
             . ' (' . t('logs_poll_ids', (int)$m[2], (int)$m[3]) . ')';
    }
    return $detail;
}

/**
 * Write an audit-log entry.
 *
 * Most callers only pass action + detail; actor and event default to the
 * current user / current event so call sites stay short (e.g.
 * `log_action('signup', $name)`). Pass $actorName explicitly for guest actions
 * where there's no logged-in user but we still know a name.
 *
 * @param string      $action     Short machine code, e.g. 'signup', 'game_edit'.
 * @param string      $detail     Free-text context shown in the admin log.
 * @param string|null $actorName  Override the actor label (else current user).
 * @return void
 */
function log_action($action, $detail = '', $actorName = null) {
    $user  = current_user();     // null for guests
    // System actions are recorded globally (event_id NULL). Without this every
    // settings save and login was stapled to whichever event happened to be
    // current, so an event's log filled with noise about the site rather than
    // about the event.
    $event = log_action_is_system($action) ? null : current_event();
    db_run(
        'INSERT INTO logs (event_id, action, detail, actor_name, actor_user_id, ip)
         VALUES (?,?,?,?,?,?)',
        [
            $event ? $event['id'] : null,                       // scope to the event if we have one
            $action,
            $detail,
            $actorName ?? ($user['display_name'] ?? null),      // explicit name > logged-in name > null
            $user ? $user['id'] : null,                         // link to account when logged in
            client_ip(),
        ]
    );
}
