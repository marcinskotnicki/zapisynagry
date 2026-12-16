<?php
/* inc/bgg.php's parsers are pure string -> array functions by design (see the
 * file's own header comment), specifically so they can be tested offline with
 * fixture XML rather than hitting the real API. bgg_search()/bgg_thing() are
 * NOT tested here for that reason: they touch the network, and
 * boardgamegeek.com isn't reachable from this environment anyway.
 *
 * The main thing under test: the second, authoritative expansion/promo filter
 * that runs on top of the search endpoint's own (well-known-unreliable)
 * excludesubtype filter. */
require __DIR__ . '/harness.php';
tg_setup();
require TG_APP_ROOT . '/inc/bgg.php';

/** A minimal /thing response for one item, with a given type attribute. */
function thing_fixture($id, $type, $name = 'Sample Game') {
    $typeAttr = $type !== null ? ' type="' . $type . '"' : '';
    return '<?xml version="1.0"?><items><item' . $typeAttr . ' id="' . $id . '">'
         . '<name type="primary" value="' . $name . '"/>'
         . '<thumbnail>https://example.test/thumb.jpg</thumbnail>'
         . '<image>https://example.test/image.jpg</image>'
         . '<playingtime value="90"/>'
         . '<minplayers value="2"/><maxplayers value="4"/>'
         . '<statistics><ratings><averageweight value="3.2"/></ratings></statistics>'
         . '</item></items>';
}

section('bgg_parse_thing extracts the type attribute');
$base = bgg_parse_thing(thing_fixture(1, 'boardgame'));
ok($base['type'] === 'boardgame', 'a plain game reports type=boardgame');
ok($base['name'] === 'Sample Game', 'and the rest of the parse still works');

$exp = bgg_parse_thing(thing_fixture(2, 'boardgameexpansion'));
ok($exp['type'] === 'boardgameexpansion', 'an expansion reports its real type');

$acc = bgg_parse_thing(thing_fixture(3, 'boardgameaccessory'));
ok($acc['type'] === 'boardgameaccessory', 'so does an accessory (where some promos are filed)');

$missing = bgg_parse_thing(thing_fixture(4, null));
ok($missing['type'] === '', 'a response with no type attribute at all parses as an empty string, not a crash');

section('bgg_is_non_game: the actual filtering rule');
/* This is the rule bgg_search() applies to every short-list result — pulled
 * into its own function specifically so it has one place to live and can be
 * checked directly against real parsed fixtures. */
ok(bgg_is_non_game($base) === false, 'a plain boardgame is kept');
ok(bgg_is_non_game($exp) === true, 'an expansion is dropped');
ok(bgg_is_non_game($acc) === true, 'an accessory is dropped');
ok(bgg_is_non_game($missing) === false,
   'an empty/unknown type is KEPT — no data to go on should not sink a real game');
ok(bgg_is_non_game(null) === false,
   'a failed /thing lookup (null) is also kept, for the same reason — one flaky ' .
   'request must not make an otherwise-real game vanish from the list');

section('the search endpoint filter is still requested as the first pass');
/* This does not touch the network — it only checks the URL bgg_search()
 * builds carries the documented (if imperfect) filter, which the code comments
 * are explicit about not fully trusting on its own. */
$src = file_get_contents(TG_APP_ROOT . '/inc/bgg.php');
ok(strpos($src, "type=boardgame&excludesubtype=boardgameexpansion") !== false,
   'the /search call still asks BGG to exclude expansions');
ok(strpos($src, 'bgg_is_non_game($detail)') !== false,
   'and bgg_search applies the second, authoritative filter on top of it');

section('the second pass only covers short result lists');
/* Documented, deliberate limitation: a long list has no per-item /thing call
 * to piggyback the filter on without hammering the API, so it is left as
 * whatever the (imperfect) search endpoint returned. */
ok(strpos($src, 'RESULT_IMAGE_LIMIT') !== false, 'the short/long split still exists');
ok(strpos($src, "no client-side filter can fix") !== false,
   'and the remaining gap (BGG-side mistagging on long lists, or a promo ' .
   'filed as a standalone game) is documented rather than silently accepted');

section('the installer requires the extension bgg.php actually depends on');
/* Found while writing these tests: bgg_parse_search()/bgg_parse_thing() have
 * always called simplexml_load_string(), but install.php never checked for
 * the extension — so a host without it wouldn't fail at install, it would
 * fatal the first time a visitor searched BGG. */
$installSrc = file_get_contents(TG_APP_ROOT . '/install.php');
ok(strpos($installSrc, "'simplexml'") !== false,
   'simplexml is in the installer\'s requirement check');
ok(function_exists('simplexml_load_string'),
   'and this environment actually has it (or the fixtures above could not have run)');

tg_result();
