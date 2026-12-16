<?php
/* "Sign in with Google" — optional, per club, strictly additive.
 *
 * The rule the whole feature answers to: email and password stays the main way
 * in and keeps working whatever this is set to. Not everyone has a Google
 * account, and a club that never touches this must see no change at all.
 *
 * The OAuth round trip itself cannot run here — there is no route to Google —
 * so the parts that decide WHO gets in are written as pure functions and
 * exercised directly. That is also where the security of the feature lives.
 */
require __DIR__ . '/harness.php';
require_once TG_APP_ROOT . '/inc/google.php';
tg_setup();

tg_set_opt('default_language', 'en');
tg_set_opt('registration_mode', 'registration');
tg_set_opt('send_emails', '1');
options_load();
$gEn = require TG_APP_ROOT . '/languages/en.php';

db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('gpw@t.pl',?,'GPassword')",
       [password_hash('secret123', PASSWORD_DEFAULT)]);
$gWithPw = (int)db()->lastInsertId();
db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('gonly@t.pl','','GOnly')");
$gOnly = (int)db()->lastInsertId();
db_run("INSERT INTO user_identities (user_id, provider, provider_uid, email) VALUES (?,'google','sub-only','gonly@t.pl')",
       [$gOnly]);
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('gadm@t.pl',?,'GAdmin',1)",
       [password_hash('adminpass', PASSWORD_DEFAULT)]);
$gAdmin = (int)db()->lastInsertId();

section('off unless switched on AND configured');
$gFresh = new PDO('sqlite::memory:');
$gFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($gFresh->query("SELECT value FROM options WHERE key='google_login'")->fetchColumn() === '0',
   'a fresh install has it off');

/* BOTH halves. The option is an intention; the credentials are whether it can
 * work. A club that ticks the box and stops must get no button, rather than
 * one that fails on click. */
tg_set_opt('google_login', '1');
tg_set_opt('google_client_id', '');
tg_set_opt('google_client_secret', '');
options_load();
ok(google_login_enabled() === false, 'switched on but unconfigured is not enabled');
tg_set_opt('google_client_id', 'test-client-id');
options_load();
ok(google_login_enabled() === false, 'nor with only half the credentials');
tg_set_opt('google_client_secret', 'test-client-secret');
options_load();
ok(google_login_enabled() === true, 'both present and switched on: enabled');
tg_set_opt('google_login', '0');
options_load();
ok(google_login_enabled() === false, 'and the switch alone still turns it off');
tg_set_opt('google_login', '1');
options_load();

section('the button appears only when it would work');
tg_set_opt('google_login', '0');
options_load();
ok(strpos(tg_get(0, 'login.php', []), 'google_auth.php') === false, 'no button while switched off');
tg_set_opt('google_login', '1');
tg_set_opt('google_client_secret', '');
options_load();
ok(strpos(tg_get(0, 'login.php', []), 'google_auth.php') === false, 'none while half-configured');
tg_set_opt('google_client_secret', 'test-client-secret');
options_load();
ok(strpos(tg_get(0, 'login.php', []), 'google_auth.php') !== false, 'and one once it is usable');
/* THE POINT OF THE WHOLE FEATURE BEING ADDITIVE. */
ok(strpos(tg_get(0, 'login.php', []), 'name="password"') !== false,
   'while the email and password form is untouched');
ok(auth_login('gpw@t.pl', 'secret123') === true, 'and a password login still works');

section('the register page offers it too');
/* The endpoint creates the account when no such address exists, so this really
 * is "register with Google" rather than a sign-in link on the wrong page. */
ok(strpos(tg_get(0, 'register.php', []), 'google_auth.php') !== false, 'the button is there');
ok(strpos(tg_get(0, 'register.php', []), 'name="password"') !== false,
   'while the ordinary registration form is untouched');
tg_set_opt('google_login', '0');
options_load();
ok(strpos(tg_get(0, 'register.php', []), 'google_auth.php') === false, 'and gone when switched off');
tg_set_opt('google_login', '1');
options_load();

section('a failed sign-in says so ON THE LOGIN PAGE');
/* REPORTED FROM LIVE: the message appeared later, on the front page beside the
 * newsletter box. google_auth.php has no screen of its own, so it flashes and
 * redirects here — but this page never read the flash, leaving it in the
 * session for whatever the visitor opened next to render. */
$gFlashSid = 'gflashsess';
tg_get(0, 'google_auth.php', ['code' => 'x', 'state' => 'not-the-one'], $gFlashSid);
$gLoginPage = tg_get(0, 'login.php', [], $gFlashSid);
ok(strpos($gLoginPage, htmlspecialchars($gEn['google_failed'], ENT_QUOTES, 'UTF-8')) !== false,
   'the error is shown on the login page itself');
