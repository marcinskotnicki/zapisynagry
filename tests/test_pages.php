<?php
/* Admin-written footer pages, and the free-HTML footer block.
 *
 * Both deliberately render UNESCAPED content, which is the unusual thing about
 * them: only an admin can write either, and formatting is the entire point.
 * The line that matters is where that stops — page TITLES are labels, not
 * markup, and are escaped wherever they appear.
 */
require __DIR__ . '/harness.php';
tg_setup();

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('adm@t.pl','x','Admin',1)");
$adminId = (int)db()->lastInsertId();

// A fresh install now starts with the privacy page (test_privacypage.php).
// These tests are about the menu mechanics, so: a site that deleted it.
tg_set_opt('privacy_page_seeded', '1');

section('a site without pages has neither');
$plain = tg_get(0, 'index.php', []);
ok(strpos($plain, 'footer-pages') === false, 'no footer menu when no pages exist');
ok(strpos($plain, 'footer_custom') === false, 'and no custom block when the option is empty');

section('the custom footer block renders the admin\'s HTML as written');
tg_set_opt('footer_custom_text', '<strong>&copy; Klub</strong> <a href="https://x.test">Sponsor</a>');
options_load();
$withFooter = tg_get(0, 'index.php', []);
ok(strpos($withFooter, '<div id="footer_custom">') !== false, 'it uses the requested id');
/* Unescaped on purpose — copyright lines and sponsor links need markup, and
 * only an admin can set this. Anyone who can edit it can already change every
 * other setting on the site. */
ok(strpos($withFooter, '<strong>&copy; Klub</strong>') !== false, 'HTML is rendered, not escaped');
ok(strpos($withFooter, 'href="https://x.test"') !== false, 'including links');
/* Position matters: it is the last thing on the page. */
ok(strpos($withFooter, 'footer_custom') > strpos($withFooter, 'bgg_logo'),
   'and it sits below the BGG logo');
ok(strpos($withFooter, 'name="footer_custom_text"') === false, 'the field itself is not on the public page');

$optScreen = tg_get($adminId, 'admin.php', ['tab' => 'options']);
ok(strpos($optScreen, 'name="footer_custom_text"') !== false, 'the field is on the Options screen');

section('an override copyright file wins over the base one');
/* Two files, one precedence: this is what lets a unified default notice ship
 * as inc/copyright.php while a site's own customisation lives in
 * inc/copyright_override.php and survives an update replacing the former. Both
 * are created and removed by the test itself, since neither ships with the
 * app — a real site drops one in, or not, and nothing is checked beyond
 * is_file(). */
$cpBase     = TG_APP_ROOT . '/inc/copyright.php';
$cpOverride = TG_APP_ROOT . '/inc/copyright_override.php';
$cpCleanup  = function () use ($cpBase, $cpOverride) {
    foreach ([$cpBase, $cpOverride] as $cpFile) if (is_file($cpFile)) unlink($cpFile);
};
$cpCleanup();
register_shutdown_function($cpCleanup);

ok(strpos(tg_get(0, 'index.php', []), 'footercopyright') === false,
   'neither file present, neither is emitted');

file_put_contents($cpBase, '<?php echo \'<div id="footercopyright">CpBaseText</div>\';');
ok(strpos(tg_get(0, 'index.php', []), 'CpBaseText') !== false, 'the base file alone is used');

file_put_contents($cpOverride, '<?php echo \'<div id="footercopyright">CpOverrideText</div>\';');
$cpBoth = tg_get(0, 'index.php', []);
ok(strpos($cpBoth, 'CpOverrideText') !== false, 'with both present, the override wins');
ok(strpos($cpBoth, 'CpBaseText') === false, 'and the base file is not also rendered');

unlink($cpBase);
ok(strpos(tg_get(0, 'index.php', []), 'CpOverrideText') !== false,
   'the override alone, with no base file, still renders');

$cpCleanup();
ok(strpos(tg_get(0, 'index.php', []), 'footercopyright') === false,
   'and cleanly falls back to nothing once both are removed');

section('pages appear in a footer menu above the logo');
tg_page($adminId, 'admin.php', ['tab' => 'texts'],
        ['action' => 'save', 'id' => 0, 'title' => 'Regulamin', 'body' => '<p>Tresc <b>regulaminu</b></p>']);
