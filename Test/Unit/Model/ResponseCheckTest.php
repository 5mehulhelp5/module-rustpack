<?php
declare(strict_types=1);

/**
 * Standalone check of the final-response check in Model/ResponseCheck.php (no PHPUnit, no Magento
 * needed): a storefront page as the module writes it, then the same page changed the ways other
 * code can change it. Also times the check on a page of realistic size.
 *   php app/code/Storeframe/Rustpack/Test/Unit/Model/ResponseCheckTest.php
 * Exit code 0 when every case passes, 1 otherwise.
 */

use Storeframe\Rustpack\Model\ResponseCheck;

require_once __DIR__ . '/../../../Model/ResponseCheck.php';

$failures = 0;
$checks = 0;
$check = static function (string $name, mixed $expected, mixed $actual) use (&$failures, &$checks): void {
    $checks++;
    if ($expected !== $actual) {
        $failures++;
        fwrite(STDERR, sprintf("FAIL %s\n  expected %s\n  actual   %s\n", $name, var_export($expected, true), var_export($actual, true)));
    }
};

const BASE = 'https://shop.test/static/version7/frontend/Acme/store/en_US/';
const RJS = 'requirejs/require.min.js';
const FALLBACK = 'Storeframe_Rustpack/js/fallback.min.js';
const CONFIG = 'requirejs-config.min.js';
const BUNDLES = ['rustpack/core.aaaa' => ['jquery', 'underscore', 'text!ui/template/a.html'], 'rustpack/page_one.bbbb' => ['one/a', 'one/b']];

