<?php
/* Admin-set wording overrides.
 *
 * An admin can replace any language string from the Options screen, per
 * language, as `key = their text`. In ADVANCED options because it changes
 * wording site-wide — but only the wording: overrides are escaped on output
 * like every other string, so the worst a mistake does is show wrong words.
 *
 * The parser is pure, which is where most of this lives: what it REFUSES
 * matters more than what it accepts, because those refusals are what stop a
 * typo from breaking a page.
 */
require __DIR__ . '/harness.php';
tg_setup();

tg_set_opt('default_language', 'en');
options_load();
lang_load();
$loEn = require TG_APP_ROOT . '/languages/en.php';
$loPl = require TG_APP_ROOT . '/languages/pl.php';

section('parsing the field');
$loExisting = [
    'login'         => 'Log in',
    'greet'         => 'Hello %s',
    'counted'       => 'added %d, removed %d',
    'pct'           => '100%% full',
];
$loParsed = lang_parse_overrides(
      "# a comment line\n"
    . "login = Let me in\n"
    . "\n"
    . "greet = Welcome %s\n",
    $loExisting);
ok($loParsed === ['login' => 'Let me in', 'greet' => 'Welcome %s'], 'keys and values are read');
/* Split on the FIRST '=' only, so a value may contain one. */
ok(lang_parse_overrides('login = a = b', $loExisting)['login'] === 'a = b',
   'a value may itself contain an equals sign');
/* Whitespace around either side is the admin's formatting, not their text. */
ok(lang_parse_overrides("   login   =   spaced   ", $loExisting)['login'] === 'spaced',
   'and surrounding whitespace is trimmed');

section('what it refuses');
/* Each of these would otherwise be a broken page, so each is skipped and the
 * built-in wording kept. */
ok(!isset(lang_parse_overrides('nosuchkey = whatever', $loExisting)['nosuchkey']),
   'a key that does not exist does nothing');
ok(lang_parse_overrides('a line with no equals sign', $loExisting) === [],
   'a line with no equals sign is skipped');
ok(lang_parse_overrides('= orphan value', $loExisting) === [], 'so is one with no key');
ok(lang_parse_overrides('login =', $loExisting) === [], 'and one with no value');
ok(lang_parse_overrides("# login = commented out", $loExisting) === [], 'comments are ignored');
/* THE ONE THAT WOULD ACTUALLY CRASH: several strings are filled in with
 * vsprintf(), and an override that drops or adds a placeholder produces a PHP
 * error or a number in the wrong place. */
ok(!isset(lang_parse_overrides('counted = nothing numeric here', $loExisting)['counted']),
   'wording that drops a %-placeholder is refused');
ok(!isset(lang_parse_overrides('counted = %d %d %d too many', $loExisting)['counted']),
   'and so is wording that adds one');
ok(isset(lang_parse_overrides('counted = dodano %d, usunieto %d', $loExisting)['counted']),
   'while a matching count is accepted');
/* '%%' is an escaped literal per cent and consumes no argument — counting it
 * would refuse perfectly good wording. */
ok(lang_placeholder_count('100%% full') === 0, 'an escaped per cent is not a placeholder');
ok(isset(lang_parse_overrides('pct = pelne w 100%%', $loExisting)['pct']), 'so wording using one is accepted');
ok(lang_placeholder_count('%1$s and %2$s') === 2, 'positional placeholders are counted');

section('applied by t()');
opt_set('lang_override_en', "login = Let me in\nnosuchkey = ignored");
options_load();
ok(t('login') === 'Let me in', 'the override replaces the built-in wording');
ok(t('login_blocked') === $loEn['login_blocked'], 'a string not mentioned is untouched');
ok(t('nosuchkey') === 'nosuchkey', 'and an unknown key still falls back to itself');
ok(strpos(tg_get(0, 'login.php', []), 'Let me in') !== false, 'and a real page shows it');

/* Re-read when the text changes, not once per process: saving the field and
 * previewing another language both happen inside one request. */
opt_set('lang_override_en', 'login = Something else');
options_load();
ok(t('login') === 'Something else', 'changing the text takes effect');
opt_set('lang_override_en', '');
options_load();
ok(t('login') === $loEn['login'], 'and clearing it restores the original');

section('one language at a time');
opt_set('lang_override_en', 'login = Let me in');
options_load();
ok(t('login') === 'Let me in', 'the English override applies in English');
tg_set_opt('default_language', 'pl');
options_load();
lang_load();
ok(t('login') === $loPl['login'], 'and leaves Polish alone');
tg_set_opt('default_language', 'en');
options_load();
lang_load();

section('a mistake cannot break the page');
/* Escaped on output like any other string, so this is a typo problem rather
 * than an injection one — which is what makes the field safe to expose at all. */
opt_set('lang_override_en', 'login = <script>alert(1)</script>');
options_load();
$loHtml = tg_get(0, 'login.php', []);
ok(strpos($loHtml, '<script>alert(1)</script>') === false, 'HTML in an override is not injected');
ok(strpos($loHtml, '&lt;script&gt;') !== false, 'it is escaped like any other text');
opt_set('lang_override_en', '');
options_load();

section('the admin screen');
db_run("INSERT INTO users (email, password_hash, display_name, is_admin) VALUES ('lo@t.pl','x','LoAdmin',1)");
$loAdmin = (int)db()->lastInsertId();
$loOpts = tg_get($loAdmin, 'admin.php', ['tab' => 'options']);
/* One field per INSTALLED language, generated from lang_available() rather
 * than a fixed pl/en pair, so adding a language file adds its field. */
foreach (lang_available() as $loLang) {
    ok(strpos($loOpts, 'name="lang_override_' . $loLang . '"') !== false,
       "there is a field for $loLang");
    /* The keys are only discoverable by reading the file, so each field links
     * to the one it overrides. */
    ok(strpos($loOpts, 'languages/' . $loLang . '.php') !== false,
       "and a link to $loLang.php to find the keys in");
}
/* Advanced, not Appearance: it changes wording everywhere. */
ok(strpos($loOpts, 'field-lang_override_en') !== false, 'the field is rendered with its own class');

tg_result();
