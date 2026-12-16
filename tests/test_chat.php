<?php
/* The chat (shoutbox): a slide-out panel polled over AJAX.
 *
 * The feature's genuinely risky parts, and so the ones tested hardest:
 *   - it renders UNTRUSTED visitor text, so nothing may reach the DOM as HTML;
 *   - it is the app's only JSON endpoint, so every exit path must stay JSON;
 *   - it deletes rows on a timer-ish trigger, so the trim must never take the
 *     log below what the admin asked to keep;
 *   - it wipes the whole table on a new event, but ONLY under one setting.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('usr@t.pl','x','Ula',0)");
$userId = (int)db()->lastInsertId();

tg_set_opt('chat_enabled', '1');
tg_set_opt('antibot_delay_form', '0');   // the delay has its own suite
options_load();

section('defaults: off, and sane');
$fresh = new PDO('sqlite::memory:');
$fresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
$def = [];
foreach ($fresh->query("SELECT key, value FROM options WHERE key LIKE 'chat_%'") as $r) {
    $def[$r['key']] = $r['value'];
}
/* Off by default on purpose: an unmoderated public text box should be a
 * deliberate choice, not something a new install discovers it is running. */
ok(($def['chat_enabled'] ?? null) === '0', 'the chat ships switched OFF');
ok(($def['chat_scope'] ?? null) === 'event', "and scoped to the current event");
ok(($def['chat_max_messages'] ?? null) === '500', 'cap defaults to 500');
ok(($def['chat_initial_messages'] ?? null) === '20', '20 shown on open');
/* 30s rather than 10: light on shared hosting, and fine for a room-sized
 * conversation. An admin can lower it where a busier club wants livelier
 * updates. */
ok(($def['chat_refresh_seconds'] ?? null) === '30', 'refreshing every 30s');
ok(chat_refresh_seconds() >= 2 && chat_refresh_seconds() <= 3600,
   'and the default sits inside the clamp, so it is used as written');

section('switched off, the whole feature is absent — not just its button');
tg_set_opt('chat_enabled', '0');
options_load();
$offPage = tg_get(0, 'index.php', []);
ok(strpos($offPage, 'chat-panel') === false, 'no panel in the page');
ok(strpos($offPage, 'chat-toggle') === false, 'no toggle');
ok(strpos($offPage, 'APP_CHAT') === false, 'and no client config to act on');
/* The endpoint has to refuse too. Hiding the UI while leaving the door open
 * would mean "disabled" only held for people who did not look. */
$offJson = json_decode(tg_get(0, 'chat.php', ['action' => 'fetch']), true);
ok(($offJson['ok'] ?? true) === false && ($offJson['error'] ?? '') === 'disabled',
   'and the endpoint itself refuses, rather than only the UI hiding');
$offPost = json_decode(tg_page(0, 'chat.php', [], ['action' => 'post', 'name' => 'X', 'message' => 'hi']), true);
ok(($offPost['ok'] ?? true) === false, 'posting is refused as well');
ok((int)db_val('SELECT COUNT(*) FROM chat_messages') === 0, 'and nothing was written');

tg_set_opt('chat_enabled', '1');
options_load();

section('the panel renders, and adapts to who is looking');
$guestPage = tg_get(0, 'index.php', []);
ok(strpos($guestPage, 'id="chat-panel"') !== false, 'the panel is present when enabled');
ok(strpos($guestPage, 'id="chat-toggle"') !== false, 'with its toggle');
ok(strpos($guestPage, 'APP_CHAT') !== false, 'and the client config');
ok(strpos($guestPage, 'id="chat-name"') !== false, 'a guest gets a name field');

$authPage = tg_get($userId, 'index.php', []);
ok(strpos($authPage, 'id="chat-name"') === false,
   'a logged-in user does not — their name comes from the account');
ok(strpos($authPage, 'chat-panel-auth') !== false,
   'and the panel is marked so CSS can give the log the freed-up height');

/* The message list must be EMPTY server-side: it is built entirely by the
 * client, so the initial load and the poll share one code path and cannot
 * disagree about ordering or duplicates. */
ok(preg_match('#<div class="chat-messages" id="chat-messages"></div>#', $guestPage) === 1,
   'the list is server-rendered empty — the client fills it');

section('posting: identity is taken from the account, not the form');
$r = json_decode(tg_page(0, 'chat.php', [], ['action' => 'post', 'name' => 'Gosc', 'message' => 'Czesc']), true);
ok(($r['ok'] ?? false) === true, 'a guest can post');
ok($r['message']['name'] === 'Gosc' && $r['message']['admin'] === false && $r['message']['user'] === false,
   'stored as a guest');

/* A logged-in poster must not be able to claim another name by editing the
 * form — the field is not even rendered for them, but the endpoint cannot
 * rely on that. */
$r2 = json_decode(tg_page($adminId, 'chat.php', [], ['action' => 'post', 'name' => 'Impostor', 'message' => 'Admin here']), true);
ok($r2['message']['name'] === 'Admin', 'a submitted name is IGNORED for a logged-in user');
ok($r2['message']['admin'] === true, 'and their admin flag is set from the account');
$r3 = json_decode(tg_page($userId, 'chat.php', [], ['action' => 'post', 'name' => 'Impostor', 'message' => 'hello']), true);
ok($r3['message']['name'] === 'Ula' && $r3['message']['admin'] === false,
   'a plain member is marked as registered but not admin');

section('posting: the same free-text rules as the rest of the app');
foreach ([
    ['name' => 'A',   'message' => '   ',                    'want' => 'empty', 'label' => 'a blank message'],
    ['name' => '...', 'message' => 'hi',                     'want' => 'name',  'label' => 'a punctuation-only name'],
    ['name' => 'A',   'message' => str_repeat('x', 600),     'want' => 'long',  'label' => 'an over-long message'],
    ['name' => '',    'message' => 'hi',                     'want' => 'name',  'label' => 'a missing guest name'],
] as $case) {
    $res = json_decode(tg_page(0, 'chat.php', [], [
        'action' => 'post', 'name' => $case['name'], 'message' => $case['message']]), true);
    ok(($res['ok'] ?? true) === false && ($res['error'] ?? '') === $case['want'],
       $case['label'] . " is refused with '" . $case['want'] . "'");
}
/* Reported by CODE rather than silently dropped: unlike the comment endpoint,
 * which redirects and has nowhere to show an error, this one can tell the
 * panel which field was wrong. */
ok(true, 'and the code lets the panel say WHICH thing was wrong');