$json = json_encode(['bundles' => BUNDLES, 'paths' => (object) [], 'ctx' => 'frontend/Acme/store/en_US', 'g' => 1],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
$inline = '(function(d){var r=window.require;if(!r||typeof r!=="object"||typeof window.requirejs!=="undefined"){return;}'
    . 'var b=r.bundles||{};for(var k in d.bundles){b[k]=d.bundles[k];}r.bundles=b;window.__rustpack=d;})(' . $json . ');';

/** The parts of the page, by name, in the order Magento prints them. */
$parts = [
    'var' => '<script>var BASE_URL = "https://shop.test/"; var require = {"baseUrl": "' . BASE . '"};</script>',
    'bundles' => '<script data-rustpack="bundles">' . $inline . '</script>',
    'css' => '<link rel="stylesheet" href="' . BASE . 'css/styles.min.css"/>',
    'requirejs' => '<script type="text/javascript" src="' . BASE . RJS . '"></script>',
    'fallback' => '<script type="text/javascript" src="' . BASE . FALLBACK . '" data-rustpack="fallback"></script>',
    'resolver' => '<script type="text/javascript" src="' . BASE . 'requirejs-min-resolver.min.js"></script>',
    'mixins' => '<script type="text/javascript" src="' . BASE . 'mage/requirejs/mixins.min.js"></script>',
    'config' => '<script type="text/javascript" src="' . BASE . CONFIG . '"></script>',
];
/** A whole page from the parts; $change maps a part name to its replacement, 'head+' and 'body+' add markup. */
$pageOf = static function (array $change = []) use ($parts): string {
    $head = '';
    foreach ($parts as $name => $html) {
        $head .= ($change[$name] ?? $html) . "\n";
    }
    return "<!doctype html>\n<html lang=\"en\"><head>\n<meta charset=\"utf-8\"/><title>A page with a <script> in its title</title>\n"
        . '<!-- a comment with <script data-rustpack="bundles">x</script> inside -->' . "\n"
        . '<style>.x::after{content:"<script>"}</style>' . "\n" . $head . ($change['head+'] ?? '') . "</head>\n<body>\n"
        . '<textarea><script data-rustpack="bundles">not a script</script></textarea>' . "\n"
        . '<script type="text/x-magento-init">{"*": {"one/a": {"bundles": {"k": 1}}}}</script>' . "\n"
        . ($change['body+'] ?? '') . "<p>content</p></body></html>\n";
};
$rc = new ResponseCheck();
$problem = static fn(string $html): ?string => $rc->problem($html, BUNDLES, RJS, FALLBACK, CONFIG);

// --- the tokenizer: script elements only, comments and text-only elements are not markup
$t = $rc->scripts($pageOf());
$check('tokenizer: seven head scripts and one data block', 8, count($t['scripts']));
$check('tokenizer: attributes', ['type' => 'text/javascript', 'src' => BASE . FALLBACK, 'data-rustpack' => 'fallback'], $t['scripts'][3]['attrs']);
$check('tokenizer: inline text', true, str_starts_with($t['scripts'][1]['text'], '(function(d){'));
$check('tokenizer: head end found', true, $t['headEnd'] > $t['scripts'][6]['end']);
$odd = $rc->scripts('<SCRIPT  SRC=a.js data-x = \'1\' async></SCRIPT><script src="b.js?v=1&amp;w=2"/>var x = "</scr" + "ipt>";</script><script>unclosed');
$check('tokenizer: upper case, unquoted, single quoted, no value', ['src' => 'a.js', 'data-x' => '1', 'async' => ''], $odd['scripts'][0]['attrs']);
$check('tokenizer: entities decoded, a slash before > does not close a script', ['b.js?v=1&w=2', 'var x = "</scr" + "ipt>";'], [$odd['scripts'][1]['attrs']['src'], $odd['scripts'][1]['text']]);
$check('tokenizer: an unclosed script runs to the end', [3, 'unclosed'], [count($odd['scripts']), $odd['scripts'][2]['text'] ?? null]);
$check('tokenizer: no head end', -1, $odd['headEnd']);
$check('tokenizer: an unclosed comment hides the rest', 0, count($rc->scripts('<!-- <script>a</script>')['scripts']));

// --- the page as written: no problem
$check('intact page', null, $problem($pageOf()));
$check('intact page, script type written out', null, $problem($pageOf(['bundles' => '<script type="text/javascript" data-rustpack="bundles">' . $inline . '</script>'])));
$check('intact page, a nonce added to the tags', null, $problem(str_replace('<script', '<script nonce="abc123"', $pageOf())));
$check('intact page, whitespace added inside the JSON', null, $problem($pageOf(['bundles' => '<script data-rustpack="bundles">' . str_replace(['":', ',"'], ['" : ', ', "'], $inline) . '</script>'])));
$check('intact page, query string on the files', null, $problem(str_replace('.min.js"', '.min.js?v=3"', $pageOf())));

// --- the marker
$check('marker stripped', 'marker-stripped', $problem($pageOf(['bundles' => '<script>' . $inline . '</script>'])));
$check('bundles script removed', 'marker-stripped', $problem($pageOf(['bundles' => ''])));
$check('marker twice', 'marker-duplicated', $problem($pageOf(['body+' => $parts['bundles']])));
$check('only the copy in a comment and in a textarea is left', 'marker-stripped', $problem($pageOf(['bundles' => ''])));

// --- still a classic inline script
$check('made a template', 'not-classic', $problem($pageOf(['bundles' => '<script type="text/x-magento-template" data-rustpack="bundles">' . $inline . '</script>'])));
$check('made a module', 'not-classic', $problem($pageOf(['bundles' => '<script type="module" data-rustpack="bundles">' . $inline . '</script>'])));
$check('moved into a file', 'not-classic', $problem($pageOf(['bundles' => '<script src="' . BASE . 'merged.js" data-rustpack="bundles"></script>'])));

// --- the bundles map
$other = str_replace('"one/b"', '"one/c"', $inline);
$check('an id changed', 'bundles-changed', $problem($pageOf(['bundles' => '<script data-rustpack="bundles">' . $other . '</script>'])));
$check('keys unquoted by a minifier', 'bundles-changed', $problem($pageOf(['bundles' => '<script data-rustpack="bundles">' . str_replace('"bundles":', 'bundles:', $inline) . '</script>'])));
$check('content emptied', 'bundles-changed', $problem($pageOf(['bundles' => '<script data-rustpack="bundles"></script>'])));
$check('cut off inside the JSON', 'bundles-changed', $problem($pageOf(['bundles' => '<script data-rustpack="bundles">' . substr($inline, 0, (int) strpos($inline, '"one/b"')) . '</script>'])));
$reordered = json_encode(['bundles' => array_reverse(BUNDLES, true), 'ctx' => 'x'], JSON_UNESCAPED_SLASHES);
$check('same map in another key order', null, $problem($pageOf(['bundles' => '<script data-rustpack="bundles">var require=window.require;(function(d){})(' . $reordered . ');</script>'])));

// --- the cut around the map copes with braces, quotes and backslashes inside ids
$odd = ['rustpack/core.aaaa' => ['a}b', 'c{d', 'e"f', 'g\\', 'h\\"}', ''], 'k}"' => ['{']];
$oddJson = json_encode(['bundles' => $odd, 'ctx' => '}{"'], JSON_UNESCAPED_SLASHES);
$oddPage = $pageOf(['bundles' => '<script data-rustpack="bundles">(function(d){})(' . $oddJson . ');</script>']);
$check('odd characters in the map: equal', null, $rc->problem($oddPage, $odd, RJS, FALLBACK, CONFIG));
$check('odd characters in the map: a difference is still seen', 'bundles-changed', $rc->problem($oddPage, ['k}"' => ['{']] + $odd + ['x' => []], RJS, FALLBACK, CONFIG));
$check('a string that never closes', 'bundles-changed', $problem($pageOf(['bundles' => '<script data-rustpack="bundles">x({"bundles":{"a":["b\\"]}})</script>'])));

// --- order: var require, bundles, require.js, fallback.js, config
$check('require.js gone', 'requirejs-missing', $problem($pageOf(['requirejs' => '<script src="' . BASE . 'merged-abc.js"></script>'])));
$check('bundles behind require.js', 'bundles-after-requirejs', $problem($pageOf(['bundles' => '', 'css' => $parts['requirejs'], 'requirejs' => $parts['bundles']])));
$check('var require gone', 'require-var-missing', $problem($pageOf(['var' => '<script>var BASE_URL = "https://shop.test/";</script>'])));
$check('var require behind the bundles script', 'require-var-missing', $problem($pageOf(['var' => '', 'css' => $parts['var']])));
$check('var require prefixed by other code', null, $problem($pageOf(['var' => '<script>var isSomePage = true; var require = {"baseUrl": "' . BASE . '"};</script>'])));
$check('var require in a data block only', 'require-var-missing', $problem($pageOf(['var' => '<script type="text/template">var require = {};</script>'])));
$check('fallback.js gone', 'fallback-missing', $problem($pageOf(['fallback' => ''])));
$check('fallback.js found by its file when its marker is stripped', null, $problem($pageOf(['fallback' => '<script src="' . BASE . FALLBACK . '"></script>'])));
$check('fallback.js before require.js', 'fallback-misplaced', $problem($pageOf(['css' => $parts['fallback'], 'fallback' => ''])));
$check('config gone', 'config-missing', $problem($pageOf(['config' => ''])));
$check('config before fallback.js', 'config-before-fallback', $problem($pageOf(['requirejs' => $parts['requirejs'] . $parts['config'], 'config' => ''])));

// --- between require.js and fallback.js
$between = static fn(string $html): string => $pageOf(['requirejs' => $parts['requirejs'] . "\n" . $html]);
$check('inline script there that replaces the loader', 'foreign-loader', $problem($between('<script>var keep = require.load; require.load = function (c, n, u) { return keep(c, n, u); };</script>')));
$check('inline script there that replaces the loader, minified', 'foreign-loader', $problem($between('<script>requirejs.load=function(){}</script>')));
$check('inline script there that adds bundles', 'foreign-bundles', $problem($between('<script>require.config({bundles: {"other/build": ["a"]}});</script>')));
$check('inline script there that does neither', null, $problem($between('<script>window.dataLayer = window.dataLayer || []; if (require.load === undefined) { console.log("x"); }</script>')));
$check('inline data block there', null, $problem($between('<script type="application/json">{"bundles": {"a": ["b"]}}</script>')));
$check('external script there is not read', null, $problem($between('<script src="https://other.test/loader.js"></script>')));
$check('integrity script between fallback.js and the config', null, $problem($pageOf(['mixins' => '<script src="' . BASE . 'Magento_Csp/js/sri.min.js"></script>'])));

// --- another bundles map or loader anywhere in the loader set-up
$check('foreign bundles in var require', 'foreign-bundles', $problem($pageOf(['var' => '<script>var require = {"baseUrl": "' . BASE . '", "bundles": {"other/build": ["a"]}};</script>'])));
$check('foreign bundles script later in the head', 'foreign-bundles', $problem($pageOf(['head+' => '<script>require.config({"bundles":{"other/build":["a"]}});</script>'])));
$check('foreign loader later in the head', 'foreign-loader', $problem($pageOf(['head+' => '<script>require.load = myLoader;</script>'])));
$check('a comparison is not an assignment', null, $problem($pageOf(['head+' => '<script>if (require.load == null || x.bundles === 1) { }</script>'])));
$check('the same words in the body are outside the loader set-up', null, $problem($pageOf(['body+' => '<script>var shop = {bundles: ["a"]}; context.load = 1;</script>'])));

// --- all scripts moved to the end of the body, same relative order: still intact, and the region follows them
$moved = static function (string $extra = '') use ($parts): string {
    return "<!doctype html><html><head><title>t</title>" . $parts['css'] . "</head><body><p>content</p>\n"
        . $parts['var'] . $parts['bundles'] . $parts['requirejs'] . $parts['fallback'] . $extra . $parts['mixins'] . $parts['config'] . "</body></html>";
};
$check('scripts moved to the bottom', null, $problem($moved()));
$check('scripts moved to the bottom, foreign bundles among them', 'foreign-bundles', $problem($moved('<script>require.config({bundles:{"o/b":["a"]}})</script>')));

// --- every reason the check can give is one of the fixed words
$check('fixed words', 13, count(array_unique(ResponseCheck::REASONS)));

// --- cost on a page of realistic size (about 115 KB of markup, 60 script elements)
$filler = '';
for ($i = 0; $i < 52; $i++) {
    $filler .= '<div class="block block-' . $i . '">' . str_repeat('<a href="/p/' . $i . '"><span>product name</span></a>', 45) . '</div>'
        . '<script type="text/x-magento-init">{"#el' . $i . '": {"one/widget": {"id": ' . $i . '}}}</script>' . "\n";
}
$big = $pageOf(['body+' => $filler]);
$times = [];
for ($i = 0; $i < 201; $i++) {
    $t0 = hrtime(true);
    $result = $problem($big);
    $times[] = (hrtime(true) - $t0) / 1e6;
}
sort($times);
$median = $times[100];
$check('big page: intact', null, $result);
$check('big page: about 115 KB, 60 scripts', [true, 60], [strlen($big) > 110000 && strlen($big) < 125000, count($rc->scripts($big)['scripts'])]);
$check('big page: median check time at most 1 ms', true, $median <= 1.0);
printf("check time on %d KB: median %.3f ms, slowest %.3f ms (201 runs)\n", (int) (strlen($big) / 1024), $median, end($times));

echo $checks - $failures . " of $checks checks passed\n";
exit($failures === 0 ? 0 : 1);
