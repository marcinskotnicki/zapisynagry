<?php
/* The admin help tab, and the small Markdown renderer behind it.
 *
 * The guide is kept as Markdown files rather than as language strings: it is a
 * long document with headings, lists and a contents list, and putting that
 * through t() would mean one enormous unreadable string per language that
 * nobody could review a change to. The cost of that choice is a renderer, and
 * this file is mostly about making sure the renderer is safe and that the
 * documents survive it.
 *
 * The renderer ESCAPES EVERY LINE before producing a single tag. The input is
 * trusted today (it ships with the app), but the guide is exactly the sort of
 * file somebody will later edit, paste into, or point at something else. */
require __DIR__ . '/harness.php';
tg_setup();
require_once TG_APP_ROOT . '/inc/markdown.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('hpadm@t.pl','x','HpAdmin',1)");
$hpAdmin = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_verified) VALUES ('hpmem@t.pl','x','HpMember',0,1)");
$hpMember = (int)db()->lastInsertId();

section('both guides ship, and in a folder that is actually deployed');
/* docs/ is deliberately never deployed (update_skipped_paths), so a guide left
 * there would be missing on every live site — which is precisely the bug this
 * check exists to prevent. */
foreach (['PIERWSZE-KROKI.md', 'GETTING-STARTED.md', 'DLA-GRACZY.md', 'FOR-PLAYERS.md'] as $hpDoc) {
    ok(is_file(TG_APP_ROOT . '/help/' . $hpDoc), $hpDoc . ' is in help/');
}
require_once TG_APP_ROOT . '/inc/update.php';
$hpSkipped = update_skipped_paths();
ok(!in_array('help', $hpSkipped, true), 'help/ is not on the updater\'s skip list');
ok(in_array('docs', $hpSkipped, true), 'while docs/ still is');

section('the renderer turns the guide into real markup');
$hpHtml = md_render(file_get_contents(TG_APP_ROOT . '/help/PIERWSZE-KROKI.md'));
foreach (['<h1 id=', '<h2 id=', '<ul>', '<ol>', '<blockquote>', '<pre><code>',
          '<strong>', '<code>', '<hr>'] as $hpFrag) {
    ok(strpos($hpHtml, $hpFrag) !== false, 'produces ' . $hpFrag);
}
ok(strpos($hpHtml, 'md-tasks') !== false, 'and renders the checklist as checkboxes');

section('the contents list actually goes somewhere');
/* Anchors are generated from the heading text, so a change to how they are
 * built silently breaks every link in the contents. Checked in BOTH languages
 * because the Polish one is the case that would break first: its headings are
 * full of diacritics, and a slug routine that strips them would leave every
 * link pointing at nothing. */
foreach (['PIERWSZE-KROKI.md', 'GETTING-STARTED.md', 'DLA-GRACZY.md', 'FOR-PLAYERS.md'] as $hpDoc) {
    $hpDocHtml = md_render(file_get_contents(TG_APP_ROOT . '/help/' . $hpDoc));
    preg_match_all('/<h[1-6] id="([^"]+)"/', $hpDocHtml, $hpIds);
    preg_match_all('/<a href="#([^"]+)"/', $hpDocHtml, $hpLinks);
    $hpBroken = array_diff(array_unique($hpLinks[1]), $hpIds[1]);
    ok(count($hpLinks[1]) >= 15, $hpDoc . ' has a contents list');
    ok($hpBroken === [], $hpDoc . ': every contents link reaches a heading');
}
ok(md_anchor('Zgoda RODO i polityka prywatności') === 'zgoda-rodo-i-polityka-prywatności',
   'diacritics are kept in anchors, not stripped');
/* One hyphen per whitespace CHARACTER, not per run — a dash in a heading is
 * stripped and leaves two spaces behind, which GitHub renders as two hyphens.
 * These files are read on GitHub too, so the anchors have to agree with it;
 * collapsing the run silently broke the contents links that contained one. */
ok(md_anchor('8. Glosowania — kiedy nie wiadomo') === '8-glosowania--kiedy-nie-wiadomo',
   'a stripped dash leaves a double hyphen, as GitHub produces');

section('nothing in a document can become markup by accident');
/* The one property worth being certain about. */
$hpEvil = md_render("A <script>alert(1)</script> line\n\n- <b>bold?</b>\n");
ok(strpos($hpEvil, '<script>') === false, 'a script tag does not survive');
ok(strpos($hpEvil, '&lt;script&gt;') !== false, 'it is shown as text');
ok(strpos($hpEvil, '<b>bold?</b>') === false, 'nor does raw HTML inside a list');

/* Links are the one place a document supplies a URL, so the scheme is checked:
 * javascript: and data: are left as plain text rather than made clickable. */
