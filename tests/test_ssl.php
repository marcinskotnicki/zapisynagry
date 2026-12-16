<?php
/* Forced HTTPS.
 *
 * The redirect lives in .htaccess, not in PHP: .htaccess catches every request
 * including images and CSS, while a PHP redirect only sees what reaches PHP.
 * The state therefore lives in the FILE, not in the options table, so the
 * checkbox can never disagree with what the server is actually doing.
 *
 * Most of this suite is about not locking anyone out — of the site or of the
 * panel that would switch it back off.
 */
require __DIR__ . '/harness.php';
tg_setup();
require_once TG_APP_ROOT . '/inc/htaccess.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();

/* Worked on a copy, so a failure cannot leave the real .htaccess broken. */
$realHt = TG_APP_ROOT . '/.htaccess';
$backup = file_get_contents($realHt);

section('the block goes in and comes out cleanly');
ok(htaccess_ssl_enabled() === false, 'it starts switched off');
ok(htaccess_writable() === true, 'and the file is writable here');

ok(htaccess_ssl_set(true) === true, 'switching it on succeeds');
$withBlock = file_get_contents($realHt);
ok(htaccess_ssl_enabled() === true, 'and reads back as on');
/* At the TOP: a redirect has to happen before the rules that map /admin to
 * admin.php, or the page is served over http and only then redirected. */
ok(strpos($withBlock, HTACCESS_SSL_BEGIN) === 0, 'the block sits at the very top');
ok(strpos($withBlock, $backup) !== false, 'with the original file untouched below it');

section('the rule itself');
ok(strpos($withBlock, 'RewriteCond %{HTTPS} !=on') !== false, 'it only fires on plain http');
/* Without this, any host terminating TLS at a proxy redirects to itself
 * forever: %{HTTPS} is off there even for an https request. */
ok(strpos($withBlock, 'RewriteCond %{HTTP:X-Forwarded-Proto} !=https') !== false,
   'and not behind a TLS-terminating proxy');
ok(strpos($withBlock, 'RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI}') !== false,
   'redirecting to the same URL over https');
/* 302, not 301: a permanent redirect is cached by the BROWSER, so unticking
 * the box would appear to do nothing until the visitor cleared their cache. */
ok(strpos($withBlock, '[L,R=302]') !== false, 'as a temporary redirect, so it stays reversible');
/* No HSTS anywhere: it would make browsers refuse the "I understand the risks"
 * bypass, so an expired certificate would lock everyone out with no way back. */
ok(stripos($withBlock, 'Strict-Transport-Security') === false, 'and sends no HSTS header');
/* Wrapped, so a host without mod_rewrite serves the site instead of a 500. */
ok(strpos($withBlock, '<IfModule mod_rewrite.c>') !== false, 'guarded on mod_rewrite being present');

section('toggling is idempotent and lossless');
htaccess_ssl_set(true);
ok(substr_count(file_get_contents($realHt), HTACCESS_SSL_BEGIN) === 1,
   'switching it on twice does not duplicate the block');
ok(htaccess_ssl_set(false) === true, 'switching it off succeeds');
ok(htaccess_ssl_enabled() === false, 'and reads back as off');
ok(file_get_contents($realHt) === $backup, 'leaving the file byte-for-byte as it was');

/* An admin's own rules must survive a toggle — this file is theirs too. */
file_put_contents($realHt, $backup . "\n# my own rule\n");
$withMine = file_get_contents($realHt);
htaccess_ssl_set(true);
htaccess_ssl_set(false);
ok(file_get_contents($realHt) === $withMine, "an admin's own rules survive a round trip");
file_put_contents($realHt, $backup);
ok(count(glob(TG_APP_ROOT . '/.htaccess.tmp*')) === 0, 'and no temp file is left behind');

section('the panel will not let you lock yourself out');
/* Switching it on from a plain-http page would make the site unreachable the
 * moment it saved — including this panel. The test harness renders over http,
 * so this is the state it sees. */
$optPage = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($optPage, 'name="force_ssl"') === false, 'no checkbox when the panel itself is on http');
ok(strpos($optPage, t('opt_force_ssl_need_https')) !== false, 'and it says why rather than just hiding');

/* Once it IS on, the control must come back even over http — otherwise there
 * would be no way to switch it off from a browser that cannot reach https. */
htaccess_ssl_set(true);
$onPage = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($onPage, 'name="force_ssl"') !== false, 'but the checkbox returns once it is on');
ok(preg_match('/name="force_ssl"[^>]*checked/', $onPage) === 1, 'showing it as ticked');
htaccess_ssl_set(false);