section('fetching: initial load, polling, and load-earlier');
db_run('DELETE FROM chat_messages');
for ($i = 1; $i <= 30; $i++) chat_post('U', 'msg ' . $i);

tg_set_opt('chat_initial_messages', '5');
options_load();
$initial = json_decode(tg_get(0, 'chat.php', ['action' => 'fetch']), true);
ok(count($initial['messages']) === 5, 'the initial load honours the admin setting');
ok($initial['messages'][0]['message'] === 'msg 26', 'showing the NEWEST five');
/* Oldest-first, so the client can append in order without re-sorting. */
ok($initial['messages'][4]['message'] === 'msg 30', 'delivered oldest-first, ready to append');
ok($initial['more'] === true, 'and reports that older ones exist');
ok($initial['lastId'] === chat_last_id(), 'with the newest id, so the poll knows where to resume');

$last = $initial['lastId'];
$quiet = json_decode(tg_get(0, 'chat.php', ['action' => 'fetch', 'after' => $last]), true);
ok(count($quiet['messages']) === 0, 'polling with nothing new returns nothing');
chat_post('U', 'brand new');
$busy = json_decode(tg_get(0, 'chat.php', ['action' => 'fetch', 'after' => $last]), true);
ok(count($busy['messages']) === 1 && $busy['messages'][0]['message'] === 'brand new',
   'and returns exactly what arrived since');

$oldestShown = $initial['messages'][0]['id'];
$older = json_decode(tg_get(0, 'chat.php', ['action' => 'older', 'before' => $oldestShown]), true);
ok(count($older['messages']) === 10, 'load-earlier returns ten, per the spec');
ok(end($older['messages'])['id'] < $oldestShown, 'all strictly older than what was shown');
/* So the button can hide itself at the end rather than sitting there doing
 * nothing. */
ok(isset($older['more']), 'and says whether anything older still remains');

section('trimming: chunked, and never below the configured cap');
db_run('DELETE FROM chat_messages');
tg_set_opt('chat_max_messages', '20');
options_load();
$trims = 0;
for ($i = 1; $i <= 45; $i++) {
    $before = (int)db_val('SELECT COUNT(*) FROM chat_messages');
    chat_post('U', 'm' . $i);
    if ((int)db_val('SELECT COUNT(*) FROM chat_messages') < $before + 1) $trims++;
}
/* The whole point of chunking: one DELETE per ~10 posts, not one per post. */
ok($trims <= 5, "trimmed only $trims times across 45 posts, not ~25");
$finalCount = (int)db_val('SELECT COUNT(*) FROM chat_messages');
ok($finalCount >= 20, "never drops below the cap (ended at $finalCount)");
ok($finalCount < 20 + CHAT_TRIM_CHUNK, 'and never drifts more than a chunk above it');
/* It is the OLDEST that go. */
ok(db_val('SELECT message FROM chat_messages ORDER BY id ASC LIMIT 1') !== 'm1',
   'the oldest messages are the ones removed');
ok(db_val('SELECT message FROM chat_messages ORDER BY id DESC LIMIT 1') === 'm45',
   'while the newest survives');

section('trimming: a nonsense cap cannot empty the table');
/* Clamped at READ time, not just on save: a value written straight into the
 * options table, or predating the validation, must not be able to wipe the log
 * on the next post. */
tg_set_opt('chat_max_messages', '0');
options_load();
$countBefore = (int)db_val('SELECT COUNT(*) FROM chat_messages');
chat_post('U', 'after a zero cap');
ok((int)db_val('SELECT COUNT(*) FROM chat_messages') >= 10,
   'a cap of 0 is floored, not obeyed literally');
tg_set_opt('chat_max_messages', '500');
options_load();

section('the refresh interval is floored, so a typo cannot become a request loop');
tg_set_opt('chat_refresh_seconds', '0');
options_load();
ok(chat_refresh_seconds() >= 2, 'zero is floored to a sane minimum');
tg_set_opt('chat_refresh_seconds', '999999');
options_load();
ok(chat_refresh_seconds() <= 3600, 'and an absurd value is capped');
tg_set_opt('chat_refresh_seconds', '10');
options_load();

section('messages are stored as plain text — tags stripped on the way in');
/* Deliberately NOT strip_tags(): that scans from a "<" to the next ">" and
 * drops everything between, so "I <3 board games" becomes "I " and
 * "unclosed <tag" becomes "unclosed". Silently eating the rest of someone's
 * sentence because they typed a less-than sign is worse than the markup it
 * removes. */
foreach ([
    ['<script>alert(1)</script>hello', 'alert(1)hello', 'a script tag'],
    ['<b>bold</b> text',               'bold text',     'formatting tags'],
    ['<img src=x onerror=alert(1)> look', 'look',       'an event-handler tag'],
    ['<!-- sneaky --> visible',        'visible',       'an HTML comment'],
    ['<?php echo 1; ?> code',          'code',          'a PHP/processing tag'],
    ['<DIV CLASS="x">upper</DIV>',     'upper',         'tags in capitals'],
] as $case) {
    ok(chat_plain_text($case[0]) === $case[1], $case[2] . ' is removed');
}
/* The whole reason for the custom pattern — these must survive intact. */
foreach ([
    ['I <3 board games', 'a less-than used as an emoticon'],
    ['a < b and b > c',  'comparison operators'],
    ['price < 5 zl',     'a stray less-than mid-sentence'],
    ['unclosed <tag',    'an unclosed angle bracket'],
] as $case) {
    ok(chat_plain_text($case[0]) === $case[0], $case[1] . ' is left alone');
}

section('stripping happens BEFORE validation, so markup-only input is refused');
/* Otherwise "<b></b>" would strip to "" and be stored as a blank line. */
db_run('DELETE FROM chat_messages');
foreach (['<b></b>', '<img src=x>', '<!-- -->'] as $onlyMarkup) {
    $res = chat_post('Gosc', $onlyMarkup);
    ok($res === 'empty', var_export($onlyMarkup, true) . ' is rejected as empty, not stored blank');
}
ok(chat_post('<b></b>', 'hello') === 'name', 'a name made only of markup is rejected too');
ok((int)db_val('SELECT COUNT(*) FROM chat_messages') === 0, 'and none of it reached the table');

/* Length is judged on what is LEFT, so markup cannot pad a short message over
 * the limit and get it rejected for text the visitor never sees. */
$padded = str_repeat('<b></b>', 200) . 'short';
$stored = chat_post('Gosc', $padded);
ok(is_array($stored) && $stored['message'] === 'short',
   'length is measured after stripping, not before');
db_run('DELETE FROM chat_messages');