ok(strpos(md_render('[x](https://ok.example)'), '<a href="https://ok.example"') !== false,
   'https links work');
ok(strpos(md_render('[x](#anchor)'), '<a href="#anchor"') !== false, 'in-page anchors work');
foreach (['javascript:alert(1)', 'data:text/html,x'] as $hpBad) {
    ok(strpos(md_render('[x](' . $hpBad . ')'), '<a ') === false,
       'refuses to link ' . explode(':', $hpBad)[0] . ':');
}
/* An in-page anchor must NOT open a new tab — it is a jump within this page. */
ok(strpos(md_render('[x](#anchor)'), 'target=') === false, 'anchors do not open a new tab');
ok(strpos(md_render('[x](https://ok.example)'), 'rel="noopener"') !== false,
   'while external links do, safely');

section('formatting edge cases the guide relies on');
ok(strpos(md_render('a `*not italic*` b'), '<em>') === false,
   'a star inside code is not emphasis');
ok(strpos(md_render('**bold**'), '<strong>bold</strong>') !== false, 'bold works');
ok(strpos(md_render("```\n# not a heading\n```"), '<h1') === false,
   'a hash inside a code fence is not a heading');

section('emphasis survives a line break');
/* THE BUG THIS EXISTS FOR: inline formatting used to be applied one line at a
 * time, so bold that a wrapped paragraph split across two lines never matched —
 * readers saw the raw ** in the finished page. Worse, the orphaned halves then
 * paired with the next stray markers further down, switching bold on and off in
 * the wrong places. Blocks are formatted whole now. */
ok(strpos(md_render("switch on **Public event\narchive**. Then tabs appear."),
          '<strong>Public event' . "\n" . 'archive</strong>') !== false,
   'a paragraph formats as one block');
ok(strpos(md_render("- item with **bold\n  wrapped** inside"), '<strong>') !== false,
   'so does a wrapped list item');
ok(strpos(md_render("> quote with **bold\n> wrapped** inside"), '<strong>') !== false,
   'and a wrapped blockquote');
/* The real documents are the actual test: not one ** may reach the page. */
foreach (['PIERWSZE-KROKI.md', 'GETTING-STARTED.md', 'DLA-GRACZY.md', 'FOR-PLAYERS.md'] as $hpDoc) {
    ok(strpos(md_render(file_get_contents(TG_APP_ROOT . '/help/' . $hpDoc)), '**') === false,
       $hpDoc . ' renders with no leftover asterisks');
}
/* A lone pair of asterisks with nothing between them is not emphasis and must
 * be left alone rather than swallowed. */
ok(strpos(md_render('a ** b'), '**') !== false, 'a stray pair is left as text');

/* ITALIC HAD THE SAME FAULT as bold and needed the same fix — its pattern
 * excluded newlines, so a wrapped italic phrase showed its asterisks. */
ok(strpos(md_render("switches *first one* and *second one\nwrapped*."),
          '<em>second one' . "\n" . 'wrapped</em>') !== false,
   'italic spans a line break too');
foreach (['PIERWSZE-KROKI.md', 'GETTING-STARTED.md', 'DLA-GRACZY.md', 'FOR-PLAYERS.md'] as $hpDoc) {
    $hpRendered = md_render(file_get_contents(TG_APP_ROOT . '/help/' . $hpDoc));
    /* No single asterisk may reach the page either. Counted rather than
     * searched, because ** would satisfy a naive check for *. */
    ok(substr_count($hpRendered, '*') === 0, $hpDoc . ' has no leftover asterisks at all');
}
/* But a lone asterisk in ordinary prose is not emphasis and stays put. */
ok(strpos(md_render('2 * 3 = 6'), '2 * 3') !== false, 'arithmetic is not italicised');

section('the tab is in the panel, and only for admins');
$hpPanel = tg_get($hpAdmin, 'admin.php', ['tab' => 'help']);
ok(strpos($hpPanel, 'admin-help') !== false, 'an admin sees the guide');
/* Rendered INSIDE the panel, not as a bare document: the nav has to still be
 * there, or an admin who opens the guide has no way back. */
ok(strpos($hpPanel, 'tab=options') !== false, 'with the panel navigation still around it');
/* And it is the rendered document, not the raw file. */
ok(strpos($hpPanel, '## 1.') === false, 'the Markdown is rendered, not dumped');
ok(strpos($hpPanel, '<h2 id=') !== false, 'as real headings');
ok(strpos(tg_get($hpAdmin, 'admin.php', ['tab' => 'archive']), 'tab=help') !== false,
   'and the nav links to it from every other tab');
/* An ordinary member has no admin panel at all — admin.php calls
 * require_admin() before any tab is included, so there is nothing to forget. */
$hpDenied = tg_get($hpMember, 'admin.php', ['tab' => 'help']);
ok(strpos($hpDenied, 'admin-help') === false, 'a member cannot reach it');