tg_page($adminId, 'admin.php', ['tab' => 'texts'],
        ['action' => 'save', 'id' => 0, 'title' => 'Kontakt', 'body' => '<p>Napisz</p>']);
ok((int)db_val('SELECT COUNT(*) FROM custom_pages') === 2, 'two pages exist');

$withMenu = tg_get(0, 'index.php', []);
ok(strpos($withMenu, 'footer-pages') !== false, 'the menu appears');
preg_match_all('/<a href="page\\.php\\?id=(\\d+)">([^<]*)<\\/a>/', $withMenu, $links, PREG_SET_ORDER);
ok(count($links) === 2, 'with one link per page');
ok(strpos($withMenu, 'footer-pages') < strpos($withMenu, 'bgg_logo'), 'above the BGG logo');
/* Wrapping and centred, since these sit at the very bottom and can take the
 * room they need. */
$menuCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(preg_match('/\\.footer-pages \\{[^}]*flex-wrap: wrap/s', $menuCss) === 1, 'the menu wraps');
ok(preg_match('/\\.footer-pages \\{[^}]*justify-content: center/s', $menuCss) === 1, 'and is centred');

section('a page renders its body as HTML but escapes its title');
$pageId = (int)db_val("SELECT id FROM custom_pages WHERE title = 'Regulamin'");
$pageOut = tg_get(0, 'page.php', ['id' => $pageId]);
ok(strpos($pageOut, '</html>') !== false, 'the page renders');
ok(strpos($pageOut, '<b>regulaminu</b>') !== false, 'the body keeps its markup');
ok(strpos($pageOut, '<h1>Regulamin</h1>') !== false, 'and the title is the heading');

/* THE boundary: a title is a link label and a <title>, so it is escaped even
 * though bodies are not. Without this, the one field an admin would never
 * think of as code becomes the one that injects it. */
tg_page($adminId, 'admin.php', ['tab' => 'texts'],
        ['action' => 'save', 'id' => 0, 'title' => '<script>alert(1)</script>', 'body' => 'ok']);
$menuAgain = tg_get(0, 'index.php', []);
ok(strpos($menuAgain, '<script>alert(1)</script>') === false, 'a title with a tag is escaped in the menu');
$evilId = (int)db_val("SELECT id FROM custom_pages WHERE body = 'ok'");
ok(strpos(tg_get(0, 'page.php', ['id' => $evilId]), '<script>alert(1)</script>') === false,
   'and on the page itself');
db_run('DELETE FROM custom_pages WHERE id = ' . (int)$evilId);

section('a link to a deleted page lands somewhere useful');
/* Bookmarks and print-outs outlive pages; the front page beats an error. */
ok(trim(tg_get(0, 'page.php', ['id' => 999999])) === '', 'an unknown id redirects');
ok(trim(tg_get(0, 'page.php', [])) === '', 'as does a missing one');

section('managing pages');
$listScreen = tg_get($adminId, 'admin.php', ['tab' => 'texts']);
ok(strpos($listScreen, 'Regulamin') !== false, 'the tab lists the pages');
/* The list stands alone: an editor that appears unasked reads as something the
 * admin is expected to fill in, which was confusing when just looking around. */
ok(strpos($listScreen, 'name="title"') === false, 'and shows no editor until one is asked for');
ok(strpos($listScreen, 'tab=texts&amp;new=1') !== false, 'offering a button to start one instead');

$newForm = tg_get($adminId, 'admin.php', ['tab' => 'texts', 'new' => 1]);
ok(strpos($newForm, 'name="title"') !== false, 'which opens a blank editor');
/* Reachable back out without the browser's back button — the cancel link used
 * to appear only when editing an existing page. */
ok(strpos($newForm, 'href="admin.php?tab=texts"') !== false, 'with a way back to the list');

/* Saving returns to the list; leaving an empty form open invites accidentally
 * creating a second page. */
$afterSave = tg_page($adminId, 'admin.php', ['tab' => 'texts', 'new' => 1],
                     ['action' => 'save', 'id' => 0, 'title' => 'Sprzatanie', 'body' => '<p>x</p>']);