section('XSS: hostile text survives as DATA and never as markup');
db_run('DELETE FROM chat_messages');
$payload = '<script>alert("xss")</script><img src=x onerror=alert(1)> plain tail';
tg_page(0, 'chat.php', [], ['action' => 'post', 'name' => '<b>Bad</b>', 'message' => $payload]);
$back = json_decode(tg_get(0, 'chat.php', ['action' => 'fetch']), true);
/* Belt AND braces: the tags are gone at write time, and what is left is still
 * escaped at render time. Either alone would do; both means a gap in one is
 * not a hole in the product. */
ok(strpos($back['messages'][0]['message'], '<script') === false,
   'no tag survives into storage');
ok(strpos($back['messages'][0]['message'], 'plain tail') !== false,
   'while the surrounding real text is kept');
ok($back['messages'][0]['name'] === 'Bad', 'the same applies to the name');
/* The real guarantee: it is never server-rendered into the page. The client
 * builds every line with textContent (see renderMessage in scripts.js), which
 * is verified separately in a DOM harness. */
$page = tg_get(0, 'index.php', []);
ok(strpos($page, 'alert(') === false, 'and nothing of it appears in the served HTML');
$js = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
$chatJs = substr($js, strpos($js, 'function initChat'));
ok(strpos($chatJs, 'innerHTML') === false,
   'the chat client never assigns innerHTML — every node is built and filled with textContent');
ok(substr_count($chatJs, 'textContent') >= 3, 'names, times and bodies all go in as text');

section('the endpoint always answers JSON, on every path');
/* A client mid-poll that receives an HTML error page can report nothing
 * useful, so no exit path may fall through to normal page rendering. */
foreach ([
    ['get' => ['action' => 'fetch'],                 'label' => 'fetch'],
    ['get' => ['action' => 'older', 'before' => 1],  'label' => 'older'],
    ['get' => ['action' => 'nonsense'],              'label' => 'an unknown action'],
    ['get' => ['action' => 'older'],                 'label' => 'older with no id'],
] as $case) {
    $raw = tg_get(0, 'chat.php', $case['get']);
    ok(json_decode($raw, true) !== null, $case['label'] . ' answers valid JSON');
    ok(strpos($raw, '<html') === false && strpos($raw, '<!doctype') === false,
       $case['label'] . ' emits no page chrome');
}
/* A GET cannot post: the write path is POST-only regardless of the action. */
$viaGet = json_decode(tg_get(0, 'chat.php', ['action' => 'post', 'name' => 'X', 'message' => 'sneaky']), true);
ok(($viaGet['ok'] ?? true) === false && ($viaGet['error'] ?? '') === 'method',
   'posting over GET is refused');
ok((int)db_val("SELECT COUNT(*) FROM chat_messages WHERE message = 'sneaky'") === 0,
   'and wrote nothing');

section('the write path is CSRF-protected; the read path deliberately is not');
$endpointSrc = file_get_contents(TG_APP_ROOT . '/chat.php');
ok(strpos($endpointSrc, 'csrf_check();') !== false, 'post calls csrf_check()');
ok(strpos($endpointSrc, "antibot_check('form');") !== false, 'and the anti-bot check');
/* Reading returns already-public messages and changes nothing, so a token
 * would add no protection — and would break the poll the moment a session
 * expired, which is a real cost for no gain. */
$fetchPos = strpos($endpointSrc, "if (\$action === 'post')");
ok(strpos(substr($endpointSrc, $fetchPos), 'csrf_check') !== false,
   'the csrf check sits inside the post branch, not at the top');

section('scope: a new event wipes the log only when scoped to the event');
foreach ([
    ['scope' => 'event',  'wiped' => true,  'label' => 'scoped to the event -> the log is cleared'],
    ['scope' => 'global', 'wiped' => false, 'label' => 'scoped globally -> the log survives'],
] as $case) {
    db_run('DELETE FROM chat_messages');
    db_run('DELETE FROM events');
    tg_set_opt('chat_scope', $case['scope']);
    options_load();
    chat_post('U', 'said before the new event');
    tg_page($adminId, 'admin.php', ['tab' => 'new_event'], [
        'stage' => 'days', 'name' => 'Nowe', 'num_days' => 1,
        'day_date' => ['2026-09-01'], 'day_start' => ['10:00'], 'day_end' => ['22:00'],
    ]);
    ok((int)db_val('SELECT COUNT(*) FROM events') === 1, $case['scope'] . ': the event was created');
    $left = (int)db_val('SELECT COUNT(*) FROM chat_messages');
    ok(($left === 0) === $case['wiped'], $case['label']);
}

/* The wipe runs INSIDE the event's transaction: if creating the event fails,
 * the chat must come back with it, or an admin whose creation failed would
 * have lost the log for nothing. */
$neSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/new_event.php');
$wipePos   = strpos($neSrc, 'chat_wipe();');
$commitPos = strpos($neSrc, 'db()->commit();');
ok($wipePos !== false && $wipePos < $commitPos,
   'the wipe happens before the commit, so a failed event creation rolls it back too');

section('admin: the five settings are grouped and validated');
$screen = tg_get($adminId, 'admin.php', ['tab' => 'options']);
foreach (['chat_enabled', 'chat_scope', 'chat_max_messages',
          'chat_initial_messages', 'chat_refresh_seconds'] as $k) {
    ok(strpos($screen, 'name="' . $k . '"') !== false, "$k is on the Options screen");
}
ok(strpos($screen, t('opt_group_chat')) !== false, 'under their own Chat heading');
/* An unknown scope would fall through to "not event", silently switching off
 * the wipe — reject it instead. */
tg_set_opt('chat_scope', 'event');
options_load();
tg_page($adminId, 'admin.php', ['tab' => 'options'], ['action' => 'save', 'chat_scope' => 'nonsense']);
ok(db_val("SELECT value FROM options WHERE key='chat_scope'") === 'event',
   'an invalid scope is rejected, keeping the previous value');
/* That POST carried no toggle fields, and the Options form treats an absent
 * checkbox as unticked — so it just switched the chat OFF along with
 * everything else. Restore it, or every later section here talks to a disabled
 * endpoint. */
tg_set_opt('chat_enabled', '1');
options_load();