ok(strpos($gLoginPage, 'msg-error') !== false, 'styled as an error');
/* Consumed, not merely displayed: leaving it would put it on the next page too. */
ok(strpos(tg_get(0, 'index.php', [], $gFlashSid), htmlspecialchars($gEn['google_failed'], ENT_QUOTES, 'UTF-8')) === false,
   'and not left over to surface somewhere else afterwards');

section('guest-only clubs have no member sign-in at all');
/* Same rule register.php follows, applied to the other door into the same
 * building: with no member accounts, there is nothing to sign in to. */
tg_set_opt('registration_mode', 'guest_only');
options_load();
ok(strlen(tg_get(0, 'google_auth.php', [])) === 0, 'the endpoint refuses and redirects');
tg_set_opt('registration_mode', 'registration');
options_load();

section('reading an identity out of a token');
/* Decoded WITHOUT verifying the signature, which is safe only because the
 * token was fetched from Google's own endpoint over HTTPS rather than accepted
 * from the browser. */
$gClaims = ['sub' => '11223344', 'email' => 'Someone@Gmail.com', 'email_verified' => true, 'name' => 'Some One'];
$gJwt = 'header.' . rtrim(strtr(base64_encode(json_encode($gClaims)), '+/', '-_'), '=') . '.signature';
$gRead = google_decode_id_token($gJwt);
ok(is_array($gRead) && $gRead['sub'] === '11223344', 'the payload is read back');
ok(google_decode_id_token('not-a-token') === null, 'a malformed token yields nothing');
ok(google_decode_id_token('') === null, 'and so does an empty one');
/* Base64url, not plain base64: the padding is stripped and two characters
 * differ, so a naive decode returns junk rather than failing loudly. */
ok(google_decode_id_token('h.' . rtrim(strtr(base64_encode('{"sub":"x"}'), '+/', '-_'), '=') . '.s')['sub'] === 'x',
   'unpadded base64url decodes correctly');

section('who may be linked to an existing account');
/* THE SECURITY OF THE FEATURE, in one pure function. */
ok(google_may_autolink(['is_admin' => 0], ['email_verified' => true]) === true,
   'an ordinary account with a verified address links');
/* Without the verified claim this reduces to "anyone who can make a provider
 * assert an address owns that account". */
ok(google_may_autolink(['is_admin' => 0], ['email_verified' => false]) === false,
   'an unverified address never links');
/* An admin account only when a club has said so. The default is that they link
 * it deliberately from inside their own session — the address is verified
 * either way, but an admin account is worth more than a member's. */
tg_set_opt('google_admin_autolink', '0');
options_load();
ok(google_may_autolink(['is_admin' => 1], ['email_verified' => true]) === false,
   'an admin account is not linked automatically by default');
ok(google_may_autolink(['is_admin' => 1], ['email_verified' => false]) === false, 'either way');
$gAdminFresh = new PDO('sqlite::memory:');
$gAdminFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
ok($gAdminFresh->query("SELECT value FROM options WHERE key='google_admin_autolink'")->fetchColumn() === '0',
   'and a fresh install has that switch off');

tg_set_opt('google_admin_autolink', '1');
options_load();
ok(google_may_autolink(['is_admin' => 1], ['email_verified' => true]) === true,
   'a club may switch it on');
/* THE LINE THAT IS NOT NEGOTIABLE, whatever the option says: without a
 * verified address there is nothing to weigh in the first place. */
ok(google_may_autolink(['is_admin' => 1], ['email_verified' => false]) === false,
   'but an unverified address is refused even then');
ok(google_may_autolink(['is_admin' => 0], ['email_verified' => false]) === false,
   'as it is for a member');
tg_set_opt('google_admin_autolink', '0');
options_load();

section('finding and recording a link');
ok((google_find_linked_user('sub-only')['id'] ?? 0) === $gOnly, 'a linked identity finds its account');
ok(google_find_linked_user('no-such-sub') === null, 'an unknown one finds nothing');
ok(google_find_linked_user('') === null, 'and an empty one does not match everything');
/* Keyed on (provider, uid), so signing in again does not pile up rows. */
google_link_identity($gWithPw, ['sub' => 'sub-new', 'email' => 'gpw@t.pl']);
google_link_identity($gWithPw, ['sub' => 'sub-new', 'email' => 'gpw@t.pl']);
ok((int)db_val("SELECT COUNT(*) FROM user_identities WHERE provider_uid = 'sub-new'") === 1,
   'linking twice records one row');
/* Both sign-in routes now reach the same account — which is the point. */
ok((google_find_linked_user('sub-new')['id'] ?? 0) === $gWithPw, 'and Google now reaches that account');
ok(auth_login('gpw@t.pl', 'secret123') === true, 'while its password still works too');