ok(strpos($afterSave, 'name="title"') === false, 'saving closes the editor');
ok(strpos($afterSave, 'Sprzatanie') !== false, 'and the new page is in the list');
db_run("DELETE FROM custom_pages WHERE title = 'Sprzatanie'");

/* A bookmarked ?edit= for a page since deleted must not silently become a
 * "new page" form the admin never asked for. */
$stale = tg_get($adminId, 'admin.php', ['tab' => 'texts', 'edit' => 999999]);
ok(strpos($stale, 'name="title"') === false, 'a stale edit link falls back to the list');

/* Editing loads the page into the same form. */
$editScreen = tg_get($adminId, 'admin.php', ['tab' => 'texts', 'edit' => $pageId]);
ok(strpos($editScreen, 'value="Regulamin"') !== false, 'editing prefills the title');
ok(strpos($editScreen, 'Tresc') !== false, 'and the body');
tg_page($adminId, 'admin.php', ['tab' => 'texts'],
        ['action' => 'save', 'id' => $pageId, 'title' => 'Regulamin klubu', 'body' => '<i>nowe</i>']);
ok(db_val("SELECT title FROM custom_pages WHERE id = $pageId") === 'Regulamin klubu', 'saving updates it');
ok(db_val("SELECT body FROM custom_pages WHERE id = $pageId") === '<i>nowe</i>', 'body and all');
ok((int)db_val('SELECT COUNT(*) FROM custom_pages') === 2, 'without creating a duplicate');

/* Titles follow the app's usual free-text rule — they are labels people read. */
$before = (int)db_val('SELECT COUNT(*) FROM custom_pages');
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'save', 'id' => 0, 'title' => '...', 'body' => 'x']);
ok((int)db_val('SELECT COUNT(*) FROM custom_pages') === $before, 'a punctuation-only title is refused');

section('menu order');
db_run('DELETE FROM custom_pages');
foreach (['Aaa', 'Bbb', 'Ccc'] as $tt) {
    tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'save', 'id' => 0, 'title' => $tt, 'body' => 'x']);
}
$orderOf = function () {
    return implode(',', array_column(
        db_all('SELECT title FROM custom_pages ORDER BY sort_order, id'), 'title'));
};
/* New pages land at the end, so adding one never reshuffles an order the admin
 * has already arranged. */
ok($orderOf() === 'Aaa,Bbb,Ccc', 'pages start in the order they were created');

$bbb = (int)db_val("SELECT id FROM custom_pages WHERE title = 'Bbb'");
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'move', 'id' => $bbb, 'dir' => 'up']);
ok($orderOf() === 'Bbb,Aaa,Ccc', 'moving up swaps with the page above');
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'move', 'id' => $bbb, 'dir' => 'down']);
ok($orderOf() === 'Aaa,Bbb,Ccc', 'and down swaps back');
/* The ends are no-ops rather than errors. */
$first = (int)db_val('SELECT id FROM custom_pages ORDER BY sort_order, id LIMIT 1');
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'move', 'id' => $first, 'dir' => 'up']);
ok($orderOf() === 'Aaa,Bbb,Ccc', 'moving the first page up does nothing');
$last = (int)db_val('SELECT id FROM custom_pages ORDER BY sort_order DESC, id DESC LIMIT 1');
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'move', 'id' => $last, 'dir' => 'down']);
ok($orderOf() === 'Aaa,Bbb,Ccc', 'and the last page down likewise');

/* The footer follows that order, not the insert order. */
preg_match_all('/<a href="page\\.php\\?id=\\d+">([^<]*)<\\/a>/', tg_get(0, 'index.php', []), $menuOrder);
ok($menuOrder[1] === ['Aaa', 'Bbb', 'Ccc'], 'the footer menu uses the arranged order');

section('deleting a page removes its footer link');
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'delete', 'id' => $bbb]);
ok((int)db_val("SELECT COUNT(*) FROM custom_pages WHERE id = $bbb") === 0, 'the page is gone');
ok(strpos(tg_get(0, 'index.php', []), 'Bbb') === false, 'and so is its link');
/* Removing every page hides the menu again. */
db_run('DELETE FROM custom_pages');
ok(strpos(tg_get(0, 'index.php', []), 'footer-pages') === false, 'with none left, the menu disappears');

