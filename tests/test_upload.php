<?php
/* Images in the page editor, and the HTML view beside it.
 *
 * THE BUG: Trix shows an attached picture the moment you choose one, but that
 * preview is a blob living in the browser. Nothing was uploading it, so the
 * image looked placed and was gone the moment the page was saved. The editor's
 * contract is that you listen for trix-attachment-add and hand the attachment a
 * real URL; the endpoint tested here is the other half of that.
 *
 * Most of this file is about what the endpoint REFUSES, because an upload
 * endpoint is the one place a stranger can put a file on the server. */
require __DIR__ . '/harness.php';
tg_setup();
require_once TG_APP_ROOT . '/inc/images.php';

db_run("INSERT INTO users (email,password_hash,display_name,is_admin) VALUES ('upadm@t.pl','x','UpAdmin',1)");
$upAdmin = (int)db()->lastInsertId();
db_run("INSERT INTO users (email,password_hash,display_name,is_admin,is_verified) VALUES ('upmem@t.pl','x','UpMember',0,1)");
$upMember = (int)db()->lastInsertId();

/** A real PNG on disk, so the endpoint has something GD can actually decode. */
function up_make_png($w = 40, $h = 30) {
    $path = TG_TMP . '/up_' . bin2hex(random_bytes(4)) . '.png';
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 10, 120, 200));
    imagepng($im, $path);
    imagedestroy($im);
    return $path;
}

section('the picture is stored, and stored somewhere of its own');
/* /uploads, not /thumbnails: page illustrations and the game-picker's stock
 * images are different things, chosen in different places and cleared out on
 * different schedules. Mixing them makes both harder to manage. */
$upRel = thumb_process(up_make_png(), TG_APP_ROOT . '/uploads', 1200, 'uploads/', 'u_');
ok($upRel !== null, 'an image is accepted');
ok(strpos($upRel, 'uploads/') === 0, 'and lands in uploads/');
ok(is_file(TG_APP_ROOT . '/' . $upRel), 'the file is really there');

section('what arrives is never what is stored');
/* Re-encoded through GD, so the CONTENT decides the type. A PHP file with an
 * image extension cannot survive that — which is the whole point. */
ok(substr($upRel, -4) === '.jpg', 'everything comes out as a jpg');
$upEvil = TG_TMP . '/evil.jpg';
file_put_contents($upEvil, "<?php echo 'pwned'; ?>");
ok(thumb_process($upEvil, TG_APP_ROOT . '/uploads', 1200, 'uploads/', 'u_') === null,
   'a script with an image extension is refused');
/* The attacker-chosen filename is discarded entirely, so there is nothing to
 * escape and nothing to collide. */
ok(preg_match('#^uploads/u_[a-f0-9]{12}\.jpg$#', $upRel) === 1,
   'the stored name is random, not the one that was sent');

section('big pictures are shrunk, small ones left alone');
/* A club page does not need a phone-camera original, and a visitor on mobile
 * data should not pay for one. */
$upBigRel = thumb_process(up_make_png(2400, 1600), TG_APP_ROOT . '/uploads', 1200, 'uploads/', 'u_');
$upBigSize = getimagesize(TG_APP_ROOT . '/' . $upBigRel);
ok($upBigSize[0] === 1200, 'the long edge comes down to 1200');
ok($upBigSize[1] === 800, 'and the aspect ratio is kept');
$upSmallRel = thumb_process(up_make_png(60, 40), TG_APP_ROOT . '/uploads', 1200, 'uploads/', 'u_');
$upSmallSize = getimagesize(TG_APP_ROOT . '/' . $upSmallRel);
ok($upSmallSize[0] === 60, 'a small image is not blown up to fit');

section('the existing callers still put their files where they always did');
/* thumb_process() grew two arguments for this. Left at their defaults it must
 * behave exactly as before, or every game thumbnail moves. */
$upThumbRel = thumb_process(up_make_png(), TG_APP_ROOT . '/thumbnails', 600);
ok(strpos($upThumbRel, 'thumbnails/t_') === 0, 'thumbnails keep their folder and prefix');

section('only admins may upload at all');
$upSrc = file_get_contents(TG_APP_ROOT . '/upload_image.php');
ok(strpos($upSrc, 'is_admin()') !== false, 'the endpoint checks for an admin');
ok(strpos(tg_get($upMember, 'upload_image.php', []), 'forbidden') !== false,
   'a member is refused');
ok(strpos(tg_get(0, 'upload_image.php', []), 'forbidden') !== false,
   'and so is a guest');
/* POST only, behind the CSRF token, like every other state-changing endpoint. */
ok(strpos(tg_get($upAdmin, 'upload_image.php', []), 'post only') !== false,
   'a GET does nothing, even for an admin');
ok(strpos($upSrc, "hash_equals(csrf_token()") !== false, 'and the token is checked');