section('the guide follows the language the panel is being read in');
tg_set_opt('default_language', 'en');
options_load();
$hpEn = tg_get($hpAdmin, 'admin.php', ['tab' => 'help']);
ok(strpos($hpEn, 'getting started') !== false || strpos($hpEn, 'Getting started') !== false
   || strpos($hpEn, 'The two addresses') !== false, 'English shows the English guide');
tg_set_opt('default_language', 'pl');
options_load();
$hpPl = tg_get($hpAdmin, 'admin.php', ['tab' => 'help']);
ok(strpos($hpPl, 'pierwsze kroki') !== false || strpos($hpPl, 'Adresy, które') !== false,
   'Polish shows the Polish one');

section('the guide shows the club\'s own address, not the example one');
/* An admin reading "go to https://yourclub.com/admin" has to translate it into
 * their own site every time. Showing their real address makes the guide
 * something they can copy straight out of. */
tg_set_opt('site_url', 'https://klubalfa.pl');
options_load();
$hpReal = tg_get($hpAdmin, 'admin.php', ['tab' => 'help']);
ok(strpos($hpReal, 'https://klubalfa.pl') !== false, 'the real address appears');
ok(strpos($hpReal, 'twojklub.pl') === false, 'the example one does not');
/* The admin panel line is the base plus a path, so substituting the host fixes
 * it too — that is why there is no separate rule for it. */
ok(strpos($hpReal, 'https://klubalfa.pl/admin') !== false, 'including the admin panel address');

section('and the same in the English guide');
tg_set_opt('default_language', 'en');
options_load();
$hpRealEn = tg_get($hpAdmin, 'admin.php', ['tab' => 'help']);
ok(strpos($hpRealEn, 'https://klubalfa.pl/admin') !== false, 'substituted there as well');
ok(strpos($hpRealEn, 'yourclub.com') === false, 'with its own example gone');
tg_set_opt('default_language', 'pl');
options_load();

section('a trailing slash does not produce a doubled one');
tg_set_opt('site_url', 'https://klubbeta.pl/');
options_load();
$hpSlash = tg_get($hpAdmin, 'admin.php', ['tab' => 'help']);
ok(strpos($hpSlash, 'https://klubbeta.pl/admin') !== false, 'the address joins cleanly');
ok(strpos($hpSlash, 'klubbeta.pl//admin') === false, 'no double slash');

section('with nothing configured, the examples stay');
/* A guide that says "yourclub.com" is mildly annoying; one that says
 * "go to /admin" with the host missing is broken. */
tg_set_opt('site_url', '');
options_load();
ok(strpos(tg_get($hpAdmin, 'admin.php', ['tab' => 'help']), 'twojklub.pl') !== false,
   'the example address is left in place');
ok(help_localise_urls('go to https://twojklub.pl now', 'not a url') === 'go to https://twojklub.pl now',
   'and a nonsense setting is ignored rather than pasted in');

section('the example addresses are load-bearing, so check they are still there');
/* The substitution matches these literal strings. Rename one in a guide without
 * updating HELP_EXAMPLE_URLS and the swap silently stops happening — which is
 * exactly the kind of breakage nobody notices for months. */
foreach ([['PIERWSZE-KROKI.md', 'https://twojklub.pl'],
          ['GETTING-STARTED.md', 'https://yourclub.com']] as [$hpFile, $hpUrl]) {
    ok(strpos(file_get_contents(TG_APP_ROOT . '/help/' . $hpFile), $hpUrl) !== false,
       $hpFile . ' still uses the address the code substitutes');
    ok(in_array($hpUrl, HELP_EXAMPLE_URLS, true), $hpUrl . ' is in the list the code replaces');
}

section('the help tab can be hidden without being switched off');
/* Decluttering, not a feature switch: a club that has finished setting up stops
 * seeing the link, but the guide is still there when somebody new takes over. */
ok(opt_bool('show_help_tab') === true, 'the tab is shown by default');
tg_set_opt('show_help_tab', '0');
options_load();
$hpHidden = tg_get($hpAdmin, 'admin.php', ['tab' => 'archive']);
ok(strpos($hpHidden, 'tab=help') === false, 'the nav link goes');
/* The page must still answer. Unlike chat or the club shelf, help is NOT
 * dropped from admin.php's whitelist — otherwise ?tab=help would silently land
 * on the events list and an admin would think the guide had been deleted. */
$hpStillThere = tg_get($hpAdmin, 'admin.php', ['tab' => 'help']);
ok(strpos($hpStillThere, 'admin-help') !== false, 'but the guide still opens directly');
ok(strpos($hpStillThere, '<h2 id=') !== false, 'fully rendered, not a stub');
tg_set_opt('show_help_tab', '1');
options_load();
ok(strpos(tg_get($hpAdmin, 'admin.php', ['tab' => 'archive']), 'tab=help') !== false,
   'and switching it back restores the link');