section('page changes are audited');
foreach (['page_add', 'page_edit', 'page_delete'] as $act) {
    ok((int)db_val('SELECT COUNT(*) FROM logs WHERE action = ?', [$act]) > 0, "$act is logged");
}

section('the tab and its strings exist');
ok(strpos(tg_get($adminId, 'admin.php', ['tab' => 'options']), 'tab=texts') !== false,
   'the Pages tab is in the admin nav');
$pl = require TG_APP_ROOT . '/languages/pl.php';
$en = require TG_APP_ROOT . '/languages/en.php';
foreach (['tab_texts', 'texts_title', 'texts_intro', 'texts_none', 'texts_page_title',
          'texts_page_body', 'texts_page_body_note', 'texts_new_page', 'texts_edit_page',
          'texts_saved', 'texts_deleted', 'texts_moved', 'texts_delete_confirm',
          'texts_title_required', 'opt_footer_custom_text', 'opt_footer_custom_text_note'] as $k) {
    ok(!empty($pl[$k]) && !empty($en[$k]), "'$k' is defined in pl and en");
}

section('the rich-text editor is wired to the same field');
/* Trix edits a HIDDEN input and writes HTML into it, so nothing about storage
 * or rendering changes — the controller still reads $_POST['body']. */
/* Fetched with the editor OPEN — the bare list no longer contains a form. */
$texts = tg_get($adminId, 'admin.php', ['tab' => 'texts', 'new' => 1]);
ok(strpos($texts, '<trix-editor input="page_body"') !== false, 'the editor is attached to the body field');
ok(strpos($texts, 'id="page_body" name="body"') !== false, 'which is still a plain form input named body');
/* Order matters: Trix looks the input up by id when it upgrades, so the input
 * has to exist first. */
ok(strpos($texts, 'id="page_body"') < strpos($texts, '<trix-editor'),
   'and the input precedes the editor element that names it');

section('the editor is vendored, not fetched from a CDN');
/* The app is FTP-deployed onto shared hosting with no build step; a club's
 * admin panel should not stop working because a third party is unreachable. */
foreach (['vendor/trix/trix.min.js', 'vendor/trix/trix.css', 'vendor/trix/LICENSE'] as $f) {
    ok(is_file(TG_APP_ROOT . '/' . $f), "$f ships with the app");
}
ok(strpos($texts, 'vendor/trix/trix.min.js') !== false, 'and is loaded from there');
ok(strpos($texts, '//cdn') === false && strpos($texts, 'unpkg') === false,
   'with no external script on the page');
/* MIT, and the licence travels with the code. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/vendor/trix/LICENSE'), 'Permission is hereby granted') !== false,
   'the licence text is included');

section('it loads only where the editor is actually on screen');
/* ~200KB of JS. Narrower than "the Pages tab": the bare list has no editor on
 * it either, so the assets follow the FORM rather than the tab. */
foreach (['options', 'users', 'archive', 'logs'] as $otherTab) {
    ok(strpos(tg_get($adminId, 'admin.php', ['tab' => $otherTab]), 'vendor/trix') === false,
       "the $otherTab tab does not load it");
}
ok(strpos(tg_get($adminId, 'admin.php', ['tab' => 'texts']), 'vendor/trix') === false,
   'nor does the page list itself');
ok(strpos(tg_get($adminId, 'admin.php', ['tab' => 'texts', 'new' => 1]), 'vendor/trix') !== false,
   'while the new-page form does');
/* Created here rather than relying on one surviving from an earlier section —
 * a previous section clears the table. */
db_run("INSERT INTO custom_pages (title, body) VALUES ('Do edycji', '<p>x</p>')");
$anyPage = (int)db()->lastInsertId();
ok(strpos(tg_get($adminId, 'admin.php', ['tab' => 'texts', 'edit' => $anyPage]), 'vendor/trix') !== false,
   'and so does the edit form');
db_run('DELETE FROM custom_pages WHERE id = ' . (int)$anyPage);