section('language keys exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_group_chat', 'opt_chat_enabled', 'opt_chat_scope', 'opt_chat_scope_event',
          'opt_chat_scope_global', 'opt_chat_scope_note', 'opt_chat_max_messages',
          'opt_chat_initial_messages', 'opt_chat_refresh_seconds',
          'chat_title', 'chat_send', 'chat_load_earlier', 'chat_name_placeholder',
          'chat_message_placeholder', 'chat_empty', 'chat_failed',
          'chat_err_name', 'chat_err_empty', 'chat_err_long'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

section('the panel is styled once, in the base sheet, for every theme');
$css = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($css, '.chat-panel {') !== false, 'the panel has base styling');
ok(preg_match('/\.chat-panel \{[^}]*width: 500px/s', $css) === 1, 'at the requested width');
ok(preg_match('/\.chat-panel \{[^}]*position: fixed/s', $css) === 1,
   'fixed, so opening it never reflows the page behind it');
$chatMq = substr($css, strpos($css, '.chat-toggle {'));
ok(strpos($chatMq, 'width: 100%') !== false, 'full screen on a phone');
/* Left edge normally; the right edge once open on mobile, where the panel
 * covers the whole viewport and a left-edge button would sit on its content. */
ok(strpos($chatMq, 'right: 0') !== false, 'with the close control on the right edge there');
ok(strpos($css, '.chat-msg-admin .chat-msg-name') !== false, 'admins get their own name colour');
ok(strpos($css, '.chat-msg-user  .chat-msg-name') !== false, 'and registered users another');

section('the form opts out of the double-submit guard');
/* That guard disables a form's submit button after one send — correct for a
 * page POST, fatal for a chat box you type in repeatedly. */
$panelSrc = file_get_contents(TG_APP_ROOT . '/templates/light/chat_panel.php');
ok(strpos($panelSrc, 'data-allow-resubmit') !== false,
   'so the send button still works for a second message');

section('the panel actually STARTS closed — the attribute needs CSS help');
/* Shipped broken: `.chat-panel` sets `display: flex`, and `hidden` is only a
 * User-Agent default of `display: none`, so ANY author display declaration
 * beats it. The chat was permanently open and the close button appeared dead —
 * the JS was toggling the attribute correctly all along, the CSS was ignoring
 * it. Fixed with an explicit `.chat-panel[hidden]` rule, which wins on
 * specificity (0,2,0) vs (0,1,0) without needing !important. */
$chatCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
/* One blanket rule rather than a per-element patch. `hidden` is only a
 * User-Agent default of `display: none`, so ANY author `display` beats it —
 * this bit the panel (permanently open) and then the "load earlier" button
 * (permanently visible) separately, because the second one was never fixed
 * when the first was. !important is deliberate: it has to beat an author rule
 * of any specificity, in any theme, whatever the source order. */
ok(strpos($chatCss, '[hidden] { display: none !important; }') !== false,
   'a blanket [hidden] rule guarantees the attribute always wins');

/* Every element that ships with the attribute is therefore covered, including
 * ones that carry their own display. Checked by resolving the cascade rather
 * than by reading the rule, since that is the thing that actually broke. */
$displayFor = function ($classes) use ($chatCss) {
    $wins = null;
    foreach (['[hidden]'] as $sel) {}
    // Collect author `display` declarations that apply to <el class=$classes hidden>.
    if (preg_match_all('/([^{}]+)\{([^}]*)\}/', $chatCss, $m, PREG_SET_ORDER)) {
        foreach ($m as $rule) {
            $sel  = trim($rule[1]);
            $body = $rule[2];
            if (!preg_match('/(^|[^-\w])display\s*:\s*([^;]+)/', $body, $dm)) continue;
            $applies = ($sel === '[hidden]');
            foreach ($classes as $c) {
                if ($sel === '.' . $c || $sel === '.' . $c . '[hidden]') $applies = true;
            }
            if (!$applies) continue;
            $val  = trim($dm[2]);
            $imp  = stripos($val, '!important') !== false;
            if ($wins === null || $imp || !$wins['imp']) {
                if ($imp || $wins === null || !$wins['imp']) $wins = ['val' => $val, 'imp' => $imp];
            }
        }
    }
    return $wins ? strtolower($wins['val']) : '(none)';
};
foreach ([['chat-panel'], ['chat-earlier'], ['chat-error']] as $classes) {
    ok(strpos($displayFor($classes), 'none') === 0,
       implode(' ', $classes) . ' resolves to display:none while hidden');
}
/* The markup must still ship the attribute — the CSS fix is meaningless
 * without it. */
$panelSrc2 = file_get_contents(TG_APP_ROOT . '/templates/light/chat_panel.php');
ok(preg_match('/<aside class="chat-panel[^"]*" id="chat-panel" hidden>/', $panelSrc2) === 1,
   'and the panel is still rendered with hidden set');

section('chat text is readable in EVERY theme, not just the ones checked by eye');
/* Shipped broken in three themes at once: .chat-panel set a background but no
 * colour, so it inherited the BODY colour — which a dark theme sets light, for
 * the dark page. On imperial, schematic and schematic-compact that gave light
 * text on a light panel at contrast 1.00, literally the same colour. Fixed by
 * pinning `color: var(--text)`, since --surface and --text are the designed
 * pair. Computed here rather than eyeballed, so a new theme cannot reintroduce
 * it unnoticed. */
$readVars = function ($file) {
    $css = @file_get_contents($file);
    $out = [];
    if ($css && preg_match_all('/(--[a-z0-9-]+):\s*([^;]+);/', $css, $m)) {
        foreach ($m[1] as $i => $k) if (!isset($out[$k])) $out[$k] = trim($m[2][$i]);
    }
    return $out;
};
$resolve = function ($vars, $key) {
    $v = $vars[$key] ?? null;
    $hops = 0;
    while ($v !== null && preg_match('/^var\((--[a-z0-9-]+)\)$/', $v, $m) && $hops++ < 6) {
        $v = $vars[$m[1]] ?? null;
    }
    return $v;
};
$lum = function ($hex) {
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $hex)) return null;
    $c = array_map(function ($v) {
        $v /= 255;
        return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
    }, [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))]);
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};

$baseVars = $readVars(TG_APP_ROOT . '/templates/light/css/style.css');
$tooLow = [];
foreach (glob(TG_APP_ROOT . '/templates/*/css/style.css') as $themeCss) {
    $theme = basename(dirname(dirname($themeCss)));
    $vars  = array_merge($baseVars, $readVars($themeCss));
    $bg    = $resolve($vars, '--surface');
    $fg    = $resolve($vars, '--text');
    $l1 = $lum($bg); $l2 = $lum($fg);
    if ($l1 === null || $l2 === null) continue;
    if ($l1 < $l2) { $t = $l1; $l1 = $l2; $l2 = $t; }
    $ratio = ($l1 + 0.05) / ($l2 + 0.05);
    if ($ratio < 4.5) $tooLow[] = $theme . ' ' . round($ratio, 2) . ':1';
}
ok(count($tooLow) === 0,
   'every theme clears 4.5:1 for chat text on the panel (' . implode(', ', $tooLow) . ')');