section('accounts with no password');
ok(user_has_password(db_one('SELECT * FROM users WHERE id = ?', [$gWithPw])) === true, 'a normal account has one');
ok(user_has_password(db_one('SELECT * FROM users WHERE id = ?', [$gOnly])) === false, 'a Google-only account does not');
/* '' rather than a NOT NULL change, because password_verify() against an empty
 * hash is always false — so the marker can never let anybody in, and no live
 * install needed its schema loosened. */
ok(password_verify('', '') === false && password_verify('anything', '') === false,
   'and an empty hash can never satisfy a login');

section('a passwordless member can set a first password');
/* Otherwise switching Google sign-in off would lock them out with no way back.
 * They are already authenticated by the session, which is what the
 * current-password check stands in for. */
$gPanel = tg_get($gOnly, 'user.php', []);
ok(strpos($gPanel, 'name="current_password"') === false, 'the form does not ask for one they do not have');
ok(strpos($gPanel, htmlspecialchars($gEn['google_set_password_hint'], ENT_QUOTES, 'UTF-8')) !== false,
   'and suggests setting one as a backup');
tg_page($gOnly, 'user.php', [], ['action' => 'password',
        'new_password' => 'brandnew123', 'new_password2' => 'brandnew123']);
ok(auth_login('gonly@t.pl', 'brandnew123') === true, 'and setting one works');

/* An account that HAS a password is unchanged: still asked for it. */
$gPanel2 = tg_get($gWithPw, 'user.php', []);
ok(strpos($gPanel2, 'name="current_password"') !== false, 'an ordinary account is still asked for its current one');
ok(strpos($gPanel2, htmlspecialchars($gEn['google_set_password_hint'], ENT_QUOTES, 'UTF-8')) === false,
   'and gets no suggestion it does not need');
/* And the check still bites there. */
tg_page($gWithPw, 'user.php', [], ['action' => 'password', 'current_password' => 'wrong',
        'new_password' => 'hacked12345', 'new_password2' => 'hacked12345']);
ok(auth_login('gpw@t.pl', 'hacked12345') === false, 'a wrong current password still refuses the change');

section('recovering a password that does not exist');
/* Told by EMAIL, not on screen: the page deliberately says the same thing
 * whether or not an address is registered, and "this one uses Google" would
 * tell a stranger it exists. */
db_run('DELETE FROM users WHERE id = ?', [$gOnly]);
db_run("INSERT INTO users (email, password_hash, display_name) VALUES ('gnopw@t.pl','','GNoPw')");
$gNoPw = (int)db()->lastInsertId();
db_run('DELETE FROM password_resets');
tg_page(0, 'recover.php', [], ['action' => 'request', 'email' => 'gnopw@t.pl']);
ok((int)db_val('SELECT COUNT(*) FROM password_resets WHERE user_id = ?', [$gNoPw]) === 0,
   'no reset token is issued for an account with no password');
/* A reset link would have SET one silently, turning "I forgot how to get in"
 * into a changed account. */
tg_page(0, 'recover.php', [], ['action' => 'request', 'email' => 'gpw@t.pl']);
ok((int)db_val('SELECT COUNT(*) FROM password_resets WHERE user_id = ?', [$gWithPw]) === 1,
   'while an ordinary account still gets one');

section('warning an admin before they lock people out');
db_run("INSERT INTO user_identities (user_id, provider, provider_uid) VALUES (?,'google','sub-nopw')", [$gNoPw]);
ok(google_only_user_count() === 1, 'members who could only get in through Google are counted');
$gOpts = tg_get($gAdmin, 'admin.php', ['tab' => 'options']);
ok(strpos($gOpts, 'sign in only with Google') !== false, 'and the options screen says so before switching it off');
/* Somebody with BOTH routes is not at risk and must not inflate the number. */
ok((int)db_val("SELECT COUNT(*) FROM user_identities WHERE user_id = ?", [$gWithPw]) === 1
   && google_only_user_count() === 1, 'a member who also has a password is not counted');
db_run("DELETE FROM user_identities WHERE provider_uid = 'sub-nopw'");
ok(strpos(tg_get($gAdmin, 'admin.php', ['tab' => 'options']), 'sign in only with Google') === false,
   'and nothing is said when nobody would be affected');

section('a stored secret survives the next save');
/* REPORTED FROM LIVE as "sign in with Google just fails". The cause was here,
 * not in the OAuth code: google_client_secret was listed in BOTH
 * $OPTION_SECRETS and $OPTION_VALUES. The secrets loop stored it correctly and
 * the plain-values loop then ran and overwrote it with the row of asterisks
 * the form echoes back for a stored credential.
 *
 * So it survived the save it was typed into and was destroyed by the NEXT one
 * — after which Google rejected every token exchange, and the only symptom was
 * the deliberately generic "could not sign in". */