section('rich markup survives the whole round trip');
tg_page($adminId, 'admin.php', ['tab' => 'texts'], ['action' => 'save', 'id' => 0,
        'title' => 'Bogata', 'body' => '<h2>Naglowek</h2><ul><li>Punkt</li></ul><p><strong>Grubo</strong></p>']);
$richId = (int)db_val("SELECT id FROM custom_pages WHERE title = 'Bogata'");
$richOut = tg_get(0, 'page.php', ['id' => $richId]);
foreach (['<h2>Naglowek</h2>', '<li>Punkt</li>', '<strong>Grubo</strong>'] as $frag) {
    ok(strpos($richOut, $frag) !== false, "the page keeps " . $frag);
}
/* Re-opening for edit must hand the editor back the same HTML — escaped into
 * the attribute, which the browser decodes. */
$reopen = tg_get($adminId, 'admin.php', ['tab' => 'texts', 'edit' => $richId]);
ok(strpos($reopen, '&lt;h2&gt;Naglowek&lt;/h2&gt;') !== false,
   'and editing prefills it, escaped into the value attribute');
db_run('DELETE FROM custom_pages WHERE id = ' . (int)$richId);

section('the editor keeps its own colours, whatever the theme');
/* Trix ships black SVG icons and assumes a light page. On the dark themes they
 * were black-on-dark and effectively invisible, so the editor is pinned to a
 * fixed light palette with literal colours rather than theme variables — the
 * whole point is NOT to follow the theme here. */
$trixCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
/* Scan the trix- rules SPECIFICALLY, not everything after them: other rules
 * live further down the file and would make this pass or fail for reasons
 * that have nothing to do with the editor. */
preg_match_all('/(^|\})\s*(trix-[^{}]*)\{([^}]*)\}/m', $trixCss, $trixRules, PREG_SET_ORDER);
ok(count($trixRules) >= 8, 'the editor rules were found (' . count($trixRules) . ')');
$themed = [];
foreach ($trixRules as $rule) {
    if (strpos($rule[3], 'var(--') !== false) $themed[] = trim($rule[2]);
}
ok(count($themed) === 0,
   'no theme variable is used in the editor styling (' . implode('; ', $themed) . ')');
ok(preg_match('/trix-editor \{[^}]*background: #ffffff/s', $trixCss) === 1, 'the writing area is white');
ok(preg_match('/trix-toolbar, trix-editor \{[^}]*color: #16181d/s', $trixCss) === 1, 'with near-black text');
ok(preg_match('/trix-toolbar \.trix-button \{[^}]*background: #f4f5f7/s', $trixCss) === 1,
   'and the toolbar buttons carry a light background of their own');
/* Otherwise a dark theme's form controls would show through the dialog. */
ok(preg_match('/trix-toolbar \.trix-dialog \{[^}]*background: #ffffff/s', $trixCss) === 1,
   'the link dialog is pinned too');
ok(preg_match('/trix-toolbar \.trix-input--dialog \{[^}]*background: #ffffff/s', $trixCss) === 1,
   'including its input');

/* Contrast, computed rather than eyeballed — this whole change exists because
 * something was unreadable. */
$ratio = function ($hexA, $hexB) {
    $lum = function ($h) {
        $c = array_map(function ($v) {
            $v /= 255;
            return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
        }, [hexdec(substr($h, 1, 2)), hexdec(substr($h, 3, 2)), hexdec(substr($h, 5, 2))]);
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    };
    $l1 = $lum($hexA); $l2 = $lum($hexB);
    if ($l1 < $l2) { $t = $l1; $l1 = $l2; $l2 = $t; }
    return ($l1 + 0.05) / ($l2 + 0.05);
};
ok($ratio('#16181d', '#ffffff') >= 4.5, 'text on the writing area is readable');
ok($ratio('#16181d', '#f4f5f7') >= 4.5, 'button labels are readable');
/* The icons are black SVGs supplied by Trix, so the button background is what
 * decides whether they can be seen at all. */
ok($ratio('#000000', '#f4f5f7') >= 4.5, 'and the black toolbar icons stand out on it');
ok($ratio('#000000', '#d3d7de') >= 4.5, 'including on an active button');

tg_result();