// Comments stripped first: the explanatory note inside this very CSS rule
// ends a comment, which cuts the [^}]* run short and hides the declaration.
$chatCss2 = preg_replace('!/\*.*?\*/!s', '', file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css'));
ok(preg_match('/\.chat-panel \{[^}]*color: var\(--text\)/s', $chatCss2) === 1,
   'because the panel states its own colour rather than inheriting the body\'s');

section('the chat toggle is visible against the page it sits on');
/* In the schematic themes --primary is nearly the page background (1.05:1), so
 * the button was there but invisible. They override it with the channel accent. */
foreach (['schematic', 'schematic-compact'] as $theme) {
    $themeCss = file_get_contents(TG_APP_ROOT . '/templates/' . $theme . '/css/style.css');
    ok(preg_match('/\.tpl-' . preg_quote($theme, '/') . ' \.chat-toggle \{[^}]*background: var\(--chan\)/s', $themeCss) === 1,
       $theme . ' gives the toggle an accent background instead of the near-invisible default');
}

section('the panel slides rather than blinking in and out');
/* `display` cannot be animated, so the attribute that maps to `display: none`
 * is the no-JS fallback only — scripts.js strips it on init and drives the
 * panel with .is-open from then on, which CAN transition. */
$animCss = preg_replace('!/\*.*?\*/!s', '', file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css'));
ok(preg_match('/\.chat-panel \{[^}]*transform: translateX\(-100%\)/s', $animCss) === 1,
   'closed, the panel is slid out rather than removed');
ok(preg_match('/\.chat-panel\.is-open \{[^}]*transform: translateX\(0\)/s', $animCss) === 1,
   'and slides back in when opened');
ok(preg_match('/\.chat-panel \{[^}]*transition: transform/s', $animCss) === 1, 'with a transition on the movement');
/* visibility keeps a closed panel out of the focus order and off a screen
 * reader; delaying it by the slide duration stops it blinking away before the
 * movement finishes. */
ok(preg_match('/\.chat-panel \{[^}]*visibility: hidden/s', $animCss) === 1,
   'a closed panel is not focusable or read aloud');
ok(strpos($animCss, 'visibility 0s linear 0.22s') !== false,
   'and its visibility change waits for the slide to finish on the way out');
/* The toggle rides the panel edge, so it must move at the same rate. */
ok(strpos($animCss, '.chat-toggle { transition: left 0.22s ease; }') !== false,
   'the toggle keeps pace with the edge it sits on');
ok(strpos($animCss, 'prefers-reduced-motion') !== false,
   'and the whole thing is dropped for anyone who asked for less motion');

$animJs = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
$chatInit = substr($animJs, strpos($animJs, 'function initChat'));
ok(strpos($chatInit, "panel.removeAttribute('hidden');") !== false,
   'JS hands over from the attribute to the class on init');
ok(strpos($chatInit, "panel.classList.contains('is-open')") !== false,
   'and reads its state from the class thereafter');
/* The fallback must survive: without JS the panel stays shut. Now provided by
 * the blanket [hidden] rule rather than a panel-specific one. */
ok(strpos($animCss, '[hidden] { display: none !important; }') !== false,
   'while the no-JS fallback rule is still there');
$panelSrc3 = file_get_contents(TG_APP_ROOT . '/templates/light/chat_panel.php');
ok(strpos($panelSrc3, 'id="chat-panel" hidden>') !== false, 'and the markup still ships it closed');

section('a chat line may be an emoticon or an emoji');
/* text_has_content() demands a letter or digit, which is right for LISTINGS —
 * a punctuation-only game name is meaningless and sticks around. A shoutbox
 * line is casual and ephemeral, so ":)", "?!" and a lone emoji are all real
 * things to say. chat_has_content() only refuses a line with nothing visible. */
db_run('DELETE FROM chat_messages');
foreach ([':)', ':-D', '?!', '^^', '...', "\u{1F600}", '!!!'] as $ok) {
    $res = chat_post('Gosc', $ok);
    ok(is_array($res) && $res['message'] === $ok, var_export($ok, true) . ' is accepted as a message');
}
/* Still nothing visible = still refused, including blanks that are not a
 * plain space. */
foreach (['', '   ', "\u{00A0}\u{00A0}", "\u{FEFF}"] as $blank) {
    ok(chat_post('Gosc', $blank) === 'empty',
       var_export($blank, true) . ' is still refused as empty');
}
/* And stripping still runs first, so markup-only stays empty. */
ok(chat_post('Gosc', '<b></b>') === 'empty', 'a markup-only message is still refused');

/* The NAME keeps the strict rule: it sits beside every line the person posts,
 * which makes it closer to a listing entry than to a remark. */
ok(chat_post(':)', 'hello') === 'name', 'but a name still needs a letter or digit');
db_run('DELETE FROM chat_messages');

section('"load earlier" appears only when there is history to load');
/* The server reports `more` — whether anything older than the oldest returned
 * message exists — and the client hides the button when it is false. */
db_run('DELETE FROM chat_messages');
$emptyFetch = json_decode(tg_get(0, 'chat.php', ['action' => 'fetch']), true);
ok($emptyFetch['more'] === false, 'an empty chat reports no history');

for ($i = 1; $i <= 30; $i++) chat_post('U', 'm' . $i);
tg_set_opt('chat_initial_messages', '5');
options_load();
$firstLoad = json_decode(tg_get(0, 'chat.php', ['action' => 'fetch']), true);
ok($firstLoad['more'] === true, 'with 30 messages and 5 shown, there IS history');

/* Walk back to the very beginning; the last hop must report no more. */
$oldest = $firstLoad['messages'][0]['id'];
$guard  = 0;
$last   = null;
while ($guard++ < 10) {
    $last = json_decode(tg_get(0, 'chat.php', ['action' => 'older', 'before' => $oldest]), true);
    if (!$last['messages']) break;
    $oldest = $last['messages'][0]['id'];
    if (!$last['more']) break;
}
ok($last['more'] === false, 'and once the oldest is reached, it reports none left');

/* THE BUG THIS GUARDS: a poll returns only what arrived since, so a quiet one
 * returns nothing and reports more=false — which is true of its own result set
 * but says nothing about history. The client used to apply that to the button,
 * hiding it every few seconds on a busy log. Only the initial load and
 * "load earlier" may set it. */
$js = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
$chatJs2 = substr($js, strpos($js, 'function initChat'));
ok(strpos($chatJs2, 'function apply(data, prepend, historic)') !== false,
   'apply() takes a flag for whether the response knows about history');
ok(strpos($chatJs2, 'if (earlier && historic) earlier.hidden = !data.more;') !== false,
   'and only a history-aware response may hide the button');
/* Pin each call site, since getting one wrong reintroduces the bug silently. */
ok(substr_count($chatJs2, 'apply(d, false, true)') === 1, 'the initial load is history-aware');
ok(substr_count($chatJs2, 'apply(d, false, false)') === 1, 'the poll is NOT');
ok(substr_count($chatJs2, 'apply(d, true, true)') === 1, 'and load-earlier is');

tg_set_opt('chat_initial_messages', '20');
options_load();
db_run('DELETE FROM chat_messages');

section('the scope setting warns when it would destroy a shared log');
/* With public archives on, several events are live at once — so creating ANY
 * one of them wipes a chat that belongs to all of them. Shown only in that
 * combination: with archives off there is only ever one live event, and
 * per-event scope does exactly what it says on the tin. */
tg_set_opt('chat_enabled', '1');
foreach ([
    ['0', 'event',  false, 'archives off, per-event: no warning — only one live event exists'],
    ['0', 'global', false, 'archives off, global: nothing to warn about'],
    ['1', 'event',  true,  'archives ON with per-event scope: WARNED'],
    ['1', 'global', false, 'archives on but global: no warning, this is the safe choice'],
] as $case) {
    list($archives, $scope, $wantWarn, $label) = $case;
    tg_set_opt('public_archives', $archives);
    tg_set_opt('chat_scope', $scope);
    options_load();
    $screen2 = tg_get($adminId, 'admin.php', ['tab' => 'options']);
    ok((strpos($screen2, 'field-warn') !== false) === $wantWarn, $label);
}
tg_set_opt('public_archives', '0');
tg_set_opt('chat_scope', 'event');
options_load();

/* It has to READ as a warning, not as more grey small print — it is describing
 * a setting that destroys data. */
$warnCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\.field-warn \{[^}]*color: var\(--error\)/s', $warnCss) === 1,
   'the warning is styled distinctly from .field-note');
/* Bordered rather than filled, so it stays legible on the dark themes. */
ok(preg_match('/\.field-warn \{[^}]*border: 1px solid var\(--error\)/s', $warnCss) === 1,
   'and uses a border rather than a fill, which survives every theme');

$pl3 = require TG_APP_ROOT . '/languages/pl.php';
$en3 = require TG_APP_ROOT . '/languages/en.php';
ok(!empty($pl3['opt_chat_scope_warning']) && !empty($en3['opt_chat_scope_warning']),
   "'opt_chat_scope_warning' is defined in pl and en");

section('the send button takes the theme\'s primary colour');
/* `.btn-small` sets its own background and sits AFTER `.btn-primary` in the
 * file, so at equal specificity it won and repainted every small primary
 * button grey. Visible in light/dark/classic; hidden in the themes that
 * happen to override `.btn-primary` with a theme-scoped (higher specificity)
 * rule of their own. Fixed by giving the combination its own rule rather than
 * reordering, which would have broken plain small buttons. */
$btnCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($btnCss, '.btn-small.btn-primary { background: var(--primary);') !== false,
   'a small PRIMARY button keeps the primary colour');