section('the friendly addresses for the guide');
/* /admin/help and /admin/pomoc bounce to the Help tab. Verified against a real
 * Apache when written; pinned here so the rule cannot be dropped or reshaped
 * without somebody noticing.
 *
 * TWO THINGS THIS RULE MUST GET RIGHT, both learned the hard way:
 *  - it REDIRECTS rather than serving admin.php at that path. A two-segment URL
 *    leaves the browser resolving every relative asset against /admin/, so the
 *    page would arrive completely unstyled.
 *  - the target is built from REQUEST_URI, not written literally. With the R
 *    flag a relative substitution resolves against the FILESYSTEM, and the
 *    server's real directory path lands in the Location header. Taking the part
 *    before /admin keeps it correct at the web root AND in a subfolder. */
$hpHt = file_get_contents(TG_APP_ROOT . '/.htaccess');
ok(strpos($hpHt, '^(.*)/admin/(help|pomoc)/?$') !== false, 'both spellings are matched');
ok(strpos($hpHt, '%1/admin.php?tab=help') !== false, 'the target is built from the request');
ok(preg_match('/RewriteRule \^ %1\/admin\.php\?tab=help \[R=302,L\]/', $hpHt) === 1,
   'as an external 302, not an internal rewrite');
/* A literal "admin.php?tab=help" as the substitution is the version that leaks
 * a filesystem path — make sure nobody "simplifies" it back to that. */
ok(strpos($hpHt, 'RewriteRule ^admin/(help|pomoc)/?$ admin.php') === false,
   'and not as the relative form that leaks the server path');

section('the players\' guide on the front page');
/* A different document from the admin one, for a different reader: somebody
 * signing up for a game, not somebody configuring the site. Off by default —
 * most clubs explain the board in person, and an unnecessary button in the top
 * bar costs every visitor a slot on a narrow screen. */
ok(opt_bool('show_help_front') === false, 'off by default');
ok(strpos(tg_get(0, 'index.php', []), 'help.php') === false, 'no button in the top bar');
/* And the page itself is not part of the site while it is off: a stale link or
 * a guess lands on the front page rather than on a document the club chose not
 * to offer. */
ok(strpos(tg_get(0, 'help.php', []), 'player-help') === false, 'and the page does not answer');

tg_set_opt('show_help_front', '1');
options_load();
ok(strpos(tg_get(0, 'index.php', []), 'help.php') !== false, 'switched on, the button appears');
$hpPlayer = tg_get(0, 'help.php', []);
ok(strpos($hpPlayer, 'player-help') !== false, 'and the page opens');
ok(strpos($hpPlayer, '<h2 id=') !== false, 'rendered, not dumped as Markdown');
/* OPEN TO EVERYONE on purpose: the people who most need "how do I sign up" are
 * exactly the ones without an account. */
ok(strpos($hpPlayer, 'Zapisz') !== false || strpos($hpPlayer, 'zapis') !== false,
   'a guest can read it');

section('it follows the reader\'s language, like the admin guide');
tg_set_opt('default_language', 'en');
options_load();
ok(strpos(tg_get(0, 'help.php', []), 'guide for players') !== false,
   'English readers get the English guide');
tg_set_opt('default_language', 'pl');
options_load();
ok(strpos(tg_get(0, 'help.php', []), 'poradnik dla graczy') !== false,
   'Polish readers get the Polish one');

section('the top-bar button has an icon like its neighbours');
/* The bar can be set to icons only. A link with no icon falls back to text,
 * which in that mode would be the one word among the symbols. */
ok(nav_icon_svg('help') !== '', 'there is a help icon');
tg_set_opt('header_button_style', 'icon');
options_load();
$hpIconBar = tg_get(0, 'index.php', []);
ok(strpos($hpIconBar, 'help.php') !== false, 'the button survives icon-only mode');
ok(strpos($hpIconBar, 'nav-icononly') !== false, 'as an icon');
tg_set_opt('header_button_style', 'both');
options_load();

section('the two help options read the same way round');
/* Neighbouring checkboxes that mean opposite things by the same tick is how an
 * admin switches off what they meant to switch on. Both are "show". */
$hpOptSrc = file_get_contents(TG_APP_ROOT . '/templates/light/admin_options.php');
ok(strpos($hpOptSrc, "toggle('show_help_tab')") !== false, 'the admin one is phrased as show');
ok(strpos($hpOptSrc, "toggle('show_help_front')") !== false, 'and so is the front-page one');
ok(strpos($hpOptSrc, 'hide_help_tab') === false, 'the old reversed wording is gone');

tg_result();