section('https is detected however the host reports it');
$probe = function (array $env) {
    $saved = $_SERVER;
    foreach (['HTTPS', 'SERVER_PORT', 'HTTP_X_FORWARDED_PROTO'] as $k) unset($_SERVER[$k]);
    foreach ($env as $k => $v) $_SERVER[$k] = $v;
    $r = request_is_https();
    $_SERVER = $saved;
    return $r;
};
ok($probe(['HTTPS' => 'on']) === true, 'the usual HTTPS variable');
ok($probe(['HTTPS' => 'off']) === false, 'which is honoured when it says off');
ok($probe(['SERVER_PORT' => '443']) === true, 'the port, for hosts that set nothing else');
/* Behind a proxy the connection to PHP is plain http, so this is the only
 * signal there is. */
ok($probe(['HTTP_X_FORWARDED_PROTO' => 'https']) === true, 'and the proxy header');
ok($probe([]) === false, 'with nothing set, it assumes http');

section('the installer only switches it on when it can');
/* Writing the redirect after a plain-http install would take the site down the
 * moment the installer finished. */
$instSrc = file_get_contents(TG_APP_ROOT . '/install.php');
ok(strpos($instSrc, 'if (request_is_https()) {') !== false,
   'the installer checks its own connection first');
ok(strpos($instSrc, 'htaccess_ssl_set(true)') !== false, 'and writes the block when it is safe');
/* Not fatal if it fails: the site works, it just is not forcing https yet. */
ok(strpos($instSrc, "il('log_ssl_skipped')") !== false, 'saying so in the log when it skips');
ok(strpos($instSrc, "il('log_ssl_failed')") !== false, 'and when it cannot write');

section('there is no second, redundant mechanism');
/* This app already depends on .htaccess working (extensionless URLs, the data/
 * deny rule), so a PHP redirect would only ever duplicate it. */
foreach (['index.php', 'inc/bootstrap.php'] as $f) {
    $src = file_get_contents(TG_APP_ROOT . '/' . $f);
    ok(stripos($src, 'https://') === false || strpos($src, 'REQUEST_URI') === false
       || stripos($src, 'header(\'Location: https') === false,
       "$f does not also redirect to https in PHP");
}

section('the state is not duplicated in the options table');
/* Two copies could disagree — someone editing .htaccess over FTP is normal on
 * shared hosting. */
ok(db_val("SELECT value FROM options WHERE key = 'force_ssl'") === null,
   'there is no force_ssl option to fall out of step');

section('the strings exist in both languages');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['opt_force_ssl', 'opt_force_ssl_note', 'opt_force_ssl_failed',
          'opt_force_ssl_readonly', 'opt_force_ssl_need_https'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

section('the setting survives an update');
/* REPORTED FROM LIVE: forcing HTTPS switched itself off after every update,
 * silently. .htaccess ships with the release and is deliberately NOT protected
 * from the overlay — it also carries the rules keeping data/ out of the web,
 * and a release improving those has to be able to land. But the release copy
 * has no managed block in it, so overlaying wiped the admin's choice.
 *
 * Nothing reported it because the checkbox reads the FILE: it agreed with the
 * file and cheerfully said the setting was off. */
htaccess_ssl_set(true);
ok(htaccess_ssl_enabled() === true, 'fixture: the redirect is in place');

/* Exactly what the overlay does to this file. */
$upRelease = "# release .htaccess\nRewriteRule ^data(/|\$) - [F,L]\n";
file_put_contents($realHt, $upRelease);
ok(htaccess_ssl_enabled() === false, 'an overlay wipes it, which is the bug');

/* And what update_run() now does straight afterwards. */
$upWasOn = true;
if ($upWasOn && !htaccess_ssl_enabled()) htaccess_ssl_set(true);
ok(htaccess_ssl_enabled() === true, 'the redirect is put back');
/* BOTH, not one or the other: protecting the whole file would have kept the
 * setting while stranding every future .htaccess fix. */
ok(strpos((string)file_get_contents($realHt), 'RewriteRule ^data') !== false,
   "while the release's own rules still land");

/* It restores a choice; it never makes one. */
htaccess_ssl_set(false);
file_put_contents($realHt, $upRelease);
$upWasOn = false;
if ($upWasOn && !htaccess_ssl_enabled()) htaccess_ssl_set(true);
ok(htaccess_ssl_enabled() === false, 'somebody who had it switched off stays switched off');

/* Pinned in the updater itself, since the two lines above only model it. */
$upSrc = file_get_contents(TG_APP_ROOT . '/inc/update.php');
ok(strpos($upSrc, '$sslWasOn = htaccess_ssl_enabled();') !== false,
   'update_run() remembers the setting before overlaying');
ok(strpos($upSrc, 'if ($sslWasOn && !htaccess_ssl_enabled())') !== false,
   'and puts it back afterwards');
/* .htaccess must stay OUT of the protected list, or the restore would be
 * papering over a file that never changes. */
ok(strpos($upSrc, "'.htaccess'") === false, 'without simply excluding the file from updates');

/* Leave the real file exactly as found. */
file_put_contents($realHt, $backup);
ok(file_get_contents($realHt) === $backup, 'the suite restores .htaccess');

tg_result();