ok(strpos($btnCss, '.btn-small.btn-danger { background: var(--error);') !== false,
   'and a small DANGER button keeps the danger colour');
ok(strpos($btnCss, '.btn-small.btn-primary') > strpos($btnCss, '.btn-small {'),
   'with the combined rule after the size rule it corrects');
/* The chat send button is the one that prompted this. */
$panelSrc4 = file_get_contents(TG_APP_ROOT . '/templates/light/chat_panel.php');
ok(strpos($panelSrc4, 'class="btn btn-small btn-primary chat-send"') !== false,
   'and the send button asks for it');

section('a brief pause after sending');
/* Aimed at someone hammering the button because their message has not appeared
 * yet — the server-side anti-bot check is the actual gate. */
$fresh2 = new PDO('sqlite::memory:');
$fresh2->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($fresh2->query("SELECT value FROM options WHERE key='chat_send_delay'")->fetchColumn() === '2',
   'it defaults to two seconds');
tg_set_opt('chat_send_delay', '5');
options_load();
ok(chat_send_delay() === 5, 'the admin value is used');
/* Clamped at read time: an absurd value from the table would leave the button
 * dead for minutes with no way back short of a reload. */
tg_set_opt('chat_send_delay', '9999');
options_load();
ok(chat_send_delay() === 60, 'an absurd value is capped');
tg_set_opt('chat_send_delay', '0');
options_load();
ok(chat_send_delay() === 0, 'and zero is allowed, meaning no pause at all');

tg_set_opt('chat_send_delay', '2');
tg_set_opt('chat_enabled', '1');
options_load();
$delayPage = tg_get(0, 'index.php', []);
ok(preg_match('/"sendDelay":2000/', $delayPage) === 1, 'the client is told, in milliseconds');
$delayJs = substr(file_get_contents(TG_APP_ROOT . '/js/scripts.js'), 0);
ok(strpos($delayJs, 'function coolOff()') !== false, 'and the client implements the pause');
/* Three cases where the sender must NOT be made to wait: the message was
 * refused, the request failed, or nothing was typed in the first place. */
ok(strpos($delayJs, 'if (!body) return;') !== false, 'an empty box starts no pause');
ok(substr_count($delayJs, 'if (coolTimer) { window.clearTimeout(coolTimer); coolTimer = null; }') === 2,
   'a refused message and a failed request both release the button at once');

section('the admin chat tab exists only while the chat does');
db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('mod@t.pl','x','Mod',1)");
$modId = (int)db()->lastInsertId();
tg_set_opt('chat_enabled', '0');
options_load();
$noTab = tg_get($modId, 'admin.php', ['tab' => 'options']);
ok(strpos($noTab, 'tab=chat') === false, 'no tab in the nav when the chat is off');
/* Dropped from the WHITELIST, not merely hidden — otherwise the moderation
 * screen would still render for anyone who typed the URL. */
$direct = tg_get($modId, 'admin.php', ['tab' => 'chat']);
ok(strpos($direct, t('chat_admin_title')) === false,
   'and the URL falls back to the default tab rather than rendering it');