$gSecFresh = new PDO('sqlite::memory:');
$gSecFresh->exec(file_get_contents(TG_APP_ROOT . '/database.sql'));
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('gsec@t.pl','x','GSec',1)");
$gSecAdmin = (int)db()->lastInsertId();

tg_page($gSecAdmin, 'admin.php', ['tab' => 'options'],
        ['action' => 'save', 'google_client_id' => 'the-id', 'google_client_secret' => 'the-real-secret']);
options_load();
ok(opt('google_client_secret') === 'the-real-secret', 'typing a secret stores it');

/* Re-save WITHOUT retyping it, exactly as the form resubmits: the masked value
 * is a real input value, not a placeholder attribute, so it comes back every
 * time. */
$gSecForm = tg_get($gSecAdmin, 'admin.php', ['tab' => 'options']);
preg_match('#name="google_client_secret"[^>]*value="([^"]*)"#', $gSecForm, $gSecM);
$gSecMask = $gSecM[1] ?? '';
ok($gSecMask !== '' && preg_match('/^\*+$/', $gSecMask) === 1, 'the form shows it masked');
tg_page($gSecAdmin, 'admin.php', ['tab' => 'options'],
        ['action' => 'save', 'google_client_id' => 'the-id', 'google_client_secret' => $gSecMask]);
options_load();
ok(opt('google_client_secret') === 'the-real-secret', 'and saving again does not overwrite it with the mask');

/* Clearing it deliberately must still work — the fix must not make the
 * credential unremovable. */
tg_page($gSecAdmin, 'admin.php', ['tab' => 'options'],
        ['action' => 'save', 'google_client_id' => 'the-id',
         'google_client_secret' => $gSecMask, 'google_client_secret__clear' => '1']);
options_load();
ok(opt('google_client_secret') === '', 'while the clear checkbox still empties it');

/* THE STRUCTURAL GUARD: no secret may appear in both lists. That overlap is
 * what caused this, and it would be just as invisible for the next one. */
$gSecSrc = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
$gSecCode = '';
foreach (token_get_all($gSecSrc) as $gSecTok) {
    if (is_array($gSecTok)) {
        if ($gSecTok[0] === T_COMMENT || $gSecTok[0] === T_DOC_COMMENT) continue;
        $gSecCode .= $gSecTok[1];
    } else {
        $gSecCode .= $gSecTok;
    }
}
preg_match('~\$OPTION_SECRETS\s*=\s*\[(.*?)\];~s', $gSecCode, $gSecA);
preg_match('~\$OPTION_VALUES\s*=\s*\[(.*?)\];~s', $gSecCode, $gSecB);
$gSecBoth = [];
foreach (['email_password', 'bgg_api_code', 'captcha_secret_key', 'google_client_secret'] as $gSecKey) {
    if (strpos($gSecA[1] ?? '', "'$gSecKey'") !== false
     && strpos($gSecB[1] ?? '', "'$gSecKey'") !== false) {
        $gSecBoth[] = $gSecKey;
    }
}
ok($gSecBoth === [], 'no credential is listed as both a secret and a plain value ('
   . implode(', ', $gSecBoth) . ')');

/* Put a secret back: this section deliberately cleared one, and the checks
 * below look at how a STORED credential is presented. */
tg_set_opt('google_client_secret', 'test-client-secret');
options_load();

section('the admin screen');
tg_set_opt('site_url', 'https://klub.example.org/zapisy');
options_load();
$gOpts2 = tg_get($gAdmin, 'admin.php', ['tab' => 'options']);
ok(strpos($gOpts2, 'name="google_login"') !== false, 'the toggle is there');
ok(strpos($gOpts2, 'name="google_client_id"') !== false, 'with the client id field');
/* Google matches redirect URIs literally — no wildcards, not even across
 * subdomains — so the admin needs the exact string, not a description. */
ok(strpos($gOpts2, 'https://klub.example.org/zapisy/google_auth.php') !== false,
   'and the exact redirect URI to register');
/* Masked like every other secret, with its own clear checkbox. */
ok(strpos($gOpts2, 'test-client-secret') === false, 'the client secret is never echoed back');
ok(strpos($gOpts2, 'google_client_secret__clear') !== false, 'and can be cleared');
$gSecrets = file_get_contents(TG_APP_ROOT . '/inc/admin/options.php');
ok(strpos($gSecrets, "'google_client_secret'") !== false, 'it is registered as a secret');

tg_result();
