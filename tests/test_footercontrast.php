<?php
/* Footer links must be readable on every theme.
 *
 * The footer sits on the PAGE background, but links take --primary, a colour
 * chosen for text on the cards. On several themes those are opposites — dark
 * ink on a dark board — and the links came out close to invisible: 1.05:1 on
 * schematic, where 1:1 is literally the same colour. Nobody notices in a code
 * review, because each colour is fine in the place it was designed for.
 *
 * So this measures it: the contrast of the colour the footer links actually get
 * against the theme's page background, for every theme, using the WCAG formula.
 * Colours are read from the stylesheets, following var() chains, so a theme
 * that re-points a variable is measured as it really renders. */
require __DIR__ . '/harness.php';
tg_setup();

/** Custom properties declared in :root and .tpl-* blocks; first one wins. */
function fc_vars($css) {
    $out = [];
    preg_match_all('/(:root|\.tpl-[a-z-]+)\s*\{([^}]*)\}/', $css, $blocks);
    foreach ($blocks[2] as $body) {
        preg_match_all('/(--[a-z0-9-]+)\s*:\s*([^;]+);/', $body, $m, PREG_SET_ORDER);
        foreach ($m as $d) if (!isset($out[$d[1]])) $out[$d[1]] = trim($d[2]);
    }
    return $out;
}
/** Follow var() references down to a literal colour. */
function fc_resolve($v, $vars, $depth = 0) {
    if ($v === null || $depth > 10) return null;
    if (preg_match('/^var\((--[a-z0-9-]+)(?:,\s*([^)]+))?\)$/', trim($v), $m)) {
        if (isset($vars[$m[1]])) return fc_resolve($vars[$m[1]], $vars, $depth + 1);
        return isset($m[2]) ? fc_resolve($m[2], $vars, $depth + 1) : null;
    }
    return trim($v);
}
/** #rgb / #rrggbb / rgb() as [r,g,b], or null. */
function fc_rgb($c) {
    if ($c === null) return null;
    if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $c, $m)) {
        $h = strlen($m[1]) === 3 ? preg_replace('/(.)/', '$1$1', $m[1]) : $m[1];
        return [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))];
    }
    if (preg_match('/^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/', $c, $m)) return [(int)$m[1], (int)$m[2], (int)$m[3]];
    return null;
}
/** WCAG relative luminance and contrast ratio. */
function fc_lum($rgb) {
    $ch = function ($v) { $v /= 255; return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4); };
    return 0.2126 * $ch($rgb[0]) + 0.7152 * $ch($rgb[1]) + 0.0722 * $ch($rgb[2]);
}
function fc_ratio($a, $b) {
    $la = fc_lum($a); $lb = fc_lum($b);
    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
}

$fcBase = fc_vars(file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css'));
$fcRatios = [];

section('every theme\'s footer links stand out from its page');
foreach (glob(TG_APP_ROOT . '/templates/*/css/style.css') as $fcFile) {
    $fcTheme = basename(dirname(dirname($fcFile)));
    $fcCss   = file_get_contents($fcFile);
    $fcVars  = array_merge($fcBase, fc_vars($fcCss));
    // A footer-specific colour if the theme sets one, else the base link colour.
    $fcLink = preg_match('/\.footer-(?:pages|calendar)[^{]*\ba\b[^{]*\{[^}]*?color:\s*([^;]+);/', $fcCss, $fm)
        ? fc_resolve($fm[1], $fcVars) : fc_resolve('var(--primary)', $fcVars);
    $fcA = fc_rgb($fcLink);
    $fcB = fc_rgb(fc_resolve('var(--bg)', $fcVars));
    if (!$fcA || !$fcB) { ok(false, $fcTheme . ': could not read its colours'); continue; }
    $fcRatios[$fcTheme] = $r = fc_ratio($fcA, $fcB);
    /* 3:1 is the floor for every theme — the WCAG minimum for anything a person
     * must be able to make out at all. Below it is what was reported: links you
     * cannot find. A few themes sit between 3 and 4.5 with their own brand link
     * colour; that is a separate, deliberate choice, and not what this guards. */
    ok($r >= 3.0, sprintf('%s: %.2f:1', $fcTheme, $r));
}

section('the themes that were fixed clear the full 4.5:1');
/* These four came in between 1.05:1 and 2.05:1. Each now uses a light colour
 * of its own on the footer, and should stay well clear of the line. */
foreach (['schematic', 'schematic-compact', 'corkboard', 'imperial', 'ironworks'] as $fcT) {
    ok(isset($fcRatios[$fcT]) && $fcRatios[$fcT] >= 4.5,
       sprintf('%s: %.2f:1', $fcT, $fcRatios[$fcT] ?? 0));
}

section('the measurement itself is right');
/* A contrast test that miscomputes is worse than none. Known values: black on
 * white is the maximum, 21:1; a colour against itself is exactly 1:1. */
ok(abs(fc_ratio([0, 0, 0], [255, 255, 255]) - 21.0) < 0.01, 'black on white is 21:1');
ok(abs(fc_ratio([120, 80, 40], [120, 80, 40]) - 1.0) < 0.001, 'a colour on itself is 1:1');
ok(fc_resolve('var(--a)', ['--a' => 'var(--b)', '--b' => '#123456']) === '#123456', 'var() chains are followed');

section('both footer lines are separated, not run together');
/* On a wide screen everything sits on one line, and the titles ran into one
 * another until they read as a single phrase. */
$fcBaseCss = file_get_contents(TG_APP_ROOT . '/templates/light/css/style.css');
ok(strpos($fcBaseCss, '.footer-pages > a + a::before') !== false, 'the page links have separators');
ok(strpos($fcBaseCss, '.footer-calendar > :nth-child(n+3)::before') !== false, 'and so do the calendar links');
/* The separator must not become part of the link: not underlined with it, and
 * not something you click. */
ok(preg_match('/::before\s*\{[^}]*display:\s*inline-block[^}]*pointer-events:\s*none/s', $fcBaseCss) === 1,
   'the separator is not underlined with the link, nor clickable');
/* Spaced by margin, since flex `gap` is ignored by older browsers — which is
 * exactly where "RegulaminPolityka prywatności" came from. */
ok(preg_match('/\.footer-pages\s*\{[^}]*\bgap:/s', $fcBaseCss) === 0, 'and not spaced by gap alone');

tg_result();