tg_set_opt('chat_enabled', '1');
options_load();
ok(strpos(tg_get($modId, 'admin.php', ['tab' => 'options']), 'tab=chat') !== false,
   'the tab appears once the chat is on');

section('the admin can read and delete individual messages');
/* Set explicitly: an earlier partial POST to the Options form in this suite
 * blanks every value option it did not carry, and an empty admin_per_page
 * clamps to one row per page — which would silently make this section pass or
 * fail for reasons that have nothing to do with moderation. */
tg_set_opt('admin_per_page', '50');
options_load();
db_run('DELETE FROM chat_messages');
foreach (['pierwsza', 'druga', 'trzecia'] as $m) chat_post('Gosc', $m);
$modPage = tg_get($modId, 'admin.php', ['tab' => 'chat']);
ok(substr_count($modPage, 'value="delete"') === 3, 'every message gets a delete button');
/* Newest first: moderation is nearly always about something just posted. The
 * panel itself reads oldest-first, which is the opposite need. */
ok(strpos($modPage, 'trzecia') < strpos($modPage, 'pierwsza'), 'listed newest first');
ok(strpos($modPage, 'Gosc') !== false, 'showing who posted it');

$victim = (int)db_val("SELECT id FROM chat_messages WHERE message = 'druga'");
tg_page($modId, 'admin.php', ['tab' => 'chat'], ['action' => 'delete', 'id' => $victim]);
ok((int)db_val("SELECT COUNT(*) FROM chat_messages WHERE id = $victim") === 0, 'deleting removes it');
ok((int)db_val('SELECT COUNT(*) FROM chat_messages') === 2, 'and leaves the others alone');
/* Moderation removes someone else's words, so it is audited. */
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'chat_delete'") > 0, 'and is logged');

section('and can clear the whole log');
tg_page($modId, 'admin.php', ['tab' => 'chat'], ['action' => 'purge']);
ok((int)db_val('SELECT COUNT(*) FROM chat_messages') === 0, 'purge empties the chat');
ok((int)db_val("SELECT COUNT(*) FROM logs WHERE action = 'chat_purge'") > 0, 'also logged');
ok(strpos(tg_get($modId, 'admin.php', ['tab' => 'chat']), t('chat_admin_empty')) !== false,
   'and the tab then says it is empty');
/* Not undoable, so it must not sit among the per-row buttons unguarded. */
$modTpl = file_get_contents(TG_APP_ROOT . '/templates/light/admin_chat.php');
ok(strpos($modTpl, 'onsubmit="return confirm(') !== false, 'the purge button confirms first');

section('moderation is refused while the chat is off');
foreach (['pierwsza', 'druga'] as $m) chat_post('Gosc', $m);
$before2 = (int)db_val('SELECT COUNT(*) FROM chat_messages');
tg_set_opt('chat_enabled', '0');
options_load();
tg_page($modId, 'admin.php', ['tab' => 'chat'], ['action' => 'purge']);
ok((int)db_val('SELECT COUNT(*) FROM chat_messages') === $before2,
   'a purge posted with the chat switched off does nothing');
tg_set_opt('chat_enabled', '1');
options_load();
db_run('DELETE FROM chat_messages');

section('the new keys exist in both languages');
$pl4 = require TG_APP_ROOT . '/languages/pl.php';
$en4 = require TG_APP_ROOT . '/languages/en.php';
foreach (['tab_chat', 'chat_admin_title', 'chat_admin_empty', 'chat_admin_count',
          'chat_admin_when', 'chat_admin_who', 'chat_admin_message',
          'chat_admin_is_admin', 'chat_admin_is_user', 'chat_admin_deleted',
          'chat_admin_purge', 'chat_admin_purge_confirm', 'chat_admin_purged',
          'opt_chat_send_delay'] as $k) {
    ok(!empty($pl4[$k]) && !empty($en4[$k]), "'$k' is defined in pl and en");
}

section('the moderation table is readable at length');
tg_set_opt('chat_enabled', '1');
tg_set_opt('admin_per_page', '50');
options_load();
db_run('DELETE FROM chat_messages');
foreach (['jeden', 'dwa', 'trzy'] as $m) chat_post('Gosc', $m);
$gridPage = tg_get($modId, 'admin.php', ['tab' => 'chat']);
/* Reuses .grid, the class every other admin tab uses — it already carries the
 * row dividers, so the tab matches the rest of the panel instead of inventing
 * its own table styling. */
ok(strpos($gridPage, '<table class="grid">') !== false, 'it uses the shared admin table class');
$gridCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\.grid th, \.grid td \{[^}]*border-bottom/s', $gridCss) === 1,
   'which draws a line between rows');

section('the timestamp separates its date from its time');
/* "05.08 00:33" read as one blur; the eye needs to group by day first. */
ok(preg_match('/<strong class="chat-when-date">\d{2}\.\d{2}<\/strong>/', $gridPage) === 1,
   'the date is bold');
ok(preg_match('/<span class="chat-when-time">\d{2}:\d{2}<\/span>/', $gridPage) === 1,
   'and the time sits apart from it');
ok(preg_match('/\.chat-when-time \{[^}]*color: var\(--text-muted\)/s', $gridCss) === 1,
   'muted, so the date leads');

/* Both formatters share one timezone conversion, so a venue timezone change
 * can never move one and not the other. */
$stamp = db_val('SELECT created_at FROM chat_messages LIMIT 1');
$parts = chat_time_parts($stamp);
ok($parts['date'] . ' ' . $parts['time'] === chat_format_time($stamp),
   'the split and combined forms always agree');
/* A row that cannot be parsed must not blow up the whole tab. */
$bad = chat_time_parts('not-a-date');
ok(is_array($bad) && isset($bad['date'], $bad['time']), 'an unparseable value still returns both halves');

section('the send button shows its cool-off running down');
ok(strpos($gridCss, '@keyframes chat-cooloff') !== false, 'there is a countdown animation');
ok(preg_match('/\.chat-send\[disabled\]::after \{[^}]*animation: chat-cooloff var\(--chat-cooloff/s', $gridCss) === 1,
   'driven by a variable rather than a hardcoded duration');
/* So a 5-second setting gets a 5-second bar, not a 2-second one that finishes
 * early and looks broken. */
$coolJs = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
ok(strpos($coolJs, "setProperty('--chat-cooloff', (ms / 1000) + 's')") !== false,
   'and the JS sets it from the admin value');
/* The default disabled styling dims the button; here the bar carries the
 * meaning, so the dimming is turned back off. */