section('a size cap before anything is decoded');
/* GD allocates roughly width x height x 4 bytes to OPEN an image, so a
 * deliberately enormous file is a way to exhaust memory rather than to store
 * anything. The cap has to come first to be worth having. */
ok(strpos($upSrc, '8 * 1024 * 1024') !== false, 'there is a byte cap');
ok(strpos($upSrc, "upload_fail(413") !== false, 'and it answers "too large"');
ok(strpos($upSrc, '$file[\'size\']') < strpos($upSrc, 'thumb_process('),
   'checked BEFORE the image is opened');

section('uploads are served but never executed');
/* The directory has to be readable — they are pictures on a page. What must
 * never happen is one being run: a folder that accepts files and executes code
 * is the classic way a site is taken over. */
$upHt = TG_APP_ROOT . '/uploads/.htaccess';
ok(is_file($upHt), 'the uploads folder carries its own rules');
$upHtSrc = file_get_contents($upHt);
ok(strpos($upHtSrc, 'Require all denied') !== false, 'which deny something');
ok(preg_match('/FilesMatch[^>]*php/i', $upHtSrc) === 1, 'namely anything PHP-ish');
/* php_flag is fatal on a server without mod_php — most run PHP-FPM now — so it
 * must be guarded or it takes the whole site down with a 500. */
ok(strpos($upHtSrc, 'php_flag') === false
   || preg_match('/<IfModule mod_php[0-9]*\.c>\s*php_flag/s', $upHtSrc) === 1,
   'and php_flag, if used at all, is guarded by IfModule');

section('the editor is wired to actually use it');
$upTpl = file_get_contents(TG_APP_ROOT . '/templates/light/admin_texts.php');
ok(strpos($upTpl, 'data-upload-url="upload_image.php"') !== false, 'the editor knows where to post');
ok(strpos($upTpl, 'data-csrf=') !== false, 'and carries a token to post with');
$upJs = file_get_contents(TG_APP_ROOT . '/js/editor.js');
ok(strpos($upJs, 'trix-attachment-add') !== false, 'the missing listener now exists');
ok(strpos($upJs, 'setAttributes(') !== false, 'and hands the attachment a real url');
/* On failure the preview is REMOVED. Leaving it would recreate the original
 * bug one level along: a picture that looks placed but was never stored. */
ok(strpos($upJs, 'attachment.remove()') !== false, 'a failed upload takes its preview with it');

section('and the HTML view');
ok(strpos($upTpl, 'js-html-toggle') !== false, 'there is a toggle');
ok(strpos($upTpl, 'js-html-source') !== false, 'and somewhere to show the markup');
/* Hidden until the script un-hides it: with JavaScript off there is no editor
 * to toggle away from, and a button that does nothing is worse than none. */
ok(preg_match('/js-html-toggle[^>]*hidden/', $upTpl) === 1, 'hidden without JavaScript');
ok(strpos($upJs, 'toggle.hidden = false') !== false, 'and revealed by the script');
/* Whichever view is open must be the one that saves. */
ok(strpos($upJs, "addEventListener('submit'") !== false, 'the form copies the markup back on submit');
ok(strpos($upJs, 'editor.editor.loadHTML(') !== false,
   'and edited markup is loaded through the editor when switching back');

section('the script is only loaded where an editor exists');
/* It is ~200KB of Trix plus this; the rest of the panel has no rich text on it. */
$upShell = file_get_contents(TG_APP_ROOT . '/templates/light/admin_shell.php');
ok(preg_match('/needs_editor.*?editor\.js/s', $upShell) === 1, 'gated behind needs_editor');
ok(strpos($upShell, 'trix.min.js') < strpos($upShell, 'editor.js'),
   'and loaded after Trix, whose elements it attaches to');

section('images do not carry a filename-and-size caption');
/* Trix labels every attachment with its filename and size — useful for a
 * document you download, noise under a photo on a club page ("DSC_4471.jpg
 * 84 KB"). Hidden in both places the markup appears: the editor, and the
 * finished page. */
$upCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
foreach (['.trix-content .attachment__name', '.trix-content .attachment__size',
          '.custom-page-body .attachment__name', '.custom-page-body .attachment__size'] as $upSel) {
    ok(strpos($upCss, $upSel) !== false, 'hidden: ' . $upSel);
}
/* A caption somebody TYPED must still show — hiding the whole caption row would
 * silently discard their words. Trix marks those with its own class. */
ok(strpos($upCss, 'attachment__caption--edited') !== false,
   'a real caption is kept, matched on Trix\'s own marker');
ok(strpos($upCss, 'attachment__caption--edited') !== false
   && strpos($upCss, '.trix-content .attachment__caption:not') === false,
   'and the editor keeps its caption row, so captions can still be typed');
/* That class is Trix's, not something invented here — if it ever disappears
 * from the vendored file, this rule silently stops matching. */
ok(strpos(file_get_contents(TG_APP_ROOT . '/vendor/trix/trix.min.js'), '--edited') !== false,
   'and the marker really is one Trix emits');

tg_result();