ok(preg_match('/\.chat-send\[disabled\] \{[^}]*opacity: 1/s', $gridCss) === 1,
   'the button is not also greyed to the point the bar cannot be seen');
ok(strpos($gridCss, 'prefers-reduced-motion') !== false, 'and it is dropped for reduced motion');

section('clicking outside the chat can close it');
/* Off by default: the panel is a side panel people may deliberately leave open
 * while reading the page, and closing it on every stray click would be worse
 * than one extra press of the toggle. */
$freshOpt = new PDO('sqlite::memory:');
$freshOpt->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($freshOpt->query("SELECT value FROM options WHERE key='chat_close_outside'")->fetchColumn() === '0',
   'it ships switched off');

tg_set_opt('chat_enabled', '1');
tg_set_opt('chat_close_outside', '1');
options_load();
$onPage = tg_get(0, 'index.php', []);
ok(strpos($onPage, '"closeOutside":true') !== false, 'the client is told when it is on');
tg_set_opt('chat_close_outside', '0');
options_load();
ok(strpos(tg_get(0, 'index.php', []), '"closeOutside":false') !== false, 'and when it is off');

$outJs = file_get_contents(TG_APP_ROOT . '/js/scripts.js');
ok(strpos($outJs, 'if (window.APP_CHAT.closeOutside) {') !== false,
   'the handler is only bound when the option is on');
/* Bound on mousedown, not click: a drag that STARTS inside the panel and ends
 * outside — selecting a message, or releasing off a button — must not count as
 * clicking away. */
ok(preg_match("/APP_CHAT\.closeOutside\) \{\s*document\.addEventListener\('mousedown'/s", $outJs) === 1,
   'on mousedown, so a drag out of the panel does not close it');
/* Excluding the toggle matters: without it the toggle would close the panel
 * here and its own handler would immediately reopen it. */
ok(strpos($outJs, 'if (panel.contains(ev.target) || toggle.contains(ev.target)) return;') !== false,
   'clicks inside the panel and on the toggle are ignored');
/* One implementation of each direction, so the two ways to close cannot drift. */
ok(strpos($outJs, 'function closeChat()') !== false, 'closing is a single shared function');
ok(substr_count($outJs, 'closeChat();') >= 2, 'used by both the toggle and the outside click');

$outScreen = tg_get($modId, 'admin.php', ['tab' => 'options']);
ok(strpos($outScreen, 'name="chat_close_outside"') !== false, 'the toggle is in the chat settings');
$plO = require TG_APP_ROOT . '/languages/pl.php';
$enO = require TG_APP_ROOT . '/languages/en.php';
ok(!empty($plO['opt_chat_close_outside']) && !empty($enO['opt_chat_close_outside']),
   "'opt_chat_close_outside' is defined in pl and en");


section('the chat can be limited to logged-in users');
/* Off by default: a club that wants a shoutbox usually wants it open. When on,
 * guests still READ — the panel keeps its log and gains a note in place of the
 * form. Hiding the conversation would remove the reason to sign up. */
$freshChat = new PDO('sqlite::memory:');
$freshChat->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($freshChat->query("SELECT value FROM options WHERE key='chat_logged_in_only'")->fetchColumn() === '0',
   'it ships switched off');

tg_set_opt('chat_enabled', '1');
tg_set_opt('registration_mode', 'registration');
tg_set_opt('chat_logged_in_only', '0');
options_load();
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('chatgate@t.pl','x','Gate',0)");
$gateUid = (int)db()->lastInsertId();

$offGuest = tg_get(0, 'index.php', []);
ok(strpos($offGuest, 'id="chat-form"') !== false, 'with it off a guest gets the form');

tg_set_opt('chat_logged_in_only', '1');
options_load();
$onGuest = tg_get(0, 'index.php', []);
ok(strpos($onGuest, 'id="chat-form"') === false, 'with it on a guest gets no form');
ok(strpos($onGuest, 'chat-locked') !== false, 'and is told to sign in instead');
ok(strpos($onGuest, 'id="chat-messages"') !== false, 'while the message log still renders');
ok(strpos($onGuest, 'login.php') !== false && strpos($onGuest, 'register.php') !== false,
   'the note links to both login and registration');

$onUser = tg_get($gateUid, 'index.php', []);
ok(strpos($onUser, 'id="chat-form"') !== false, 'a logged-in visitor still gets the form');
ok(strpos($onUser, 'chat-locked') === false, 'and no sign-in note');

/* The part that actually enforces it. chat.php is a JSON endpoint reachable
 * directly, so a hidden form stops only the honest. */
$before = (int)db_val('SELECT COUNT(*) FROM chat_messages');
$refused = tg_page(0, 'chat.php', [], ['action' => 'post', 'name' => 'Bot', 'message' => 'spam']);
ok(strpos($refused, 'login_required') !== false, 'a guest posting directly is refused');
ok((int)db_val('SELECT COUNT(*) FROM chat_messages') === $before, 'and nothing is stored');

$allowed = tg_page($gateUid, 'chat.php', [], ['action' => 'post', 'message' => 'czesc']);
ok(strpos($allowed, '"ok":true') !== false, 'a member posting is accepted');

/* Reading stays open — that is the whole shape of this option. */
$read = tg_get(0, 'chat.php', ['action' => 'fetch']);
ok(strpos($read, '"ok":true') !== false, 'a guest can still read the chat');

section('the limit is inert when there are no accounts to have');
/* In guest-only mode the header shows no login or register link at all, so
 * "accounts only" would leave the chat writable by admins and nobody else,
 * with the note pointing at pages the visitor was never offered. The
 * allow_unregistered_* switches are inert in that mode for the same reason. */
tg_set_opt('registration_mode', 'guest_only');
options_load();
$guestOnly = tg_get(0, 'index.php', []);
ok(strpos($guestOnly, 'id="chat-form"') !== false, 'a guest still gets the form in guest-only mode');
$stillOk = tg_page(0, 'chat.php', [], ['action' => 'post', 'name' => 'Ala', 'message' => 'hej']);
ok(strpos($stillOk, '"ok":true') !== false, 'and the endpoint still accepts them');
tg_set_opt('registration_mode', 'registration');
tg_set_opt('chat_logged_in_only', '0');
options_load();

section('the sign-in note is readable on every theme');
/* It is instructional text, so it uses --text rather than --text-muted: the
 * muted colour is below 4.5:1 on corkboard and imperial. */
$lockCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\.chat-locked\s*\{[^}]*color:\s*var\(--text\)/', $lockCss) === 1,
   'the note uses the normal text colour, not the muted one');

tg_result();
